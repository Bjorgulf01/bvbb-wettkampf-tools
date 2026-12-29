<?php
declare(strict_types=1);

use App\Domain\Settlement;

/** Athlet für compute(): Fall, Betrag, Bundesland. */
function stl_p(string $case, int $cents, ?string $state): array
{
    return ['fee_case' => $case, 'fee_cents' => $cents, 'state' => $state];
}

/** Ausgabe für compute(). */
function stl_e(int $cents, ?int $payer = null, ?string $name = null): array
{
    return ['amount_cents' => $cents, 'payer_coach_id' => $payer, 'payer_name' => $name];
}

/** Beispiel Friedrichsdorf (Design 9), alle Namen erfunden. */
function stl_friedrichsdorf(): array
{
    $participants = [
        stl_p('normal', 15000, 'BER'), stl_p('normal', 15000, 'BER'), stl_p('normal', 15000, 'BER'),
        stl_p('normal', 15000, 'BRA'),
        stl_p('special', 3000, 'BER'), stl_p('special', 2250, 'BER'),
        stl_p('special', 7500, 'BER'), stl_p('special', 7500, 'BER'),
        stl_p('cancel', 4100, 'BER'),
    ];
    $expenses = array_map(static fn(int $c): array => stl_e($c),
        [83200, 17560, 18085, 2740, 400, 9660, 10442, 490, 274, 365, 1355, 770]);
    $expenses[] = stl_e(520, 2, 'Glimmer, Jost');
    $coaches = [
        ['coach_id' => 1, 'name' => 'Strößel, Maja', 'advance_cents' => 0],
        ['coach_id' => 2, 'name' => 'Glimmer, Jost', 'advance_cents' => 0],
    ];
    return [$participants, $expenses, [], $coaches];
}

/** Berlin + Brandenburg = Gesamt in jeder Zeile der Aufteilung. */
function stl_assert_balanced(?array $split): void
{
    assertTrue($split !== null, 'Aufteilung erwartet');
    foreach (['expenses', 'income', 'subsidy'] as $row) {
        assertSame($split[$row]['total'], $split[$row]['ber'] + $split[$row]['bra'], $row . ' geht nicht auf');
    }
}

