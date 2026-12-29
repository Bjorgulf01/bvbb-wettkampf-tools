<?php
declare(strict_types=1);

namespace App\Api;

use App\Auth\AuthGuard;
use App\Auth\User;
use App\Domain\Fee;
use App\Domain\PlayerInput;
use App\Domain\Settlement;
use App\Domain\TournamentAccess;
use App\Domain\TournamentFlow;
use App\Domain\TournamentInput;
use App\Http\Request;
use App\Http\Response;
use App\Http\Router;
use App\Rbac\Permissions;
use App\Repo\AuditRepo;
use App\Repo\CoachRepo;
use App\Repo\SettingsRepo;
use App\Repo\TournamentRepo;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use PDO;
use PDOException;
use Throwable;

/**
 * Turniere, Betreuer je Turnier und Athleten (Plan 2a, Task 6; Design Turnierabrechnung 8.2 bis 8.4).
 * Prüfreihenfolge je Anfrage: Turnier laden (404), Sichtbarkeit (404), unbekannte Felder (403),
 * Werte (422), Bearbeitungsrecht (403), Transaktion.
 * Ändernde Anfragen sperren das Turnier zuerst und laufen ganz in einer Transaktion (writing()). Vor jeder Antwort wird
 * ein fälliger Wechsel zwischen Planung und In Abrechnung gespeichert (Plan 2c, Task 2), auch wenn die Anfrage
 * danach abgelehnt wird.
 * Protokoll mit object_type tournament und der Turnier-ID, nur Feldnamen, keine Namen und keine Beträge.
 */
final class TournamentsController
{
    /** Felder beim Anlegen; die Sätze kommen aus der Verwaltung (fee_settings). */
    private const CREATE_FIELDS = ['title', 'place', 'start_date', 'end_date', 'base_fee_cents', 'account', 'info'];
    private const RATE_FIELDS = ['base_fee_cents', 'sibling_pct', 'cancel_pct', 'guest_pct'];
    private const PARTICIPANT_CREATE = ['player_id', 'fee_case', 'fee_override_cents', 'fee_reason'];
    private const PARTICIPANT_UPDATE = ['fee_case', 'fee_override_cents', 'fee_reason'];
    private const REASON_MAX = 190;
    private const TZ = 'Europe/Berlin';

    private TournamentRepo $tournaments;
    private CoachRepo $coaches;
    private SettingsRepo $settings;
    private AuditRepo $audit;
    private Closure $clock;

    /** @param (callable(): int)|null $clock Unixzeit, Standard time() */
    public function __construct(
        private PDO $pdo,
        private Permissions $permissions,
        private AuthGuard $guard,
        ?callable $clock = null,
    ) {
        $this->tournaments = new TournamentRepo($pdo);
        $this->coaches = new CoachRepo($pdo);
        $this->settings = new SettingsRepo($pdo);
        $this->audit = new AuditRepo($pdo);
        $this->clock = $clock !== null ? Closure::fromCallable($clock) : time(...);
    }

    public function routes(Router $router): void
    {
        // Feste Teilpfade vor /{id}.
        $router->add('PUT', '/api/tournaments/{id}/coaches/{cid}', $this->writing($this->setAdvance(...)));
        $router->add('PUT', '/api/tournaments/{id}/coaches', $this->writing($this->setCoaches(...)));
        $router->add('POST', '/api/tournaments/{id}/expenses', $this->writing($this->addExpense(...)));
        $router->add('PUT', '/api/tournaments/{id}/expenses/{eid}', $this->writing($this->updateExpense(...)));
        $router->add('DELETE', '/api/tournaments/{id}/expenses/{eid}', $this->writing($this->removeExpense(...)));
        $router->add('POST', '/api/tournaments/{id}/incomes', $this->writing($this->addIncome(...)));
        $router->add('PUT', '/api/tournaments/{id}/incomes/{iid}', $this->writing($this->updateIncome(...)));
        $router->add('DELETE', '/api/tournaments/{id}/incomes/{iid}', $this->writing($this->removeIncome(...)));
        $router->add('POST', '/api/tournaments/{id}/participants', $this->writing($this->addParticipant(...)));
        $router->add('PUT', '/api/tournaments/{id}/participants/{pid}', $this->writing($this->updateParticipant(...)));
        $router->add('DELETE', '/api/tournaments/{id}/participants/{pid}', $this->writing($this->removeParticipant(...)));
        $router->add('GET', '/api/tournaments', $this->list(...));
        $router->add('POST', '/api/tournaments', $this->create(...));
        $router->add('GET', '/api/tournaments/{id}', $this->show(...));
        $router->add('PUT', '/api/tournaments/{id}', $this->writing($this->update(...)));
        $router->add('DELETE', '/api/tournaments/{id}', $this->writing($this->delete(...)));
    }

