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

/** Stichtag der Tests: 16.11.2026. */
const TOURNAMENTS_NOW = 1794787200;

/**
 * Migrierte Datenbank mit erfundenen Vereinen, Spielern und Betreuern:
 *  Vereine 1 SVBB (BER), 2 BC Potsdam (BRA), 3 „Ohne Land e.V.“ (in der Liste, ohne Bundesland)
 *  Spieler 1 Müßig (SVBB, 2008), 2 Köppen (BC Potsdam, 2015), 3 Weißkopf (ohne Vereinszuordnung),
 *          4 Ohneland (Ohne Land e.V.), 5 Doppelrolle (SVBB, zugleich Betreuer B)
 *  Betreuer A „Training, Tina“ (Konto trainer), B „Doppelrolle, Theo“ (Konto trainer-kaderpflege, Spieler 5),
 *           C „Passiv, Paula“ (passiv, ohne Konto)
 */
$setup = static function (bool $withCoaches = true): object {
    $pdo = migratedPdo();
    $pdo->exec("INSERT INTO clubs (id, member_no, name, short, state) VALUES
        (1, '08-0001', 'SV Berliner Brauereien', 'SVBB', 'BER'),
        (2, '08-0002', 'BC Potsdam', 'BCP', 'BRA'),
        (3, '08-0003', 'Ohne Land e.V.', 'OL', NULL)");
    $pdo->exec("INSERT INTO players (id, last_name, first_name, club_id, club_name, gender, birth_year, roster_status) VALUES
        (1, 'Müßig', 'Lotta', 1, 'SV Berliner Brauereien', 'w', 2008, 'LK'),
        (2, 'Köppen', 'Arvid', 2, 'BC Potsdam', 'm', 2015, 'SK'),
        (3, 'Weißkopf', 'Ivo', NULL, 'Neuer Verein e.V.', 'm', 2012, NULL),
        (4, 'Ohneland', 'Olli', 3, 'Ohne Land e.V.', 'm', 2013, 'SK'),
        (5, 'Doppelrolle', 'Theo', 1, 'SV Berliner Brauereien', 'm', 2006, 'SK')");
    $pdo->exec("INSERT INTO player_private (player_id, email1, sportmed_note) VALUES (1, 'lotta@example.org', 'Erledigt')");

    $env = new class ($pdo) {
        public array $coach = [];

        public function __construct(public PDO $pdo)
        {
        }

        /** Router mit eigener Sitzung, angemeldet als $person. Liefert [Router, CSRF-Token]. */
        public function as(string $person): array
        {
            $store = [];
            $clock = static fn(): int => TOURNAMENTS_NOW;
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

        public function count(string $sql): int
        {
            return (int) $this->pdo->query($sql)->fetchColumn();
        }
    };
    if ($withCoaches) {
        $env->as('trainer');
        $env->as('trainer-kaderpflege');
        $a = $env->userId('trainer');
        $b = $env->userId('trainer-kaderpflege');
        $pdo->exec("INSERT INTO coaches (id, last_name, first_name, user_id, player_id, active) VALUES
            (11, 'Training', 'Tina', $a, NULL, 1),
            (12, 'Doppelrolle', 'Theo', $b, 5, 1),
            (13, 'Passiv', 'Paula', NULL, NULL, 0)");
        $env->coach = ['A' => 11, 'B' => 12, 'C' => 13];
    }
    return $env;
};

$send = static function (Router $router, string $token, string $method, string $path, $body = null): Response {
    return $router->dispatch(Request::fromParts($method, $path, [], [
        'Content-Type' => 'application/json',
        'X-CSRF-Token' => $token,
    ], $body === null ? '' : json_encode($body)));
};

$get = static fn(Router $router, string $path): Response => $router->dispatch(new Request('GET', $path, []));

$friedrichsdorf = ['title' => 'A-RLT U11/U13', 'place' => 'Friedrichsdorf', 'start_date' => '2026-02-27',
    'end_date' => '2026-03-01', 'base_fee_cents' => 15000, 'account' => 'Wettkämpfe BER/BRA'];

/** Trainer A legt das Turnier Friedrichsdorf an. Liefert [Turnier-ID, Router, Token]. */
$create = static function (object $env) use ($send, $friedrichsdorf): array {
    [$router, $token] = $env->as('trainer');
    $res = $send($router, $token, 'POST', '/api/tournaments', $friedrichsdorf);
    if ($res->status !== 201) {
        throw new RuntimeException('Anlegen fehlgeschlagen: ' . $res->status . ' ' . json_encode($res->body));
    }
    return [$res->body['id'], $router, $token];
};

$byPlayer = static fn(Response $res): array => array_column($res->body['tournament']['participants'], null, 'player_id');

return [
    'trainer legt an: Planung, AK-Jahr, Sätze aus der Verwaltung, selbst Betreuer' => function () use ($setup, $create, $get): void {
        $env = $setup();
        [$id, $router] = $create($env);
        $res = $get($router, '/api/tournaments/' . $id);
        assertSame(200, $res->status);
        $t = $res->body['tournament'];
        assertSame(['planning', 'tournament', 2026, 15000, 75, 50, null, 'Wettkämpfe BER/BRA', 'Tina Training'],
            [$t['status'], $t['kind'], $t['ak_year'], $t['base_fee_cents'], $t['sibling_pct'], $t['cancel_pct'], $t['guest_pct'], $t['account'], $t['created_by_name']]);
        assertSame([['coach_id' => 11, 'last_name' => 'Training', 'first_name' => 'Tina', 'active' => true, 'is_me' => true,
            'advance_cents' => 0, 'confirmed_at' => null, 'confirmation' => null, 'confirmed_by_name' => null, 'can_confirm' => []]], $t['coaches']);
        assertSame([], $t['incomes']);
        assertSame([], $t['participants']);
        assertSame([], $t['expenses']);
        assertSame(['edit' => true, 'delete' => true, 'review' => false, 'reopen' => false, 'export' => false], $res->body['can']);
        assertSame([], $res->body['warnings']);
        assertTrue(in_array('Wettkämpfe BER/BRA', $res->body['options']['accounts'], true));
        assertSame('Reisekosten', $res->body['options']['cost_items'][0]);
        $list = $get($router, '/api/tournaments')->body['tournaments'];
        assertSame([['id' => $id, 'kind' => 'tournament', 'title' => 'A-RLT U11/U13', 'place' => 'Friedrichsdorf',
            'start_date' => '2026-02-27', 'end_date' => '2026-03-01', 'status' => 'planning', 'athletes' => 0,
            'coaches_total' => 1, 'coaches_confirmed' => 0, 'mine' => true, 'subsidy_cents' => 0]], $list);
        $options = $get($router, '/api/tournaments')->body['options'];
        assertSame(['accounts'], array_keys($options), 'Konten für den Dialog „Neues Turnier“');
        assertSame('Wettkämpfe BER/BRA', $options['accounts'][0]);
        [$b] = $env->as('trainer-kaderpflege');
        assertSame([], $get($b, '/api/tournaments')->body['tournaments'], 'Trainer B sieht es nicht');
        [$p] = $env->as('pruefer');
        assertTrue(!array_key_exists('options', $get($p, '/api/tournaments')->body), 'ohne Anlegen keine Auswahl');
        assertSame(1, $env->count("SELECT COUNT(*) FROM audit_log WHERE action = 'create' AND object_type = 'tournament'"));
    },
    'verantwortlicher Trainer legt an und sieht nur eigene Turniere, wie ein Trainer' => function () use ($setup, $create, $send, $get, $friedrichsdorf): void {
        $env = $setup();
        [$foreign, $trainer] = $create($env);
        [$router, $token] = $env->as('trainer-leitung');
        $res = $send($router, $token, 'POST', '/api/tournaments', $friedrichsdorf);
        assertSame([403, 'no_coach_link'], [$res->status, $res->body['error']], 'ohne Eintrag in der Betreuerliste wie beim Trainer');
        $user = $env->userId('trainer-leitung');
        $env->pdo->exec("INSERT INTO coaches (id, last_name, first_name, user_id) VALUES (14, 'Leitung', 'Lena', $user)");
        $res = $send($router, $token, 'POST', '/api/tournaments', $friedrichsdorf);
        assertSame(201, $res->status);
        $own = $res->body['id'];
        assertSame([$own], array_column($get($router, '/api/tournaments')->body['tournaments'], 'id'));
        assertSame(404, $get($router, '/api/tournaments/' . $foreign)->status);
        assertSame([$foreign], array_column($get($trainer, '/api/tournaments')->body['tournaments'], 'id'), 'der Trainer sieht es nicht');
    },
    'Sätze werden beim Anlegen kopiert, spätere Änderungen in der Verwaltung wirken nicht (Review Focus 4)' => function () use ($setup, $create, $get): void {
        $env = $setup();
        $env->pdo->exec('UPDATE fee_settings SET sibling_pct = 80, guest_pct = 120');
        [$id, $router] = $create($env);
        $env->pdo->exec('UPDATE fee_settings SET sibling_pct = 60, guest_pct = NULL');
        $t = $get($router, '/api/tournaments/' . $id)->body['tournament'];
        assertSame([80, 120], [$t['sibling_pct'], $t['guest_pct']]);
    },
    'Anlegen: Pflichtfelder, Konto aus der Liste, Mass Assignment' => function () use ($setup, $send, $friedrichsdorf): void {
        $env = $setup();
        [$router, $token] = $env->as('trainer');
        assertSame(['error' => 'invalid', 'fields' => ['account']],
            $send($router, $token, 'POST', '/api/tournaments', ['account' => 'Kein Konto'] + $friedrichsdorf)->body);
        $env->pdo->exec("UPDATE setting_lists SET active = 0 WHERE label = 'Wettkämpfe BER'");
        assertSame(422, $send($router, $token, 'POST', '/api/tournaments', ['account' => 'Wettkämpfe BER'] + $friedrichsdorf)->status, 'inaktives Konto');
        $res = $send($router, $token, 'POST', '/api/tournaments', ['title' => 'x', 'place' => 'y']);
        assertSame(422, $res->status);
        assertSame(['start_date', 'end_date', 'base_fee_cents'], $res->body['fields']);
        $res = $send($router, $token, 'POST', '/api/tournaments', ['status' => 'checked', 'created_by' => 1, 'sibling_pct' => 10] + $friedrichsdorf);
        assertSame(['error' => 'forbidden', 'fields' => ['status', 'created_by', 'sibling_pct']], $res->body, 'Sätze kommen beim Anlegen aus der Verwaltung');
        assertSame(0, $env->count('SELECT COUNT(*) FROM tournaments'));
    },
    'fremdes Turnier über die ID: 404 überall, nichts geändert (Review Focus 1)' => function () use ($setup, $create, $send, $get): void {
        $env = $setup();
        [$id] = $create($env);
        [$b, $tokenB] = $env->as('trainer-kaderpflege');
        assertSame(404, $get($b, '/api/tournaments/' . $id)->status);
        assertSame(404, $send($b, $tokenB, 'PUT', '/api/tournaments/' . $id, ['title' => 'gekapert'])->status);
        assertSame(404, $send($b, $tokenB, 'PUT', '/api/tournaments/' . $id, ['status' => 'checked'])->status, '404 vor 403');
        assertSame(404, $send($b, $tokenB, 'DELETE', '/api/tournaments/' . $id)->status);
        assertSame(404, $send($b, $tokenB, 'POST', '/api/tournaments/' . $id . '/participants', ['player_id' => 1])->status);
        assertSame(404, $send($b, $tokenB, 'PUT', '/api/tournaments/' . $id . '/coaches', ['coach_ids' => [11, 12]])->status);
        assertSame(404, $get($b, '/api/tournaments/999999')->status);
        assertSame(404, $get($b, '/api/tournaments/abc')->status);
        assertSame('A-RLT U11/U13', $env->pdo->query('SELECT title FROM tournaments')->fetchColumn());
        assertSame(0, $env->count('SELECT COUNT(*) FROM tournament_participants'));
        assertSame(1, $env->count('SELECT COUNT(*) FROM tournament_coaches'));
    },
    'fremder Athlet: Unterpfade eines fremden Turniers ergeben 404 (Review Focus 1)' => function () use ($setup, $create, $send): void {
        $env = $setup();
        [$id, $a, $tokenA] = $create($env);
        $pid = $send($a, $tokenA, 'POST', '/api/tournaments/' . $id . '/participants', ['player_id' => 1])->body['participant']['id'];
        [$b, $tokenB] = $env->as('trainer-kaderpflege');
        assertSame(404, $send($b, $tokenB, 'PUT', "/api/tournaments/$id/participants/$pid", ['fee_case' => 'cancel'])->status);
        assertSame(404, $send($b, $tokenB, 'DELETE', "/api/tournaments/$id/participants/$pid")->status);
        assertSame('normal', $env->pdo->query('SELECT fee_case FROM tournament_participants')->fetchColumn());
        // Ein Athlet eines anderen Turniers über die eigene Turnier-ID: ebenfalls 404.
        [$own, $tokenOwn] = $env->as('admin');
        $other = $send($own, $tokenOwn, 'POST', '/api/tournaments', ['title' => 'B', 'place' => 'C', 'start_date' => '2026-05-01',
            'end_date' => '2026-05-02', 'base_fee_cents' => 1000])->body['id'];
        assertSame(404, $send($own, $tokenOwn, 'PUT', "/api/tournaments/$other/participants/$pid", ['fee_case' => 'cancel'])->status);
        assertSame(404, $send($own, $tokenOwn, 'DELETE', "/api/tournaments/$other/participants/$pid")->status);
        assertSame(1, $env->count('SELECT COUNT(*) FROM tournament_participants'));
    },
    'Sichtbarkeit nach Rollen' => function () use ($setup, $create, $send, $get): void {
        $env = $setup();
        [$id] = $create($env);
        [$p, $tokenP] = $env->as('pruefer');
        $res = $get($p, '/api/tournaments/' . $id);
        assertSame(200, $res->status);
        assertSame(['edit' => false, 'delete' => false, 'review' => false, 'reopen' => false, 'export' => false], $res->body['can']);
        assertSame(false, $get($p, '/api/tournaments')->body['tournaments'][0]['mine']);
        assertSame(403, $send($p, $tokenP, 'PUT', '/api/tournaments/' . $id, ['title' => 'x'])->status);
        assertSame(403, $send($p, $tokenP, 'POST', '/api/tournaments', ['title' => 'x'])->status);
        [$admin, $tokenAdmin] = $env->as('admin');
        assertSame(['edit' => true, 'delete' => true, 'review' => false, 'reopen' => false, 'export' => false], $get($admin, '/api/tournaments/' . $id)->body['can']);
        assertSame(['title'], $send($admin, $tokenAdmin, 'PUT', '/api/tournaments/' . $id, ['title' => 'A-RLT U13'])->body['changed']);
        foreach (['basis', 'kaderpflege', 'nada', 'ohne-rolle'] as $person) {
            [$r] = $env->as($person);
            assertSame(403, $get($r, '/api/tournaments')->status, $person);
            assertSame(404, $get($r, '/api/tournaments/' . $id)->status, $person);
        }
    },
    'Athleten und Beträge' => function () use ($setup, $create, $send, $get, $byPlayer): void {
        $env = $setup();
        [$id, $router, $token] = $create($env);
        $res = $send($router, $token, 'POST', "/api/tournaments/$id/participants", ['player_id' => 1]);
        assertSame(201, $res->status);
        $p = $res->body['participant'];
        assertSame(['normal', 15000, false, true, null], [$p['fee_case'], $p['fee_cents'], $p['fee_overridden'], $p['attended'], $p['fee_reason']]);
        assertSame(['Müßig', 'Lotta', 'SV Berliner Brauereien', 'SVBB', 'BER', 'w', 2008, 'U19', 'LK'],
            [$p['last_name'], $p['first_name'], $p['club_name'], $p['club_short'], $p['state'], $p['gender'], $p['birth_year'], $p['ak'], $p['roster_status']]);
        foreach (['email1', 'sportmed_note', 'sportmed_status', 'birth_date', 'nuliga_id'] as $hidden) {
            assertTrue(!array_key_exists($hidden, $p), $hidden . ' gehört nicht in das Turnier');
        }

        $res = $send($router, $token, 'POST', "/api/tournaments/$id/participants", ['player_id' => 3]);
        assertSame(['error' => 'invalid', 'fields' => ['fee_override_cents']], $res->body, 'Gast ohne Satz');
        $res = $send($router, $token, 'POST', "/api/tournaments/$id/participants", ['player_id' => 3, 'fee_override_cents' => 18000, 'fee_reason' => 'Satz LV Sachsen']);
        assertSame(['guest', 18000, true], [$res->body['participant']['fee_case'], $res->body['participant']['fee_cents'], $res->body['participant']['fee_overridden']]);

        $res = $send($router, $token, 'POST', "/api/tournaments/$id/participants", ['player_id' => 2, 'fee_case' => 'cancel']);
        assertSame([7500, false], [$res->body['participant']['fee_cents'], $res->body['participant']['attended']]);
        $cancelId = $res->body['participant']['id'];
        $res = $send($router, $token, 'PUT', "/api/tournaments/$id/participants/$cancelId", ['fee_override_cents' => 4100, 'fee_reason' => 'Stornokosten']);
        assertSame(200, $res->status);
        assertSame([4100, true, 'Stornokosten'], [$res->body['participant']['fee_cents'], $res->body['participant']['fee_overridden'], $res->body['participant']['fee_reason']]);
        assertSame(['error' => 'invalid', 'fields' => ['fee_reason']],
            $send($router, $token, 'PUT', "/api/tournaments/$id/participants/$cancelId", ['fee_override_cents' => 4000, 'fee_reason' => ''])->body);

        $res = $send($router, $token, 'POST', "/api/tournaments/$id/participants", ['player_id' => 1]);
        assertSame(409, $res->status);
        assertSame('duplicate_participant', $res->body['error']);
        assertSame(422, $send($router, $token, 'POST', "/api/tournaments/$id/participants", ['player_id' => 999])->status, 'unbekannter Spieler');
        assertSame(422, $send($router, $token, 'POST', "/api/tournaments/$id/participants", ['player_id' => 4, 'fee_case' => 'vip'])->status);

        $list = $get($router, '/api/tournaments')->body['tournaments'][0];
        assertSame(2, $list['athletes'], 'Absage zählt nicht');
        $names = array_column($get($router, '/api/tournaments/' . $id)->body['tournament']['participants'], 'last_name');
        assertSame(['Köppen', 'Müßig', 'Weißkopf'], $names, 'sortiert nach Name');
    },
    'Neuberechnung nach Änderung des Grundbetrags (Review Focus 4)' => function () use ($setup, $create, $send, $get, $byPlayer): void {
        $env = $setup();
        [$id, $router, $token] = $create($env);
        $send($router, $token, 'POST', "/api/tournaments/$id/participants", ['player_id' => 1]);
        $send($router, $token, 'POST', "/api/tournaments/$id/participants", ['player_id' => 4, 'fee_case' => 'sibling']);
        $cancelId = $send($router, $token, 'POST', "/api/tournaments/$id/participants",
            ['player_id' => 2, 'fee_case' => 'cancel', 'fee_override_cents' => 4100, 'fee_reason' => 'Stornokosten'])->body['participant']['id'];
        $res = $send($router, $token, 'PUT', '/api/tournaments/' . $id, ['base_fee_cents' => 12000]);
        assertSame(['id' => $id, 'changed' => ['base_fee_cents']], $res->body);
        $p = $byPlayer($get($router, '/api/tournaments/' . $id));
        assertSame([12000, 9000, 4100], [$p[1]['fee_cents'], $p[4]['fee_cents'], $p[2]['fee_cents']], 'normal neu, Geschwister neu, überschrieben bleibt');
        $send($router, $token, 'PUT', '/api/tournaments/' . $id, ['sibling_pct' => 50]);
        assertSame(6000, $byPlayer($get($router, '/api/tournaments/' . $id))[4]['fee_cents'], 'Satz am Turnier geändert');
        $res = $send($router, $token, 'PUT', "/api/tournaments/$id/participants/$cancelId", ['fee_override_cents' => null]);
        assertSame([6000, false, null], [$res->body['participant']['fee_cents'], $res->body['participant']['fee_overridden'], $res->body['participant']['fee_reason']]);
    },
    'Satz für Gäste leeren, wenn ein Gast davon abhängt: 422 needs_override' => function () use ($setup, $create, $send, $get, $byPlayer): void {
        $env = $setup();
        [$id, $router, $token] = $create($env);
        $send($router, $token, 'PUT', '/api/tournaments/' . $id, ['guest_pct' => 120]);
        $res = $send($router, $token, 'POST', "/api/tournaments/$id/participants", ['player_id' => 3]);
        assertSame(18000, $res->body['participant']['fee_cents']);
        $res = $send($router, $token, 'PUT', '/api/tournaments/' . $id, ['guest_pct' => null, 'title' => 'neu']);
        assertSame(['error' => 'invalid', 'fields' => ['guest_pct'], 'reason' => 'needs_override'], $res->body);
        $t = $get($router, '/api/tournaments/' . $id)->body['tournament'];
        assertSame([120, 'A-RLT U11/U13', 18000], [$t['guest_pct'], $t['title'], $byPlayer($get($router, '/api/tournaments/' . $id))[3]['fee_cents']]);
    },
    'Mass Assignment: Status und Beträge nie schreibbar (Review Focus 2)' => function () use ($setup, $create, $send): void {
        $env = $setup();
        [$id, $router, $token] = $create($env);
        $res = $send($router, $token, 'PUT', '/api/tournaments/' . $id, ['title' => 'x', 'status' => 'checked']);
        assertSame(['error' => 'forbidden', 'fields' => ['status']], $res->body);
        $res = $send($router, $token, 'PUT', '/api/tournaments/' . $id, ['reviewed_by' => 1, 'kind' => 'course', 'frozen_name' => 'x']);
        assertSame(['reviewed_by', 'kind', 'frozen_name'], $res->body['fields']);
        $res = $send($router, $token, 'POST', "/api/tournaments/$id/participants", ['player_id' => 1, 'fee_cents' => 1]);
        assertSame(['error' => 'forbidden', 'fields' => ['fee_cents']], $res->body);
        $pid = $send($router, $token, 'POST', "/api/tournaments/$id/participants", ['player_id' => 1])->body['participant']['id'];
        $res = $send($router, $token, 'PUT', "/api/tournaments/$id/participants/$pid", ['fee_overridden' => true, 'frozen_last_name' => 'x', 'player_id' => 2]);
        assertSame(['fee_overridden', 'frozen_last_name', 'player_id'], $res->body['fields']);
        assertSame(['A-RLT U11/U13', 'planning'], $env->pdo->query('SELECT title, status FROM tournaments')->fetch(PDO::FETCH_NUM));
        assertSame([15000, 0], array_map('intval', $env->pdo->query('SELECT fee_cents, fee_overridden FROM tournament_participants')->fetch(PDO::FETCH_NUM)));
    },
    'Daten: Ende vor Anfang 422, Jahreswechsel ergibt AK-Jahr des Anfangs (Review Focus 5)' => function () use ($setup, $create, $send, $get): void {
        $env = $setup();
        [$id, $router, $token] = $create($env);
        assertSame(['error' => 'invalid', 'fields' => ['end_date']], $send($router, $token, 'PUT', '/api/tournaments/' . $id, ['end_date' => '2026-02-01'])->body);
        $res = $send($router, $token, 'POST', '/api/tournaments', ['title' => 'Silvester-Cup', 'place' => 'Cottbus',
            'start_date' => '2026-12-30', 'end_date' => '2027-01-02', 'base_fee_cents' => 9000]);
        $new = $res->body['id'];
        $send($router, $token, 'POST', "/api/tournaments/$new/participants", ['player_id' => 1]);
        $res = $get($router, '/api/tournaments/' . $new);
        assertSame(2026, $res->body['tournament']['ak_year']);
        assertSame('U19', $res->body['tournament']['participants'][0]['ak'], 'Jahrgang 2008 ist 2026 U19');
        $send($router, $token, 'PUT', '/api/tournaments/' . $new, ['start_date' => '2027-01-01']);
        assertSame('O19', $get($router, '/api/tournaments/' . $new)->body['tournament']['participants'][0]['ak'], '2027 O19');
        $list = $get($router, '/api/tournaments')->body['tournaments'];
        assertSame([$new, $id], array_column($list, 'id'), 'neuestes zuerst');
    },
    'Betreuer setzen: sich selbst entfernen 409, passiv neu 422' => function () use ($setup, $create, $send, $get): void {
        $env = $setup();
        [$id, $router, $token] = $create($env);
        assertSame(['error' => 'self_removal'], $send($router, $token, 'PUT', "/api/tournaments/$id/coaches", ['coach_ids' => [12]])->body);
        assertSame(409, $send($router, $token, 'PUT', "/api/tournaments/$id/coaches", ['coach_ids' => []])->status);
        $res = $send($router, $token, 'PUT', "/api/tournaments/$id/coaches", ['coach_ids' => [11, 12]]);
        assertSame(200, $res->status);
        assertSame([12, 11], array_column($res->body['coaches'], 'coach_id'), 'nach Name: Doppelrolle vor Training');
        [$b] = $env->as('trainer-kaderpflege');
        assertSame(200, $get($b, '/api/tournaments/' . $id)->status, 'Trainer B sieht es jetzt');
        assertSame(true, $get($b, '/api/tournaments')->body['tournaments'][0]['mine']);
        $res = $send($router, $token, 'PUT', "/api/tournaments/$id/coaches", ['coach_ids' => [11, 12, 13]]);
        assertSame(['error' => 'invalid', 'fields' => ['coach_ids']], $res->body, 'passiver Betreuer neu');
        foreach ([[11, 999], [11, '12'], 'x', [11, 11]] as $bad) {
            assertSame(422, $send($router, $token, 'PUT', "/api/tournaments/$id/coaches", ['coach_ids' => $bad])->status, json_encode($bad));
        }
        assertSame(403, $send($router, $token, 'PUT', "/api/tournaments/$id/coaches", ['coach_ids' => [11], 'x' => 1])->status);
        // Ein schon zugeordneter Betreuer, der inzwischen passiv ist, darf bleiben.
        $env->pdo->exec('UPDATE coaches SET active = 0 WHERE id = 12');
        assertSame(200, $send($router, $token, 'PUT', "/api/tournaments/$id/coaches", ['coach_ids' => [11, 12]])->status);
        [$admin, $tokenAdmin] = $env->as('admin');
        assertSame([], $send($admin, $tokenAdmin, 'PUT', "/api/tournaments/$id/coaches", ['coach_ids' => []])->body['coaches'], 'admin entfernt alle');
        $log = $env->pdo->query("SELECT summary FROM audit_log WHERE action = 'coaches'")->fetchAll(PDO::FETCH_COLUMN);
        assertSame(2, count($log), 'nur bei einer Änderung');
    },
    'Warnungen: Verein ohne Bundesland, Athlet zugleich Betreuer' => function () use ($setup, $create, $send, $get): void {
        $env = $setup();
        [$id, $router, $token] = $create($env);
        $send($router, $token, 'POST', "/api/tournaments/$id/participants", ['player_id' => 4]);
        $send($router, $token, 'POST', "/api/tournaments/$id/participants", ['player_id' => 5]);
        assertSame([['code' => 'club_without_state', 'detail' => 'Ohne Land e.V.']], $get($router, '/api/tournaments/' . $id)->body['warnings'],
            'Doppelrolle noch nicht Betreuer dieses Turniers');
        $send($router, $token, 'PUT', "/api/tournaments/$id/coaches", ['coach_ids' => [11, 12]]);
        assertSame([['code' => 'athlete_is_coach', 'detail' => 'Doppelrolle, Theo'], ['code' => 'club_without_state', 'detail' => 'Ohne Land e.V.']],
            $get($router, '/api/tournaments/' . $id)->body['warnings']);
        $p = array_column($get($router, '/api/tournaments/' . $id)->body['tournament']['participants'], null, 'player_id');
        assertSame('normal', $p[4]['fee_case'], 'Verein der Liste ohne Bundesland ist kein Gast');
    },
    'Löschen: nur Anlegender oder admin, nur in Planung' => function () use ($setup, $create, $send, $get): void {
        $env = $setup();
        [$id, $router, $token] = $create($env);
        $send($router, $token, 'POST', "/api/tournaments/$id/participants", ['player_id' => 1]);
        $send($router, $token, 'PUT', "/api/tournaments/$id/coaches", ['coach_ids' => [11, 12]]);
        [$b, $tokenB] = $env->as('trainer-kaderpflege');
        assertSame(false, $get($b, '/api/tournaments/' . $id)->body['can']['delete']);
        assertSame(403, $send($b, $tokenB, 'DELETE', '/api/tournaments/' . $id)->status);
        $env->pdo->exec("UPDATE tournaments SET status = 'accounting', start_date = '2026-02-01', end_date = '2026-02-02'");
        assertSame(403, $send($router, $token, 'DELETE', '/api/tournaments/' . $id)->status, 'ab Abrechnung nicht mehr');
        $env->pdo->exec("UPDATE tournaments SET status = 'planning', end_date = '2026-03-01'");
        assertSame(['deleted' => true], $send($router, $token, 'DELETE', '/api/tournaments/' . $id)->body);
        assertSame(404, $get($router, '/api/tournaments/' . $id)->status);
        assertSame(0, $env->count('SELECT COUNT(*) FROM tournament_participants'));
        assertSame(1, $env->count("SELECT COUNT(*) FROM audit_log WHERE action = 'delete' AND object_type = 'tournament' AND object_id = $id"));
        assertSame(5, $env->count('SELECT COUNT(*) FROM players'), 'Spieler bleiben');
    },
    'gesperrter Status: kein Bearbeiten mehr' => function () use ($setup, $create, $send, $get): void {
        $env = $setup();
        [$id, $router, $token] = $create($env);
        $env->pdo->exec("UPDATE tournaments SET status = 'review'");
        assertSame(['edit' => false, 'delete' => false, 'review' => false, 'reopen' => false, 'export' => false], $get($router, '/api/tournaments/' . $id)->body['can']);
        assertSame(403, $send($router, $token, 'PUT', '/api/tournaments/' . $id, ['title' => 'x'])->status);
        assertSame(403, $send($router, $token, 'POST', "/api/tournaments/$id/participants", ['player_id' => 1])->status);
        [$admin, $tokenAdmin] = $env->as('admin');
        assertSame(403, $send($admin, $tokenAdmin, 'PUT', "/api/tournaments/$id/coaches", ['coach_ids' => [11]])->status);
    },
    'Trainer ohne Betreuer-Eintrag: 403 no_coach_link; admin legt ohne Betreuer an' => function () use ($setup, $send, $get, $friedrichsdorf): void {
        $env = $setup(false);
        [$router, $token] = $env->as('trainer');
        assertSame(['error' => 'no_coach_link'], $send($router, $token, 'POST', '/api/tournaments', $friedrichsdorf)->body);
        assertSame(403, $send($router, $token, 'POST', '/api/tournaments', $friedrichsdorf)->status);
        [$admin, $tokenAdmin] = $env->as('admin');
        $res = $send($admin, $tokenAdmin, 'POST', '/api/tournaments', $friedrichsdorf);
        assertSame(201, $res->status);
        assertSame([], $get($admin, '/api/tournaments/' . $res->body['id'])->body['tournament']['coaches']);
        // Ein passiver Betreuer-Eintrag zählt nicht als Verknüpfung.
        $env->pdo->exec('INSERT INTO coaches (last_name, first_name, user_id, active) VALUES (\'Training\', \'Tina\', ' . $env->userId('trainer') . ', 0)');
        assertSame(403, $send($router, $token, 'POST', '/api/tournaments', $friedrichsdorf)->status);
    },
    'Protokoll nennt Feldnamen, keine Namen und Beträge' => function () use ($setup, $create, $send): void {
        $env = $setup();
        [$id, $router, $token] = $create($env);
        $pid = $send($router, $token, 'POST', "/api/tournaments/$id/participants", ['player_id' => 1])->body['participant']['id'];
        $send($router, $token, 'PUT', "/api/tournaments/$id/participants/$pid", ['fee_case' => 'cancel', 'fee_override_cents' => 4100, 'fee_reason' => 'Stornokosten']);
        $send($router, $token, 'DELETE', "/api/tournaments/$id/participants/$pid");
        $rows = $env->pdo->query("SELECT action, object_id, summary FROM audit_log WHERE object_type = 'tournament' ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
        assertSame(['create', 'participant_add', 'participant_update', 'participant_remove'], array_column($rows, 'action'));
        assertSame([$id], array_values(array_unique(array_map('intval', array_column($rows, 'object_id')))), 'Turnier-ID');
        assertSame('fields: fee_case, fee_override_cents, fee_reason', $rows[2]['summary']);
        foreach ($rows as $r) {
            foreach (['Müßig', 'Lotta', '4100', '41,00', 'Stornokosten', 'Friedrichsdorf'] as $secret) {
                assertTrue(!str_contains((string) $r['summary'], $secret), $r['action'] . ': ' . $secret);
            }
        }
    },
    'CSRF und Anmeldung werden verlangt' => function () use ($setup, $create, $get): void {
        $env = $setup();
        [$id, $router] = $create($env);
        $res = $router->dispatch(Request::fromParts('PUT', '/api/tournaments/' . $id, [], ['Content-Type' => 'application/json'], json_encode(['title' => 'x'])));
        assertSame(403, $res->status);
        assertSame('csrf', $res->body['error']);
        assertSame('A-RLT U11/U13', $env->pdo->query('SELECT title FROM tournaments')->fetchColumn());
    },
];
