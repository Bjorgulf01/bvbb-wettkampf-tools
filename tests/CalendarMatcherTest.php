<?php
declare(strict_types=1);

use App\Calendar\CalendarMatcher;

/** Eine gelesene Zeile; $over ändert Felder. source_key folgt aus den Werten. */
$row = static function (array $over = []): array {
    $r = $over + ['line' => 2, 'title' => '12. Int. Muster-Cup U15', 'place' => 'Musterstadt', 'start_date' => '2027-03-30',
        'end_date' => '2027-04-01', 'organizer' => 'DBV', 'classes' => ['U15' => null], 'external_id' => null, 'in_scope' => true];
    return $r + ['source_key' => CalendarMatcher::sourceKey($r['start_date'], $r['organizer'], $r['title'])];
};

/** Ein gespeichertes Turnier aus denselben Angaben mit einer Quelle. */
$event = static function (int $id, string $source, array $over = []) use ($row): array {
    $r = $row($over);
    return ['id' => $id, 'title' => $r['title'], 'place' => $r['place'], 'start_date' => $r['start_date'], 'end_date' => $r['end_date'],
        'organizer' => $r['organizer'], 'classes' => array_keys($r['classes']),
        'sources' => [['source' => $source, 'external_id' => $r['external_id'], 'source_key' => $r['source_key']]]];
};

/** Ergebnis kurz: "match 5", "suspect 5,6", "new". */
$match = static fn(string $source, array $rows, array $existing): array => array_map(
    static fn(array $m): string => trim($m['result'] . ' ' . ($m['event_id'] ?? implode(',', $m['suspects']))),
    CalendarMatcher::match($source, $rows, $existing)
);

$yonex = ['title' => 'YONEX Muster Cup U15 2027', 'place' => null, 'organizer' => 'Badminton Europe', 'external_id' => 'C-1'];

