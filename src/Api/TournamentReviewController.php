<?php
declare(strict_types=1);

namespace App\Api;

use App\Auth\AuthGuard;
use App\Domain\PlayerInput;
use App\Http\Request;
use App\Http\Response;
use App\Http\Router;
use App\Rbac\Permissions;
use PDO;

/**
 * Bestätigen je Betreuer, prüfen, zurückgeben und wieder öffnen (Plan 2c, Task 3; Entwurf 8.8 und 8.15).
 * Den Wechsel auf „Zur Prüfung“ stellt TournamentRequests::advance() fest.
 * Prüfreihenfolge: Turnier (404), fremde Felder (403), Werte (422), Recht (403), Status (409).
 * Im Protokoll stehen nur Aktion, Status und Betreuer-ID, nie Namen oder Kommentar.
 */
final class TournamentReviewController
{
    use TournamentRequests;

    private const COMMENT_MAX = 1000;

    /** @param (callable(): int)|null $clock Unixzeit, Standard time() */
    public function __construct(
        private PDO $pdo,
        private Permissions $permissions,
        private AuthGuard $guard,
        ?callable $clock = null,
    ) {
        $this->connect($clock);
    }

    public function routes(Router $router): void
    {
        $router->add('PUT', '/api/tournaments/{id}/coaches/{cid}/confirmation', $this->writing($this->confirmation(...)));
        $router->add('POST', '/api/tournaments/{id}/check', $this->writing($this->check(...)));
        $router->add('POST', '/api/tournaments/{id}/return', $this->writing($this->giveBack(...)));
        $router->add('POST', '/api/tournaments/{id}/reopen', $this->writing($this->reopen(...)));
    }

    private function confirmation(Request $r, array $params): Response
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
        if (($denied = self::denied($body, ['confirmation'])) !== null) {
            return $denied;
        }
        $new = $body['confirmation'];
        if (!in_array($new, ['submitted', 'none', null], true)) {
            return self::invalid(['confirmation']);
        }
        if ($t['status'] !== 'accounting') {
            return self::wrongStatus();
        }
        $current = $this->flow->confirmations($t['id'])[$cid];
        $rights = $access->confirmRights($t['status'], $t['coach_ids'], $cid, $current);
        // Eine vorhandene Bestätigung ersetzen heißt, sie zuerst zurückzunehmen.
        $needed = array_filter([$new ?? 'undo', $current !== null && $new !== $current ? 'undo' : null]);
        if (array_diff($needed, $rights) !== []) {
            return Response::json(['error' => 'forbidden'], 403);
        }
        if ($new !== $current) {
            if ($new === 'none' && in_array($cid, $this->flow->coachesWithExpenses($t['id']), true)) {
                return Response::json(['error' => 'has_expenses'], 409);
            }
            $user = $this->user();
            $this->flow->confirm($t['id'], $cid, $new, $new === null ? null : $this->now(), $new === null ? null : $user?->id);
            $this->audit->log($user?->id, $new === null ? 'unconfirm' : 'confirm', 'tournament', $t['id'],
                'coach: ' . $cid . ($new === null ? '' : ', ' . $new));
            $t = $this->advance($t);
        }
        return Response::json(['status' => $t['status'], 'coach' => $this->presentCoaches($t, $access, $me, $cid)[0]]);
    }

    private function check(Request $r, array $params): Response
    {
        [$t, $access] = $this->load($params);
        if ($t === null) {
            return self::notFound();
        }
        if (($denied = self::denied($r->json ?? [], [])) !== null) {
            return $denied;
        }
        if (!$access->isReviewer()) {
            return Response::json(['error' => 'forbidden'], 403);
        }
        if (!$access->canReview($t['status'])) {
            return self::wrongStatus();
        }
        $user = $this->user();
        $this->flow->check($t['id'], $user?->id, (string) $user?->name, $this->now());
        return $this->changed($t, 'checked');
    }

    private function giveBack(Request $r, array $params): Response
    {
        return $this->withComment($r, $params, 'review',
            fn(array $t, string $comment) => $this->flow->returnToAccounting($t['id'], $comment, $t['revision'] === 1));
    }

    private function reopen(Request $r, array $params): Response
    {
        return $this->withComment($r, $params, 'checked', fn(array $t, string $comment) => $this->flow->reopen($t['id'], $comment));
    }

    /** Zurück auf „In Abrechnung“ mit Pflichtkommentar. @param callable(array<string, mixed>, string): void $save */
    private function withComment(Request $r, array $params, string $from, callable $save): Response
    {
        [$t, $access] = $this->load($params);
        if ($t === null) {
            return self::notFound();
        }
        $body = $r->json ?? [];
        if (($denied = self::denied($body, ['comment'])) !== null) {
            return $denied;
        }
        $comment = $body['comment'] ?? null;
        if (!is_string($comment) || !mb_check_encoding($comment, 'UTF-8')) {
            return self::invalid(['comment']);
        }
        $comment = (string) preg_replace(PlayerInput::EDGE_SPACE, '', $comment);
        if ($comment === '' || mb_strlen($comment, 'UTF-8') > self::COMMENT_MAX || preg_match('/[^\P{Cc}\t\n\r]/u', $comment) === 1) {
            return self::invalid(['comment']);
        }
        if (!$access->isReviewer()) {
            return Response::json(['error' => 'forbidden'], 403);
        }
        if ($t['status'] !== $from) {
            return self::wrongStatus();
        }
        $save($t, $comment);
        return $this->changed($t, 'accounting');
    }

    private function changed(array $t, string $status): Response
    {
        $this->audit->log($this->user()?->id, 'status', 'tournament', $t['id'], $t['status'] . ' to ' . $status);
        return Response::json(['status' => $status]);
    }

    private static function wrongStatus(): Response
    {
        return Response::json(['error' => 'wrong_status'], 409);
    }

    private function now(): string
    {
        return gmdate('Y-m-d H:i:s', ($this->clock)());
    }
}
