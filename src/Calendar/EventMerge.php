<?php
declare(strict_types=1);

namespace App\Calendar;

/**
 * Führt die Werte mehrerer Quellen zu einem Turnier zusammen und vergleicht sie mit dem gespeicherten
 * (Plan Turnierplanung S4). Ohne Datenbank.
 */
final class EventMerge
{
    /** Einzelwerte eines Turniers in calendar_events, dazu kommen die Altersklassen. */
    public const FIELDS = ['title', 'place', 'postal_code', 'country', 'start_date', 'end_date', 'entry_deadline', 'organizer',
        'event_type', 'category', 'tournament_url', 'announcement_url', 'cancelled'];

    private const DATES = ['start_date', 'end_date'];

    /**
     * Zuletzt gelesene Werte einer Quelle. Ist ein Wert in der neuen Datei leer, bleibt der alte.
     *
     * @param array<string, mixed> $row CalendarRow
     * @param array<string, mixed> $old bisherige Werte dieser Quelle
     * @return array<string, mixed> FIELDS und classes (Altersklasse zu Disziplinen)
     */
    public static function sourceValues(array $row, array $old = []): array
    {
        $values = [];
        foreach (self::FIELDS as $field) {
            $values[$field] = self::isEmpty($row[$field]) ? ($old[$field] ?? $row[$field]) : $row[$field];
        }
        $values['classes'] = $row['classes'] === [] ? ($old['classes'] ?? []) : $row['classes'];
        return $values;
    }

    /**
     * Je Feld der erste nicht leere Wert nach dem Vorrang der Quellen, Altersklassen vereinigt.
     * Abgesagt gilt, sobald eine Quelle es meldet: Der DBV-Export kennt keine Absage, sein „nein“ sagt nichts.
     *
     * @param list<array<string, mixed>> $sources mit source und values
     * @return array<string, mixed> FIELDS und classes
     */
    public static function combine(array $sources): array
    {
        usort($sources, static fn(array $a, array $b): int => [CalendarMatcher::rank($a['source']), $a['source']]
            <=> [CalendarMatcher::rank($b['source']), $b['source']]);
        $target = array_fill_keys(self::FIELDS, null);
        $found = [];
        foreach ($sources as ['values' => $values]) {
            foreach (self::FIELDS as $field) {
                if (self::isEmpty($target[$field])) {
                    $target[$field] = $values[$field] ?? $target[$field];
                }
            }
            foreach ($values['classes'] ?? [] as $ak => $disciplines) {
                $found[$ak] ??= $disciplines;
            }
        }
        $target['cancelled'] = in_array(true, array_map(static fn(array $s): bool => (bool) ($s['values']['cancelled'] ?? false), $sources), true);
        $target['classes'] = RowBuilder::classes($found);
        return $target;
    }

    /**
     * Unterschiede zwischen gespeichertem Turnier und den Werten der Quellen. Leere Werte zählen nicht.
     * kept_manual: von Hand geändert, der gespeicherte Wert bleibt. Anfang und Ende gelten dabei zusammen,
     * sonst könnte das Ende vor den Anfang geraten.
     *
     * @param array<string, mixed> $event FIELDS, classes (Liste), disciplines (Altersklasse zu Disziplinen), manual_fields (Liste)
     * @param array<string, mixed> $target aus combine()
     * @return list<array{field: string, old: mixed, new: mixed, kept_manual: bool}>
     */
    public static function changes(array $event, array $target): array
    {
        $manual = $event['manual_fields'];
        if (array_intersect(self::DATES, $manual) !== []) {
            $manual = [...$manual, ...self::DATES];
        }
        $changes = [];
        foreach (self::FIELDS as $field) {
            if (!self::isEmpty($target[$field]) && $target[$field] !== $event[$field]) {
                $changes[] = ['field' => $field, 'old' => $event[$field], 'new' => $target[$field], 'kept_manual' => in_array($field, $manual, true)];
            }
        }
        $classes = array_keys($target['classes']);
        $keepClasses = in_array('classes', $manual, true);
        if ($classes !== [] && $classes !== $event['classes']) {
            $changes[] = ['field' => 'classes', 'old' => $event['classes'], 'new' => $classes, 'kept_manual' => $keepClasses];
        }
        if (!$keepClasses) {
            $old = [];
            $new = [];
            foreach ($target['classes'] as $ak => $disciplines) {
                $before = $event['disciplines'][$ak] ?? null;
                if ($disciplines !== null && in_array($ak, $event['classes'], true) && $before !== $disciplines) {
                    $old[] = trim($ak . ' ' . $before);
                    $new[] = $ak . ' ' . $disciplines;
                }
            }
            if ($new !== []) {
                $changes[] = ['field' => 'disciplines', 'old' => implode(', ', $old), 'new' => implode(', ', $new), 'kept_manual' => false];
            }
        }
        return $changes;
    }

    /** „nein“ bei cancelled ist ein Wert, kein leeres Feld. */
    private static function isEmpty(mixed $value): bool
    {
        return $value === null || $value === '';
    }
}
