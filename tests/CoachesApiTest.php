<?php
declare(strict_types=1);

use App\Api\AuthController;
use App\Api\CoachesController;
use App\Auth\AuthGuard;
use App\Auth\Session;
use App\Auth\TestAuthProvider;
use App\Config;
use App\Http\Request;
use App\Http\Response;
use App\Http\Router;
use App\Migrator;
use App\Rbac\Permissions;
use App\Repo\CoachRepo;
use App\Repo\UserRepo;

require_once __DIR__ . '/support/db.php';

/** Migrierte Datenbank mit zwei erfundenen Spielern; as(person) liefert [Router, CSRF-Token]. */
$setup = static function (): object {
    $pdo = testPdo();
    (new Migrator($pdo, __DIR__ . '/../migrations'))->migrate();
    $pdo->exec("INSERT INTO players (id, last_name, first_name) VALUES (1, 'Doppelrolle', 'Theo'), (2, 'Köppen', 'Arvid')");
    return new class ($pdo) {
        public function __construct(public PDO $pdo)
        {
        }

        public function as(string $person): array
        {
            $store = [];
            $clock = static fn(): int => 1794787200;
            $cfg = new Config(['env' => 'development', 'test_auth' => true]);
            $session = new Session($store, static function (): void {
            });
            $users = new UserRepo($this->pdo);
            $guard = new AuthGuard($session, $users, 3600, $clock);
            $router = new Router($guard, static function (string $line): void {
                fwrite(STDERR, $line . "\n");
            });
            (new AuthController($session, $users, $guard, new TestAuthProvider(TestAuthProvider::defaultPersonas()), $cfg, $clock))->routes($router);
            (new CoachesController($this->pdo, Permissions::fromDb($this->pdo), $guard))->routes($router);
            $res = $router->dispatch(Request::fromParts('POST', '/api/auth/test-login', [], ['Content-Type' => 'application/json'], json_encode(['person' => $person])));
            if ($res->status !== 200) {
                throw new RuntimeException('Anmeldung fehlgeschlagen: ' . $person);
            }
            return [$router, $res->body['csrf']];
        }

        public function userId(string $person): int
        {
            $st = $this->pdo->prepare('SELECT id FROM users WHERE subject = ?');
            $st->execute(['test:' . $person]);
            return (int) $st->fetchColumn();
        }
    };
};

$send = static function (Router $router, string $token, string $method, string $path, $body): Response {
    return $router->dispatch(Request::fromParts($method, $path, [], [
        'Content-Type' => 'application/json',
        'X-CSRF-Token' => $token,
    ], json_encode($body)));
};

$get = static fn(Router $router, string $path): Response => $router->dispatch(new Request('GET', $path, []));

