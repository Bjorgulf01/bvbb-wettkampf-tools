<?php
declare(strict_types=1);

use App\Domain\NetxpExport;

/** Export für netXP ohne Datenbank (Plan 2c, Task 4; Entwurf 8.10). Alle Namen erfunden. */
$tournament = ['title' => 'A-RLT U11/U13', 'place' => 'Friedrichsdorf', 'start_date' => '2026-02-27', 'end_date' => '2026-03-01'];
$p = static fn(int $id, string $last, int $cents, string $case = 'normal', array $extra = []): array => $extra + [
    'player_id' => $id, 'last_name' => $last, 'first_name' => 'Ada', 'nuliga_id' => null, 'club_name' => 'SV Übungsheim', 'member_no' => '08-0001',
    'fee_case' => $case, 'fee_cents' => $cents];
$header = 'Name;SpielerID;Verein;Konkurrenzen;Total;Vereinsmatching.Verein;Vereinsmatching.Vereins ID';

return [
    'Kopfzeile und Zeile: Bytes genau' => function () use ($tournament, $p, $header): void {
        $rows = NetxpExport::rows($tournament, [$p(1, 'Ärmel', 1200, 'normal', ['nuliga_id' => '08-000001'])], 'netxp');
        assertSame([['player_id' => 1, 'name' => 'Ärmel, Ada', 'player_no' => '08-000001', 'club' => 'SV Übungsheim',
            'contest' => 'A-RLT U11/U13 Friedrichsdorf 27.02.–01.03.2026', 'total_cents' => 1200, 'member_no' => '08-0001', 'attended' => true]], $rows);
        assertSame("\xEF\xBB\xBF$header\r\nÄrmel, Ada;08-000001;SV Übungsheim;A-RLT U11/U13 Friedrichsdorf 27.02.–01.03.2026;12,00;SV Übungsheim;08-0001\r\n",
            NetxpExport::csv($rows));
    },
    'Friedrichsdorf: neun Zeilen, zusammen 843,50 €' => function () use ($tournament, $p): void {
        $cents = [[15000, 'normal'], [15000, 'normal'], [15000, 'normal'], [15000, 'normal'], [3000, 'special'], [2250, 'special'], [7500, 'special'], [7500, 'special'], [4100, 'cancel']];
        $rows = NetxpExport::rows($tournament, array_map(static fn(array $c, int $i): array => $p($i + 1, "Name$i", $c[0], $c[1]), $cents, array_keys($cents)), 'netxp');
        assertSame([9, 84350], [count($rows), array_sum(array_column($rows, 'total_cents'))]);
        $last = explode("\r\n", NetxpExport::csv($rows))[9];
        assertSame('Name8, Ada;;SV Übungsheim;A-RLT U11/U13 Friedrichsdorf 27.02.–01.03.2026 (Absage);41,00;SV Übungsheim;08-0001', $last);
        assertSame([true, false], [$rows[0]['attended'], $rows[8]['attended']]);
    },
    'Fall in Klammern, Beträge ohne Tausenderpunkt, 0 € fehlt' => function () use ($tournament, $p): void {
        $rows = NetxpExport::rows($tournament, [$p(1, 'A', 0), $p(2, 'B', 123405, 'sibling'), $p(3, 'C', 5, 'special')], 'netxp');
        assertSame([2, 3], array_column($rows, 'player_id'));
        $lines = explode("\r\n", NetxpExport::csv($rows));
        assertTrue(str_contains($lines[1], '2026 (Geschwisterkind);1234,05;'));
        assertTrue(str_contains($lines[2], '2026 (Sonderregelung);0,05;'));
    },
    'Gast nur in guests, Vereins-ID leer' => function () use ($tournament, $p): void {
        $list = [$p(1, 'A', 1000), $p(2, 'Gast', 2000, 'guest'), $p(3, 'Gratis', 0, 'guest')];
        assertSame([1], array_column(NetxpExport::rows($tournament, $list, 'netxp'), 'player_id'));
        $rows = NetxpExport::rows($tournament, $list, 'guests');
        assertSame([[2, null]], array_map(static fn(array $r): array => [$r['player_id'], $r['member_no']], $rows));
        assertTrue(str_ends_with(NetxpExport::csv($rows), '(anderer Landesverband);20,00;SV Übungsheim;' . "\r\n"));
    },
    'Semikolon, Anführungszeichen und Umlaute (Review Focus 5)' => function () use ($tournament, $p): void {
        $rows = NetxpExport::rows($tournament, [$p(1, 'Müller; "Mo"', 100, 'normal', ['club_name' => "Zeile\r\nzwei"])], 'netxp');
        assertTrue(str_contains(NetxpExport::csv($rows), "\r\n\"Müller; \"\"Mo\"\", Ada\";;\"Zeile\r\nzwei\";A-RLT"));
    },
    'Termin: ein Tag, Jahreswechsel' => function () use ($p): void {
        $contest = static fn(string $from, string $to): string => NetxpExport::rows(['title' => 'T', 'place' => 'O', 'start_date' => $from, 'end_date' => $to], [$p(1, 'A', 1)], 'netxp')[0]['contest'];
        assertSame('T O 05.04.2026', $contest('2026-04-05', '2026-04-05'));
        assertSame('T O 30.12.2026–02.01.2027', $contest('2026-12-30', '2027-01-02'));
    },
    'Dateiname' => function (): void {
        $t = ['start_date' => '2026-02-27', 'place' => 'Köln / Süd: "Halle" 2'];
        assertSame('netXP_2026-02-27_Köln-Süd-Halle-2.csv', NetxpExport::filename($t, 'netxp'));
        assertSame('Gastspieler_2026-02-27_Köln-Süd-Halle-2.csv', NetxpExport::filename($t, 'guests'));
        assertSame('netXP_2026-02-27.csv', NetxpExport::filename(['place' => '???'] + $t, 'netxp'));
    },
    'Änderungen seit dem Export' => function () use ($tournament, $p): void {
        $rows = static fn(array ...$list): array => NetxpExport::rows($tournament, $list, 'netxp');
        $old = $rows($p(1, 'A', 6000), $p(2, 'B', 5000), $p(3, 'C', 4000), $p(4, 'D', 3000));
        assertSame([], NetxpExport::changes($old, $rows($p(4, 'Umbenannt', 3000), $p(3, 'C', 4000), $p(2, 'B', 5000), $p(1, 'A', 6000)), 'netxp'));
        $brief = static fn(array $c): array => [$c['name'], $c['old_cents'], $c['new_cents'], $c['old_attended'], $c['new_attended']];
        assertSame([
            ['A, Ada', 6000, 3000, true, true],
            ['B, Ada', 5000, null, true, null],
            ['D, Ada', 3000, 3000, true, false],
            ['E, Ada', null, 100, null, true],
        ], array_map($brief, NetxpExport::changes($old, $rows($p(1, 'A', 3000), $p(3, 'C', 4000), $p(4, 'D', 3000, 'cancel'), $p(5, 'E', 100)), 'netxp')));
    },
    'Anderer Verein oder andere Vereinsnummer seit dem Export' => function () use ($tournament, $p): void {
        $rows = static fn(string $kind, array ...$list): array => NetxpExport::rows($tournament, $list, $kind);
        $old = $rows('netxp', $p(1, 'A', 100), $p(2, 'B', 100), $p(3, 'C', 100), $p(4, 'D', 100));
        $new = $rows('netxp', $p(1, 'A', 100, 'normal', ['member_no' => '08-0010']), $p(2, 'B', 100, 'normal', ['club_name' => 'BC Musterstadt', 'member_no' => '08-0002']),
            $p(3, 'C', 100, 'normal', ['club_name' => 'SV Übungsheim 1920']), $p(4, 'D', 100, 'normal', ['club_name' => null, 'member_no' => null]));
        $changes = NetxpExport::changes($old, $new, 'netxp');
        assertSame([
            ['A, Ada', 'SV Übungsheim', 'SV Übungsheim', '08-0001', '08-0010'],
            ['B, Ada', 'SV Übungsheim', 'BC Musterstadt', '08-0001', '08-0002'],
            ['D, Ada', 'SV Übungsheim', null, '08-0001', null],
        ], array_map(static fn(array $c): array => [$c['name'], $c['old_club'], $c['new_club'], $c['old_member_no'], $c['new_member_no']], $changes),
            'nur umbenannt, gleiche Nummer: kein Hinweis');
        assertSame(['kind', 'name', 'old_cents', 'new_cents', 'old_attended', 'new_attended', 'old_club', 'new_club', 'old_member_no', 'new_member_no'], array_keys($changes[0]));
        $guest = static fn(string $club): array => $rows('guests', $p(1, 'A', 100, 'guest', ['club_name' => $club]));
        assertSame([], NetxpExport::changes($guest('TV Anderswo'), $guest('TV Anderswo'), 'guests'));
        assertSame(1, count(NetxpExport::changes($guest('TV Anderswo'), $guest('TV Nirgendwo'), 'guests')), 'Gäste haben keine Nummer, hier zählt der Name');
    },
];
