<?php
declare(strict_types=1);

namespace App\Repo;

use App\Domain\NetxpExport;
use PDO;

/** Gespeicherte Exporte eines Turniers und der Vergleich mit dem jetzigen Stand (Plan 2c, Task 4; Entwurf 8.10). */
final class TournamentExportRepo
{
    public function __construct(private PDO $pdo, private TournamentRepo $tournaments)
    {
    }

    /**
     * Athleten des Turniers für NetxpExport::rows(). Bei Eingefrorenen gilt die jetzige Nummer des Vereins, der genau so
     * heißt oder hieß (club_aliases): Sie kann nachgetragen oder berichtigt sein. Sonst die eingefrorene. in_club_list: dem Verein fehlt nur die Nummer.
     * @return list<array<string, mixed>>
     */
    public function participants(int $id): array
    {
        $rows = $this->tournaments->participantRows('p.tournament_id = ?', [$id]);
        $clubs = null;
        foreach ($rows as &$r) {
            $r['in_club_list'] = $r['frozen'] ? $r['state'] !== null : $r['club_id'] !== null;
            if ($r['frozen'] && $r['club_name'] !== null) {
                // Vergleich in PHP: Die Sortierung der Datenbank hielte „Ü“ und „U“ für gleich.
                $clubs ??= $this->pdo->query('SELECT name, member_no FROM clubs')->fetchAll(PDO::FETCH_KEY_PAIR)
                    + $this->pdo->query('SELECT a.alias, c.member_no FROM club_aliases a JOIN clubs c ON c.id = a.club_id')->fetchAll(PDO::FETCH_KEY_PAIR);
                $r['in_club_list'] = $r['in_club_list'] || array_key_exists($r['club_name'], $clubs);
                $r['member_no'] = $clubs[$r['club_name']] ?? $r['member_no'];
            }
        }
        return $rows;
    }

    /** Gibt es schon einen Export, bei $kind einen dieser Art? */
    public function exists(int $id, ?string $kind = null): bool
    {
        $st = $this->pdo->prepare('SELECT 1 FROM tournament_exports WHERE tournament_id = ? AND kind = COALESCE(?, kind) LIMIT 1');
        $st->execute([$id, $kind]);
        return $st->fetchColumn() !== false;
    }

    /** @param list<array<string, mixed>> $rows aus NetxpExport::rows() @param string $at UTC */
    public function save(int $id, string $kind, array $rows, ?int $userId, string $at): void
    {
        $this->pdo->prepare('INSERT INTO tournament_exports (tournament_id, kind, created_at, created_by, rows_json) VALUES (?, ?, ?, ?, ?)')
            ->execute([$id, $kind, $at, $userId, json_encode($rows, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)]);
    }

    /**
     * Je Art der letzte Export und alles, was sich seitdem geändert hat.
     * @param array<string, mixed> $t aus TournamentRepo::find()
     * @return array{exports: list<array{kind: string, at: string, by_name: ?string}>, export_changes: list<array<string, mixed>>}
     */
    public function summary(array $t): array
    {
        $st = $this->pdo->prepare(
            'SELECT e.kind, e.created_at, u.name, e.rows_json FROM tournament_exports e LEFT JOIN users u ON u.id = e.created_by
             WHERE e.id IN (SELECT MAX(id) FROM tournament_exports WHERE tournament_id = ? GROUP BY kind) ORDER BY e.kind'
        );
        $st->execute([$t['id']]);
        $out = ['exports' => [], 'export_changes' => []];
        $now = null;
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $e) {
            $now ??= $this->participants($t['id']);
            $out['exports'][] = ['kind' => $e['kind'], 'at' => str_replace(' ', 'T', $e['created_at']) . 'Z', 'by_name' => $e['name']];
            array_push($out['export_changes'], ...NetxpExport::changes(
                json_decode($e['rows_json'], true, 512, JSON_THROW_ON_ERROR), NetxpExport::rows($t, $now, $e['kind']), $e['kind']));
        }
        return $out;
    }
}
