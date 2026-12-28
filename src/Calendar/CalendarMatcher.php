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
     *     classes (Liste), sources (Liste aus source, external_id, source_key, values: zuletzt gelesene Werte der Quelle)
     * @return list<array{row: array<string, mixed>, result: string, event_id: ?int, suspects: list<int>}>
     *     result: new, match, suspect oder duplicate_in_file
     */
    public static function match(string $source, array $rows, array $existing): array
    {
        $rows = array_values($rows);
        $events = array_column($existing, null, 'id');
        $results = self::duplicates($rows);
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

        // Turniere, zu denen eine schon erledigte Zeile (doppelt oder über die Kennung vergeben) genau passt:
        // nicht als verschoben behandeln.
        $held = [];
        foreach ($rows as $i => $row) {
            if (isset($results[$i])) {
                $held += array_flip(self::byKey($source, $row, $free, true));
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
                if (count($ids) === 1 && $claims[$ids[0]] === 1 && ($sameDate || !isset($held[$ids[0]]))) {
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
     * Zeilen, die ein Turnier derselben Datei wiederholen: gleiche Kennung, oder gleicher Schlüssel
     * und gleicher Termin ohne verschiedene Kennungen. Gleicher Name an einem anderen Termin ist ein eigenes Turnier.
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
                $key = $row['start_date'] . '|' . $row['end_date'] . '|' . $row['source_key'];
                if (($id !== null) !== $withId) {
                    continue;
                }
                if ($withId ? isset($ids[$id]) : isset($keys[$key])) {
                    $found[$i] = ['duplicate_in_file', null, []];
                    continue;
                }
                if ($withId) {
                    $ids[$id] = true;
                }
                $keys[$key] = true;
            }
        }
        return $found;
    }

    /** @return list<int> Turniere mit gleichem Schlüssel, deren Kennung der Zeile nicht widerspricht */
    private static function byKey(string $source, array $row, array $events, bool $sameDate): array
    {
        $ids = [];
        foreach ($events as $id => $event) {
            if ($sameDate && !self::sameDate($row, self::asRead($source, $event) ?? $event)) {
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

    /**
     * Kennt die Quelle das Turnier schon, zählt auch, was sie selbst zuletzt gemeldet hat: Die gespeicherten Werte
     * können von einer anderen Quelle oder von Hand stammen, dann fiele eine Umbenennung nicht auf.
     */
    private static function looksSame(string $source, array $row, array $event): bool
    {
        $read = self::asRead($source, $event);
        return self::resembles($row, $event, $read !== null) || ($read !== null && self::resembles($row, $read, true));
    }

    /** Das Turnier mit den zuletzt gelesenen Werten dieser Quelle, null wenn sie es nicht kennt. */
    private static function asRead(string $source, array $event): ?array
    {
        foreach ($event['sources'] as $s) {
            if ($s['source'] === $source) {
                $values = $s['values'] ?? null;
                return $values === null ? $event : ['classes' => array_keys($values['classes'])] + $values;
            }
        }
        return null;
    }

    private static function resembles(array $row, array $event, bool $sameSource): bool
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
        if (!$sameSource) {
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
