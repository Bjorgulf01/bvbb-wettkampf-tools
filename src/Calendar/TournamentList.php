<?php
declare(strict_types=1);

namespace App\Calendar;

/** Festes Format für Webseiten ohne eigenen Export, beschrieben in docs/turnierliste-format.md. */
final class TournamentList implements CalendarFormat
{
    public const NAME = 'BVBB-Turnierliste-1';
    public const PREFIX = 'BVBB-Turnierliste-';

    /** Alle Spalten sind Pflicht, die Werte nicht. */
    public const REQUIRED = ['Format', 'Quelle', 'Stand', 'Kennung', 'Name', 'Beginn', 'Ende', 'Ort', 'Land', 'Veranstalter',
        'Kategorie', 'Bereich', 'Altersklassen', 'Meldeschluss', 'Abgesagt', 'Turnier-Link', 'Ausschreibung-Link'];

    private const KNOWN_CLASSES = ['U9', 'U09', 'U11', 'U13', 'U15', 'U17', 'U19', 'U22', 'O19', 'O35'];

    /** Bereich zu „gehört zur Turnierplanung“ (S2). */
    private const AREAS = ['Jugend' => true, 'Erwachsene' => true, 'Senioren' => false, 'Para' => false, 'unklar' => false];

    public function name(): string
    {
        return self::NAME;
    }

    public function parse(array $header, array $rows): array
    {
        $builder = new RowBuilder();
        $result = [];
        $listDate = null;
        $badListDate = false;
        foreach ($rows as $line => $row) {
            $date = RowBuilder::date($row['Stand']);
            if ($date !== null) {
                $listDate = max($listDate ?? $date, $date);
            } elseif (!$badListDate) {
                // Steht in jeder Zeile gleich, deshalb nur einmal melden.
                $badListDate = true;
                $builder->issue($line, 'bad_list_date', RowBuilder::clean($row['Stand']));
            }
            $built = $builder->build($line, [
                'title' => $row['Name'],
                'place' => $row['Ort'],
                'postal_code' => '',
                'country' => $row['Land'],
                'start' => $row['Beginn'],
                'end' => $row['Ende'],
                'deadline' => $row['Meldeschluss'],
                'organizer' => $row['Veranstalter'],
                'event_type' => '',
                'category' => $row['Kategorie'],
                'tournament_url' => $row['Turnier-Link'],
                'announcement_url' => $row['Ausschreibung-Link'],
            ]);
            if ($built === null) {
                continue;
            }

            $area = RowBuilder::clean($row['Bereich']);
            if (!array_key_exists($area, self::AREAS)) {
                $builder->issue($line, 'bad_area', $area);
            }
            $found = [];
            $text = RowBuilder::clean($row['Altersklassen']);
            foreach ($text === '' ? [] : explode('/', $text) as $ak) {
                $ak = trim($ak);
                if (in_array($ak, self::KNOWN_CLASSES, true)) {
                    $found[$ak] = null;
                } else {
                    $builder->issue($line, 'bad_class', $ak);
                }
            }
            if ($area === 'Erwachsene' && $text === '') {
                $found['O19'] = null;
            }
            $classes = RowBuilder::classes($found);

            $text = RowBuilder::clean($row['Abgesagt']);
            $cancelled = ['ja' => true, 'nein' => false][$text] ?? null;
            if ($cancelled === null) {
                $builder->issue($line, 'bad_cancelled', $text);
            }
            $inScope = (self::AREAS[$area] ?? false) && ($classes !== [] || !array_key_exists('O35', $found));
            // Reine O19-Turniere beginnen ausgeblendet, sonst überdecken sie die Jugendturniere (S5).
            $priority = array_keys($classes) === ['O19'] ? 5 : null;
            $result[] = $builder->finish($built, $cancelled, $classes, $row['Kennung'], $inScope, $priority);
        }
        $first = reset($rows);
        return [
            'source' => $first === false ? '' : strtolower(RowBuilder::clean($first['Quelle'])),
            'list_date' => $listDate,
            'rows' => $result,
            'issues' => $builder->issues(),
            'dropped' => $builder->dropped(),
            'unknown' => array_values(array_diff($header, self::REQUIRED, [''])),
        ];
    }
}
