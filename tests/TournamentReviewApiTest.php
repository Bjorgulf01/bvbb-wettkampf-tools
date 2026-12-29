<?php
declare(strict_types=1);

use App\Api\AuthController;
use App\Api\TournamentExportController;
use App\Api\TournamentReviewController;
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

/** Verbindung, die Abfragen mitschreibt und vor dem Sperren eines Turniers $onLock einmal ausführt. */
final class RecordingPdo extends PDO
{
    /** @var list<string> */
    public array $log = [];
    public ?Closure $onLock = null;

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $this->log[] = $query;
        if (str_contains($query, 'FOR UPDATE') && $this->onLock !== null) {
            [$hook, $this->onLock] = [$this->onLock, null];
            $hook();
        }
        return parent::prepare($query, $options);
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$args): PDOStatement|false
    {
        $this->log[] = $query;
        return $fetchMode === null ? parent::query($query) : parent::query($query, $fetchMode, ...$args);
    }

    public function exec(string $statement): int|false
    {
        $this->log[] = $statement;
        return parent::exec($statement);
    }

    public function beginTransaction(): bool
    {
        $this->log[] = 'BEGIN';
        return parent::beginTransaction();
    }
}

/**
 * Bestätigen, einfrieren, prüfen, zurückgeben, wieder öffnen (Plan 2c, Task 3; Entwurf 8.8, 8.9 und 8.15). Alle Namen erfunden.
 * Betreuer 11 „Training, Tina“ (trainer) und 12 „Doppelrolle, Theo“ (trainer-kaderpflege); 13 „Leitung, Lena“ (trainer-leitung),
 * 14 „Ohnekonto, Olaf“ und 15 „Prüfer, Paul“ (pruefer) sind nur in der Betreuerliste.
 * Athleten: 1 Ärmel (BER), 2 Brandt (BRA), 3 Clausen (BER, abgesagt), 4 Dorn (Gast ohne Verein der Liste).
 * Turnier vom 27.02. bis 01.03.2026, die Uhr steht auf dem 10.03.2026, 12 Uhr in Berlin.
 */
$setup = static function (): object {
    $env = new class (migratedPdo()) {
        public int $now = 1773140400;
        public int $id = 0;
        public string $base = '';
        public bool $quiet = false;
        /** @var array<string, array{0: Router, 1: string}> */
        private array $logins = [];

        public function __construct(public PDO $pdo)
        {
        }

        public function send(string $person, string $method, string $path = '', mixed $body = null): Response
        {
            $this->logins[$person] ??= $this->login($person);
            [$router, $token] = $this->logins[$person];
            return $router->dispatch(Request::fromParts($method, str_starts_with($path, '/api') ? $path : $this->base . $path, [],
                ['Content-Type' => 'application/json', 'X-CSRF-Token' => $token],
                $body === null ? '' : json_encode($body === [] ? new stdClass() : $body)));
        }

        /** @return array{0: Router, 1: string} */
        private function login(string $person): array
        {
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
            $permissions = Permissions::fromDb($this->pdo);
            (new TournamentsController($this->pdo, $permissions, $guard, fn(): int => $this->now))->routes($router);
            (new TournamentReviewController($this->pdo, $permissions, $guard, fn(): int => $this->now))->routes($router);
            (new TournamentExportController($this->pdo, $permissions, $guard, fn(): int => $this->now))->routes($router);
            $res = $router->dispatch(Request::fromParts('POST', '/api/auth/test-login', [], ['Content-Type' => 'application/json'], json_encode(['person' => $person])));
            if ($res->status !== 200) {
                throw new RuntimeException('Anmeldung fehlgeschlagen: ' . $person);
            }
            return [$router, $res->body['csrf']];
        }

        /** Alle weiteren Anfragen laufen über eine mitschreibende Verbindung. */
        public function record(): RecordingPdo
        {
            $pdo = new RecordingPdo((string) getenv('TEST_DB_DSN'), (string) getenv('TEST_DB_USER'), (string) getenv('TEST_DB_PASS'),
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false]);
            $pdo->exec('SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci');
            $pdo->exec("SET SESSION time_zone = '+00:00'");
            [$this->pdo, $this->logins] = [$pdo, []];
            return $pdo;
        }

        public function confirm(string $person, int $coach, ?string $value): Response
        {
            return $this->send($person, 'PUT', "/coaches/$coach/confirmation", ['confirmation' => $value]);
        }

        /** Beide bestätigen: Tina reicht ein, Theo nichts. */
        public function toReview(): void
        {
            assertSame(200, $this->confirm('trainer', 11, 'submitted')->status);
            $res = $this->confirm('trainer', 12, 'none');
            assertSame([200, 'review'], [$res->status, $res->body['status'] ?? null], json_encode($res->body));
        }

        public function toChecked(): void
        {
            $this->toReview();
            assertSame(['status' => 'checked'], $this->send('pruefer', 'POST', '/check', [])->body);
        }

        public function expense(string $person, ?int $payer, int $cents = 1000): Response
        {
            return $this->send($person, 'POST', '/expenses', ['cost_item' => 'Reisekosten', 'description' => 'Zug', 'amount_cents' => $cents, 'payer_coach_id' => $payer]);
        }

        public function status(): string
        {
            return (string) $this->pdo->query("SELECT status FROM tournaments WHERE id = $this->id")->fetchColumn();
        }

        /** @return array<int, ?string> Bestätigung je Betreuer */
        public function confirmations(): array
        {
            return $this->pdo->query("SELECT coach_id, confirmation FROM tournament_coaches WHERE tournament_id = $this->id ORDER BY coach_id")->fetchAll(PDO::FETCH_KEY_PAIR);
        }

        public function reset(): void
        {
            $this->pdo->exec("UPDATE tournaments SET status = 'accounting'");
            $this->pdo->exec('UPDATE tournament_coaches SET confirmation = NULL, confirmed_at = NULL, confirmed_by = NULL, frozen_name = NULL');
        }
    };
    $pdo = $env->pdo;
    $pdo->exec("INSERT INTO clubs (id, member_no, name, short, state) VALUES (1, '08-0001', 'SV Übungsheim', 'SVÜ', 'BER'), (2, '08-0002', 'BC Musterstadt', 'BCM', 'BRA')");
    $pdo->exec("INSERT INTO players (id, last_name, first_name, club_id, club_name, gender, birth_year, roster_status, nuliga_id) VALUES
        (1, 'Ärmel', 'Ada', 1, 'SV Übungsheim', 'w', 2013, 'LK', '08-000001'), (2, 'Brandt', 'Ben', 2, 'BC Musterstadt', 'm', 2014, 'SK', NULL),
        (3, 'Clausen', 'Cleo', 1, 'SV Übungsheim', 'w', 2015, NULL, NULL), (4, 'Dorn', 'Dana', NULL, 'TV Anderswo', 'w', 2012, NULL, NULL)");
    foreach (['trainer' => [11, 'Training', 'Tina'], 'trainer-kaderpflege' => [12, 'Doppelrolle', 'Theo'],
        'trainer-leitung' => [13, 'Leitung', 'Lena'], 'pruefer' => [15, 'Prüfer', 'Paul']] as $person => [$cid, $last, $first]) {
        $env->send($person, 'GET', '/api/tournaments');
        $pdo->exec("INSERT INTO coaches (id, last_name, first_name, user_id) SELECT $cid, '$last', '$first', id FROM users WHERE subject = 'test:$person'");
    }
    $pdo->exec("INSERT INTO coaches (id, last_name, first_name) VALUES (14, 'Ohnekonto', 'Olaf')");
    $res = $env->send('trainer', 'POST', '/api/tournaments', ['title' => 'Übungs-Cup', 'place' => 'Musterstadt',
        'start_date' => '2026-02-27', 'end_date' => '2026-03-01', 'base_fee_cents' => 10000]);
    assertSame(201, $res->status);
    $env->id = $res->body['id'];
    $env->base = "/api/tournaments/$env->id";
    assertSame(200, $env->send('trainer', 'PUT', '/coaches', ['coach_ids' => [11, 12]])->status);
    foreach ([[1, []], [2, []], [3, ['fee_case' => 'cancel']], [4, ['fee_case' => 'guest', 'fee_override_cents' => 5000, 'fee_reason' => 'Gast']]] as [$p, $extra]) {
        assertSame(201, $env->send('trainer', 'POST', '/participants', ['player_id' => $p] + $extra)->status);
    }
    assertSame('accounting', $env->status());
    return $env;
};

