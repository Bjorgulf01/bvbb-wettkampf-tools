<?php
declare(strict_types=1);

namespace App\Domain;

/**
 * CSV für netXP und die Liste der Gastspieler (Plan 2c, Task 4; Entwurf 8.10), ohne Datenbank.
 * Format: UTF-8 mit BOM, Semikolon, CRLF, Beträge mit Dezimalkomma ohne Tausenderpunkt.
 */
final class NetxpExport
{
    public const KINDS = ['netxp', 'guests'];

    private const HEADER = ['Name', 'SpielerID', 'Verein', 'Konkurrenzen', 'Total', 'Vereinsmatching.Verein', 'Vereinsmatching.Vereins ID'];
    private const CASE_LABELS = ['sibling' => 'Geschwisterkind', 'cancel' => 'Absage', 'guest' => 'anderer Landesverband', 'special' => 'Sonderregelung'];

    /**
     * Athleten mit einem Betrag über 0 €. Gäste stehen nur in guests und haben dort keine Vereinsnummer.
     * @param array<string, mixed> $tournament title, place, start_date, end_date
     * @param list<array<string, mixed>> $participants Zeilen aus TournamentRepo::participantRows()
     * @return list<array{player_id: int, name: string, player_no: ?string, club: ?string, contest: string, total_cents: int, member_no: ?string, attended: bool}>
     */
    public static function rows(array $tournament, array $participants, string $kind): array
    {
        $contest = $tournament['title'] . ' ' . $tournament['place'] . ' ' . self::term($tournament['start_date'], $tournament['end_date']);
        $rows = [];
        foreach ($participants as $p) {
            $case = (string) $p['fee_case'];
            if ((int) $p['fee_cents'] <= 0 || ($case === 'guest') !== ($kind === 'guests')) {
                continue;
            }
            $rows[] = [
                'player_id' => (int) $p['player_id'],
                'name' => $p['last_name'] . ', ' . $p['first_name'],
                'player_no' => $p['nuliga_id'],
                'club' => $p['club_name'],
                'contest' => $contest . (isset(self::CASE_LABELS[$case]) ? ' (' . self::CASE_LABELS[$case] . ')' : ''),
                'total_cents' => (int) $p['fee_cents'],
                'member_no' => $kind === 'guests' ? null : $p['member_no'],
                'attended' => Fee::attended($case),
            ];
        }
        return $rows;
    }

    /** @param list<array<string, mixed>> $rows aus rows() */
    public static function csv(array $rows): string
    {
        $lines = [self::HEADER];
        foreach ($rows as $r) {
            $lines[] = [$r['name'], $r['player_no'], $r['club'], $r['contest'], self::amount($r['total_cents']), $r['club'], $r['member_no']];
        }
        return "\xEF\xBB\xBF" . implode('', array_map(
            static fn(array $line): string => implode(';', array_map(self::field(...), $line)) . "\r\n",
            $lines
        ));
    }

    /** @param array<string, mixed> $tournament start_date, place */
    public static function filename(array $tournament, string $kind): string
    {
        $place = trim((string) preg_replace('/[^\p{L}\p{M}\p{N}]+/u', '-', (string) $tournament['place']), '-');
        return ($kind === 'guests' ? 'Gastspieler' : 'netXP') . '_' . $tournament['start_date'] . ($place === '' ? '' : '_' . $place) . '.csv';
    }

    /**
     * Was sich seit dem Export geändert hat: Betrag, Teilnahme, Verein, Athlet dazu oder weg (null heißt „nicht dabei“).
     * Für netXP zählt beim Verein die Nummer, eine bloße Umbenennung ist keine Änderung. Gäste haben keine, dort zählt der Name.
     * @param list<array<string, mixed>> $old exportierte Zeilen
     * @param list<array<string, mixed>> $new Zeilen, die ein Export jetzt enthielte
     * @return list<array{kind: string, name: string, old_cents: ?int, new_cents: ?int, old_attended: ?bool, new_attended: ?bool,
     *     old_club: ?string, new_club: ?string, old_member_no: ?string, new_member_no: ?string}>
     */
    public static function changes(array $old, array $new, string $kind): array
    {
        $old = array_column($old, null, 'player_id');
        $new = array_column($new, null, 'player_id');
        $out = [];
        foreach ($old + $new as $id => $row) {
            [$before, $after] = [$old[$id] ?? null, $new[$id] ?? null];
            $change = [
                'kind' => $kind,
                'name' => $row['name'],
                'old_cents' => $before['total_cents'] ?? null,
                'new_cents' => $after['total_cents'] ?? null,
                'old_attended' => $before['attended'] ?? null,
                'new_attended' => $after['attended'] ?? null,
                'old_club' => $before['club'] ?? null,
                'new_club' => $after['club'] ?? null,
                'old_member_no' => $before['member_no'] ?? null,
                'new_member_no' => $after['member_no'] ?? null,
            ];
            $club = $kind === 'guests' ? 'club' : 'member_no';
            if ($change['old_cents'] !== $change['new_cents'] || $change['old_attended'] !== $change['new_attended']
                || $change["old_$club"] !== $change["new_$club"]) {
                $out[] = $change;
            }
        }
        return $out;
    }

    /** Termin wie formatTerm() in public/js/money.js: 27.02.–01.03.2026. */
    private static function term(string $start, string $end): string
    {
        [$y1, $m1, $d1] = explode('-', $start);
        [$y2, $m2, $d2] = explode('-', $end);
        return ($start === $end ? '' : "$d1.$m1." . ($y1 === $y2 ? '' : $y1) . '–') . "$d2.$m2.$y2";
    }

    private static function amount(int $cents): string
    {
        return sprintf('%d,%02d', intdiv($cents, 100), $cents % 100);
    }

    private static function field(?string $value): string
    {
        $value ??= '';
        return preg_match('/[;"\r\n]/', $value) === 1 ? '"' . str_replace('"', '""', $value) . '"' : $value;
    }
}
