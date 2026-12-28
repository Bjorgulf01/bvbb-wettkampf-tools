<?php
declare(strict_types=1);

namespace App\Domain;

/**
 * Prüft und normalisiert die Stammdaten eines Turniers (Design Turnierabrechnung 8.3).
 * Die Rechteprüfung liegt beim Aufrufer: Unbekannte Felder müssen vorher abgelehnt sein.
 * Zahlen kommen von der Schnittstelle als Zahlen und werden nicht aus Text umgewandelt.
 */
final class TournamentInput
{
    /** Prüfregeln: Typ, Grenze, Pflicht. string: Länge in Zeichen; int: [min, max]. */
    public const RULES = [
        'title' => ['string', 190, true],
        'place' => ['string', 190, true],
        'start_date' => ['date', null, true],
        'end_date' => ['date', null, true],
        'base_fee_cents' => ['int', [0, Fee::MAX_CENTS], true],
        'sibling_pct' => ['int', [0, 1000], true],
        'cancel_pct' => ['int', [0, 1000], true],
        'guest_pct' => ['int', [0, 1000], false],
        'account' => ['string', 100, false],
        'info' => ['string', 2000, false],
    ];

    /** Felder, in denen Zeilenumbruch und Tabulator erlaubt sind. */
    private const MULTILINE = ['info'];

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
            $ok = true;
            switch ($type) {
                case 'string':
                    if (is_string($value) && mb_check_encoding($value, 'UTF-8')) {
                        $value = (string) preg_replace(PlayerInput::EDGE_SPACE, '', $value);
                        $control = in_array($field, self::MULTILINE, true) ? '/[^\P{Cc}\t\n\r]/u' : '/\p{Cc}/u';
                        if (mb_strlen($value, 'UTF-8') > $limit || preg_match($control, $value) === 1) {
                            $ok = false;
                        } elseif ($value === '') {
                            $value = null;
                        }
                    } elseif ($value !== null) {
                        $ok = false;
                    }
                    break;
                case 'int':
                    if ($value !== null && (!is_int($value) || $value < $limit[0] || $value > $limit[1])) {
                        $ok = false;
                    }
                    break;
                case 'date':
                    $ok = $value === null || self::isDate($value);
                    break;
            }
            if ($ok && $required && $value === null) {
                $ok = false;
            }
            if ($ok) {
                $data[$field] = $value;
            } else {
                $invalid[] = (string) $field;
            }
        }
        // Ende nicht vor dem Anfang, gegen die zusammengeführten Werte (gesendet vor gespeichert).
        if (!in_array('start_date', $invalid, true) && !in_array('end_date', $invalid, true)) {
            $start = $data['start_date'] ?? $current['start_date'] ?? null;
            $end = $data['end_date'] ?? $current['end_date'] ?? null;
            if (is_string($start) && is_string($end) && $end < $start) {
                $invalid[] = 'end_date';
                unset($data['end_date']);
            }
        }
        return [$data, $invalid];
    }

    /**
     * Prüft ein neues Turnier: Pflichtfelder müssen da sein, das Konto muss in der Liste stehen.
     *
     * @param array<string, mixed> $body
     * @param list<string> $fields erlaubte Felder, bestimmen die Reihenfolge der ungültigen
     * @param list<string> $accounts aktive Konten
     * @return array{0: array<string, mixed>, 1: list<string>} [Daten, ungültige Felder]
     */
    public static function validateNew(array $body, array $fields, array $accounts): array
    {
        $required = array_fill_keys(array_filter($fields, static fn(string $f): bool => self::RULES[$f][2]), null);
        [$data, $invalid] = self::validate($body + $required, null);
        if (isset($data['account']) && !in_array($data['account'], $accounts, true)) {
            $invalid[] = 'account';
        }
        return [$data, array_values(array_intersect($fields, $invalid))];
    }

    /** AK-Jahr eines Turniers: Jahr des Anfangsdatums. */
    public static function akYear(string $startDate): int
    {
        return (int) substr($startDate, 0, 4);
    }

    private static function isDate(mixed $value): bool
    {
        return is_string($value) && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $value, $m) === 1
            && checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
    }
}
