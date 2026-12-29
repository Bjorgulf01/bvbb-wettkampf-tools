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
 * Migrierte Datenbank mit erfundenen Betreuern: A „Training, Tina“ (Konto trainer), B „Doppelrolle, Theo“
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

$hotel = ['spent_on' => '2026-02-27', 'cost_item' => 'Unterkunft', 'description' => 'Hotel', 'amount_cents' => 83200, 'payer_coach_id' => null];
$ticket = ['spent_on' => '2026-02-26', 'cost_item' => 'Reisekosten', 'description' => 'Handyticket', 'amount_cents' => 520, 'payer_coach_id' => 11];

return [
    'Trainer trägt Ausgaben ein, GET zeigt sie sortiert nach Datum' => function () use ($setup, $send, $get, $hotel, $ticket): void {
        $env = $setup();
        $id = $env->tournament;
        [$router, $token] = $env->as('trainer');
        $res = $send($router, $token, 'POST', "/api/tournaments/$id/expenses", $hotel);
        assertSame(201, $res->status);
        $e = $res->body['expense'];
        assertSame(['2026-02-27', 'Unterkunft', 'Hotel', 83200, null, null, null, 'Tina Training', true],
            [$e['spent_on'], $e['cost_item'], $e['description'], $e['amount_cents'], $e['payer_coach_id'], $e['payer_name'], $e['foreign_note'], $e['created_by_name'], $e['can_edit']]);
        $res = $send($router, $token, 'POST', "/api/tournaments/$id/expenses", $ticket);
        assertSame('Training, Tina', $res->body['expense']['payer_name']);
        $send($router, $token, 'POST', "/api/tournaments/$id/expenses", ['cost_item' => 'Bälle', 'amount_cents' => -1500, 'payer_coach_id' => null, 'foreign_note' => '  ']);
        $list = $get($router, '/api/tournaments/' . $id)->body['tournament']['expenses'];
        assertSame(['Handyticket', 'Hotel', ''], array_column($list, 'description'), 'nach Datum, ohne Datum zuletzt');
        assertSame([true, true, true], array_column($list, 'can_edit'));
        assertSame([null, null], [$list[2]['spent_on'], $list[2]['foreign_note']]);
        assertSame(-1500, $list[2]['amount_cents'], 'Gutschrift negativ');
        $keys = ['id', 'spent_on', 'cost_item', 'description', 'amount_cents', 'payer_coach_id', 'payer_name', 'foreign_note', 'created_by_name', 'can_edit'];
        assertSame($keys, array_keys($list[0]));
        $log = $env->pdo->query("SELECT action, summary FROM audit_log WHERE action LIKE 'expense%'")->fetchAll(PDO::FETCH_ASSOC);
        assertSame(3, count($log));
        foreach ($log as $row) {
            assertTrue(!str_contains($row['summary'], '83200') && !str_contains($row['summary'], 'Hotel'), $row['summary']);
        }
    },
    'Zahler: ohne Gesamtrecht nur Kreditkarte oder man selbst; fremde Ausgaben nicht ändern' => function () use ($setup, $send, $get, $ticket): void {
        $env = $setup();
        $id = $env->tournament;
        $env->addB();
        [$a, $tokenA] = $env->as('trainer');
        $res = $send($a, $tokenA, 'POST', "/api/tournaments/$id/expenses", ['payer_coach_id' => 12] + $ticket);
        assertSame(403, $res->status);
        assertSame(['error' => 'forbidden', 'fields' => ['payer_coach_id']], $res->body);
        $eid = $send($a, $tokenA, 'POST', "/api/tournaments/$id/expenses", $ticket)->body['expense']['id'];
        [$b, $tokenB] = $env->as('trainer-kaderpflege');
        assertSame(false, $get($b, '/api/tournaments/' . $id)->body['tournament']['expenses'][0]['can_edit']);
        assertSame(403, $send($b, $tokenB, 'PUT', "/api/tournaments/$id/expenses/$eid", ['description' => 'x'])->status);
        assertSame(403, $send($b, $tokenB, 'DELETE', "/api/tournaments/$id/expenses/$eid")->status);
        [$admin, $tokenAdmin] = $env->as('admin');
        $res = $send($admin, $tokenAdmin, 'PUT', "/api/tournaments/$id/expenses/$eid", ['payer_coach_id' => 12]);
        assertSame(200, $res->status);
        assertSame([12, 'Doppelrolle, Theo'], [$res->body['expense']['payer_coach_id'], $res->body['expense']['payer_name']]);
        assertSame(true, $get($admin, '/api/tournaments/' . $id)->body['tournament']['expenses'][0]['can_edit']);
        // Design 4: Ein Betreuer ändert nie die Auslagen eines anderen. Zahler jetzt B: A darf nicht mehr ändern oder löschen.
        assertSame(false, $get($a, '/api/tournaments/' . $id)->body['tournament']['expenses'][0]['can_edit']);
        assertSame(403, $send($a, $tokenA, 'PUT', "/api/tournaments/$id/expenses/$eid", ['description' => 'Handyticket hin'])->status);
        assertSame(403, $send($a, $tokenA, 'DELETE', "/api/tournaments/$id/expenses/$eid")->status);
        assertSame(['Handyticket', 520], array_map(fn($v) => is_numeric($v) ? (int) $v : $v,
            $env->pdo->query('SELECT description, amount_cents FROM tournament_expenses')->fetch(PDO::FETCH_NUM)));
        assertSame(['deleted' => true], $send($admin, $tokenAdmin, 'DELETE', "/api/tournaments/$id/expenses/$eid")->body);
        $actions = $env->pdo->query("SELECT action, summary FROM audit_log WHERE action LIKE 'expense%' ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
        assertSame(['expense_add', 'expense_update', 'expense_remove'], array_column($actions, 'action'));
        assertSame('fields: payer_coach_id', $actions[1]['summary']);
    },
    'Werte: Betrag, Kostenpunkt, Zahler, Texte' => function () use ($setup, $send, $ticket): void {
        $env = $setup();
        $id = $env->tournament;
        [$router, $token] = $env->as('trainer');
        $bad = [
            [['amount_cents' => 0], 'amount_cents'],
            [['amount_cents' => '520'], 'amount_cents'],
            [['amount_cents' => 10_000_001], 'amount_cents'],
            [['amount_cents' => -10_000_001], 'amount_cents'],
            [['amount_cents' => 5.2], 'amount_cents'],
            [['cost_item' => 'Champagner'], 'cost_item'],
            [['cost_item' => null], 'cost_item'],
            [['payer_coach_id' => 13], 'payer_coach_id'],
            [['payer_coach_id' => 999], 'payer_coach_id'],
            [['payer_coach_id' => '11'], 'payer_coach_id'],
            [['spent_on' => '2026-02-30'], 'spent_on'],
            [['description' => str_repeat('x', 191)], 'description'],
            [['description' => "a\u{0007}b"], 'description'],
            [['foreign_note' => str_repeat('x', 101)], 'foreign_note'],
        ];
        foreach ($bad as [$change, $field]) {
            $res = $send($router, $token, 'POST', "/api/tournaments/$id/expenses", $change + $ticket);
            assertSame(422, $res->status, json_encode($change));
            assertSame([$field], $res->body['fields'], json_encode($change));
        }
        $missing = $ticket;
        unset($missing['payer_coach_id']);
        assertSame(['payer_coach_id'], $send($router, $token, 'POST', "/api/tournaments/$id/expenses", $missing)->body['fields'], 'Zahler ist Pflicht');
        $res = $send($router, $token, 'POST', "/api/tournaments/$id/expenses", ['amount_cents' => 10_000_000, 'foreign_note' => '120 CHF'] + $ticket);
        assertSame([201, '120 CHF'], [$res->status, $res->body['expense']['foreign_note']]);
        assertSame(1, (int) $env->pdo->query('SELECT COUNT(*) FROM tournament_expenses')->fetchColumn());
    },
    'inaktiver Kostenpunkt: bestehende Ausgabe änderbar, neu nicht' => function () use ($setup, $send, $ticket): void {
        $env = $setup();
        $id = $env->tournament;
        [$router, $token] = $env->as('trainer');
        $eid = $send($router, $token, 'POST', "/api/tournaments/$id/expenses", $ticket)->body['expense']['id'];
        $env->pdo->exec("UPDATE setting_lists SET active = 0 WHERE label = 'Reisekosten'");
        $res = $send($router, $token, 'PUT', "/api/tournaments/$id/expenses/$eid", ['description' => 'Bahn']);
        assertSame([200, 'Reisekosten', 'Bahn'], [$res->status, $res->body['expense']['cost_item'], $res->body['expense']['description']]);
        assertSame(200, $send($router, $token, 'PUT', "/api/tournaments/$id/expenses/$eid", ['cost_item' => 'Reisekosten'])->status, 'unverändert');
        assertSame(['error' => 'invalid', 'fields' => ['cost_item']], $send($router, $token, 'POST', "/api/tournaments/$id/expenses", $ticket)->body);
        assertSame(422, $send($router, $token, 'PUT', "/api/tournaments/$id/expenses/$eid", ['cost_item' => 'Champagner'])->status);
    },
    'kein Zugriff: 404 für Ausgaben eines fremden Turniers (Review Focus 1)' => function () use ($setup, $send, $ticket): void {
        $env = $setup();
        $id = $env->tournament;
        [$a, $tokenA] = $env->as('trainer');
        $eid = $send($a, $tokenA, 'POST', "/api/tournaments/$id/expenses", $ticket)->body['expense']['id'];
        [$b, $tokenB] = $env->as('trainer-kaderpflege');
        assertSame(404, $send($b, $tokenB, 'POST', "/api/tournaments/$id/expenses", ['payer_coach_id' => null] + $ticket)->status);
        assertSame(404, $send($b, $tokenB, 'PUT', "/api/tournaments/$id/expenses/$eid", ['description' => 'x'])->status);
        assertSame(404, $send($b, $tokenB, 'DELETE', "/api/tournaments/$id/expenses/$eid")->status);
        assertSame(404, $send($a, $tokenA, 'PUT', "/api/tournaments/$id/expenses/999", ['description' => 'x'])->status, 'unbekannte Ausgabe');
        [$p, $tokenP] = $env->as('pruefer');
        assertSame(403, $send($p, $tokenP, 'PUT', "/api/tournaments/$id/expenses/$eid", ['description' => 'x'])->status, 'sichtbar, nicht bearbeitbar');
        assertSame(false, $env->pdo->query('SELECT description FROM tournament_expenses')->fetchColumn() === 'x');
        assertSame(1, (int) $env->pdo->query('SELECT COUNT(*) FROM tournament_expenses')->fetchColumn());
    },
    'nicht schreibbare Felder ergeben 403; gesperrtes Turnier 403' => function () use ($setup, $send, $ticket): void {
        $env = $setup();
        $id = $env->tournament;
        [$router, $token] = $env->as('trainer');
        $res = $send($router, $token, 'POST', "/api/tournaments/$id/expenses", ['created_by' => 1, 'tournament_id' => 5] + $ticket);
        assertSame(['error' => 'forbidden', 'fields' => ['created_by', 'tournament_id']], $res->body);
        $eid = $send($router, $token, 'POST', "/api/tournaments/$id/expenses", $ticket)->body['expense']['id'];
        assertSame(['id'], $send($router, $token, 'PUT', "/api/tournaments/$id/expenses/$eid", ['id' => 3])->body['fields']);
        $env->pdo->exec("UPDATE tournaments SET status = 'review'");
        assertSame(403, $send($router, $token, 'POST', "/api/tournaments/$id/expenses", $ticket)->status);
        assertSame(403, $send($router, $token, 'DELETE', "/api/tournaments/$id/expenses/$eid")->status);
        [$admin, $tokenAdmin] = $env->as('admin');
        assertSame(403, $send($admin, $tokenAdmin, 'PUT', "/api/tournaments/$id/expenses/$eid", ['description' => 'x'])->status);
    },
    'Löschen des Turniers nimmt die Ausgaben mit' => function () use ($setup, $send, $ticket): void {
        $env = $setup();
        $id = $env->tournament;
        [$router, $token] = $env->as('trainer');
        assertSame(201, $send($router, $token, 'POST', "/api/tournaments/$id/expenses", $ticket)->status);
        assertSame(200, $send($router, $token, 'DELETE', '/api/tournaments/' . $id)->status);
        assertSame(0, (int) $env->pdo->query('SELECT COUNT(*) FROM tournament_expenses')->fetchColumn());
    },
];
