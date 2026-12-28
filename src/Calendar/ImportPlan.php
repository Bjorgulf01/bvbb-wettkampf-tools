<?php
declare(strict_types=1);

namespace App\Calendar;

/** Berechnet, was ein Import ändern würde: Vorschau und Schreibvorgänge aus derselben Rechnung. Ohne Datenbank. */
final class ImportPlan
{
    /**
     * @param list<array<string, mixed>> $rows CalendarRow, auch solche mit in_scope false
     * @param list<array<string, mixed>> $events gespeicherte Turniere (CalendarRepo::events)
     * @param array<int, array{action: string, event_id?: int}> $decisions Schlüssel ist die Zeile
     * @param list<array{organizer: string, title: string}> $dropped Turniere, deren Zeile nicht lesbar war
     * @return array{items: list<array<string, mixed>>, missing: list<array<string, mixed>>, counts: array<string, int>,
     *     undecided: list<int>, bad_decisions: list<int>, writes: array<int, array<string, mixed>>}
     *     counts: Jede Zeile zählt genau einmal, zusammengeführte unter merged. writes: Schlüssel wie in items.
     */
    public static function build(string $source, array $rows, array $events, array $decisions, array $dropped = []): array
    {
        $byId = array_column($events, null, 'id');
        $lines = array_column($rows, 'line');
        $badDecisions = array_values(array_diff(array_keys($decisions), $lines));

        $scoped = array_values(array_filter($rows, static fn(array $r): bool => $r['in_scope']));
        $matches = [];
        foreach (CalendarMatcher::match($source, $scoped, $events) as $match) {
            $matches[$match['row']['line']] = $match;
        }

        $items = [];
        $writes = [];
        $undecided = [];
        $seen = [];
        $mergedInto = [];
        $counts = array_fill_keys(['new', 'updated', 'unchanged', 'merged', 'suspect', 'skipped'], 0);
        foreach ($rows as $row) {
            $line = $row['line'];
            $decision = $decisions[$line] ?? null;
            $match = $matches[$line] ?? null;
            $result = $match['result'] ?? 'out_of_scope';
            $eventId = $match['event_id'] ?? null;
            $suspects = $match['suspects'] ?? [];
            $merged = false;

            if (($decision['action'] ?? null) === 'merge') {
                $chosen = $decision['event_id'];
                if (in_array($chosen, $suspects, true) && !isset($mergedInto[$chosen])) {
                    $mergedInto[$chosen] = true;
                    [$result, $eventId, $merged] = ['match', $chosen, true];
                } elseif ($chosen !== $eventId) {
                    $badDecisions[] = $line;
                }
            } elseif ($decision !== null && $result === 'suspect') {
                $result = 'new';
            }

            $item = ['line' => $line, 'title' => $row['title'], 'start_date' => $row['start_date'], 'end_date' => $row['end_date'],
                'place' => $row['place'], 'classes' => array_keys($row['classes']), 'result' => $result, 'event_id' => $eventId,
                'changes' => [], 'suspects' => [], 'reason' => null];
            if ($result === 'match') {
                $seen[$eventId] = true;
                $write = self::updateOf($source, $row, $byId[$eventId]);
                $item['changes'] = $write['changes'];
                $item['result'] = $write['set'] === [] && $write['classes'] === null ? 'unchanged' : 'updated';
                $writes[count($items)] = $write;
            } elseif ($result === 'new') {
                $writes[count($items)] = ['event_id' => null, 'source_id' => null, 'source_key' => $row['source_key'],
                    'external_id' => $row['external_id'], 'values' => EventMerge::sourceValues($row), 'priority' => $row['default_priority']];
            } elseif ($result === 'suspect') {
                $undecided[] = $line;
                $seen += array_flip($suspects);
                $item['suspects'] = array_map(static fn(int $id): array => ['event_id' => $id, 'title' => $byId[$id]['title'],
                    'start_date' => $byId[$id]['start_date'], 'place' => $byId[$id]['place']], $suspects);
            } else {
                $item['result'] = 'skipped';
                $item['reason'] = $result;
            }
            $counts[$merged ? 'merged' : $item['result']]++;
            $items[] = $item;
        }
        return ['items' => $items, 'missing' => self::missing($source, $rows, $events, $seen, $dropped), 'counts' => $counts,
            'undecided' => $undecided, 'bad_decisions' => $badDecisions, 'writes' => $writes];
    }

    /**
     * Schreibvorgang für ein vorhandenes Turnier. set: geänderte Einzelwerte, classes: neue Altersklassen oder null.
     * Die Quelle hat je Turnier nur eine Zeile. Gibt es sie schon, wird sie geändert.
     *
     * @return array<string, mixed>
     */
    private static function updateOf(string $source, array $row, array $event): array
    {
        $own = null;
        $others = [];
        foreach ($event['sources'] as $s) {
            if ($s['source'] === $source) {
                $own = $s;
            } else {
                $others[] = $s;
            }
        }
        $values = EventMerge::sourceValues($row, $own['values'] ?? []);
        $target = EventMerge::combine([...$others, ['source' => $source, 'values' => $values]]);
        $changes = EventMerge::changes($event, $target);
        $set = [];
        $classes = null;
        foreach ($changes as $change) {
            if ($change['kept_manual']) {
                continue;
            }
            if ($change['field'] === 'classes' || $change['field'] === 'disciplines') {
                $classes = $target['classes'];
            } else {
                $set[$change['field']] = $change['new'];
            }
        }
        return ['event_id' => $event['id'], 'source_id' => $own['id'] ?? null, 'source_key' => $row['source_key'],
            'external_id' => $row['external_id'] ?? $own['external_id'] ?? null, 'values' => $values,
            'changes' => $changes, 'set' => $set, 'classes' => $classes];
    }

    /**
     * Gespeicherte Turniere dieser Quelle, die in der Datei fehlen, obwohl sie Turniere desselben Veranstalters
     * im selben Jahr enthält. Auch übersprungene und wegen des Datums verworfene Zeilen gelten als vorhanden.
     *
     * @param array<int, mixed> $seen Kennungen der getroffenen Turniere
     * @return list<array{event_id: int, title: string, start_date: string}>
     */
    private static function missing(string $source, array $rows, array $events, array $seen, array $dropped): array
    {
        $group = static fn(string $start, string $organizer): string => CalendarMatcher::sourceKey($start, $organizer, '');
        $groups = [];
        $ids = [];
        $keys = [];
        foreach ($rows as $row) {
            $groups[$group($row['start_date'], $row['organizer'])] = true;
            if ($row['external_id'] !== null) {
                $ids[$row['external_id']] = true;
            }
            if (!$row['in_scope']) {
                $keys[$row['source_key']] = true;
            }
        }
        $names = [];
        foreach ($dropped as $d) {
            $names[CalendarMatcher::sourceKey('', $d['organizer'], $d['title'])] = true;
        }
        $missing = [];
        foreach ($events as $event) {
            foreach ($event['sources'] as $s) {
                if ($s['source'] === $source && !isset($seen[$event['id']]) && !isset($keys[$s['source_key']])
                    && !isset($names[CalendarMatcher::sourceKey('', $s['values']['organizer'], $s['values']['title'])])
                    && ($s['external_id'] === null || !isset($ids[$s['external_id']]))
                    && isset($groups[$group($s['values']['start_date'], $s['values']['organizer'])])) {
                    $missing[] = ['event_id' => $event['id'], 'title' => $event['title'], 'start_date' => $event['start_date']];
                }
            }
        }
        return $missing;
    }
}
