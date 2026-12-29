<?php
declare(strict_types=1);

namespace App\Repo;

use App\Domain\AgeClass;
use App\Domain\TournamentInput;
use PDO;

/**
 * Bestätigungen, Einfrieren und Prüfvermerke (Plan 2c, Task 3; Entwurf 8.8, 8.9 und 8.15).
 * Alle ändernden Methoden laufen in der Transaktion des Aufrufers, nachdem er das Turnier gesperrt hat.
 */
final class TournamentFlowRepo
{
    private const FROZEN = ['last_name', 'first_name', 'club_id', 'club_name', 'club_short', 'state', 'member_no', 'nuliga_id', 'gender',
        'birth_year', 'ak', 'roster_status'];

    public function __construct(private PDO $pdo, private TournamentRepo $tournaments)
    {
    }

    /** @return array<int, ?string> Betreuer => 'submitted', 'none' oder null */
    public function confirmations(int $id): array
    {
        $st = $this->pdo->prepare('SELECT coach_id, confirmation FROM tournament_coaches WHERE tournament_id = ? ORDER BY coach_id');
        $st->execute([$id]);
        return $st->fetchAll(PDO::FETCH_KEY_PAIR);
    }

    /** @param ?string $at UTC, JJJJ-MM-TT hh:mm:ss */
    public function confirm(int $id, int $coachId, ?string $confirmation, ?string $at, ?int $userId): void
    {
        $this->pdo->prepare('UPDATE tournament_coaches SET confirmation = ?, confirmed_at = ?, confirmed_by = ? WHERE tournament_id = ? AND coach_id = ?')
            ->execute([$confirmation, $at, $userId, $id, $coachId]);
    }

    /**
     * Betreuer mit Vorschuss oder Auslagen: als Zahler eingetragen oder von ihrem Konto angelegt.
     * @return list<int>
     */
    public function coachesWithExpenses(int $id): array
    {
        $st = $this->pdo->prepare(
            'SELECT tc.coach_id FROM tournament_coaches tc JOIN coaches c ON c.id = tc.coach_id
             WHERE tc.tournament_id = ? AND (tc.advance_cents <> 0 OR EXISTS (SELECT 1 FROM tournament_expenses e
                 WHERE e.tournament_id = tc.tournament_id AND (e.payer_coach_id = tc.coach_id OR e.created_by = c.user_id)))'
        );
        $st->execute([$id]);
        return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
    }

    /** @return list<int> Betreuer des Turniers, denen diese Ausgabe zugerechnet wird (wie coachesWithExpenses) */
    public function expenseCoaches(int $id, int $expenseId): array
    {
        $st = $this->pdo->prepare(
            'SELECT tc.coach_id FROM tournament_expenses e JOIN tournament_coaches tc ON tc.tournament_id = e.tournament_id
             JOIN coaches c ON c.id = tc.coach_id
             WHERE e.tournament_id = ? AND e.id = ? AND (e.payer_coach_id = tc.coach_id OR e.created_by = c.user_id)'
        );
        $st->execute([$id, $expenseId]);
        return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
    }

    /**
     * Kopiert Athleten, Betreuer und Zahler ins Turnier. Schon eingefrorene Zeilen bleiben, wie sie sind.
     * Geschrieben werden die gelesenen Werte, damit genau das einfriert, was gerade geprüft wurde.
     * @param array<string, mixed> $t aus TournamentRepo::lock()
     */
    public function freeze(array $t): void
    {
        $akYear = TournamentInput::akYear($t['start_date']);
        $st = $this->pdo->prepare('UPDATE tournament_participants SET '
            . implode(', ', array_map(static fn(string $f): string => "frozen_$f = ?", self::FROZEN)) . ' WHERE id = ?');
        foreach ($this->tournaments->participantRows('p.tournament_id = ? AND p.frozen_last_name IS NULL', [$t['id']]) as $r) {
            $r['ak'] = self::ageClass($r['birth_year'], $akYear);
            $st->execute([...array_map(static fn(string $f) => $r[$f], self::FROZEN), $r['id']]);
        }
        $st = $this->pdo->prepare('UPDATE tournament_coaches SET frozen_name = ? WHERE tournament_id = ? AND coach_id = ? AND frozen_name IS NULL');
        foreach ($this->tournaments->coaches($t['id'], null) as $c) {
            $st->execute([$c['last_name'] . ', ' . $c['first_name'], $t['id'], $c['coach_id']]);
        }
        $st = $this->pdo->prepare('UPDATE tournament_expenses SET frozen_payer_name = ? WHERE id = ? AND frozen_payer_name IS NULL');
        foreach ($this->tournaments->expenses($t['id']) as $e) {
            if ($e['payer_name'] !== null) {
                $st->execute([$e['payer_name'], $e['id']]);
            }
        }
    }

