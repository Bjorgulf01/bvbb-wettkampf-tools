<?php
declare(strict_types=1);

use App\Domain\SeasonAge;

return [
    'eigene und nächsthöhere AK im Jahr 2027 (Review Focus 4)' => function (): void {
        foreach ([
            [2020, ['U09'], []],
            [2019, ['U09'], ['U11']],
            [2017, ['U11'], ['U13']],
            [2016, ['U13'], []],
            [2015, ['U13'], ['U15']],
            [2014, ['U15'], []],
            [2013, ['U15'], ['U17']],
            [2011, ['U17'], ['U19']],
            [2010, ['U19'], []],
            [2009, ['U19'], ['O19']],
            [2008, ['O19'], []],
            [1995, ['O19'], []],
        ] as [$birthYear, $own, $up]) {
            assertSame(['own' => $own, 'up' => $up], SeasonAge::classes($birthYear, 2027), 'Jahrgang ' . $birthYear);
        }
    },
    'ein Jahr später rückt der Jahrgang auf' => function (): void {
        assertSame(['own' => ['U15'], 'up' => []], SeasonAge::classes(2015, 2028));
        assertSame(['own' => ['O19'], 'up' => []], SeasonAge::classes(2009, 2028));
    },
    'ohne brauchbaren Jahrgang bleibt alles leer und nichts passt' => function (): void {
        foreach ([null, 0, 15, 20150, 2028] as $birthYear) {
            $classes = SeasonAge::classes($birthYear, 2027);
            assertSame(['own' => [], 'up' => []], $classes, var_export($birthYear, true));
            assertSame(null, SeasonAge::fit($classes, ['U09', 'U13', 'O19']));
        }
    },
    'fit: die eigene AK gewinnt vor der höheren' => function (): void {
        foreach ([
            [2015, ['U13', 'U15'], 'own'],
            [2015, ['U15', 'U13'], 'own'],
            [2015, ['U15'], 'up'],
            [2015, ['U17'], null],
            [2015, ['U11'], null],
            [2015, [], null],
            [2009, ['O19'], 'up'],
            [2009, ['U19', 'O19'], 'own'],
            [2008, ['O19'], 'own'],
            [2008, ['U19'], null],
        ] as [$birthYear, $eventAks, $fit]) {
            assertSame($fit, SeasonAge::fit(SeasonAge::classes($birthYear, 2027), $eventAks), $birthYear . ' ' . implode(',', $eventAks));
        }
    },
];