/** Ansicht ohne das, was sich mit dem Status ändern darf. */
$content = static function (object $env, string $person = 'pruefer'): array {
    $b = $env->send($person, 'GET')->body;
    return [
        'participants' => $b['tournament']['participants'],
        'coaches' => array_map(static fn(array $c): array => [$c['coach_id'], $c['last_name'], $c['first_name']], $b['tournament']['coaches']),
        'payers' => array_column($b['tournament']['expenses'], 'payer_name', 'id'),
        'settlement' => $b['settlement'],
        'warnings' => $b['warnings'],
    ];
};

/** Alle Stammdaten hinter dem Turnier ändern. */
$changeMasterData = static function (PDO $pdo): void {
    $pdo->exec("UPDATE players SET last_name = 'Zander', first_name = 'Zoé', club_id = 2, gender = 'm', birth_year = 2005, roster_status = 'NK1', nuliga_id = '08-999999' WHERE id = 1");
    $pdo->exec("UPDATE players SET club_id = NULL, club_name = 'Ausgetreten e.V.' WHERE id = 2");
    $pdo->exec("UPDATE clubs SET name = 'Umbenannt e.V.', short = 'UMB', state = 'BRA' WHERE id = 1");
    $pdo->exec("UPDATE coaches SET last_name = 'Neuername' WHERE id IN (11, 12, 14)");
};

