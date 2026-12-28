<?php
declare(strict_types=1);

namespace App\Calendar;

use App\Domain\PlayerInput;

/** Gemeinsame Prüfungen der Dateiformate: baut aus Texten eine Kalenderzeile und sammelt Befunde. */
final class RowBuilder
{
    /** Altersklassen der Turnierplanung in Anzeigereihenfolge. */
    public const CLASSES = ['U09', 'U11', 'U13', 'U15', 'U17', 'U19', 'O19'];

    /** Höchstlängen wie in calendar_events. */
    private const LIMITS = ['title' => 190, 'place' => 190, 'postal_code' => 12, 'country' => 60, 'organizer' => 40,
        'event_type' => 40, 'category' => 100];
    private const URL_LIMIT = 500;
    private const ID_LIMIT = 64;

    /** @var list<array{line: int, code: string, detail: string}> */
    private array $issues = [];

    /** @var list<array{organizer: string, title: string}> */
    private array $dropped = [];

    /** @return list<array{line: int, code: string, detail: string}> */
    public function issues(): array
    {
        return $this->issues;
    }

    /** @return list<array{organizer: string, title: string}> Turniere, deren Zeile wegen des Datums entfällt */
    public function dropped(): array
    {
        return $this->dropped;
    }

    public function issue(int $line, string $code, string $detail): void
    {
        $this->issues[] = ['line' => $line, 'code' => $code, 'detail' => mb_substr($detail, 0, 100, 'UTF-8')];
    }

    /** Leerraum und Steuerzeichen zu einem Leerzeichen, Ränder weg. */
    public static function clean(string $value): string
    {
        $value = (string) preg_replace('/[\s\p{Cc}\x{00A0}\x{2007}\x{202F}]+/u', ' ', $value);
        return (string) preg_replace(PlayerInput::EDGE_SPACE, '', $value);
    }

    /** Kalendertag in einem Jahr, das für Turniere möglich ist. Fängt Tippfehler wie das Jahr 0027 ab. */
    public static function isDay(int $year, int $month, int $day): bool
    {
        return $year >= 2000 && $year <= 2100 && checkdate($month, $day, $year);
    }

    /** TT.MM.JJJJ zu JJJJ-MM-TT, null bei einem ungültigen Datum. */
    public static function date(string $value): ?string
    {
        if (preg_match('/^(\d{2})\.(\d{2})\.(\d{4})$/D', self::clean($value), $m) !== 1
            || !self::isDay((int) $m[3], (int) $m[2], (int) $m[1])) {
            return null;
        }
        return $m[3] . '-' . $m[2] . '-' . $m[1];
    }

    /**
     * Prüft Name, Termin, Längen und Links. null: Die Zeile entfällt, der Grund steht in den Befunden.
     *
     * @param array<string, string> $text title, place, postal_code, country, start, end, deadline, organizer,
     *     event_type, category, tournament_url, announcement_url
     * @return array<string, mixed>|null die Felder line bis announcement_url einer CalendarRow
     */
    public function build(int $line, array $text): ?array
    {
        $text = array_map(self::clean(...), $text);
        if ($text['title'] === '') {
            $this->issue($line, 'missing_name', '');
            return null;
        }
        $start = self::date($text['start']);
        $end = self::date($text['end']);
        if ($start === null || $end === null || $end < $start) {
            $this->issue($line, 'bad_date', $text['start'] . ' – ' . $text['end']);
            $this->dropped[] = ['organizer' => $text['organizer'], 'title' => $text['title']];
            return null;
        }
        foreach (self::LIMITS as $field => $limit) {
            if (mb_strlen($text[$field], 'UTF-8') > $limit) {
                $this->issue($line, 'too_long', $text[$field]);
                $text[$field] = rtrim(mb_substr($text[$field], 0, $limit, 'UTF-8'));
            }
        }
        if ($text['organizer'] === '') {
            $this->issue($line, 'missing_organizer', $text['title']);
        }
        $deadline = null;
        if ($text['deadline'] !== '') {
            $deadline = self::date($text['deadline']);
            if ($deadline === null) {
                $this->issue($line, 'bad_deadline', $text['deadline']);
            }
        }
        $optional = static fn(string $field): ?string => $text[$field] === '' ? null : $text[$field];
        return [
            'line' => $line,
            'title' => $text['title'],
            'place' => $optional('place'),
            'postal_code' => $optional('postal_code'),
            'country' => $optional('country'),
            'start_date' => $start,
            'end_date' => $end,
            'entry_deadline' => $deadline,
            'organizer' => $text['organizer'],
            'event_type' => $optional('event_type'),
            'category' => $optional('category'),
            'tournament_url' => $this->url($line, $text['tournament_url']),
            'announcement_url' => $this->url($line, $text['announcement_url']),
        ];
    }

    /**
     * Ergänzt die Zeile um die Felder, die vom Format abhängen.
     *
     * @param array<string, mixed> $row aus build()
     * @param bool|null $cancelled null: Die Datei sagt es nicht
     * @param array<string, ?string> $classes Altersklasse zu Disziplinen
     * @return array<string, mixed>
     */
    public function finish(array $row, ?bool $cancelled, array $classes, string $externalId, bool $inScope, ?int $priority): array
    {
        $externalId = mb_strtoupper(self::clean($externalId), 'UTF-8');
        // Nur ASCII: Die Datenbank unterscheidet zum Beispiel „Ä1“ und „A1“ nicht.
        if (strlen($externalId) > self::ID_LIMIT || preg_match('/[^\x20-\x7E]/', $externalId) === 1) {
            $this->issue($row['line'], 'bad_id', $externalId);
            $externalId = '';
        }
        if ($inScope && $classes === []) {
            $this->issue($row['line'], 'missing_class', $row['title']);
        }
        return $row + [
            'cancelled' => $cancelled,
            'classes' => $classes,
            'external_id' => $externalId === '' ? null : $externalId,
            'source_key' => CalendarMatcher::sourceKey($row['start_date'], $row['organizer'], $row['title']),
            'in_scope' => $inScope,
            'default_priority' => $priority,
        ];
    }

    /**
     * Schreibweisen der Dateien zu den Altersklassen der App: U9 wird U09, U22 wird O19, O35 entfällt.
     * Stehen U22 und O19 da, gelten die Disziplinen von O19.
     *
     * @param array<string, ?string> $found
     * @return array<string, ?string> in der Reihenfolge von CLASSES
     */
    public static function classes(array $found): array
    {
        $found += array_key_exists('U9', $found) ? ['U09' => $found['U9']] : [];
        $found += array_key_exists('U22', $found) ? ['O19' => $found['U22']] : [];
        $classes = [];
        foreach (self::CLASSES as $ak) {
            if (array_key_exists($ak, $found)) {
                $classes[$ak] = $found[$ak];
            }
        }
        return $classes;
    }

    /** Nur http und https, alles andere (zum Beispiel javascript:) ist kein Link. */
    public static function isUrl(string $value): bool
    {
        return preg_match('~^https?://[^\s<>"]+$~iuD', $value) === 1;
    }

    private function url(int $line, string $value): ?string
    {
        if ($value === '') {
            return null;
        }
        if (!self::isUrl($value) || mb_strlen($value, 'UTF-8') > self::URL_LIMIT) {
            $this->issue($line, 'bad_url', $value);
            return null;
        }
        return $value;
    }
}