    private function list(Request $r, array $params): Response
    {
        $roles = $this->user()?->roles ?? [];
        if (!$this->permissions->can($roles, 'tournaments', Permissions::READ)
            && !$this->permissions->can($roles, 'tournaments.all', Permissions::READ)) {
            return Response::json(['error' => 'forbidden'], 403);
        }
        [$access, $me] = $this->access();
        $out = [];
        foreach ($this->tournaments->overview() as $t) {
            if (!$access->visible($t['coach_ids'])) {
                continue;
            }
            $t = $this->applyDue($t);
            $ids = $t['coach_ids'];
            unset($t['coach_ids']);
            $confirmed = $t['coaches_confirmed'];
            unset($t['coaches_confirmed']);
            $out[] = $t + [
                'coaches_total' => count($ids),
                'coaches_confirmed' => $confirmed,
                'mine' => $me !== null && in_array($me, $ids, true),
                'subsidy_cents' => $this->settlement($t['id'])['subsidy_cents'],
            ];
        }
        $result = ['tournaments' => $out];
        if ($access->canCreate()) {
            // Auswahl für den Dialog „Neues Turnier“ (aktive Konten).
            $result['options'] = ['accounts' => array_column($this->settings->list('account', true), 'label')];
        }
        return Response::json($result);
    }

    private function create(Request $r, array $params): Response
    {
        [$access, $me] = $this->access();
        if (!$access->canCreate()) {
            return Response::json(['error' => 'forbidden'], 403);
        }
        if (!$access->isAdmin() && $me === null) {
            return Response::json(['error' => 'no_coach_link'], 403);
        }
        $body = self::object($r->json);
        if ($body === null) {
            return Response::json(['error' => 'invalid_body'], 422);
        }
        if (($denied = self::denied($body, self::CREATE_FIELDS)) !== null) {
            return $denied;
        }
        [$data, $invalid] = TournamentInput::validateNew($body, self::CREATE_FIELDS, array_column($this->settings->list('account', true), 'label'));
        if ($invalid !== []) {
            return self::invalid($invalid);
        }
        $data += $this->settings->fees();
        $user = $this->user();
        $coachId = $me; // Ein verknüpfter Anlegender wird Betreuer, auch als admin.
        $id = $this->transaction(function () use ($data, $user, $coachId): int {
            $id = $this->tournaments->create($data, $user?->id, $coachId);
            $this->audit->log($user?->id, 'create', 'tournament', $id, 'fields: ' . implode(', ', array_keys($data)));
            return $id;
        });
        return Response::json(['id' => $id], 201);
    }

    private function show(Request $r, array $params): Response
    {
        [$t, $access, $me] = $this->load($params);
        if ($t === null) {
            return self::notFound();
        }
        $user = $this->user();
        $akYear = TournamentInput::akYear($t['start_date']);
        $tournament = [
            'id' => $t['id'], 'kind' => $t['kind'], 'title' => $t['title'], 'place' => $t['place'],
            'start_date' => $t['start_date'], 'end_date' => $t['end_date'], 'ak_year' => $akYear, 'status' => $t['status'],
            'base_fee_cents' => $t['base_fee_cents'], 'sibling_pct' => $t['sibling_pct'], 'cancel_pct' => $t['cancel_pct'],
            'guest_pct' => $t['guest_pct'], 'account' => $t['account'], 'info' => $t['info'],
            'created_by_name' => $t['created_by_name'],
            'coaches' => $this->tournaments->coaches($t['id'], $me),
            'participants' => $this->tournaments->participants($t['id'], $akYear),
            'expenses' => array_map(fn(array $e): array => $this->presentExpense($e, $t, $access, $me),
                $this->tournaments->expenses($t['id'])),
            'incomes' => $this->tournaments->incomes($t['id']),
        ];
        $labels = static fn(array $items): array => array_column($items, 'label');
        return Response::json([
            'tournament' => $tournament,
            'can' => [
                'edit' => $access->canEdit($t['status'], $t['coach_ids']),
                'delete' => $user !== null && $access->canDelete($t['status'], $t['created_by'], $user->id),
            ],
            'warnings' => $this->tournaments->warnings($t['id']),
            'settlement' => $this->settlement($t['id']),
            'options' => [
                'accounts' => $labels($this->settings->list('account', true)),
                'cost_items' => $labels($this->settings->list('cost_item', true)),
            ],
        ]);
    }

