<?php
declare(strict_types=1);

use App\Http\Response;

require_once __DIR__ . '/support/calendar.php';

/** Erfundene Athleten: id => Nachname, Vorname, m/w, Jahrgang, Kaderstatus, aktiv. */
const CALENDAR_PLAYERS = [
    1 => ['Ankerlund', 'Zoé', 'w', 2014, 'LK', 1],
    2 => ['Böhmwald', 'Jörg', 'm', 2015, 'SK', 1],
    3 => ['Çelikhain', 'Mia', 'w', 2016, 'LK', 1],
    4 => ['Dornfels', 'Kai', 'm', 2015, 'LK', 0],
    5 => ['Eschgrund', 'Lea', 'w', null, 'LK', 1],
    6 => ['Finkental', 'Tom', 'm', 2009, 'NK2', 1],
    7 => ['Großweiler', 'Ida', 'w', 2010, 'NK1', 1],
    8 => ['Hüttenrauch', 'Max', 'm', 2006, 'LK', 1],
];

$setup = static function (): CalendarTestEnv {
    $env = new CalendarTestEnv(migratedPdo());
    $env->pdo->exec("INSERT INTO clubs (id, name, short, state) VALUES (1, 'SV Musterfeld', 'SVM', 'BER')");
    $player = $env->pdo->prepare("INSERT INTO players (id, last_name, first_name, club_id, club_name, gender, birth_year, list_ak, roster_status, active)
        VALUES (?, ?, ?, 1, 'SV Musterfeld', ?, ?, 'U13', ?, ?)");
    $private = $env->pdo->prepare("INSERT INTO player_private (player_id, birth_date, email1, sportmed_note) VALUES (?, '2001-02-03', 'geheim@example.org', 'Geheimnotiz')");
    foreach (CALENDAR_PLAYERS as $id => [$last, $first, $gender, $year, $status, $active]) {
        $player->execute([$id, $last, $first, $gender, $year, $status, $active]);
        $private->execute([$id]);
    }
    return $env;
};

/** Turnier anlegen; $classes ist eine Liste von AK oder AK => Abweichung der Priorität. */
$event = static function (CalendarTestEnv $env, int $id, string $start, string $end, array $classes, ?int $priority = null): void {
    $env->pdo->prepare("INSERT INTO calendar_events (id, title, start_date, end_date, organizer, priority) VALUES (?, ?, ?, ?, 'BVBB', ?)")
        ->execute([$id, "Turnier $id", $start, $end, $priority]);
    foreach ($classes as $k => $v) {
        $env->pdo->prepare('INSERT INTO calendar_event_classes (event_id, ak, priority) VALUES (?, ?, ?)')
            ->execute(is_int($k) ? [$id, $v, null] : [$id, $k, $v]);
    }
};

/** Turniere der Liste nach id. */
$list = static function (CalendarTestEnv $env, string $query = '?year=2027', string $person = 'trainer-leitung'): array {
    $res = $env->send($person, 'GET', '/api/calendar/events' . $query);
    assertSame(200, $res->status);
    return array_column($res->body['events'], null, 'id');
};
$fit = static fn(array $e): array => [$e['fit_own'], $e['fit_up']];
$athletes = static fn(CalendarTestEnv $env, int $id, string $person = 'trainer'): array => $env->send($person, 'GET', "/api/calendar/events/$id/athletes")->body;
$ids = static fn(array $players): array => array_column($players, 'player_id');
$nominate = static fn(CalendarTestEnv $env, int $id, int $player, string $method = 'PUT', string $person = 'trainer'): Response
    => $env->send($person, $method, "/api/calendar/events/$id/nominations/$player");
$prio = static fn(CalendarTestEnv $env, int $id, mixed $body, string $person = 'trainer-leitung'): Response
    => $env->send($person, 'PUT', "/api/calendar/events/$id/priority", $body);
$linkTournament = static function (CalendarTestEnv $env, int $eventId): void {
    $env->pdo->exec("INSERT INTO tournaments (id, title, place, start_date, end_date, base_fee_cents, sibling_pct, cancel_pct) VALUES (77, 'X', 'Y', '2027-04-10', '2027-04-11', 0, 0, 0)");
    $env->pdo->exec("UPDATE calendar_events SET tournament_id = 77 WHERE id = $eventId");
};

return [
    'Zählung: eigene AK, letztes Jahr und Filter nach AK' => function () use ($setup, $event, $list, $fit): void {
        $env = $setup();
        $event($env, 1, '2027-04-10', '2027-04-11', ['U13', 'U15']);
        $event($env, 2, '2027-05-10', '2027-05-11', ['O19']);
        $event($env, 3, '2027-06-10', '2027-06-11', []);
        $all = $list($env);
        assertSame([[3, 0], [1, 1], [0, 0]], array_map($fit, array_values($all)));

        $res = $env->send('trainer', 'GET', '/api/calendar/events?year=2027&ak=U15');
        assertSame([1], array_column($res->body['events'], 'id'));
        assertSame([1, 1], $fit($res->body['events'][0]));
        assertSame(['U13', 'U15'], array_column($res->body['events'][0]['classes'], 'ak'), 'AK des Turniers bleiben vollständig');
        assertSame([1, 2], array_keys($list($env, '?year=2027&ak=U15,O19')));
        // Zahl im Kader je AK, unabhängig vom Filter. Ohne Jahrgang und passiv zählt niemand.
        assertSame(['U09' => 0, 'U11' => 0, 'U13' => 2, 'U15' => 1, 'U17' => 0, 'U19' => 2, 'O19' => 1], $res->body['roster_counts']);

        foreach (['ak=U16', 'ak=', 'ak=U13,', 'ak[]=U13'] as $bad) {
            $res = $env->send('trainer', 'GET', '/api/calendar/events?year=2027&' . $bad);
            assertSame([422, ['ak']], [$res->status, $res->body['fields']], $bad);
        }
    },
    'Jahr: Beginn zählt (Review Focus 4), ohne Angabe ab Oktober das folgende' => function () use ($setup, $event, $list, $fit, $athletes, $ids): void {
        $env = $setup();
        $event($env, 1, '2027-12-30', '2028-01-02', ['U15']);
        assertSame([1], array_keys($list($env)));
        assertSame([], $list($env, '?year=2028'));
        assertSame([1, 1], $fit($list($env)[1]), '2014 eigene AK, 2015 letztes Jahr U13');
        assertSame([[1], [2]], [$ids($athletes($env, 1)['own']), $ids($athletes($env, 1)['up'])]);

        $years = static function (string $now) use ($env, $list): array {
            $at = new CalendarTestEnv($env->pdo);
            $at->now = strtotime($now);
            $roster = $at->send('trainer', 'GET', '/api/calendar/athletes');
            assertSame(200, $roster->status);
            $ankerlund = array_column($roster->body['athletes'], 'ak', 'player_id')[1];
            return [array_keys($list($at, '')), $ankerlund];
        };
        assertSame([[1], 'U15'], $years('2027-10-01 12:00 UTC'), 'kein Turnier 2028: laufendes Jahr');
        $event($env, 2, '2028-03-01', '2028-03-02', ['U15']);
        assertSame([[1], 'U15'], $years('2027-09-30 21:59 UTC'), 'noch September in Berlin');
        assertSame([[2], 'U15'], $years('2027-09-30 22:00 UTC'), 'Oktober in Berlin');
        assertSame([[2], 'U15'], $years('2027-12-31 23:30 UTC'), 'neues Jahr in Berlin');
        assertSame(422, $env->send('trainer', 'GET', '/api/calendar/athletes?year=27')->status);
    },
    'Priorität: setzen, ändern, zurücksetzen, mit Person und Protokoll' => function () use ($setup, $event, $list, $prio): void {
        $env = $setup();
        $event($env, 1, '2027-04-10', '2027-04-11', ['U13', 'U15']);
        assertSame([null, null, null], [$list($env)[1]['priority'], $list($env)[1]['priority_by_name'], $list($env)[1]['priority_at']]);
        $res = $prio($env, 1, ['priority' => 2]);
        assertSame([200, 2, 'Lena Leitung'], [$res->status, $res->body['priority'], $res->body['priority_by_name']]);
        assertTrue(preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', $res->body['priority_at']) === 1);
        $res = $prio($env, 1, ['priority' => 1], 'pruefer');
        assertSame([200, 1, 'Paul Prüfer'], [$res->status, $res->body['priority'], $res->body['priority_by_name']]);
        assertSame($res->body, $list($env, '?year=2027', 'pruefer')[1], 'Antwort wie in der Liste');

        // Derselbe Wert ist keine Änderung: Person und Protokoll bleiben.
        assertSame('Paul Prüfer', $prio($env, 1, ['priority' => 1])->body['priority_by_name']);
        assertSame(2, $env->one("SELECT COUNT(*) FROM audit_log WHERE object_type = 'calendar_event' AND action = 'priority'"));

        $res = $prio($env, 1, ['ak' => 'U13', 'priority' => 4]);
        assertSame([1, [4, null], 'Lena Leitung'], [$res->body['priority'], array_column($res->body['classes'], 'priority'), $res->body['priority_by_name']]);
        assertSame('Lena Leitung', $prio($env, 1, ['ak' => 'U13', 'priority' => 4], 'pruefer')->body['priority_by_name'], 'gleicher Wert');
        assertSame([null, null], array_column($prio($env, 1, ['ak' => 'U13', 'priority' => null])->body['classes'], 'priority'));
        assertSame(null, $prio($env, 1, ['priority' => null])->body['priority']);
        assertSame(['fields: priority', 'fields: priority', 'fields: priority (U13)', 'fields: priority (U13)', 'fields: priority'],
            $env->pdo->query("SELECT summary FROM audit_log WHERE action = 'priority' ORDER BY id")->fetchAll(PDO::FETCH_COLUMN));
    },
    'Priorität: ungültige Werte und Rechte' => function () use ($setup, $event, $prio): void {
        $env = $setup();
        $event($env, 1, '2027-04-10', '2027-04-11', ['U13'], 3);
        foreach ([[['priority' => 0], ['priority']], [['priority' => 6], ['priority']], [['priority' => '1'], ['priority']],
            [['priority' => 1.5], ['priority']], [['priority' => true], ['priority']], [['ak' => 'U13'], ['priority']],
            [['ak' => 'U15', 'priority' => 1], ['ak']], [['ak' => null, 'priority' => 1], ['ak']], [['ak' => ['U13'], 'priority' => 1], ['ak']]] as [$body, $fields]) {
            $res = $prio($env, 1, $body);
            assertSame([422, $fields], [$res->status, $res->body['fields'] ?? null], json_encode($body));
        }
        assertSame(422, $prio($env, 1, [])->status);
        $res = $prio($env, 1, ['priority' => 1, 'title' => 'X']);
        assertSame([403, ['title']], [$res->status, $res->body['fields'] ?? null]);
        foreach (['trainer', 'kaderpflege', 'nada', 'basis', 'ohne-rolle'] as $person) {
            assertSame([403, 403], [$prio($env, 1, ['priority' => 1], $person)->status, $prio($env, 999, ['priority' => 1], $person)->status], $person);
        }
        assertSame([404, 404], [$prio($env, 999, ['priority' => 1])->status, $env->send('admin', 'PUT', '/api/calendar/events/1x/priority', ['priority' => 1])->status]);
        assertSame([3, 'Turnier 1', null], $env->pdo->query('SELECT priority, title, priority_by FROM calendar_events')->fetch(PDO::FETCH_NUM));
    },
    'Überschneidung: gemeinsame AK mit wirksamer Priorität 1 oder 2' => function () use ($setup, $event, $list, $prio): void {
        $env = $setup();
        $event($env, 1, '2027-04-10', '2027-04-11', ['U13', 'U15'], 1);
        $event($env, 2, '2027-04-11', '2027-04-12', ['U13'], 2);
        $event($env, 3, '2027-04-10', '2027-04-12', ['U17'], 1);
        $event($env, 4, '2027-04-10', '2027-04-12', ['U13'], 3);
        $event($env, 5, '2027-04-12', '2027-04-13', ['U15'], 1);
        $clashes = static fn(string $q = '?year=2027'): array => array_map(static fn(array $e): array => $e['clashes'], $list($env, $q));
        assertSame([1 => [2], 3 => [], 4 => [], 2 => [1], 5 => []], $clashes());
        assertSame([1 => [], 5 => []], $clashes('?year=2027&ak=U15'), 'nur für die gefilterten AK');
        assertSame([], $prio($env, 1, ['ak' => 'U13', 'priority' => 4])->body['clashes']);
        assertSame([[], []], [$clashes()[1], $clashes()[2]]);
        $prio($env, 1, ['ak' => 'U13', 'priority' => null]);
        assertSame([2], $clashes()[1]);
        $env->pdo->exec('UPDATE calendar_events SET cancelled = 1 WHERE id = 2');
        assertSame([[], []], [$clashes()[1], $clashes()[2]], 'abgesagte Turniere überschneiden sich nicht');

        // Über den Jahreswechsel, das andere Turnier steht in einem anderen Jahr.
        $event($env, 6, '2027-12-30', '2028-01-02', ['U19'], 1);
        $event($env, 7, '2028-01-02', '2028-01-03', ['U19' => 2], 5);
        assertSame([[7], [6]], [$clashes()[6], $clashes('?year=2028')[7]]);
    },
    'Vormerken: Ausnahmen, Wiederholung und zeitgleiche Turniere' => function () use ($setup, $event, $list, $fit, $athletes, $ids, $nominate): void {
        $env = $setup();
        $env->pdo->exec("INSERT INTO players (id, last_name, first_name, club_name, birth_year) VALUES (9, 'Irrgang', 'Pia', '', 2017)");
        $event($env, 1, '2027-04-10', '2027-04-11', ['U13', 'U15']);
        $event($env, 2, '2027-04-11', '2027-04-12', ['U15']);
        $event($env, 3, '2027-05-10', '2027-05-11', ['O19']);
        $a = $athletes($env, 1);
        assertSame([[1, 2, 3], [9], [], [5, 6, 7, 8]], [$ids($a['own']), $ids($a['up']), $ids($a['exceptions']), $ids($a['others'])]);
        assertSame(['player_id' => 2, 'last_name' => 'Böhmwald', 'first_name' => 'Jörg', 'club_short' => 'SVM', 'gender' => 'm', 'birth_year' => 2015,
            'ak' => 'U13', 'roster_status' => 'SK', 'nominated' => false, 'other_events' => []], $a['own'][1]);
        assertSame('', $a['others'][0]['ak'], 'ohne Jahrgang keine AK, auch nicht aus der Liste');

        // Zwei Jahre jünger, ohne Jahrgang, älter: alles als Ausnahme möglich, die Zahl der passenden bleibt gleich.
        $before = $fit($list($env)[2]);
        foreach ([[2, 9], [1, 5], [1, 8], [3, 7], [1, 2]] as [$e, $p]) {
            $res = $nominate($env, $e, $p, 'PUT', 'trainer-leitung');
            assertSame([200, ['nominated' => true]], [$res->status, $res->body], "$e/$p");
        }
        assertSame($before, $fit($list($env)[2]));
        assertSame([9], $ids($athletes($env, 2)['exceptions']));
        assertSame([5, 8], $ids($athletes($env, 1)['exceptions']));
        assertSame([7], $ids($athletes($env, 3)['exceptions']));
        assertSame([3, 1, 1], array_column($list($env), 'nominated'));

        assertSame(200, $nominate($env, 2, 9)->status);
        assertSame(1, $list($env)[2]['nominated']);
        $nominate($env, 2, 2);
        assertSame([['id' => 2, 'title' => 'Turnier 2']], $athletes($env, 1)['own'][1]['other_events']);
        assertSame([['id' => 1, 'title' => 'Turnier 1']], $athletes($env, 2)['up'][0]['other_events']);
        assertSame([], $athletes($env, 3)['others'][1]['other_events'], 'anderer Termin');
        $env->pdo->exec('UPDATE calendar_events SET cancelled = 1 WHERE id = 2');
        assertSame([], $athletes($env, 1)['own'][1]['other_events'], 'abgesagt');
        $env->pdo->exec('UPDATE calendar_events SET cancelled = 0 WHERE id = 2');

        assertSame([200, ['nominated' => false]], [($res = $nominate($env, 2, 2, 'DELETE'))->status, $res->body]);
        assertSame(200, $nominate($env, 2, 2, 'DELETE')->status);
        assertSame([], $athletes($env, 1)['own'][1]['other_events']);
        assertSame([[6, 'player: 9'], [1, 'player: 2']], [
            [$env->one("SELECT COUNT(*) FROM audit_log WHERE action = 'nomination_add'"), $env->one("SELECT summary FROM audit_log WHERE action = 'nomination_add' ORDER BY id LIMIT 1")],
            [$env->one("SELECT COUNT(*) FROM audit_log WHERE action = 'nomination_remove'"), $env->one("SELECT summary FROM audit_log WHERE action = 'nomination_remove'")],
        ]);
    },
    'Vormerken: passiv, verknüpft, unbekannt, Rechte' => function () use ($setup, $event, $athletes, $ids, $nominate, $linkTournament): void {
        $env = $setup();
        $event($env, 1, '2027-04-10', '2027-04-11', ['U13']);
        $res = $nominate($env, 1, 4);
        assertSame([422, ['player_id']], [$res->status, $res->body['fields'] ?? null]);
        assertSame([404, 404, 404], [$nominate($env, 99, 1)->status, $nominate($env, 1, 99)->status, $env->send('trainer', 'PUT', '/api/calendar/events/1/nominations/1x')->status]);
        assertSame(404, $env->send('trainer', 'GET', '/api/calendar/events/99/athletes')->status);

        // Wird jemand nach dem Vormerken passiv, bleibt die Vormerkung sichtbar und lässt sich entfernen.
        $nominate($env, 1, 3);
        $env->pdo->exec('UPDATE players SET active = 0 WHERE id = 3');
        assertSame([3], $ids($athletes($env, 1)['exceptions']));
        assertSame(200, $nominate($env, 1, 3, 'DELETE')->status);

        $nominate($env, 1, 1);
        foreach (['PUT', 'DELETE'] as $method) {
            foreach (['pruefer', 'kaderpflege', 'nada', 'basis', 'ohne-rolle'] as $person) {
                assertSame(403, $nominate($env, 1, 2, $method, $person)->status, "$method $person");
            }
        }
        $linkTournament($env, 1);
        foreach ([['PUT', 2], ['DELETE', 1]] as [$method, $player]) {
            $res = $nominate($env, 1, $player, $method);
            assertSame([409, ['error' => 'linked']], [$res->status, $res->body], $method);
        }
        assertSame(1, $env->one('SELECT COUNT(*) FROM calendar_nominations'));
    },
    'Verknüpfung: linked für alle, die Nummer nur für Berechtigte' => function () use ($setup, $event, $list, $linkTournament): void {
        $env = $setup();
        $event($env, 1, '2027-04-10', '2027-04-11', ['U13']);
        $event($env, 2, '2027-05-10', '2027-05-11', ['U13']);
        $linkTournament($env, 1);
        $list($env, '?year=2027', 'trainer'); // legt die Person an
        $env->pdo->exec("INSERT INTO coaches (id, last_name, first_name, user_id) SELECT 5, 'Training', 'Tina', id FROM users WHERE subject = 'test:trainer'");
        $env->pdo->exec('INSERT INTO tournament_coaches (tournament_id, coach_id) VALUES (77, 5)');
        foreach (['trainer' => 77, 'trainer-leitung' => null, 'kaderpflege' => null, 'pruefer' => 77, 'admin' => 77] as $person => $visible) {
            $e = $list($env, '?year=2027', $person);
            assertSame([true, $visible, false, null], [$e[1]['linked'], $e[1]['tournament_id_visible'], $e[2]['linked'], $e[2]['tournament_id_visible']], $person);
        }
    },
    'Athleten: Stammfelder, passende Turniere und Reihenfolge' => function () use ($setup, $event, $nominate): void {
        $env = $setup();
        $event($env, 1, '2027-04-10', '2027-04-11', ['U13', 'U15' => 3], 1);
        $event($env, 2, '2027-05-10', '2027-05-11', ['U13', 'U15' => 2], 4);
        $event($env, 3, '2027-06-10', '2027-06-11', ['U19'], 2);
        $event($env, 4, '2027-07-10', '2027-07-11', ['U13'], 1);
        $event($env, 5, '2028-07-10', '2028-07-11', ['U13'], 1);
        $env->pdo->exec('UPDATE calendar_events SET cancelled = 1 WHERE id = 4');
        $nominate($env, 1, 5);
        $nominate($env, 5, 1);
        $res = $env->send('pruefer', 'GET', '/api/calendar/athletes?year=2027');
        assertSame(200, $res->status);
        $rows = array_column($res->body['athletes'], null, 'player_id');
        // Zuerst ohne Vormerkung, dann wenige passende, dann AK. Der passive Spieler fehlt.
        assertSame([8, 2, 3, 1, 6, 7, 5], array_keys($rows));
        assertSame(['player_id' => 2, 'last_name' => 'Böhmwald', 'first_name' => 'Jörg', 'club_short' => 'SVM', 'gender' => 'm', 'birth_year' => 2015,
            'ak' => 'U13', 'roster_status' => 'SK', 'up_class' => 'U15', 'matching' => [1], 'nominated' => []], $rows[2]);
        assertSame([[2], [], null], [$rows[1]['matching'], $rows[1]['nominated'], $rows[1]['up_class']]);
        assertSame(['', null, [], [1]], [$rows[5]['ak'], $rows[5]['up_class'], $rows[5]['matching'], $rows[5]['nominated']]);
        assertSame('O19', $rows[6]['up_class']);

        // Nur für ein abgesagtes Turnier vorgemerkt: zählt in der Reihenfolge wie nirgends vorgemerkt.
        $nominate($env, 4, 8);
        $athletes = $env->send('pruefer', 'GET', '/api/calendar/athletes?year=2027')->body['athletes'];
        assertSame([8, [4]], [$athletes[0]['player_id'], $athletes[0]['nominated']]);
    },
    'Namen und geschützte Daten (Review Focus 5)' => function () use ($setup, $event, $prio, $nominate): void {
        $env = $setup();
        $event($env, 1, '2027-04-10', '2027-04-11', ['U13'], 1);
        $event($env, 2, '2027-04-10', '2027-04-11', ['U13'], 1);
        $nominate($env, 1, 1);
        $names = [...array_column(CALENDAR_PLAYERS, 0), ...array_column(CALENDAR_PLAYERS, 1)];
        $lists = [];
        foreach (['kaderpflege', 'trainer', 'pruefer'] as $person) {
            $lists[$person] = $env->send($person, 'GET', '/api/calendar/events?year=2027');
            foreach ($names as $name) {
                assertTrue(!str_contains($lists[$person]->encode(), $name), "$person: $name");
            }
        }
        $e = $lists['kaderpflege']->body['events'][0];
        assertSame([1, 2], [$e['nominated'], $e['fit_own']]);
        // Ohne calendar.priority auch nichts, woraus sich die Priorität ableiten lässt.
        foreach (['priority', 'priority_by_name', 'priority_at', 'clashes'] as $field) {
            assertSame([false, true], [array_key_exists($field, $e), array_key_exists($field, $lists['trainer']->body['events'][0])], $field);
        }
        foreach (['kaderpflege', 'nada', 'basis', 'ohne-rolle'] as $person) {
            foreach (['/api/calendar/events/1/athletes', '/api/calendar/events/99/athletes', '/api/calendar/athletes?year=2027'] as $uri) {
                $res = $env->send($person, 'GET', $uri);
                assertSame([403, ['error' => 'forbidden']], [$res->status, $res->body], "$person $uri");
            }
        }
        foreach ([$lists['trainer'], $prio($env, 1, ['priority' => 2]), $nominate($env, 1, 2), $env->send('trainer', 'GET', '/api/calendar/events/1/athletes'),
            $env->send('trainer', 'GET', '/api/calendar/athletes?year=2027')] as $i => $res) {
            assertSame(200, $res->status);
            foreach (['email1', 'birth_date', 'sportmed_note', 'geheim', 'Geheim', '2001-02-03'] as $secret) {
                assertTrue(!str_contains($res->encode(), $secret), "Antwort $i: $secret");
            }
        }
        foreach ($env->pdo->query("SELECT summary FROM audit_log WHERE object_type = 'calendar_event'")->fetchAll(PDO::FETCH_COLUMN) as $summary) {
            foreach ($names as $name) {
                assertTrue(!str_contains($summary, $name), $summary);
            }
        }
    },
];
