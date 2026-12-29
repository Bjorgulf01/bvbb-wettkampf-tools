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
 * Abrechnung, Vorschuss und Zuschuss über die Schnittstelle (Plan 2b, Task 3). Alle Namen erfunden.
 *  Vereine 1 SVBB, 2 SG EBT, 3 SC Siemensstadt (alle BER), 4 BC Potsdam (BRA)
 *  Spieler 1 bis 9 wie im Abnahmefall Friedrichsdorf (Design 9), Spieler 10 ohne Vereinszuordnung
 *  Betreuer 21 „Strößel, Maja“ (Konto trainer), 22 „Glimmer, Jost“ (Konto trainer-kaderpflege), 23 „Frei, Ulla“ (ohne Konto)
 * ->friedrichsdorf() baut den Abnahmefall auf: Strößel legt an und trägt ein, Glimmer verauslagt 5,20 €.
 */
$setup = static function (): object {
    $pdo = migratedPdo();
    $pdo->exec("INSERT INTO clubs (id, member_no, name, short, state) VALUES
        (1, '08-0001', 'SV Berliner Brauereien', 'SVBB', 'BER'),
        (2, '08-0002', 'SG EBT Berlin', 'SG EBT', 'BER'),
        (3, '08-0003', 'SC Siemensstadt', 'SCS', 'BER'),
        (4, '08-0004', 'BC Potsdam', 'BCP', 'BRA')");
    $pdo->exec("INSERT INTO players (id, last_name, first_name, club_id, club_name, gender, birth_year) VALUES
        (1, 'Albers', 'Ada', 1, 'SV Berliner Brauereien', 'w', 2015),
        (2, 'Brandt', 'Ben', 2, 'SG EBT Berlin', 'm', 2014),
        (3, 'Clausen', 'Cleo', 3, 'SC Siemensstadt', 'w', 2015),
        (4, 'Dorn', 'Dana', 4, 'BC Potsdam', 'w', 2014),
        (5, 'Eckert', 'Emil', 1, 'SV Berliner Brauereien', 'm', 2015),
        (6, 'Fuchs', 'Fiona', 2, 'SG EBT Berlin', 'w', 2016),
        (7, 'Groß', 'Gustav', 1, 'SV Berliner Brauereien', 'm', 2014),
        (8, 'Hahn', 'Hanna', 2, 'SG EBT Berlin', 'w', 2015),
        (9, 'Iske', 'Ida', 3, 'SC Siemensstadt', 'w', 2014),
        (10, 'Jäger', 'Jonas', NULL, 'Neuer Verein e.V.', 'm', 2015)");

    $env = new class ($pdo) {
        public int $tournament = 0;

        public function __construct(public PDO $pdo)
        {
        }

        /** Router mit eigener Sitzung, angemeldet als $person. Liefert [Router, CSRF-Token]. */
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

        public function send(string $person, string $method, string $path, $body = null): Response
        {
            [$router, $token] = $this->as($person);
            return $router->dispatch(Request::fromParts($method, $path, [], [
                'Content-Type' => 'application/json',
                'X-CSRF-Token' => $token,
            ], $body === null ? '' : json_encode($body)));
        }

        public function get(string $person, string $path): Response
        {
            [$router] = $this->as($person);
            return $router->dispatch(new Request('GET', $path, []));
        }

        /** Neues Turnier als $person, liefert die ID. */
        public function create(string $person, string $title = 'A-RLT U11/U13'): int
        {
            $res = $this->send($person, 'POST', '/api/tournaments', ['title' => $title, 'place' => 'Friedrichsdorf',
                'start_date' => '2026-02-27', 'end_date' => '2026-03-01', 'base_fee_cents' => 15000, 'account' => 'Wettkämpfe BER/BRA']);
            if ($res->status !== 201) {
                throw new RuntimeException('Turnier nicht angelegt: ' . json_encode($res->body));
            }
            return $res->body['id'];
        }

        public function add(int $tournament, array $body): void
        {
            $res = $this->send('trainer', 'POST', "/api/tournaments/$tournament/participants", $body);
            if ($res->status !== 201) {
                throw new RuntimeException('Athlet nicht hinzugefügt: ' . json_encode($res->body));
            }
        }

        /** Abnahmefall Friedrichsdorf (Design 9). */
        public function friedrichsdorf(): int
        {
            $id = $this->create('trainer');
            $this->tournament = $id;
            assertSame(200, $this->send('trainer', 'PUT', "/api/tournaments/$id/coaches", ['coach_ids' => [21, 22]])->status);
            foreach ([1, 2, 3, 4] as $p) {
                $this->add($id, ['player_id' => $p]); // 3× normal BER, 1× normal BRA
            }
            foreach ([[5, 3000], [6, 2250]] as [$p, $cents]) {
                $this->add($id, ['player_id' => $p, 'fee_case' => 'special', 'fee_override_cents' => $cents, 'fee_reason' => 'nur Teilnahme an einem Tag']);
            }
            foreach ([7, 8] as $p) {
                $this->add($id, ['player_id' => $p, 'fee_case' => 'special', 'fee_override_cents' => 7500, 'fee_reason' => 'nachgerückt, nur ein Tag Hotel']);
            }
            $this->add($id, ['player_id' => 9, 'fee_case' => 'cancel', 'fee_override_cents' => 4100, 'fee_reason' => 'Stornokosten']);
            $card = [
                ['Unterkunft', 83200], ['Reisekosten', 17560], ['Reisekosten', 18085], ['Reisekosten', 2740],
                ['Verpflegung', 400], ['Verpflegung', 9660], ['Verpflegung', 10442], ['Verpflegung', 490],
                ['Verpflegung', 274], ['Verpflegung', 365], ['Verpflegung', 1355], ['Verpflegung', 770],
            ];
            foreach ($card as [$item, $cents]) {
                $res = $this->send('trainer', 'POST', "/api/tournaments/$id/expenses",
                    ['cost_item' => $item, 'description' => $item, 'amount_cents' => $cents, 'payer_coach_id' => null]);
                assertSame(201, $res->status, json_encode($res->body));
            }
            $res = $this->send('trainer-kaderpflege', 'POST', "/api/tournaments/$id/expenses",
                ['cost_item' => 'Reisekosten', 'description' => 'Handyticket', 'amount_cents' => 520, 'payer_coach_id' => 22]);
            assertSame(201, $res->status, json_encode($res->body));
            return $id;
        }
    };
    $env->as('trainer');
    $env->as('trainer-kaderpflege');
    $a = $env->userId('trainer');
    $b = $env->userId('trainer-kaderpflege');
    $pdo->exec("INSERT INTO coaches (id, last_name, first_name, user_id, active) VALUES
        (21, 'Strößel', 'Maja', $a, 1), (22, 'Glimmer', 'Jost', $b, 1), (23, 'Frei', 'Ulla', NULL, 1)");
    return $env;
};

$expected = [
    'heads' => ['ber' => 7, 'bra' => 1, 'total' => 8, 'cancelled' => 1, 'guests' => 0, 'no_state' => 0],
    'expenses' => ['total' => 145861, 'card' => 145341],
    'income' => ['fees' => 84350, 'other' => 0, 'total' => 84350],
    'subsidy_cents' => 61511,
    'mode' => 'split',
    'split' => [
        'expenses' => ['total' => 145861, 'ber' => 127628, 'bra' => 18233],
        'income' => ['total' => 84350, 'ber' => 73806, 'bra' => 10544],
        'subsidy' => ['total' => 61511, 'ber' => 53822, 'bra' => 7689],
    ],
    'reimbursements' => [
        ['coach_id' => 22, 'name' => 'Glimmer, Jost', 'is_coach' => true, 'expenses_cents' => 520, 'advance_cents' => 0, 'balance_cents' => 520],
        ['coach_id' => 21, 'name' => 'Strößel, Maja', 'is_coach' => true, 'expenses_cents' => 0, 'advance_cents' => 0, 'balance_cents' => 0],
    ],
];

return [
    'Abnahme Friedrichsdorf: settlement mit den Referenzwerten (Design 9)' => function () use ($setup, $expected): void {
        $env = $setup();
        $id = $env->friedrichsdorf();
        $res = $env->get('trainer', "/api/tournaments/$id");
        assertSame(200, $res->status);
        assertSame($expected, $res->body['settlement']);
        assertSame([], $res->body['warnings']);
        assertSame([[22, 0, null], [21, 0, null]], array_map(fn($c) => [$c['coach_id'], $c['advance_cents'], $c['confirmed_at']],
            $res->body['tournament']['coaches']));
        assertSame($expected, $env->get('pruefer', "/api/tournaments/$id")->body['settlement'], 'pruefer sieht dieselben Werte');
    },
    'Übersicht: subsidy_cents je sichtbarem Turnier' => function () use ($setup): void {
        $env = $setup();
        $id = $env->friedrichsdorf();
        $other = $env->create('admin', 'Fremdes Turnier');
        $list = $env->get('trainer', '/api/tournaments')->body['tournaments'];
        assertSame([[$id, 61511]], array_map(fn($t) => [$t['id'], $t['subsidy_cents']], $list), 'nur sichtbare');
        $list = $env->get('admin', '/api/tournaments')->body['tournaments'];
        $by = array_column($list, 'subsidy_cents', 'id');
        assertSame([61511, 0], [$by[$id], $by[$other]]);
    },
    'Vorschuss: eigener 200, fremder 403, admin für alle (Review Focus 4)' => function () use ($setup): void {
        $env = $setup();
        $id = $env->friedrichsdorf();
        $res = $env->send('trainer', 'PUT', "/api/tournaments/$id/coaches/21", ['advance_cents' => 10000]);
        assertSame(200, $res->status, json_encode($res->body));
        assertSame(['coach_id' => 21, 'last_name' => 'Strößel', 'first_name' => 'Maja', 'active' => true, 'is_me' => true,
            'advance_cents' => 10000, 'confirmed_at' => null, 'confirmation' => null, 'confirmed_by_name' => null, 'can_confirm' => []], $res->body['coach']);
        $r = array_column($env->get('trainer', "/api/tournaments/$id")->body['settlement']['reimbursements'], null, 'coach_id');
        assertSame([0, 10000, -10000], [$r[21]['expenses_cents'], $r[21]['advance_cents'], $r[21]['balance_cents']], 'Rückzahlung an den Verband');
        $res = $env->send('trainer', 'PUT', "/api/tournaments/$id/coaches/22", ['advance_cents' => 300]);
        assertSame(403, $res->status, 'fremder Vorschuss');
        $res = $env->send('admin', 'PUT', "/api/tournaments/$id/coaches/22", ['advance_cents' => 300]);
        assertSame([200, 300, false], [$res->status, $res->body['coach']['advance_cents'], $res->body['coach']['is_me']]);
        $r = array_column($env->get('admin', "/api/tournaments/$id")->body['settlement']['reimbursements'], null, 'coach_id');
        assertSame(220, $r[22]['balance_cents']);
        $log = $env->pdo->query("SELECT object_type, object_id, summary FROM audit_log WHERE action = 'advance' ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
        assertSame([['tournament', $id, 'fields: advance_cents'], ['tournament', $id, 'fields: advance_cents']],
            array_map(fn($l) => [$l['object_type'], (int) $l['object_id'], $l['summary']], $log));
        assertSame(200, $env->send('admin', 'PUT', "/api/tournaments/$id/coaches/22", ['advance_cents' => 300])->status, 'unverändert');
        assertSame(2, (int) $env->pdo->query("SELECT COUNT(*) FROM audit_log WHERE action = 'advance'")->fetchColumn(), 'kein Protokoll ohne Änderung');
    },
    'Vorschuss: Werte 422, fremde Felder 403, fremder Betreuer 404, kein Zugriff 404' => function () use ($setup): void {
        $env = $setup();
        $id = $env->friedrichsdorf();
        foreach ([-1, '100', 10_000_001, 1.5, null] as $bad) {
            $res = $env->send('trainer', 'PUT', "/api/tournaments/$id/coaches/21", ['advance_cents' => $bad]);
            assertSame([422, ['advance_cents']], [$res->status, $res->body['fields'] ?? null], json_encode($bad));
        }
        assertSame(200, $env->send('trainer', 'PUT', "/api/tournaments/$id/coaches/21", ['advance_cents' => 10_000_000])->status, 'Obergrenze erlaubt');
        $res = $env->send('trainer', 'PUT', "/api/tournaments/$id/coaches/21", ['advance_cents' => 1, 'confirmed_at' => '2026-03-02']);
        assertSame([403, ['confirmed_at']], [$res->status, $res->body['fields']]);
        assertSame(422, $env->send('trainer', 'PUT', "/api/tournaments/$id/coaches/21", [])->status, 'leerer Body');
        assertSame(404, $env->send('admin', 'PUT', "/api/tournaments/$id/coaches/23", ['advance_cents' => 1])->status, 'nicht im Turnier');
        assertSame(404, $env->send('admin', 'PUT', "/api/tournaments/$id/coaches/999", ['advance_cents' => 1])->status, 'unbekannt');
        $other = $env->create('admin', 'Fremdes Turnier');
        $env->send('admin', 'PUT', "/api/tournaments/$other/coaches", ['coach_ids' => [23]]);
        assertSame(404, $env->send('trainer', 'PUT', "/api/tournaments/$other/coaches/23", ['advance_cents' => 1])->status, 'Trainer ohne Zugriff');
        assertSame(403, $env->send('pruefer', 'PUT', "/api/tournaments/$id/coaches/21", ['advance_cents' => 1])->status, 'pruefer nur lesend');
        $env->pdo->exec("UPDATE tournaments SET status = 'review' WHERE id = $id");
        assertSame(403, $env->send('admin', 'PUT', "/api/tournaments/$id/coaches/21", ['advance_cents' => 1])->status, 'gesperrt');
        assertSame(10_000_000, (int) $env->pdo->query("SELECT advance_cents FROM tournament_coaches WHERE coach_id = 21")->fetchColumn());
    },
    'Zahler, der kein Betreuer mehr ist, bleibt in den Erstattungen (Review Focus 3)' => function () use ($setup): void {
        $env = $setup();
        $id = $env->friedrichsdorf();
        assertSame(200, $env->send('admin', 'PUT', "/api/tournaments/$id/coaches", ['coach_ids' => [21]])->status);
        $body = $env->get('admin', "/api/tournaments/$id")->body;
        assertSame(13, count($body['tournament']['expenses']), 'Ausgabe bleibt');
        assertSame([
            ['coach_id' => 22, 'name' => 'Glimmer, Jost', 'is_coach' => false, 'expenses_cents' => 520, 'advance_cents' => 0, 'balance_cents' => 520],
            ['coach_id' => 21, 'name' => 'Strößel, Maja', 'is_coach' => true, 'expenses_cents' => 0, 'advance_cents' => 0, 'balance_cents' => 0],
        ], $body['settlement']['reimbursements']);
    },
    'Betreuer mit Vorschuss lässt sich nicht entfernen: 409 advance_set (Entscheidung Projektinhaber 02.12.2026)' => function () use ($setup): void {
        $env = $setup();
        $id = $env->friedrichsdorf();
        assertSame(200, $env->send('admin', 'PUT', "/api/tournaments/$id/coaches/22", ['advance_cents' => 300])->status);
        $res = $env->send('admin', 'PUT', "/api/tournaments/$id/coaches", ['coach_ids' => [21]]);
        assertSame([409, ['error' => 'advance_set', 'coach_ids' => [22]]], [$res->status, $res->body]);
        assertSame([21, 22], array_map('intval', $env->pdo->query("SELECT coach_id FROM tournament_coaches WHERE tournament_id = $id ORDER BY coach_id")->fetchAll(PDO::FETCH_COLUMN)));
        $r = array_column($env->get('admin', "/api/tournaments/$id")->body['settlement']['reimbursements'], null, 'coach_id');
        assertSame([true, 300, 220], [$r[22]['is_coach'], $r[22]['advance_cents'], $r[22]['balance_cents']], 'Vorschuss bleibt');
        assertSame(200, $env->send('admin', 'PUT', "/api/tournaments/$id/coaches", ['coach_ids' => [21, 22, 23]])->status, 'Hinzufügen geht weiter');
        assertSame(200, $env->send('admin', 'PUT', "/api/tournaments/$id/coaches/22", ['advance_cents' => 0])->status);
        assertSame(200, $env->send('admin', 'PUT', "/api/tournaments/$id/coaches", ['coach_ids' => [21]])->status, 'ohne Vorschuss entfernbar');
    },
    'kein zählender Kopf: split null, Status 200 (Review Focus 2)' => function () use ($setup): void {
        $env = $setup();
        $id = $env->create('trainer');
        $env->add($id, ['player_id' => 1, 'fee_case' => 'cancel']);
        $res = $env->get('trainer', "/api/tournaments/$id");
        assertSame(200, $res->status);
        assertSame(null, $res->body['settlement']['split']);
        assertSame(['ber' => 0, 'bra' => 0, 'total' => 0, 'cancelled' => 1, 'guests' => 0, 'no_state' => 0], $res->body['settlement']['heads']);
        assertSame(-7500, $res->body['settlement']['subsidy_cents']);
    },
    'Warnung no_state für Athleten ohne Vereinszuordnung mit Fall normal' => function () use ($setup): void {
        $env = $setup();
        $id = $env->create('trainer');
        $env->add($id, ['player_id' => 10, 'fee_case' => 'guest', 'fee_override_cents' => 15000, 'fee_reason' => 'Gast']);
        $body = $env->get('trainer', "/api/tournaments/$id")->body;
        assertSame([], $body['warnings'], 'Gast ohne Verein: keine Warnung');
        $pid = $body['tournament']['participants'][0]['id'];
        assertSame(200, $env->send('trainer', 'PUT', "/api/tournaments/$id/participants/$pid", ['fee_case' => 'normal', 'fee_override_cents' => null])->status);
        $body = $env->get('trainer', "/api/tournaments/$id")->body;
        assertSame([['code' => 'no_state', 'detail' => 'Jäger, Jonas']], $body['warnings']);
        assertSame(1, $body['settlement']['heads']['no_state']);
        assertSame(null, $body['settlement']['split']);
    },
    'sonstige Einnahme erhöht income.other und senkt den Zuschuss' => function () use ($setup, $expected): void {
        $env = $setup();
        $id = $env->friedrichsdorf();
        assertSame(201, $env->send('trainer', 'POST', "/api/tournaments/$id/incomes", ['description' => 'Zuschuss Verein', 'amount_cents' => 2000])->status);
        $s = $env->get('trainer', "/api/tournaments/$id")->body['settlement'];
        assertSame(['fees' => 84350, 'other' => 2000, 'total' => 86350], $s['income']);
        assertSame($expected['subsidy_cents'] - 2000, $s['subsidy_cents']);
        assertSame($s['split']['subsidy']['total'], $s['split']['subsidy']['ber'] + $s['split']['subsidy']['bra']);
        assertSame([[$id, 59511]], array_map(fn($t) => [$t['id'], $t['subsidy_cents']], $env->get('trainer', '/api/tournaments')->body['tournaments']));
    },
];
