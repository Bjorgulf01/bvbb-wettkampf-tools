<?php
declare(strict_types=1);

namespace App\Calendar;

/** Export „Download Liste“ des DBV-Turnierkalenders (Plan Turnierplanung S3). */
final class DbvExport implements CalendarFormat
{
    /** An diesen Spalten wird das Format erkannt. */
    public const MARKERS = ['Start-Datum', 'End-Datum', 'Name', 'Turnierart', 'Veranstalter', 'Turnier-Link', 'AK_U19'];

    private const CLASS_COLUMNS = ['AK_U9', 'AK_U11', 'AK_U13', 'AK_U15', 'AK_U17', 'AK_U19', 'AK_U22', 'AK_O19', 'AK_O35'];

    /** Gelesene Spalten, alle Pflicht. */
    public const REQUIRED = ['Start-Datum', 'End-Datum', 'Name', 'Turnierart', 'Land', 'Ort', 'Postleitzahl', 'Veranstalter',
        'Kategorie', 'Meldeschluss', 'Turnier-Link', 'Ausschreibung-Link', ...self::CLASS_COLUMNS];

    /** Spalten des Exports, die die App nicht braucht. */
    private const IGNORED = ['Ordnungsnummer', 'Region', 'Offener-Turniername', 'Ausschreibung-PDF', 'Erstell-Datum',
        'Sichtbarkeits-Datum', 'Ausschreibung-Erstell-Datum', 'Turnier.de-Link-Erstell-Datum'];

    /** Vorbelegung der Priorität nach Veranstalter (S5). */
    private const ORGANIZER_PRIORITY = ['GRN' => 2, 'GRW' => 4, 'GRM' => 4, 'GRSO' => 4];

    private const GUID = '[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}';

    public function name(): string
    {
        return 'DBV-Export';
    }

    public function parse(array $header, array $rows): array
    {
        $builder = new RowBuilder();
        $result = [];
        foreach ($rows as $line => $row) {
            $place = RowBuilder::clean($row['Ort']);
            $country = RowBuilder::clean($row['Land']);
            $built = $builder->build($line, [
                'title' => $row['Name'],
                'place' => preg_match('/^N\. ?N\.$/iD', $place) === 1 ? '' : $place,
                'postal_code' => $row['Postleitzahl'],
                'country' => $country === 'DE' ? 'Deutschland' : $country,
                'start' => $row['Start-Datum'],
                'end' => $row['End-Datum'],
                'deadline' => $row['Meldeschluss'],
                'organizer' => $row['Veranstalter'],
                'event_type' => $row['Turnierart'],
                'category' => $row['Kategorie'],
                'tournament_url' => $row['Turnier-Link'],
                'announcement_url' => $row['Ausschreibung-Link'],
            ]);
            if ($built === null) {
                continue;
            }
            $found = [];
            foreach (self::CLASS_COLUMNS as $column) {
                $disciplines = RowBuilder::clean($row[$column]);
                if ($disciplines !== '') {
                    $found[substr($column, 3)] = mb_substr($disciplines, 0, 60, 'UTF-8');
                }
            }
            $classes = RowBuilder::classes($found);
            $result[] = $builder->finish($built, false, $classes, self::externalId($built['tournament_url']),
                $classes !== [] || !isset($found['O35']), self::priority($built['organizer'], $built['event_type']));
        }
        return [
            'source' => 'dbv',
            'list_date' => null,
            'rows' => $result,
            'issues' => $builder->issues(),
            'dropped' => $builder->dropped(),
            'unknown' => array_values(array_diff($header, self::REQUIRED, self::IGNORED, [''])),
        ];
    }

    /** Die Kennung steckt im Link, in zwei Schreibweisen. */
    private static function externalId(?string $url): string
    {
        return preg_match('~(?:/tournament/|[?&]id=)(' . self::GUID . ')(?![0-9a-f-])~i', $url ?? '', $m) === 1 ? $m[1] : '';
    }

    private static function priority(string $organizer, ?string $type): ?int
    {
        if ($organizer === 'DBV') {
            return $type === 'Meisterschaft' ? 1 : null;
        }
        return self::ORGANIZER_PRIORITY[$organizer] ?? null;
    }
}
