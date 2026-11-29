<?php
declare(strict_types=1);

namespace App\Repo;

use PDO;

/**
 * Zentrale Sätze (fee_settings, genau eine Zeile) und die Listen der Verwaltung (setting_lists).
 * Listeneinträge werden nie gelöscht, nur auf inaktiv gesetzt.
 */
final class SettingsRepo
{
    public const KINDS = ['cost_item', 'account'];
    public const FEE_FIELDS = ['sibling_pct', 'cancel_pct', 'guest_pct'];

    public function __construct(private PDO $pdo)
    {
    }

    /** @return array{sibling_pct:int, cancel_pct:int, guest_pct:?int} */
    public function fees(): array
    {
        $row = $this->pdo->query('SELECT sibling_pct, cancel_pct, guest_pct FROM fee_settings WHERE id = 1')->fetch(PDO::FETCH_ASSOC);
        return [
            'sibling_pct' => (int) $row['sibling_pct'],
            'cancel_pct' => (int) $row['cancel_pct'],
            'guest_pct' => $row['guest_pct'] === null ? null : (int) $row['guest_pct'],
        ];
    }

    /** @return list<array{id:int, label:string, active:bool}> nach position */
    public function list(string $kind, bool $activeOnly): array
    {
        $st = $this->pdo->prepare('SELECT id, label, active FROM setting_lists WHERE kind = ?'
            . ($activeOnly ? ' AND active = 1' : '') . ' ORDER BY position, id');
        $st->execute([$kind]);
        return array_map(static fn(array $r): array => [
            'id' => (int) $r['id'], 'label' => (string) $r['label'], 'active' => (bool) $r['active'],
        ], $st->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * @param array<string, ?int> $data nur Felder aus FEE_FIELDS, geprüft
     * @return list<string> geänderte Felder
     */
    public function saveFees(array $data): array
    {
        $current = $this->fees();
        $changed = [];
        foreach (self::FEE_FIELDS as $f) {
            if (array_key_exists($f, $data) && $data[$f] !== $current[$f]) {
                $changed[] = $f;
            }
        }
        if ($changed !== []) {
            $set = implode(', ', array_map(static fn(string $f): string => $f . ' = ?', $changed));
            $this->pdo->prepare('UPDATE fee_settings SET ' . $set . ' WHERE id = 1')
                ->execute(array_map(static fn(string $f) => $data[$f], $changed));
        }
        return $changed;
    }

    /**
     * Einträge mit id ändern label oder active, Einträge ohne id werden angelegt. Die Reihenfolge der
     * Einträge ergibt position; Einträge, die fehlen, bleiben unverändert und folgen in ihrer Reihenfolge.
     * @param list<array{id?:int, label?:string, active?:bool}> $items geprüft, ids gehören zu $kind
     * @return list<string> Art der Änderungen: label, active, position, new
     */
    public function saveList(string $kind, array $items): array
    {
        $current = array_column($this->list($kind, false), null, 'id');
        $changed = [];
        $order = [];
        $update = $this->pdo->prepare('UPDATE setting_lists SET label = ?, active = ? WHERE id = ?');
        $insert = $this->pdo->prepare('INSERT INTO setting_lists (kind, label, position, active) VALUES (?, ?, ?, ?)');
        $next = count($current) + count($items) + 1;
        foreach ($items as $item) {
            if (isset($item['id'])) {
                $old = $current[$item['id']];
                $label = $item['label'] ?? $old['label'];
                $active = $item['active'] ?? $old['active'];
                if ($label !== $old['label'] || $active !== $old['active']) {
                    $update->execute([$label, (int) $active, $item['id']]);
                    if ($label !== $old['label']) {
                        $changed[] = 'label';
                    }
                    if ($active !== $old['active']) {
                        $changed[] = 'active';
                    }
                }
                $order[] = $item['id'];
            } else {
                $insert->execute([$kind, $item['label'], $next++, (int) ($item['active'] ?? true)]);
                $order[] = (int) $this->pdo->lastInsertId();
                $changed[] = 'new';
            }
        }
        foreach (array_keys($current) as $id) {
            if (!in_array($id, $order, true)) {
                $order[] = $id;
            }
        }
        $before = array_keys($current);
        if (array_slice($order, 0, count($before)) !== $before) {
            $changed[] = 'position';
        }
        $pos = $this->pdo->prepare('UPDATE setting_lists SET position = ? WHERE id = ?');
        foreach ($order as $i => $id) {
            $pos->execute([$i + 1, $id]);
        }
        return array_values(array_unique($changed));
    }
}
