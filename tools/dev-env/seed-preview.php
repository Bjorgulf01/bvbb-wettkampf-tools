<?php
declare(strict_types=1);

/*
 * Richtet die Test-Datenbank dieses Rechners für die lokale Vorschau ein: löscht ALLE Tabellen,
 * spielt die Migrationen ein und legt erfundene Vereine an (Namen wie in testdata/Testkaderliste_fiktiv.xlsx,
 * Kürzel leer). Spieler kommen über den Import in der Oberfläche dazu. Für die Turnierabrechnung (Plan 2b, Task 6) gibt es
 * zusätzlich den Abnahmefall Friedrichsdorf mit neun erfundenen Athleten und dem Betreuer „Glimmer, Jost“ ohne Konto.
 * Ohne --ohne-spieler kommen danach die drei Beispielturniere aus testdata/beispielturniere.sql dazu und im Kalender der
 * Turnierplanung sechs von Hand angelegte Turniere (Sommerpause 2027, damit sie echten Listen nicht in die Quere kommen) mit
 * Prioritäten, Vormerkungen und einem schon in die Abrechnung übernommenen Turnier. Dazu fünf Turniere
 * für Ablauf und Ausdruck (Plan 2c, Task 6): Planung, zur Prüfung, geprüft, ausgefallen, korrigierte Fassung 2; Friedrichsdorf ist in Abrechnung
 * (11 Turniere der Abrechnung insgesamt).
 * Aufruf: docker compose -f tools/dev-env/docker-compose.dev.yml run --rm php php tools/dev-env/seed-preview.php [--ohne-spieler]
 * --ohne-spieler: ohne den Abnahmefall, ohne Beispielturniere, mit leerem Kalender und ohne Spieler (für den Rauchtest, der den Import mit 59 neuen Spielern prüft).
 * --migrationen=<Ordner>: Schema aus den SQL-Dateien dieses Ordners als reines SQL (wie phpMyAdmin) statt über den Migrator,
 *   für die Apache-Vorschau: --migrationen=tools/dev-env/abnahme/bvbb-app/migrations
 * Nur für Datenbanken, deren Name mit bvbb_test beginnt.
 */

require __DIR__ . '/../../src/autoload.php';
require __DIR__ . '/../../tests/support/assert.php';
require __DIR__ . '/../../tests/support/db.php';

use App\Auth\TestAuthProvider;
use App\Migrator;

$withPlayers = !in_array('--ohne-spieler', array_slice($argv, 1), true);
$sqlDir = null;
foreach (array_slice($argv, 1) as $arg) {
    if (str_starts_with($arg, '--migrationen=')) {
        $sqlDir = substr($arg, strlen('--migrationen='));
    }
}
$pdo = testPdo(); // prüft den Namen der Datenbank und löscht alle Tabellen
if ($sqlDir !== null) {
    require_once __DIR__ . '/sql-file.php';
    echo 'Migrationen als SQL eingespielt: ', count(applySqlMigrations($pdo, $sqlDir)), "\n";
} else {
    (new Migrator($pdo, __DIR__ . '/../../migrations'))->migrate();
}

