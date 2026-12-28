<?php
declare(strict_types=1);

namespace App\Calendar;

/** Liest eine CSV-Datei mit Kopfzeile, Trennzeichen „;“ und Zeichensatz UTF-8. */
final class CsvReader
{
    /** Mehr Spalten hat keine der bekannten Dateien. Die Grenze schützt den Speicher. */
    private const MAX_COLUMNS = 200;

    /**
     * Zeilennummern zählen wie in Excel: Die Kopfzeile ist 1, ein Zeilenumbruch in Anführungszeichen zählt nicht mit.
     * Leere Zeilen fehlen im Ergebnis. broken: nicht gelesene Zeilen, mit mehr Werten als Spalten oder mit einem Wert,
     * der Zeilenumbruch und „;“ enthält (ein falsches Anführungszeichen hat dann weitere Zeilen verschluckt).
     *
     * @param int $maxRows Bei mehr Zeilen bricht das Lesen ab, bevor der Speicher voll ist.
     * @return array{header: list<string>, rows: array<int, array<string, string>>, broken: list<int>}
     * @throws CalendarFileException
     */
    public static function read(string $bytes, int $maxRows = PHP_INT_MAX): array
    {
        if (str_starts_with($bytes, "\xEF\xBB\xBF")) {
            $bytes = substr($bytes, 3);
        }
        if (trim($bytes) === '') {
            throw new CalendarFileException('empty');
        }
        // Excel-Dateien sind ZIP-Archive. Vor dem Zeichensatz prüfen, sonst wäre die Meldung irreführend.
        if (str_starts_with($bytes, "PK\x03\x04") || str_contains($bytes, "\0")) {
            throw new CalendarFileException('not_csv');
        }
        if (!mb_check_encoding($bytes, 'UTF-8')) {
            throw new CalendarFileException('not_utf8');
        }

        if (!str_contains($bytes, "\n")) {
            $bytes = str_replace("\r", "\n", $bytes);
        }

        $stream = fopen('php://temp', 'r+b');
        if ($stream === false) {
            throw new \RuntimeException('Speicher-Stream lässt sich nicht öffnen');
        }
        $header = null;
        $rows = [];
        $broken = [];
        $line = 0;
        $start = 0;
        try {
            fwrite($stream, $bytes);
            rewind($stream);
            while (($values = fgetcsv($stream, null, ';', '"', '')) !== false) {
                $line++;
                $recordStart = $start;
                $start = (int) ftell($stream);
                if ($start >= strlen($bytes) && self::hasOpenQuote(substr($bytes, $recordStart))) {
                    throw new CalendarFileException('not_csv');
                }
                if (count($values) > self::MAX_COLUMNS) {
                    throw new CalendarFileException('unknown_format');
                }
                $values = array_map(static fn(?string $v): string => $v ?? '', $values);
                if (trim(implode('', $values)) === '') {
                    continue;
                }
                if ($header === null) {
                    $header = array_map(RowBuilder::clean(...), $values);
                    if (count($header) < 2) {
                        throw new CalendarFileException('not_csv');
                    }
                    continue;
                }
                if (count($rows) + count($broken) >= $maxRows) {
                    throw new CalendarFileException('too_many_rows');
                }
                $swallowed = array_filter($values, static fn(string $v): bool => str_contains($v, "\n") && str_contains($v, ';'));
                if ($swallowed !== [] || trim(implode('', array_slice($values, count($header)))) !== '') {
                    $broken[] = $line;
                    continue;
                }
                $row = [];
                foreach ($header as $i => $name) {
                    $row[$name] ??= $values[$i] ?? '';
                }
                $rows[$line] = $row;
            }
        } finally {
            fclose($stream);
        }
        if ($rows === []) {
            throw new CalendarFileException($broken === [] ? 'empty' : 'not_csv');
        }
        return ['header' => $header, 'rows' => $rows, 'broken' => $broken];
    }

    /** Beginnt im letzten Datensatz ein Wert mit Anführungszeichen, das nie geschlossen wird? Er hätte den Rest der Datei verschluckt. */
    private static function hasOpenQuote(string $record): bool
    {
        $length = strlen($record);
        $pos = 0;
        while ($pos < $length) {
            $pos += strspn($record, " \t", $pos);
            if ($pos < $length && $record[$pos] === '"') {
                $pos++;
                while (true) {
                    $quote = strpos($record, '"', $pos);
                    if ($quote === false) {
                        return true;
                    }
                    $pos = $quote + 1;
                    if ($pos < $length && $record[$pos] === '"') {
                        $pos++;
                        continue;
                    }
                    break;
                }
            }
            $next = strpos($record, ';', $pos);
            if ($next === false) {
                return false;
            }
            $pos = $next + 1;
        }
        return false;
    }
}
