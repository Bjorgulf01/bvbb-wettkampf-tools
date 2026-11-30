<?php
declare(strict_types=1);

namespace App\Api;

use App\Auth\AuthGuard;
use App\Domain\PlayerInput;
use App\Http\Request;
use App\Http\Response;
use App\Http\Router;
use App\Rbac\Permissions;
use App\Repo\AuditRepo;
use App\Repo\CoachRepo;
use PDO;
use PDOException;
use Throwable;

/**
 * Betreuerliste (Plan 2a, Task 5; Design 8.1).
 *  GET  /api/coaches       {coaches:[…]}, mit Schreibrecht zusätzlich users:[{id, name}] (aktive Benutzer)  (Leserecht coaches)
 *  POST /api/coaches       {last_name, first_name, active?, user_id?, player_id?}  201 {id}  (Schreibrecht coaches)
 *  PUT  /api/coaches/{id}  Teil davon  {id, changed:[…]}  (Schreibrecht coaches)
 * Kein DELETE: Betreuer werden nur auf passiv gesetzt. Keine Kontodaten und keine Anschrift.
 */
final class CoachesController
{
    private const GROUP = 'coaches';
    /** Eindeutige Schlüssel der Tabelle und das Feld dazu. */
    private const UNIQUE = ['uq_coaches_user' => 'user_id', 'uq_coaches_player' => 'player_id'];

    private CoachRepo $coaches;
    private AuditRepo $audit;

    public function __construct(
        private PDO $pdo,
        private Permissions $permissions,
        private AuthGuard $guard,
    ) {
        $this->coaches = new CoachRepo($pdo);
        $this->audit = new AuditRepo($pdo);
    }

    public function routes(Router $router): void
    {
        $router->add('GET', '/api/coaches', $this->list(...));
        $router->add('POST', '/api/coaches', $this->create(...));
        $router->add('PUT', '/api/coaches/{id}', $this->update(...));
    }

    private function list(Request $r, array $params): Response
    {
        if (!$this->can(Permissions::READ)) {
            return Response::json(['coaches' => []]);
        }
        $out = ['coaches' => $this->coaches->all()];
        if ($this->can(Permissions::WRITE)) {
            $out['users'] = array_map(
                static fn(array $u): array => ['id' => (int) $u['id'], 'name' => (string) $u['name']],
                $this->pdo->query('SELECT id, name FROM users WHERE active = 1 ORDER BY name, id')->fetchAll(PDO::FETCH_ASSOC)
            );
        }
        return Response::json($out);
    }

    private function create(Request $r, array $params): Response
    {
        if (!$this->can(Permissions::WRITE)) {
            return Response::json(['error' => 'forbidden'], 403);
        }
        $body = self::object($r->json);
        if ($body === null) {
            return Response::json(['error' => 'invalid_body'], 422);
        }
        if (($denied = self::denied($body)) !== null) {
            return $denied;
        }
        [$data, $invalid] = $this->validate($body + ['last_name' => null, 'first_name' => null]);
        if ($invalid !== []) {
            return Response::json(['error' => 'invalid', 'fields' => $invalid], 422);
        }
        $user = $this->guard->currentUser();
        try {
            $id = $this->transaction(function () use ($data, $user): int {
                $id = $this->coaches->create($data);
                $this->audit->log($user?->id, 'create', 'coach', $id, 'fields: ' . implode(', ', array_keys($data)));
                return $id;
            });
        } catch (PDOException $e) {
            return self::duplicate($e) ?? throw $e;
        }
        return Response::json(['id' => $id], 201);
    }

    private function update(Request $r, array $params): Response
    {
        if (!$this->can(Permissions::WRITE)) {
            return Response::json(['error' => 'forbidden'], 403);
        }
        $id = preg_match('/^[1-9]\d{0,9}$/', $params['id'] ?? '') === 1 ? (int) $params['id'] : null;
        $body = self::object($r->json);
        if ($body === null) {
            return Response::json(['error' => 'invalid_body'], 422);
        }
        if (($denied = self::denied($body)) !== null) {
            return $denied;
        }
        [$data, $invalid] = $this->validate($body);
        if ($invalid !== []) {
            return Response::json(['error' => 'invalid', 'fields' => $invalid], 422);
        }
        if ($id === null || $this->coaches->find($id) === null) {
            return Response::json(['error' => 'not_found'], 404);
        }
        $user = $this->guard->currentUser();
        try {
            $changed = $this->transaction(function () use ($id, $data, $user): array {
                $changed = $this->coaches->update($id, $data);
                if ($changed !== []) {
                    $this->audit->log($user?->id, 'update', 'coach', $id, 'fields: ' . implode(', ', $changed));
                }
                return $changed;
            });
        } catch (PDOException $e) {
            return self::duplicate($e) ?? throw $e;
        }
        return Response::json(['id' => $id, 'changed' => $changed]);
    }

    /**
     * @param array<string, mixed> $body nur Felder aus CoachRepo::COLUMNS
     * @return array{0: array<string, mixed>, 1: list<string>}
     */
    private function validate(array $body): array
    {
        $names = array_intersect_key($body, ['last_name' => 1, 'first_name' => 1]);
        [$data, $invalid] = PlayerInput::validate($names);
        foreach ($body as $f => $v) {
            if ($f === 'active') {
                is_bool($v) ? $data[$f] = $v : $invalid[] = $f;
            } elseif ($f === 'user_id' || $f === 'player_id') {
                if ($v === null || (is_int($v) && $v > 0 && $this->exists($f === 'user_id' ? 'users' : 'players', $v))) {
                    $data[$f] = $v;
                } else {
                    $invalid[] = $f;
                }
            }
        }
        // Reihenfolge wie im Body, damit Protokoll und Fehlerliste der Anfrage folgen.
        $ordered = [];
        foreach (array_keys($body) as $f) {
            if (array_key_exists($f, $data)) {
                $ordered[$f] = $data[$f];
            }
        }
        $invalid = array_values(array_filter(array_keys($body), static fn($f): bool => in_array($f, $invalid, true)));
        return [$ordered, $invalid];
    }

    private function exists(string $table, int $id): bool
    {
        $st = $this->pdo->prepare('SELECT 1 FROM ' . ($table === 'users' ? 'users' : 'players') . ' WHERE id = ?');
        $st->execute([$id]);
        return $st->fetchColumn() !== false;
    }

    /** Unbekannte Felder (etwa iban oder Anschrift): 403 für die ganze Anfrage. */
    private static function denied(array $body): ?Response
    {
        $denied = array_values(array_map('strval', array_diff(array_keys($body), CoachRepo::COLUMNS)));
        return $denied === [] ? null : Response::json(['error' => 'forbidden', 'fields' => $denied], 403);
    }

    /** Verstoß gegen einen eindeutigen Schlüssel: Konto oder Spieler gehört schon zu einem anderen Betreuer. */
    private static function duplicate(PDOException $e): ?Response
    {
        if (($e->errorInfo[1] ?? null) !== 1062) {
            return null;
        }
        foreach (self::UNIQUE as $key => $field) {
            if (str_contains((string) ($e->errorInfo[2] ?? ''), $key)) {
                return Response::json(['error' => 'invalid', 'fields' => [$field], 'reason' => 'duplicate'], 422);
            }
        }
        return null;
    }

    private static function object(mixed $json): ?array
    {
        return is_array($json) && $json !== [] && !array_is_list($json) ? $json : null;
    }

    private function can(string $mode): bool
    {
        return $this->permissions->can($this->guard->currentUser()?->roles ?? [], self::GROUP, $mode);
    }

    private function transaction(callable $fn): mixed
    {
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
