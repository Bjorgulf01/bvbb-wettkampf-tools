<?php
declare(strict_types=1);

namespace App\Calendar;

use App\Domain\PlayerInput;

/**
 * Prüft und normalisiert ein von Hand angelegtes oder geändertes Kalenderturnier.
 * Die Rechteprüfung liegt beim Aufrufer: Unbekannte Felder müssen vorher abgelehnt sein.
 */
final class CalendarInput
{
    /** Prüfregeln: Typ, Länge, Pflicht. Längen wie in calendar_events. */
    public const RULES = [
        'title' => ['string', 190, true],
        'place' => ['string', 190, false],
        'postal_code' => ['string', 12, false],
        'country' => ['string', 60, false],
        'start_date' => ['date', null, true],
        'end_date' => ['date', null, true],
        'entry_deadline' => ['date', null, false],
        'category' => ['string', 100, false],
        'tournament_url' => ['url', 500, false],
        'announcement_url' => ['url', 500, false],
        'cancelled' => ['bool', null, true],
        'classes' => ['classes', null, true],
        'organizer' => ['string', 40, true],
    ];

    /**
     * @param array<string, mixed> $body nur Felder aus RULES
     * @param array<string, mixed>|null $current gespeichertes Turnier beim Ändern
     * @return array{0: array<string, mixed>, 1: list<string>} [Daten, ungültige Felder in der Reihenfolge von $body]
     */
    public static function validate(array $body, ?array $current): array
    {
        $data = [];
        $invalid = [];
        foreach ($body as $field => $value) {
            [$type, $limit, $required] = self::RULES[$field];
            $ok = match ($type) {
                'string', 'url' => self::text($value, $limit, $type === 'url'),
                'date' => $value === null || self::isDate($value),
                'bool' => is_bool($value),
                'classes' => self::isClassList($value),
            };
            if (!$ok || ($required && $value === null)) {
                $invalid[] = (string) $field;
                continue;
            }
            $data[$field] = $type === 'classes' ? array_values(array_intersect(RowBuilder::CLASSES, $value)) : $value;
        }
        $start = $data['start_date'] ?? $current['start_date'] ?? null;
        $end = $data['end_date'] ?? $current['end_date'] ?? null;
        if (array_intersect(['start_date', 'end_date'], $invalid) === [] && $start !== null && $end !== null && $end < $start) {
            $field = array_key_exists('end_date', $data) ? 'end_date' : 'start_date';
            $invalid[] = $field;
            unset($data[$field]);
        }
        return [$data, $invalid];
    }

    /** Kürzt den Rand, leerer Text wird null. */
    private static function text(mixed &$value, int $limit, bool $url): bool
    {
        if ($value === null) {
            return true;
        }
        if (!is_string($value) || !mb_check_encoding($value, 'UTF-8')) {
            return false;
        }
        $value = (string) preg_replace(PlayerInput::EDGE_SPACE, '', $value);
        if ($value === '') {
            $value = null;
            return true;
        }
        return mb_strlen($value, 'UTF-8') <= $limit && preg_match('/\p{Cc}/u', $value) !== 1 && (!$url || RowBuilder::isUrl($value));
    }

    /** Gültiges Datum als JJJJ-MM-TT. */
    public static function isDate(mixed $value): bool
    {
        return is_string($value) && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $value, $m) === 1
            && RowBuilder::isDay((int) $m[1], (int) $m[2], (int) $m[3]);
    }

    private static function isClassList(mixed $value): bool
    {
        if (!is_array($value) || !array_is_list($value)) {
            return false;
        }
        foreach ($value as $i => $ak) {
            if (!in_array($ak, RowBuilder::CLASSES, true) || array_search($ak, $value, true) !== $i) {
                return false;
            }
        }
        return true;
    }
}
