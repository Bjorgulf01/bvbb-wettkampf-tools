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

/**
 * Export für netXP und Gastspielerliste (Plan 2c, Task 4; Entwurf 8.10). Alle Namen erfunden.
 * Betreuerin 11 „Training, Tina“ (trainer). Athleten: 1 Ärmel (BER, 100 €), 2 Brandt (BRA, Absage 50 €), 3 Clausen (Gast, 20 €),
 * 4 Dorn (BER, noch nicht dabei). Die Uhr steht auf dem 10.03.2026, 12 Uhr in Berlin.
 */
$setup = static function (): object {
    $env = new class (migratedPdo()) {
        public int $now = 1773140400;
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
                ['Content-Type' => 'application/json', 'X-CSRF-Token' => $token], $body === null ? '' : json_encode($body)));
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
            foreach ([TournamentsController::class, TournamentReviewController::class, TournamentExportController::class] as $class) {
                (new $class($this->pdo, $permissions, $guard, fn(): int => $this->now))->routes($router);
            }
            $res = $router->dispatch(Request::fromParts('POST', '/api/auth/test-login', [], ['Content-Type' => 'application/json'], json_encode(['person' => $person])));
            if ($res->status !== 200) {
                throw new RuntimeException('Anmeldung fehlgeschlagen: ' . $person);
            }
            return [$router, $res->body['csrf']];
        }

        public function export(string $kind = 'netxp', string $person = 'pruefer'): Response
        {
            return $this->send($person, 'POST', '/exports', ['kind' => $kind]);
        }

        public function stored(): int
        {
            return (int) $this->pdo->query('SELECT COUNT(*) FROM tournament_exports')->fetchColumn();
        }

        /** @return array<int, int> Zeile im Turnier je Spieler */
        public function rowIds(): array
        {
            return $this->pdo->query('SELECT player_id, id FROM tournament_participants')->fetchAll(PDO::FETCH_KEY_PAIR);
        }

        /** @return list<array{0: string, 1: string, 2: ?int, 3: ?int}> */
        public function changes(string $person = 'pruefer'): array
        {
            return array_map(static fn(array $c): array => [$c['kind'], $c['name'], $c['old_cents'], $c['new_cents']], $this->send($person, 'GET')->body['export_changes']);
        }
    };
    $pdo = $env->pdo;
    $pdo->exec("INSERT INTO clubs (id, member_no, name, short, state) VALUES (1, '08-0001', 'SV Übungsheim', 'SVÜ', 'BER'), (2, '08-0002', 'BC Musterstadt', 'BCM', 'BRA')");
    $pdo->exec("INSERT INTO players (id, last_name, first_name, club_id, club_name, birth_year, nuliga_id) VALUES
        (1, 'Ärmel', 'Ada', 1, 'SV Übungsheim', 2013, '08-000001'), (2, 'Brandt', 'Ben', 2, 'BC Musterstadt', 2014, NULL),
        (3, 'Clausen', 'Cleo', NULL, 'TV Anderswo', 2012, NULL), (4, 'Dorn', 'Dana', 1, 'SV Übungsheim', 2013, NULL)");
    $env->send('trainer', 'GET', '/api/tournaments');
    $pdo->exec("INSERT INTO coaches (id, last_name, first_name, user_id) SELECT 11, 'Training', 'Tina', id FROM users WHERE subject = 'test:trainer'");
    $res = $env->send('trainer', 'POST', '/api/tournaments', ['title' => 'Übungs-Cup', 'place' => 'Musterstadt',
        'start_date' => '2026-02-27', 'end_date' => '2026-03-01', 'base_fee_cents' => 10000]);
    assertSame(201, $res->status);
    $env->base = '/api/tournaments/' . $res->body['id'];
    foreach ([[1, []], [2, ['fee_case' => 'cancel']], [3, ['fee_case' => 'guest', 'fee_override_cents' => 2000, 'fee_reason' => 'Gast']]] as [$p, $extra]) {
        assertSame(201, $env->send('trainer', 'POST', '/participants', ['player_id' => $p] + $extra)->status);
    }
    return $env;
};