return [
    'kaderpflege legt einen Betreuer an und verknüpft das Konto' => function () use ($setup, $send, $get): void {
        $env = $setup();
        $env->as('trainer');
        $trainer = $env->userId('trainer');
        [$router, $token] = $env->as('kaderpflege');
        $res = $send($router, $token, 'POST', '/api/coaches', ['last_name' => ' Muster ', 'first_name' => 'Jana', 'user_id' => $trainer]);
        assertSame(201, $res->status);
        $id = $res->body['id'];
        $list = $get($router, '/api/coaches');
        assertSame(200, $list->status);
        assertSame([['id' => $id, 'last_name' => 'Muster', 'first_name' => 'Jana', 'active' => true, 'user_id' => $trainer,
            'user_name' => 'Tina Training', 'player_id' => null, 'player_name' => null]], $list->body['coaches']);
        assertTrue(in_array('Tina Training', array_column($list->body['users'], 'name'), true), 'Auswahl der Benutzer mit Schreibrecht');
        assertSame(['id', 'name'], array_keys($list->body['users'][0]), 'Benutzer nur mit id und Name');
        $log = $env->pdo->query("SELECT action, object_type, summary FROM audit_log WHERE object_type = 'coach'")->fetchAll(PDO::FETCH_ASSOC);
        assertSame([['action' => 'create', 'object_type' => 'coach', 'summary' => 'fields: last_name, first_name, user_id']], $log);
        assertSame($id, (new CoachRepo($env->pdo))->idForUser($trainer));
    },
    'Kaderspieler verknüpfen, player_name ist „Name, Vorname“' => function () use ($setup, $send, $get): void {
        $env = $setup();
        [$router, $token] = $env->as('admin');
        $id = $send($router, $token, 'POST', '/api/coaches', ['last_name' => 'Doppelrolle', 'first_name' => 'Theo', 'player_id' => 1])->body['id'];
        $row = $get($router, '/api/coaches')->body['coaches'][0];
        assertSame(1, $row['player_id']);
        assertSame('Doppelrolle, Theo', $row['player_name']);
        $res = $send($router, $token, 'PUT', '/api/coaches/' . $id, ['player_id' => null, 'first_name' => 'Theodor']);
        assertSame(200, $res->status);
        assertSame(['id' => $id, 'changed' => ['first_name', 'player_id']], $res->body);
        assertSame(['id' => $id, 'changed' => []], $send($router, $token, 'PUT', '/api/coaches/' . $id, ['first_name' => 'Theodor'])->body);
        assertSame(2, (int) $env->pdo->query("SELECT COUNT(*) FROM audit_log WHERE object_type = 'coach'")->fetchColumn(), 'ohne Änderung kein Eintrag');
    },
    'Konto oder Spieler schon zugeordnet ergibt 422 duplicate' => function () use ($setup, $send): void {
        $env = $setup();
        $env->as('trainer');
        $trainer = $env->userId('trainer');
        [$router, $token] = $env->as('kaderpflege');
        $send($router, $token, 'POST', '/api/coaches', ['last_name' => 'Muster', 'first_name' => 'Jana', 'user_id' => $trainer, 'player_id' => 2]);
        $res = $send($router, $token, 'POST', '/api/coaches', ['last_name' => 'Probe', 'first_name' => 'Max', 'user_id' => $trainer]);
        assertSame(422, $res->status);
        assertSame(['error' => 'invalid', 'fields' => ['user_id'], 'reason' => 'duplicate'], $res->body);
        $res = $send($router, $token, 'POST', '/api/coaches', ['last_name' => 'Probe', 'first_name' => 'Max', 'player_id' => 2]);
        assertSame(['error' => 'invalid', 'fields' => ['player_id'], 'reason' => 'duplicate'], $res->body);
        $other = $send($router, $token, 'POST', '/api/coaches', ['last_name' => 'Probe', 'first_name' => 'Max'])->body['id'];
        $res = $send($router, $token, 'PUT', '/api/coaches/' . $other, ['player_id' => 2]);
        assertSame(422, $res->status, 'auch beim Ändern');
        assertSame('duplicate', $res->body['reason']);
        assertSame(2, (int) $env->pdo->query('SELECT COUNT(*) FROM coaches')->fetchColumn(), 'nichts zusätzlich gespeichert');
        assertSame(2, (int) $env->pdo->query("SELECT COUNT(*) FROM audit_log WHERE object_type = 'coach'")->fetchColumn());
    },
    'unbekanntes Konto oder unbekannter Spieler ergibt 422 mit dem Feld' => function () use ($setup, $send): void {
        $env = $setup();
        [$router, $token] = $env->as('kaderpflege');
        foreach ([['user_id' => 999], ['player_id' => 999], ['user_id' => '1'], ['player_id' => 0]] as $bad) {
            $res = $send($router, $token, 'POST', '/api/coaches', ['last_name' => 'Muster', 'first_name' => 'Jana'] + $bad);
            assertSame(422, $res->status, json_encode($bad));
            assertSame(array_keys($bad), $res->body['fields'], json_encode($bad));
        }
        foreach ([['last_name' => ''], ['first_name' => null], ['last_name' => str_repeat('x', 101)], ['last_name' => "Mus\tter"], ['active' => 'ja']] as $bad) {
            $res = $send($router, $token, 'POST', '/api/coaches', $bad + ['last_name' => 'Muster', 'first_name' => 'Jana']);
            assertSame(422, $res->status, json_encode($bad));
        }
        assertSame(422, $send($router, $token, 'POST', '/api/coaches', ['first_name' => 'Jana'])->status, 'Name fehlt');
        assertSame(0, (int) $env->pdo->query('SELECT COUNT(*) FROM coaches')->fetchColumn());
    },
    'trainer und basis lesen, schreiben nicht; ohne Rolle leere Liste' => function () use ($setup, $send, $get): void {
        $env = $setup();
        [$admin, $adminToken] = $env->as('admin');
        $id = $send($admin, $adminToken, 'POST', '/api/coaches', ['last_name' => 'Muster', 'first_name' => 'Jana'])->body['id'];
        foreach (['trainer', 'basis', 'pruefer', 'nada'] as $person) {
            [$router, $token] = $env->as($person);
            $res = $get($router, '/api/coaches');
            assertSame(200, $res->status, $person);
            assertSame(1, count($res->body['coaches']), $person);
            assertTrue(!array_key_exists('users', $res->body), $person . ' ohne Benutzerliste');
            assertSame(403, $send($router, $token, 'PUT', '/api/coaches/' . $id, ['first_name' => 'X'])->status, $person . ' PUT');
            assertSame(403, $send($router, $token, 'POST', '/api/coaches', ['last_name' => 'X', 'first_name' => 'Y'])->status, $person . ' POST');
        }
        [$router] = $env->as('ohne-rolle');
        assertSame(['coaches' => []], $get($router, '/api/coaches')->body);
        assertSame('Jana', $env->pdo->query('SELECT first_name FROM coaches')->fetchColumn());
    },
    'passiver Betreuer bleibt in der Liste, idForUser liefert null' => function () use ($setup, $send, $get): void {
        $env = $setup();
        $env->as('trainer');
        $trainer = $env->userId('trainer');
        [$router, $token] = $env->as('kaderpflege');
        $id = $send($router, $token, 'POST', '/api/coaches', ['last_name' => 'Muster', 'first_name' => 'Jana', 'user_id' => $trainer])->body['id'];
        assertSame(['id' => $id, 'changed' => ['active']], $send($router, $token, 'PUT', '/api/coaches/' . $id, ['active' => false])->body);
        $row = $get($router, '/api/coaches')->body['coaches'][0];
        assertSame(false, $row['active']);
        assertSame(null, (new CoachRepo($env->pdo))->idForUser($trainer));
        assertSame('Muster', (new CoachRepo($env->pdo))->find($id)['last_name']);
        assertSame(null, (new CoachRepo($env->pdo))->find(999));
    },
    'unbekanntes Feld iban ergibt 403 (keine Kontodaten)' => function () use ($setup, $send): void {
        $env = $setup();
        [$router, $token] = $env->as('admin');
        $res = $send($router, $token, 'POST', '/api/coaches', ['last_name' => 'Muster', 'first_name' => 'Jana', 'iban' => 'DE00']);
        assertSame(403, $res->status);
        assertSame(['iban'], $res->body['fields']);
        $id = $send($router, $token, 'POST', '/api/coaches', ['last_name' => 'Muster', 'first_name' => 'Jana'])->body['id'];
        $res = $send($router, $token, 'PUT', '/api/coaches/' . $id, ['id' => 5, 'street' => 'x']);
        assertSame(['error' => 'forbidden', 'fields' => ['id', 'street']], $res->body);
        assertSame(1, (int) $env->pdo->query('SELECT COUNT(*) FROM coaches')->fetchColumn());
    },
    'unbekannter Betreuer 404, kein DELETE' => function () use ($setup, $send): void {
        $env = $setup();
        [$router, $token] = $env->as('admin');
        assertSame(404, $send($router, $token, 'PUT', '/api/coaches/999', ['first_name' => 'X'])->status);
        assertSame(404, $send($router, $token, 'PUT', '/api/coaches/abc', ['first_name' => 'X'])->status);
        $id = $send($router, $token, 'POST', '/api/coaches', ['last_name' => 'Muster', 'first_name' => 'Jana'])->body['id'];
        assertSame(405, $send($router, $token, 'DELETE', '/api/coaches/' . $id, null)->status);
        assertSame(1, (int) $env->pdo->query('SELECT COUNT(*) FROM coaches')->fetchColumn());
    },
];
