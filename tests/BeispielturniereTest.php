<?php
declare(strict_types=1);

use App\Domain\Settlement;
use App\Migrator;
use App\Repo\TournamentRepo;

require_once __DIR__ . '/support/db.php';
require_once __DIR__ . '/../tools/dev-env/sql-file.php';

/**
 * Beispielturniere als wiederholbare SQL-Datei (testdata/beispielturniere.sql). Alle Namen erfunden.
 * Die Vereine entsprechen denen der Vorschau (Name, Bundesland).
 */
const BT_T1 = 'Beispiel: Ranglistenturnier U11/U13 (geplant)';
const BT_T2 = 'Beispiel: Internationales Jugendturnier U13/U15';
const BT_T3 = 'Beispiel: Ranglistenturnier U15/U17 (Stolpersteine)';

function bt_setup(): PDO
{
    $pdo = testPdo();
    (new Migrator($pdo, __DIR__ . '/../migrations'))->migrate();
    $club = $pdo->prepare("INSERT INTO clubs (name, short, state) VALUES (?, '', ?)");
    foreach ([
        ['SV Berliner Brauereien', 'BER'], ['Berliner SC', 'BER'], ['SG EBT Berlin', 'BER'], ['BC Tempelhof', 'BER'],
        ['SC Siemensstadt', 'BER'], ['BC Eintracht Südring', 'BER'], ['BC Potsdam', 'BRA'], ['SC Brandenburg', 'BRA'],
        ['SG RW Neuenhagen', 'BRA'],
    ] as [$name, $state]) {
        $club->execute([$name, $state]);
        if ($name === 'SV Berliner Brauereien') {
            $pdo->prepare('INSERT INTO club_aliases (club_id, alias) VALUES (?, ?)')->execute([(int) $pdo->lastInsertId(), 'SVBB']);
        }
    }
    return $pdo;
}

function bt_run(PDO $pdo): int
{
    return runSqlFile($pdo, __DIR__ . '/../testdata/beispielturniere.sql');
}

function bt_count(PDO $pdo, string $sql): int
{
    return (int) $pdo->query($sql)->fetchColumn();
}

function bt_id(PDO $pdo, string $title): int
{
    $st = $pdo->prepare('SELECT id FROM tournaments WHERE title = ?');
    $st->execute([$title]);
    $ids = $st->fetchAll(PDO::FETCH_COLUMN);
    assertSame(1, count($ids), 'Turniere mit Titel ' . $title);
    return (int) $ids[0];
}

function bt_settle(PDO $pdo, string $title): array
{
    $in = (new TournamentRepo($pdo))->settlementInputs(bt_id($pdo, $title));
    return Settlement::compute($in['participants'], $in['expenses'], $in['incomes'], $in['coaches']);
}

/** @return array<string, int> Erstattung je Betreuername */
function bt_balances(array $result): array
{
    $out = [];
    foreach ($result['reimbursements'] as $r) {
        $out[$r['name']] = $r['balance_cents'];
    }
    return $out;
}

function bt_counts(PDO $pdo): array
{
    return [
        'players' => bt_count($pdo, 'SELECT COUNT(*) FROM players'),
        'coaches' => bt_count($pdo, 'SELECT COUNT(*) FROM coaches'),
        'users' => bt_count($pdo, 'SELECT COUNT(*) FROM users'),
        'user_roles' => bt_count($pdo, 'SELECT COUNT(*) FROM user_roles'),
        'tournaments' => bt_count($pdo, 'SELECT COUNT(*) FROM tournaments'),
    ];
}

