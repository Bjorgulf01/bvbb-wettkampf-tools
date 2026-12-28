<?php
declare(strict_types=1);

namespace App\Calendar;

/** Erkennt das Dateiformat am Inhalt. Der Dateiname spielt keine Rolle. */
final class FormatDetector
{
    /** Ab so vielen Erkennungsspalten ist ein DBV-Export gemeint, und fehlende Spalten werden genannt. */
    private const MIN_MARKERS = 3;

    /** In der Turnierliste nicht erlaubt: DBV hat einen eigenen Export, MANUAL sind von Hand angelegte Turniere. */
    private const RESERVED_SOURCES = ['DBV', 'MANUAL'];

    /**
     * @param list<string> $header
     * @param array<int, array<string, string>> $rows
     * @throws CalendarFileException
     */
    public static function detect(array $header, array $rows): CalendarFormat
    {
        $formats = in_array('Format', $header, true) ? self::values($rows, 'Format') : [];
        $lists = array_filter($formats, static fn(string $f): bool => str_starts_with($f, TournamentList::PREFIX));
        if ($lists !== []) {
            $unknown = array_diff($lists, [TournamentList::NAME]);
            if ($unknown !== []) {
                throw new CalendarFileException('unsupported_version', detail: mb_substr((string) reset($unknown), 0, 60, 'UTF-8'));
            }
            if (count($formats) > 1) {
                throw new CalendarFileException('unknown_format');
            }
            self::requireColumns($header, TournamentList::REQUIRED);
            self::checkSource(self::values($rows, 'Quelle'));
            return new TournamentList();
        }
        $markers = array_intersect(DbvExport::MARKERS, $header);
        // Name, Veranstalter und Turnier-Link hat auch die Turnierliste. Sie allein machen keinen DBV-Export.
        if (count($markers) >= self::MIN_MARKERS && array_diff($markers, TournamentList::REQUIRED) !== []) {
            self::requireColumns($header, DbvExport::REQUIRED);
            return new DbvExport();
        }
        throw new CalendarFileException('unknown_format');
    }

    /** @return list<string> verschiedene Werte einer Spalte */
    private static function values(array $rows, string $column): array
    {
        return array_values(array_unique(array_map(
            static fn(array $row): string => RowBuilder::clean($row[$column]),
            $rows
        )));
    }

    private static function requireColumns(array $header, array $required): void
    {
        $missing = array_values(array_diff($required, $header));
        if ($missing !== []) {
            throw new CalendarFileException('missing_columns', $missing);
        }
    }

    /** @param list<string> $sources */
    private static function checkSource(array $sources): void
    {
        if (count($sources) !== 1) {
            throw new CalendarFileException('mixed_sources');
        }
        if (preg_match('/^[A-Z0-9]{2,20}$/D', $sources[0]) !== 1 || in_array($sources[0], self::RESERVED_SOURCES, true)) {
            throw new CalendarFileException('bad_source');
        }
    }
}
