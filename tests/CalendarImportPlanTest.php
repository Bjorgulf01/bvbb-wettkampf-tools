<?php
declare(strict_types=1);

use App\Calendar\CalendarInput;
use App\Calendar\CalendarMatcher;
use App\Calendar\EventMerge;
use App\Calendar\ImportPlan;

/** Eine gelesene Zeile; $over ändert Felder. source_key folgt aus den Werten. */
$row = static function (array $over = []): array {
    $r = $over + ['line' => 2, 'title' => 'Muster-Cup U15', 'place' => 'Musterstadt', 'postal_code' => null, 'country' => 'Deutschland',
        'start_date' => '2027-03-30', 'end_date' => '2027-04-01', 'entry_deadline' => '2027-03-09', 'organizer' => 'DBV',
        'event_type' => 'Rangliste', 'category' => 'A', 'tournament_url' => null, 'announcement_url' => null, 'cancelled' => false,
        'classes' => ['U15' => 'Einzel/Doppel'], 'external_id' => null, 'in_scope' => true, 'default_priority' => null];
    return $r + ['source_key' => CalendarMatcher::sourceKey($r['start_date'], $r['organizer'], $r['title'])];
};

/** Gespeichertes Turnier aus einer oder mehreren Quellen, $over ändert die gespeicherten Werte. */
$event = static function (int $id, array $sources, array $over = []) use ($row): array {
    $stored = [];
    foreach ($sources as $source => $values) {
        $r = $row($values);
        $stored[] = ['id' => $id * 10 + count($stored), 'source' => $source, 'external_id' => $r['external_id'],
            'source_key' => $r['source_key'], 'values' => EventMerge::sourceValues($r)];
    }
    $target = EventMerge::combine($stored);
    $classes = $over['classes'] ?? $target['classes'];
    unset($over['classes'], $target['classes']);
    return $over + $target + ['id' => $id, 'manual_fields' => [], 'classes' => array_keys($classes), 'disciplines' => $classes, 'sources' => $stored];
};

/** Kurzform: Zeile => Ergebnis. */
$results = static fn(array $plan): array => array_column($plan['items'], 'result', 'line');