return [
    'Friedrichsdorf: Köpfe ohne Absage (Design 9)' => function (): void {
        $r = Settlement::compute(...stl_friedrichsdorf());
        assertSame(['ber' => 7, 'bra' => 1, 'total' => 8, 'cancelled' => 1, 'guests' => 0, 'no_state' => 0], $r['heads']);
    },
    'Friedrichsdorf: Summen' => function (): void {
        $r = Settlement::compute(...stl_friedrichsdorf());
        assertSame(['total' => 145861, 'card' => 145341], $r['expenses']);
        assertSame(['fees' => 84350, 'other' => 0, 'total' => 84350], $r['income']);
        assertSame(61511, $r['subsidy_cents']);
    },
    'Friedrichsdorf: Aufteilung Berlin/Brandenburg (Referenzwerte CLAUDE.md)' => function (): void {
        $r = Settlement::compute(...stl_friedrichsdorf());
        assertSame([
            'expenses' => ['total' => 145861, 'ber' => 127628, 'bra' => 18233],
            'income' => ['total' => 84350, 'ber' => 73806, 'bra' => 10544],
            'subsidy' => ['total' => 61511, 'ber' => 53822, 'bra' => 7689],
        ], $r['split']);
        stl_assert_balanced($r['split']);
    },
    'Friedrichsdorf: Erstattung 5,20 € an Glimmer, Strößel 0' => function (): void {
        $r = Settlement::compute(...stl_friedrichsdorf());
        assertSame([
            ['coach_id' => 2, 'name' => 'Glimmer, Jost', 'is_coach' => true, 'expenses_cents' => 520, 'advance_cents' => 0, 'balance_cents' => 520],
            ['coach_id' => 1, 'name' => 'Strößel, Maja', 'is_coach' => true, 'expenses_cents' => 0, 'advance_cents' => 0, 'balance_cents' => 0],
        ], $r['reimbursements']);
    },
    'share rundet kaufmännisch, ohne Vorzeichen (Review Focus 1)' => function (): void {
        assertSame(33, Settlement::share(100, 1, 3));
        assertSame(67, Settlement::share(100, 2, 3));
        assertSame(1, Settlement::share(1, 1, 2), '0,5 aufgerundet');
        assertSame(-33, Settlement::share(-100, 1, 3));
        assertSame(-1, Settlement::share(-1, 1, 2), '-0,5 ergibt -1');
        assertSame(0, Settlement::share(0, 1, 3));
        assertSame(100, Settlement::share(100, 3, 3));
    },
    'share: Gesamt 0 oder ungültiger Teil ergibt InvalidArgumentException' => function (): void {
        foreach ([[100, 0, 0], [100, 1, -1], [100, -1, 3], [100, 4, 3]] as [$a, $p, $t]) {
            $thrown = false;
            try {
                Settlement::share($a, $p, $t);
            } catch (InvalidArgumentException) {
                $thrown = true;
            }
            assertTrue($thrown, "share($a, $p, $t)");
        }
    },
    'Aufteilung geht auf: 100 Cent bei 1 BER und 2 BRA, 1 Cent bei 1 und 1, -100 (Review Focus 1)' => function (): void {
        $p = [stl_p('normal', 0, 'BER'), stl_p('normal', 0, 'BRA'), stl_p('normal', 0, 'BRA')];
        $r = Settlement::compute($p, [stl_e(100)], [], []);
        assertSame(['total' => 100, 'ber' => 33, 'bra' => 67], $r['split']['expenses']);
        stl_assert_balanced($r['split']);
        $r = Settlement::compute([stl_p('normal', 0, 'BER'), stl_p('normal', 0, 'BRA')], [stl_e(1)], [], []);
        assertSame(['total' => 1, 'ber' => 1, 'bra' => 0], $r['split']['expenses']);
        stl_assert_balanced($r['split']);
        $r = Settlement::compute($p, [stl_e(-100)], [], []);
        assertSame(['total' => -100, 'ber' => -33, 'bra' => -67], $r['split']['expenses']);
        stl_assert_balanced($r['split']);
    },
    'Aufteilung geht für viele Beträge auf' => function (): void {
        $p = [stl_p('normal', 1234, 'BER'), stl_p('sibling', 999, 'BRA'), stl_p('normal', 1, 'BER'), stl_p('normal', 7, 'BRA'),
            stl_p('normal', 3, 'BRA'), stl_p('normal', 5, 'BER'), stl_p('normal', 11, 'BRA')];
        foreach ([1, 2, 3, 7, 99, 100, 101, 12345, -1, -7, -12345, 10000000] as $cents) {
            $r = Settlement::compute($p, [stl_e($cents)], [['amount_cents' => -$cents + 3]], []);
            stl_assert_balanced($r['split']);
        }
    },
    'kein zählender Kopf: split null, keine Ausnahme (Review Focus 2)' => function (): void {
        $r = Settlement::compute([stl_p('cancel', 7500, 'BER'), stl_p('guest', 18000, null)], [stl_e(5000)], [], []);
        assertSame(null, $r['split']);
        assertSame(0, $r['heads']['total']);
        assertSame(1, $r['heads']['cancelled']);
        assertSame(1, $r['heads']['guests']);
        assertSame(25500, $r['income']['fees'], 'Absage und Gast zahlen trotzdem');
        assertSame(5000 - 25500, $r['subsidy_cents']);
    },
    'mode: split, bvbb oder blocked (Entwurf 8.15)' => function (): void {
        $mode = static fn(array ...$p): string => Settlement::compute($p, [stl_e(5000)], [], [])['mode'];
        assertSame('split', Settlement::compute(...stl_friedrichsdorf())['mode']);
        assertSame('split', $mode(stl_p('normal', 1, 'BRA'), stl_p('cancel', 1, null), stl_p('guest', 1, null)));
        assertSame('bvbb', $mode(stl_p('cancel', 7500, 'BER'), stl_p('cancel', 7500, null)), 'nur Absagen');
        assertSame('bvbb', $mode(stl_p('cancel', 7500, 'BER'), stl_p('guest', 18000, null)), 'Absage und Gast');
        assertSame('bvbb', $mode(stl_p('guest', 18000, 'BER')), 'nur Gäste');
        assertSame('blocked', $mode(stl_p('normal', 15000, null)), 'Bundesland fehlt');
        assertSame('blocked', $mode(stl_p('normal', 15000, 'BER'), stl_p('normal', 15000, null)), 'auch neben anderen');
        assertSame('blocked', $mode(stl_p('cancel', 7500, 'BER'), stl_p('normal', 15000, null)));
        assertSame('blocked', $mode(), 'ohne Athleten');
        $r = Settlement::compute([stl_p('cancel', 7500, 'BER'), stl_p('cancel', 4100, 'BRA')], [stl_e(20000)], [], []);
        assertSame([null, 20000 - 11600], [$r['split'], $r['subsidy_cents']], 'BVBB trägt Ausgaben minus Eigenanteile');
    },
    'ohne Athleten und Ausgaben: alles 0, split null' => function (): void {
        $r = Settlement::compute([], [], [], []);
        assertSame(null, $r['split']);
        assertSame(['total' => 0, 'card' => 0], $r['expenses']);
        assertSame(0, $r['subsidy_cents']);
        assertSame([], $r['reimbursements']);
    },
    'Zählregel: Gast mit BER zählt nicht, normal ohne Bundesland zählt nicht, Geschwisterkind zählt' => function (): void {
        $r = Settlement::compute([stl_p('guest', 18000, 'BER'), stl_p('normal', 15000, null), stl_p('sibling', 11250, 'BRA'),
            stl_p('special', 100, 'BER')], [], [], []);
        assertSame(['ber' => 1, 'bra' => 1, 'total' => 2, 'cancelled' => 0, 'guests' => 1, 'no_state' => 1], $r['heads']);
    },
    'Zahler, der kein Betreuer mehr ist, erscheint mit Namen (Review Focus 3)' => function (): void {
        $coaches = [['coach_id' => 1, 'name' => 'Strößel, Maja', 'advance_cents' => 0]];
        $r = Settlement::compute([], [stl_e(1000, 9, 'Alt, Ali'), stl_e(250, 9, 'Alt, Ali')], [], $coaches);
        assertSame([
            ['coach_id' => 9, 'name' => 'Alt, Ali', 'is_coach' => false, 'expenses_cents' => 1250, 'advance_cents' => 0, 'balance_cents' => 1250],
            ['coach_id' => 1, 'name' => 'Strößel, Maja', 'is_coach' => true, 'expenses_cents' => 0, 'advance_cents' => 0, 'balance_cents' => 0],
        ], $r['reimbursements']);
        assertSame(0, $r['expenses']['card']);
    },
    'Vorschuss: 5000 bei 2000 Auslagen ergibt -3000, ohne beides 0' => function (): void {
        $coaches = [
            ['coach_id' => 3, 'name' => 'Glimmer, Jost', 'advance_cents' => 5000],
            ['coach_id' => 4, 'name' => 'Öztürk, Ela', 'advance_cents' => 0],
        ];
        $r = Settlement::compute([], [stl_e(1500, 3, 'Glimmer, Jost'), stl_e(500, 3, 'Glimmer, Jost')], [], $coaches);
        assertSame(-3000, $r['reimbursements'][0]['balance_cents']);
        assertSame(2000, $r['reimbursements'][0]['expenses_cents']);
        assertSame(5000, $r['reimbursements'][0]['advance_cents']);
        assertSame('Öztürk, Ela', $r['reimbursements'][1]['name'], 'Umlaut sortiert wie O');
        assertSame(0, $r['reimbursements'][1]['balance_cents']);
    },
    'Erstattungen nach Name, dann coach_id; Umlaute wie Grundbuchstabe' => function (): void {
        $coaches = [
            ['coach_id' => 5, 'name' => 'Zander, Uwe', 'advance_cents' => 0],
            ['coach_id' => 2, 'name' => 'Ärmel, Bo', 'advance_cents' => 0],
            ['coach_id' => 7, 'name' => 'Berg, Ina', 'advance_cents' => 0],
            ['coach_id' => 3, 'name' => 'Berg, Ina', 'advance_cents' => 0],
        ];
        $r = Settlement::compute([], [], [], $coaches);
        assertSame([2, 3, 7, 5], array_column($r['reimbursements'], 'coach_id'));
    },
    'sonstige Einnahmen: 2000 und -500 ergeben other 1500' => function (): void {
        $r = Settlement::compute([stl_p('normal', 15000, 'BER')], [stl_e(30000)], [['amount_cents' => 2000], ['amount_cents' => -500]], []);
        assertSame(['fees' => 15000, 'other' => 1500, 'total' => 16500], $r['income']);
        assertSame(30000 - 16500, $r['subsidy_cents']);
        assertSame(['total' => 16500, 'ber' => 16500, 'bra' => 0], $r['split']['income']);
    },
];
