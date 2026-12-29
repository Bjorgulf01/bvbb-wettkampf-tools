<?php
declare(strict_types=1);

namespace App\Repo;

use App\Calendar\EventMerge;
use PDO;

/** Kalenderturniere mit Altersklassen, Quellen und Importen (Plan Turnierplanung). */
final class CalendarRepo
{
    /** Quellen, die immer angeboten werden. */
    private const KNOWN_SOURCES = ['dbv', 'bec'];

    private const LOCK_SECONDS = 5;

    public function __construct(private PDO $pdo)
    {
    }

    /**
     * Sperre für einen Import: Zwei gleichzeitige Importe legten sonst dieselben Turniere doppelt an.
     * @return bool false, wenn ein anderer Import noch läuft
     */
    public function lockImport(): bool
    {
        return (int) $this->pdo->query("SELECT GET_LOCK(SHA1(CONCAT(DATABASE(), '.calendar_import')), " . self::LOCK_SECONDS . ')')->fetchColumn() === 1;
    }

    public function unlockImport(): void
    {
        $this->pdo->query("SELECT RELEASE_LOCK(SHA1(CONCAT(DATABASE(), '.calendar_import')))")->fetchColumn();
    }

    /**
     * Turniere mit allem, was Abgleich und Liste brauchen, nach Termin sortiert.
     *
     * @param int|null $year nur Turniere, die in diesem Jahr beginnen
     * @param bool $lock Zeilen bis zum Ende der Transaktion sperren
     * @return list<array<string, mixed>> EventMerge::FIELDS, dazu id, priority, tournament_id, manual_fields (Liste),
     *     classes (Liste), disciplines und class_priorities (je Altersklasse), sources (Liste mit values)
     */
    public function events(?int $year = null, ?int $id = null, bool $lock = false): array
    {
        $where = [];
        $args = [];
        if ($year !== null) {
            $where[] = 'e.start_date BETWEEN ? AND ?';
            array_push($args, ...self::range($year));
        }
        if ($id !== null) {
            $where[] = 'e.id = ?';
            $args[] = $id;
        }
        $where = $where === [] ? '' : ' WHERE ' . implode(' AND ', $where);

        $events = [];
        $rows = $this->all('SELECT e.id, ' . implode(', ', array_map(static fn(string $f): string => 'e.' . $f, EventMerge::FIELDS))
            . ', e.priority, e.tournament_id, e.manual_fields FROM calendar_events e' . $where
            . ' ORDER BY e.start_date, e.end_date, e.id' . ($lock ? ' FOR UPDATE' : ''), $args);
        foreach ($rows as $r) {
            $r['cancelled'] = (bool) $r['cancelled'];
            $r['manual_fields'] = $r['manual_fields'] === '' ? [] : explode(',', $r['manual_fields']);
            $events[$r['id']] = $r + ['classes' => [], 'disciplines' => [], 'class_priorities' => [], 'sources' => []];
        }
        // ENUM sortiert nach der Reihenfolge der Definition, also U09 bis O19.
        foreach ($this->all('SELECT c.event_id, c.ak, c.disciplines, c.priority FROM calendar_event_classes c
            JOIN calendar_events e ON e.id = c.event_id' . $where . ' ORDER BY c.event_id, c.ak', $args) as $c) {
            if (isset($events[$c['event_id']])) {
                $events[$c['event_id']]['classes'][] = $c['ak'];
                $events[$c['event_id']]['disciplines'][$c['ak']] = $c['disciplines'];
                $events[$c['event_id']]['class_priorities'][$c['ak']] = $c['priority'];
            }
        }
        foreach ($this->all('SELECT s.id, s.event_id, s.source, s.external_id, s.source_key, s.values_json FROM calendar_event_sources s
            JOIN calendar_events e ON e.id = s.event_id' . $where . ' ORDER BY s.event_id, s.id', $args) as $s) {
            if (isset($events[$s['event_id']])) {
                $events[$s['event_id']]['sources'][] = ['id' => $s['id'], 'source' => $s['source'], 'external_id' => $s['external_id'],
                    'source_key' => $s['source_key'], 'values' => json_decode($s['values_json'], true, 8, JSON_THROW_ON_ERROR)];
            }
        }
        return array_values($events);
    }

    /** @return list<int> Jahre, in denen Turniere beginnen */
    public function years(): array
    {
        return array_map('intval', array_column($this->all('SELECT DISTINCT YEAR(start_date) AS y FROM calendar_events ORDER BY y', []), 'y'));
    }

    /**
     * @param array<string, mixed> $values EventMerge::FIELDS (fehlende bleiben leer) und classes (Altersklasse zu Disziplinen)
     */
    public function create(array $values, ?int $priority, ?int $userId): int
    {
        $data = array_intersect_key($values, array_flip(EventMerge::FIELDS)) + ['priority' => $priority, 'created_by' => $userId];
        $data['cancelled'] = (int) ($data['cancelled'] ?? false);
        $this->run('INSERT INTO calendar_events (' . implode(', ', array_keys($data)) . ') VALUES (' . self::marks($data) . ')', array_values($data));
        $id = (int) $this->pdo->lastInsertId();
        $this->setClasses($id, $values['classes']);
        return $id;
    }

    /** @param array<string, mixed> $set Feld aus EventMerge::FIELDS zu Wert, nur die geänderten */
    public function update(int $id, array $set): void
    {
        $set = array_intersect_key($set, array_flip(EventMerge::FIELDS));
        if ($set === []) {
            return;
        }
        if (isset($set['cancelled'])) {
            $set['cancelled'] = (int) $set['cancelled'];
        }
        $this->run('UPDATE calendar_events SET ' . implode(', ', array_map(static fn(string $f): string => $f . ' = ?', array_keys($set))) . ' WHERE id = ?',
            [...array_values($set), $id]);
    }

    /** @param list<string> $fields alle von Hand geänderten Felder */
    public function setManualFields(int $id, array $fields): void
    {
        $this->run('UPDATE calendar_events SET manual_fields = ? WHERE id = ?', [implode(',', $fields), $id]);
    }

    /**
     * Setzt die Altersklassen. Bei bleibenden Klassen bleibt die Priorität, leere Disziplinen überschreiben keine gefüllten.
     * @param array<string, ?string> $classes Altersklasse zu Disziplinen
     */
    public function setClasses(int $id, array $classes): void
    {
        $keep = $classes === [] ? '' : ' AND ak NOT IN (' . self::marks($classes) . ')';
        $this->run('DELETE FROM calendar_event_classes WHERE event_id = ?' . $keep, [$id, ...array_keys($classes)]);
        foreach ($classes as $ak => $disciplines) {
            $this->run('INSERT INTO calendar_event_classes (event_id, ak, disciplines) VALUES (?, ?, ?)
                ON DUPLICATE KEY UPDATE disciplines = COALESCE(VALUES(disciplines), disciplines)', [$id, $ak, $disciplines]);
        }
    }

    /**
     * Legt die Quellenzeile eines Turniers an oder ändert sie.
     * @param array<string, mixed> $values EventMerge::sourceValues
     */
    public function saveSource(?int $sourceId, int $eventId, string $source, ?string $externalId, string $key, array $values, ?int $importId): void
    {
        $json = json_encode($values, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        if ($sourceId === null) {
            $this->run('INSERT INTO calendar_event_sources (event_id, source, external_id, source_key, values_json, last_import_id)
                VALUES (?, ?, ?, ?, ?, ?)', [$eventId, $source, $externalId, $key, $json, $importId]);
            return;
        }
        $this->run('UPDATE calendar_event_sources SET external_id = ?, source_key = ?, values_json = ?, last_import_id = ? WHERE id = ?',
            [$externalId, $key, $json, $importId, $sourceId]);
    }

    /**
     * Wer die Priorität zuletzt geändert hat, wann, und wie viele Athleten vorgemerkt sind, für alle Turniere eines Jahres.
     * @return array<int, array{priority_by_name: ?string, priority_at: ?string, nominated: int}>
     */
    public function planDetails(int $year): array
    {
        $out = [];
        foreach ($this->all('SELECT e.id, u.name, e.priority_at, (SELECT COUNT(*) FROM calendar_nominations n WHERE n.event_id = e.id) AS nominated
            FROM calendar_events e LEFT JOIN users u ON u.id = e.priority_by WHERE e.start_date BETWEEN ? AND ?', self::range($year)) as $r) {
            $out[$r['id']] = [
                'priority_by_name' => $r['name'],
                'priority_at' => $r['priority_at'] === null ? null : str_replace(' ', 'T', $r['priority_at']) . 'Z',
                'nominated' => $r['nominated'],
            ];
        }
        return $out;
    }

    /**
     * Überschneidungen: gemeinsamer Tag und eine gemeinsame AK, in der beide Turniere die wirksame Priorität 1 oder 2 haben.
     * Das andere Turnier darf in einem anderen Jahr beginnen. Abgesagte Turniere zählen nicht.
     *
     * @param list<string>|null $aks nur diese Altersklassen
     * @return array<int, list<int>> Turnier, das im Jahr beginnt, zu den anderen Turnieren
     */
    public function clashes(int $year, ?array $aks = null): array
    {
        $out = [];
        foreach ($this->all('SELECT DISTINCT a.id, b.id AS other, b.start_date FROM calendar_events a
            JOIN calendar_events b ON b.id <> a.id AND b.start_date <= a.end_date AND b.end_date >= a.start_date
            JOIN calendar_event_classes ca ON ca.event_id = a.id
            JOIN calendar_event_classes cb ON cb.event_id = b.id AND cb.ak = ca.ak
            WHERE a.start_date BETWEEN ? AND ? AND a.cancelled = 0 AND b.cancelled = 0
              AND COALESCE(ca.priority, a.priority) IN (1, 2) AND COALESCE(cb.priority, b.priority) IN (1, 2)'
            . ($aks === null ? '' : ' AND ca.ak IN (' . self::marks($aks) . ')')
            . ' ORDER BY a.id, b.start_date, b.id', [...self::range($year), ...($aks ?? [])]) as $r) {
            $out[$r['id']][] = $r['other'];
        }
        return $out;
    }

    /** Priorität des Turniers oder, mit $ak, die Abweichung für diese Altersklasse. Merkt sich, wer geändert hat. */
    public function setPriority(int $id, ?string $ak, ?int $priority, ?int $userId): void
    {
        if ($ak === null) {
            $this->run('UPDATE calendar_events SET priority = ? WHERE id = ?', [$priority, $id]);
        } else {
            $this->run('UPDATE calendar_event_classes SET priority = ? WHERE event_id = ? AND ak = ?', [$priority, $id, $ak]);
        }
        $this->run('UPDATE calendar_events SET priority_by = ?, priority_at = CURRENT_TIMESTAMP WHERE id = ?', [$userId, $id]);
    }

    /** @return list<int> Athleten, die für das Turnier vorgemerkt sind */
    public function nominatedPlayers(int $id): array
    {
        return array_column($this->all('SELECT player_id FROM calendar_nominations WHERE event_id = ?', [$id]), 'player_id');
    }

    /** @return list<array{id: int, last_name: string, first_name: string, club_id: ?int}> Vorgemerkte nach Name, für die Übergabe */
    public function nominees(int $id): array
    {
        return $this->all('SELECT p.id, p.last_name, p.first_name, p.club_id FROM calendar_nominations n
            JOIN players p ON p.id = n.player_id WHERE n.event_id = ? ORDER BY p.last_name, p.first_name, p.id', [$id]);
    }

    /**
     * Schule der angegebenen Athleten, nur wenn sie für das Turnier vorgemerkt sind (Recht calendar.school_letters).
     * @param list<int> $playerIds
     * @return list<array{player_id: int, last_name: string, first_name: string, school: ?string}> nach Name
     */
    public function nomineeSchools(int $id, array $playerIds): array
    {
        if ($playerIds === []) {
            return [];
        }
        $marks = implode(', ', array_fill(0, count($playerIds), '?'));
        return $this->all("SELECT p.id AS player_id, p.last_name, p.first_name, pp.school FROM calendar_nominations n
            JOIN players p ON p.id = n.player_id LEFT JOIN player_private pp ON pp.player_id = p.id
            WHERE n.event_id = ? AND n.player_id IN ($marks) ORDER BY p.last_name, p.first_name, p.id", [$id, ...$playerIds]);
    }

    /** Verknüpft mit dem Turnier der Abrechnung. Wird es dort gelöscht, löst die Datenbank die Verknüpfung. */
    public function linkTournament(int $id, int $tournamentId): void
    {
        $this->run('UPDATE calendar_events SET tournament_id = ? WHERE id = ?', [$tournamentId, $id]);
    }

    /** @return array<int, list<int>> Athlet zu den Turnieren des Jahres, für die er vorgemerkt ist, nach Termin */
    public function nominationsByPlayer(int $year): array
    {
        $out = [];
        foreach ($this->all('SELECT n.player_id, n.event_id FROM calendar_nominations n JOIN calendar_events e ON e.id = n.event_id
            WHERE e.start_date BETWEEN ? AND ? ORDER BY e.start_date, e.end_date, e.id', self::range($year)) as $r) {
            $out[$r['player_id']][] = $r['event_id'];
        }
        return $out;
    }

    /**
     * Vormerkungen für andere, nicht abgesagte Turniere, die sich mit diesem zeitlich überschneiden.
     * @return array<int, list<array{id: int, title: string}>> je Athlet
     */
    public function parallelNominations(int $id): array
    {
        $out = [];
        foreach ($this->all('SELECT n.player_id, b.id, b.title FROM calendar_events a
            JOIN calendar_events b ON b.id <> a.id AND b.start_date <= a.end_date AND b.end_date >= a.start_date AND b.cancelled = 0
            JOIN calendar_nominations n ON n.event_id = b.id
            WHERE a.id = ? ORDER BY b.start_date, b.id', [$id]) as $r) {
            $out[$r['player_id']][] = ['id' => $r['id'], 'title' => $r['title']];
        }
        return $out;
    }

    /** @return bool false, wenn der Athlet schon vorgemerkt war */
    public function nominate(int $id, int $playerId, ?int $userId): bool
    {
        if (in_array($playerId, $this->nominatedPlayers($id), true)) {
            return false;
        }
        $this->run('INSERT INTO calendar_nominations (event_id, player_id, created_by) VALUES (?, ?, ?)', [$id, $playerId, $userId]);
        return true;
    }

    /** @return bool false, wenn der Athlet nicht vorgemerkt war */
    public function removeNomination(int $id, int $playerId): bool
    {
        if (!in_array($playerId, $this->nominatedPlayers($id), true)) {
            return false;
        }
        $this->run('DELETE FROM calendar_nominations WHERE event_id = ? AND player_id = ?', [$id, $playerId]);
        return true;
    }

    public function hasNominations(int $id): bool
    {
        return $this->all('SELECT 1 FROM calendar_nominations WHERE event_id = ? LIMIT 1', [$id]) !== [];
    }

    public function delete(int $id): void
    {
        $this->run('DELETE FROM calendar_events WHERE id = ?', [$id]);
    }

    /** @param array<string, int> $counts new, updated, unchanged, merged, skipped */
    public function createImport(string $source, string $format, ?string $listDate, int $userId, array $counts): int
    {
        $this->run('INSERT INTO calendar_imports (source, format, list_date, imported_by, created_count, updated_count, unchanged_count,
                merged_count, skipped_count) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$source, $format, $listDate, $userId, $counts['new'], $counts['updated'], $counts['unchanged'], $counts['merged'], $counts['skipped']]);
        return (int) $this->pdo->lastInsertId();
    }

    /**
     * Letzter Import je Quelle, zuerst die festen Quellen, dann alle anderen nach dem Alphabet.
     * @return array<string, array<string, mixed>|null>
     */
    public function lastImports(): array
    {
        $out = array_fill_keys(self::KNOWN_SOURCES, null);
        foreach ($this->all('SELECT i.*, u.name AS user_name FROM calendar_imports i JOIN users u ON u.id = i.imported_by
            WHERE i.id IN (SELECT MAX(id) FROM calendar_imports GROUP BY source) ORDER BY i.source', []) as $r) {
            $out[$r['source']] = [
                'at' => str_replace(' ', 'T', $r['imported_at']) . 'Z',
                'by' => $r['user_name'],
                'format' => $r['format'],
                'list_date' => $r['list_date'],
                'created' => $r['created_count'],
                'updated' => $r['updated_count'],
                'unchanged' => $r['unchanged_count'],
                'merged' => $r['merged_count'],
                'skipped' => $r['skipped_count'],
            ];
        }
        return $out;
    }

    /** @return array{string, string} erster und letzter Tag des Jahres */
    private static function range(int $year): array
    {
        return [sprintf('%04d-01-01', $year), sprintf('%04d-12-31', $year)];
    }

    private static function marks(array $values): string
    {
        return implode(', ', array_fill(0, count($values), '?'));
    }

    private function run(string $sql, array $args): void
    {
        $this->pdo->prepare($sql)->execute($args);
    }

    /** @return list<array<string, mixed>> */
    private function all(string $sql, array $args): array
    {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($args);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
}
