<?php
declare(strict_types=1);

namespace App\Domain;

/** Ablauf eines Turniers ohne Datenbank (Plan 2c, Task 2; Entwurf Turnierabrechnung 8.7 und 8.15). */
final class TournamentFlow
{
    /**
     * Fälliger Status: In Abrechnung ab dem Tag nach dem Enddatum. Liegt das Enddatum (nach einer Berichtigung)
     * wieder heute oder später, geht es zurück auf Planung. „Zur Prüfung“ und „Geprüft“ bleiben.
     * @param string $endDate Enddatum, JJJJ-MM-TT
     * @param string $today heutiger Tag in Berlin, JJJJ-MM-TT
     */
    public static function dueStatus(string $status, string $endDate, string $today): string
    {
        if ($status !== 'planning' && $status !== 'accounting') {
            return $status;
        }
        return $today > $endDate ? 'accounting' : 'planning';
    }

    /**
     * Alle Betreuer haben bestätigt, mindestens einer reicht etwas ein und die Aufteilung ist möglich.
     * @param list<?string> $confirmations je Betreuer 'submitted', 'none' oder null
     * @param string $settlementMode mode aus Settlement::compute()
     */
    public static function readyForReview(array $confirmations, string $settlementMode): bool
    {
        return $settlementMode !== 'blocked'
            && !in_array(null, $confirmations, true)
            && in_array('submitted', $confirmations, true);
    }
}