    private function update(Request $r, array $params): Response
    {
        [$t, $access] = $this->load($params);
        if ($t === null) {
            return self::notFound();
        }
        $body = self::object($r->json);
        if ($body === null) {
            return Response::json(['error' => 'invalid_body'], 422);
        }
        if (($denied = self::denied($body, TournamentRepo::FIELDS)) !== null) {
            return $denied;
        }
        [$data, $invalid] = TournamentInput::validate($body, $t);
        if (array_key_exists('account', $data) && $data['account'] !== null && !$this->accountAllowed($data['account'], $t['account'])) {
            $invalid[] = 'account';
        }
        if ($invalid !== []) {
            return self::invalid(self::ordered($invalid, array_keys($body)));
        }
        if (!$access->canEdit($t['status'], $t['coach_ids'])) {
            return Response::json(['error' => 'forbidden'], 403);
        }
        // Neue Beträge für alle nicht überschriebenen Athleten, vor dem Speichern berechnet.
        $fees = [];
        if (array_intersect(array_keys($data), self::RATE_FIELDS) !== []) {
            $rates = array_merge($t, array_intersect_key($data, array_flip(self::RATE_FIELDS)));
            foreach ($this->tournaments->computedCases($t['id']) as $pid => $case) {
                $cents = Fee::computed($case, $rates['base_fee_cents'], $rates['sibling_pct'], $rates['cancel_pct'], $rates['guest_pct']);
                if ($cents === null) {
                    return Response::json(['error' => 'invalid', 'fields' => ['guest_pct'], 'reason' => 'needs_override'], 422);
                }
                $fees[$pid] = $cents;
            }
        }
        $user = $this->user();
        $changed = $this->transaction(function () use ($t, $data, $fees, $user): array {
            $changed = $this->tournaments->update($t['id'], $data, $t);
            foreach ($fees as $pid => $cents) {
                $this->tournaments->setFee($pid, $cents);
            }
            if ($changed !== []) {
                $this->audit->log($user?->id, 'update', 'tournament', $t['id'], 'fields: ' . implode(', ', $changed));
                $this->applyDue($this->tournaments->find($t['id'])); // Das Enddatum kann sich geändert haben.
            }
            return $changed;
        });
        return Response::json(['id' => $t['id'], 'changed' => $changed]);
    }

    private function delete(Request $r, array $params): Response
    {
        [$t, $access] = $this->load($params);
        if ($t === null) {
            return self::notFound();
        }
        $user = $this->user();
        if ($user === null || !$access->canDelete($t['status'], $t['created_by'], $user->id)) {
            return Response::json(['error' => 'forbidden'], 403);
        }
        $this->transaction(function () use ($t, $user): void {
            $this->tournaments->delete($t['id']);
            $this->audit->log($user->id, 'delete', 'tournament', $t['id'], 'tournament');
        });
        return Response::json(['deleted' => true]);
    }

    private function setCoaches(Request $r, array $params): Response
    {
        [$t, $access, $me] = $this->load($params);
        if ($t === null) {
            return self::notFound();
        }
        $body = self::object($r->json);
        if ($body === null) {
            return Response::json(['error' => 'invalid_body'], 422);
        }
        if (($denied = self::denied($body, ['coach_ids'])) !== null) {
            return $denied;
        }
        $ids = $body['coach_ids'] ?? null;
        if (!is_array($ids) || !array_is_list($ids) || count(array_filter($ids, 'is_int')) !== count($ids)
            || count(array_unique($ids)) !== count($ids)) {
            return self::invalid(['coach_ids']);
        }
        $active = $this->tournaments->coachActive($ids);
        foreach ($ids as $id) {
            // Unbekannt, oder neu hinzu und passiv. Schon zugeordnete passive Betreuer dürfen bleiben.
            if (!array_key_exists($id, $active) || (!$active[$id] && !in_array($id, $t['coach_ids'], true))) {
                return self::invalid(['coach_ids']);
            }
        }
        if (!$access->canEdit($t['status'], $t['coach_ids'])) {
            return Response::json(['error' => 'forbidden'], 403);
        }
        if (!$access->isAdmin() && $me !== null && in_array($me, $t['coach_ids'], true) && !in_array($me, $ids, true)) {
            return Response::json(['error' => 'self_removal'], 409);
        }
        // Ein eingetragener Vorschuss ginge mit der Zeile verloren (Entscheidung Projektinhaber, 02.12.2026).
        $withAdvance = array_values(array_filter(array_diff($t['coach_ids'], $ids),
            fn(int $gone): bool => $this->tournaments->coaches($t['id'], null, $gone)[0]['advance_cents'] !== 0));
        if ($withAdvance !== []) {
            return Response::json(['error' => 'advance_set', 'coach_ids' => $withAdvance], 409);
        }
        $before = $t['coach_ids'];
        $after = $ids;
        sort($after);
        if ($before !== $after) {
            $user = $this->user();
            $this->transaction(function () use ($t, $ids, $user): void {
                $this->tournaments->setCoaches($t['id'], $ids);
                $this->audit->log($user?->id, 'coaches', 'tournament', $t['id'], 'fields: coach_ids');
            });
        }
        return Response::json(['coaches' => $this->tournaments->coaches($t['id'], $me)]);
    }