return [
    'Bestätigen: Tabelle der Rechte' => function () use ($setup): void {
        $env = $setup();
        // [Person, Betreuer, vorher, neu, Status, Fehler]
        $cases = [
            ['trainer', 11, null, 'submitted', 200, null], ['trainer', 11, null, 'none', 200, null], ['trainer', 11, 'submitted', null, 200, null],
            ['trainer', 11, 'none', null, 200, null], ['trainer', 11, 'none', 'submitted', 200, null],
            ['trainer', 12, null, 'none', 200, null], ['trainer', 12, null, 'submitted', 403, 'forbidden'],
            ['trainer', 12, 'submitted', null, 403, 'forbidden'], ['trainer', 12, 'submitted', 'none', 403, 'forbidden'], ['trainer', 12, 'none', null, 200, null],
            ['trainer', 12, 'none', 'submitted', 403, 'forbidden'],
        ];
        foreach (['pruefer', 'admin'] as $person) {
            foreach ([11, 12] as $coach) {
                foreach ([[null, 'submitted'], [null, 'none'], ['submitted', null], ['none', null], ['submitted', 'none'], ['none', 'submitted']] as [$before, $after]) {
                    $cases[] = [$person, $coach, $before, $after, 200, null];
                }
            }
        }
        foreach (['trainer-leitung', 'kaderpflege'] as $person) {
            $cases[] = [$person, 11, null, 'none', 404, 'not_found'];
        }
        foreach ($cases as [$person, $coach, $before, $after, $status, $error]) {
            $label = "$person $coach " . json_encode([$before, $after]);
            $env->reset();
            $env->pdo->exec('UPDATE tournament_coaches SET confirmation = ' . $env->pdo->quote((string) $before) . " WHERE '$before' <> '' AND coach_id = $coach");
            // can_confirm sagt dasselbe wie die Schnittstelle.
            if ($status !== 404 && ($before === null || $after === null)) {
                $can = array_column($env->send($person, 'GET')->body['tournament']['coaches'], 'can_confirm', 'coach_id')[$coach];
                assertSame($status === 200, in_array($after ?? 'undo', $can, true), "$label can_confirm");
            }
            $res = $env->confirm($person, $coach, $after);
            assertSame([$status, $error], [$res->status, $res->body['error'] ?? null], $label);
            assertSame($status === 200 ? $after : $before, $env->confirmations()[$coach], $label);
        }
        foreach (['planning' => '2026-02-20', 'review' => null, 'checked' => null] as $state => $day) {
            $env->reset();
            $env->pdo->exec("UPDATE tournaments SET status = '$state'");
            $now = $env->now;
            $env->now = $day === null ? $now : strtotime($day);
            foreach (['trainer', 'pruefer'] as $person) {
                assertSame([409, 'wrong_status'], [($res = $env->confirm($person, 11, 'submitted'))->status, $res->body['error']], "$state $person");
                assertSame([[], []], array_column($env->send($person, 'GET')->body['tournament']['coaches'], 'can_confirm'), $state);
            }
            $env->now = $now;
        }
    },
    'Bestätigen: Antwort, Zeitpunkt, Person und ungültige Werte' => function () use ($setup): void {
        $env = $setup();
        $res = $env->confirm('trainer', 12, 'none');
        assertSame(['status' => 'accounting', 'coach' => ['coach_id' => 12, 'last_name' => 'Doppelrolle', 'first_name' => 'Theo', 'active' => true, 'is_me' => false,
            'advance_cents' => 0, 'confirmed_at' => '2026-03-10T11:00:00Z', 'confirmation' => 'none', 'confirmed_by_name' => 'Tina Training', 'can_confirm' => ['undo']]], $res->body);
        $res = $env->confirm('trainer-kaderpflege', 12, null);
        assertSame([null, null, null, ['submitted', 'none']], [$res->body['coach']['confirmation'], $res->body['coach']['confirmed_at'],
            $res->body['coach']['confirmed_by_name'], $res->body['coach']['can_confirm']]);
        foreach ([['confirmation' => 'ja'], ['confirmation' => true], ['confirmation' => 1]] as $body) {
            assertSame(422, $env->send('trainer', 'PUT', '/coaches/11/confirmation', $body)->status);
        }
        assertSame(422, $env->send('trainer', 'PUT', '/coaches/11/confirmation', [])->status);
        $res = $env->send('trainer', 'PUT', '/coaches/11/confirmation', ['confirmation' => 'none', 'confirmed_by' => 1]);
        assertSame([403, ['confirmed_by']], [$res->status, $res->body['fields']]);
        assertSame(404, $env->confirm('admin', 13, 'none')->status, 'kein Betreuer des Turniers');
    },
    'Bestätigen: der letzte löst Zur Prüfung aus' => function () use ($setup): void {
        $env = $setup();
        $env->toReview();
        assertSame('review', $env->status());
        $log = $env->pdo->query("SELECT user_id, summary FROM audit_log WHERE action = 'status' ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
        assertSame(['user_id' => null, 'summary' => 'accounting to review'], $log);
        assertSame('review', $env->send('trainer', 'GET', '/api/tournaments')->body['tournaments'][0]['status']);
    },
    'Bestätigen: alle none reicht nicht' => function () use ($setup): void {
        $env = $setup();
        assertSame([], $env->send('trainer', 'GET')->body['blockers'], 'noch nicht alle bestätigt');
        $env->confirm('trainer', 11, 'none');
        assertSame('accounting', $env->confirm('trainer', 12, 'none')->body['status']);
        assertSame(['no_submission'], $env->send('trainer', 'GET')->body['blockers']);
    },
    'none mit Auslagen oder Vorschuss: 409 has_expenses' => function () use ($setup): void {
        $env = $setup();
        $env->pdo->exec('UPDATE tournament_coaches SET advance_cents = 500 WHERE coach_id = 12');
        $refused = static function (string $person, int $coach, string $label) use ($env): void {
            $res = $env->confirm($person, $coach, 'none');
            assertSame([409, 'has_expenses'], [$res->status, $res->body['error']], $label);
            assertSame(['submitted'], array_column($env->send('admin', 'GET')->body['tournament']['coaches'], 'can_confirm', 'coach_id')[$coach], $label);
        };
        $refused('admin', 12, 'Vorschuss');
        $env->pdo->exec('UPDATE tournament_coaches SET advance_cents = 0');
        $id = $env->expense('admin', 12)->body['expense']['id'];
        $refused('trainer-kaderpflege', 12, 'Zahler');
        $env->send('admin', 'DELETE', "/expenses/$id");
        $env->expense('trainer', null);
        $refused('trainer', 11, 'Kreditkarte, vom eigenen Konto angelegt');
        assertSame(200, $env->confirm('trainer', 12, 'none')->status, 'ohne Auslagen');
    },
    'Bestätigen: fehlendes Bundesland, keine Athleten, kein Betreuer' => function () use ($setup): void {
        $env = $setup();
        $env->pdo->exec('UPDATE clubs SET state = NULL WHERE id = 1');
        $env->confirm('trainer', 11, 'submitted');
        assertSame('accounting', $env->confirm('trainer', 12, 'none')->body['status']);
        assertSame(['no_state'], $env->send('trainer', 'GET')->body['blockers']);
        $env->pdo->exec("UPDATE clubs SET state = 'BER' WHERE id = 1");
        assertSame('review', $env->send('trainer', 'GET', '/api/tournaments')->body['tournaments'][0]['status'], 'nächster Zugriff');
        $env = $setup();
        $env->pdo->exec('DELETE FROM tournament_participants');
        $env->confirm('trainer', 11, 'submitted');
        assertSame('accounting', $env->confirm('trainer', 12, 'none')->body['status']);
        assertSame(['no_athletes'], $env->send('trainer', 'GET')->body['blockers']);
        assertSame(200, $env->send('admin', 'PUT', '/coaches', ['coach_ids' => []])->status);
        assertSame(['no_coach', 'no_athletes'], $env->send('admin', 'GET')->body['blockers']);
    },
    'Ausgefallenes Turnier: nur Absagen gehen zur Prüfung' => function () use ($setup): void {
        $env = $setup();
        $env->pdo->exec("UPDATE tournament_participants SET fee_case = 'cancel'");
        $env->toReview();
        assertSame(['bvbb', null], [($s = $env->send('trainer', 'GET')->body['settlement'])['mode'], $s['split']]);
    },
    'Bestätigt: eigene Ausgaben und Vorschuss gesperrt' => function () use ($setup): void {
        $env = $setup();
        $eid = $env->expense('trainer', 11)->body['expense']['id'];
        $env->confirm('trainer', 11, 'submitted');
        $writes = static fn(): array => [
            $env->expense('trainer', 11), $env->expense('trainer', null),
            $env->send('trainer', 'PUT', "/expenses/$eid", ['amount_cents' => 2000]),
            $env->send('trainer', 'PUT', '/coaches/11', ['advance_cents' => 700]),
            $env->send('trainer', 'DELETE', "/expenses/$eid"),
        ];
        foreach ($writes() as $i => $res) {
            assertSame([409, 'confirmed'], [$res->status, $res->body['error'] ?? null], (string) $i);
        }
        assertSame([false], array_column($env->send('trainer', 'GET')->body['tournament']['expenses'], 'can_edit'));
        assertSame([true], array_column($env->send('admin', 'GET')->body['tournament']['expenses'], 'can_edit'));
        assertSame(1000, (int) $env->pdo->query('SELECT SUM(amount_cents) FROM tournament_expenses')->fetchColumn());
        assertSame(201, $env->expense('trainer-kaderpflege', 12)->status, 'der andere darf noch');
        assertSame(200, $env->confirm('trainer', 11, null)->status);
        assertSame([201, 201, 200, 200, 200], array_map(static fn(Response $r): int => $r->status, $writes()));
    },
    'Administrator ändert Ausgabe eines Bestätigten' => function () use ($setup): void {
        $env = $setup();
        $own = $env->expense('trainer', 11)->body['expense']['id'];
        $card = $env->expense('trainer', null)->body['expense']['id'];
        $steps = [
            'neu' => fn() => $env->expense('admin', 11),
            'geändert' => fn() => $env->send('admin', 'PUT', "/expenses/$own", ['amount_cents' => 1100]),
            'Vorschuss' => fn() => $env->send('admin', 'PUT', '/coaches/11', ['advance_cents' => 300]),
            'Kreditkarte, von ihr angelegt' => fn() => $env->send('admin', 'PUT', "/expenses/$card", ['amount_cents' => 1200]),
            'gelöscht' => fn() => $env->send('admin', 'DELETE', "/expenses/$own"),
        ];
        $env->pdo->exec('INSERT INTO tournament_coaches (tournament_id, coach_id) VALUES (' . $env->id . ', 14)'); // offen, hält in Abrechnung
        $env->confirm('trainer', 12, 'none');
        foreach ($steps as $label => $step) {
            assertSame(200, $env->confirm('trainer', 11, 'submitted')->status, $label);
            assertTrue(in_array($step()->status, [200, 201], true), $label);
            assertSame([11 => null, 12 => 'none', 14 => null], $env->confirmations(), $label);
        }
        $env->confirm('trainer', 11, 'submitted');
        $env->send('admin', 'PUT', "/expenses/$card", ['amount_cents' => 1200]);
        $env->send('admin', 'PUT', '/coaches/11', ['advance_cents' => 300]);
        assertSame('submitted', $env->confirmations()[11], 'gespeichert ohne Änderung');
        $env->send('admin', 'PUT', "/expenses/$card", ['payer_coach_id' => 12]);
        assertSame([11 => null, 12 => null, 14 => null], $env->confirmations(), 'neuer Zahler auch');
    },
    'Letzter Unbestätigter wird entfernt (Review Focus 4)' => function () use ($setup): void {
        $env = $setup();
        $env->send('trainer', 'PUT', '/coaches', ['coach_ids' => [11, 12, 14]]);
        $eid = $env->expense('admin', 14)->body['expense']['id'];
        $env->confirm('trainer', 11, 'submitted');
        assertSame('accounting', $env->confirm('trainer', 12, 'none')->body['status']);
        assertSame(200, $env->send('trainer', 'PUT', '/coaches', ['coach_ids' => [11, 12]])->status);
        assertSame('review', $env->status());
        $env->pdo->exec("UPDATE coaches SET last_name = 'Neuername' WHERE id = 14");
        $b = $env->send('pruefer', 'GET')->body;
        assertSame([$eid => 'Ohnekonto, Olaf'], array_column($b['tournament']['expenses'], 'payer_name', 'id'));
        assertSame('Ohnekonto, Olaf', array_column($b['settlement']['reimbursements'], 'name', 'coach_id')[14]);
    },
    'Betreuer entfernen umgeht die Bestätigung nicht' => function () use ($setup): void {
        $env = $setup();
        $env->confirm('trainer-kaderpflege', 12, 'submitted');
        $res = $env->send('trainer', 'PUT', '/coaches', ['coach_ids' => [11]]);
        assertSame([409, 'confirmed', [12]], [$res->status, $res->body['error'] ?? null, $res->body['coach_ids'] ?? null]);
        assertSame([11 => null, 12 => 'submitted'], $env->confirmations());
        $log = static fn(): array => $env->pdo->query("SELECT summary FROM audit_log WHERE action = 'unconfirm' ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
        assertSame(200, $env->send('admin', 'PUT', '/coaches', ['coach_ids' => [11]])->status, 'Administrator darf jede zurücknehmen');
        assertSame(['coach: 12'], $log());
        $env->send('trainer', 'PUT', '/coaches', ['coach_ids' => [11, 14]]);
        $env->confirm('trainer', 14, 'none');
        assertSame(200, $env->send('trainer', 'PUT', '/coaches', ['coach_ids' => [11]])->status, '„reicht nichts ein“ darf jeder zurücknehmen');
        assertSame(['coach: 12', 'coach: 14'], $log());
    },
    'Passiver Betreuer: sieht nichts, andere halten für ihn fest' => function () use ($setup): void {
        $env = $setup();
        $env->pdo->exec('UPDATE coaches SET active = 0 WHERE id = 12');
        assertSame(404, $env->confirm('trainer-kaderpflege', 12, 'submitted')->status);
        $env->toReview();
    },
    'Prüfer und Trainer zugleich: eigene Ausgaben nach dem Bestätigen gesperrt' => function () use ($setup): void {
        $env = $setup();
        $env->pdo->exec("INSERT INTO user_roles (user_id, role_id) SELECT u.id, r.id FROM users u JOIN roles r ON r.role_key = 'coach' WHERE u.subject = 'test:pruefer'");
        $env->send('trainer', 'PUT', '/coaches', ['coach_ids' => [11, 15]]);
        assertSame(201, $env->expense('pruefer', 15)->status);
        assertSame(200, $env->confirm('pruefer', 15, 'submitted')->status);
        assertSame([409, 'confirmed'], [($res = $env->expense('pruefer', 15))->status, $res->body['error']]);
    },
    'Verein ohne Bundesland: Warnung nur, solange nicht eingefroren' => function () use ($setup): void {
        $env = $setup();
        $env->pdo->exec("INSERT INTO clubs (id, name) VALUES (3, 'Neuer Verein')");
        $env->pdo->exec('UPDATE players SET club_id = 3 WHERE id = 4');
        $codes = static fn(): array => array_column($env->send('trainer', 'GET')->body['warnings'], 'code');
        assertSame(['club_without_state'], $codes());
        $env->toReview();
        assertSame([], $codes());
    },
    'Jede Schreibroute sperrt vor jeder anderen Abfrage (Review Focus 1)' => function () use ($setup): void {
        // Ein früheres SELECT legte den Lesestand vor dem Warten auf die Sperre fest: Eine Ausgabe käme nach dem Einfrieren durch.
        $env = $setup();
        $pdo = $env->record();
        foreach (['trainer', 'pruefer'] as $person) {
            foreach ([['PUT', ''], ['DELETE', ''], ['PUT', '/coaches'], ['PUT', '/coaches/11'], ['PUT', '/coaches/11/confirmation'], ['POST', '/check'], ['POST', '/return'],
                ['POST', '/reopen'], ['POST', '/participants'], ['PUT', '/participants/99'], ['DELETE', '/participants/99'], ['POST', '/expenses'], ['PUT', '/expenses/99'],
                ['DELETE', '/expenses/99'], ['POST', '/incomes'], ['PUT', '/incomes/99'], ['DELETE', '/incomes/99'],
                ['POST', '/exports']] as [$method, $path]) {
                $env->send($person, 'GET');
                $pdo->log = [];
                $env->send($person, $method, $path, $method === 'DELETE' ? null : ['x' => 1]);
                $begin = array_search('BEGIN', $pdo->log, true);
                assertSame('SELECT id FROM tournaments WHERE id = ? FOR UPDATE', $begin === false ? null : $pdo->log[$begin + 1], "$method $path");
            }
        }
    },
    'Beim Öffnen fällig, aber gerade zurückgenommen: nichts friert ein (Review Focus 1)' => function () use ($setup): void {
        $env = $setup();
        $other = testConnection();
        $env->pdo->exec("UPDATE tournament_coaches SET confirmation = 'submitted', confirmed_at = '2026-03-10 08:00:00'"); // vollständig, aber noch nicht gewechselt
        $pdo = $env->record();
        foreach (['', '/api/tournaments'] as $path) {
            $other->exec("UPDATE tournament_coaches SET confirmation = 'submitted'");
            $pdo->onLock = static fn() => $other->exec('UPDATE tournament_coaches SET confirmation = NULL WHERE coach_id = 12');
            assertSame(200, $env->send('trainer', 'GET', $path)->status);
            assertSame([null, 'accounting'], [$pdo->onLock, $env->status()], "GET $path");
        }
        assertSame([0, 0], [(int) $other->query('SELECT COUNT(*) FROM tournament_participants WHERE frozen_last_name IS NOT NULL')->fetchColumn(),
            (int) $other->query("SELECT COUNT(*) FROM audit_log WHERE summary = 'accounting to review'")->fetchColumn()]);
    },
    'Eingefroren' => function () use ($setup, $content, $changeMasterData): void {
        $env = $setup();
        $env->expense('trainer', 11);
        $iid = $env->send('trainer', 'POST', '/incomes', ['description' => 'Spende', 'amount_cents' => 100])->body['income']['id'];
        $before = $content($env);
        $env->toReview();
        $changeMasterData($env->pdo);
        assertSame($before, $content($env));
        assertSame(['Ärmel', 'SVÜ', 'BER', 'U15', 'LK'], array_values(array_intersect_key($before['participants'][0],
            array_flip(['last_name', 'state', 'club_short', 'ak', 'roster_status']))), 'geprüfte Werte');
        assertSame(['frozen_member_no' => '08-0001', 'frozen_nuliga_id' => '08-000001'], $env->pdo->query(
            'SELECT frozen_member_no, frozen_nuliga_id FROM tournament_participants WHERE player_id = 1')->fetch(PDO::FETCH_ASSOC));
        $pid = $before['participants'][0]['id'];
        $eid = array_key_first($before['payers']);
        foreach ([['PUT', '', ['title' => 'x']], ['DELETE', '', null], ['PUT', '/coaches', ['coach_ids' => [11]]], ['PUT', '/coaches/11', ['advance_cents' => 1]],
            ['POST', '/participants', ['player_id' => 1]], ['PUT', "/participants/$pid", ['fee_case' => 'sibling']], ['DELETE', "/participants/$pid", null],
            ['POST', '/expenses', ['cost_item' => 'Reisekosten', 'amount_cents' => 1, 'payer_coach_id' => null]],
            ['PUT', "/expenses/$eid", ['amount_cents' => 1]], ['DELETE', "/expenses/$eid", null],
            ['POST', '/incomes', ['description' => 'x', 'amount_cents' => 1]],
            ['PUT', "/incomes/$iid", ['amount_cents' => 1]], ['DELETE', "/incomes/$iid", null]] as [$method, $path, $body]) {
            foreach (['trainer', 'admin'] as $person) {
                assertSame(403, $env->send($person, $method, $path, $body)->status, "$person $method $path");
            }
        }
        $cols = $env->pdo->query("SELECT column_name FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'tournament_participants'")->fetchAll(PDO::FETCH_COLUMN);
        assertSame([], preg_grep('/mail|phone|address|street|contact|spomed|doping|school/i', $cols));
    },
    'Eingefroren: leere Felder bleiben leer' => function () use ($setup): void {
        $env = $setup();
        $env->toReview();
        $env->pdo->exec("UPDATE players SET club_id = 1, roster_status = 'LK' WHERE id = 4");
        $p = array_column($env->send('pruefer', 'GET')->body['tournament']['participants'], null, 'player_id')[4];
        assertSame(['TV Anderswo', null, null, null], [$p['club_name'], $p['club_short'], $p['state'], $p['roster_status']]);
    },
    'Prüfen' => function () use ($setup): void {
        $env = $setup();
        assertSame([409, 'wrong_status'], [($res = $env->send('pruefer', 'POST', '/check', []))->status, $res->body['error']], 'noch in Abrechnung');
        $env->toReview();
        assertSame(['edit' => false, 'delete' => false, 'review' => true, 'reopen' => false, 'export' => true], $env->send('pruefer', 'GET')->body['can']);
        assertSame([false, false, false], array_values(array_intersect_key($env->send('trainer', 'GET')->body['can'], ['review' => 1, 'reopen' => 1, 'export' => 1])));
        assertSame(403, $env->send('trainer', 'POST', '/check', [])->status);
        assertSame(404, $env->send('trainer-leitung', 'POST', '/check', [])->status, 'sieht das Turnier nicht');
        $env->pdo->exec("INSERT INTO tournament_coaches (tournament_id, coach_id, confirmation) VALUES ($env->id, 13, 'none')");
        assertSame(403, $env->send('trainer-leitung', 'POST', '/check', [])->status);
        assertSame(403, $env->send('pruefer', 'POST', '/check', ['reviewed_name' => 'x'])->status, 'fremdes Feld');
        assertSame('review', $env->status());
        assertSame([200, ['status' => 'checked']], [($res = $env->send('pruefer', 'POST', '/check', []))->status, $res->body]);
        $b = $env->send('trainer', 'GET')->body;
        assertSame(['checked', 'Paul Prüfer', '2026-03-10T11:00:00Z', null, 1, null], array_map(static fn(string $f) => $b['tournament'][$f],
            ['status', 'reviewed_name', 'reviewed_at', 'return_comment', 'revision', 'replaced_checked_at']));
        assertSame(['edit' => false, 'delete' => false, 'review' => false, 'reopen' => true, 'export' => true], $env->send('admin', 'GET')->body['can']);
        assertSame([409, 'wrong_status'], [($res = $env->send('pruefer', 'POST', '/check', []))->status, $res->body['error']], 'zweites Mal');
        assertSame(409, $env->send('pruefer', 'POST', '/return', ['comment' => 'x'])->status);
    },
    'Prüfer, der zugleich Betreuer ist, darf prüfen' => function () use ($setup): void {
        $env = $setup();
        $env->send('trainer', 'PUT', '/coaches', ['coach_ids' => [11, 15]]);
        $env->confirm('trainer', 11, 'none');
        assertSame('review', $env->confirm('pruefer', 15, 'submitted')->body['status']);
        assertSame(200, $env->send('pruefer', 'POST', '/check', [])->status);
    },
    'Zurückgeben' => function () use ($setup): void {
        $env = $setup();
        assertSame(409, $env->send('pruefer', 'POST', '/return', ['comment' => 'x'])->status);
        $env->expense('trainer', 11);
        $env->toReview();
        foreach ([['comment' => ''], ['comment' => "  \n "], ['comment' => str_repeat('ü', 1001)], ['comment' => null], ['comment' => 5], ['comment' => "a\x07"], []] as $body) {
            assertSame(422, $env->send('pruefer', 'POST', '/return', $body)->status, substr(json_encode($body), 0, 40));
        }
        assertSame(403, $env->send('trainer', 'POST', '/return', ['comment' => 'x'])->status);
        foreach (['return', 'reopen'] as $path) {
            $res = $env->send('pruefer', 'POST', "/$path", ['comment' => 'x', 'status' => 'checked', 'revision' => 1]);
            assertSame([403, ['status', 'revision']], [$res->status, $res->body['fields']], $path);
        }
        assertSame('review', $env->status());
        assertSame(['status' => 'accounting'], $env->send('pruefer', 'POST', '/return', ['comment' => " Beleg fehlt.\nBitte prüfen. "])->body);
        assertSame([11 => null, 12 => null], $env->confirmations());
        $frozen = [];
        foreach (['tournament_participants', 'tournament_coaches', 'tournament_expenses'] as $table) {
            foreach ($env->pdo->query("SELECT * FROM $table")->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $frozen += array_filter($row, static fn($v, $k): bool => $v !== null && (str_starts_with($k, 'frozen_') || str_starts_with($k, 'confirm')), ARRAY_FILTER_USE_BOTH);
            }
        }
        assertSame([], $frozen);
        $env->pdo->exec("UPDATE players SET last_name = 'Zander' WHERE id = 1");
        $t = $env->send('trainer', 'GET')->body['tournament'];
        assertSame(['accounting', "Beleg fehlt.\nBitte prüfen.", 1, null], [$t['status'], $t['return_comment'], $t['revision'], $t['replaced_checked_at']]);
        assertTrue(in_array('Zander', array_column($t['participants'], 'last_name'), true), 'wieder aktuell');
        $env->toReview();
        assertSame(200, $env->send('admin', 'POST', '/return', ['comment' => str_repeat('ü', 1000)])->status);
        $env->toChecked();
        assertSame(null, $env->send('trainer', 'GET')->body['tournament']['return_comment'], 'nach dem Prüfen erledigt');
    },
    'Wieder öffnen (Review Focus 3)' => function () use ($setup, $content, $changeMasterData): void {
        $env = $setup();
        $env->expense('trainer', 11);
        $before = $content($env);
        assertSame(409, $env->send('pruefer', 'POST', '/reopen', ['comment' => 'x'])->status);
        $env->toChecked();
        assertSame(422, $env->send('pruefer', 'POST', '/reopen', ['comment' => ' '])->status);
        assertSame(403, $env->send('trainer', 'POST', '/reopen', ['comment' => 'x'])->status);
        $env->now += 86400;
        assertSame(['status' => 'accounting'], $env->send('pruefer', 'POST', '/reopen', ['comment' => 'Rechnung nachgereicht'])->body);
        $b = $env->send('trainer', 'GET')->body;
        assertSame([2, '2026-03-10T11:00:00Z', null, null, 'Rechnung nachgereicht', true, false], [$b['tournament']['revision'], $b['tournament']['replaced_checked_at'],
            $b['tournament']['reviewed_name'], $b['tournament']['reviewed_at'], $b['tournament']['return_comment'], $b['can']['edit'], $b['can']['delete']]);
        assertSame([11 => null, 12 => null], $env->confirmations());
        $changeMasterData($env->pdo);
        assertSame($before, $content($env), 'Vereinswechsel ohne Wirkung');
        $env->toChecked();
        assertSame($before, $content($env));
        $t = $env->send('trainer', 'GET')->body['tournament'];
        assertSame([2, '2026-03-11T11:00:00Z', '2026-03-10T11:00:00Z', null], [$t['revision'], $t['reviewed_at'], $t['replaced_checked_at'], $t['return_comment']]);
        $env->send('admin', 'POST', '/reopen', ['comment' => 'Noch einmal']);
        $t = $env->send('trainer', 'GET')->body['tournament'];
        assertSame([3, '2026-03-11T11:00:00Z'], [$t['revision'], $t['replaced_checked_at']]);
    },
    'Wieder geöffnet: Athlet entfernt und neu hinzugefügt bekommt den neuen Verein' => function () use ($setup): void {
        $env = $setup();
        $env->toChecked();
        $env->send('pruefer', 'POST', '/reopen', ['comment' => 'Verein falsch']);
        $env->pdo->exec('UPDATE players SET club_id = 2 WHERE id IN (1, 3)');
        $pid = array_column($env->send('trainer', 'GET')->body['tournament']['participants'], 'id', 'player_id')[1];
        assertSame(200, $env->send('trainer', 'DELETE', "/participants/$pid")->status);
        assertSame(201, $env->send('trainer', 'POST', '/participants', ['player_id' => 1])->status);
        $states = static fn(): array => array_column($env->send('trainer', 'GET')->body['tournament']['participants'], 'state', 'player_id');
        assertSame([1 => 'BRA', 2 => 'BRA', 3 => 'BER', 4 => null], $states());
        $env->toChecked();
        $env->pdo->exec('UPDATE players SET club_id = 1');
        assertSame([1 => 'BRA', 2 => 'BRA', 3 => 'BER', 4 => null], $states(), 'auch der neue ist eingefroren');
    },
    'Wieder geöffnet und zurückgegeben: die Daten der ersten Prüfung bleiben' => function () use ($setup, $content, $changeMasterData): void {
        $env = $setup();
        $before = $content($env);
        $env->toChecked();
        $env->send('pruefer', 'POST', '/reopen', ['comment' => 'a']);
        $env->toReview();
        assertSame(200, $env->send('pruefer', 'POST', '/return', ['comment' => 'b'])->status);
        $changeMasterData($env->pdo);
        assertSame($before, $content($env));
        assertSame(2, $env->send('trainer', 'GET')->body['tournament']['revision']);
    },
    'Wieder geöffnet: anderer Zahler, neues Jahr, eingefrorener Gast wird normal' => function () use ($setup): void {
        $env = $setup();
        $eid = $env->expense('trainer', 11)->body['expense']['id'];
        $env->toChecked();
        $env->send('pruefer', 'POST', '/reopen', ['comment' => 'a']);
        $env->pdo->exec("UPDATE coaches SET last_name = 'Neuername' WHERE id = 12");
        assertSame('Doppelrolle, Theo', $env->send('admin', 'PUT', "/expenses/$eid", ['payer_coach_id' => 12])->body['expense']['payer_name']);
        assertSame(200, $env->send('trainer', 'PUT', '', ['start_date' => '2025-12-30'])->status);
        $by = array_column($env->send('trainer', 'GET')->body['tournament']['participants'], null, 'player_id');
        assertSame(['U13', 'U15'], [$by[1]['ak'], $by[4]['ak']], 'AK im Jahr 2025');
        $env->send('trainer', 'PUT', '/participants/' . $by[4]['id'], ['fee_case' => 'normal', 'fee_override_cents' => null, 'fee_reason' => null]);
        $b = $env->send('trainer', 'GET')->body;
        assertSame([['no_state'], [['code' => 'no_state', 'detail' => 'Dorn, Dana']]], [$b['blockers'], $b['warnings']]);
    },
    'Schon einmal geprüft: auch mit späterem Enddatum nicht löschbar' => function () use ($setup): void {
        $env = $setup();
        $env->toChecked();
        $env->send('pruefer', 'POST', '/reopen', ['comment' => 'a']);
        assertSame(200, $env->send('trainer', 'PUT', '', ['end_date' => '2026-04-01'])->status);
        assertSame('planning', $env->status());
        foreach (['trainer', 'admin'] as $person) {
            assertSame(false, $env->send($person, 'GET')->body['can']['delete']);
            assertSame(403, $env->send($person, 'DELETE')->status);
        }
    },
    'Gleichzeitig (Review Focus 1)' => function () use ($setup): void {
        $env = $setup();
        $env->send('trainer', 'GET');
        $env->send('pruefer', 'GET');
        $other = testConnection();
        $env->pdo->exec('SET SESSION innodb_lock_wait_timeout = 1');
        $env->quiet = true;
        $other->beginTransaction();
        (new TournamentRepo($other))->lock($env->id);
        try {
            assertSame(500, $env->expense('trainer', 11)->status, 'wartet auf die Sperre');
            assertSame(500, $env->confirm('trainer', 11, 'submitted')->status);
            foreach (['check' => [], 'return' => ['comment' => 'x'], 'reopen' => ['comment' => 'x']] as $path => $body) {
                assertSame(500, $env->send('pruefer', 'POST', "/$path", $body)->status, $path);
            }
        } finally {
            $other->rollBack();
            $env->pdo->exec('SET SESSION innodb_lock_wait_timeout = DEFAULT');
            $env->quiet = false;
        }
        assertSame([0, [11 => null, 12 => null]], [(int) $env->pdo->query('SELECT COUNT(*) FROM tournament_expenses')->fetchColumn(), $env->confirmations()]);
        $env->toReview();
        assertSame(403, $env->expense('trainer-kaderpflege', 12)->status, 'nach dem Einfrieren');
        assertSame(0, (int) $env->pdo->query('SELECT COUNT(*) FROM tournament_expenses')->fetchColumn());
    },
    'Protokoll ohne Namen, Beträge und Kommentar' => function () use ($setup): void {
        $env = $setup();
        $from = (int) $env->pdo->query('SELECT MAX(id) FROM audit_log')->fetchColumn();
        $env->confirm('trainer', 11, 'submitted');
        $env->confirm('trainer', 11, 'submitted'); // unverändert: kein Eintrag
        $env->send('admin', 'PUT', '/coaches/11', ['advance_cents' => 4711]);
        $env->toReview();
        $env->send('pruefer', 'POST', '/return', ['comment' => 'Geheimer Kommentar']);
        $env->toChecked();
        $env->send('pruefer', 'POST', '/reopen', ['comment' => 'Geheimer Kommentar']);
        $rows = $env->pdo->query("SELECT u.subject, a.action, a.object_type, a.object_id, a.summary FROM audit_log a LEFT JOIN users u ON u.id = a.user_id WHERE a.id > $from AND a.object_type = 'tournament' ORDER BY a.id")->fetchAll(PDO::FETCH_NUM);
        $t = static fn(?string $who, string $action, string $summary): array => [$who === null ? null : "test:$who", $action, 'tournament', $env->id, $summary];
        $round = [$t('trainer', 'confirm', 'coach: 11, submitted'), $t('trainer', 'confirm', 'coach: 12, none'), $t(null, 'status', 'accounting to review')];
        assertSame([
            $t('trainer', 'confirm', 'coach: 11, submitted'),
            $t('admin', 'advance', 'fields: advance_cents'), $t('admin', 'unconfirm', 'coach: 11'),
            ...$round, $t('pruefer', 'status', 'review to accounting'),
            ...$round, $t('pruefer', 'status', 'review to checked'), $t('pruefer', 'status', 'checked to accounting'),
        ], array_map(static fn(array $r): array => [$r[0], $r[1], $r[2], (int) $r[3], $r[4]], $rows));
    },
];
