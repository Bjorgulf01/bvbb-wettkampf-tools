<?php
declare(strict_types=1);

use App\Calendar\CalendarFileException;
use App\Calendar\CsvReader;
use App\Calendar\FormatDetector;

/** Liest eine erfundene Datei aus tests/fixtures/calendar. */
$file = static fn(string $name): string => (string) file_get_contents(__DIR__ . '/fixtures/calendar/' . $name);

/** Lesen, erkennen, auswerten wie die Schnittstelle. */
$parse = static function (string $bytes): array {
    $csv = CsvReader::read($bytes);
    $format = FormatDetector::detect($csv['header'], $csv['rows']);
    return ['name' => $format->name()] + $format->parse($csv['header'], $csv['rows']);
};

/** Grund der Ablehnung und die genannten Spalten. */
$reject = static function (string $bytes) use ($parse): array {
    try {
        $parse($bytes);
    } catch (CalendarFileException $e) {
        return [$e->reason, $e->columns];
    }
    return ['angenommen', []];
};

const LIST_HEADER = ['Format', 'Quelle', 'Stand', 'Kennung', 'Name', 'Beginn', 'Ende', 'Ort', 'Land', 'Veranstalter', 'Kategorie',
    'Bereich', 'Altersklassen', 'Meldeschluss', 'Abgesagt', 'Turnier-Link', 'Ausschreibung-Link'];

/** Turnierliste aus Zeilen, die von einer gültigen Zeile abweichen. $drop lässt Spalten weg. */
$list = static function (array $rows, array $drop = []): string {
    $base = ['Format' => 'BVBB-Turnierliste-1', 'Quelle' => 'BEC', 'Stand' => '27.12.2026', 'Name' => 'Muster Open', 'Beginn' => '05.02.2027',
        'Ende' => '07.02.2027', 'Veranstalter' => 'Badminton Europe', 'Bereich' => 'Jugend', 'Altersklassen' => 'U15', 'Abgesagt' => 'nein'];
    $header = array_values(array_diff(LIST_HEADER, $drop));
    $lines = [implode(';', $header)];
    foreach ($rows as $row) {
        $row += $base;
        $lines[] = implode(';', array_map(static fn(string $h): string => $row[$h] ?? '', $header));
    }
    return implode("\r\n", $lines) . "\r\n";
};

/** DBV-Export mit einer Zeile; $over ändert Spalten der ersten Testzeile. */
$dbv = static function (array $over) use ($file): string {
    $csv = CsvReader::read($file('dbv.csv'));
    $row = $over + reset($csv['rows']);
    return implode(';', $csv['header']) . "\n" . implode(';', array_map(static fn(string $h): string => $row[$h], $csv['header'])) . "\n";
};

$codes = static fn(array $res): array => array_map(static fn(array $i): string => $i['line'] . ' ' . $i['code'], $res['issues']);