    /**
     * Vorschuss eines Betreuers (Plan 2b, Task 3). Ohne tournaments.all write nur der eigene.
     * Prüfreihenfolge: Turnier (404), Betreuer im Turnier (404), fremde Felder (403), Wert (422), Rechte (403).
     */
    private function setAdvance(Request $r, array $params): Response
    {
        [$t, $access, $me] = $this->load($params);
        $cid = self::id($params['cid'] ?? '');
        if ($t === null || $cid === null || !in_array($cid, $t['coach_ids'], true)) {
            return self::notFound();
        }
        $body = self::object($r->json);
        if ($body === null) {
            return Response::json(['error' => 'invalid_body'], 422);
        }
        if (($denied = self::denied($body, ['advance_cents'])) !== null) {
            return $denied;
        }
        $cents = $body['advance_cents'] ?? null;
        if (!is_int($cents) || $cents < 0 || $cents > Fee::MAX_CENTS) {
            return self::invalid(['advance_cents']);
        }
        if (!$access->canEdit($t['status'], $t['coach_ids']) || (!$access->isAdmin() && $cid !== $me)) {
            return Response::json(['error' => 'forbidden'], 403);
        }
        $current = $this->tournaments->coaches($t['id'], $me, $cid)[0];
        if ($current['advance_cents'] !== $cents) {
            $user = $this->user();
            $this->transaction(function () use ($t, $cid, $cents, $user): void {
                $this->tournaments->setAdvance($t['id'], $cid, $cents);
                $this->audit->log($user?->id, 'advance', 'tournament', $t['id'], 'fields: advance_cents');
            });
        }
        return Response::json(['coach' => $this->tournaments->coaches($t['id'], $me, $cid)[0]]);
    }

    /** Abrechnung eines Turniers aus den gespeicherten Zeilen (Settlement::compute). */
    private function settlement(int $tournamentId): array
    {
        $in = $this->tournaments->settlementInputs($tournamentId);
        return Settlement::compute($in['participants'], $in['expenses'], $in['incomes'], $in['coaches']);
    }

    private function addParticipant(Request $r, array $params): Response
    {
        [$t, $access] = $this->load($params);
        if ($t === null) {
            return self::notFound();
        }
        $body = self::object($r->json);
        if ($body === null) {
            return Response::json(['error' => 'invalid_body'], 422);
        }
        if (($denied = self::denied($body, self::PARTICIPANT_CREATE)) !== null) {
            return $denied;
        }
        $playerId = $body['player_id'] ?? null;
        if (!is_int($playerId) || $playerId < 1 || !$this->tournaments->playerExists($playerId)) {
            return self::invalid(['player_id']);
        }
        $case = array_key_exists('fee_case', $body) ? $body['fee_case'] : Fee::defaultCase($this->tournaments->playerClubId($playerId));
        [$fee, $invalid] = $this->resolveFee($t, $case, $body['fee_override_cents'] ?? null, $body['fee_reason'] ?? null, array_keys($body));
        if ($invalid !== []) {
            return self::invalid($invalid);
        }
        if (!$access->canEdit($t['status'], $t['coach_ids'])) {
            return Response::json(['error' => 'forbidden'], 403);
        }
        if ($this->tournaments->hasParticipant($t['id'], $playerId)) {
            return Response::json(['error' => 'duplicate_participant'], 409);
        }
        $user = $this->user();
        try {
            $pid = $this->transaction(function () use ($t, $playerId, $fee, $body, $user): int {
                $pid = $this->tournaments->addParticipant($t['id'], $playerId, $fee);
                $this->audit->log($user?->id, 'participant_add', 'tournament', $t['id'], 'fields: ' . implode(', ', array_keys($body)));
                return $pid;
            });
        } catch (PDOException $e) {
            // Zwei gleichzeitige Anfragen: der eindeutige Schlüssel entscheidet.
            if (($e->errorInfo[1] ?? null) === 1062 && str_contains((string) ($e->errorInfo[2] ?? ''), 'uq_tournament_participants')) {
                return Response::json(['error' => 'duplicate_participant'], 409);
            }
            throw $e;
        }
        $akYear = TournamentInput::akYear($t['start_date']);
        return Response::json(['participant' => $this->tournaments->participant($t['id'], $pid, $akYear)], 201);
    }

