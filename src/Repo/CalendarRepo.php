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

    private const LOCK_SECONDS = 10;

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
            array_push($args, sprintf('%04d-01-01', $year), sprintf('%04d-12-31', $year));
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
