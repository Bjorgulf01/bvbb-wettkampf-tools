<?php
declare(strict_types=1);

namespace App\Domain;

/**
 * Eigenanteil je Athlet (Design Turnierabrechnung 8.4). Beträge in ganzen Cent, Sätze in ganzen Prozent.
 * Die Teilnahme folgt aus dem Fall: cancel heißt abgesagt, alles andere teilgenommen.
 */
final class Fee
{
    public const CASES = ['normal', 'sibling', 'cancel', 'guest', 'special'];

    /** Höchster Betrag, der von Hand eingetragen werden kann (100.000,00 €). */
    public const MAX_CENTS = 10_000_000;

    /** Prozent vom Grundbetrag, kaufmännisch auf den Cent gerundet. */
    public static function percentOf(int $baseCents, int $pct): int
    {
        return intdiv($baseCents * $pct + 50, 100);
    }

    /** Berechneter Betrag je Fall, null wenn es keinen gibt (Sonderregelung, Gast ohne Satz). */
    public static function computed(string $case, int $baseCents, int $siblingPct, int $cancelPct, ?int $guestPct): ?int
    {
        return match ($case) {
            'normal' => $baseCents,
            'sibling' => self::percentOf($baseCents, $siblingPct),
            'cancel' => self::percentOf($baseCents, $cancelPct),
            'guest' => $guestPct === null ? null : self::percentOf($baseCents, $guestPct),
            default => null,
        };
    }

    public static function attended(string $case): bool
    {
        return $case !== 'cancel';
    }

    /** Fall beim Hinzufügen: guest, wenn der Spieler keinem Verein der Vereinsliste zugeordnet ist. */
    public static function defaultCase(?int $clubId): string
    {
        return $clubId === null ? 'guest' : 'normal';
    }

    /**
     * Gespeicherter Betrag aus Fall und optionalem Überschreiben.
     * @return array{ok: bool, fee_cents?: int, fee_overridden?: bool, fields?: list<string>}
     */
    public static function resolve(string $case, ?int $overrideCents, ?string $reason, int $baseCents,
        int $siblingPct, int $cancelPct, ?int $guestPct): array
    {
        if ($overrideCents === null) {
            $computed = self::computed($case, $baseCents, $siblingPct, $cancelPct, $guestPct);
            if ($computed === null) {
                return ['ok' => false, 'fields' => ['fee_override_cents']];
            }
            return ['ok' => true, 'fee_cents' => $computed, 'fee_overridden' => false];
        }
        $fields = [];
        if ($overrideCents < 0 || $overrideCents > self::MAX_CENTS) {
            $fields[] = 'fee_override_cents';
        }
        if ($reason === null || trim($reason) === '') {
            $fields[] = 'fee_reason';
        }
        if ($fields !== []) {
            return ['ok' => false, 'fields' => $fields];
        }
        return ['ok' => true, 'fee_cents' => $overrideCents, 'fee_overridden' => true];
    }
}
