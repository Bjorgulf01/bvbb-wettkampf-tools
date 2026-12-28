<?php
declare(strict_types=1);

namespace App\Calendar;

/**
 * Adapter für ein Dateiformat. FormatDetector wählt ihn und hat Pflichtspalten und Quelle dann schon geprüft.
 * Aufbau einer gelesenen Zeile (CalendarRow): siehe RowBuilder::build().
 */
interface CalendarFormat
{
    public function name(): string;

    /**
     * @param list<string> $header
     * @param array<int, array<string, string>> $rows Schlüssel ist die Zeile in der Tabelle
     * @return array{source: string, list_date: ?string, rows: list<array<string, mixed>>,
     *     issues: list<array{line: int, code: string, detail: string}>, unknown: list<string>,
     *     dropped: list<array{organizer: string, title: string}>} dropped: Turniere, deren Zeile wegen des Datums entfällt
     */
    public function parse(array $header, array $rows): array;
}
