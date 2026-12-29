<?php
declare(strict_types=1);

use App\Http\Response;

require_once __DIR__ . '/support/calendar.php';

const LETTERS_SCHOOL = "Müßig-Schule, 8b\nFrau Öztürk";

/** Ein Turnier mit drei Vorgemerkten: mit Schule, ohne private Daten, nur Leerzeichen. Ein vierter ist nicht vorgemerkt. */
$setup = static function (): CalendarTestEnv {
    $env = new CalendarTestEnv(migratedPdo());
    $pdo = $env->pdo;
    $player = $pdo->prepare("INSERT INTO players (id, last_name, first_name, gender, birth_year, active) VALUES (?, ?, ?, 'w', 2014, 1)");
    foreach ([[1, 'Ankerlund', 'Zoé'], [2, 'Böhmwald', 'Jörg'], [3, 'Çelikhain', 'Mia'], [4, 'Dornfels', 'Kai']] as $p) {
        $player->execute($p);
    }
    $private = $pdo->prepare('INSERT INTO player_private (player_id, school, school_contact) VALUES (?, ?, ?)');
    $private->execute([1, LETTERS_SCHOOL, 'geheim@example.org']);
    $private->execute([3, '   ', null]);
    $private->execute([4, 'Geheime Schule', null]);
    $pdo->exec("INSERT INTO calendar_events (id, title, place, start_date, end_date, organizer)
        VALUES (1, 'Muster-RLT', 'Übungshausen', '2027-04-10', '2027-04-11', 'GRN')");
    $pdo->exec('INSERT INTO calendar_nominations (event_id, player_id) VALUES (1, 1), (1, 2), (1, 3)');
    return $env;
};

$letters = static fn(CalendarTestEnv $env, array $change = [], string $person = 'admin', int $id = 1): Response
    => $env->send($person, 'POST', "/api/calendar/events/$id/school-letters",
        array_replace(['player_ids' => [1, 2, 3], 'from' => '2027-04-09', 'to' => '2027-04-09'], $change));
$logged = static fn(CalendarTestEnv $env): array
    => $env->pdo->query("SELECT u.name, a.action, a.object_type, a.object_id, a.summary FROM audit_log a LEFT JOIN users u ON u.id = a.user_id
        WHERE a.action = 'school_letters' ORDER BY a.id")->fetchAll(PDO::FETCH_NUM);
$refused = static function (CalendarTestEnv $env, Response $res, int $status, array $body, string $case) use ($logged): void {
    assertSame([$status, $body], [$res->status, $res->body], $case);
    assertSame([], $logged($env), "$case: kein Protokoll");
};

return [
    'Schreiben: Turnier und Schule der Ausgewählten, sonst nichts' => function () use ($setup, $letters): void {
        $env = $setup();
        $res = $letters($env, ['player_ids' => [2, 1]]);
        assertSame([200, [
            'event' => ['title' => 'Muster-RLT', 'place' => 'Übungshausen', 'country' => null, 'start_date' => '2027-04-10', 'end_date' => '2027-04-11'],
            'athletes' => [
                ['player_id' => 1, 'last_name' => 'Ankerlund', 'first_name' => 'Zoé', 'school' => LETTERS_SCHOOL],
                ['player_id' => 2, 'last_name' => 'Böhmwald', 'first_name' => 'Jörg', 'school' => null],
            ],
        ]], [$res->status, $res->body]);
        assertSame(null, $letters($env, ['player_ids' => [3]])->body['athletes'][0]['school'], 'nur Leerzeichen zählt als fehlend');
    },
    'Schreiben: Protokoll ohne Namen und Schule' => function () use ($setup, $letters, $logged): void {
        $env = $setup();
        assertSame(200, $letters($env)->status);
        assertSame([['Ada Verwaltung', 'school_letters', 'calendar_event', 1, 'athletes: 3, 2027-04-09 to 2027-04-09']], $logged($env));
    },
    'Schreiben: nur mit dem eigenen Recht' => function () use ($setup, $letters, $refused): void {
        $env = $setup();
        foreach (['trainer', 'trainer-leitung', 'pruefer', 'kaderpflege'] as $person) {
            $refused($env, $letters($env, person: $person), 403, ['error' => 'forbidden'], $person);
        }
        // Ohne Recht verrät die Antwort nicht, ob es das Turnier gibt.
        $refused($env, $letters($env, person: 'trainer', id: 99), 403, ['error' => 'forbidden'], 'unbekanntes Turnier');
        $refused($env, $letters($env, ['school' => 'x'], 'trainer'), 403, ['error' => 'forbidden'], 'fremdes Feld ohne Recht');

        // Trainer und Kaderpflege zugleich: sieht Vormerkungen und Schuldaten, hat aber das neue Recht nicht.
        $refused($env, $letters($env, person: 'trainer-kaderpflege'), 403, ['error' => 'forbidden'], 'Doppelrolle');
    },
    'Schreiben: das Recht wirkt je Rolle, aber nur zusammen mit den Vormerkungen' => function () use ($setup, $letters): void {
        $env = $setup();
        $env->pdo->exec("INSERT INTO role_permissions (role_id, perm_group, mode)
            SELECT id, 'calendar.school_letters', 'read' FROM roles WHERE role_key IN ('coach', 'roster_editor')");
        $res = $letters($env, person: 'trainer');
        assertSame([200, LETTERS_SCHOOL], [$res->status, $res->body['athletes'][0]['school']]);
        assertSame([403, ['error' => 'forbidden']], [($r = $letters($env, person: 'kaderpflege'))->status, $r->body], 'ohne calendar.nominations');

        $env->pdo->exec("DELETE p FROM role_permissions p JOIN roles r ON r.id = p.role_id WHERE r.role_key = 'coach' AND p.perm_group = 'calendar'");
        $fresh = new CalendarTestEnv($env->pdo); // Rechte werden je Anmeldung gelesen
        assertSame([403, ['error' => 'forbidden']], [($r = $letters($fresh, person: 'trainer'))->status, $r->body], 'ohne calendar');
    },
    'Schreiben: nur Vorgemerkte' => function () use ($setup, $letters, $refused): void {
        $env = $setup();
        foreach ([[1, 4], [1, 99]] as $ids) {
            $refused($env, $letters($env, ['player_ids' => $ids]), 422, ['error' => 'invalid', 'fields' => ['player_ids']], json_encode($ids));
        }
        $env->pdo->exec('DELETE FROM calendar_nominations WHERE player_id = 1');
        $refused($env, $letters($env), 422, ['error' => 'invalid', 'fields' => ['player_ids']], 'inzwischen entfernt');
        $env->pdo->exec('UPDATE players SET active = 0 WHERE id = 2');
        assertSame(200, $letters($env, ['player_ids' => [2]])->status, 'passiv, aber vorgemerkt');
    },
    'Schreiben: ungültige Eingaben' => function () use ($setup, $letters, $refused): void {
        $env = $setup();
        $invalid = static fn(string ...$fields): array => ['error' => 'invalid', 'fields' => $fields];
        foreach ([[], '1', ['1'], [1, 1], null, ['a' => 1], [0], [1.5]] as $ids) {
            $refused($env, $letters($env, ['player_ids' => $ids]), 422, $invalid('player_ids'), json_encode($ids));
        }
        assertSame([422, $invalid('player_ids')], [($r = $letters($env, ['player_ids' => range(1, 70000)]))->status, $r->body], 'zu viele');
        foreach (['2027-02-30', '09.04.2027', "2027-04-09\n", null, 20270409, '2027-03-26'] as $from) {
            $refused($env, $letters($env, ['from' => $from]), 422, $invalid('from'), 'from ' . json_encode($from));
        }
        foreach (['2027-04-08', '2027-04-26', '', null] as $to) {
            $refused($env, $letters($env, ['to' => $to]), 422, $invalid('to'), 'to ' . json_encode($to));
        }
        $refused($env, $letters($env, ['player_ids' => [], 'from' => null, 'to' => null]), 422, $invalid('player_ids', 'from', 'to'), 'alles');
        $refused($env, $letters($env, ['school' => 'x']), 403, ['error' => 'forbidden', 'fields' => ['school']], 'fremdes Feld');
        foreach ([null, [], [1]] as $body) {
            $refused($env, $env->send('admin', 'POST', '/api/calendar/events/1/school-letters', $body), 422, ['error' => 'invalid_body'], json_encode($body));
        }
        $refused($env, $env->send('admin', 'POST', '/api/calendar/events/1/school-letters', ['from' => '2027-04-09']), 422, $invalid('player_ids', 'to'), 'Felder fehlen');
        foreach ([99, 0] as $id) {
            $refused($env, $letters($env, id: $id), 404, ['error' => 'not_found'], "Turnier $id");
        }
        assertSame(200, $letters($env, ['from' => '2027-03-27', 'to' => '2027-04-25'])->status, 'Grenzen: 14 Tage davor und danach');
    },
    'Schreiben: abgesagt nicht, in die Abrechnung übernommen schon' => function () use ($setup, $letters, $refused): void {
        $env = $setup();
        $env->pdo->exec('UPDATE calendar_events SET cancelled = 1');
        $refused($env, $letters($env), 409, ['error' => 'cancelled'], 'abgesagt');
        $refused($env, $letters($env, ['player_ids' => []]), 409, ['error' => 'cancelled'], 'abgesagt geht vor ungültig');
        $env->pdo->exec('UPDATE calendar_events SET cancelled = 0');
        $env->pdo->exec("INSERT INTO tournaments (id, title, place, start_date, end_date, base_fee_cents, sibling_pct, cancel_pct)
            VALUES (5, 'Muster-RLT', 'Übungshausen', '2027-04-10', '2027-04-11', 0, 75, 50)");
        $env->pdo->exec('UPDATE calendar_events SET tournament_id = 5');
        assertSame(200, $letters($env)->status);
    },
];
