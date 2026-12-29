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
use App\Repo\TournamentRepo;
use App\Repo\UserRepo;

require_once __DIR__ . '/support/db.php';

/**
 * Wechsel zwischen „Planung“ und „In Abrechnung“ (Plan 2c, Task 2). Alle Namen erfunden.
 * Betreuer 11 „Training, Tina“ (Konto trainer), 12 „Doppelrolle, Theo“ (Konto trainer-kaderpflege).
 * Tina legt ein Turnier vom 27.02. bis 01.03.2026 an. ->now ist die Uhr (Unixzeit).
 */
$setup = static function (): object {
    $env = new class (migratedPdo()) {
        public int $now = 0;
        public int $id = 0;
        /** Läuft einmal, sobald die Turnieruhr gefragt wird, also nach dem Lesen des Turniers. */
        public ?Closure $onClock = null;
        public bool $quiet = false;
        /** @var array<string, array{0: Router, 1: string}> */
        private array $logins = [];

        public function __construct(public PDO $pdo)
        {
        }

        /** Stellt die Uhr auf eine Zeit in Berlin. */
        public function berlin(string $time): void
        {
            $this->now = (new DateTimeImmutable($time, new DateTimeZone('Europe/Berlin')))->getTimestamp();
        }

        private function clock(): int
        {
            [$hook, $this->onClock] = [$this->onClock, null];
            if ($hook !== null) {
                $hook();
            }
            return $this->now;
        }

        public function send(string $person, string $method, string $path, mixed $body = null): Response
        {
            $this->logins[$person] ??= $this->login($person);
            [$router, $token] = $this->logins[$person];
            return $router->dispatch(Request::fromParts($method, $path, [], ['Content-Type' => 'application/json', 'X-CSRF-Token' => $token],
                $body === null ? '' : json_encode($body)));
        }

        /** @return array{0: Router, 1: string} */
        private function login(string $person): array
        {
            // Eigene Uhr für die Sitzung, damit sie beim Vorstellen der Turnieruhr nicht abläuft.
            $sessionClock = static fn(): int => 1772000000;
            $store = [];
            $session = new Session($store, static function (): void {
            });
            $users = new UserRepo($this->pdo);
            $guard = new AuthGuard($session, $users, 3600, $sessionClock);
            $router = new Router($guard, function (string $line): void {
                if (!$this->quiet) {
                    fwrite(STDERR, $line . "\n");
                }
            });
            (new AuthController($session, $users, $guard, new TestAuthProvider(TestAuthProvider::defaultPersonas()),
                new Config(['env' => 'development', 'test_auth' => true]), $sessionClock))->routes($router);
            (new TournamentsController($this->pdo, Permissions::fromDb($this->pdo), $guard, $this->clock(...)))->routes($router);
            $res = $router->dispatch(Request::fromParts('POST', '/api/auth/test-login', [], ['Content-Type' => 'application/json'], json_encode(['person' => $person])));
            if ($res->status !== 200) {
                throw new RuntimeException('Anmeldung fehlgeschlagen: ' . $person);
            }
            return [$router, $res->body['csrf']];
        }

        public function status(): string
        {
            return (string) $this->pdo->query("SELECT status FROM tournaments WHERE id = $this->id")->fetchColumn();
        }

        /** @return list<array{0: ?int, 1: string}> Statuswechsel im Protokoll: [Person, Text] */
        public function statusLog(): array
        {
            return array_map(static fn(array $r): array => [$r['user_id'] === null ? null : (int) $r['user_id'], (string) $r['summary']],
                $this->pdo->query("SELECT user_id, summary FROM audit_log WHERE action = 'status' AND object_type = 'tournament'
                    AND object_id = $this->id ORDER BY id")->fetchAll(PDO::FETCH_ASSOC));
        }
    };
    $env->berlin('2026-02-20 12:00');
    foreach (['trainer' => [11, 'Training', 'Tina'], 'trainer-kaderpflege' => [12, 'Doppelrolle', 'Theo']] as $person => [$cid, $last, $first]) {
        $env->send($person, 'GET', '/api/tournaments');
        $env->pdo->exec("INSERT INTO coaches (id, last_name, first_name, user_id) SELECT $cid, '$last', '$first', id FROM users WHERE subject = 'test:$person'");
    }
    $res = $env->send('trainer', 'POST', '/api/tournaments', ['title' => 'Übungs-Cup', 'place' => 'Musterstadt',
        'start_date' => '2026-02-27', 'end_date' => '2026-03-01', 'base_fee_cents' => 15000]);
    assertSame(201, $res->status);
    $env->id = $res->body['id'];
    return $env;
};

/** Alle Schreibrouten eines Turniers: [Methode, Pfad nach der ID]. */
const FLOW_WRITES = [['PUT', ''], ['DELETE', ''], ['PUT', '/coaches'], ['PUT', '/coaches/11'], ['POST', '/participants'],
    ['PUT', '/participants/99'], ['DELETE', '/participants/99'], ['POST', '/expenses'], ['PUT', '/expenses/99'],
    ['DELETE', '/expenses/99'], ['POST', '/incomes'], ['PUT', '/incomes/99'], ['DELETE', '/incomes/99']];
const FLOW_FORWARD = [null, 'planning to accounting'];
const FLOW_BACK = [null, 'accounting to planning'];

return [
    'Wechsel: am Tag nach dem Enddatum in Abrechnung' => function () use ($setup): void {
        $env = $setup();
        $env->berlin('2026-03-01 23:59:59');
        assertSame('planning', $env->send('trainer', 'GET', '/api/tournaments')->body['tournaments'][0]['status']);
        assertSame('planning', $env->send('trainer', 'GET', "/api/tournaments/$env->id")->body['tournament']['status']);
        assertSame([], $env->statusLog());
        $env->berlin('2026-03-02 00:00:00');
        assertSame('2026-03-01 23:00', gmdate('Y-m-d H:i', $env->now), 'in UTC noch der Vortag');
        assertSame('accounting', $env->send('trainer', 'GET', '/api/tournaments')->body['tournaments'][0]['status']);
        assertSame('accounting', $env->status(), 'gespeichert');
        $body = $env->send('trainer', 'GET', "/api/tournaments/$env->id")->body;
        assertSame('accounting', $body['tournament']['status']);
        assertSame(['edit' => true, 'delete' => false, 'review' => false, 'reopen' => false, 'export' => false], $body['can']);
        $env->send('pruefer', 'GET', '/api/tournaments');
        assertSame([FLOW_FORWARD], $env->statusLog(), 'ein Eintrag, ohne Person');
    },
    'Wechsel: auch beim direkten Öffnen des Turniers' => function () use ($setup): void {
        $env = $setup();
        $env->berlin('2026-07-01 08:00');
        $body = $env->send('trainer', 'GET', "/api/tournaments/$env->id")->body;
        assertSame(['accounting', false], [$body['tournament']['status'], $body['can']['delete']]);
        assertSame([FLOW_FORWARD], $env->statusLog());
    },
    'Wechsel: läuft auch vor einer Änderung und bleibt trotz Ablehnung gespeichert' => function () use ($setup): void {
        $env = $setup();
        $env->berlin('2026-03-02 10:00');
        assertSame(403, $env->send('trainer', 'DELETE', "/api/tournaments/$env->id")->status);
        assertSame('accounting', $env->status());
        assertSame([FLOW_FORWARD], $env->statusLog());
        assertSame(422, $env->send('trainer', 'PUT', "/api/tournaments/$env->id", ['title' => ''])->status);
        assertSame(200, $env->send('trainer', 'PUT', "/api/tournaments/$env->id", ['title' => 'Neuer Name'])->status, 'bearbeitbar');
        assertSame([FLOW_FORWARD], $env->statusLog());
    },
    'Wechsel: jede Schreibroute stellt ihn fest' => function () use ($setup): void {
        $env = $setup();
        $env->berlin('2026-03-02 10:00');
        $base = "/api/tournaments/$env->id";
        foreach (FLOW_WRITES as [$method, $path]) {
            $env->pdo->exec("UPDATE tournaments SET status = 'planning'");
            $res = $env->send('trainer', $method, $base . $path, $method === 'DELETE' ? null : ['x' => 1]);
            assertTrue(in_array($res->status, [403, 404], true), "$method $path: $res->status");
            assertSame('accounting', $env->status(), "$method $path");
        }
    },
    'Enddatum berichtigt: zurück auf Planung, Bestätigungen entfallen, Löschen geht wieder' => function () use ($setup): void {
        $env = $setup();
        $env->berlin('2026-03-02 10:00');
        $env->send('trainer', 'GET', '/api/tournaments');
        $env->pdo->exec("UPDATE tournament_coaches SET confirmed_at = '2026-03-02 08:00:00', confirmation = 'submitted',
            confirmed_by = (SELECT id FROM users WHERE subject = 'test:trainer')");
        assertSame(200, $env->send('trainer', 'PUT', "/api/tournaments/$env->id", ['end_date' => '2026-03-02'])->status);
        assertSame('planning', $env->status(), 'schon nach dem Speichern');
        assertSame(['confirmation' => null, 'confirmed_at' => null, 'confirmed_by' => null],
            $env->pdo->query('SELECT confirmation, confirmed_at, confirmed_by FROM tournament_coaches')->fetch(PDO::FETCH_ASSOC));
        assertSame([FLOW_FORWARD, FLOW_BACK], $env->statusLog());
        assertSame(['deleted' => true], $env->send('trainer', 'DELETE', "/api/tournaments/$env->id")->body);
    },
    'Enddatum in die Vergangenheit gesetzt: sofort in Abrechnung' => function () use ($setup): void {
        $env = $setup();
        assertSame(200, $env->send('trainer', 'PUT', "/api/tournaments/$env->id", ['start_date' => '2026-02-01', 'end_date' => '2026-02-02'])->status);
        assertSame('accounting', $env->status());
    },
    'Zur Prüfung und Geprüft bleiben, auch mit späterem Enddatum' => function () use ($setup): void {
        $env = $setup();
        foreach (['review', 'checked'] as $status) {
            $env->pdo->exec("UPDATE tournaments SET status = '$status'");
            foreach (['2026-02-20 12:00', '2026-07-01 12:00'] as $time) {
                $env->berlin($time);
                assertSame($status, $env->send('trainer', 'GET', '/api/tournaments')->body['tournaments'][0]['status']);
                assertSame($status, $env->send('trainer', 'GET', "/api/tournaments/$env->id")->body['tournament']['status']);
            }
        }
        assertSame([], $env->statusLog());
    },
    'Unsichtbares Turnier: 404, kein Wechsel und kein Protokolleintrag' => function () use ($setup): void {
        $env = $setup();
        $env->berlin('2026-03-02 10:00');
        assertSame([], $env->send('trainer-kaderpflege', 'GET', '/api/tournaments')->body['tournaments']);
        assertSame(404, $env->send('trainer-kaderpflege', 'GET', "/api/tournaments/$env->id")->status);
        assertSame(404, $env->send('trainer-kaderpflege', 'DELETE', "/api/tournaments/$env->id")->status);
        assertSame('planning', $env->status());
        assertSame([], $env->statusLog());
    },
    'Zwei öffnen gleichzeitig: ein Wechsel, ein Protokolleintrag (Review Focus 2)' => function () use ($setup): void {
        $env = $setup();
        $repo = new TournamentRepo($env->pdo);
        $other = new TournamentRepo(testConnection());
        // Beide haben das Turnier noch in Planung gelesen, der erste speichert.
        assertSame(true, $repo->changeStatus($env->id, 'planning', 'accounting', '2026-03-01'));
        assertSame(false, $other->changeStatus($env->id, 'planning', 'accounting', '2026-03-01'), 'der zweite ändert nichts');
        assertSame('accounting', $env->status());
    },
    'Zwei öffnen gleichzeitig: Liste und Turnier melden den neuen Stand, ein Protokolleintrag (Review Focus 2)' => function () use ($setup): void {
        $env = $setup();
        $env->berlin('2026-03-02 10:00');
        $other = testConnection();
        foreach (['/api/tournaments', "/api/tournaments/$env->id"] as $path) {
            $env->pdo->exec("UPDATE tournaments SET status = 'planning', title = 'Übungs-Cup'");
            $env->pdo->exec("DELETE FROM audit_log WHERE action = 'status'");
            // Zwischen Lesen und Wechsel speichert eine zweite Person den Wechsel und ändert den Namen.
            $env->onClock = static function () use ($env, $other): void {
                assertSame(true, (new TournamentRepo($other))->changeStatus($env->id, 'planning', 'accounting', '2026-03-01'));
                (new App\Repo\AuditRepo($other))->log(null, 'status', 'tournament', $env->id, 'planning to accounting');
                $other->exec("UPDATE tournaments SET title = 'Neuer Name'");
            };
            $body = $env->send('trainer', 'GET', $path)->body;
            $t = $body['tournament'] ?? $body['tournaments'][0];
            assertSame(null, $env->onClock, 'die Uhr wurde gefragt');
            assertSame(['accounting', 'Neuer Name'], [$t['status'], $t['title']], $path);
            assertSame([FLOW_FORWARD], $env->statusLog(), $path);
        }
    },
    'Veraltetes Enddatum löst keinen Wechsel aus' => function () use ($setup): void {
        $env = $setup();
        $env->pdo->exec("UPDATE tournaments SET end_date = '2026-04-01'");
        assertSame(false, (new TournamentRepo($env->pdo))->changeStatus($env->id, 'planning', 'accounting', '2026-03-01'));
        assertSame('planning', $env->status());
    },
    'Jede Schreibroute wartet auf die Sperre des Turniers' => function () use ($setup): void {
        $env = $setup();
        $env->send('trainer', 'GET', '/api/tournaments');
        $other = testConnection();
        $env->pdo->exec('SET SESSION innodb_lock_wait_timeout = 1');
        $env->quiet = true;
        $other->beginTransaction();
        (new TournamentRepo($other))->lock($env->id);
        try {
            foreach (FLOW_WRITES as [$method, $path]) {
                // Ohne Sperre käme 403 oder 404 (unbekanntes Feld, fehlende Zeile).
                $res = $env->send('trainer', $method, "/api/tournaments/$env->id" . $path, $method === 'DELETE' ? null : ['x' => 1]);
                assertSame(500, $res->status, "$method $path");
                assertSame(false, $env->pdo->inTransaction(), "$method $path: zurückgerollt");
            }
            assertSame(200, $env->send('trainer', 'GET', "/api/tournaments/$env->id")->status, 'Lesen wartet nicht');
        } finally {
            $other->rollBack();
            $env->pdo->exec('SET SESSION innodb_lock_wait_timeout = DEFAULT');
        }
        assertSame(['deleted' => true], $env->send('trainer', 'DELETE', "/api/tournaments/$env->id")->body);
    },
    'Schreiben sperrt das Turnier: eine zweite Änderung wartet' => function () use ($setup): void {
        $env = $setup();
        $other = testConnection();
        $other->beginTransaction();
        assertSame($env->id, (new TournamentRepo($other))->lock($env->id)['id']);
        $env->pdo->exec('SET SESSION innodb_lock_wait_timeout = 1');
        try {
            $env->pdo->beginTransaction();
            assertThrows(fn() => (new TournamentRepo($env->pdo))->lock($env->id), PDOException::class);
        } finally {
            if ($env->pdo->inTransaction()) {
                $env->pdo->rollBack();
            }
            $other->rollBack();
            $env->pdo->exec('SET SESSION innodb_lock_wait_timeout = DEFAULT');
        }
        assertSame(null, (new TournamentRepo($env->pdo))->lock(9999));
    },
];