    private function updateParticipant(Request $r, array $params): Response
    {
        [$t, $access] = $this->load($params);
        if ($t === null) {
            return self::notFound();
        }
        $akYear = TournamentInput::akYear($t['start_date']);
        $pid = self::id($params['pid'] ?? '');
        $current = $pid === null ? null : $this->tournaments->participant($t['id'], $pid, $akYear);
        if ($current === null) {
            return self::notFound();
        }
        $body = self::object($r->json);
        if ($body === null) {
            return Response::json(['error' => 'invalid_body'], 422);
        }
        if (($denied = self::denied($body, self::PARTICIPANT_UPDATE)) !== null) {
            return $denied;
        }
        $case = array_key_exists('fee_case', $body) ? $body['fee_case'] : $current['fee_case'];
        if (array_key_exists('fee_override_cents', $body)) {
            $override = $body['fee_override_cents'];
        } else {
            $override = $current['fee_overridden'] ? $current['fee_cents'] : null;
        }
        $reason = array_key_exists('fee_reason', $body) ? $body['fee_reason'] : $current['fee_reason'];
        [$fee, $invalid] = $this->resolveFee($t, $case, $override, $reason, array_keys($body));
        if ($invalid !== []) {
            return self::invalid($invalid);
        }
        if (!$access->canEdit($t['status'], $t['coach_ids'])) {
            return Response::json(['error' => 'forbidden'], 403);
        }
        $user = $this->user();
        $this->transaction(function () use ($t, $pid, $fee, $body, $user): void {
            $this->tournaments->updateParticipant($pid, $fee);
            $fields = array_values(array_intersect(self::PARTICIPANT_UPDATE, array_keys($body)));
            $this->audit->log($user?->id, 'participant_update', 'tournament', $t['id'], 'fields: ' . implode(', ', $fields));
        });
        return Response::json(['participant' => $this->tournaments->participant($t['id'], $pid, $akYear)]);
    }

    private function removeParticipant(Request $r, array $params): Response
    {
        [$t, $access] = $this->load($params);
        if ($t === null) {
            return self::notFound();
        }
        $pid = self::id($params['pid'] ?? '');
        if ($pid === null || $this->tournaments->participant($t['id'], $pid, TournamentInput::akYear($t['start_date'])) === null) {
            return self::notFound();
        }
        if (!$access->canEdit($t['status'], $t['coach_ids'])) {
            return Response::json(['error' => 'forbidden'], 403);
        }
        $user = $this->user();
        $this->transaction(function () use ($t, $pid, $user): void {
            $this->tournaments->removeParticipant($pid);
            $this->audit->log($user?->id, 'participant_remove', 'tournament', $t['id'], 'participant: ' . $pid);
        });
        return Response::json(['deleted' => true]);
    }

    private function addExpense(Request $r, array $params): Response
    {
        [$t, $access, $me] = $this->load($params);
        if ($t === null) {
            return self::notFound();
        }
        $body = self::object($r->json);
        if ($body === null) {
            return Response::json(['error' => 'invalid_body'], 422);
        }
        if (($denied = self::denied($body, TournamentRepo::EXPENSE_FIELDS)) !== null) {
            return $denied;
        }
        $defaults = ['spent_on' => null, 'cost_item' => null, 'description' => null, 'amount_cents' => null, 'foreign_note' => null];
        [$data, $invalid] = $this->validateExpense($body + $defaults, $t, null);
        if (!array_key_exists('payer_coach_id', $body)) {
            $invalid[] = 'payer_coach_id'; // Pflicht: null heißt Kreditkarte
        }
        if ($invalid !== []) {
            return self::invalid(self::ordered($invalid, TournamentRepo::EXPENSE_FIELDS));
        }
        if (!$access->canEdit($t['status'], $t['coach_ids'])) {
            return Response::json(['error' => 'forbidden'], 403);
        }
        if (!$access->isAdmin() && $data['payer_coach_id'] !== null && $data['payer_coach_id'] !== $me) {
            return Response::json(['error' => 'forbidden', 'fields' => ['payer_coach_id']], 403);
        }
        $user = $this->user();
        $eid = $this->transaction(function () use ($t, $data, $body, $user): int {
            $eid = $this->tournaments->addExpense($t['id'], $data, $user?->id);
            $this->audit->log($user?->id, 'expense_add', 'tournament', $t['id'], 'fields: ' . implode(', ', array_keys($body)));
            return $eid;
        });
        return Response::json(['expense' => $this->presentExpense($this->tournaments->expenses($t['id'], $eid)[0], $t, $access, $me)], 201);
    }

