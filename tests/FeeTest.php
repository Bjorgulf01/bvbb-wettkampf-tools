<?php
declare(strict_types=1);

use App\Domain\Fee;

return [
    'percentOf rundet kaufmännisch auf den Cent' => function (): void {
        assertSame(11250, Fee::percentOf(15000, 75));
        assertSame(7500, Fee::percentOf(15000, 50));
        assertSame(9259, Fee::percentOf(12345, 75), '9258,75 aufgerundet');
        assertSame(6173, Fee::percentOf(12345, 50), '6172,5 aufgerundet');
        assertSame(0, Fee::percentOf(0, 75));
    },
    'computed je Fall' => function (): void {
        assertSame(15000, Fee::computed('normal', 15000, 75, 50, null));
        assertSame(11250, Fee::computed('sibling', 15000, 75, 50, null));
        assertSame(7500, Fee::computed('cancel', 15000, 75, 50, null));
        assertSame(null, Fee::computed('guest', 15000, 75, 50, null), 'ohne Satz kein Betrag');
        assertSame(18000, Fee::computed('guest', 15000, 75, 50, 120));
        assertSame(null, Fee::computed('special', 15000, 75, 50, 120));
    },
    'attended: nur cancel heißt abgesagt' => function (): void {
        assertSame(false, Fee::attended('cancel'));
        foreach (['normal', 'sibling', 'guest', 'special'] as $case) {
            assertSame(true, Fee::attended($case), $case);
        }
    },
    'defaultCase: ohne Verein der Vereinsliste guest' => function (): void {
        assertSame('guest', Fee::defaultCase(null));
        assertSame('normal', Fee::defaultCase(4));
    },
    'resolve ohne Überschreiben gilt der berechnete Betrag' => function (): void {
        assertSame(['ok' => true, 'fee_cents' => 15000, 'fee_overridden' => false],
            Fee::resolve('normal', null, null, 15000, 75, 50, null));
    },
    'resolve mit Überschreiben und Grund' => function (): void {
        assertSame(['ok' => true, 'fee_cents' => 4100, 'fee_overridden' => true],
            Fee::resolve('cancel', 4100, 'Stornokosten', 15000, 75, 50, null));
        assertSame(['ok' => true, 'fee_cents' => 0, 'fee_overridden' => true],
            Fee::resolve('normal', 0, 'erlassen', 15000, 75, 50, null), '0 € ist erlaubt');
    },
    'resolve: Überschreiben braucht einen Grund' => function (): void {
        assertSame(['ok' => false, 'fields' => ['fee_reason']], Fee::resolve('cancel', 4100, null, 15000, 75, 50, null));
        assertSame(['ok' => false, 'fields' => ['fee_reason']], Fee::resolve('cancel', 4100, '', 15000, 75, 50, null));
    },
    'resolve: ohne berechenbaren Betrag ist das Überschreiben Pflicht' => function (): void {
        assertSame(['ok' => false, 'fields' => ['fee_override_cents']], Fee::resolve('special', null, null, 15000, 75, 50, null));
        assertSame(['ok' => false, 'fields' => ['fee_override_cents']], Fee::resolve('guest', null, null, 15000, 75, 50, null));
        assertSame(['ok' => true, 'fee_cents' => 18000, 'fee_overridden' => false],
            Fee::resolve('guest', null, null, 15000, 75, 50, 120), 'guest mit Satz');
    },
    'resolve: Betrag 0 bis 10.000.000 Cent' => function (): void {
        assertSame(['ok' => false, 'fields' => ['fee_override_cents']], Fee::resolve('special', -1, 'x', 15000, 75, 50, null));
        assertSame(['ok' => false, 'fields' => ['fee_override_cents']], Fee::resolve('special', 10000001, 'x', 15000, 75, 50, null));
        assertSame(['ok' => true, 'fee_cents' => 10000000, 'fee_overridden' => true],
            Fee::resolve('special', 10000000, 'x', 15000, 75, 50, null));
    },
    'resolve: ungültiger Betrag und fehlender Grund zugleich' => function (): void {
        assertSame(['ok' => false, 'fields' => ['fee_override_cents', 'fee_reason']],
            Fee::resolve('special', -5, null, 15000, 75, 50, null));
    },
];
