<?php
declare(strict_types=1);

namespace App\Calendar;

/**
 * Eine hochgeladene Kalenderdatei lässt sich nicht lesen. Die Schnittstelle macht aus reason den Anzeigetext.
 * reason: empty, not_utf8, not_csv, unknown_format, unsupported_version, mixed_sources, bad_source, missing_columns.
 * too_many_rows meldet die Schnittstelle als zu große Datei.
 */
final class CalendarFileException extends \RuntimeException
{
    /**
     * @param list<string> $columns fehlende Spalten bei missing_columns
     * @param string $detail gelesenes Format bei unsupported_version
     */
    public function __construct(public readonly string $reason, public readonly array $columns = [], public readonly string $detail = '')
    {
        parent::__construct('Kalenderdatei: ' . $reason);
    }
}