    private function updateExpense(Request $r, array $params): Response
    {
        [$t, $access, $me] = $this->load($params);
        $current = $t === null ? null : $this->findExpense($t, $params);
        if ($current === null) {
            return self::notFound();
        }
        $body = self::object($r->json);
        if ($body === null) {
            return Response::json(['error' => 'invalid_body'], 422);
        }
        if (($denied = self::denied($body, TournamentRepo::EXPENSE_FIELDS)) !== null) {
            return $denied;
        }
        [$data, $invalid] = $this->validateExpense($body, $t, $current);
        if ($invalid !== []) {
            return self::invalid(self::ordered($invalid, array_keys($body)));
        }
        if (!$this->canEditExpense($current, $t, $access, $me)) {
            return Response::json(['error' => 'forbidden'], 403);
        }
        if (!$access->isAdmin() && array_key_exists('payer_coach_id', $data) && $data['payer_coach_id'] !== null
            && $data['payer_coach_id'] !== $me) {
            return Response::json(['error' => 'forbidden', 'fields' => ['payer_coach_id']], 403);
        }
        $user = $this->user();
        $this->transaction(function () use ($t, $current, $data, $user): void {
            $changed = $this->tournaments->updateExpense($current['id'], $data, $current);
            if ($changed !== []) {
                $this->audit->log($user?->id, 'expense_update', 'tournament', $t['id'], 'fields: ' . implode(', ', $changed));
            }
        });
        return Response::json(['expense' => $this->presentExpense($this->tournaments->expenses($t['id'], $current['id'])[0], $t, $access, $me)]);
    }

    private function removeExpense(Request $r, array $params): Response
    {
        [$t, $access, $me] = $this->load($params);
        $current = $t === null ? null : $this->findExpense($t, $params);
        if ($current === null) {
            return self::notFound();
        }
        if (!$this->canEditExpense($current, $t, $access, $me)) {
            return Response::json(['error' => 'forbidden'], 403);
        }
        $user = $this->user();
        $this->transaction(function () use ($t, $current, $user): void {
            $this->tournaments->removeExpense($current['id']);
            $this->audit->log($user?->id, 'expense_remove', 'tournament', $t['id'], 'expense: ' . $current['id']);
        });
        return Response::json(['deleted' => true]);
    }

    private function addIncome(Request $r, array $params): Response
    {
        [$t, $access] = $this->load($params);
        if ($t === null) {
            return self::notFound();
        }
        $body = self::object($r->json);
        if ($body === null) {
            return Response::json(['error' => 'invalid_body'], 422);
        }
        if (($denied = self::denied($body, TournamentRepo::INCOME_FIELDS)) !== null) {
            return $denied;
        }
        [$data, $invalid] = self::validateIncome($body + ['description' => null, 'amount_cents' => null]);
        if ($invalid !== []) {
            return self::invalid(self::ordered($invalid, TournamentRepo::INCOME_FIELDS));
        }
        if (!$access->canEdit($t['status'], $t['coach_ids'])) {
            return Response::json(['error' => 'forbidden'], 403);
        }
        $user = $this->user();
        $iid = $this->transaction(function () use ($t, $data, $user): int {
            $iid = $this->tournaments->addIncome($t['id'], $data, $user?->id);
            $this->audit->log($user?->id, 'income_add', 'tournament', $t['id'], 'fields: ' . implode(', ', array_keys($data)));
            return $iid;
        });
        return Response::json(['income' => $this->tournaments->incomes($t['id'], $iid)[0]], 201);
    }

    private function updateIncome(Request $r, array $params): Response
    {
        [$t, $access] = $this->load($params);
        $current = $t === null ? null : $this->findIncome($t, $params);
        if ($current === null) {
            return self::notFound();
        }
        $body = self::object($r->json);
        if ($body === null) {
            return Response::json(['error' => 'invalid_body'], 422);
        }
        if (($denied = self::denied($body, TournamentRepo::INCOME_FIELDS)) !== null) {
            return $denied;
        }
        [$data, $invalid] = self::validateIncome($body);
        if ($invalid !== []) {
            return self::invalid(self::ordered($invalid, array_keys($body)));
        }
        if (!$access->canEdit($t['status'], $t['coach_ids'])) {
            return Response::json(['error' => 'forbidden'], 403);
        }
        $user = $this->user();
        $this->transaction(function () use ($t, $current, $data, $user): void {
            $changed = $this->tournaments->updateIncome($current['id'], $data, $current);
            if ($changed !== []) {
                $this->audit->log($user?->id, 'income_update', 'tournament', $t['id'], 'fields: ' . implode(', ', $changed));
            }
        });
        return Response::json(['income' => $this->tournaments->incomes($t['id'], $current['id'])[0]]);
    }

