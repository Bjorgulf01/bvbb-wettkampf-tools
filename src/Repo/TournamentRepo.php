<?php
declare(strict_types=1);

namespace App\Repo;

use App\Domain\AgeClass;
use App\Domain\Fee;
use PDO;

/**
 * Turniere mit Betreuern und Athleten (Plan 2a, Task 6). Spielerfelder kommen live aus players und clubs, bis die Zeile
 * eingefroren ist (Plan 2c, Task 3; TournamentFlowRepo): Ist frozen_last_name, frozen_name oder frozen_payer_name
 * gesetzt, kommen alle Anzeigefelder aus frozen_*, auch leere.
 */
final class TournamentRepo
{
    /** Stammdaten, die über die Schnittstelle geändert werden können (TournamentInput::RULES). */
    public const FIELDS = ['title', 'place', 'start_date', 'end_date', 'base_fee_cents', 'sibling_pct', 'cancel_pct',
        'guest_pct', 'account', 'info'];
    private const INT_FIELDS = ['base_fee_cents', 'sibling_pct', 'cancel_pct', 'guest_pct'];

    public function __construct(private PDO $pdo)
    {
    }

    /**
     * Übersicht aller Turniere, neueste zuerst; die Sichtbarkeit prüft der Aufrufer.
     * @return list<array<string, mixed>> mit coach_ids (list<int>)
     */
    public function overview(): array
    {
        $rows = $this->pdo->query(
            "SELECT t.id, t.kind, t.title, t.place, t.start_date, t.end_date, t.status,
                    (SELECT COUNT(*) FROM tournament_participants p WHERE p.tournament_id = t.id AND p.fee_case <> 'cancel') AS athletes,
                    (SELECT COUNT(*) FROM tournament_coaches c WHERE c.tournament_id = t.id AND c.confirmed_at IS NOT NULL) AS coaches_confirmed
             FROM tournaments t ORDER BY t.start_date DESC, t.id DESC"
        )->fetchAll(PDO::FETCH_ASSOC);
        $coaches = $this->coachIdsByTournament();
        return array_map(static fn(array $r): array => [
            'id' => (int) $r['id'],
            'kind' => (string) $r['kind'],
            'title' => (string) $r['title'],
            'place' => (string) $r['place'],
            'start_date' => (string) $r['start_date'],
            'end_date' => (string) $r['end_date'],
            'status' => (string) $r['status'],
            'athletes' => (int) $r['athletes'],
            'coaches_confirmed' => (int) $r['coaches_confirmed'],
            'coach_ids' => $coaches[(int) $r['id']] ?? [],
        ], $rows);
    }