return [
    'sourceKey: Jahr, Veranstalter, Name; Leerraum und Großschreibung egal' => function (): void {
        assertSame('2027|dbv|größe muster cup', CalendarMatcher::sourceKey('2027-03-30', 'DBV', "  GRÖßE \u{00A0} Muster\nCup "));
        assertSame(255, mb_strlen(CalendarMatcher::sourceKey('2027-03-30', 'DBV', str_repeat('ä', 300))));
    },
    'rank: DBV vor anderen Quellen vor von Hand' => function (): void {
        assertSame([1, 2, 2, 3], array_map(CalendarMatcher::rank(...), ['dbv', 'bec', 'xyz', 'manual']));
    },
    'verschoben, umbenannt oder später verlinkt wird erkannt (Review Focus 2)' => function () use ($row, $event, $match): void {
        $moved = $row(['start_date' => '2027-04-13', 'end_date' => '2027-04-15']);
        assertSame(['match 5'], $match('dbv', [$moved], [$event(5, 'dbv')]));
        assertSame(['match 5'], $match('dbv', [$row(['title' => 'Neuer Name', 'external_id' => 'A'])], [$event(5, 'dbv', ['external_id' => 'A'])]));
        assertSame(['match 5'], $match('dbv', [$row(['external_id' => 'A'])], [$event(5, 'dbv')]), 'Kennung kommt dazu');
        assertSame(['match 5'], $match('dbv', [$row()], [$event(5, 'dbv', ['external_id' => 'A'])]), 'Kennung fehlt in der Datei');
        assertSame(['new'], $match('dbv', [$moved], [$event(5, 'bec')]), 'Schlüssel gilt nur in derselben Quelle');
    },
    'gleicher Name mit verschiedenen Kennungen sind zwei Turniere' => function () use ($row, $event, $match): void {
        $later = ['external_id' => 'B', 'start_date' => '2027-09-03', 'end_date' => '2027-09-05'];
        assertSame(['new'], $match('dbv', [$row($later)], [$event(5, 'dbv', ['external_id' => 'A'])]));
        $both = [$event(5, 'dbv', ['external_id' => 'A']), $event(6, 'dbv', $later)];
        assertSame(['match 6'], $match('dbv', [$row(['external_id' => null] + $later)], $both), 'ohne Kennung entscheidet der Termin');
        assertSame(['suspect 5,6'], $match('dbv', [$row(['start_date' => '2027-06-01', 'end_date' => '2027-06-02'])], $both), 'nicht raten');
    },
    'mögliche Dublette aus einer anderen Quelle' => function () use ($row, $event, $match, $yonex): void {
        assertSame(['suspect 5'], $match('bec', [$row($yonex)], [$event(5, 'dbv')]));
        assertSame(['suspect 5'], $match('bec', [$row(['place' => ' MUSTERSTADT '] + $yonex)], [$event(5, 'dbv')]));
        assertSame(['suspect 5'], $match('dbv', [$row()], [$event(5, 'bec', $yonex)]), 'auch umgekehrt');
        assertSame(['suspect 5'], $match('bec', [$row(['classes' => ['U15' => null, 'U17' => null]] + $yonex)], [$event(5, 'dbv')]), 'eine gemeinsame AK reicht');
        assertSame(['new'], $match('bec', [$row(['end_date' => '2027-04-02'] + $yonex)], [$event(5, 'dbv')]), 'ein Tag anders');
        assertSame(['new'], $match('bec', [$row(['place' => 'Probeburg'] + $yonex)], [$event(5, 'dbv')]), 'anderer Ort');
        assertSame(['new'], $match('bec', [$row(['classes' => ['U17' => null]] + $yonex)], [$event(5, 'dbv')]), 'keine gemeinsame AK');
    },
    'Umbenennung in derselben Quelle: Veranstalter und AK-Menge müssen gleich sein' => function () use ($row, $event, $match): void {
        $new = ['title' => 'Muster-Pokal U15'];
        assertSame(['suspect 5'], $match('dbv', [$row($new)], [$event(5, 'dbv')]));
        assertSame(['new'], $match('dbv', [$row(['organizer' => 'GRN'] + $new)], [$event(5, 'dbv')]));
        assertSame(['new'], $match('dbv', [$row(['classes' => ['U15' => null, 'U17' => null]] + $new)], [$event(5, 'dbv')]));
    },
    'nach der Entscheidung wird nicht wieder gefragt' => function () use ($row, $event, $match, $yonex): void {
        $merged = $event(5, 'dbv');
        $merged['sources'][] = $event(5, 'bec', $yonex)['sources'][0];
        assertSame(['match 5'], $match('bec', [$row($yonex)], [$merged]));
        assertSame(['match 6'], $match('bec', [$row($yonex)], [$event(5, 'dbv'), $event(6, 'bec', $yonex)]));
    },
    'doppelte Zeilen in einer Datei' => function () use ($row, $match): void {
        assertSame(['new', 'duplicate_in_file'], $match('dbv', [$row(), $row(['line' => 3])], []));
        assertSame(['new', 'duplicate_in_file'], $match('dbv', [$row(['external_id' => 'A']), $row(['line' => 3])], []));
        assertSame(['new', 'duplicate_in_file'], $match('dbv', [$row(['external_id' => 'A']), $row(['external_id' => 'A', 'title' => 'x'])], []));
        assertSame(['new', 'new'], $match('dbv', [$row(['external_id' => 'A']), $row(['external_id' => 'B'])], []));
    },
    'gleichnamige Turniere: Die Reihenfolge der Zeilen ändert nichts' => function () use ($row, $event, $match): void {
        $a = $row(['external_id' => 'A', 'start_date' => '2027-04-13', 'end_date' => '2027-04-15']);
        $b = $row(['external_id' => 'B', 'start_date' => '2027-09-03', 'end_date' => '2027-09-05']);
        $n = $row();
        // Eines der beiden ist das verschobene Turnier 5, welches genau, entscheidet ein Mensch.
        assertSame(['suspect 5', 'suspect 5'], $match('dbv', [$a, $b], [$event(5, 'dbv')]));
        assertSame(['suspect 5', 'suspect 5'], $match('dbv', [$b, $a], [$event(5, 'dbv')]));
        // Steht eines noch am alten Termin, ist es eindeutig.
        $c = $row(['external_id' => 'C']);
        assertSame(['match 5', 'new'], $match('dbv', [$c, $b], [$event(5, 'dbv')]));
        assertSame(['new', 'match 5'], $match('dbv', [$b, $c], [$event(5, 'dbv')]));
        // Verschiedene Kennungen sind nie doppelt, egal wo die Zeile ohne Kennung steht.
        assertSame(['new', 'new', 'duplicate_in_file'], $match('dbv', [$c, $b, $n], []));
        assertSame(['duplicate_in_file', 'new', 'new'], $match('dbv', [$n, $c, $b], []));
    },
    'gleicher Name, anderer Termin, ohne Kennung: eigenes Turnier' => function () use ($row, $event, $match): void {
        $spring = $row();
        $summer = $row(['start_date' => '2027-06-01', 'end_date' => '2027-06-02']);
        foreach ([null, 'B'] as $id) {
            $autumn = $row(['external_id' => $id, 'start_date' => '2027-09-03', 'end_date' => '2027-09-05']);
            assertSame(['new', 'new'], $match('dbv', [$spring, $autumn], []));
            assertSame(['match 5', 'new'], $match('dbv', [$spring, $autumn], [$event(5, 'dbv')]));
            assertSame(['new', 'match 5'], $match('dbv', [$autumn, $spring], [$event(5, 'dbv')]), 'nicht still verschoben');
            assertSame(['suspect 5', 'suspect 5'], $match('dbv', [$summer, $autumn], [$event(5, 'dbv')]), 'beide verschoben');
        }
        $both = [$event(5, 'dbv'), $event(6, 'dbv', ['start_date' => '2027-09-03', 'end_date' => '2027-09-05'])];
        assertSame(['match 5', 'match 6'], $match('dbv', [$spring, $row(['start_date' => '2027-09-03', 'end_date' => '2027-09-05'])], $both));
        assertSame(['match 5', 'match 6'], $match('dbv', [$spring, $summer], $both), 'eines verschoben');
        assertSame(['match 5', 'duplicate_in_file'], $match('dbv', [$summer, $summer], [$event(5, 'dbv')]));
        // Die weggelassene Zeile passte genau zu 5. Dann darf 5 nicht automatisch an die Zeile vom Sommer gehen.
        $renamed = $event(6, 'dbv', ['title' => 'Alter Name', 'external_id' => 'A']);
        assertSame(['match 6', 'suspect 5', 'duplicate_in_file'],
            $match('dbv', [$row(['external_id' => 'A']), $summer, $spring], [$event(5, 'dbv'), $renamed]));
        assertSame(['match 6', 'suspect 5'], $match('dbv', [$row(['external_id' => 'A']), $summer], [$event(5, 'dbv'), $renamed]),
            'ebenso, wenn die passende Zeile über die Kennung zu 6 gehört');
    },
    'zwei Zeilen treffen nie dasselbe gespeicherte Turnier' => function () use ($row, $event, $match): void {
        $stored = $event(5, 'dbv', ['external_id' => 'A']);
        // Die zweite Zeile gehört über die Kennung zu 5; die erste heißt nur wie das alte Turnier.
        assertSame(['new', 'match 5'], $match('dbv', [$row(), $row(['title' => 'Neuer Name', 'external_id' => 'A'])], [$stored]));
    },
];