    private function removeIncome(Request $r, array $params): Response
    {
        [$t, $access] = $this->load($params);
        $current = $t === null ? null : $this->findIncome($t, $params);
        if ($current === null) {
            return self::notFound();
        }
        if (!$access->canEdit($t['status'], $t['coach_ids'])) {
            return Response::json(['error' => 'forbidden'], 403);
        }
        $user = $this->user();
        $this->transaction(function () use ($t, $current, $user): void {
            $this->tournaments->removeIncome($current['id']);
            $this->audit->log($user?->id, 'income_remove', 'tournament', $t['id'], 'income: ' . $current['id']);
        });
        return Response::json(['deleted' => true]);
    }

    private function findIncome(array $t, array $params): ?array
    {
        $iid = self::id($params['iid'] ?? '');
        return $iid === null ? null : ($this->tournaments->incomes($t['id'], $iid)[0] ?? null);
    }

    /**
     * Sonstige Einnahme prüfen (Plan 2b, Festlegungen): Beschreibung Pflicht, 1 bis 190 Zeichen;
     * Betrag ganze Zahl, nicht 0, höchstens 10.000.000 Cent ohne Vorzeichen.
     * @return array{0: array<string, mixed>, 1: list<string>}
     */
    private static function validateIncome(array $body): array
    {
        $data = [];
        $invalid = [];
        foreach ($body as $f => $v) {
            if ($f === 'amount_cents') {
                $ok = is_int($v) && $v !== 0 && abs($v) <= Fee::MAX_CENTS;
            } else {
                [$ok, $v] = self::text($v, 190);
                $ok = $ok && $v !== null;
            }
            if ($ok) {
                $data[$f] = $v;
            } else {
                $invalid[] = (string) $f;
            }
        }
        return [$data, $invalid];
    }

    private function findExpense(array $t, array $params): ?array
    {
        $eid = self::id($params['eid'] ?? '');
        return $eid === null ? null : ($this->tournaments->expenses($t['id'], $eid)[0] ?? null);
    }

    /**
     * Turnier bearbeitbar und mit Gesamtrecht, sonst nur selbst angelegt und mit Zahler Kreditkarte oder man selbst.
     * Design 4: Ein Betreuer ändert nie die Auslagen eines anderen Betreuers (auch nicht, wenn admin den Zahler umgesetzt hat).
     */
    private function canEditExpense(array $expense, array $t, TournamentAccess $access, ?int $me): bool
    {
        if (!$access->canEdit($t['status'], $t['coach_ids'])) {
            return false;
        }
        if ($access->isAdmin()) {
            return true;
        }
        return $expense['created_by'] !== null && $expense['created_by'] === $this->user()?->id
            && ($expense['payer_coach_id'] === null || $expense['payer_coach_id'] === $me);
    }

    private function presentExpense(array $e, array $t, TournamentAccess $access, ?int $me): array
    {
        $out = $e;
        unset($out['created_by']);
        $out['can_edit'] = $this->canEditExpense($e, $t, $access, $me);
        return $out;
    }