    /** @return array<string, mixed>|null gespeichertes Turnier mit coach_ids und created_by_name */
    public function find(int $id): ?array
    {
        $st = $this->pdo->prepare(
            'SELECT t.id, t.kind, t.title, t.place, t.start_date, t.end_date, t.status, t.base_fee_cents, t.sibling_pct,
                    t.cancel_pct, t.guest_pct, t.account, t.info, t.created_by, u.name AS created_by_name,
                    t.reviewed_name, t.reviewed_at, t.return_comment, t.revision, t.replaced_checked_at
             FROM tournaments t LEFT JOIN users u ON u.id = t.created_by WHERE t.id = ?'
        );
        $st->execute([$id]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        if ($r === false) {
            return null;
        }
        foreach (['id', ...self::INT_FIELDS, 'created_by', 'revision'] as $f) {
            $r[$f] = $r[$f] === null ? null : (int) $r[$f];
        }
        $r['reviewed_at'] = self::iso($r['reviewed_at']);
        $r['replaced_checked_at'] = self::iso($r['replaced_checked_at']);
        $r['coach_ids'] = $this->coachIds($id);
        return $r;
    }

    /**
     * Wie find(), das Turnier bleibt bis zum Ende der Transaktion gesperrt. Muss die erste Abfrage der Transaktion
     * sein, sonst lesen spätere Abfragen einen Stand von vor dem Warten auf die Sperre.
     * @return array<string, mixed>|null
     */
    public function lock(int $id): ?array
    {
        $st = $this->pdo->prepare('SELECT id FROM tournaments WHERE id = ? FOR UPDATE');
        $st->execute([$id]);
        return $st->fetchColumn() === false ? null : $this->find($id);
    }

    /**
     * Statuswechsel, nur wenn Status und Enddatum noch die gelesenen sind. Zurück auf Planung entfallen die Bestätigungen.
     * @return bool false, wenn ein anderer schneller war
     */
    public function changeStatus(int $id, string $from, string $to, string $endDate): bool
    {
        $st = $this->pdo->prepare('UPDATE tournaments SET status = ? WHERE id = ? AND status = ? AND end_date = ?');
        $st->execute([$to, $id, $from, $endDate]);
        if ($st->rowCount() === 0) {
            return false;
        }
        if ($to === 'planning') {
            $this->pdo->prepare('UPDATE tournament_coaches SET confirmation = NULL, confirmed_at = NULL, confirmed_by = NULL WHERE tournament_id = ?')
                ->execute([$id]);
        }
        return true;
    }

    /** @return list<int> */
    public function coachIds(int $id): array
    {
        $st = $this->pdo->prepare('SELECT coach_id FROM tournament_coaches WHERE tournament_id = ? ORDER BY coach_id');
        $st->execute([$id]);
        return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
    }

    /** @param array<string, mixed> $data geprüft, mit allen Sätzen */
    public function create(array $data, ?int $createdBy, ?int $coachId): int
    {
        $data['created_by'] = $createdBy;
        $cols = array_keys($data);
        $this->pdo->prepare('INSERT INTO tournaments (' . implode(', ', $cols) . ') VALUES ('
            . implode(', ', array_fill(0, count($cols), '?')) . ')')->execute(array_values($data));
        $id = (int) $this->pdo->lastInsertId();
        if ($coachId !== null) {
            $this->setCoaches($id, [$coachId]);
        }
        return $id;
    }

    /**
     * @param array<string, mixed> $data geprüft, nur Felder aus FIELDS
     * @param array<string, mixed> $current gespeichertes Turnier (find)
     * @return list<string> geänderte Felder in der Reihenfolge von FIELDS
     */
    public function update(int $id, array $data, array $current): array
    {
        $changed = array_values(array_filter(self::FIELDS,
            static fn(string $f): bool => array_key_exists($f, $data) && $data[$f] !== $current[$f]));
        if ($changed !== []) {
            $set = implode(', ', array_map(static fn(string $f): string => $f . ' = ?', $changed));
            $values = array_map(static fn(string $f) => $data[$f], $changed);
            $this->pdo->prepare('UPDATE tournaments SET ' . $set . ' WHERE id = ?')->execute([...$values, $id]);
        }
        return $changed;
    }

    /** Löscht das Turnier mit Betreuern, Athleten und Ausgaben (ON DELETE CASCADE). */
    public function delete(int $id): void
    {
        $this->pdo->prepare('DELETE FROM tournaments WHERE id = ?')->execute([$id]);
    }

    /**
     * @return list<array{coach_id:int, last_name:string, first_name:string, active:bool, is_me:bool, advance_cents:int,
     *     confirmed_at:?string, confirmation:?string, confirmed_by_name:?string}> nach Name; confirmed_at als ISO-Zeit in UTC
     */
    public function coaches(int $id, ?int $myCoachId, ?int $coachId = null): array
    {
        $st = $this->pdo->prepare(
            "SELECT c.id, COALESCE(tc.frozen_name, CONCAT(c.last_name, ', ', c.first_name)) AS name, tc.frozen_name IS NOT NULL AS frozen,
                    c.last_name, c.first_name, c.active, tc.advance_cents, tc.confirmed_at, tc.confirmation, u.name AS confirmed_by_name
             FROM tournament_coaches tc JOIN coaches c ON c.id = tc.coach_id LEFT JOIN users u ON u.id = tc.confirmed_by
             WHERE tc.tournament_id = ?" . ($coachId === null ? '' : ' AND tc.coach_id = ?') . '
             ORDER BY name, c.id'
        );
        $st->execute($coachId === null ? [$id] : [$id, $coachId]);
        // Eingefroren ist „Name, Vorname“ in einem Feld, zusammengesetzt ergibt es immer denselben Text.
        $names = static fn(array $r): array => $r['frozen'] ? explode(', ', (string) $r['name'], 2) + [1 => ''] : [(string) $r['last_name'], (string) $r['first_name']];
        return array_map(static fn(array $r): array => [
            'coach_id' => (int) $r['id'],
            'last_name' => $names($r)[0],
            'first_name' => $names($r)[1],
            'active' => (bool) $r['active'],
            'is_me' => $myCoachId !== null && (int) $r['id'] === $myCoachId,
            'advance_cents' => (int) $r['advance_cents'],
            'confirmed_at' => self::iso($r['confirmed_at']),
            'confirmation' => $r['confirmation'] === null ? null : (string) $r['confirmation'],
            'confirmed_by_name' => $r['confirmed_by_name'] === null ? null : (string) $r['confirmed_by_name'],
        ], $st->fetchAll(PDO::FETCH_ASSOC));
    }

    /** Vorschuss eines Betreuers im Turnier. @return bool false, wenn der Betreuer nicht zum Turnier gehört */
    public function setAdvance(int $tournamentId, int $coachId, int $cents): bool
    {
        if ($this->coaches($tournamentId, null, $coachId) === []) {
            return false;
        }
        $this->pdo->prepare('UPDATE tournament_coaches SET advance_cents = ? WHERE tournament_id = ? AND coach_id = ?')
            ->execute([$cents, $tournamentId, $coachId]);
        return true;
    }

    /**
     * Eingaben für Settlement::compute (Plan 2b, Task 3).
     * @return array{participants: list<array>, expenses: list<array>, incomes: list<array>, coaches: list<array>}
     */
    public function settlementInputs(int $tournamentId): array
    {
        $participants = array_map(static fn(array $r): array => [
            'fee_case' => (string) $r['fee_case'],
            'fee_cents' => (int) $r['fee_cents'],
            'state' => $r['state'] === null ? null : (string) $r['state'],
        ], $this->participantRows('p.tournament_id = ?', [$tournamentId]));
        $expenses = array_map(static fn(array $e): array => [
            'amount_cents' => $e['amount_cents'],
            'payer_coach_id' => $e['payer_coach_id'],
            'payer_name' => $e['payer_name'],
        ], $this->expenses($tournamentId));
        $incomes = array_map(static fn(array $i): array => ['amount_cents' => $i['amount_cents']], $this->incomes($tournamentId));
        $coaches = array_map(static fn(array $c): array => [
            'coach_id' => $c['coach_id'],
            'name' => $c['last_name'] . ', ' . $c['first_name'],
            'advance_cents' => $c['advance_cents'],
        ], $this->coaches($tournamentId, null));
        return ['participants' => $participants, 'expenses' => $expenses, 'incomes' => $incomes, 'coaches' => $coaches];
    }

    /** Ersetzt die Betreuer; bleibende behalten Vorschuss und Bestätigung. @param list<int> $coachIds */
    public function setCoaches(int $id, array $coachIds): void
    {
        $current = $this->coachIds($id);
        foreach (array_diff($current, $coachIds) as $gone) {
            $this->pdo->prepare('DELETE FROM tournament_coaches WHERE tournament_id = ? AND coach_id = ?')->execute([$id, $gone]);
        }
        foreach (array_diff($coachIds, $current) as $new) {
            $this->pdo->prepare('INSERT INTO tournament_coaches (tournament_id, coach_id) VALUES (?, ?)')->execute([$id, $new]);
        }
    }

    /** @return array<int, bool> aktiv je bekannter Betreuer-ID */
    public function coachActive(array $coachIds): array
    {
        if ($coachIds === []) {
            return [];
        }
        $st = $this->pdo->prepare('SELECT id, active FROM coaches WHERE id IN ('
            . implode(', ', array_fill(0, count($coachIds), '?')) . ')');
        $st->execute(array_values($coachIds));
        return array_map(static fn($v): bool => (bool) $v, $st->fetchAll(PDO::FETCH_KEY_PAIR));
    }

    /** @return list<array<string, mixed>> Athleten nach Name, Vorname */
    public function participants(int $id, int $akYear): array
    {
        return array_map(fn(array $r): array => self::presentParticipant($r, $akYear),
            $this->participantRows('p.tournament_id = ?', [$id]));
    }

    public function participant(int $tournamentId, int $participantId, int $akYear): ?array
    {
        $rows = $this->participantRows('p.tournament_id = ? AND p.id = ?', [$tournamentId, $participantId]);
        return $rows === [] ? null : self::presentParticipant($rows[0], $akYear);
    }

    public function playerExists(int $playerId): bool
    {
        $st = $this->pdo->prepare('SELECT 1 FROM players WHERE id = ?');
        $st->execute([$playerId]);
        return $st->fetchColumn() !== false;
    }

    public function playerClubId(int $playerId): ?int
    {
        $st = $this->pdo->prepare('SELECT club_id FROM players WHERE id = ?');
        $st->execute([$playerId]);
        $v = $st->fetchColumn();
        return $v === false || $v === null ? null : (int) $v;
    }

    public function hasParticipant(int $tournamentId, int $playerId): bool
    {
        $st = $this->pdo->prepare('SELECT 1 FROM tournament_participants WHERE tournament_id = ? AND player_id = ?');
        $st->execute([$tournamentId, $playerId]);
        return $st->fetchColumn() !== false;
    }

    /** @param array{fee_case:string, fee_cents:int, fee_overridden:bool, fee_reason:?string} $fee */
    public function addParticipant(int $tournamentId, int $playerId, array $fee): int
    {
        $this->pdo->prepare('INSERT INTO tournament_participants (tournament_id, player_id, fee_case, fee_cents, fee_overridden, fee_reason)
            VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([$tournamentId, $playerId, $fee['fee_case'], $fee['fee_cents'], (int) $fee['fee_overridden'], $fee['fee_reason']]);
        return (int) $this->pdo->lastInsertId();
    }

    /** @param array{fee_case:string, fee_cents:int, fee_overridden:bool, fee_reason:?string} $fee */
    public function updateParticipant(int $participantId, array $fee): void
    {
        $this->pdo->prepare('UPDATE tournament_participants SET fee_case = ?, fee_cents = ?, fee_overridden = ?, fee_reason = ? WHERE id = ?')
            ->execute([$fee['fee_case'], $fee['fee_cents'], (int) $fee['fee_overridden'], $fee['fee_reason'], $participantId]);
    }

    public function removeParticipant(int $participantId): void
    {
        $this->pdo->prepare('DELETE FROM tournament_participants WHERE id = ?')->execute([$participantId]);
    }

    /** @return array<int, string> Fall je nicht überschriebenem Athleten (ID => fee_case) */
    public function computedCases(int $tournamentId): array
    {
        $st = $this->pdo->prepare('SELECT id, fee_case FROM tournament_participants WHERE tournament_id = ? AND fee_overridden = 0');
        $st->execute([$tournamentId]);
        return array_map('strval', $st->fetchAll(PDO::FETCH_KEY_PAIR));
    }

    public function setFee(int $participantId, int $cents): void
    {
        $this->pdo->prepare('UPDATE tournament_participants SET fee_cents = ? WHERE id = ?')->execute([$cents, $participantId]);
    }

    /** @return list<array{code:string, detail:string}> */
    public function warnings(int $id): array
    {
        $out = [];
        $rows = $this->participantRows('p.tournament_id = ?', [$id]);
        $st = $this->pdo->prepare(
            'SELECT c.player_id FROM tournament_coaches tc JOIN coaches c ON c.id = tc.coach_id
             WHERE tc.tournament_id = ? AND c.player_id IS NOT NULL'
        );
        $st->execute([$id]);
        $coachPlayers = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
        foreach ($rows as $r) {
            if (in_array((int) $r['player_id'], $coachPlayers, true)) {
                $out[] = ['code' => 'athlete_is_coach', 'detail' => $r['last_name'] . ', ' . $r['first_name']];
            }
        }
        // Eingefrorene Zeilen ändert eine Pflege des Vereins nicht mehr.
        $st = $this->pdo->prepare(
            'SELECT DISTINCT cl.name FROM tournament_participants p JOIN players pl ON pl.id = p.player_id
             JOIN clubs cl ON cl.id = pl.club_id
             WHERE p.tournament_id = ? AND cl.state IS NULL AND p.frozen_last_name IS NULL ORDER BY cl.name'
        );
        $st->execute([$id]);
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $detail) {
            $out[] = ['code' => 'club_without_state', 'detail' => (string) $detail];
        }
        // Zählt bei der Aufteilung nicht: weder abgesagt noch Gast, aber keinem Verein der Vereinsliste zugeordnet (Plan 2b).
        foreach ($rows as $r) {
            $missing = $r['frozen'] ? $r['state'] === null : $r['club_id'] === null;
            if ($missing && !in_array($r['fee_case'], ['cancel', 'guest'], true)) {
                $out[] = ['code' => 'no_state', 'detail' => $r['last_name'] . ', ' . $r['first_name']];
            }
        }
        return $out;
    }

    /** Felder einer Ausgabe, die über die Schnittstelle geändert werden können. */
    public const EXPENSE_FIELDS = ['spent_on', 'cost_item', 'description', 'amount_cents', 'payer_coach_id', 'foreign_note'];

    /**
     * Ausgaben nach Datum (ohne Datum zuletzt), dann ID. created_by bleibt für die Rechteprüfung des Aufrufers.
     * @return list<array<string, mixed>>
     */
    public function expenses(int $tournamentId, ?int $expenseId = null): array
    {
        $st = $this->pdo->prepare(
            "SELECT e.id, e.spent_on, e.cost_item, e.description, e.amount_cents, e.payer_coach_id,
                    CASE WHEN c.id IS NULL THEN NULL
                         ELSE COALESCE(e.frozen_payer_name, tc.frozen_name, CONCAT(c.last_name, ', ', c.first_name)) END AS payer_name,
                    e.foreign_note, u.name AS created_by_name, e.created_by
             FROM tournament_expenses e
             LEFT JOIN coaches c ON c.id = e.payer_coach_id
             LEFT JOIN tournament_coaches tc ON tc.tournament_id = e.tournament_id AND tc.coach_id = e.payer_coach_id
             LEFT JOIN users u ON u.id = e.created_by
             WHERE e.tournament_id = ?" . ($expenseId === null ? '' : ' AND e.id = ?') . '
             ORDER BY e.spent_on IS NULL, e.spent_on, e.id'
        );
        $st->execute($expenseId === null ? [$tournamentId] : [$tournamentId, $expenseId]);
        return array_map(static fn(array $r): array => [
            'id' => (int) $r['id'],
            'spent_on' => $r['spent_on'] === null ? null : (string) $r['spent_on'],
            'cost_item' => (string) $r['cost_item'],
            'description' => (string) $r['description'],
            'amount_cents' => (int) $r['amount_cents'],
            'payer_coach_id' => $r['payer_coach_id'] === null ? null : (int) $r['payer_coach_id'],
            'payer_name' => $r['payer_name'] === null ? null : (string) $r['payer_name'],
            'foreign_note' => $r['foreign_note'] === null ? null : (string) $r['foreign_note'],
            'created_by_name' => $r['created_by_name'] === null ? null : (string) $r['created_by_name'],
            'created_by' => $r['created_by'] === null ? null : (int) $r['created_by'],
        ], $st->fetchAll(PDO::FETCH_ASSOC));
    }

    /** @param array<string, mixed> $data geprüft, alle Felder aus EXPENSE_FIELDS */
    public function addExpense(int $tournamentId, array $data, ?int $createdBy): int
    {
        $cols = [...self::EXPENSE_FIELDS, 'tournament_id', 'created_by'];
        $values = [...array_map(static fn(string $f) => $data[$f], self::EXPENSE_FIELDS), $tournamentId, $createdBy];
        $this->pdo->prepare('INSERT INTO tournament_expenses (' . implode(', ', $cols) . ') VALUES ('
            . implode(', ', array_fill(0, count($cols), '?')) . ')')->execute($values);
        return (int) $this->pdo->lastInsertId();
    }

    /**
     * @param array<string, mixed> $data geprüft, nur Felder aus EXPENSE_FIELDS
     * @param array<string, mixed> $current gespeicherte Ausgabe
     * @return list<string> geänderte Felder
     */
    public function updateExpense(int $expenseId, array $data, array $current): array
    {
        $changed = array_values(array_filter(self::EXPENSE_FIELDS,
            static fn(string $f): bool => array_key_exists($f, $data) && $data[$f] !== $current[$f]));
        if ($changed !== []) {
            $set = implode(', ', array_map(static fn(string $f): string => $f . ' = ?', $changed));
            if (in_array('payer_coach_id', $changed, true)) {
                $set .= ', frozen_payer_name = NULL'; // gehört zum bisherigen Zahler
            }
            $values = array_map(static fn(string $f) => $data[$f], $changed);
            $this->pdo->prepare('UPDATE tournament_expenses SET ' . $set . ' WHERE id = ?')->execute([...$values, $expenseId]);
        }
        return $changed;
    }

    public function removeExpense(int $expenseId): void
    {
        $this->pdo->prepare('DELETE FROM tournament_expenses WHERE id = ?')->execute([$expenseId]);
    }

    /** Felder einer sonstigen Einnahme, die über die Schnittstelle geändert werden können (Plan 2b, Task 2). */
    public const INCOME_FIELDS = ['description', 'amount_cents'];

    /** @return list<array{id:int, description:string, amount_cents:int, created_by_name:?string}> nach id */
    public function incomes(int $tournamentId, ?int $incomeId = null): array
    {
        $st = $this->pdo->prepare(
            'SELECT i.id, i.description, i.amount_cents, u.name AS created_by_name
             FROM tournament_incomes i LEFT JOIN users u ON u.id = i.created_by
             WHERE i.tournament_id = ?' . ($incomeId === null ? '' : ' AND i.id = ?') . ' ORDER BY i.id'
        );
        $st->execute($incomeId === null ? [$tournamentId] : [$tournamentId, $incomeId]);
        return array_map(static fn(array $r): array => [
            'id' => (int) $r['id'],
            'description' => (string) $r['description'],
            'amount_cents' => (int) $r['amount_cents'],
            'created_by_name' => $r['created_by_name'] === null ? null : (string) $r['created_by_name'],
        ], $st->fetchAll(PDO::FETCH_ASSOC));
    }

    /** @param array{description:string, amount_cents:int} $data geprüft */
    public function addIncome(int $tournamentId, array $data, ?int $createdBy): int
    {
        $this->pdo->prepare('INSERT INTO tournament_incomes (tournament_id, description, amount_cents, created_by) VALUES (?, ?, ?, ?)')
            ->execute([$tournamentId, $data['description'], $data['amount_cents'], $createdBy]);
        return (int) $this->pdo->lastInsertId();
    }

    /**
     * @param array<string, mixed> $data geprüft, nur Felder aus INCOME_FIELDS
     * @param array<string, mixed> $current gespeicherte Einnahme
     * @return list<string> geänderte Felder
     */
    public function updateIncome(int $incomeId, array $data, array $current): array
    {
        $changed = array_values(array_filter(self::INCOME_FIELDS,
            static fn(string $f): bool => array_key_exists($f, $data) && $data[$f] !== $current[$f]));
        if ($changed !== []) {
            $set = implode(', ', array_map(static fn(string $f): string => $f . ' = ?', $changed));
            $values = array_map(static fn(string $f) => $data[$f], $changed);
            $this->pdo->prepare('UPDATE tournament_incomes SET ' . $set . ' WHERE id = ?')->execute([...$values, $incomeId]);
        }
        return $changed;
    }

    public function removeIncome(int $incomeId): void
    {
        $this->pdo->prepare('DELETE FROM tournament_incomes WHERE id = ?')->execute([$incomeId]);
    }

    /**
     * Die eine Abfrage für Anzeige, Aufteilung, Warnungen, Einfrieren und Export.
     * @return list<array<string, mixed>>
     */
    public function participantRows(string $where, array $args): array
    {
        $field = static fn(string $live, string $name): string => "IF(p.frozen_last_name IS NULL, $live, p.frozen_$name) AS $name";
        $st = $this->pdo->prepare(
            'SELECT p.id, p.player_id, p.frozen_last_name IS NOT NULL AS frozen, p.frozen_ak, '
            . implode(', ', [
                $field('pl.club_id', 'club_id'), $field('pl.last_name', 'last_name'), $field('pl.first_name', 'first_name'),
                $field("NULLIF(COALESCE(cl.name, pl.club_name), '')", 'club_name'), $field("NULLIF(cl.short, '')", 'club_short'),
                $field('cl.state', 'state'), $field('cl.member_no', 'member_no'), $field('pl.nuliga_id', 'nuliga_id'),
                $field('pl.gender', 'gender'), $field('pl.birth_year', 'birth_year'), $field('pl.roster_status', 'roster_status'),
            ]) . ",
                    p.fee_case, p.fee_cents, p.fee_overridden, p.fee_reason
             FROM tournament_participants p
             JOIN players pl ON pl.id = p.player_id
             LEFT JOIN clubs cl ON cl.id = pl.club_id
             WHERE $where ORDER BY last_name, first_name, p.id"
        );
        $st->execute($args);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @param array<string, mixed> $r */
    private static function presentParticipant(array $r, int $akYear): array
    {
        $birthYear = $r['birth_year'] === null ? null : (int) $r['birth_year'];
        $ak = $r['frozen'] ? (string) $r['frozen_ak'] : AgeClass::for($birthYear === null ? null : (string) $birthYear, $akYear);
        return [
            'id' => (int) $r['id'],
            'player_id' => (int) $r['player_id'],
            'last_name' => (string) $r['last_name'],
            'first_name' => (string) $r['first_name'],
            'club_name' => $r['club_name'] === null ? null : (string) $r['club_name'],
            'club_short' => $r['club_short'] === null ? null : (string) $r['club_short'],
            'state' => $r['state'] === null ? null : (string) $r['state'],
            'gender' => $r['gender'] === null ? null : (string) $r['gender'],
            'birth_year' => $birthYear,
            'ak' => $ak === '' ? null : $ak,
            'roster_status' => $r['roster_status'] === null ? null : (string) $r['roster_status'],
            'fee_case' => (string) $r['fee_case'],
            'attended' => Fee::attended((string) $r['fee_case']),
            'fee_cents' => (int) $r['fee_cents'],
            'fee_overridden' => (bool) $r['fee_overridden'],
            'fee_reason' => $r['fee_reason'] === null ? null : (string) $r['fee_reason'],
        ];
    }

    /** Zeit aus der Datenbank (UTC) als ISO-Zeit. */
    private static function iso(?string $time): ?string
    {
        return $time === null ? null : str_replace(' ', 'T', $time) . 'Z';
    }

    /** @return array<int, list<int>> Turnier zu seinen Betreuern */
    public function coachIdsByTournament(): array
    {
        $out = [];
        foreach ($this->pdo->query('SELECT tournament_id, coach_id FROM tournament_coaches ORDER BY coach_id')->fetchAll(PDO::FETCH_NUM) as [$t, $c]) {
            $out[(int) $t][] = (int) $c;
        }
        return $out;
    }
}