return [
    'EventMerge: DBV vor anderen Quellen, leer überschreibt nie, AK vereinigt' => function () use ($event): void {
        $e = $event(1, [
            'bec' => ['title' => 'YONEX Muster Cup', 'place' => 'Anderswo', 'organizer' => 'Badminton Europe', 'entry_deadline' => null,
                'category' => 'Junior', 'tournament_url' => 'https://muster.example/bec', 'classes' => ['U15' => null, 'U17' => null]],
            'dbv' => ['place' => null, 'category' => null],
        ]);
        assertSame('Muster-Cup U15', $e['title']);
        assertSame('Anderswo', $e['place'], 'DBV leer, also Badminton Europe');
        assertSame('2027-03-09', $e['entry_deadline']);
        assertSame('Junior', $e['category']);
        assertSame('https://muster.example/bec', $e['tournament_url']);
        assertSame(['U15' => 'Einzel/Doppel', 'U17' => null], $e['disciplines']);
    },
    'EventMerge: abgesagt gilt, sobald eine Quelle es meldet (der DBV-Export kennt keine Absage)' => function () use ($event): void {
        assertSame(true, $event(1, ['dbv' => [], 'bec' => ['cancelled' => true]])['cancelled']);
        assertSame(false, $event(1, ['dbv' => [], 'bec' => []])['cancelled']);
    },
    'EventMerge: leere Werte einer neuen Datei behalten den alten Wert der Quelle' => function () use ($row): void {
        $old = EventMerge::sourceValues($row(['cancelled' => true]));
        $new = EventMerge::sourceValues($row(['entry_deadline' => null, 'place' => 'Neustadt', 'classes' => []]), $old);
        assertSame('2027-03-09', $new['entry_deadline']);
        assertSame('Neustadt', $new['place']);
        assertSame(['U15' => 'Einzel/Doppel'], $new['classes']);
        assertSame(false, $new['cancelled'], 'Absage zurückgenommen');
    },
    'Plan: gleiche Datei noch einmal ist unverändert' => function () use ($row, $event): void {
        $plan = ImportPlan::build('dbv', [$row()], [$event(5, ['dbv' => []])], []);
        assertSame('unchanged', $plan['items'][0]['result']);
        assertSame(5, $plan['items'][0]['event_id']);
        assertSame([], $plan['items'][0]['changes']);
        assertSame(['new' => 0, 'updated' => 0, 'unchanged' => 1, 'merged' => 0, 'suspect' => 0, 'skipped' => 0], $plan['counts']);
    },
    'Plan: von Hand geändertes Feld bleibt und wird gezeigt' => function () use ($row, $event): void {
        $e = $event(5, ['dbv' => []], ['place' => 'Handort', 'manual_fields' => ['place']]);
        $plan = ImportPlan::build('dbv', [$row(['place' => 'Neustadt'])], [$e], []);
        assertSame('unchanged', $plan['items'][0]['result']);
        assertSame([['field' => 'place', 'old' => 'Handort', 'new' => 'Neustadt', 'kept_manual' => true]], $plan['items'][0]['changes']);
        assertSame([], $plan['writes'][0]['set']);
    },
    'Plan: ein von Hand geändertes Datum hält Anfang und Ende zusammen' => function () use ($row, $event): void {
        // Sonst läge das Ende aus der Datei vor dem Anfang von Hand, und die Datenbank lehnte den ganzen Import ab.
        $e = $event(5, ['dbv' => []], ['start_date' => '2027-04-01', 'manual_fields' => ['start_date']]);
        $plan = ImportPlan::build('dbv', [$row(['start_date' => '2027-02-01', 'end_date' => '2027-02-02'])], [$e], []);
        assertSame([], $plan['writes'][0]['set']);
        assertSame([true, true], array_column($plan['items'][0]['changes'], 'kept_manual'));
    },
    'Plan: von Hand gesetzte AK bleiben, geänderte Disziplinen sind eine Änderung' => function () use ($row, $event): void {
        $manual = $event(5, ['dbv' => []], ['classes' => ['U17' => null], 'manual_fields' => ['classes']]);
        $plan = ImportPlan::build('dbv', [$row()], [$manual], []);
        assertSame('unchanged', $plan['items'][0]['result']);
        assertSame([['field' => 'classes', 'old' => ['U17'], 'new' => ['U15'], 'kept_manual' => true]], $plan['items'][0]['changes']);
        assertSame(null, $plan['writes'][0]['classes']);

        $plan = ImportPlan::build('dbv', [$row(['classes' => ['U15' => 'Mixed']])], [$event(5, ['dbv' => []])], []);
        assertSame('updated', $plan['items'][0]['result']);
        assertSame([['field' => 'disciplines', 'old' => 'U15 Einzel/Doppel', 'new' => 'U15 Mixed', 'kept_manual' => false]], $plan['items'][0]['changes']);
        assertSame(['U15' => 'Mixed'], $plan['writes'][0]['classes']);
    },
    'Plan: Verdacht wartet auf eine Entscheidung' => function () use ($row, $event): void {
        $list = $row(['title' => 'YONEX Muster Cup', 'place' => null, 'organizer' => 'Badminton Europe', 'external_id' => 'C-1', 'entry_deadline' => null]);
        $stored = [$event(5, ['dbv' => []])];
        $plan = ImportPlan::build('bec', [$list], $stored, []);
        assertSame('suspect', $plan['items'][0]['result']);
        assertSame([['event_id' => 5, 'title' => 'Muster-Cup U15', 'start_date' => '2027-03-30', 'place' => 'Musterstadt']], $plan['items'][0]['suspects']);
        assertSame([2], $plan['undecided']);
        assertSame([], $plan['writes']);

        $plan = ImportPlan::build('bec', [$list], $stored, [2 => ['action' => 'merge', 'event_id' => 5]]);
        assertSame([], $plan['undecided']);
        assertSame('unchanged', $plan['items'][0]['result'], 'alle Werte vom DBV');
        assertSame(1, $plan['counts']['merged']);
        assertSame(0, $plan['counts']['unchanged'], 'jede Zeile zählt genau einmal');

        $plan = ImportPlan::build('bec', [$list], $stored, [2 => ['action' => 'new']]);
        assertSame('new', $plan['items'][0]['result']);
        assertSame(null, $plan['writes'][0]['event_id']);
    },
    'Plan: unpassende Entscheidungen werden genannt' => function () use ($row, $event): void {
        $a = $row(['line' => 2, 'title' => 'Cup A', 'organizer' => 'BE', 'external_id' => 'A']);
        $b = $row(['line' => 3, 'title' => 'Cup B', 'organizer' => 'BE', 'external_id' => 'B']);
        $stored = [$event(5, ['dbv' => []])];
        $bad = static fn(array $decisions): array => ImportPlan::build('bec', [$a, $b], $stored, $decisions)['bad_decisions'];
        assertSame([2], $bad([2 => ['action' => 'merge', 'event_id' => 99]]));
        assertSame([3], $bad([2 => ['action' => 'merge', 'event_id' => 5], 3 => ['action' => 'merge', 'event_id' => 5]]), 'zweimal dasselbe Turnier');
        assertSame([7], $bad([7 => ['action' => 'new']]), 'Zeile gibt es nicht');
        // Inzwischen eindeutig erkannt: Dieselbe Entscheidung schadet nicht, eine andere schon.
        $matched = [$event(5, ['bec' => ['title' => 'Cup A', 'organizer' => 'BE', 'external_id' => 'A']])];
        assertSame([], ImportPlan::build('bec', [$a], $matched, [2 => ['action' => 'merge', 'event_id' => 5]])['bad_decisions']);
        assertSame([2], ImportPlan::build('bec', [$a], $matched, [2 => ['action' => 'merge', 'event_id' => 6]])['bad_decisions']);
    },
    'Plan: Umbenennung in derselben Quelle ändert die vorhandene Quellenzeile' => function () use ($row, $event): void {
        $plan = ImportPlan::build('dbv', [$row(['title' => 'Neuer Name'])], [$event(5, ['dbv' => ['external_id' => 'A']])],
            [2 => ['action' => 'merge', 'event_id' => 5]]);
        $write = $plan['writes'][0];
        assertSame(50, $write['source_id']);
        assertSame('A', $write['external_id'], 'fehlende Kennung löscht die gespeicherte nicht');
        assertSame('2027|dbv|neuer name', $write['source_key']);
        assertSame(['title' => 'Neuer Name'], $write['set']);
    },
    'Plan: übersprungene Zeilen mit Grund' => function () use ($row, $results): void {
        $plan = ImportPlan::build('dbv', [
            $row(['external_id' => 'A']),
            $row(['line' => 3, 'external_id' => 'A', 'title' => 'Anderer Name']),
            $row(['line' => 4, 'title' => 'O35', 'in_scope' => false]),
        ], [], []);
        assertSame([2 => 'new', 3 => 'skipped', 4 => 'skipped'], $results($plan));
        assertSame([null, 'duplicate_in_file', 'out_of_scope'], array_column($plan['items'], 'reason'));
        assertSame(2, $plan['counts']['skipped']);
    },
    'Plan: fehlende Turniere nur bei gleicher Quelle, gleichem Jahr und Veranstalter' => function () use ($row, $event): void {
        $stored = [
            $event(1, ['dbv' => ['title' => 'Fehlt', 'start_date' => '2027-05-01', 'end_date' => '2027-05-02']]),
            $event(2, ['dbv' => ['title' => 'Anderer Veranstalter', 'organizer' => 'GRN', 'start_date' => '2027-05-08', 'end_date' => '2027-05-09']]),
            $event(3, ['dbv' => ['title' => 'Anderes Jahr', 'start_date' => '2026-05-01', 'end_date' => '2026-05-02']]),
            $event(4, ['bec' => ['title' => 'Andere Quelle', 'start_date' => '2027-06-01', 'end_date' => '2027-06-02']]),
            $event(5, ['dbv' => ['title' => 'Jetzt O35', 'start_date' => '2027-07-01', 'end_date' => '2027-07-02']]),
        ];
        $o35 = $row(['line' => 3, 'title' => 'Jetzt O35', 'start_date' => '2027-07-01', 'end_date' => '2027-07-02', 'in_scope' => false]);
        $plan = ImportPlan::build('dbv', [$row(), $o35], $stored, []);
        assertSame([['event_id' => 1, 'title' => 'Fehlt', 'start_date' => '2027-05-01']], $plan['missing']);
        assertSame([], ImportPlan::build('dbv', [$row(['title' => 'Umbenannt', 'start_date' => '2027-05-01', 'end_date' => '2027-05-02'])],
            [$stored[0]], [])['missing'], 'ein Turnier unter Verdacht fehlt nicht');
    },
    'Plan: Umbenennung wird auch nach Zusammenführen oder Handänderung erkannt, nie still ein Doppel' => function () use ($row, $event, $results): void {
        $list = ['title' => 'YONEX Cup', 'organizer' => 'BE', 'place' => null, 'classes' => ['U15' => null, 'U17' => null]];
        $both = $event(5, ['dbv' => [], 'bec' => $list]);
        assertSame([2 => 'suspect'], $results(ImportPlan::build('dbv', [$row(['title' => 'Cup neu'])], [$both], [])), 'DBV benennt um');
        assertSame([2 => 'suspect'], $results(ImportPlan::build('bec', [$row(['title' => 'BE neu'] + $list)], [$both], [])), 'BEC benennt um');
        foreach ([['place' => 'Handort'], ['classes' => ['U19' => null]], ['start_date' => '2027-03-29']] as $manual) {
            $e = $event(5, ['dbv' => []], $manual + ['manual_fields' => array_keys($manual)]);
            assertSame([2 => 'suspect'], $results(ImportPlan::build('dbv', [$row(['title' => 'Cup neu'])], [$e], [])), 'von Hand: ' . key($manual));
        }
        // Holt die Quelle die Handänderung nach und benennt zugleich um, wird ebenfalls gefragt.
        $e = $event(5, ['dbv' => []], ['place' => 'Handort', 'manual_fields' => ['place']]);
        assertSame([2 => 'suspect'], $results(ImportPlan::build('dbv', [$row(['title' => 'Cup neu', 'place' => 'Handort'])], [$e], [])));
    },
    'Plan: gleichnamige Turniere einer Liste bleiben zugeordnet, wenn der DBV eines verschiebt' => function () use ($row, $event): void {
        $april = ['title' => 'BE Cup', 'organizer' => 'BE'];
        $may = ['start_date' => '2027-05-01', 'end_date' => '2027-05-02'] + $april;
        // Der DBV legt das April-Turnier genau auf den Termin des Mai-Turniers.
        $stored = [$event(5, ['dbv' => ['start_date' => '2027-05-01', 'end_date' => '2027-05-02'], 'bec' => $april]), $event(6, ['bec' => $may])];
        $plan = ImportPlan::build('bec', [$row($april), $row(['line' => 3] + $may)], $stored, []);
        assertSame([5, 6], array_column($plan['items'], 'event_id'));
    },
    'Plan: eine Zeile mit falschem Datum fehlt nicht zusätzlich' => function () use ($row, $event): void {
        $b = $event(6, ['dbv' => ['title' => 'Cup B', 'start_date' => '2027-05-01', 'end_date' => '2027-05-02']]);
        assertSame(1, count(ImportPlan::build('dbv', [$row()], [$b], [])['missing']));
        assertSame([], ImportPlan::build('dbv', [$row()], [$b], [], [['organizer' => 'dbv', 'title' => ' cup  b']])['missing']);
    },
    'Plan: leeres „Abgesagt“ nimmt eine Absage nicht zurück' => function () use ($row, $event): void {
        $plan = ImportPlan::build('bec', [$row(['cancelled' => null])], [$event(5, ['bec' => ['cancelled' => true]])], []);
        assertSame([], $plan['items'][0]['changes']);
        assertSame(true, $plan['writes'][0]['values']['cancelled']);
    },
    'CalendarInput: Pflicht, Grenzen und Schreibweisen' => function (): void {
        [$data, $invalid] = CalendarInput::validate(['title' => ' Muster-Cup ', 'start_date' => '2027-05-01', 'end_date' => '2027-05-02',
            'classes' => ['O19', 'U15'], 'place' => ' ', 'cancelled' => true, 'tournament_url' => 'https://muster.example/a'], null);
        assertSame([], $invalid);
        assertSame('Muster-Cup', $data['title']);
        assertSame(null, $data['place']);
        assertSame(['U15', 'O19'], $data['classes']);
        $bad = ['title' => '', 'place' => str_repeat('x', 191), 'start_date' => '2027-02-31', 'entry_deadline' => 5, 'classes' => ['U15', 'U15'],
            'cancelled' => 1, 'tournament_url' => 'javascript:alert(1)', 'postal_code' => "a\nb", 'organizer' => null];
        assertSame(array_keys($bad), CalendarInput::validate($bad, null)[1]);
        foreach (['0027-07-17', '1999-12-31', '2101-01-01'] as $date) {
            assertSame(['start_date'], CalendarInput::validate(['start_date' => $date], null)[1], $date);
        }
        foreach ([['U16'], 'U15', [15], ['x' => 'U15'], null] as $classes) {
            assertSame(['classes'], CalendarInput::validate(['classes' => $classes], null)[1]);
        }
        assertSame(['end_date'], CalendarInput::validate(['end_date' => '2027-04-30'], ['start_date' => '2027-05-01', 'end_date' => '2027-05-02'])[1]);
        assertSame(['start_date'], CalendarInput::validate(['start_date' => '2027-05-03'], ['start_date' => '2027-05-01', 'end_date' => '2027-05-02'])[1]);
    },
];