return [
    'CSV: BOM, CRLF, Semikolon und Zeilenumbruch in Anführungszeichen, Zeilennummern' => function (): void {
        $csv = CsvReader::read("\xEF\xBB\xBFA;B\r\n\"x;1\";\"zwei\r\nZeilen\"\r\n\r\n\"sagt \"\"ja\"\"\"\r\n");
        assertSame(['A', 'B'], $csv['header']);
        assertSame([2 => ['A' => 'x;1', 'B' => "zwei\r\nZeilen"], 4 => ['A' => 'sagt "ja"', 'B' => '']], $csv['rows']);
        assertSame([], $csv['broken']);
    },
    'CSV: Zeile mit überzähligen Werten wird gemeldet statt verschoben gelesen' => function (): void {
        $csv = CsvReader::read("A;B\n1;2\n1;2;3\n4;5;;\n");
        assertSame([2 => ['A' => '1', 'B' => '2'], 4 => ['A' => '4', 'B' => '5']], $csv['rows']);
        assertSame([3], $csv['broken']);
        // Ein falsches Anführungszeichen verschluckt Zeilen bis zum nächsten. Das darf nicht still passieren.
        $csv = CsvReader::read("A;B\n\"1;2\n3;4\n5;\"6\"\n7;8\n");
        assertSame([[2], [3 => ['A' => '7', 'B' => '8']]], [$csv['broken'], $csv['rows']]);
        assertSame([2 => ['A' => '1', 'B' => '2']], CsvReader::read("A;B\r1;2\r")['rows'], 'nur CR als Zeilenende');
    },
    'kaputte Dateien: verständlicher Grund (Review Focus 3)' => function () use ($reject, $file): void {
        assertSame(['empty', []], $reject(''));
        assertSame(['empty', []], $reject("\xEF\xBB\xBF \r\n"));
        assertSame(['empty', []], $reject(strtok($file('dbv.csv'), "\n") . "\n"), 'nur die Kopfzeile');
        assertSame(['not_csv', []], $reject("PK\x03\x04\x14\x00\x06\x00abc;def"));
        assertSame(['not_csv', []], $reject("PK\x03\x04;ohne NUL\n1;2\n"));
        assertSame(['not_csv', []], $reject("A;B\n1;\x00\n"));
        assertSame(['not_csv', []], $reject("Nur Text ohne Spalten\nzweite Zeile\n"));
        assertSame(['not_csv', []], $reject("A;B\n\"offen;1\n2;3\n"), 'Anführungszeichen nicht geschlossen: Zeilen gingen sonst still verloren');
        assertSame(['not_csv', []], $reject("A;B\n1;2;3\n"), 'keine einzige lesbare Zeile');
        assertSame(['not_utf8', []], $reject((string) iconv('UTF-8', 'WINDOWS-1252', $file('dbv.csv'))));
        assertSame(['unknown_format', []], $reject("Lfd;Name;Vorname;Verein;AK\n1;Müßig;Lotta;SV Muster;U15\n"));
    },
    'Turnierliste: falsche Version, Quelle oder Spalten (Review Focus 3)' => function () use ($reject, $list): void {
        assertSame(['unsupported_version', []], $reject($list([['Format' => 'BVBB-Turnierliste-2']])));
        try {
            FormatDetector::detect(['Format'], [2 => ['Format' => 'BVBB-Turnierliste-2' . str_repeat('ü', 100)]]);
        } catch (CalendarFileException $e) {
            assertSame('BVBB-Turnierliste-2' . str_repeat('ü', 41), $e->detail, 'nennt das gelesene Format, gekürzt');
        }
        assertSame(['unknown_format', []], $reject($list([['Format' => 'A4']])));
        assertSame(['unknown_format', []], $reject($list([[]], ['Format'])), 'nicht als DBV-Export mit fehlenden Spalten melden');
        assertSame(['mixed_sources', []], $reject($list([[], ['Quelle' => 'XYZ']])));
        assertSame(['mixed_sources', []], $reject($list([[], ['Quelle' => '']])));
        foreach (['DBV', 'MANUAL', 'dbv', 'X', 'B C', str_repeat('A', 21)] as $bad) {
            assertSame(['bad_source', []], $reject($list([['Quelle' => $bad]])), $bad);
        }
        assertSame(['missing_columns', ['Beginn']], $reject($list([[]], ['Beginn'])));
        assertSame(['missing_columns', ['Quelle', 'Altersklassen']], $reject($list([[]], ['Altersklassen', 'Quelle'])));
    },
    'DBV: fehlende Spalten werden genannt, sonst unbekanntes Format' => function () use ($reject, $file): void {
        $head = static fn(string $from, string $to): string => (string) preg_replace('/' . $from . '/', $to, $file('dbv.csv'), 1);
        assertSame(['missing_columns', ['AK_U13']], $reject($head('AK_U13', 'AK_X')));
        assertSame(['missing_columns', ['Start-Datum']], $reject($head('Start-Datum', 'Beginn')));
        assertSame(['unknown_format', []], $reject("Name;Veranstalter;Ort\nMuster;X;Y\n"));
    },
    'Erkennung am Inhalt, Reihenfolge egal, zusätzliche Spalte gemeldet' => function () use ($parse, $file, $list): void {
        $dbv = $parse($file('dbv.csv'));
        assertSame(['DBV-Export', 'dbv', null, []], [$dbv['name'], $dbv['source'], $dbv['list_date'], $dbv['unknown']]);
        $bec = $parse($file('turnierliste.csv'));
        assertSame(['BVBB-Turnierliste-1', 'bec', '2026-12-27', []], [$bec['name'], $bec['source'], $bec['list_date'], $bec['unknown']]);
        foreach (['dbv.csv' => $dbv, 'turnierliste.csv' => $bec] as $name => $expected) {
            $csv = CsvReader::read($file($name));
            $header = array_reverse(array_merge($csv['header'], ['Bemerkung']));
            $quote = static fn(string $v): string => '"' . str_replace('"', '""', $v) . '"';
            $text = implode(';', $header) . "\n";
            foreach ($csv['rows'] as $row) {
                $text .= implode(';', array_map(static fn(string $h): string => $quote($row[$h] ?? 'x'), $header)) . "\n";
            }
            $res = $parse($text);
            assertSame(['Bemerkung'], $res['unknown'], $name);
            assertSame($expected['rows'], $res['rows'], $name);
        }
        assertSame('xyz', $parse($list([['Quelle' => 'XYZ']]))['source'], 'neue Quelle ohne Programmänderung');
    },
    'DBV: Werte der Testdatei' => function () use ($parse, $file): void {
        $res = $parse($file('dbv.csv'));
        assertSame([], $res['issues']);
        $rows = $res['rows'];
        assertSame(range(2, 11), array_column($rows, 'line'));
        $d = 'Einzel/Doppel/Mixed';
        assertSame([
            'line' => 2, 'title' => '12. Int. Muster-Cup U15', 'place' => 'Musterstadt', 'postal_code' => '01234', 'country' => 'Deutschland',
            'start_date' => '2027-03-30', 'end_date' => '2027-04-01', 'entry_deadline' => '2027-03-09', 'organizer' => 'DBV',
            'event_type' => 'Rangliste', 'category' => 'A', 'tournament_url' => null, 'announcement_url' => 'https://muster.example/ausschreibung/12',
            'cancelled' => false, 'classes' => ['U15' => $d], 'external_id' => null, 'source_key' => '2027|dbv|12. int. muster-cup u15',
            'in_scope' => true, 'default_priority' => null,
        ], $rows[0]);
        assertSame(['Muster-Mannschaftsmeisterschaften U15/U19', null, null], [$rows[1]['title'], $rows[1]['place'], $rows[1]['entry_deadline']]);
        assertSame('AAAAAAAA-1111-4AAA-8AAA-000000000003', $rows[2]['external_id'], '/tournament/<GUID>');
        assertSame('BBBBBBBB-2222-4BBB-8BBB-000000000004', $rows[3]['external_id'], 'tournament.aspx?id=<GUID>');
        assertSame(['U09' => $d, 'U11' => $d], $rows[5]['classes']);
        assertSame(['U19' => $d, 'O19' => $d], $rows[6]['classes'], 'U22 zählt als O19');
        assertSame('1. Muster-RLT Süd-Ost; U13 bis U19', $rows[7]['title']);
        assertSame([null, 1, 2, 4, 4, null, null, 4, 1], array_slice(array_column($rows, 'default_priority'), 0, 9));
        assertSame([true, true, true, true, true, true, true, true, true, false], array_column($rows, 'in_scope'));
        assertSame([], $rows[9]['classes']);
    },
    'DBV: U22 und O19 zusammen ergeben einmal O19 mit den Disziplinen von O19' => function () use ($parse, $dbv): void {
        $row = $parse($dbv(['AK_U15' => '', 'AK_U22' => 'Einzel', 'AK_O19' => 'Doppel', 'AK_O35' => 'Mixed']))['rows'][0];
        assertSame(['O19' => 'Doppel'], $row['classes']);
        assertSame(true, $row['in_scope']);
    },
    'DBV: ganz ohne AK bleibt das Turnier und wird gemeldet' => function () use ($parse, $dbv, $codes): void {
        $res = $parse($dbv(['AK_U15' => '']));
        assertSame([[], true], [$res['rows'][0]['classes'], $res['rows'][0]['in_scope']]);
        assertSame(['2 missing_class'], $codes($res));
    },
    'Turnierliste: Werte der Testdatei' => function () use ($parse, $file, $codes): void {
        $res = $parse($file('turnierliste.csv'));
        $rows = $res['rows'];
        assertSame(['5 missing_class'], $codes($res), 'nur Jugend ohne AK');
        assertSame([['U15'], ['U17'], ['U11', 'U13', 'U15'], [], ['O19'], [], ['U19']],
            array_map(static fn(array $r): array => array_keys($r['classes']), $rows));
        assertSame([true, true, true, true, true, false, true], array_column($rows, 'in_scope'));
        assertSame([null, null, null, null, 5, null, null], array_column($rows, 'default_priority'));
        assertSame([false, false, false, false, false, false, true], array_column($rows, 'cancelled'));
        assertSame([null, 'CCCCCCCC-3333-4CCC-8CCC-000000000001', 'Badminton Europe', null],
            [$rows[0]['place'], $rows[0]['external_id'], $rows[0]['organizer'], $rows[0]['event_type']]);
    },
    'Turnierliste: Bereich und Altersklassen' => function () use ($parse, $list, $codes): void {
        $res = $parse($list([
            ['Name' => 'a', 'Bereich' => 'Senioren', 'Altersklassen' => 'O35'],
            ['Name' => 'b', 'Bereich' => 'unklar'],
            ['Name' => 'c', 'Altersklassen' => 'U15/U16'],
            ['Name' => 'd', 'Altersklassen' => 'U19/U22/O19'],
            ['Name' => 'e', 'Bereich' => 'Erwachsene', 'Altersklassen' => 'O35'],
            ['Name' => 'f', 'Bereich' => 'Erwachsene', 'Altersklassen' => 'O19'],
            ['Name' => 'g', 'Bereich' => 'Sonstiges'],
            ['Name' => 'h', 'Abgesagt' => 'vielleicht'],
        ]));
        assertSame(['4 bad_class', '8 bad_area', '9 bad_cancelled'], $codes($res));
        assertSame('U16', $res['issues'][0]['detail']);
        assertSame([false, false, true, true, false, true, false, true], array_column($res['rows'], 'in_scope'));
        assertSame([['U15'], ['U19', 'O19'], [], ['O19']],
            array_map(static fn(array $r): array => array_keys($r['classes']), array_slice($res['rows'], 2, 4)));
        assertSame([null, null, 5], array_column(array_slice($res['rows'], 3, 3), 'default_priority'));
    },
    'unmögliche Daten überspringen nur diese Zeile (Review Focus 3)' => function () use ($parse, $list, $codes): void {
        $res = $parse($list([
            ['Name' => 'a', 'Beginn' => '12.03.0027'],
            ['Name' => 'b', 'Beginn' => '08.02.2027'],
            ['Name' => 'c', 'Beginn' => ''],
            ['Name' => 'd', 'Beginn' => '2027-02-05'],
            ['Name' => ''],
            ['Name' => 'f', 'Meldeschluss' => '31.02.2027'],
        ]));
        assertSame(['2 bad_date', '3 bad_date', '4 bad_date', '5 bad_date', '6 missing_name', '7 bad_deadline'], $codes($res));
        assertSame(['f'], array_column($res['rows'], 'title'));
        assertSame(null, $res['rows'][0]['entry_deadline']);
    },
    'Links: nur http und https' => function () use ($parse, $list, $codes): void {
        $res = $parse($list([
            ['Name' => 'a', 'Turnier-Link' => 'javascript:alert(1)'],
            ['Name' => 'b', 'Turnier-Link' => 'http://muster.example/1', 'Ausschreibung-Link' => 'https://muster.example/' . str_repeat('x', 500)],
            ['Name' => 'c', 'Turnier-Link' => 'https://muster.example/a b'],
        ]));
        assertSame(['2 bad_url', '3 bad_url', '4 bad_url'], $codes($res));
        assertSame([null, 'http://muster.example/1', null], array_column($res['rows'], 'tournament_url'));
        assertSame(null, $res['rows'][1]['announcement_url']);
    },
    'zu lange Texte werden gekürzt und gemeldet, damit das Speichern nicht scheitert' => function () use ($parse, $list, $codes): void {
        $res = $parse($list([['Name' => str_repeat('ä', 300), 'Kennung' => str_repeat('a', 65)]]));
        assertSame(['2 too_long', '2 bad_id'], $codes($res));
        assertSame(190, mb_strlen($res['rows'][0]['title']));
        assertSame(null, $res['rows'][0]['external_id']);
        assertSame(['2 bad_id'], $codes($parse($list([['Kennung' => 'Ä1']]))), 'die Datenbank hielte Ä1 und A1 für gleich');
        assertSame('ABC', $parse($list([['Kennung' => ' abc ']]))['rows'][0]['external_id']);
    },
    'Stand der Liste: jüngster gültiger Tag, sonst gemeldet' => function () use ($parse, $list, $codes): void {
        assertSame('2027-01-03', $parse($list([[], ['Name' => 'b', 'Stand' => '03.01.2027']]))['list_date']);
        $res = $parse($list([['Stand' => 'heute']]));
        assertSame([null, ['2 bad_list_date']], [$res['list_date'], $codes($res)]);
    },
    'Zeilengrenze greift beim Lesen, nicht erst danach' => function (): void {
        $reason = static function (string $bytes): string {
            try {
                CsvReader::read($bytes, 2000);
            } catch (CalendarFileException $e) {
                return $e->reason;
            }
            return 'gelesen';
        };
        assertSame('gelesen', $reason("Name;Ort\n" . str_repeat("a;b\n", 2000)));
        assertSame('too_many_rows', $reason("Name;Ort\n" . str_repeat("a;b\n", 2001)));
        assertSame('too_many_rows', $reason("Name;Ort\n" . str_repeat("a;b;c\n", 2001)), 'auch nicht lesbare Zeilen zählen');
        memory_reset_peak_usage();
        $before = memory_get_usage();
        assertSame('too_many_rows', $reason("Name;Ort\n" . str_repeat("a;b\n", 500000)));
        assertSame('unknown_format', $reason(str_repeat('a;', 1000000)));
        assertTrue(memory_get_peak_usage() - $before < 64 * 1024 * 1024, 'Speicher: ' . (memory_get_peak_usage() - $before));
    },
    'Zeilen mit falschem Datum und ungültiges „Abgesagt“ gehen in den Abgleich ein' => function (): void {
        $csv = str_replace(['12.03.2027;14.03.2027', 'U19;;ja;'], ['12.03.2027;31.02.2027', 'U19;;;'],
            (string) file_get_contents(__DIR__ . '/fixtures/calendar/turnierliste.csv'));
        $read = CsvReader::read($csv);
        $file = FormatDetector::detect($read['header'], $read['rows'])->parse($read['header'], $read['rows']);
        assertSame([['organizer' => 'Badminton Europe', 'title' => 'Muster Youth Festival 2027']], $file['dropped']);
        assertSame(null, array_column($file['rows'], 'cancelled', 'line')[8]);
    },
];