    /** AK eingefrorener Athleten nach einem anderen Turnierjahr, aus dem eingefrorenen Jahrgang. */
    public function refreshAgeClasses(int $id, int $akYear): void
    {
        $st = $this->pdo->prepare('UPDATE tournament_participants SET frozen_ak = ? WHERE id = ?');
        foreach ($this->tournaments->participantRows('p.tournament_id = ? AND p.frozen_last_name IS NOT NULL', [$id]) as $r) {
            $st->execute([self::ageClass($r['birth_year'], $akYear), $r['id']]);
        }
    }

    /** Zur Prüfung → Geprüft. @param string $at UTC */
    public function check(int $id, ?int $userId, string $name, string $at): void
    {
        $this->pdo->prepare("UPDATE tournaments SET status = 'checked', reviewed_by = ?, reviewed_name = ?, reviewed_at = ?, return_comment = NULL WHERE id = ?")
            ->execute([$userId, $name, $at, $id]);
    }

    /**
     * Zur Prüfung → In Abrechnung. Das Einfrieren wird nur vor der ersten Prüfung aufgehoben: Bei einer korrigierten
     * Fassung bleiben die Daten der ersten Prüfung, sonst änderte ein Vereinswechsel die Aufteilung (Entwurf 8.15).
     */
    public function returnToAccounting(int $id, string $comment, bool $unfreeze): void
    {
        $this->pdo->prepare("UPDATE tournaments SET status = 'accounting', return_comment = ? WHERE id = ?")->execute([$comment, $id]);
        $this->clearConfirmations($id);
        if ($unfreeze) {
            $this->pdo->prepare('UPDATE tournament_participants SET '
                . implode(', ', array_map(static fn(string $f): string => "frozen_$f = NULL", self::FROZEN)) . ' WHERE tournament_id = ?')->execute([$id]);
            $this->pdo->prepare('UPDATE tournament_coaches SET frozen_name = NULL WHERE tournament_id = ?')->execute([$id]);
            $this->pdo->prepare('UPDATE tournament_expenses SET frozen_payer_name = NULL WHERE tournament_id = ?')->execute([$id]);
        }
    }

    /** Geprüft → In Abrechnung als nächste Fassung. Eingefrorenes bleibt. */
    public function reopen(int $id, string $comment): void
    {
        // MariaDB weist von links nach rechts zu: replaced_checked_at vor reviewed_at.
        $this->pdo->prepare("UPDATE tournaments SET status = 'accounting', revision = revision + 1, replaced_checked_at = reviewed_at,
            reviewed_by = NULL, reviewed_name = NULL, reviewed_at = NULL, return_comment = ? WHERE id = ?")->execute([$comment, $id]);
        $this->clearConfirmations($id);
    }

    private function clearConfirmations(int $id): void
    {
        $this->pdo->prepare('UPDATE tournament_coaches SET confirmation = NULL, confirmed_at = NULL, confirmed_by = NULL WHERE tournament_id = ?')->execute([$id]);
    }

    private static function ageClass(mixed $birthYear, int $akYear): ?string
    {
        $ak = AgeClass::for($birthYear === null ? null : (string) $birthYear, $akYear);
        return $ak === '' ? null : $ak;
    }
}
