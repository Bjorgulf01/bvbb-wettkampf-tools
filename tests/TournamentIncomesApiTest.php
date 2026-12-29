<?php
declare(strict_types=1);

use App\Api\AuthController;
use App\Api\TournamentsController;
use App\Auth\AuthGuard;
use App\Auth\Session;
use App\Auth\TestAuthProvider;
use App\Config;
use App\Http\Request;
use App\Http\Response;
use App\Http\Router;
use App\Rbac\Permissions;
use App\Repo\UserRepo;

require_once __DIR__ . '/support/db.php';

/**
 * Sonstige Einnahmen (Plan 2b, Task 2). Migrierte Datenbank mit erfundenen Betreuern: A „Training, Tina“ (Konto trainer), B „Doppelrolle, Theo“
 * (Konto trainer-kaderpflege), C „Passiv, Paula“ (ohne Konto). Trainer A legt das Turnier an; B ist zunächst
 * nicht Betreuer. ->addB() nimmt B ins Turnier auf.
 */
$setup = static function (): object {
    $pdo = migratedPdo();
    $env = new class ($pdo) {
        public int $tournament = 0;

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
            // Uhr der Turniere: 20.02.2026, vor dem Beispielturnier, also in Planung.
            (new TournamentsController($this->pdo, Permissions::fromDb($this->pdo), $guard, static fn(): int => 1771588800))->routes($router);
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

        public function addB(): void
        {
            $this->pdo->exec("INSERT INTO tournament_coaches (tournament_id, coach_id) VALUES ({$this->tournament}, 12)");
        }
    };
    $env->as('trainer');
    $env->as('trainer-kaderpflege');
    $a = $env->userId('trainer');
    $b = $env->userId('trainer-kaderpflege');
    $pdo->exec("INSERT INTO coaches (id, last_name, first_name, user_id, active) VALUES
        (11, 'Training', 'Tina', $a, 1), (12, 'Doppelrolle', 'Theo', $b, 1), (13, 'Passiv', 'Paula', NULL, 1)");
    [$router, $token] = $env->as('trainer');
    $res = $router->dispatch(Request::fromParts('POST', '/api/tournaments', [], ['Content-Type' => 'application/json', 'X-CSRF-Token' => $token],
        json_encode(['title' => 'A-RLT U11/U13', 'place' => 'Friedrichsdorf', 'start_date' => '2026-02-27', 'end_date' => '2026-03-01', 'base_fee_cents' => 15000])));
    $env->tournament = $res->body['id'];
    return $env;
};

$send = static function (Router $router, string $token, string $method, string $path, $body = null): Response {
    return $router->dispatch(Request::fromParts($method, $path, [], [
        'Content-Type' => 'application/json',
        'X-CSRF-Token' => $token,
    ], $body === null ? '' : json_encode($body)));
};

$get = static fn(Router $router, string $path): Response => $router->dispatch(new Request('GET', $path, []));
$income = ['description' => 'Zuschuss Verein für Bälle', 'amount_cents' => 2000];

return [
    'Trainer trägt eine Einnahme ein, GET zeigt sie; Betreuer B ändert sie' => function () use ($setup, $send, $get, $income): void {
        $env = $setup();
        $id = $env->tournament;
        $env->addB();
        [$a, $tokenA] = $env->as('trainer');
        $res = $send($a, $tokenA, 'POST', "/api/tournaments/$id/incomes", $income);
        assertSame(201, $res->status);
        $i = $res->body['income'];
        assertSame(['id', 'description', 'amount_cents', 'created_by_name'], array_keys($i));
        assertSame(['Zuschuss Verein für Bälle', 2000, 'Tina Training'], [$i['description'], $i['amount_cents'], $i['created_by_name']]);
        $send($a, $tokenA, 'POST', "/api/tournaments/$id/incomes", ['description' => '  Korrektur  ', 'amount_cents' => -500]);
        $list = $get($a, '/api/tournaments/' . $id)->body['tournament']['incomes'];
        assertSame(['Zuschuss Verein für Bälle', 'Korrektur'], array_column($list, 'description'), 'nach id, Rand-Leerraum entfernt');
        [$b, $tokenB] = $env->as('trainer-kaderpflege');
        $res = $send($b, $tokenB, 'PUT', "/api/tournaments/$id/incomes/{$i['id']}", ['amount_cents' => 2500]);
        assertSame(200, $res->status);
        assertSame([2500, 'Zuschuss Verein für Bälle'], [$res->body['income']['amount_cents'], $res->body['income']['description']]);
        assertSame(['deleted' => true], $send($b, $tokenB, 'DELETE', "/api/tournaments/$id/incomes/{$i['id']}")->body, 'keine Einschränkung auf selbst angelegte');
        assertSame(['Korrektur'], array_column($get($a, '/api/tournaments/' . $id)->body['tournament']['incomes'], 'description'));
    },
    'Protokoll nur mit Feldnamen, income_update nur bei echter Änderung' => function () use ($setup, $send, $income): void {
        $env = $setup();
        $id = $env->tournament;
        [$router, $token] = $env->as('trainer');
        $iid = $send($router, $token, 'POST', "/api/tournaments/$id/incomes", $income)->body['income']['id'];
        assertSame(200, $send($router, $token, 'PUT', "/api/tournaments/$id/incomes/$iid", ['amount_cents' => 2000])->status, 'unverändert');
        $send($router, $token, 'PUT', "/api/tournaments/$id/incomes/$iid", ['amount_cents' => 2500, 'description' => 'Zuschuss Verein für Bälle']);
        $send($router, $token, 'DELETE', "/api/tournaments/$id/incomes/$iid");
        $log = $env->pdo->query("SELECT action, object_type, object_id, summary FROM audit_log WHERE action LIKE 'income%' ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
        assertSame(['income_add', 'income_update', 'income_remove'], array_column($log, 'action'));
        assertSame(['tournament', 'tournament', 'tournament'], array_column($log, 'object_type'));
        assertSame([$id, $id, $id], array_map('intval', array_column($log, 'object_id')));
        assertSame('fields: amount_cents', $log[1]['summary']);
        foreach ($log as $row) {
            assertTrue(!str_contains($row['summary'], '2000') && !str_contains($row['summary'], '2500')
                && !str_contains($row['summary'], 'Zuschuss'), $row['summary']);
        }
    },
    'Werte: Betrag und Beschreibung' => function () use ($setup, $send, $income): void {
        $env = $setup();
        $id = $env->tournament;
        [$router, $token] = $env->as('trainer');
        $bad = [
            [['amount_cents' => 0], 'amount_cents'],
            [['amount_cents' => '2000'], 'amount_cents'],
            [['amount_cents' => 10_000_001], 'amount_cents'],
            [['amount_cents' => -10_000_001], 'amount_cents'],
            [['amount_cents' => 20.5], 'amount_cents'],
            [['amount_cents' => null], 'amount_cents'],
            [['description' => ''], 'description'],
            [['description' => '   '], 'description'],
            [['description' => null], 'description'],
            [['description' => str_repeat('x', 191)], 'description'],
            [['description' => "a\u{0007}b"], 'description'],
            [['description' => 5], 'description'],
        ];
        foreach ($bad as [$change, $field]) {
            $res = $send($router, $token, 'POST', "/api/tournaments/$id/incomes", $change + $income);
            assertSame(422, $res->status, json_encode($change));
            assertSame([$field], $res->body['fields'], json_encode($change));
        }
        assertSame(['description'], $send($router, $token, 'POST', "/api/tournaments/$id/incomes", ['amount_cents' => 2000])->body['fields'], 'Beschreibung ist Pflicht');
        assertSame(['amount_cents'], $send($router, $token, 'POST', "/api/tournaments/$id/incomes", ['description' => 'x'])->body['fields'], 'Betrag ist Pflicht');
        $res = $send($router, $token, 'POST', "/api/tournaments/$id/incomes", ['description' => str_repeat('ü', 190), 'amount_cents' => -10_000_000]);
        assertSame(201, $res->status, 'Grenzen erlaubt, Umlaute zählen als ein Zeichen');
        $iid = $res->body['income']['id'];
        assertSame(['amount_cents'], $send($router, $token, 'PUT', "/api/tournaments/$id/incomes/$iid", ['amount_cents' => 0])->body['fields']);
        assertSame(['description'], $send($router, $token, 'PUT', "/api/tournaments/$id/incomes/$iid", ['description' => ''])->body['fields']);
        assertSame(1, (int) $env->pdo->query('SELECT COUNT(*) FROM tournament_incomes')->fetchColumn());
    },
    'fremde Felder 403, auch created_by' => function () use ($setup, $send, $income): void {
        $env = $setup();
        $id = $env->tournament;
        [$router, $token] = $env->as('trainer');
        $res = $send($router, $token, 'POST', "/api/tournaments/$id/incomes", ['created_by' => 1] + $income);
        assertSame(403, $res->status);
        assertSame(['error' => 'forbidden', 'fields' => ['created_by']], $res->body);
        $iid = $send($router, $token, 'POST', "/api/tournaments/$id/incomes", $income)->body['income']['id'];
        assertSame(['id', 'tournament_id'], $send($router, $token, 'PUT', "/api/tournaments/$id/incomes/$iid", ['id' => 3, 'tournament_id' => 9])->body['fields']);
        assertSame(422, $send($router, $token, 'POST', "/api/tournaments/$id/incomes", [])->status, 'leerer Body');
    },
    'Rechte: pruefer 403, Trainer ohne Zugriff 404, gesperrtes Turnier 403' => function () use ($setup, $send, $income): void {
        $env = $setup();
        $id = $env->tournament;
        [$a, $tokenA] = $env->as('trainer');
        $iid = $send($a, $tokenA, 'POST', "/api/tournaments/$id/incomes", $income)->body['income']['id'];
        [$p, $tokenP] = $env->as('pruefer');
        assertSame(403, $send($p, $tokenP, 'POST', "/api/tournaments/$id/incomes", $income)->status);
        assertSame(403, $send($p, $tokenP, 'PUT', "/api/tournaments/$id/incomes/$iid", ['amount_cents' => 1])->status);
        assertSame(403, $send($p, $tokenP, 'DELETE', "/api/tournaments/$id/incomes/$iid")->status);
        [$b, $tokenB] = $env->as('trainer-kaderpflege');
        assertSame(404, $send($b, $tokenB, 'POST', "/api/tournaments/$id/incomes", $income)->status);
        assertSame(404, $send($b, $tokenB, 'PUT', "/api/tournaments/$id/incomes/$iid", ['amount_cents' => 1])->status);
        assertSame(404, $send($b, $tokenB, 'DELETE', "/api/tournaments/$id/incomes/$iid")->status);
        $env->pdo->exec("UPDATE tournaments SET status = 'review'");
        assertSame(403, $send($a, $tokenA, 'POST', "/api/tournaments/$id/incomes", $income)->status);
        [$admin, $tokenAdmin] = $env->as('admin');
        assertSame(403, $send($admin, $tokenAdmin, 'DELETE', "/api/tournaments/$id/incomes/$iid")->status);
        $rows = $env->pdo->query('SELECT description, amount_cents FROM tournament_incomes')->fetchAll(PDO::FETCH_NUM);
        assertSame([['Zuschuss Verein für Bälle', 2000]], array_map(fn($r) => [$r[0], (int) $r[1]], $rows));
    },
    'Einnahme eines anderen Turniers im Pfad ergibt 404' => function () use ($setup, $send, $income): void {
        $env = $setup();
        $id = $env->tournament;
        [$router, $token] = $env->as('trainer');
        $other = $send($router, $token, 'POST', '/api/tournaments', ['title' => 'Zweites', 'place' => 'Cottbus',
            'start_date' => '2026-05-09', 'end_date' => '2026-05-10', 'base_fee_cents' => 9000])->body['id'];
        $iid = $send($router, $token, 'POST', "/api/tournaments/$other/incomes", $income)->body['income']['id'];
        assertSame(404, $send($router, $token, 'PUT', "/api/tournaments/$id/incomes/$iid", ['amount_cents' => 1])->status);
        assertSame(404, $send($router, $token, 'DELETE', "/api/tournaments/$id/incomes/$iid")->status);
        assertSame(404, $send($router, $token, 'PUT', "/api/tournaments/$id/incomes/999", ['amount_cents' => 1])->status, 'unbekannt');
        assertSame(404, $send($router, $token, 'PUT', "/api/tournaments/$id/incomes/abc", ['amount_cents' => 1])->status, 'keine Zahl');
        assertSame(1, (int) $env->pdo->query('SELECT COUNT(*) FROM tournament_incomes')->fetchColumn());
    },
];
