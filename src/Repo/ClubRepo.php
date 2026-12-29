<?php
declare(strict_types=1);

namespace App\Repo;

use App\Domain\ClubDirectory;
use InvalidArgumentException;
use PDO;

/** Vereine. Vereine werden nie gelöscht, nur auf inaktiv gesetzt. */
final class ClubRepo
{
    /** Von Hand pflegbare Felder. Eine vom Import bestätigte Vereinsnummer schützt der Controller. */
    public const EDITABLE = ['name', 'short', 'state', 'active', 'member_no'];

    public function __construct(private PDO $pdo)
    {
    }

    /**
     * Aktive Vereine mit Aliasnamen als Verzeichnis für die Zuordnung des Vereinstexts.
     * Inaktive Vereine werden nicht mehr neu zugeordnet; ihr Text gilt dann als unbekannt.
     */
    public function directory(): ClubDirectory
    {
        return new ClubDirectory(array_values(array_filter($this->all(), static fn(array $c): bool => $c['active'])));
    }

    /**
     * Alle Vereine, auch inaktive, sortiert nach Name. state ist '' (nicht gepflegt), 'BER' oder 'BRA'.
     * member_no_fixed: Der Vereinsimport hat die Nummer gesetzt oder bestätigt, von Hand ist sie nicht mehr änderbar.
     * @return list<array{id:int, member_no:?string, member_no_fixed:bool, name:string, short:string, state:string, active:bool, aliases:list<string>}>
     */
    public function all(): array
    {
        $aliases = [];
        foreach ($this->pdo->query('SELECT club_id, alias FROM club_aliases ORDER BY alias, club_id')->fetchAll(PDO::FETCH_ASSOC) as $a) {
            $aliases[(int) $a['club_id']][] = (string) $a['alias'];
        }
        $list = [];
        $rows = $this->pdo->query('SELECT id, member_no, name, short, state, active, imported_at FROM clubs ORDER BY name, id')->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $c) {
            $id = (int) $c['id'];
            $list[] = [
                'id' => $id,
                'member_no' => $c['member_no'] !== null ? (string) $c['member_no'] : null,
                'member_no_fixed' => (string) $c['member_no'] !== '' && $c['imported_at'] !== null,
                'name' => (string) $c['name'],
                'short' => (string) $c['short'],
                'state' => (string) ($c['state'] ?? ''),
                'active' => (bool) $c['active'],
                'aliases' => $aliases[$id] ?? [],
            ];
        }
        return $list;
    }

    /** @param array{name:string, short?:string, state?:?string, active?:bool, member_no?:string} $data */
    public function create(array $data): int
    {
        $this->pdo->prepare('INSERT INTO clubs (name, short, state, active, member_no) VALUES (?, ?, ?, ?, ?)')->execute([
            $data['name'], $data['short'] ?? '', $data['state'] ?? null, (int) ($data['active'] ?? true), $data['member_no'] ?? null,
        ]);
        return (int) $this->pdo->lastInsertId();
    }

    /** Sperrt alle Vereine bis zum Ende der Transaktion, damit der Import keinen veralteten Stand bestätigt. */
    public function lockAll(): void
    {
        $this->pdo->query('SELECT id FROM clubs FOR UPDATE')->fetchAll();
    }

    /** Vom Import bestätigte Vereinsnummer oder null. Der Verein bleibt bis zum Ende der Transaktion gesperrt. */
    public function lockFixedMemberNo(int $id): ?string
    {
        $stmt = $this->pdo->prepare('SELECT member_no FROM clubs WHERE id = ? AND imported_at IS NOT NULL FOR UPDATE');
        $stmt->execute([$id]);
        $no = $stmt->fetchColumn();
        return is_string($no) && $no !== '' ? $no : null;
    }

    /**
     * Markiert einen Verein als aus nuLiga importiert (imported_at jetzt) und setzt, falls angegeben,
     * die Vereinsnummer. Nur für den Vereinsimport.
     */
    public function markImported(int $id, ?string $memberNo = null): void
    {
        if ($memberNo !== null) {
            $this->pdo->prepare('UPDATE clubs SET member_no = ?, imported_at = NOW() WHERE id = ?')->execute([$memberNo, $id]);
            return;
        }
        $this->pdo->prepare('UPDATE clubs SET imported_at = NOW() WHERE id = ?')->execute([$id]);
    }

    /** Der Import hat den Verein unter seiner Nummer gefunden, ohne etwas zu ändern: Die Nummer gilt damit als bestätigt. */
    public function confirmImported(int $id): void
    {
        $this->pdo->prepare('UPDATE clubs SET imported_at = NOW() WHERE id = ? AND imported_at IS NULL')->execute([$id]);
    }

    /**
     * Ergänzt Aliasnamen, ohne vorhandene zu entfernen. Ein Alias, den der Verein schon hat oder den
     * ein anderer Verein hat (Vergleich nach der Sortierung der Datenbank), wird übergangen.
     * @param list<string> $aliases
     * @return list<string> die tatsächlich ergänzten Aliasnamen
     */
    public function addAliases(int $id, array $aliases): array
    {
        $insert = $this->pdo->prepare('INSERT IGNORE INTO club_aliases (club_id, alias) VALUES (?, ?)');
        $added = [];
        foreach ($aliases as $alias) {
            $insert->execute([$id, $alias]);
            if ($insert->rowCount() === 1) {
                $added[] = $alias;
            }
        }
        return $added;
    }

    /**
     * Speichert nur Felder, deren Wert sich ändert.
     * @param array<string, mixed> $data Felder aus EDITABLE (geprüft); state null heißt nicht gepflegt
     * @return list<string> geänderte Felder
     */
    public function update(int $id, array $data): array
    {
        $stmt = $this->pdo->prepare('SELECT name, short, state, active, member_no FROM clubs WHERE id = ?');
        $stmt->execute([$id]);
        $current = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($current === false) {
            throw new InvalidArgumentException('Verein nicht gefunden');
        }
        $current['active'] = (bool) $current['active'];
        $changed = [];
        foreach ($data as $field => $value) {
            if (!in_array($field, self::EDITABLE, true)) {
                throw new InvalidArgumentException('Feld nicht speicherbar: ' . $field);
            }
            if ($current[$field] !== $value) {
                $changed[$field] = is_bool($value) ? (int) $value : $value;
            }
        }
        if ($changed !== []) {
            $set = implode(', ', array_map(static fn(string $c): string => $c . ' = ?', array_keys($changed)));
            $this->pdo->prepare('UPDATE clubs SET ' . $set . ' WHERE id = ?')->execute([...array_values($changed), $id]);
        }
        return array_keys($changed);
    }

    /**
     * Ersetzt die Aliasnamen eines Vereins. Ein Alias, den schon ein anderer Verein hat (Vergleich
     * nach der Sortierung der Datenbank), ergibt eine PDOException mit SQLSTATE 23000.
     * @param list<string> $aliases
     * @return bool ob sich etwas geändert hat
     */
    public function setAliases(int $id, array $aliases): bool
    {
        $stmt = $this->pdo->prepare('SELECT alias FROM club_aliases WHERE club_id = ? ORDER BY alias');
        $stmt->execute([$id]);
        $current = $stmt->fetchAll(PDO::FETCH_COLUMN);
        $new = $aliases;
        sort($current, SORT_STRING);
        sort($new, SORT_STRING);
        if ($current === $new) {
            return false;
        }
        $this->pdo->prepare('DELETE FROM club_aliases WHERE club_id = ?')->execute([$id]);
        $insert = $this->pdo->prepare('INSERT INTO club_aliases (club_id, alias) VALUES (?, ?)');
        foreach ($aliases as $alias) {
            $insert->execute([$id, $alias]);
        }
        return true;
    }
}