// Erfundene Vereinsnummern. Zwei Vereine haben noch keine: An ihnen sieht man das Pflichtfeld, und der Rauchtest
// prüft, dass der Vereinsimport sie über den Namen verknüpft.
$clubs = [
    ['SV Berliner Brauereien', 'BER', ['SVBB'], null],
    ['Berliner SC', 'BER', [], '08-0902'],
    ['Pro Sport Berlin', 'BER', [], '08-0903'],
    ['SG EBT Berlin', 'BER', [], '08-0904'],
    ['BC Tempelhof', 'BER', [], '08-0905'],
    ['TSV Tempelhof-Mariendorf', 'BER', [], '08-0906'],
    ['SC Siemensstadt', 'BER', [], '08-0907'],
    ['Zehlendorfer TSV', 'BER', [], '08-0908'],
    ['TSV Spandau', 'BER', ['TSV-Spandau'], '08-0909'],
    ['BG Neukölln', 'BER', [], '08-0910'],
    ['BC Eintracht Südring', 'BER', [], '08-0911'],
    ['Vfb Kiefholz', 'BER', [], '08-0912'],
    ['BC Potsdam', 'BRA', [], null],
    ['SC Brandenburg', 'BRA', [], '08-0914'],
    ['BC Schöneiche/Rüdersdorf', 'BRA', [], '08-0915'],
    ['SG RW Neuenhagen', 'BRA', [], '08-0916'],
];
$club = $pdo->prepare("INSERT INTO clubs (name, short, state, member_no) VALUES (?, '', ?, ?)");
$alias = $pdo->prepare('INSERT INTO club_aliases (club_id, alias) VALUES (?, ?)');
foreach ($clubs as [$name, $state, $aliases, $memberNo]) {
    $club->execute([$name, $state, $memberNo]);
    $id = (int) $pdo->lastInsertId();
    foreach ($aliases as $a) {
        $alias->execute([$id, $a]);
    }
}
// Turnierabrechnung 2a: zwei Testpersonen mit Rollen wie in TestAuthProvider (Rollen gibt es sonst erst beim
// ersten Anmelden), Betreuer dazu und ein Beispielturnier in Planung, bei dem nur Tina Betreuerin ist.
$personas = TestAuthProvider::defaultPersonas();
$userIds = [];
$user = $pdo->prepare('INSERT INTO users (subject, name, email) VALUES (?, ?, ?)');
$role = $pdo->prepare('INSERT INTO user_roles (user_id, role_id) SELECT ?, id FROM roles WHERE role_key = ?');
foreach (['trainer', 'trainer-kaderpflege'] as $key) {
    [$name, $email, $roles] = $personas[$key];
    $user->execute(['test:' . $key, $name, $email]);
    $userIds[$key] = (int) $pdo->lastInsertId();
    foreach ($roles as $r) {
        $role->execute([$userIds[$key], $r]);
    }
}
$coach = $pdo->prepare('INSERT INTO coaches (last_name, first_name, user_id) VALUES (?, ?, ?)');
$coach->execute(['Training', 'Tina', $userIds['trainer']]);
$tina = (int) $pdo->lastInsertId();
$coach->execute(['Doppelrolle', 'Theo', $userIds['trainer-kaderpflege']]);
$coach->execute(['Muster', 'Jana', null]);

$fees = $pdo->query('SELECT sibling_pct, cancel_pct, guest_pct FROM fee_settings WHERE id = 1')->fetch(PDO::FETCH_ASSOC);
$pdo->prepare("INSERT INTO tournaments (title, place, start_date, end_date, base_fee_cents, sibling_pct, cancel_pct, guest_pct,
        account, created_by) VALUES ('Beispiel: Ranglistenturnier U13', 'Cottbus', '2026-05-09', '2026-05-10', 9000, ?, ?, ?,
        'Wettkämpfe BER/BRA', ?)")
    ->execute([$fees['sibling_pct'], $fees['cancel_pct'], $fees['guest_pct'], $userIds['trainer']]);
$pdo->prepare('INSERT INTO tournament_coaches (tournament_id, coach_id) VALUES (?, ?)')->execute([(int) $pdo->lastInsertId(), $tina]);

if (!$withPlayers) {
    echo 'Vorschau bereit: ', count($clubs), " erfundene Vereine, 3 Betreuer, 1 Beispielturnier, keine Spieler.\n";
    return;
}

