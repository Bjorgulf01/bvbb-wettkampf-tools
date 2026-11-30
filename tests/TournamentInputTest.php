<?php
declare(strict_types=1);

use App\Domain\TournamentInput;

$valid = [
    'title' => 'A-RLT U11/U13',
    'place' => 'Friedrichsdorf',
    'start_date' => '2026-02-27',
    'end_date' => '2026-03-01',
    'base_fee_cents' => 15000,
    'sibling_pct' => 75,
    'cancel_pct' => 50,
    'guest_pct' => null,
    'account' => 'Wettkämpfe BER/BRA',
    'info' => "Anreise Freitag\nRückreise Sonntag",
];

return [
    'gültiges Turnier ohne Befund' => function () use ($valid): void {
        [$data, $invalid] = TournamentInput::validate($valid, null);
        assertSame([], $invalid);
        assertSame($valid, $data);
    },
    'Leerraum am Rand wird entfernt, leere optionale Texte werden null' => function () use ($valid): void {
        [$data, $invalid] = TournamentInput::validate(['place' => "\u{00A0}Friedrichsdorf ", 'account' => '  ', 'info' => ''] + $valid, null);
        assertSame([], $invalid);
        assertSame('Friedrichsdorf', $data['place']);
        assertSame(null, $data['account']);
        assertSame(null, $data['info']);
    },
    'Pflichtfelder dürfen nicht leer sein' => function () use ($valid): void {
        [, $invalid] = TournamentInput::validate(['title' => ' ', 'place' => null, 'base_fee_cents' => null] + $valid, null);
        assertSame(['title', 'place', 'base_fee_cents'], $invalid);
    },
    'Ende vor dem Anfang ist ungültig' => function () use ($valid): void {
        [, $invalid] = TournamentInput::validate(['end_date' => '2026-02-26'] + $valid, null);
        assertSame(['end_date'], $invalid);
        [, $invalid] = TournamentInput::validate(['end_date' => '2026-02-27'] + $valid, null);
        assertSame([], $invalid, 'eintägig erlaubt');
    },
    'beim Ändern gilt der gespeicherte Anfang (Review Focus 5)' => function () use ($valid): void {
        [, $invalid] = TournamentInput::validate(['end_date' => '2026-01-01'], $valid);
        assertSame(['end_date'], $invalid);
        [, $invalid] = TournamentInput::validate(['start_date' => '2026-03-02'], $valid);
        assertSame(['end_date'], $invalid, 'neuer Anfang nach dem gespeicherten Ende');
        [$data, $invalid] = TournamentInput::validate(['end_date' => '2026-03-02'], $valid);
        assertSame([], $invalid);
        assertSame(['end_date' => '2026-03-02'], $data, 'nur die gesendeten Felder');
    },
    'Turnier über den Jahreswechsel ist gültig' => function () use ($valid): void {
        [, $invalid] = TournamentInput::validate(['start_date' => '2026-12-30', 'end_date' => '2027-01-02'] + $valid, null);
        assertSame([], $invalid);
    },
    'ungültige Daten' => function () use ($valid): void {
        foreach (['2026-02-30', '27.02.2026', '2026-2-27', '', 20260227] as $bad) {
            [, $invalid] = TournamentInput::validate(['start_date' => $bad] + $valid, null);
            assertSame(['start_date'], $invalid, json_encode($bad));
        }
    },
    'Zahlen kommen als Zahlen, Text wird nicht umgewandelt' => function () use ($valid): void {
        [, $invalid] = TournamentInput::validate(['base_fee_cents' => '150'] + $valid, null);
        assertSame(['base_fee_cents'], $invalid);
        [, $invalid] = TournamentInput::validate(['sibling_pct' => 75.0, 'cancel_pct' => true] + $valid, null);
        assertSame(['sibling_pct', 'cancel_pct'], $invalid);
    },
    'Grenzen für Grundbetrag und Sätze' => function () use ($valid): void {
        [, $invalid] = TournamentInput::validate(['base_fee_cents' => -1, 'sibling_pct' => 1001, 'cancel_pct' => 0, 'guest_pct' => 1000] + $valid, null);
        assertSame(['base_fee_cents', 'sibling_pct'], $invalid);
        [, $invalid] = TournamentInput::validate(['base_fee_cents' => 10000001] + $valid, null);
        assertSame(['base_fee_cents'], $invalid);
        [, $invalid] = TournamentInput::validate(['guest_pct' => -1] + $valid, null);
        assertSame(['guest_pct'], $invalid);
    },
    'Steuerzeichen: Tabulator im Titel ungültig, Zeilenumbruch in info gültig' => function () use ($valid): void {
        [, $invalid] = TournamentInput::validate(['title' => "A-RLT\tU11"] + $valid, null);
        assertSame(['title'], $invalid);
        [, $invalid] = TournamentInput::validate(['place' => "Fried\nrichsdorf"] + $valid, null);
        assertSame(['place'], $invalid);
        [, $invalid] = TournamentInput::validate(['info' => "Zeile 1\r\nZeile 2\tmit Tab"] + $valid, null);
        assertSame([], $invalid);
        [, $invalid] = TournamentInput::validate(['info' => "x\u{0000}"] + $valid, null);
        assertSame(['info'], $invalid);
    },
    'Längen' => function () use ($valid): void {
        [, $invalid] = TournamentInput::validate(['title' => str_repeat('ä', 191), 'account' => str_repeat('x', 101),
            'info' => str_repeat('x', 2001)] + $valid, null);
        assertSame(['title', 'account', 'info'], $invalid);
        [, $invalid] = TournamentInput::validate(['title' => str_repeat('ä', 190)] + $valid, null);
        assertSame([], $invalid);
    },
    'akYear ist das Jahr des Anfangsdatums (Review Focus 5)' => function (): void {
        assertSame(2026, TournamentInput::akYear('2026-12-30'));
        assertSame(2027, TournamentInput::akYear('2027-01-02'));
    },
];
