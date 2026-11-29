<?php
declare(strict_types=1);

namespace App\Repo;

use PDO;

/**
 * Betreuerliste (Design Turnierabrechnung 8.1). Betreuer werden nie gelöscht, nur auf passiv gesetzt.
 * Keine Kontodaten und keine Anschrift.
 */
final class CoachRepo
{
    public const COLUMNS = ['last_name', 'first_name', 'active', 'user_id', 'player_id'];

    public function __construct(private PDO $pdo)
    {
    }

    /** @return list<array{id:int, last_name:string, first_name:string, active:bool, user_id:?int, user_name:?string, player_id:?int, player_name:?string}> */
    public function all(): array
    {
        $rows = $this->pdo->query(
            "SELECT c.id, c.last_name, c.first_name, c.active, c.user_id, u.name AS user_name, c.player_id,
                    CASE WHEN p.id IS NULL THEN NULL ELSE CONCAT(p.last_name, ', ', p.first_name) END AS player_name
             FROM coaches c
             LEFT JOIN users u ON u.id = c.user_id
             LEFT JOIN players p ON p.id = c.player_id
             ORDER BY c.last_name, c.first_name, c.id"
        )->fetchAll(PDO::FETCH_ASSOC);
        return array_map(self::present(...), $rows);
    }

    /** Aktiver Betreuer zu einem Benutzerkonto, sonst null. */
    public function idForUser(int $userId): ?int
    {
        $st = $this->pdo->prepare('SELECT id FROM coaches WHERE user_id = ? AND active = 1');
        $st->execute([$userId]);
        $id = $st->fetchColumn();
        return $id === false ? null : (int) $id;
    }

    /** @return array{id:int, last_name:string, first_name:string, active:bool, user_id:?int, player_id:?int}|null */
    public function find(int $id): ?array
    {
        $st = $this->pdo->prepare('SELECT id, last_name, first_name, active, user_id, player_id FROM coaches WHERE id = ?');
        $st->execute([$id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : self::present($row);
    }

    /** @param array<string, mixed> $data geprüft, nur Felder aus COLUMNS */
    public function create(array $data): int
    {
        $cols = array_keys($data);
        $this->pdo->prepare('INSERT INTO coaches (' . implode(', ', $cols) . ') VALUES ('
            . implode(', ', array_fill(0, count($cols), '?')) . ')')
            ->execute(array_map(self::dbValue(...), array_values($data)));
        return (int) $this->pdo->lastInsertId();
    }

    /**
     * @param array<string, mixed> $data geprüft, nur Felder aus COLUMNS
     * @return list<string> geänderte Felder in der Reihenfolge von COLUMNS
     */
    public function update(int $id, array $data): array
    {
        $current = $this->find($id);
        $changed = [];
        foreach (self::COLUMNS as $f) {
            if (array_key_exists($f, $data) && $data[$f] !== $current[$f]) {
                $changed[] = $f;
            }
        }
        if ($changed !== []) {
            $set = implode(', ', array_map(static fn(string $f): string => $f . ' = ?', $changed));
            $values = array_map(static fn(string $f) => self::dbValue($data[$f]), $changed);
            $this->pdo->prepare('UPDATE coaches SET ' . $set . ' WHERE id = ?')->execute([...$values, $id]);
        }
        return $changed;
    }

    private static function dbValue(mixed $v): mixed
    {
        return is_bool($v) ? (int) $v : $v;
    }

    /** @param array<string, mixed> $r */
    private static function present(array $r): array
    {
        $out = [
            'id' => (int) $r['id'],
            'last_name' => (string) $r['last_name'],
            'first_name' => (string) $r['first_name'],
            'active' => (bool) $r['active'],
            'user_id' => $r['user_id'] === null ? null : (int) $r['user_id'],
        ];
        if (array_key_exists('user_name', $r)) {
            $out['user_name'] = $r['user_name'] === null ? null : (string) $r['user_name'];
        }
        $out['player_id'] = $r['player_id'] === null ? null : (int) $r['player_id'];
        if (array_key_exists('player_name', $r)) {
            $out['player_name'] = $r['player_name'] === null ? null : (string) $r['player_name'];
        }
        return $out;
    }
}
