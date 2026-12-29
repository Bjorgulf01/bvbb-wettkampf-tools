<?php
declare(strict_types=1);

namespace App\Domain;

use InvalidArgumentException;

/**
 * Abrechnung eines Turniers (Plan 2b, Task 1; Design Turnierabrechnung 8.6 und 8.7). Rechnet nur mit ganzen Cent.
 *
 * Es zählt, wer weder abgesagt (cancel) noch Gast (guest) ist und einen Verein mit Bundesland BER oder BRA hat.
 * Berlin wird kaufmännisch auf den Cent gerundet, Brandenburg erhält den Rest. Ohne zählenden Kopf gibt es keine
 * Aufteilung (split null), Summen und Erstattungen schon.
 *
 * mode (Entwurf 8.15): split = Aufteilung auf beide Länder, bvbb = niemand zählt, den Rest trägt der BVBB,
 * blocked = noch nicht prüfbar, weil Athleten fehlen oder bei einem zählenden das Bundesland fehlt.
 */
final class Settlement
{
    /** Kaufmännisch gerundeter Anteil amount × part / total; bei negativem Betrag ohne Vorzeichen gerundet. */
    public static function share(int $amountCents, int $part, int $total): int
    {
        if ($total <= 0 || $part < 0 || $part > $total) {
            throw new InvalidArgumentException('Anteil braucht 0 <= part <= total und total > 0');
        }
        $abs = intdiv(2 * abs($amountCents) * $part + $total, 2 * $total);
        return $amountCents < 0 ? -$abs : $abs;
    }

    /**
     * @param list<array{fee_case: string, fee_cents: int, state: ?string}> $participants
     * @param list<array{amount_cents: int, payer_coach_id: ?int, payer_name: ?string}> $expenses
     * @param list<array{amount_cents: int}> $incomes
     * @param list<array{coach_id: int, name: string, advance_cents: int}> $coaches Betreuer des Turniers
     * @return array<string, mixed> heads, expenses, income, subsidy_cents, mode, split, reimbursements
     */
    public static function compute(array $participants, array $expenses, array $incomes, array $coaches): array
    {
        $heads = ['ber' => 0, 'bra' => 0, 'total' => 0, 'cancelled' => 0, 'guests' => 0, 'no_state' => 0];
        $fees = 0;
        foreach ($participants as $p) {
            $fees += $p['fee_cents'];
            if ($p['fee_case'] === 'cancel') {
                $heads['cancelled']++;
            } elseif ($p['fee_case'] === 'guest') {
                $heads['guests']++;
            } elseif ($p['state'] === 'BER') {
                $heads['ber']++;
            } elseif ($p['state'] === 'BRA') {
                $heads['bra']++;
            } else {
                $heads['no_state']++;
            }
        }
        $heads['total'] = $heads['ber'] + $heads['bra'];

        $expenseTotal = 0;
        $card = 0;
        $paid = [];   // Auslagen je Zahler
        $names = [];  // Name je Zahler aus den Ausgaben
        foreach ($expenses as $e) {
            $expenseTotal += $e['amount_cents'];
            if ($e['payer_coach_id'] === null) {
                $card += $e['amount_cents'];
                continue;
            }
            $paid[$e['payer_coach_id']] = ($paid[$e['payer_coach_id']] ?? 0) + $e['amount_cents'];
            $names[$e['payer_coach_id']] ??= (string) ($e['payer_name'] ?? '');
        }
        $other = 0;
        foreach ($incomes as $i) {
            $other += $i['amount_cents'];
        }
        $incomeTotal = $fees + $other;
        $subsidy = $expenseTotal - $incomeTotal;

        $split = null;
        if ($heads['total'] > 0) {
            $row = static function (int $total) use ($heads): array {
                $ber = self::share($total, $heads['ber'], $heads['total']);
                return ['total' => $total, 'ber' => $ber, 'bra' => $total - $ber];
            };
            $exp = $row($expenseTotal);
            $inc = $row($incomeTotal);
            $split = [
                'expenses' => $exp,
                'income' => $inc,
                'subsidy' => ['total' => $subsidy, 'ber' => $exp['ber'] - $inc['ber'], 'bra' => $exp['bra'] - $inc['bra']],
            ];
        }

        $reimbursements = [];
        foreach ($coaches as $c) {
            $out = $paid[$c['coach_id']] ?? 0;
            $reimbursements[$c['coach_id']] = self::entry($c['coach_id'], $c['name'], true, $out, $c['advance_cents']);
        }
        foreach ($paid as $id => $out) {
            if (!isset($reimbursements[$id])) {
                $reimbursements[$id] = self::entry($id, $names[$id], false, $out, 0);
            }
        }
        $reimbursements = array_values($reimbursements);
        usort($reimbursements, static fn(array $a, array $b): int
            => [self::sortKey($a['name']), $a['coach_id']] <=> [self::sortKey($b['name']), $b['coach_id']]);

        return [
            'heads' => $heads,
            'expenses' => ['total' => $expenseTotal, 'card' => $card],
            'income' => ['fees' => $fees, 'other' => $other, 'total' => $incomeTotal],
            'subsidy_cents' => $subsidy,
            'mode' => match (true) {
                $participants === [] || $heads['no_state'] > 0 => 'blocked',
                $heads['total'] > 0 => 'split',
                default => 'bvbb',
            },
            'split' => $split,
            'reimbursements' => $reimbursements,
        ];
    }

    private static function entry(int $id, string $name, bool $isCoach, int $expenses, int $advance): array
    {
        return [
            'coach_id' => $id,
            'name' => $name,
            'is_coach' => $isCoach,
            'expenses_cents' => $expenses,
            'advance_cents' => $advance,
            'balance_cents' => $expenses - $advance,
        ];
    }

    /** Sortierschlüssel ohne intl: klein, Umlaute wie Grundbuchstabe, ß wie ss. */
    private static function sortKey(string $name): string
    {
        return strtr(mb_strtolower($name, 'UTF-8'), ['ä' => 'a', 'ö' => 'o', 'ü' => 'u', 'ß' => 'ss', 'é' => 'e', 'è' => 'e']);
    }
}
