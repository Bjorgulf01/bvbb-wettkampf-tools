<?php
declare(strict_types=1);

use App\Api\AuthController;
use App\Api\SettingsController;
use App\Auth\AuthGuard;
use App\Auth\Session;
use App\Auth\TestAuthProvider;
use App\Config;
use App\Http\Request;
use App\Http\Response;
use App\Http\Router;
use App\Migrator;
use App\Rbac\Permissions;
use App\Repo\SettingsRepo;
use App\Repo\UserRepo;

require_once __DIR__ . '/support/db.php';

/** Migrierte Datenbank; as(person) liefert [Router, CSRF-Token] für eine angemeldete Person. */
$setup = static function (): object {
    $pdo = testPdo();
    (new Migrator($pdo, __DIR__ . '/../migrations'))->migrate();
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
            (new SettingsController($this->pdo, Permissions::fromDb($this->pdo), $guard))->routes($router);
            $res = $router->dispatch(Request::fromParts('POST', '/api/auth/test-login', [], ['Content-Type' => 'application/json'], json_encode(['person' => $person])));
            if ($res->status !== 200) {
                throw new RuntimeException('Anmeldung fehlgeschlagen: ' . $person);
            }
            return [$router, $res->body['csrf']];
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

$labels = static fn(array $items): array => array_column($items, 'label');

return [
    'admin liest Sätze, Kostenpunkte und Konten' => function () use ($setup, $get, $labels): void {
        [$router] = $setup()->as('admin');
        $res = $get($router, '/api/settings/fees');
        assertSame(200, $res->status);
        assertSame(['sibling_pct' => 75, 'cancel_pct' => 50, 'guest_pct' => null], $res->body['fees']);
        assertSame(7, count($res->body['cost_items']));
        assertSame(14, count($res->body['accounts']));
        assertSame('Reisekosten', $res->body['cost_items'][0]['label']);
        assertSame(true, $res->body['cost_items'][0]['active']);
        assertTrue(is_int($res->body['cost_items'][0]['id']), 'id als Zahl');
        assertSame('Hon. Stg. Maßn. BER', $labels($res->body['accounts'])[13]);
    },
    'admin ändert Sätze, bestehende Turniere behalten ihre (Review Focus 4)' => function () use ($setup, $send, $get): void {
        $env = $setup();
        $env->pdo->exec("INSERT INTO tournaments (title, place, start_date, end_date, base_fee_cents, sibling_pct, cancel_pct)
            VALUES ('A-RLT', 'Friedrichsdorf', '2026-02-27', '2026-03-01', 15000, 75, 50)");
        [$router, $token] = $env->as('admin');
        $res = $send($router, $token, 'PUT', '/api/settings/fees', ['fees' => ['guest_pct' => 120, 'sibling_pct' => 80]]);
        assertSame(200, $res->status);
        assertSame(['sibling_pct' => 80, 'cancel_pct' => 50, 'guest_pct' => 120], $res->body['fees'], 'Antwort wie GET');
        assertSame(['sibling_pct' => 80, 'cancel_pct' => 50, 'guest_pct' => 120], $get($router, '/api/settings/fees')->body['fees']);
        assertSame(75, (int) $env->pdo->query('SELECT sibling_pct FROM tournaments')->fetchColumn(), 'Turnier unverändert');
        $log = $env->pdo->query("SELECT action, object_type, summary FROM audit_log WHERE action = 'settings_update'")->fetchAll(PDO::FETCH_ASSOC);
        assertSame([['action' => 'settings_update', 'object_type' => 'settings', 'summary' => 'fees: sibling_pct, guest_pct']], $log);
        $send($router, $token, 'PUT', '/api/settings/fees', ['fees' => ['guest_pct' => 120]]);
        assertSame(1, (int) $env->pdo->query("SELECT COUNT(*) FROM audit_log WHERE action = 'settings_update'")->fetchColumn(), 'ohne Änderung kein Eintrag');
        assertSame(200, $send($router, $token, 'PUT', '/api/settings/fees', ['fees' => ['guest_pct' => null]])->status, 'guest_pct leer erlaubt');
        assertSame(null, $get($router, '/api/settings/fees')->body['fees']['guest_pct']);
    },
    'Kostenpunkte: anhängen, umbenennen, ausblenden, nie löschen' => function () use ($setup, $send, $get, $labels): void {
        $env = $setup();
        [$router, $token] = $env->as('admin');
        $items = $get($router, '/api/settings/fees')->body['cost_items'];
        $body = array_map(fn($i) => ['id' => $i['id'], 'label' => $i['label'], 'active' => $i['active']], $items);
        $body[] = ['label' => ' Material '];
        $res = $send($router, $token, 'PUT', '/api/settings/fees', ['cost_items' => $body]);
        assertSame(200, $res->status);
        $last = $res->body['cost_items'][count($res->body['cost_items']) - 1];
        assertSame('Material', $last['label'], 'angehängt, Rand entfernt');
        $material = $last['id'];

        $res = $send($router, $token, 'PUT', '/api/settings/fees', ['cost_items' => [['id' => $material, 'label' => 'Material und Druck', 'active' => false]]]);
        assertSame(200, $res->status);
        $all = $labels($res->body['cost_items']);
        assertSame(8, count($all), 'nichts gelöscht');
        assertTrue(in_array('Material und Druck', $all, true));
        $active = $labels((new SettingsRepo($env->pdo))->list('cost_item', true));
        assertTrue(!in_array('Material und Druck', $active, true), 'inaktiv ausgeblendet');
        assertSame(7, count($active));
        assertSame(1, (int) $env->pdo->query("SELECT COUNT(*) FROM setting_lists WHERE label = 'Material und Druck' AND active = 0")->fetchColumn());
        $log = $env->pdo->query("SELECT summary FROM audit_log WHERE action = 'settings_update' ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
        assertSame(2, count($log));
        foreach ($log as $s) {
            assertTrue(!str_contains($s, 'Material'), 'Protokoll ohne Werte: ' . $s);
            assertTrue(str_starts_with($s, 'cost_items'), $s);
        }
    },
    'Reihenfolge im Body ergibt die Position' => function () use ($setup, $send, $get, $labels): void {
        $env = $setup();
        [$router, $token] = $env->as('admin');
        $accounts = $get($router, '/api/settings/fees')->body['accounts'];
        $reversed = array_reverse(array_map(fn($a) => ['id' => $a['id']], $accounts));
        $res = $send($router, $token, 'PUT', '/api/settings/fees', ['accounts' => $reversed]);
        assertSame(200, $res->status);
        assertSame(array_reverse($labels($accounts)), $labels($res->body['accounts']));
    },
    'doppeltes Label ergibt 422 mit Pfad, nichts gespeichert' => function () use ($setup, $send): void {
        $env = $setup();
        [$router, $token] = $env->as('admin');
        $res = $send($router, $token, 'PUT', '/api/settings/fees', ['cost_items' => [['label' => 'Material'], ['label' => 'Bälle'], ['label' => 'material']]]);
        assertSame(422, $res->status);
        assertSame(['error' => 'invalid', 'fields' => ['cost_items.0.label', 'cost_items.1.label', 'cost_items.2.label'], 'reason' => 'duplicate'], $res->body,
            'Material und material untereinander, Bälle mit dem vorhandenen Eintrag');
        assertSame(7, (int) $env->pdo->query("SELECT COUNT(*) FROM setting_lists WHERE kind = 'cost_item'")->fetchColumn());
        $res = $send($router, $token, 'PUT', '/api/settings/fees', ['accounts' => [['label' => 'Reisekosten']]]);
        assertSame(200, $res->status, 'gleiches Label in der anderen Liste erlaubt');
    },
    'ungültige Werte ergeben 422 und speichern nichts' => function () use ($setup, $send, $get): void {
        $env = $setup();
        [$router, $token] = $env->as('admin');
        foreach ([1001, -1, '75', 75.5, null, true] as $bad) {
            $res = $send($router, $token, 'PUT', '/api/settings/fees', ['fees' => ['sibling_pct' => $bad, 'cancel_pct' => 40]]);
            assertSame(422, $res->status, json_encode($bad));
            assertSame(['fees.sibling_pct'], $res->body['fields'], json_encode($bad));
        }
        assertSame(50, $get($router, '/api/settings/fees')->body['fees']['cancel_pct'], 'nichts gespeichert');
        foreach ([['label' => ''], ['label' => str_repeat('x', 101)], ['label' => "a\tb"], ['label' => 5], ['id' => 999999], ['label' => 'x', 'active' => 'ja'], []] as $i => $bad) {
            $res = $send($router, $token, 'PUT', '/api/settings/fees', ['cost_items' => [$bad]]);
            assertSame(422, $res->status, json_encode($bad));
        }
        $accountId = $get($router, '/api/settings/fees')->body['accounts'][0]['id'];
        $res = $send($router, $token, 'PUT', '/api/settings/fees', ['cost_items' => [['id' => $accountId, 'label' => 'x']]]);
        assertSame(422, $res->status, 'id aus der anderen Liste');
        assertSame(['cost_items.0.id'], $res->body['fields']);
        assertSame(422, $send($router, $token, 'PUT', '/api/settings/fees', ['cost_items' => 'Bälle'])->status);
        assertSame(422, $send($router, $token, 'PUT', '/api/settings/fees', [])->status, 'leerer Body');
    },
    'unbekannte Schlüssel ergeben 403' => function () use ($setup, $send): void {
        $env = $setup();
        [$router, $token] = $env->as('admin');
        $res = $send($router, $token, 'PUT', '/api/settings/fees', ['fees' => ['id' => 2, 'sibling_pct' => 80]]);
        assertSame(403, $res->status);
        assertSame(['fees.id'], $res->body['fields']);
        $res = $send($router, $token, 'PUT', '/api/settings/fees', ['vat_pct' => 19]);
        assertSame(403, $res->status);
        assertSame(['vat_pct'], $res->body['fields']);
        $res = $send($router, $token, 'PUT', '/api/settings/fees', ['cost_items' => [['label' => 'x', 'position' => 1]]]);
        assertSame(403, $res->status);
        assertSame(['cost_items.0.position'], $res->body['fields']);
        assertSame(75, (int) $env->pdo->query('SELECT sibling_pct FROM fee_settings')->fetchColumn());
    },
    'nur admin: kaderpflege, trainer und pruefer bekommen 403' => function () use ($setup, $send, $get): void {
        $env = $setup();
        foreach (['kaderpflege', 'trainer', 'pruefer', 'basis'] as $person) {
            [$router, $token] = $env->as($person);
            assertSame(403, $get($router, '/api/settings/fees')->status, $person . ' GET');
            assertSame(403, $send($router, $token, 'PUT', '/api/settings/fees', ['fees' => ['sibling_pct' => 80]])->status, $person . ' PUT');
        }
        assertSame(75, (int) $env->pdo->query('SELECT sibling_pct FROM fee_settings')->fetchColumn());
    },
];