return [
    'legt drei Turniere an' => static function (): void {
        $pdo = bt_setup();
        $pdo->exec('UPDATE fee_settings SET guest_pct = 60 WHERE id = 1'); // Seed lässt den Satz leer; ohne Wert könnte die Prüfung nie scheitern
        bt_run($pdo);
        $fees = 60;
        foreach ([BT_T1, BT_T2, BT_T3] as $title) {
            $st = $pdo->prepare('SELECT status, guest_pct, sibling_pct, cancel_pct FROM tournaments WHERE title = ?');
            $st->execute([$title]);
            $rows = $st->fetchAll(PDO::FETCH_ASSOC);
            assertSame(1, count($rows), $title);
            assertSame('planning', $rows[0]['status'], $title);
            assertSame(75, (int) $rows[0]['sibling_pct'], $title);
            assertSame(50, (int) $rows[0]['cancel_pct'], $title);
            $expected = $title === BT_T3 ? null : $fees;
            $actual = $rows[0]['guest_pct'] === null ? null : (int) $rows[0]['guest_pct'];
            assertSame($expected, $actual, 'guest_pct ' . $title);
        }
    },

    'T1: vier Athleten, keine Ausgaben' => static function (): void {
        $pdo = bt_setup();
        bt_run($pdo);
        $id = bt_id($pdo, BT_T1);
        assertSame(4, bt_count($pdo, 'SELECT COUNT(*) FROM tournament_participants WHERE tournament_id = ' . $id));
        assertSame(0, bt_count($pdo, 'SELECT COUNT(*) FROM tournament_expenses WHERE tournament_id = ' . $id));
        assertSame(-60000, bt_settle($pdo, BT_T1)['subsidy_cents']);
    },

    'T2: Abrechnung' => static function (): void {
        $pdo = bt_setup();
        bt_run($pdo);
        $r = bt_settle($pdo, BT_T2);
        assertSame(['ber' => 5, 'bra' => 2, 'total' => 7, 'cancelled' => 0, 'guests' => 0, 'no_state' => 0], $r['heads']);
        assertSame(['total' => 485225, 'card' => 461730], $r['expenses']);
        assertSame(168750, $r['income']['fees']);
        assertSame(168750, $r['income']['total']);
        assertSame(316475, $r['subsidy_cents']);
        assertSame(['total' => 485225, 'ber' => 346589, 'bra' => 138636], $r['split']['expenses']);
        assertSame(['total' => 168750, 'ber' => 120536, 'bra' => 48214], $r['split']['income']);
        assertSame(['total' => 316475, 'ber' => 226053, 'bra' => 90422], $r['split']['subsidy']);
        assertSame(['Feder, Finn' => 6620, 'Netz, Nele' => 16875, 'Training, Tina' => 0], bt_balances($r));
    },

    'T3: Abrechnung mit Vorschuss, Absage, ohne Verein' => static function (): void {
        $pdo = bt_setup();
        bt_run($pdo);
        $r = bt_settle($pdo, BT_T3);
        assertSame(['ber' => 1, 'bra' => 1, 'total' => 2, 'cancelled' => 1, 'guests' => 0, 'no_state' => 1], $r['heads']);
        assertSame(['total' => 144988, 'card' => 125700], $r['expenses']);
        assertSame(52500, $r['income']['fees']);
        assertSame(52500, $r['income']['total']);
        assertSame(92488, $r['subsidy_cents']);
        assertSame(['total' => 144988, 'ber' => 72494, 'bra' => 72494], $r['split']['expenses']);
        assertSame(['total' => 52500, 'ber' => 26250, 'bra' => 26250], $r['split']['income']);
        assertSame(['total' => 92488, 'ber' => 46244, 'bra' => 46244], $r['split']['subsidy']);
        assertSame(['Training, Tina' => 9288], bt_balances($r));
    },

    'zweimal einspielen ändert die Zahl der Spieler, Betreuer, Benutzer und Rollen nicht' => static function (): void {
        $pdo = bt_setup();
        bt_run($pdo);
        $first = bt_counts($pdo);
        $participants = bt_count($pdo, 'SELECT COUNT(*) FROM tournament_participants');
        $expenses = bt_count($pdo, 'SELECT COUNT(*) FROM tournament_expenses');
        bt_run($pdo);
        assertSame($first, bt_counts($pdo));
        assertSame($participants, bt_count($pdo, 'SELECT COUNT(*) FROM tournament_participants'));
        assertSame($expenses, bt_count($pdo, 'SELECT COUNT(*) FROM tournament_expenses'));
        foreach ([BT_T1, BT_T2, BT_T3] as $title) {
            bt_id($pdo, $title);
        }
        assertSame(3, $first['tournaments']);
        assertSame(2, bt_count($pdo, "SELECT COUNT(*) FROM users WHERE subject IN ('test:trainer', 'test:trainer-kaderpflege')"));
        assertSame(3, $first['user_roles']);
    },

    'vorhandener Spieler wird genommen und nicht geändert' => static function (): void {
        $pdo = bt_setup();
        $pdo->exec("INSERT INTO players (last_name, first_name, club_name, gender, birth_year, nuliga_id)
            VALUES ('Dietzel', 'Paula', 'BC Tempelhof', 'w', 2012, '08-000123')");
        $before = (int) $pdo->lastInsertId();
        bt_run($pdo);
        $rows = $pdo->query("SELECT id, club_name, birth_year, nuliga_id FROM players WHERE last_name = 'Dietzel' AND first_name = 'Paula'")
            ->fetchAll(PDO::FETCH_ASSOC);
        assertSame(1, count($rows));
        assertSame($before, (int) $rows[0]['id']);
        assertSame('BC Tempelhof', $rows[0]['club_name']);
        assertSame(2012, (int) $rows[0]['birth_year']);
        assertSame('08-000123', $rows[0]['nuliga_id']);
        $st = $pdo->prepare('SELECT COUNT(*) FROM tournament_participants WHERE tournament_id = ? AND player_id = ?');
        $st->execute([bt_id($pdo, BT_T2), $before]);
        assertSame(1, (int) $st->fetchColumn());
    },

    'Testperson mit anderem Betreuer verknüpft' => static function (): void {
        $pdo = bt_setup();
        $pdo->exec("INSERT INTO users (subject, name, email) VALUES ('test:trainer', 'Tina Training', 'trainer@example.org')");
        $uid = (int) $pdo->lastInsertId();
        $pdo->prepare("INSERT INTO coaches (last_name, first_name, user_id) VALUES ('Probe', 'Pia', ?)")->execute([$uid]);
        $pia = (int) $pdo->lastInsertId();
        bt_run($pdo);
        foreach ([BT_T1, BT_T2, BT_T3] as $title) {
            $st = $pdo->prepare('SELECT COUNT(*) FROM tournament_coaches WHERE tournament_id = ? AND coach_id = ?');
            $st->execute([bt_id($pdo, $title), $pia]);
            assertSame(1, (int) $st->fetchColumn(), $title);
        }
        assertSame(0, bt_count($pdo, "SELECT COUNT(*) FROM coaches WHERE last_name = 'Training' AND first_name = 'Tina'"));
        assertSame($uid, (int) $pdo->query('SELECT user_id FROM coaches WHERE id = ' . $pia)->fetchColumn());
    },

    'vorhandene Tina ohne Konto wird verknüpft' => static function (): void {
        $pdo = bt_setup();
        $pdo->exec("INSERT INTO coaches (last_name, first_name, user_id) VALUES ('Training', 'Tina', NULL)");
        $old = (int) $pdo->lastInsertId();
        bt_run($pdo);
        $uid = (int) $pdo->query("SELECT id FROM users WHERE subject = 'test:trainer'")->fetchColumn();
        assertSame(1, bt_count($pdo, "SELECT COUNT(*) FROM coaches WHERE last_name = 'Training' AND first_name = 'Tina'"));
        assertSame($uid, (int) $pdo->query('SELECT user_id FROM coaches WHERE id = ' . $old)->fetchColumn());
        foreach ([BT_T1, BT_T2, BT_T3] as $title) {
            $st = $pdo->prepare('SELECT COUNT(*) FROM tournament_coaches WHERE tournament_id = ? AND coach_id = ?');
            $st->execute([bt_id($pdo, $title), $old]);
            assertSame(1, (int) $st->fetchColumn(), $title);
        }
    },

    'fremdes Turnier bleibt' => static function (): void {
        $pdo = bt_setup();
        $pdo->exec("INSERT INTO players (last_name, first_name, club_name) VALUES ('Fremd', 'Fritz', '')");
        $player = (int) $pdo->lastInsertId();
        $pdo->exec("INSERT INTO tournaments (title, place, start_date, end_date, base_fee_cents, sibling_pct, cancel_pct)
            VALUES ('Eigenes Turnier', 'Irgendwo', '2026-05-01', '2026-05-02', 1000, 75, 50)");
        $tid = (int) $pdo->lastInsertId();
        $pdo->exec("INSERT INTO tournament_participants (tournament_id, player_id, fee_case, fee_cents) VALUES ($tid, $player, 'normal', 1000)");
        $pdo->exec("INSERT INTO tournament_expenses (tournament_id, cost_item, amount_cents) VALUES ($tid, 'Reisekosten', 500)");
        bt_run($pdo);
        assertSame(1, bt_count($pdo, "SELECT COUNT(*) FROM tournaments WHERE id = $tid AND title = 'Eigenes Turnier'"));
        assertSame(1, bt_count($pdo, "SELECT COUNT(*) FROM tournament_participants WHERE tournament_id = $tid"));
        assertSame(1, bt_count($pdo, "SELECT COUNT(*) FROM tournament_expenses WHERE tournament_id = $tid AND amount_cents = 500"));
    },

    'Fehler lässt nichts zurück' => static function (): void {
        $pdo = bt_setup();
        $sql = (string) file_get_contents(__DIR__ . '/../testdata/beispielturniere.sql');
        $pos = strrpos($sql, 'COMMIT');
        assertTrue($pos !== false, 'COMMIT in der Datei');
        $broken = substr($sql, 0, $pos) . "SELECT * FROM gibt_es_nicht;\n" . substr($sql, $pos);
        $tmp = tempnam(sys_get_temp_dir(), 'bt');
        file_put_contents($tmp, $broken);
        try {
            assertThrows(static fn() => runSqlFile($pdo, $tmp), Throwable::class);
        } finally {
            unlink($tmp);
        }
        assertSame(0, bt_count($pdo, 'SELECT COUNT(*) FROM tournaments'));
        assertSame(0, bt_count($pdo, "SELECT COUNT(*) FROM coaches WHERE last_name IN ('Netz', 'Feder')"));
        assertSame(false, $pdo->inTransaction());
    },

    'Datei enthält kein INSERT in audit_log und schema_migrations' => static function (): void {
        $sql = (string) file_get_contents(__DIR__ . '/../testdata/beispielturniere.sql');
        assertSame(0, preg_match('/INSERT\s+(IGNORE\s+)?INTO\s+`?(audit_log|schema_migrations)/i', $sql));
    },
];
