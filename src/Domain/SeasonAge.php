<?php
declare(strict_types=1);

namespace App\Domain;

/**
 * Passende Altersklassen eines Athleten in einem Turnierjahr (Turnierplanung, S6).
 * own: die eigene AK, auch O19. up: die nächsthöhere AK, wenn der Athlet im letzten Jahr seiner AK ist.
 * Ohne brauchbaren Jahrgang ist beides leer, der Athlet passt dann zu keinem Turnier.
 */
final class SeasonAge
{
    /** @return array{own: list<string>, up: list<string>} */
    public static function classes(?int $birthYear, int $year): array
    {
        $own = AgeClass::for((string) $birthYear, $year);
        if ($own === '') {
            return ['own' => [], 'up' => []];
        }
        // Letztes Jahr der AK: Im Folgejahr wäre der Athlet in der nächsten. Bei O19 ändert sich nichts mehr.
        $next = AgeClass::for((string) $birthYear, $year + 1);
        return ['own' => [$own], 'up' => $next === $own ? [] : [$next]];
    }

    /**
     * Passt der Athlet zum Turnier? Die eigene AK gewinnt, damit niemand doppelt zählt.
     *
     * @param array{own: list<string>, up: list<string>} $classes aus classes()
     * @param list<string> $eventAks AK des Turniers
     * @return 'own'|'up'|null
     */
    public static function fit(array $classes, array $eventAks): ?string
    {
        return match (true) {
            array_intersect($classes['own'], $eventAks) !== [] => 'own',
            array_intersect($classes['up'], $eventAks) !== [] => 'up',
            default => null,
        };
    }
}