    /**
     * Felder einer Ausgabe prüfen (Design 8.5). Beim Ändern dürfen Kostenpunkt und Zahler ihren gespeicherten
     * Wert behalten, auch wenn der Kostenpunkt inzwischen inaktiv ist oder der Zahler nicht mehr Betreuer ist.
     * @return array{0: array<string, mixed>, 1: list<string>}
     */
    private function validateExpense(array $body, array $t, ?array $current): array
    {
        $data = [];
        $invalid = [];
        foreach ($body as $f => $v) {
            $ok = true;
            switch ($f) {
                case 'spent_on':
                    $ok = $v === null || (is_string($v) && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $v, $m) === 1
                        && checkdate((int) $m[2], (int) $m[3], (int) $m[1]));
                    break;
                case 'amount_cents':
                    $ok = is_int($v) && $v !== 0 && abs($v) <= Fee::MAX_CENTS;
                    break;
                case 'payer_coach_id':
                    $ok = $v === null || (is_int($v) && (in_array($v, $t['coach_ids'], true) || $v === ($current['payer_coach_id'] ?? null)));
                    break;
                case 'cost_item':
                    [$ok, $v] = self::text($v, 100);
                    $ok = $ok && $v !== null && ($v === ($current['cost_item'] ?? null)
                        || in_array($v, array_column($this->settings->list('cost_item', true), 'label'), true));
                    break;
                case 'description':
                    [$ok, $v] = self::text($v, 190);
                    $v ??= '';
                    break;
                case 'foreign_note':
                    [$ok, $v] = self::text($v, 100);
                    break;
            }
            if ($ok) {
                $data[$f] = $v;
            } else {
                $invalid[] = (string) $f;
            }
        }
        return [$data, $invalid];
    }

    /**
     * Einzeiliger Text: Rand-Leerraum entfernt, keine Steuerzeichen, leer wird null.
     * @return array{0: bool, 1: ?string}
     */
    private static function text(mixed $v, int $max): array
    {
        if ($v === null) {
            return [true, null];
        }
        if (!is_string($v) || !mb_check_encoding($v, 'UTF-8')) {
            return [false, null];
        }
        $v = (string) preg_replace(PlayerInput::EDGE_SPACE, '', $v);
        if (mb_strlen($v, 'UTF-8') > $max || preg_match('/\p{Cc}/u', $v) === 1) {
            return [false, null];
        }
        return [true, $v === '' ? null : $v];
    }

    /**
     * Fall, Überschreiben und Grund prüfen und den Betrag bestimmen. Ohne Überschreiben kein Grund.
     * @param list<string> $order Reihenfolge der Fehlerliste
     * @return array{0: array{fee_case:string, fee_cents:int, fee_overridden:bool, fee_reason:?string}|null, 1: list<string>}
     */
    private function resolveFee(array $t, mixed $case, mixed $override, mixed $reason, array $order): array
    {
        $invalid = [];
        if (!is_string($case) || !in_array($case, Fee::CASES, true)) {
            $invalid[] = 'fee_case';
        }
        if ($override !== null && !is_int($override)) {
            $invalid[] = 'fee_override_cents';
        }
        if ($reason !== null) {
            if (!is_string($reason) || !mb_check_encoding($reason, 'UTF-8')) {
                $invalid[] = 'fee_reason';
            } else {
                $reason = (string) preg_replace(PlayerInput::EDGE_SPACE, '', $reason);
                if (mb_strlen($reason, 'UTF-8') > self::REASON_MAX || preg_match('/\p{Cc}/u', $reason) === 1) {
                    $invalid[] = 'fee_reason';
                }
                $reason = $reason === '' ? null : $reason;
            }
        }
        if ($invalid === []) {
            $res = Fee::resolve($case, $override, $reason, $t['base_fee_cents'], $t['sibling_pct'], $t['cancel_pct'], $t['guest_pct']);
            if (!$res['ok']) {
                $invalid = $res['fields'];
            }
        }
        if ($invalid !== []) {
            return [null, self::ordered(array_values(array_unique($invalid)), [...$order, ...self::PARTICIPANT_CREATE])];
        }
        return [[
            'fee_case' => $case,
            'fee_cents' => $res['fee_cents'],
            'fee_overridden' => $res['fee_overridden'],
            'fee_reason' => $res['fee_overridden'] ? $reason : null,
        ], []];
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
        return [$t === null ? null : $this->applyDue($t), $access, $me];
    }

    /**
     * Speichert einen fälligen Wechsel zwischen Planung und In Abrechnung, Protokoll ohne handelnde Person.
     * Öffnen zwei Personen gleichzeitig, wechselt und protokolliert nur einer.
     * @param array<string, mixed> $t aus find() oder overview()
     * @return array<string, mixed> dasselbe Turnier mit dem gültigen Status
     */
    private function applyDue(array $t): array
    {
        $today = (new DateTimeImmutable('@' . ($this->clock)()))->setTimezone(new DateTimeZone(self::TZ))->format('Y-m-d');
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
            // Ein anderer war schneller: seinen Stand ganz übernehmen, nicht nur den Status.
            $t = array_merge($t, array_intersect_key($this->tournaments->find($t['id']) ?? [], $t));
        }
        if (isset($t['coaches_confirmed']) && $t['status'] === 'planning') {
            $t['coaches_confirmed'] = 0;
        }
        return $t;
    }

    /** Ändernde Route: Prüfen und Speichern in einer Transaktion, load() sperrt das Turnier. Auch eine Ablehnung wird abgeschlossen. */
    private function writing(callable $handler): Closure
    {
        return fn(Request $r, array $params): Response => $this->transaction(static fn(): Response => $handler($r, $params));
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

    /** Konto aus der Liste: aktiv, oder das schon gespeicherte. */
    private function accountAllowed(string $label, ?string $current): bool
    {
        return $label === $current || in_array($label, array_column($this->settings->list('account', true), 'label'), true);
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
