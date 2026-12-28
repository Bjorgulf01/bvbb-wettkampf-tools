<?php
declare(strict_types=1);

use App\Api\AuthController;
use App\Api\CalendarController;
use App\Api\CalendarImportController;
use App\Auth\AuthGuard;
use App\Auth\Session;
use App\Auth\TestAuthProvider;
use App\Config;
use App\Http\Request;
use App\Http\Response;
use App\Http\Router;
use App\Migrator;
use App\Rbac\Permissions;
use App\Repo\UserRepo;

require_once __DIR__ . '/support/db.php';

/** Stichtag der Tests: 01.03.2027. */
const CALENDAR_NOW = 1803902400;

$setup = static function (): object {
    $pdo = testPdo();
    (new Migrator($pdo, __DIR__ . '/../migrations'))->migrate();

    return new class ($pdo) {
        private array $sessions = [];

        public function __construct(public PDO $pdo)
        {
        }

        /** Anfrage als Testperson, die Anmeldung bleibt je Person bestehen. */
        public function send(string $person, string $method, string $uri, mixed $body = null): Response
        {
            [$router, $token] = $this->sessions[$person] ??= $this->login($person);
            parse_str((string) parse_url($uri, PHP_URL_QUERY), $query);
            return $router->dispatch(Request::fromParts($method, $uri, $query,
                ['Content-Type' => 'application/json', 'X-CSRF-Token' => $token], $body === null ? '' : json_encode($body)));
        }

        /** Datei hochladen; ohne $decisions fehlt das Feld. */
        public function import(string $csv, bool $dryRun, ?array $decisions = null, string $person = 'trainer-leitung'): Response
        {
            return $this->send($person, 'POST', '/api/calendar/import', ['content_base64' => base64_encode($csv), 'dry_run' => $dryRun]
                + ($decisions === null ? [] : ['decisions' => $decisions]));
        }

        private function login(string $person): array
        {
            $store = [];
            $clock = static fn(): int => CALENDAR_NOW;
            $session = new Session($store, static function (): void {
            });
            $users = new UserRepo($this->pdo);
            $guard = new AuthGuard($session, $users, 3600, $clock);
            $router = new Router($guard, static function (string $line): void {
                fwrite(STDERR, $line . "\n");
            });
            (new AuthController($session, $users, $guard, new TestAuthProvider(TestAuthProvider::defaultPersonas()),
                new Config(['env' => 'development', 'test_auth' => true]), $clock))->routes($router);
            $permissions = Permissions::fromDb($this->pdo);
            (new CalendarImportController($this->pdo, $permissions, $guard))->routes($router);
            (new CalendarController($this->pdo, $permissions, $guard, $clock))->routes($router);
            $res = $router->dispatch(Request::fromParts('POST', '/api/auth/test-login', [], ['Content-Type' => 'application/json'], json_encode(['person' => $person])));
            if ($res->status !== 200) {
                throw new RuntimeException('Anmeldung fehlgeschlagen: ' . $person);
            }
            return [$router, $res->body['csrf']];
        }

        public function one(string $sql): mixed
        {
            return $this->pdo->query($sql)->fetchColumn();
        }

        /** Alles, was ein Import ändern könnte. */
        public function snapshot(): string
        {
            $out = [];
            foreach (['calendar_events', 'calendar_event_classes', 'calendar_event_sources', 'calendar_imports', 'calendar_nominations', 'audit_log'] as $t) {
                $out[$t] = $this->pdo->query("SELECT * FROM $t ORDER BY 1, 2")->fetchAll();
            }
            return json_encode($out, JSON_THROW_ON_ERROR);
        }

        /** Turnier aus der Liste, gesucht nach dem Anfang des Namens. */
        public function event(string $title, string $person = 'trainer-leitung'): ?array
        {
            foreach ($this->send($person, 'GET', '/api/calendar/events?year=2027')->body['events'] as $e) {
                if (str_starts_with($e['title'], $title)) {
                    return $e;
                }
            }
            return null;
        }
    };
};

