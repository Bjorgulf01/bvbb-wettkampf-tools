<?php
declare(strict_types=1);

namespace App\Calendar;

/** Erkennt gelesene Turniere im Kalender wieder und meldet mögliche Dubletten (Plan Turnierplanung S4). */
final class CalendarMatcher
{
    /** Schlüssel aus Jahr, Veranstalter und Name. Das Datum fehlt, damit ein verschobenes Turnier erkannt wird. */
    public static function sourceKey(string $startDate, string $organizer, string $title): string
    {
        $key = substr($startDate, 0, 4) . '|' . self::fold($organizer) . '|' . self::fold($title);
        return mb_substr($key, 0, 255, 'UTF-8');
    }

    /** Vorrang bei widersprüchlichen Werten, kleiner gewinnt. Bei Gleichstand entscheidet das Alphabet. */
    public static function rank(string $source): int
    {
        return match ($source) {
            'dbv' => 1,
            'manual' => 3,
            default => 2,
        };
    }

    /**
     * Die sicheren Treffer kommen zuerst dran (Kennung, dann Schlüssel). Ein schon getroffenes Turnier
     * steht für andere Zeilen nicht mehr zur Wahl, sonst überschrieben sich zwei Zeilen gegenseitig.
     *
     * @param list<array<string, mixed>> $rows CalendarRow
     * @param list<array<string, mixed>> $existing je Turnier: id, title, place, start_date, end_date, organizer,
     *     classes (Liste), sources (Liste aus source, external_id, source_key)
     * @return list<array{row: array<string, mixed>, result: string, event_id: ?int, suspects: list<int>}>
     *     result: new, match, suspect oder duplicate_in_file
     */
    public static function match(string $source, array $rows, array $existing): array
    {
        $rows = array_values($rows);
        $events = array_column($existing, null, 'id');
        $results = self::duplicates($rows);
        // Fiel eine Zeile mit anderem Termin weg, ist offen, welcher Termin zum gespeicherten Turnier gehört.
        $unsure = [];
        foreach (array_keys($results) as $i) {
            foreach ($rows as $other) {
                if ($other['source_key'] === $rows[$i]['source_key'] && !self::sameDate($other, $rows[$i])) {
                    $unsure[$rows[$i]['source_key']] = true;
                }
            }
        }
        $free = $events;

        $assign = static function (int $i, int $id) use (&$results, &$free): void {
            $results[$i] = ['match', $id, []];
            unset($free[$id]);
        };

        // 1. Gleiche Quelle, gleiche Kennung.
        $byId = [];
        foreach ($events as $id => $event) {
            foreach ($event['sources'] as $s) {
                if ($s['source'] === $source && $s['external_id'] !== null) {
                    $byId[$s['external_id']] = $id;
                }
            }
        }
        foreach ($rows as $i => $row) {
            $id = $row['external_id'] === null ? null : ($byId[$row['external_id']] ?? null);
            if (!isset($results[$i]) && $id !== null && isset($free[$id])) {
                $assign($i, $id);
            }
        }

        // 2. Gleiche Quelle, gleicher Schlüssel. Zuerst mit gleichem Termin, danach verschobene Turniere.
        foreach ([true, false] as $sameDate) {
            // Nur zuordnen, wenn Zeile und Turnier eindeutig zueinander passen, sonst entschiede die Zeilenreihenfolge.
            $candidates = [];
            $claims = [];
            foreach ($rows as $i => $row) {
                $candidates[$i] = isset($results[$i]) ? [] : self::byKey($source, $row, $free, $sameDate);
                foreach ($candidates[$i] as $id) {
                    $claims[$id] = ($claims[$id] ?? 0) + 1;
                }
            }
            foreach ($candidates as $i => $ids) {
                $sure = $sameDate || !isset($unsure[$rows[$i]['source_key']]);
                if ($sure && count($ids) === 1 && $claims[$ids[0]] === 1) {
                    $assign($i, $ids[0]);
                } elseif (!$sameDate && $ids !== []) {
                    $results[$i] = ['suspect', null, $ids];
                }
            }
        }

        // 3. Mögliche Dubletten, sonst neu.
        foreach ($rows as $i => $row) {
            if (!isset($results[$i])) {
                $ids = array_keys(array_filter($free, static fn(array $e): bool => self::looksSame($source, $row, $e)));
                $results[$i] = $ids === [] ? ['new', null, []] : ['suspect', null, $ids];
            }
        }

        $out = [];
        foreach ($rows as $i => $row) {
            [$result, $eventId, $suspects] = $results[$i];
            $out[] = ['row' => $row, 'result' => $result, 'event_id' => $eventId, 'suspects' => $suspects];
        }
        return $out;
    }

    /**
     * Zeilen, die ein Turnier derselben Datei wiederholen: gleiche Kennung, oder gleicher Schlüssel ohne verschiedene Kennungen.
     *
     * @return array<int, array{0: string, 1: null, 2: array{}}>
     */
    private static function duplicates(array $rows): array
    {
        $found = [];
        $ids = [];
        $keys = [];
        // Zuerst die Zeilen mit Kennung, damit eine Zeile ohne Kennung nie eine mit Kennung verdrängt.
        foreach ([true, false] as $withId) {
            foreach ($rows as $i => $row) {
                $id = $row['external_id'];
                if (($id !== null) !== $withId) {
                    continue;
                }
                if ($withId ? isset($ids[$id]) : isset($keys[$row['source_key']])) {
                    $found[$i] = ['duplicate_in_file', null, []];
                    continue;
                }
                if ($withId) {
                    $ids[$id] = true;
                }
                $keys[$row['source_key']] = true;
            }
        }
        return $found;
    }

    /** @return list<int> Turniere mit gleichem Schlüssel, deren Kennung der Zeile nicht widerspricht */
    private static function byKey(string $source, array $row, array $events, bool $sameDate): array
    {
        $ids = [];
        foreach ($events as $id => $event) {
            if ($sameDate && !self::sameDate($row, $event)) {
                continue;
            }
            foreach ($event['sources'] as $s) {
                if ($s['source'] === $source && $s['source_key'] === $row['source_key']
                    && ($s['external_id'] === null || $row['external_id'] === null)) {
                    $ids[] = $id;
                    break;
                }
            }
        }
        return $ids;
    }

    private static function looksSame(string $source, array $row, array $event): bool
    {
        if (!self::sameDate($row, $event)) {
            return false;
        }
        $rowClasses = array_keys($row['classes']);
        $common = count(array_intersect($rowClasses, $event['classes']));
        $rowPlace = self::fold($row['place'] ?? '');
        $eventPlace = self::fold($event['place'] ?? '');
        if ($common === 0 || ($rowPlace !== '' && $eventPlace !== '' && $rowPlace !== $eventPlace)) {
            return false;
        }
        if (!in_array($source, array_column($event['sources'], 'source'), true)) {
            return true;
        }
        // Dieselbe Quelle: nur eine Umbenennung, also gleicher Veranstalter und genau dieselben Altersklassen.
        return self::fold($row['organizer']) === self::fold($event['organizer'])
            && $common === count($rowClasses) && $common === count($event['classes']);
    }

    private static function sameDate(array $row, array $event): bool
    {
        return $row['start_date'] === $event['start_date'] && $row['end_date'] === $event['end_date'];
    }

    private static function fold(string $value): string
    {
        return mb_strtolower(RowBuilder::clean($value), 'UTF-8');
    }
}