return [
    'Export: Datei, gespeichert mit Zeitpunkt und Person' => function () use ($setup): void {
        $env = $setup();
        $b = $env->send('trainer', 'GET')->body;
        assertSame([[], []], [$b['exports'], $b['export_changes']]);
        $res = $env->export();
        assertSame([200, 'netXP_2026-02-27_Musterstadt.csv'], [$res->status, $res->body['filename']]);
        assertSame("\xEF\xBB\xBFName;SpielerID;Verein;Konkurrenzen;Total;Vereinsmatching.Verein;Vereinsmatching.Vereins ID\r\n"
            . "Ärmel, Ada;08-000001;SV Übungsheim;Übungs-Cup Musterstadt 27.02.–01.03.2026;100,00;SV Übungsheim;08-0001\r\n"
            . "Brandt, Ben;;BC Musterstadt;Übungs-Cup Musterstadt 27.02.–01.03.2026 (Absage);50,00;BC Musterstadt;08-0002\r\n", $res->body['csv']);
        $res = $env->export('guests', 'admin');
        assertSame('Gastspieler_2026-02-27_Musterstadt.csv', $res->body['filename']);
        assertTrue(str_ends_with($res->body['csv'], "\r\nClausen, Cleo;;TV Anderswo;Übungs-Cup Musterstadt 27.02.–01.03.2026 (anderer Landesverband);20,00;TV Anderswo;\r\n"));
        $env->now += 3600;
        $env->export('netxp', 'admin');
        $b = $env->send('trainer', 'GET')->body;
        assertSame([['kind' => 'netxp', 'at' => '2026-03-10T12:00:00Z', 'by_name' => 'Ada Verwaltung'],
            ['kind' => 'guests', 'at' => '2026-03-10T11:00:00Z', 'by_name' => 'Ada Verwaltung']], $b['exports'], 'je Art der letzte');
        assertSame([[], 3], [$b['export_changes'], $env->stored()]);
    },
    'Rechte, Status und ungültige Werte' => function () use ($setup): void {
        $env = $setup();
        foreach (['trainer' => 403, 'trainer-leitung' => 404, 'kaderpflege' => 404, 'basis' => 404, 'ohne-rolle' => 404] as $person => $status) {
            assertSame($status, $env->export('netxp', $person)->status, $person);
        }
        $env->pdo->exec("INSERT INTO coaches (id, last_name, first_name, user_id) SELECT 13, 'Leitung', 'Lena', id FROM users WHERE subject = 'test:trainer-leitung'");
        $env->pdo->exec('INSERT INTO tournament_coaches (tournament_id, coach_id) SELECT id, 13 FROM tournaments');
        assertSame(403, $env->export('netxp', 'trainer-leitung')->status, 'verantwortliche Trainerin als Betreuerin');
        foreach ([['kind' => 'alles'], ['kind' => null], ['kind' => ['netxp']]] as $body) {
            assertSame(422, $env->send('pruefer', 'POST', '/exports', $body)->status);
        }
        assertSame(422, $env->send('pruefer', 'POST', '/exports')->status, 'ohne Inhalt');
        $res = $env->send('pruefer', 'POST', '/exports', ['kind' => 'netxp', 'rows' => []]);
        assertSame([403, ['rows']], [$res->status, $res->body['fields']]);
        $now = $env->now;
        $env->now = 1771588800; // 20.02.2026
        $env->pdo->exec("UPDATE tournaments SET status = 'planning'");
        assertSame([409, 'wrong_status'], [($res = $env->export())->status, $res->body['error']]);
        assertSame(403, $env->export('netxp', 'trainer')->status);
        $env->now = $now;
        assertSame(0, $env->stored());
        foreach (['review', 'checked'] as $status) {
            $env->pdo->exec("UPDATE tournaments SET status = '$status'");
            foreach (['pruefer', 'admin'] as $person) {
                assertSame(200, $env->export('netxp', $person)->status, "$status $person");
            }
        }
    },
    'Nichts zu exportieren: 409 empty' => function () use ($setup): void {
        $env = $setup();
        $env->pdo->exec("DELETE FROM tournament_participants WHERE fee_case = 'guest'");
        assertSame([409, 'empty'], [($res = $env->export('guests'))->status, $res->body['error']]);
        $env->pdo->exec('UPDATE tournament_participants SET fee_cents = 0');
        assertSame([409, 'empty'], [($res = $env->export())->status, $res->body['error']]);
        assertSame(0, $env->stored());
    },
    'Vereinsnummer fehlt: 409 mit Vereinen und Athleten, nichts gespeichert' => function () use ($setup): void {
        $env = $setup();
        $env->pdo->exec('UPDATE clubs SET member_no = NULL WHERE id = 1');
        $env->pdo->exec('UPDATE players SET club_id = NULL WHERE id = 2'); // abgesagt, ohne Verein der Liste
        $env->send('trainer', 'POST', '/participants', ['player_id' => 4]);
        $res = $env->export();
        assertSame([409, ['error' => 'member_no_missing', 'clubs' => ['SV Übungsheim'], 'athletes' => ['Brandt, Ben']]], [$res->status, $res->body]);
        assertSame(0, $env->stored());
        assertSame(200, $env->export('guests')->status, 'die Gastspielerliste braucht keine Nummer');
        // Wer nichts zahlt, steht nicht in der Datei und hält sie nicht auf.
        $env->pdo->exec('UPDATE tournament_participants SET fee_cents = 0 WHERE player_id IN (1, 4)');
        assertSame([[], ['Brandt, Ben']], [($b = $env->export()->body)['clubs'], $b['athletes']]);
    },
    'Nummer nach dem Einfrieren ergänzt' => function () use ($setup): void {
        $env = $setup();
        $env->pdo->exec('UPDATE clubs SET member_no = NULL WHERE id = 1');
        assertSame('review', $env->send('trainer', 'PUT', '/coaches/11/confirmation', ['confirmation' => 'submitted'])->body['status']);
        $res = $env->export();
        assertSame([409, ['SV Übungsheim'], []], [$res->status, $res->body['clubs'], $res->body['athletes']]);
        $env->pdo->exec("UPDATE clubs SET member_no = '08-0077' WHERE id = 1");
        $env->pdo->exec("UPDATE clubs SET member_no = '08-0099' WHERE id = 2");
        $env->pdo->exec("UPDATE players SET last_name = 'Zander', club_id = 2 WHERE id = 1");
        $csv = $env->export()->body['csv'];
        assertTrue(str_contains($csv, "\r\nÄrmel, Ada;08-000001;SV Übungsheim;"), 'eingefrorener Name und Verein');
        assertTrue(str_contains($csv, ';SV Übungsheim;08-0077'), 'nachgetragene Nummer');
        assertTrue(str_contains($csv, ';BC Musterstadt;08-0099'), 'eine berichtigte Nummer gilt auch');
        $env->pdo->exec('UPDATE clubs SET member_no = NULL WHERE id = 2');
        assertTrue(str_contains($env->export()->body['csv'], ';BC Musterstadt;08-0002'), 'keine jetzige Nummer: die eingefrorene');
    },
    'Änderungen nach dem Export' => function () use ($setup): void {
        $env = $setup();
        $env->export();
        $rows = $env->rowIds();
        $env->send('trainer', 'PUT', "/participants/$rows[1]", ['fee_case' => 'sibling']);
        $env->send('trainer', 'DELETE', "/participants/$rows[2]");
        $env->send('trainer', 'POST', '/participants', ['player_id' => 4]);
        $expected = [['netxp', 'Ärmel, Ada', 10000, 7500], ['netxp', 'Brandt, Ben', 5000, null], ['netxp', 'Dorn, Dana', null, 10000]];
        foreach (['pruefer', 'trainer', 'admin'] as $person) {
            assertSame($expected, $env->changes($person), $person);
        }
        $env->export();
        assertSame([], $env->changes(), 'neuer Export leert die Liste');
    },
    'Änderung nur am Gast erscheint nur bei guests' => function () use ($setup): void {
        $env = $setup();
        $env->export();
        $gast = $env->rowIds()[3];
        $change = static fn(int $cents) => assertSame(200, $env->send('trainer', 'PUT', "/participants/$gast", ['fee_override_cents' => $cents])->status);
        $change(2500);
        assertSame([], $env->changes(), 'Gäste noch nicht exportiert');
        $env->export('guests');
        $change(3000);
        assertSame([['guests', 'Clausen, Cleo', 2500, 3000]], $env->changes());
        assertSame(200, $env->send('trainer', 'PUT', "/participants/$gast", ['fee_case' => 'normal', 'fee_override_cents' => null, 'fee_reason' => null])->status);
        assertSame([['netxp', 'Clausen, Cleo', null, 10000], ['guests', 'Clausen, Cleo', 2500, null]], $env->changes());
    },
    'Protokoll: nur Art und Anzahl' => function () use ($setup): void {
        $env = $setup();
        $env->export();
        $env->export('guests');
        assertSame([['tournament', 'netxp, 2 rows'], ['tournament', 'guests, 1 rows']], array_map('array_values',
            $env->pdo->query("SELECT object_type, summary FROM audit_log WHERE action = 'export' ORDER BY id")->fetchAll(PDO::FETCH_ASSOC)));
    },
    'Nach dem Einfrieren umbenannt, der alte Name gehört einem anderen Verein' => function () use ($setup): void {
        $env = $setup();
        $env->pdo->exec('UPDATE clubs SET member_no = NULL WHERE id = 1');
        $env->send('trainer', 'PUT', '/coaches/11/confirmation', ['confirmation' => 'submitted']);
        $env->pdo->exec("UPDATE clubs SET name = 'SV Neu', member_no = '08-0077' WHERE id = 1");
        $env->pdo->exec("INSERT INTO clubs (id, member_no, name, state) VALUES (3, '08-0050', 'SV Übungsheim', 'BER')");
        $res = $env->export();
        assertSame(200, $res->status);
        assertTrue(str_contains($res->body['csv'], ';SV Übungsheim;08-0077'), 'Nummer des gemeinten Vereins');
        $env->pdo->exec("UPDATE clubs SET member_no = '08-0078' WHERE id = 1");
        assertSame([['netxp', 'Ärmel, Ada', 10000, 10000]], $env->changes(), 'Berichtigung wird gemeldet');
    },
    'Exportiertes Turnier lässt sich nicht mehr löschen' => function () use ($setup): void {
        $env = $setup();
        $later = static fn() => assertSame(200, $env->send('trainer', 'PUT', '', ['end_date' => '2026-03-20'])->status);
        $env->export();
        $later();
        foreach (['trainer', 'admin'] as $person) {
            $b = $env->send($person, 'GET')->body;
            assertSame(['planning', false], [$b['tournament']['status'], $b['can']['delete']], $person);
            assertSame(403, $env->send($person, 'DELETE')->status, $person);
        }
        $env->pdo->exec('DELETE FROM tournament_exports');
        assertSame(true, $env->send('trainer', 'GET')->body['can']['delete'], 'ohne Export wie bisher');
        assertSame(200, $env->send('trainer', 'DELETE')->status);
    },
    'Vereinswechsel und berichtigte Nummer nach dem Export' => function () use ($setup): void {
        $env = $setup();
        $clubs = static fn(): array => array_map(static fn(array $c): array => [$c['name'], $c['old_club'], $c['new_club'], $c['old_member_no'], $c['new_member_no']],
            $env->send('trainer', 'GET')->body['export_changes']);
        $env->export();
        $env->pdo->exec('UPDATE players SET club_id = 2 WHERE id = 1');
        assertSame([['Ärmel, Ada', 'SV Übungsheim', 'BC Musterstadt', '08-0001', '08-0002']], $clubs());
        $env->export();
        assertSame([], $clubs());
        $env->send('trainer', 'PUT', '/coaches/11/confirmation', ['confirmation' => 'submitted']);
        $env->pdo->exec('UPDATE players SET club_id = 1');
        assertSame([], $clubs(), 'eingefroren: ein späterer Vereinswechsel zählt nicht');
        $env->pdo->exec("UPDATE clubs SET member_no = '08-0022' WHERE id = 2");
        assertSame([['Ärmel, Ada', 'BC Musterstadt', 'BC Musterstadt', '08-0002', '08-0022'], ['Brandt, Ben', 'BC Musterstadt', 'BC Musterstadt', '08-0002', '08-0022']], $clubs());
        $env->export();
        assertSame([], $clubs(), 'neuer Export enthält die berichtigte Nummer');
    },
    'Liste leer geworden: neuer Export leert den Hinweis' => function () use ($setup): void {
        $env = $setup();
        $env->export('guests');
        $env->send('trainer', 'DELETE', '/participants/' . $env->rowIds()[3]);
        assertSame([['guests', 'Clausen, Cleo', 2000, null]], $env->changes());
        $res = $env->export('guests');
        assertSame([200, 1], [$res->status, substr_count($res->body['csv'], "\r\n")], 'nur die Kopfzeile');
        assertSame([], $env->changes());
    },
    'Hinweis bleibt nach Prüfen und Wiederöffnen, Teilnahme zählt auch bei gleichem Betrag' => function () use ($setup): void {
        $env = $setup();
        $env->export();
        $env->send('trainer', 'PUT', '/coaches/11/confirmation', ['confirmation' => 'submitted']);
        assertSame([200, 200], [$env->send('pruefer', 'POST', '/check')->status, $env->send('pruefer', 'POST', '/reopen', ['comment' => 'Korrektur'])->status]);
        assertSame([], $env->changes(), 'Einfrieren und Status ändern nichts');
        $rows = $env->rowIds();
        assertSame(200, $env->send('trainer', 'PUT', "/participants/$rows[1]", ['fee_case' => 'cancel', 'fee_override_cents' => 10000, 'fee_reason' => 'Stornokosten'])->status);
        $change = $env->send('trainer', 'GET')->body['export_changes'][0];
        assertSame([10000, 10000, true, false], [$change['old_cents'], $change['new_cents'], $change['old_attended'], $change['new_attended']]);
    },
    'Export wartet auf eine laufende Änderung' => function () use ($setup): void {
        $env = $setup();
        $env->send('pruefer', 'GET');
        $other = testConnection();
        $env->pdo->exec('SET SESSION innodb_lock_wait_timeout = 1');
        $env->quiet = true;
        $other->beginTransaction();
        (new TournamentRepo($other))->lock((int) basename($env->base));
        try {
            assertSame(500, $env->export()->status);
        } finally {
            $other->rollBack();
            $env->pdo->exec('SET SESSION innodb_lock_wait_timeout = DEFAULT');
        }
        assertSame(0, $env->stored());
        assertSame(200, $env->export()->status, 'danach geht es');
    },
];
