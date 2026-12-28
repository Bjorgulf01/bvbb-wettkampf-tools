<?php
declare(strict_types=1);

use App\Http\Response;
use App\Repo\TournamentRepo;

require_once __DIR__ . '/support/calendar.php';

const HANDOVER_BODY = ['title' => 'Muster-RLT U13/U15', 'place' => 'Übungshausen', 'start_date' => '2027-04-10', 'end_date' => '2027-04-11', 'base_fee_cents' => 4550];

/** Ein Turnier mit drei Vorgemerkten (einer ohne Verein), Trainer und verantwortlicher Trainer in der Betreuerliste. */
$setup = static function (): CalendarTestEnv {
    $env = new CalendarTestEnv(migratedPdo());
    $pdo = $env->pdo;
    $pdo->exec("INSERT INTO clubs (id, name, short, state) VALUES (1, 'SV Musterfeld', 'SVM', 'BER')");
    $player = $pdo->prepare("INSERT INTO players (id, last_name, first_name, club_id, club_name, gender, birth_year, list_ak, roster_status, active)
        VALUES (?, ?, ?, ?, 'SV Musterfeld', 'w', 2014, 'U15', 'LK', 1)");
    foreach ([[1, 'Ankerlund', 'Zoé', 1], [2, 'Böhmwald', 'Jörg', 1], [3, 'Çelikhain', 'Mia', null], [4, 'Dornfels', 'Kai', 1]] as $p) {
        $player->execute($p);
    }
    $pdo->exec("INSERT INTO calendar_events (id, title, start_date, end_date, organizer) VALUES (1, 'Muster-RLT', '2027-04-10', '2027-04-11', 'GRN')");
    $pdo->exec("INSERT INTO calendar_event_classes (event_id, ak) VALUES (1, 'U15')");
    $pdo->exec('INSERT INTO calendar_nominations (event_id, player_id) VALUES (1, 1), (1, 2), (1, 3)');
    foreach ([[11, 'Training', 'Tina', 'trainer'], [12, 'Leitung', 'Lena', 'trainer-leitung']] as [$id, $last, $first, $person]) {
        $env->send($person, 'GET', '/api/calendar/events?year=2027'); // Anmeldung legt das Konto an
        $pdo->prepare('INSERT INTO coaches (id, last_name, first_name, user_id) SELECT ?, ?, ?, MAX(id) FROM users')->execute([$id, $last, $first]);
    }
    return $env;
};

$handover = static fn(CalendarTestEnv $env, array $change = [], string $person = 'trainer', int $id = 1): Response
    => $env->send($person, 'POST', "/api/calendar/events/$id/tournament", array_replace(HANDOVER_BODY, $change));
$untouched = static function (CalendarTestEnv $env, string $case): void {
    assertSame([0, 0, 1], [(int) $env->one('SELECT COUNT(*) FROM tournaments'), (int) $env->one('SELECT COUNT(*) FROM tournament_participants'),
        (int) $env->one('SELECT COUNT(*) FROM calendar_events WHERE id = 1 AND tournament_id IS NULL')], $case);
};

return [
    'Übergabe: Turnier in Planung mit Athleten, Eigenanteil und Betreuer' => function () use ($setup, $handover): void {
        $env = $setup();
        $env->pdo->exec('UPDATE fee_settings SET guest_pct = NULL');
        $account = (string) $env->one("SELECT label FROM setting_lists WHERE kind = 'account' AND active = 1 LIMIT 1");
        $res = $handover($env, ['account' => $account]);
        assertSame(201, $res->status);
        $id = $res->body['tournament_id'];
        assertSame(['tournament_id' => $id, 'added' => 2, 'skipped' => [['player_id' => 3, 'name' => 'Çelikhain, Mia', 'reason' => 'needs_override']]], $res->body);

        $t = (new TournamentRepo($env->pdo))->find($id);
        assertSame(['planning', 'Muster-RLT U13/U15', 'Übungshausen', '2027-04-10', '2027-04-11', 4550, $account, [11]],
            [$t['status'], $t['title'], $t['place'], $t['start_date'], $t['end_date'], $t['base_fee_cents'], $t['account'], $t['coach_ids']]);
        $fees = $env->pdo->query('SELECT player_id, fee_case, fee_cents, fee_overridden FROM tournament_participants ORDER BY player_id')->fetchAll();
        assertSame([[1, 'normal', 4550, 0], [2, 'normal', 4550, 0]], array_map(array_values(...), $fees));

        $log = $env->pdo->query("SELECT object_type, action, summary FROM audit_log WHERE action IN ('create', 'participant_add', 'handover') ORDER BY id")->fetchAll();
        assertSame(['tournament', 'tournament', 'calendar_event'], array_column($log, 'object_type'));
        $text = json_encode($log, JSON_UNESCAPED_UNICODE);
        foreach (['Ankerlund', 'Çelikhain', '4550'] as $secret) {
            assertSame(false, str_contains($text, $secret), "Protokoll ohne $secret");
        }
    },
    'Übergabe: Gast mit Satz wird übernommen, ohne Vorgemerkte bleibt die Liste leer' => function () use ($setup, $handover): void {
        $env = $setup();
        $env->pdo->exec('UPDATE fee_settings SET guest_pct = 200');
        $res = $handover($env);
        assertSame([201, 3, []], [$res->status, $res->body['added'], $res->body['skipped']]);
        assertSame(['guest', 9100], array_values($env->pdo->query('SELECT fee_case, fee_cents FROM tournament_participants WHERE player_id = 3')->fetch()));

        $env->pdo->exec("INSERT INTO calendar_events (id, title, start_date, end_date, organizer) VALUES (2, 'Leer', '2027-05-01', '2027-05-01', 'DBV')");
        $res = $handover($env, id: 2);
        assertSame([201, 0, []], [$res->status, $res->body['added'], $res->body['skipped']]);
    },
    'Übergabe: nur einmal, Vormerkungen gesperrt, nach dem Löschen wieder frei' => function () use ($setup, $handover): void {
        $env = $setup();
        $id = $handover($env)->body['tournament_id'];
        $again = $handover($env, person: 'trainer-leitung');
        assertSame([409, ['error' => 'linked']], [$again->status, $again->body]);
        assertSame(1, (int) $env->one('SELECT COUNT(*) FROM tournaments'));
        assertSame(409, $env->send('trainer', 'PUT', '/api/calendar/events/1/nominations/4')->status);

        (new TournamentRepo($env->pdo))->delete($id);
        $e = $env->event('Muster-RLT');
        assertSame([false, 3], [$e['linked'], $e['nominated']]);
        assertSame(200, $env->send('trainer', 'PUT', '/api/calendar/events/1/nominations/4')->status);
        assertSame(201, $handover($env)->status);
    },
    'Übergabe: wartet auf eine gleichzeitige Anfrage und legt vorher nichts an' => function () use ($setup, $handover): void {
        $env = $setup();
        $other = testConnection();
        $other->beginTransaction();
        $other->query('SELECT id FROM calendar_events WHERE id = 1 FOR UPDATE')->fetchAll();
        $env->pdo->exec('SET SESSION innodb_lock_wait_timeout = 1');
        $status = $handover($env)->status;
        $other->rollBack();
        assertSame(500, $status, 'gesperrt, solange die andere Anfrage läuft');
        // Hätte die Anfrage vor der Sperre schon ein Turnier angelegt, wäre die Nummer 1 trotz Rücknahme verbraucht.
        assertSame([201, 1], (static fn(Response $r): array => [$r->status, $r->body['tournament_id']])($handover($env)));
    },
    'Übergabe: abgesagtes Turnier und inzwischen passive Vorgemerkte gehen mit' => function () use ($setup, $handover): void {
        $env = $setup();
        $env->pdo->exec('UPDATE calendar_events SET cancelled = 1');
        $env->pdo->exec('UPDATE players SET active = 0 WHERE id = 2');
        $res = $handover($env);
        assertSame([201, 2, [3]], [$res->status, $res->body['added'], array_column($res->body['skipped'], 'player_id')]);
    },
    'Übergabe: linked für alle, die Nummer nur für Berechtigte' => function () use ($setup, $handover): void {
        $env = $setup();
        $id = $handover($env, person: 'trainer-leitung')->body['tournament_id'];
        $lead = $env->event('Muster-RLT', 'trainer-leitung');
        assertSame([true, $id], [$lead['linked'], $lead['tournament_id_visible']]);
        $other = $env->event('Muster-RLT', 'trainer');
        assertSame([true, null], [$other['linked'], $other['tournament_id_visible']]);
    },
    'Übergabe: ungültige Eingaben und fremde Felder ändern nichts' => function () use ($setup, $handover, $untouched): void {
        $env = $setup();
        $cases = [
            [['place' => ''], 422, ['place']], [['place' => null], 422, ['place']], [['title' => ' '], 422, ['title']],
            [['base_fee_cents' => null], 422, ['base_fee_cents']], [['base_fee_cents' => '45'], 422, ['base_fee_cents']],
            [['end_date' => '2027-04-09'], 422, ['end_date']], [['account' => 'Gibt es nicht'], 422, ['account']],
            [['guest_pct' => 0], 403, ['guest_pct']], [['status' => 'checked', 'created_by' => 1], 403, ['status', 'created_by']],
            [['player_ids' => [4]], 403, ['player_ids']],
        ];
        foreach ($cases as [$change, $status, $fields]) {
            $res = $handover($env, $change);
            assertSame([$status, $fields], [$res->status, $res->body['fields']], json_encode($change));
        }
        foreach ([null, [], [1, 2]] as $body) {
            assertSame([422, 'invalid_body'], (static fn(Response $r): array => [$r->status, $r->body['error']])(
                $env->send('trainer', 'POST', '/api/calendar/events/1/tournament', $body)));
        }
        assertSame(422, $env->send('trainer', 'POST', '/api/calendar/events/1/tournament', ['title' => 'X'])->status);
        $untouched($env, 'nichts angelegt');
        assertSame(404, $handover($env, id: 99)->status);
    },
    'Übergabe: verlangt das Leserecht auf Vormerkungen, weil die Antwort Namen nennt' => function () use ($setup, $handover, $untouched): void {
        $pdo = $setup()->pdo;
        $grant = " WHERE perm_group = 'calendar.nominations' AND role_id = (SELECT id FROM roles WHERE role_key = 'coach')";
        $pdo->exec("UPDATE role_permissions SET mode = 'read'" . $grant);
        $read = new CalendarTestEnv($pdo); // Rechte werden je Anmeldung gelesen
        assertSame(201, $handover($read)->status, 'Lesen genügt');
        (new TournamentRepo($pdo))->delete((int) $read->one('SELECT MAX(id) FROM tournaments'));

        $pdo->exec('DELETE FROM role_permissions' . $grant);
        $none = new CalendarTestEnv($pdo);
        $res = $handover($none);
        assertSame([403, ['error' => 'forbidden']], [$res->status, $res->body]);
        $untouched($none, 'ohne Leserecht nichts angelegt');
    },
    'Übergabe: Rechte und Betreuerliste' => function () use ($setup, $handover, $untouched): void {
        $env = $setup();
        foreach (['pruefer', 'kaderpflege'] as $person) {
            assertSame([403, 'forbidden'], [$handover($env, person: $person)->status, $handover($env, person: $person)->body['error']], $person);
        }
        $env->pdo->exec('UPDATE coaches SET active = 0 WHERE id = 11');
        $res = $handover($env);
        assertSame([403, 'no_coach_link'], [$res->status, $res->body['error']]);
        $untouched($env, 'ohne Recht nichts angelegt');
        $res = $handover($env, person: 'admin');
        assertSame([201, []], [$res->status, (new TournamentRepo($env->pdo))->coachIds($res->body['tournament_id'])], 'admin ohne Eintrag legt ohne Betreuer an');
    },
];