// Abnahmefall Friedrichsdorf (Design 9, Plan 2b): 9 Athleten, davon einer abgesagt, zählend 7 Berlin und 1 Brandenburg.
// Alle Namen erfunden. Ausgaben wie im Prototyp, 5,20 € verauslagt vom Betreuer „Glimmer, Jost“ (ohne Konto).
$clubId = static function (string $name) use ($pdo): int {
    $st = $pdo->prepare('SELECT id FROM clubs WHERE name = ?');
    $st->execute([$name]);
    return (int) $st->fetchColumn();
};
$coach->execute(['Glimmer', 'Jost', null]);
$glimmer = (int) $pdo->lastInsertId();
$pdo->prepare("INSERT INTO tournaments (title, place, start_date, end_date, base_fee_cents, sibling_pct, cancel_pct, guest_pct,
        account, created_by) VALUES ('A-RLT U11/U13', 'Friedrichsdorf', '2026-02-27', '2026-03-01', 15000, ?, ?, ?,
        'Wettkämpfe BER/BRA', ?)")
    ->execute([$fees['sibling_pct'], $fees['cancel_pct'], $fees['guest_pct'], $userIds['trainer']]);
$fid = (int) $pdo->lastInsertId();
$tc = $pdo->prepare('INSERT INTO tournament_coaches (tournament_id, coach_id) VALUES (?, ?)');
$tc->execute([$fid, $tina]);
$tc->execute([$fid, $glimmer]);
$athletes = [
    // Name, Vorname, Verein, m/w, Jahrgang, Kader, Fall, Betrag, überschrieben, Grund
    ['Vorschau-Albers', 'Ada', 'SV Berliner Brauereien', 'w', 2015, 'LK', 'normal', 15000, 0, null],
    ['Vorschau-Brandt', 'Ben', 'SG EBT Berlin', 'm', 2014, 'SK', 'normal', 15000, 0, null],
    ['Vorschau-Clausen', 'Cleo', 'SC Siemensstadt', 'w', 2015, 'SK', 'normal', 15000, 0, null],
    ['Vorschau-Dorn', 'Dana', 'BC Potsdam', 'w', 2014, 'LK', 'normal', 15000, 0, null],
    ['Vorschau-Eckert', 'Emil', 'SV Berliner Brauereien', 'm', 2015, 'SK', 'special', 3000, 1, 'nur ein Tag'],
    ['Vorschau-Fuchs', 'Fiona', 'SG EBT Berlin', 'w', 2016, 'SK', 'special', 2250, 1, 'nur ein Tag'],
    ['Vorschau-Groß', 'Gustav', 'SV Berliner Brauereien', 'm', 2014, 'LK', 'special', 7500, 1, 'nachgerückt, nur ein Tag Hotel'],
    ['Vorschau-Hahn', 'Hanna', 'SG EBT Berlin', 'w', 2015, 'LK', 'special', 7500, 1, 'nachgerückt, nur ein Tag Hotel'],
    ['Vorschau-Iske', 'Ida', 'SC Siemensstadt', 'w', 2014, 'SK', 'cancel', 4100, 1, 'Stornokosten'],
];
$player = $pdo->prepare('INSERT INTO players (last_name, first_name, club_id, club_name, gender, birth_year, roster_status)
    VALUES (?, ?, ?, ?, ?, ?, ?)');
$part = $pdo->prepare('INSERT INTO tournament_participants (tournament_id, player_id, fee_case, fee_cents, fee_overridden, fee_reason)
    VALUES (?, ?, ?, ?, ?, ?)');
foreach ($athletes as [$last, $first, $clubName, $gender, $year, $status, $case, $cents, $over, $reason]) {
    $player->execute([$last, $first, $clubId($clubName), $clubName, $gender, $year, $status]);
    $part->execute([$fid, (int) $pdo->lastInsertId(), $case, $cents, $over, $reason]);
}
$expense = $pdo->prepare('INSERT INTO tournament_expenses (tournament_id, spent_on, cost_item, description, amount_cents, payer_coach_id, created_by)
    VALUES (?, ?, ?, ?, ?, ?, ?)');
foreach ([
    ['2026-02-27', 'Unterkunft', 'Hotel, 3 Zimmer, 2 Nächte', 83200, null],
    ['2026-02-27', 'Reisekosten', 'Bahn Hinfahrt', 17560, null], ['2026-03-01', 'Reisekosten', 'Bahn Rückfahrt', 18085, null],
    ['2026-02-27', 'Reisekosten', 'Nahverkehr', 2740, null], ['2026-02-27', 'Verpflegung', 'Wasser', 400, null],
    ['2026-02-27', 'Verpflegung', 'Abendessen', 9660, null], ['2026-02-28', 'Verpflegung', 'Abendessen', 10442, null],
    ['2026-02-28', 'Verpflegung', 'Obst', 490, null], ['2026-02-28', 'Verpflegung', 'Getränke', 274, null],
    ['2026-02-28', 'Verpflegung', 'Snacks', 365, null], ['2026-03-01', 'Verpflegung', 'Mittagessen', 1355, null],
    ['2026-03-01', 'Verpflegung', 'Getränke', 770, null], ['2026-02-27', 'Reisekosten', 'Handyticket', 520, $glimmer],
] as [$day, $item, $text, $cents, $payer]) {
    $expense->execute([$fid, $day, $item, $text, $cents, $payer, $userIds['trainer']]);
}

// Beispielturniere (testdata/beispielturniere.sql), dieselbe Datei, die auf dem Test-Webspace eingespielt wird.
require_once __DIR__ . '/sql-file.php';
runSqlFile($pdo, __DIR__ . '/../../testdata/beispielturniere.sql');

// Turnierplanung: erfundene Turniere, gespeichert wie über „Turnier von Hand anlegen“, bewertet von „Lena Leitung“,
// vorgemerkt von „Tina Training“. Altersklasse 2027: Jahrgang 2015 und 2016 U13, Jahrgang 2014 U15.
[$name, $email, $roles] = $personas['trainer-leitung'];
$user->execute(['test:trainer-leitung', $name, $email]);
$lead = (int) $pdo->lastInsertId();
foreach ($roles as $r) {
    $role->execute([$lead, $r]);
}
$coach->execute(['Leitung', 'Lena', $lead]); // ohne Eintrag in der Betreuerliste kann sie nichts in die Abrechnung übernehmen
$playerId = static function (string $lastName) use ($pdo): int {
    $st = $pdo->prepare('SELECT id FROM players WHERE last_name = ?');
    $st->execute([$lastName]);
    return (int) $st->fetchColumn();
};
// Erfundene Schulen für die Schulbefreiungen. Clausen bleibt ohne, damit der Hinweis zu sehen ist.
$school = $pdo->prepare('INSERT INTO player_private (player_id, school) VALUES (?, ?) ON DUPLICATE KEY UPDATE school = VALUES(school)');
$school->execute([$playerId('Vorschau-Albers'), "Beispiel-Oberschule, Klasse 6a\nFrau Beispiel"]);
$school->execute([$playerId('Vorschau-Hahn'), 'Muster-Gymnasium, Klasse 7b']);
$calendar = new App\Repo\CalendarRepo($pdo);
$tournaments = new App\Repo\TournamentRepo($pdo);
$planned = [
    // Titel, Ort, Beginn, Ende, Meldeschluss, Altersklassen, abgesagt, Priorität, Abweichung je AK, vorgemerkt
    ['Beispiel: Vorbereitungsturnier U15', 'Übungshausen', '2027-07-03', '2027-07-04', '2027-06-11', ['U15'], false, 1, [],
        ['Vorschau-Brandt', 'Vorschau-Dorn']], // wird unten in die Abrechnung übernommen
    ['Beispiel: Sommercup U13/U15', 'Musterstadt', '2027-07-17', '2027-07-18', '2027-06-25', ['U13', 'U15'], false, 1, ['U15' => 3],
        ['Vorschau-Albers', 'Vorschau-Clausen']],
    // Überschneidung mit dem Sommercup: gemeinsame AK U13, Ada Vorschau-Albers ist für beide vorgemerkt
    ['Beispiel: Sommer-Rangliste U13', 'Beispielhafen', '2027-07-18', '2027-07-18', '2027-07-02', ['U13'], false, 2, [], ['Vorschau-Albers']],
    ['Beispiel: Sommer-Open O19', null, '2027-07-24', '2027-07-25', null, ['O19'], false, null, [], []],
    // Ausnahme: Hanna Vorschau-Hahn ist 2027 noch U13
    ['Beispiel: Nachwuchspokal U17/U19', 'Musterstadt', '2027-08-07', '2027-08-08', '2027-07-16', ['U17', 'U19'], false, 2, [], ['Vorschau-Hahn']],
    ['Beispiel: Ferienturnier U17/U19', 'Beispielhafen', '2027-08-14', '2027-08-15', '2027-07-23', ['U17', 'U19'], true, null, [], []],
];
foreach ($planned as $i => [$title, $place, $start, $end, $deadline, $classes, $cancelled, $priority, $deviations, $nominated]) {
    $data = ['title' => $title, 'place' => $place, 'country' => 'Deutschland', 'start_date' => $start, 'end_date' => $end,
        'entry_deadline' => $deadline, 'organizer' => 'BVBB', 'cancelled' => $cancelled, 'classes' => array_fill_keys($classes, null)];
    $eventId = $calendar->create($data, null, $userIds['trainer']);
    $calendar->saveSource(null, $eventId, 'manual', null,
        App\Calendar\CalendarMatcher::sourceKey($start, 'BVBB', $title),
        App\Calendar\EventMerge::sourceValues($data + array_fill_keys(App\Calendar\EventMerge::FIELDS, null)), null);
    if ($priority !== null) {
        $calendar->setPriority($eventId, null, $priority, $lead);
    }
    foreach ($deviations as $ak => $p) {
        $calendar->setPriority($eventId, $ak, $p, $lead);
    }
    foreach ($nominated as $lastName) {
        $calendar->nominate($eventId, $playerId($lastName), $userIds['trainer']);
    }
    if ($i === 0) { // wie „In Turnierabrechnung übernehmen“
        $handedOver = $tournaments->create(['title' => $title, 'place' => $place, 'start_date' => $start, 'end_date' => $end, 'base_fee_cents' => 6000,
            'account' => 'Wettkämpfe BER/BRA'] + $fees, $userIds['trainer'], $tina);
        foreach ($calendar->nominees($eventId) as $p) {
            $tournaments->addParticipant($handedOver, $p['id'], ['fee_case' => 'normal', 'fee_cents' => 6000, 'fee_overridden' => false, 'fee_reason' => null]);
        }
        $calendar->linkTournament($eventId, $handedOver);
    }
}

// Ablauf und Ausdruck (Plan 2c, Task 6): jeder Status ist fest gespeichert, das Tagesdatum ändert daran nichts.
$flow = new App\Repo\TournamentFlowRepo($pdo, $tournaments);
$setStatus = $pdo->prepare('UPDATE tournaments SET status = ? WHERE id = ?');
$setStatus->execute(['accounting', $fid]);
$stage = static function (string $title, string $day, array $athletes, int $cents) use ($tournaments, $expense, $fees, $userIds, $tina, $glimmer, $tc, $playerId): int {
    $id = $tournaments->create(['title' => $title, 'place' => 'Übungshausen', 'start_date' => $day, 'end_date' => $day, 'base_fee_cents' => 6000,
        'account' => 'Wettkämpfe BER/BRA'] + $fees, $userIds['trainer'], $tina);
    $tc->execute([$id, $glimmer]);
    foreach ($athletes as [$name, $case, $fee]) {
        $tournaments->addParticipant($id, $playerId($name), ['fee_case' => $case, 'fee_cents' => $fee, 'fee_overridden' => false, 'fee_reason' => null]);
    }
    $expense->execute([$id, $day, 'Unterkunft', $cents === 9000 ? 'Storno Hotel' : 'Hotel', $cents, null, $userIds['trainer']]);
    return $id;
};
// Vereine mit Nummer, damit die Liste für netXP geht
$team = [['Vorschau-Brandt', 'normal', 6000], ['Vorschau-Clausen', 'normal', 6000], ['Vorschau-Fuchs', 'normal', 6000]];
$confirmAll = static function (int $id, string $at) use ($flow, $tina, $glimmer, $userIds): void {
    $flow->confirm($id, $tina, 'submitted', $at, $userIds['trainer']);
    $flow->confirm($id, $glimmer, 'none', $at, $userIds['trainer']);
};
$toReview = static function (int $id, string $day, string $at) use ($flow, $setStatus, $confirmAll): void {
    $confirmAll($id, $at);
    $flow->freeze(['id' => $id, 'start_date' => $day]);
    $setStatus->execute(['review', $id]);
};
$stage('Beispiel: In Planung', '2035-05-05', $team, 30000);
$toReview($stage('Beispiel: Zur Prüfung', '2026-04-18', $team, 30000), '2026-04-18', '2026-04-20 10:00:00');
$done = $stage('Beispiel: Geprüft', '2026-04-25', $team, 30000);
$toReview($done, '2026-04-25', '2026-04-27 10:00:00');
$flow->check($done, null, 'Paul Prüfer', '2026-04-29 10:00:00');
$cancelled = $stage('Beispiel: Ausgefallen', '2026-05-16', [['Vorschau-Brandt', 'cancel', 3000], ['Vorschau-Clausen', 'cancel', 3000]], 9000);
$setStatus->execute(['accounting', $cancelled]);
$second = $stage('Beispiel: Korrigierte Fassung', '2026-05-23', $team, 32500);
$toReview($second, '2026-05-23', '2026-05-26 10:00:00');
$flow->check($second, null, 'Paul Prüfer', '2026-05-28 10:00:00');
$flow->reopen($second, 'Beispiel: Rechnung nachgereicht');
$confirmAll($second, '2026-06-02 10:00:00');
$setStatus->execute(['review', $second]);
$flow->check($second, null, 'Paul Prüfer', '2026-06-04 10:00:00');

$in = (new App\Repo\TournamentRepo($pdo))->settlementInputs($fid);
$s = App\Domain\Settlement::compute($in['participants'], $in['expenses'], $in['incomes'], $in['coaches']);
$eur = static fn(int $c): string => number_format($c / 100, 2, ',', '.') . ' €';
$countOf = static fn(string $sql): int => (int) $pdo->query($sql)->fetchColumn();
echo 'Vorschau bereit: ', count($clubs), ' erfundene Vereine, ', $countOf('SELECT COUNT(*) FROM coaches'), ' Betreuer, ',
    $countOf('SELECT COUNT(*) FROM tournaments'), ' Turniere, ', $countOf('SELECT COUNT(*) FROM players'), " erfundene Spieler.\n";
echo 'Turnierplanung: ', count($planned), " erfundene Turniere im Jahr 2027, ",
    $countOf('SELECT COUNT(*) FROM calendar_nominations'), ' Vormerkungen, ',
    $countOf('SELECT COUNT(*) FROM calendar_events WHERE tournament_id IS NOT NULL'), " in die Abrechnung übernommen\n";
echo 'Abnahmefall Friedrichsdorf: Zuschuss ', $eur($s['subsidy_cents']), ' (Berlin ', $eur($s['split']['subsidy']['ber']),
    ', Brandenburg ', $eur($s['split']['subsidy']['bra']), ")\n";

$settle = static function (string $title) use ($pdo): array {
    $st = $pdo->prepare('SELECT id FROM tournaments WHERE title = ?');
    $st->execute([$title]);
    $tid = (int) $st->fetchColumn();
    $i = (new App\Repo\TournamentRepo($pdo))->settlementInputs($tid);
    return App\Domain\Settlement::compute($i['participants'], $i['expenses'], $i['incomes'], $i['coaches']);
};
foreach (['Beispiel: Internationales Jugendturnier U13/U15' => 'T2', 'Beispiel: Ranglistenturnier U15/U17 (Stolpersteine)' => 'T3'] as $title => $label) {
    $r = $settle($title);
    echo 'Beispielturnier ', $label, ': Zuschuss ', $eur($r['subsidy_cents']), ' (Berlin ', $eur($r['split']['subsidy']['ber']),
        ', Brandenburg ', $eur($r['split']['subsidy']['bra']), ")\n";
}