$dbv = (string) file_get_contents(__DIR__ . '/fixtures/calendar/dbv.csv');
$list = (string) file_get_contents(__DIR__ . '/fixtures/calendar/turnierliste.csv');

/** Ersetzt genau eine Stelle, sonst prüfte der Test etwas anderes. */
$replace = static function (string $csv, string $from, string $to): string {
    assertSame(1, substr_count($csv, $from), 'Fundstellen von ' . $from);
    return str_replace($from, $to, $csv);
};
$without = static fn(string $csv, string $part): string => implode("\n", array_filter(explode("\n", $csv), static fn(string $l): bool => !str_contains($l, $part)));

/** Items nach Zeile. */
$byLine = static fn(Response $r): array => array_column($r->body['items'], null, 'line');

return [
    'DBV: Vorschau speichert nichts, Übernehmen legt an, zweiter Import ändert nichts (Review Focus 1)' => function () use ($setup, $dbv): void {
        $env = $setup();
        $env->send('trainer-leitung', 'GET', '/api/calendar/sources');
        $before = $env->snapshot();
        $res = $env->import($dbv, true);
        assertSame(200, $res->status);
        assertSame(['format' => 'DBV-Export', 'source' => 'dbv', 'list_date' => null, 'source_is_new' => false],
            array_intersect_key($res->body, array_flip(['format', 'source', 'list_date', 'source_is_new'])));
        $counts = ['new' => 9, 'updated' => 0, 'unchanged' => 0, 'merged' => 0, 'suspect' => 0, 'skipped' => 1];
        assertSame($counts, $res->body['counts']);
        assertSame('out_of_scope', $res->body['items'][9]['reason']);
        assertSame($before, $env->snapshot());

        $res = $env->import($dbv, false);
        assertSame(200, $res->status);
        assertSame($counts, $res->body['counts']);
        assertTrue(is_int($res->body['items'][0]['event_id']));
        assertSame(9, $env->one('SELECT COUNT(*) FROM calendar_events'));
        assertSame([1, 2, 4, null], array_map(static fn(string $t): ?int => $env->event($t)['priority'],
            ['Muster-Mannschaftsmeisterschaften', '1. Muster-RLT Nord', '1. Muster-RLT Mitte', '12. Int. Muster-Cup']));
        assertSame('source: dbv, created: 9, updated: 0, unchanged: 0, merged: 0, skipped: 1',
            $env->one("SELECT summary FROM audit_log WHERE object_type = 'calendar_import' AND action = 'import'"));

        // Priorität und Vormerkung überstehen den zweiten Import, auch eine auf „offen“ zurückgesetzte.
        $cup = $env->event('12. Int. Muster-Cup');
        $env->pdo->exec("INSERT INTO players (id, last_name, first_name, club_name, gender, birth_year, active) VALUES (1, 'Müßig', 'Lotta', '', 'w', 2013, 1)");
        $env->pdo->exec("INSERT INTO calendar_nominations (event_id, player_id) VALUES ({$cup['id']}, 1)");
        $env->pdo->exec("UPDATE calendar_events SET priority = 3 WHERE id = {$cup['id']}");
        $env->pdo->exec("UPDATE calendar_event_classes SET priority = 1 WHERE event_id = {$cup['id']}");
        $env->pdo->exec("UPDATE calendar_events SET priority = NULL WHERE title = 'Muster-Mannschaftsmeisterschaften U15/U19'");
        $env->pdo->exec("UPDATE calendar_events SET updated_at = '2027-01-01 00:00:00'");
        $res = $env->import($dbv, false);
        assertSame(['new' => 0, 'updated' => 0, 'unchanged' => 9, 'merged' => 0, 'suspect' => 0, 'skipped' => 1], $res->body['counts']);
        assertSame([], $res->body['missing']);
        assertSame(9, $env->one('SELECT COUNT(*) FROM calendar_events'));
        assertSame(1, $env->one('SELECT COUNT(*) FROM calendar_nominations'));
        assertSame(3, $env->event('12. Int. Muster-Cup')['priority']);
        assertSame([['ak' => 'U15', 'disciplines' => 'Einzel/Doppel/Mixed', 'priority' => 1]], $env->event('12. Int. Muster-Cup')['classes']);
        assertSame(null, $env->event('Muster-Mannschaftsmeisterschaften')['priority'], 'bleibt offen');
        assertSame(9, $env->one("SELECT COUNT(*) FROM calendar_events WHERE updated_at = '2027-01-01 00:00:00'"), 'nichts angefasst');
    },
    'DBV: verschoben und später verlinkt, von Hand geändert, fehlend (Review Focus 2)' => function () use ($setup, $dbv, $replace, $without, $byLine): void {
        $env = $setup();
        $env->import($dbv, false);
        $url = 'https://muster.example/tournament/dddddddd-4444-4ddd-8ddd-000000000005';
        $moved = $replace($dbv, '05.06.2027;06.06.2027;2. Muster-RLT Mitte U15/U19;Rangliste;5;DE;;;;;GRM;B;08.05.2027;;',
            '12.06.2027;13.06.2027;2. Muster-RLT Mitte U15/U19;Rangliste;5;DE;;;;;GRM;B;08.05.2027;' . $url . ';');
        $id = $env->event('2. Muster-RLT Mitte')['id'];
        $res = $env->import($moved, false);
        assertSame(1, $res->body['counts']['updated']);
        assertSame(8, $res->body['counts']['unchanged']);
        $item = $byLine($res)[6];
        assertSame($id, $item['event_id']);
        assertSame(['start_date', 'end_date', 'tournament_url'], array_column($item['changes'], 'field'));
        assertSame(['field' => 'start_date', 'old' => '2027-06-05', 'new' => '2027-06-12', 'kept_manual' => false], $item['changes'][0]);
        assertSame('2027-06-12', $env->event('2. Muster-RLT Mitte')['start_date']);
        assertSame('DDDDDDDD-4444-4DDD-8DDD-000000000005', $env->one("SELECT external_id FROM calendar_event_sources WHERE event_id = $id"));

        // Ort von Hand geändert: Der Import lässt ihn stehen und zeigt die Abweichung.
        $cup = $env->event('12. Int. Muster-Cup')['id'];
        assertSame(['id' => $cup, 'changed' => ['place']],
            $env->send('trainer-leitung', 'PUT', "/api/calendar/events/$cup", ['place' => 'Handort', 'country' => 'Deutschland'])->body);
        $res = $env->import($replace($moved, ';DE;Musterstadt;01234;', ';DE;Neustadt;01234;'), false);
        assertSame([['field' => 'place', 'old' => 'Handort', 'new' => 'Neustadt', 'kept_manual' => true]], $byLine($res)[2]['changes']);
        assertSame('Handort', $env->event('12. Int. Muster-Cup')['place']);

        // Ein fehlendes GRM-Turnier wird genannt, das einzige der GRSO nicht. Beide bleiben gespeichert.
        $res = $env->import($without($without($moved, '2. Muster-RLT Mitte'), 'Süd-Ost'), false);
        assertSame([['event_id' => $id, 'title' => '2. Muster-RLT Mitte U15/U19', 'start_date' => '2027-06-12']], $res->body['missing']);
        assertSame(9, $env->one('SELECT COUNT(*) FROM calendar_events'));
    },
    'Turnierliste: Rückfrage, zusammenführen, danach ohne Rückfrage unverändert' => function () use ($setup, $dbv, $list, $byLine): void {
        $env = $setup();
        $env->import($dbv, false);
        $cup = $env->event('12. Int. Muster-Cup')['id'];
        $res = $env->import($list, true);
        assertSame(['new' => 5, 'updated' => 0, 'unchanged' => 0, 'merged' => 0, 'suspect' => 1, 'skipped' => 1], $res->body['counts']);
        assertSame('2026-12-27', $res->body['list_date']);
        assertSame([['event_id' => $cup, 'title' => '12. Int. Muster-Cup U15', 'start_date' => '2027-03-30', 'place' => 'Musterstadt']], $byLine($res)[2]['suspects']);
        assertSame('out_of_scope', $byLine($res)[7]['reason']);
        assertTrue(in_array('missing_class', array_column($res->body['issues'], 'code'), true));

        $before = $env->snapshot();
        $res = $env->import($list, false);
        assertSame([409, ['error' => 'undecided', 'lines' => [2]]], [$res->status, $res->body]);
        $res = $env->import($list, false, [['line' => 2, 'action' => 'merge', 'event_id' => $cup + 1]]);
        assertSame([422, ['error' => 'invalid', 'fields' => ['decisions'], 'lines' => [2]]], [$res->status, $res->body]);
        assertSame($before, $env->snapshot(), 'nichts gespeichert');

        $merge = [['line' => 2, 'action' => 'merge', 'event_id' => $cup]];
        $res = $env->import($list, false, $merge);
        assertSame(200, $res->status);
        assertSame(['new' => 5, 'updated' => 0, 'unchanged' => 0, 'merged' => 1, 'suspect' => 0, 'skipped' => 1], $res->body['counts']);
        $e = $env->event('12. Int. Muster-Cup');
        assertSame([$cup, ['dbv', 'bec'], '2027-03-09'], [$e['id'], $e['sources'], $e['entry_deadline']]);
        $adults = $env->event('Muster International');
        assertSame([5, ['O19']], [$adults['priority'], array_column($adults['classes'], 'ak')]);
        assertSame(true, $env->event('Muster Junior')['cancelled']);

        $env->pdo->exec("UPDATE calendar_events SET priority = 2 WHERE id = {$adults['id']}");
        $res = $env->import($list, false);
        assertSame(['new' => 0, 'updated' => 0, 'unchanged' => 6, 'merged' => 0, 'suspect' => 0, 'skipped' => 1], $res->body['counts']);
        assertSame(2, $env->event('Muster International')['priority']);

        // Der DBV benennt das zusammengeführte Turnier um: Rückfrage statt Doppel, danach wieder ohne Rückfrage.
        $renamed = str_replace('12. Int. Muster-Cup U15', '12. Muster-Pokal U15', $dbv);
        assertSame([409, [2]], [($res = $env->import($renamed, false))->status, $res->body['lines']]);
        $env->import($renamed, false, $merge);
        assertSame([$cup, ['dbv', 'bec']], [$env->event('12. Muster-Pokal')['id'], $env->event('12. Muster-Pokal')['sources']]);
        assertSame(2, $env->one("SELECT COUNT(*) FROM calendar_event_sources WHERE event_id = $cup"));
        assertSame(9, $env->import($renamed, false)->body['counts']['unchanged']);
    },
    'Turnierliste: „ist ein anderes Turnier“ gilt auch beim nächsten Import; neue Quelle; Übersicht der Quellen' => function () use ($setup, $dbv, $list, $replace): void {
        $env = $setup();
        assertSame(['sources' => [['key' => 'dbv', 'last_import' => null], ['key' => 'bec', 'last_import' => null]]],
            $env->send('admin', 'GET', '/api/calendar/sources')->body);
        $env->import($dbv, false);
        assertSame(6, $env->import($list, false, [['line' => 2, 'action' => 'new']])->body['counts']['new']);
        assertSame(15, $env->one('SELECT COUNT(*) FROM calendar_events'));
        $res = $env->import($list, false);
        assertSame([200, 6], [$res->status, $res->body['counts']['unchanged']]);

        $sources = array_column($env->send('admin', 'GET', '/api/calendar/sources')->body['sources'], 'last_import', 'key');
        $last = $sources['bec'];
        assertTrue(preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', $last['at']) === 1);
        unset($last['at']);
        assertSame(['by' => 'Lena Leitung', 'format' => 'BVBB-Turnierliste-1', 'list_date' => '2026-12-27',
            'created' => 0, 'updated' => 0, 'unchanged' => 6, 'merged' => 0, 'skipped' => 1], $last);

        $xyz = str_replace(['1;BEC;', 'CCCCCCCC'], ['1;XYZ;', 'EEEEEEEE'], $list);
        assertSame(true, $env->import($xyz, true)->body['source_is_new']);
    },
    'Falsche Dateien und Anfragen: verständliche Fehler, nie 500, nichts gespeichert (Review Focus 3)' => function () use ($setup, $dbv, $list, $replace): void {
        $env = $setup();
        $env->send('trainer-leitung', 'GET', '/api/calendar/sources');
        $before = $env->snapshot();
        $file = static function (string $bytes) use ($env): array {
            $res = $env->import($bytes, false);
            return [$res->status, $res->body];
        };
        $bad = static fn(string $reason, array $more = []): array => [422, ['error' => 'bad_file', 'reason' => $reason] + $more];
        assertSame($bad('unknown_format'), $file("Name;Vorname;Verein\nMüßig;Lotta;SV Test\n"));
        assertSame($bad('unsupported_version', ['detail' => 'BVBB-Turnierliste-2']), $file(str_replace('Turnierliste-1', 'Turnierliste-2', $list)));
        assertSame($bad('not_csv'), $file("PK\x03\x04abc"));
        assertSame($bad('not_utf8'), $file("Name;Ort\nM\xFCller;X\n"));
        assertSame($bad('empty'), $file(''));
        assertSame($bad('missing_columns', ['columns' => ['Beginn']]), $file($replace($list, ';Beginn;', ';Start;')));
        assertSame([413, ['error' => 'too_large']], $file(str_repeat('x', 2 * 1024 * 1024 + 1)));
        assertSame([413, ['error' => 'too_large']], $file("Name;Ort\n" . str_repeat("a;b\n", 400000)));

        $post = static function (array $body) use ($env): array {
            $res = $env->send('trainer-leitung', 'POST', '/api/calendar/import', $body);
            return [$res->status, $res->body];
        };
        $ok = ['content_base64' => base64_encode($dbv), 'dry_run' => false];
        assertSame([422, ['error' => 'invalid', 'fields' => ['content_base64']]], $post(['content_base64' => '###'] + $ok));
        assertSame([422, ['error' => 'invalid', 'fields' => ['content_base64', 'dry_run']]], $post(['decisions' => []]));
        assertSame([422, ['error' => 'invalid', 'fields' => ['dry_run']]], $post(['dry_run' => 'false'] + $ok));
        assertSame([403, ['error' => 'forbidden', 'fields' => ['priority']]], $post($ok + ['priority' => 1]));
        foreach (['x', [1], [['line' => 2]], [['line' => '2', 'action' => 'new']], [['line' => 2, 'action' => 'merge']],
            [['line' => 2, 'action' => 'delete']], [['line' => 2, 'action' => 'new'], ['line' => 2, 'action' => 'new']]] as $decisions) {
            assertSame([422, ['error' => 'invalid', 'fields' => ['decisions']]], $post($ok + ['decisions' => $decisions]));
        }
        assertSame($before, $env->snapshot());

        // Nicht lesbare Zeilen stehen in den Befunden, der Rest der Datei gilt.
        $res = $env->import($dbv . '01.08.2027;02.08.2027;Zu viele Werte' . str_repeat(';x', 40) . "\n01.02.2027;31.02.2027;Falsches Datum;;;DE" . str_repeat(';', 23) . "\n", true);
        assertSame(['broken_row', 'bad_date'], array_values(array_intersect(array_column($res->body['issues'], 'code'), ['broken_row', 'bad_date'])));
        assertSame(9, $res->body['counts']['new']);
    },
    'Alles oder nichts: Fehler beim Schreiben und gleichzeitiger Import' => function () use ($setup, $dbv): void {
        $env = $setup();
        $env->send('trainer-leitung', 'GET', '/api/calendar/sources');
        $before = $env->snapshot();
        // Das Protokoll wird zuletzt geschrieben. Passt es nicht hinein, sind alle Turniere schon angelegt.
        $env->pdo->exec('ALTER TABLE audit_log MODIFY summary VARCHAR(60) NOT NULL DEFAULT \'\'');
        assertSame(500, $env->import($dbv, false)->status);
        assertSame($before, $env->snapshot());
        $env->pdo->exec('ALTER TABLE audit_log MODIFY summary VARCHAR(500) NOT NULL DEFAULT \'\'');

        $other = App\Db::connect(new Config(['db' => ['dsn' => getenv('TEST_DB_DSN'), 'user' => getenv('TEST_DB_USER'), 'pass' => getenv('TEST_DB_PASS')]]));
        $lock = new App\Repo\CalendarRepo($other);
        assertTrue($lock->lockImport());
        $res = $env->import($dbv, false);
        assertSame([409, ['error' => 'busy']], [$res->status, $res->body]);
        assertSame($before, $env->snapshot());
        $lock->unlockImport();
        assertSame(200, $env->import($dbv, false)->status, 'Sperre nach dem Fehler wieder frei');
    },
    'Rechte: nur lead_coach und admin importieren und ändern, Priorität nur mit Recht sichtbar' => function () use ($setup, $dbv): void {
        $env = $setup();
        $env->import($dbv, false, null, 'admin');
        $id = $env->event('12. Int. Muster-Cup')['id'];
        $new = ['title' => 'X', 'start_date' => '2027-05-01', 'end_date' => '2027-05-01', 'classes' => ['U15']];
        foreach (['trainer', 'pruefer', 'kaderpflege', 'nada', 'basis', 'ohne-rolle'] as $person) {
            foreach ([['GET', '/api/calendar/sources', null], ['POST', '/api/calendar/import', ['content_base64' => '', 'dry_run' => true]],
                ['POST', '/api/calendar/events', $new], ['PUT', "/api/calendar/events/$id", ['place' => 'X']],
                ['DELETE', "/api/calendar/events/$id", null], ['PUT', '/api/calendar/events/999999', ['place' => 'X']]] as [$method, $uri, $body]) {
                $res = $env->send($person, $method, $uri, $body);
                assertSame([403, ['error' => 'forbidden']], [$res->status, $res->body], "$person $method $uri");
            }
        }
        foreach (['trainer' => 200, 'pruefer' => 200, 'kaderpflege' => 200, 'nada' => 403, 'basis' => 403, 'ohne-rolle' => 403] as $person => $status) {
            assertSame($status, $env->send($person, 'GET', '/api/calendar/events?year=2027')->status, $person);
        }
        $e = $env->event('1. Muster-RLT Nord', 'trainer');
        assertSame(2, $e['priority']);
        assertTrue(array_key_exists('priority', $e['classes'][0]));
        $e = $env->event('1. Muster-RLT Nord', 'kaderpflege');
        assertTrue(!array_key_exists('priority', $e) && !array_key_exists('priority', $e['classes'][0]), 'Kaderpflege sieht keine Priorität');
        $res = $env->send('trainer-leitung', 'PUT', "/api/calendar/events/$id", ['priority' => 1, 'place' => 'X']);
        assertSame([403, ['error' => 'forbidden', 'fields' => ['priority']]], [$res->status, $res->body]);
        assertSame('Musterstadt', $env->event('12. Int. Muster-Cup')['place']);
    },
    'Von Hand: anlegen, ändern, löschen' => function () use ($setup, $dbv): void {
        $env = $setup();
        $env->import($dbv, false);
        $send = static fn(string $m, string $u, mixed $b = null): Response => $env->send('trainer-leitung', $m, '/api/calendar/events' . $u, $b);
        assertSame(['title', 'start_date', 'end_date', 'classes'], $send('POST', '', ['place' => 'X'])->body['fields']);
        assertSame(['classes'], $send('POST', '', ['title' => 'X', 'start_date' => '2027-05-01', 'end_date' => '2027-05-01', 'classes' => []])->body['fields']);
        $res = $send('POST', '', ['title' => 'Lehrgang Müggelsee', 'start_date' => '2027-12-30', 'end_date' => '2028-01-02', 'classes' => ['U15', 'U13'], 'place' => 'Köpenick']);
        assertSame(201, $res->status);
        $id = $res->body['id'];
        $e = $env->event('Lehrgang');
        assertSame(['BVBB', ['manual'], null, 'Köpenick', ['U13', 'U15']],
            [$e['organizer'], $e['sources'], $e['priority'], $e['place'], array_column($e['classes'], 'ak')]);
        assertSame([2027], $send('GET', '?year=2027')->body['years']);
        assertSame([], $send('GET', '?year=2028')->body['events']);
        assertSame(10, count($send('GET', '')->body['events']), 'ohne Angabe das laufende Jahr');
        foreach (['?year=27', '?year[]=2027', '?year=abcd'] as $query) {
            assertSame([422, ['error' => 'invalid', 'fields' => ['year']]], [$send('GET', $query)->status, $send('GET', $query)->body]);
        }

        // Priorität je AK und Disziplinen bleiben bei den AK, die bleiben.
        $env->pdo->exec("UPDATE calendar_event_classes SET priority = 1, disciplines = 'Einzel' WHERE event_id = $id AND ak = 'U15'");
        assertSame(['title', 'classes'], $send('PUT', "/$id", ['title' => 'Lehrgang Neu', 'classes' => ['U17', 'U15'], 'cancelled' => false])->body['changed']);
        assertSame([['ak' => 'U15', 'disciplines' => 'Einzel', 'priority' => 1], ['ak' => 'U17', 'disciplines' => null, 'priority' => null]], $env->event('Lehrgang')['classes']);
        assertSame('title,classes', $env->one("SELECT manual_fields FROM calendar_events WHERE id = $id"));
        assertSame([], $send('PUT', "/$id", ['title' => 'Lehrgang Neu'])->body['changed']);
        assertSame(['end_date'], $send('PUT', "/$id", ['end_date' => '2027-12-29'])->body['fields']);
        assertSame(404, $send('PUT', '/999999', ['title' => 'X'])->status);
        assertSame(404, $send('DELETE', '/abc')->status);

        $imported = $env->event('12. Int. Muster-Cup')['id'];
        assertSame([409, ['error' => 'not_deletable']], [$send('DELETE', "/$imported")->status, $send('DELETE', "/$imported")->body]);
        $env->pdo->exec("INSERT INTO players (id, last_name, first_name, club_name, gender, birth_year, active) VALUES (1, 'Müßig', 'Lotta', '', 'w', 2013, 1)");
        $env->pdo->exec("INSERT INTO calendar_nominations (event_id, player_id) VALUES ($id, 1)");
        assertSame(409, $send('DELETE', "/$id")->status, 'mit Vormerkung');
        $env->pdo->exec('DELETE FROM calendar_nominations');
        $env->pdo->exec("INSERT INTO tournaments (id, title, place, start_date, end_date, base_fee_cents, sibling_pct, cancel_pct) VALUES (1, 'X', 'Y', '2027-12-30', '2028-01-02', 0, 0, 0)");
        $env->pdo->exec("UPDATE calendar_events SET tournament_id = 1 WHERE id = $id");
        assertSame(409, $send('DELETE', "/$id")->status, 'mit Abrechnung');
        $env->pdo->exec('DELETE FROM tournaments');
        assertSame([200, ['deleted' => true]], [($res = $send('DELETE', "/$id"))->status, $res->body]);
        assertSame(null, $env->event('Lehrgang'));
        assertSame(['create|fields: title, place, start_date, end_date, classes, organizer', 'update|fields: title, classes', 'delete|calendar_event'],
            $env->pdo->query("SELECT CONCAT(action, '|', summary) FROM audit_log WHERE object_type = 'calendar_event' ORDER BY id")->fetchAll(PDO::FETCH_COLUMN));
    },
];
