<?php
declare(strict_types=1);

namespace App\Api;

use App\Auth\User;
use App\Domain\Settlement;
use App\Domain\TournamentAccess;
use App\Domain\TournamentFlow;
use App\Http\Request;
use App\Http\Response;
use App\Repo\AuditRepo;
use App\Repo\CoachRepo;
use App\Repo\TournamentExportRepo;
use App\Repo\TournamentFlowRepo;
use App\Repo\TournamentRepo;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use LogicException;
use Throwable;

/**
 * Gemeinsame Teile der Turnier-Controller (Turniere, Prüfung, Export): Turnier laden und sperren, fällige
 * Statuswechsel, Transaktion und Fehlerantworten. Erwartet $pdo, $permissions und $guard in der Klasse.
 */
trait TournamentRequests
{
    private TournamentRepo $tournaments;
    private TournamentFlowRepo $flow;
    private TournamentExportRepo $exports;
    private CoachRepo $coaches;
    private AuditRepo $audit;
    private Closure $clock;

    /** @param (callable(): int)|null $clock Unixzeit, Standard time() */
    private function connect(?callable $clock): void
    {
        $this->tournaments = new TournamentRepo($this->pdo);
        $this->flow = new TournamentFlowRepo($this->pdo, $this->tournaments);
        $this->exports = new TournamentExportRepo($this->pdo, $this->tournaments);
        $this->coaches = new CoachRepo($this->pdo);
        $this->audit = new AuditRepo($this->pdo);
        $this->clock = $clock !== null ? Closure::fromCallable($clock) : time(...);
    }

    /** Abrechnung eines Turniers aus den gespeicherten Zeilen (Settlement::compute). */
    private function settlement(int $tournamentId): array
    {
        $in = $this->tournaments->settlementInputs($tournamentId);
        return Settlement::compute($in['participants'], $in['expenses'], $in['incomes'], $in['coaches']);
    }

    /**
     * Turnier aus der ID laden, nur wenn sichtbar.
     * @return array{0: array<string, mixed>|null, 1: TournamentAccess, 2: ?int}
     */
    private function load(array $params): array
    {
        // Beim Ändern zuerst sperren, dann alles andere lesen (TournamentRepo::lock).
        $id = self::id($params['id'] ?? '');
        $t = match (true) {
            $id === null => null,
            $this->pdo->inTransaction() => $this->tournaments->lock($id),
            default => $this->tournaments->find($id),
        };
        [$access, $me] = $this->access();
        if ($t !== null && !$access->visible($t['coach_ids'])) {
            $t = null;
        }
        return [$t === null ? null : $this->advance($t), $access, $me];
    }

    /**
     * Alle fälligen Wechsel: Planung/In Abrechnung nach dem Datum, danach Zur Prüfung, wenn alles vollständig ist.
     * @param array<string, mixed> $t aus find() oder overview()
     * @return array<string, mixed> dasselbe Turnier mit dem gültigen Stand
     */
    private function advance(array $t): array
    {
        $t = $this->applyDue($t);
        if (!$this->isReady($t)) {
            return $t;
        }
        // Unter der Sperre neu lesen und prüfen: Sonst fröre ein veralteter Stand ein.
        $this->transaction(function () use ($t): void {
            $now = $this->tournaments->lock($t['id']);
            if ($now === null || !$this->isReady($now)) {
                return;
            }
            $this->flow->freeze($now);
            if (!$this->tournaments->changeStatus($now['id'], 'accounting', 'review', $now['end_date'])) {
                throw new LogicException('Turnier trotz Sperre geändert');
            }
            $this->audit->log(null, 'status', 'tournament', $now['id'], 'accounting to review');
        });
        return $this->refreshed($t);
    }

    /** @param array<string, mixed> $t */
    private function isReady(array $t): bool
    {
        if ($t['status'] !== 'accounting' || $t['coach_ids'] === []
            || (isset($t['coaches_confirmed']) && $t['coaches_confirmed'] < count($t['coach_ids']))) {
            return false; // ohne weitere Abfrage, wichtig für die Übersicht
        }
        $confirmations = $this->flow->confirmations($t['id']);
        return !in_array(null, $confirmations, true)
            && TournamentFlow::readyForReview($confirmations, $this->settlement($t['id'])['mode']);
    }

    /** Dasselbe Turnier mit den gespeicherten Werten, ohne neue Schlüssel. */
    private function refreshed(array $t): array
    {
        return array_merge($t, array_intersect_key($this->tournaments->find($t['id']) ?? [], $t));
    }

