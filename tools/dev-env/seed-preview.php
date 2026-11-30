<?php
declare(strict_types=1);

/*
 * Richtet die Test-Datenbank dieses Rechners für die lokale Vorschau ein: löscht ALLE Tabellen,
 * spielt die Migrationen ein und legt erfundene Vereine an (Namen wie in testdata/Testkaderliste_fiktiv.xlsx,
 * Kürzel leer). Spieler kommen über den Import in der Oberfläche dazu.
 * Aufruf: docker compose -f tools/dev-env/docker-compose.dev.yml run --rm php php tools/dev-env/seed-preview.php
 * Nur für Datenbanken, deren Name mit bvbb_test beginnt.
 */

require __DIR__ . '/../../src/autoload.php';
require __DIR__ . '/../../tests/support/assert.php';
require __DIR__ . '/../../tests/support/db.php';

use App\Auth\TestAuthProvider;
use App\Migrator;

$pdo = testPdo(); // prüft den Namen der Datenbank und löscht alle Tabellen
(new Migrator($pdo, __DIR__ . '/../../migrations'))->migrate();

$clubs = [
    ['SV Berliner Brauereien', 'BER', ['SVBB']],
    ['Berliner SC', 'BER', []],
    ['Pro Sport Berlin', 'BER', []],
    ['SG EBT Berlin', 'BER', []],
    ['BC Tempelhof', 'BER', []],
    ['TSV Tempelhof-Mariendorf', 'BER', []],
    ['SC Siemensstadt', 'BER', []],
    ['Zehlendorfer TSV', 'BER', []],
    ['TSV Spandau', 'BER', ['TSV-Spandau']],
    ['BG Neukölln', 'BER', []],
    ['BC Eintracht Südring', 'BER', []],
    ['Vfb Kiefholz', 'BER', []],
    ['BC Potsdam', 'BRA', []],
    ['SC Brandenburg', 'BRA', []],
    ['BC Schöneiche/Rüdersdorf', 'BRA', []],
    ['SG RW Neuenhagen', 'BRA', []],
];
$club = $pdo->prepare("INSERT INTO clubs (name, short, state) VALUES (?, '', ?)");
$alias = $pdo->prepare('INSERT INTO club_aliases (club_id, alias) VALUES (?, ?)');
foreach ($clubs as [$name, $state, $aliases]) {
    $club->execute([$name, $state]);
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

echo 'Vorschau bereit: ', count($clubs), " erfundene Vereine, 3 Betreuer, 1 Beispielturnier, keine Spieler.\n";