    /**
     * Betreuer des Turniers mit can_confirm. „none“ fehlt, wenn Auslagen oder ein Vorschuss eingetragen sind.
     * @param array<string, mixed> $t
     * @return list<array<string, mixed>>
     */
    private function presentCoaches(array $t, TournamentAccess $access, ?int $me, ?int $coachId = null): array
    {
        $busy = $this->flow->coachesWithExpenses($t['id']);
        return array_map(static function (array $c) use ($t, $access, $busy): array {
            $offered = $c['confirmation'] !== null ? ['undo'] : (in_array($c['coach_id'], $busy, true) ? ['submitted'] : ['submitted', 'none']);
            $rights = $access->confirmRights($t['status'], $t['coach_ids'], $c['coach_id'], $c['confirmation']);
            return $c + ['can_confirm' => array_values(array_intersect($offered, $rights))];
        }, $this->tournaments->coaches($t['id'], $me, $coachId));
    }

    /**
     * Speichert einen fälligen Wechsel zwischen Planung und In Abrechnung, Protokoll ohne handelnde Person.
     * Öffnen zwei Personen gleichzeitig, wechselt und protokolliert nur einer.
     * @param array<string, mixed> $t aus find() oder overview()
     * @return array<string, mixed> dasselbe Turnier mit dem gültigen Status
     */
    private function applyDue(array $t): array
    {
        $today = (new DateTimeImmutable('@' . ($this->clock)()))->setTimezone(new DateTimeZone('Europe/Berlin'))->format('Y-m-d');
        $due = TournamentFlow::dueStatus($t['status'], $t['end_date'], $today);
        if ($due === $t['status']) {
            return $t;
        }
        $changed = $this->transaction(function () use ($t, $due): bool {
            $changed = $this->tournaments->changeStatus($t['id'], $t['status'], $due, $t['end_date']);
            if ($changed) {
                $this->audit->log(null, 'status', 'tournament', $t['id'], $t['status'] . ' to ' . $due);
            }
            return $changed;
        });
        if ($changed) {
            $t['status'] = $due;
        } else {
            $t = $this->refreshed($t); // Ein anderer war schneller: seinen Stand ganz übernehmen, nicht nur den Status.
        }
        if (isset($t['coaches_confirmed']) && $t['status'] === 'planning') {
            $t['coaches_confirmed'] = 0;
        }
        return $t;
    }

    /**
     * Ändernde Route: Prüfen und Speichern in einer Transaktion, load() sperrt das Turnier. Auch eine Ablehnung wird
     * abgeschlossen. Nach einer Änderung folgt ein dadurch fälliger Statuswechsel in derselben Transaktion.
     */
    private function writing(callable $handler): Closure
    {
        return fn(Request $r, array $params): Response => $this->transaction(function () use ($handler, $r, $params): Response {
            $response = $handler($r, $params);
            $id = self::id($params['id'] ?? '');
            $t = $response->status < 300 && $id !== null ? $this->tournaments->find($id) : null;
            if ($t !== null) {
                $this->advance($t);
            }
            return $response;
        });
    }

    /** @return array{0: TournamentAccess, 1: ?int} Rechte und eigener aktiver Betreuer-Eintrag */
    private function access(): array
    {
        $user = $this->user();
        $me = $user === null ? null : $this->coaches->idForUser($user->id);
        return [new TournamentAccess($this->permissions, $user?->roles ?? [], $me), $me];
    }

    private function user(): ?User
    {
        return $this->guard->currentUser();
    }

    /** @param list<string> $allowed */
    private static function denied(array $body, array $allowed): ?Response
    {
        $denied = array_values(array_map('strval', array_diff(array_keys($body), $allowed)));
        return $denied === [] ? null : Response::json(['error' => 'forbidden', 'fields' => $denied], 403);
    }

    /** @param list<string> $fields @param list<string> $order */
    private static function ordered(array $fields, array $order): array
    {
        $out = array_values(array_unique(array_filter($order, static fn($f): bool => in_array($f, $fields, true))));
        return [...$out, ...array_values(array_diff($fields, $out))];
    }

    private static function invalid(array $fields): Response
    {
        return Response::json(['error' => 'invalid', 'fields' => array_values($fields)], 422);
    }

    private static function notFound(): Response
    {
        return Response::json(['error' => 'not_found'], 404);
    }

    private static function id(string $raw): ?int
    {
        return preg_match('/^[1-9]\d{0,9}$/D', $raw) === 1 ? (int) $raw : null;
    }

    private static function object(mixed $json): ?array
    {
        return is_array($json) && $json !== [] && !array_is_list($json) ? $json : null;
    }

    /** Innerhalb einer laufenden Transaktion läuft $fn in dieser mit. */
    private function transaction(callable $fn): mixed
    {
        if ($this->pdo->inTransaction()) {
            return $fn();
        }
        $this->pdo->beginTransaction();
        try {
            $result = $fn();
            $this->pdo->commit();
            return $result;
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }
}
