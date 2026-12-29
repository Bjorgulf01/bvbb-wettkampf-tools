<?php
declare(strict_types=1);

use App\Migrator;

require_once __DIR__ . '/support/db.php';

const MIGRATIONS_DIR = __DIR__ . '/../migrations';

/** Rechte-Matrix aus den Plänen (Etappe 1, Turnierabrechnung, Turnierplanung S10), sortiert nach Rolle und Gruppe. */
function expectedGrants(): array
{
    $matrix = [
        //                          admin    roster   health   review   coach    lead     basic
        'player.basic'           => ['write', 'write', 'read',  'read',  'read',  'read',  'read'],
        'player.roster'          => ['write', 'write', 'read',  'read',  'read',  'read',  null],
        'player.private'         => ['write', 'write', null,    null,    null,    null,    null],
        'player.health_light'    => ['read',  'read',  'read',  'read',  'read',  'read',  null],
        'clubs'                  => ['write', 'write', 'read',  'read',  'read',  'read',  'read'],
        'users'                  => ['write', null,    null,    null,    null,    null,    null],
        'audit'                  => ['read',  null,    null,    'read',  null,    null,    null],
        // Turnierabrechnung Stufe 2a (Migration 005)
        'tournaments'            => ['write', null,    null,    null,    'write', 'write', null],
        'tournaments.all'        => ['write', null,    null,    'read',  null,    null,    null],
        'coaches'                => ['write', 'write', 'read',  'read',  'read',  'read',  'read'],
        'settings.fees'          => ['write', null,    null,    null,    null,    null,    null],
        // Turnierplanung (Migration 008)
        'calendar'               => ['read',  'read',  null,    'read',  'read',  'read',  null],
        'calendar.import'        => ['write', null,    null,    null,    null,    'write', null],
        'calendar.priority'      => ['write', null,    null,    'write', 'read',  'write', null],
        'calendar.nominations'   => ['write', null,    null,    'read',  'write', 'write', null],
        // Schulbefreiungen (Migration 009)
        'calendar.school_letters' => ['read', null,    null,    null,    null,    null,    null],
        // Turnierabrechnung Stufe 2c (Migration 011)
        'tournaments.review'     => ['write', null,    null,    'write', null,    null,    null],
        'tournaments.export'     => ['write', null,    null,    'write', null,    null,    null],
    ];
    $roles = ['admin', 'roster_editor', 'health_staff', 'reviewer', 'coach', 'lead_coach', 'basic'];
    $out = [];
    foreach ($matrix as $group => $modes) {
        foreach ($modes as $i => $mode) {
            if ($mode !== null) {
                $out[] = $roles[$i] . ' ' . $group . ' ' . $mode;
            }
        }
    }
    sort($out);
    return $out;
}

/** Legt ein erfundenes Kalenderturnier an und liefert seine ID. */
$calendarEvent = static function (PDO $pdo): int {
    $pdo->exec("INSERT INTO calendar_events (title, start_date, end_date, organizer)
        VALUES ('Muster-Cup', '2027-01-09', '2027-01-10', 'DBV')");
    return (int) $pdo->lastInsertId();
};

return [
    'splitStatements beachtet Strings und Kommentare' => function (): void {
        $sql = "-- Kommentar; mit Semikolon\n"
            . "CREATE TABLE a (x INT); /* block; */\n"
            . "INSERT INTO a VALUES ('Müßig; ''zitiert''');\n"
            . "# noch ein Kommentar;\n"
            . "INSERT INTO a VALUES (\"x;y\")";
        assertSame([
            'CREATE TABLE a (x INT)',
            "INSERT INTO a VALUES ('Müßig; ''zitiert''')",
            'INSERT INTO a VALUES ("x;y")',
        ], Migrator::splitStatements($sql));
    },
    'jede Migrationsdatei trägt sich am Ende selbst ein' => function (): void {
        $files = glob(MIGRATIONS_DIR . '/*.sql') ?: [];
        assertTrue(count($files) >= 2, 'Migrationsdateien fehlen');
        foreach ($files as $file) {
            $statements = Migrator::splitStatements((string) file_get_contents($file));
            $last = end($statements);
            assertTrue(
                str_contains($last, 'schema_migrations') && str_contains($last, "'" . basename($file) . "'"),
                basename($file) . ': letzte Anweisung trägt die Datei nicht in schema_migrations ein'
            );
        }
    },
    'splitStatements lehnt ausführbare Kommentare ab' => function (): void {
        assertThrows(fn() => Migrator::splitStatements('/*!40101 SET NAMES utf8 */;'), InvalidArgumentException::class);
    },
    'migrate wendet Dateien einmal an' => function (): void {
        $pdo = testPdo();
        $m = new Migrator($pdo, MIGRATIONS_DIR);
        $all = array_map('basename', glob(MIGRATIONS_DIR . '/*.sql'));
        sort($all, SORT_STRING);
        assertSame(['001_core.sql', '002_seed_roles.sql'], array_slice($all, 0, 2));
        assertSame($all, $m->migrate());
        assertSame([], $m->migrate());
        $files = $pdo->query('SELECT filename FROM schema_migrations ORDER BY filename')->fetchAll(PDO::FETCH_COLUMN);
        sort($files, SORT_STRING);
        assertSame($all, $files);
    },
    'abgebrochene DDL-Migration lässt sich erneut ausführen' => function (): void {
        $pdo = testPdo();
        // Simuliert einen Abbruch mitten in 001: ein Teil der Tabellen existiert schon, nichts ist vermerkt.
        $statements = Migrator::splitStatements((string) file_get_contents(MIGRATIONS_DIR . '/001_core.sql'));
        foreach (array_slice($statements, 0, 4) as $s) {
            $pdo->exec($s);
        }
        $applied = (new Migrator($pdo, MIGRATIONS_DIR))->migrate();
        assertSame('001_core.sql', $applied[0]);
    },
    'subject unterscheidet Groß- und Kleinschreibung' => function (): void {
        $pdo = migratedPdo();
        $ins = $pdo->prepare('INSERT INTO users (subject, name) VALUES (?, ?)');
        $ins->execute(['aB12', 'Erika Beispiel']);
        $ins->execute(['ab12', 'Max Muster']);
        $sel = $pdo->prepare('SELECT name FROM users WHERE subject = ?');
        $sel->execute(['ab12']);
        assertSame(['Max Muster'], $sel->fetchAll(PDO::FETCH_COLUMN));
        $sel->execute(['ab12 ']);
        assertSame([], $sel->fetchAll(PDO::FETCH_COLUMN), 'Leerzeichen am Ende zählen');
    },
    'Bundesland nur BER, BRA oder leer, exakt geschrieben' => function (): void {
        $pdo = migratedPdo();
        $ins = $pdo->prepare('INSERT INTO clubs (name, state) VALUES (?, ?)');
        $ins->execute(['Verein A', 'BER']);
        $ins->execute(['Verein B', 'BRA']);
        $ins->execute(['Verein C', null]);
        foreach (['ber', 'Bra', 'XYZ', 'BE'] as $bad) {
            assertThrows(fn() => $ins->execute(['Verein X', $bad]), PDOException::class);
        }
    },
    'zu lange Werte werden abgelehnt statt abgeschnitten' => function (): void {
        $pdo = migratedPdo();
        $ins = $pdo->prepare('INSERT INTO players (last_name, first_name) VALUES (?, ?)');
        assertThrows(fn() => $ins->execute([str_repeat('ä', 101), 'X']), PDOException::class);
    },
    'Verbindung rechnet in UTC (Zeitstempel im Protokoll)' => function (): void {
        $pdo = testConnection();
        assertSame('+00:00', $pdo->query('SELECT @@session.time_zone')->fetchColumn());
        $db = strtotime($pdo->query('SELECT NOW()')->fetchColumn() . ' UTC');
        assertTrue(abs($db - time()) < 300, 'NOW() entspricht der UTC-Zeit');
    },
    'per phpMyAdmin eingespielte Datei wird nicht erneut angewendet' => function (): void {
        $pdo = testPdo();
        // Wie ein Import in phpMyAdmin: die Datei Anweisung für Anweisung ausführen.
        foreach (Migrator::splitStatements((string) file_get_contents(MIGRATIONS_DIR . '/001_core.sql')) as $s) {
            $pdo->exec($s);
        }
        $applied = (new Migrator($pdo, MIGRATIONS_DIR))->migrate();
        assertSame('002_seed_roles.sql', $applied[0]);
        assertTrue(!in_array('001_core.sql', $applied, true), '001 nicht erneut angewendet');
    },
    '003: Jahrgang wird einmal an den Geburtstag angeglichen, ohne Protokoll' => function (): void {
        $pdo = testPdo();
        $dir = sys_get_temp_dir() . '/bvbb_mig_' . bin2hex(random_bytes(4));
        mkdir($dir);
        try {
            foreach (['001_core.sql', '002_seed_roles.sql'] as $f) {
                copy(MIGRATIONS_DIR . '/' . $f, $dir . '/' . $f);
            }
            (new Migrator($pdo, $dir))->migrate();
            $pdo->exec("INSERT INTO players (id, last_name, first_name, club_name, birth_year, active) VALUES
                (1, 'Köppen', 'Arvid', '', 2015, 1),
                (2, 'Müßig', 'Lotta', '', 2008, 1),
                (3, 'Weißkopf', 'Ivo', '', NULL, 1),
                (4, 'Özdemir', 'Mira', '', 2011, 1)");
            $pdo->exec("INSERT INTO player_private (player_id, birth_date) VALUES
                (1, '2014-09-14'), (2, NULL), (3, '2016-03-01')");
            copy(MIGRATIONS_DIR . '/003_birth_year_from_date.sql', $dir . '/003_birth_year_from_date.sql');
            assertSame(['003_birth_year_from_date.sql'], (new Migrator($pdo, $dir))->migrate());
            $years = $pdo->query('SELECT id, birth_year FROM players ORDER BY id')->fetchAll(PDO::FETCH_KEY_PAIR);
            assertSame([1 => 2014, 2 => 2008, 3 => 2016, 4 => 2011], array_map('intval', $years),
                'abweichend angeglichen, ohne Datum unverändert, ohne Jahrgang gesetzt, ohne private Zeile unverändert');
            assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM audit_log')->fetchColumn(), 'kein Protokolleintrag');
            assertSame(1, (int) $pdo->query("SELECT COUNT(*) FROM schema_migrations WHERE filename = '003_birth_year_from_date.sql'")->fetchColumn());
        } finally {
            array_map('unlink', glob($dir . '/*.sql'));
            rmdir($dir);
        }
    },
    'fehlerhafte Migration wird nicht als angewendet vermerkt' => function (): void {
        $pdo = testPdo();
        $dir = sys_get_temp_dir() . '/bvbb_mig_' . bin2hex(random_bytes(4));
        mkdir($dir);
        try {
            file_put_contents($dir . '/001_ok.sql', 'CREATE TABLE t_ok (id INT PRIMARY KEY) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;');
            file_put_contents($dir . '/002_bad.sql', "INSERT INTO t_ok VALUES (1);\nINSERT INTO gibt_es_nicht VALUES (1);");
            $m = new Migrator($pdo, $dir);
            assertThrows(fn() => $m->migrate(), PDOException::class);
            $files = $pdo->query('SELECT filename FROM schema_migrations')->fetchAll(PDO::FETCH_COLUMN);
            assertSame(['001_ok.sql'], $files);
            assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM t_ok')->fetchColumn(), 'Transaktion zurückgerollt');
        } finally {
            array_map('unlink', glob($dir . '/*.sql'));
            rmdir($dir);
        }
    },
    'Rollen und Rechte nach Plan' => function (): void {
        $pdo = migratedPdo();
        $keys = $pdo->query('SELECT role_key FROM roles ORDER BY role_key')->fetchAll(PDO::FETCH_COLUMN);
        assertSame(['admin', 'basic', 'coach', 'health_staff', 'lead_coach', 'reviewer', 'roster_editor'], $keys);

        $coachPrivate = $pdo->query(
            "SELECT COUNT(*) FROM role_permissions p JOIN roles r ON r.id = p.role_id
             WHERE r.role_key = 'coach' AND p.perm_group = 'player.private'"
        )->fetchColumn();
        assertSame(0, (int) $coachPrivate, 'coach hat keine Rechte auf player.private');

        $coachLight = $pdo->query(
            "SELECT p.mode FROM role_permissions p JOIN roles r ON r.id = p.role_id
             WHERE r.role_key = 'coach' AND p.perm_group = 'player.health_light'"
        )->fetchColumn();
        assertSame('read', $coachLight, 'coach liest player.health_light');

        $grants = $pdo->query(
            "SELECT CONCAT(r.role_key, ' ', p.perm_group, ' ', p.mode) FROM role_permissions p
             JOIN roles r ON r.id = p.role_id"
        )->fetchAll(PDO::FETCH_COLUMN);
        sort($grants);
        assertSame(expectedGrants(), $grants);
    },
    'Umlaute und ß überstehen Speichern und Laden' => function (): void {
        $pdo = migratedPdo();
        $names = ['Müßig', 'Köppen', 'Weißkopf', 'Möllendorf'];
        $ins = $pdo->prepare('INSERT INTO players (last_name, first_name, club_name) VALUES (?, ?, ?)');
        foreach ($names as $n) {
            $ins->execute([$n, 'Jürgen', 'SV Grün-Weiß Bärenstadt']);
        }
        $rows = $pdo->query('SELECT last_name, first_name, club_name FROM players ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
        assertSame($names, array_column($rows, 'last_name'));
        assertSame('Jürgen', $rows[0]['first_name']);
        assertSame('SV Grün-Weiß Bärenstadt', $rows[0]['club_name']);

        $sel = $pdo->prepare('SELECT COUNT(*) FROM players WHERE last_name = ?');
        $sel->execute(['Müßig']);
        assertSame(1, (int) $sel->fetchColumn(), 'Suche mit Umlaut über vorbereitete Abfrage');
    },
    'Tabellen nutzen InnoDB und utf8mb4_unicode_ci' => function (): void {
        $pdo = migratedPdo();
        $rows = $pdo->query(
            'SELECT TABLE_NAME, ENGINE, TABLE_COLLATION FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = DATABASE() ORDER BY TABLE_NAME'
        )->fetchAll(PDO::FETCH_ASSOC);
        $tables = array_column($rows, 'TABLE_NAME');
        sort($tables, SORT_STRING);
        assertSame([
            'audit_log', 'calendar_event_classes', 'calendar_event_sources', 'calendar_events', 'calendar_imports',
            'calendar_nominations', 'club_aliases', 'clubs', 'coaches', 'fee_settings', 'player_private', 'players',
            'role_permissions', 'roles', 'schema_migrations', 'setting_lists',
            'tournament_coaches', 'tournament_expenses', 'tournament_exports', 'tournament_incomes', 'tournament_participants', 'tournaments',
            'user_roles', 'users',
        ], $tables);
        foreach ($rows as $r) {
            assertSame('InnoDB', $r['ENGINE'], $r['TABLE_NAME']);
            assertSame('utf8mb4_unicode_ci', $r['TABLE_COLLATION'], $r['TABLE_NAME']);
        }
    },
    'fee_settings hat genau eine Zeile mit den Vorgaben' => function (): void {
        $pdo = migratedPdo();
        $rows = $pdo->query('SELECT id, sibling_pct, cancel_pct, guest_pct FROM fee_settings')->fetchAll(PDO::FETCH_ASSOC);
        assertSame([['id' => 1, 'sibling_pct' => 75, 'cancel_pct' => 50, 'guest_pct' => null]], array_map(
            fn($r) => ['id' => (int) $r['id'], 'sibling_pct' => (int) $r['sibling_pct'],
                'cancel_pct' => (int) $r['cancel_pct'], 'guest_pct' => $r['guest_pct']],
            $rows
        ));
        assertThrows(fn() => $pdo->exec('INSERT INTO fee_settings (id, sibling_pct, cancel_pct) VALUES (2, 75, 50)'), PDOException::class);
        assertThrows(fn() => $pdo->exec('UPDATE fee_settings SET sibling_pct = 1001 WHERE id = 1'), PDOException::class);
    },
    'setting_lists mit Kostenpunkten und Konten in fester Reihenfolge' => function (): void {
        $pdo = migratedPdo();
        $list = function (string $kind) use ($pdo): array {
            $st = $pdo->prepare('SELECT position, label FROM setting_lists WHERE kind = ? AND active = 1 ORDER BY position');
            $st->execute([$kind]);
            $rows = $st->fetchAll(PDO::FETCH_ASSOC);
            assertSame(range(1, count($rows)), array_map('intval', array_column($rows, 'position')), $kind . ': position 1 bis n');
            return array_column($rows, 'label');
        };
        assertSame(['Reisekosten', 'Unterkunft', 'Unterkunftsverpflegung', 'Verpflegung', 'Bälle', 'Startgeld', 'sonstige Kosten'],
            $list('cost_item'));
        assertSame([
            'Wettkämpfe BER/BRA', 'Wettkämpfe BER', 'Sonstige Kosten LS BER', 'Sonstige Kosten LLZ BER',
            'Maßnahmen BVBB BER', 'Maßn. BVBB BER/BRA', 'Lehrgänge DBV BRA/BER', 'Lehrgänge DBV BRA',
            'Lehrgänge DBV BER', 'Lehrgänge BVBB', 'Honorare LLZ BER', 'Hon. Stg. Maßn. BRA',
            'Hon. Stg. Maßn. BER/BRA', 'Hon. Stg. Maßn. BER',
        ], $list('account'));
    },
    'Turnier mit Ende vor dem Anfang wird abgelehnt' => function (): void {
        $pdo = migratedPdo();
        $ins = $pdo->prepare('INSERT INTO tournaments (title, place, start_date, end_date, base_fee_cents, sibling_pct, cancel_pct)
            VALUES (?, ?, ?, ?, 15000, 75, 50)');
        $ins->execute(['A-RLT', 'Friedrichsdorf', '2026-12-30', '2027-01-02']);
        assertThrows(fn() => $ins->execute(['A-RLT', 'Friedrichsdorf', '2026-03-01', '2026-02-27']), PDOException::class);
        assertSame(1, (int) $pdo->query('SELECT COUNT(*) FROM tournaments')->fetchColumn());
        $row = $pdo->query('SELECT kind, status FROM tournaments')->fetch(PDO::FETCH_ASSOC);
        assertSame(['kind' => 'tournament', 'status' => 'planning'], $row);
    },
    'Migrationen 010 und 012 lassen sich nach einem Abbruch wiederholen' => function (): void {
        $pdo = migratedPdo();
        $files = ['010_tournament_flow.sql', '012_frozen_club.sql'];
        $pdo->exec("DELETE FROM schema_migrations WHERE filename IN ('" . implode("', '", $files) . "')");
        assertSame($files, (new Migrator($pdo, MIGRATIONS_DIR))->migrate());
        $keys = static fn(string $table, string $target): int => (int) $pdo->query("SELECT COUNT(*) FROM information_schema.REFERENTIAL_CONSTRAINTS
            WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = '$table' AND REFERENCED_TABLE_NAME = '$target'")->fetchColumn();
        assertSame([1, 1], [$keys('tournament_coaches', 'users'), $keys('tournament_participants', 'clubs')], 'Fremdschlüssel nur einmal');
    },
    'Turnierablauf: Vorgaben der neuen Spalten (Migration 010)' => function (): void {
        $pdo = migratedPdo();
        $pdo->exec("INSERT INTO tournaments (title, place, start_date, end_date, base_fee_cents, sibling_pct, cancel_pct)
            VALUES ('A-RLT', 'Friedrichsdorf', '2026-02-27', '2026-03-01', 15000, 75, 50)");
        $t = (int) $pdo->lastInsertId();
        assertSame(['reviewed_name' => null, 'revision' => 1, 'replaced_checked_at' => null],
            $pdo->query('SELECT reviewed_name, revision, replaced_checked_at FROM tournaments')->fetch(PDO::FETCH_ASSOC));
        $pdo->exec("INSERT INTO coaches (last_name, first_name) VALUES ('Muster', 'Jana')");
        $c = (int) $pdo->lastInsertId();
        $pdo->exec("INSERT INTO tournament_coaches (tournament_id, coach_id) VALUES ($t, $c)");
        assertSame(['confirmation' => null, 'confirmed_by' => null],
            $pdo->query('SELECT confirmation, confirmed_by FROM tournament_coaches')->fetch(PDO::FETCH_ASSOC));
        assertThrows(fn() => $pdo->exec('UPDATE tournament_coaches SET confirmed_by = 9999'), PDOException::class);
        $pdo->exec("INSERT INTO tournament_expenses (tournament_id, cost_item, amount_cents) VALUES ($t, 'Reisekosten', 520)");
        assertSame(null, $pdo->query('SELECT frozen_payer_name FROM tournament_expenses')->fetchColumn());
    },
    'Löschen eines Turniers löscht Athleten, Betreuer, Ausgaben und Einnahmen' => function (): void {
        $pdo = migratedPdo();
        $pdo->exec("INSERT INTO players (last_name, first_name) VALUES ('Muster', 'Mia')");
        $playerId = (int) $pdo->lastInsertId();
        $pdo->exec("INSERT INTO coaches (last_name, first_name) VALUES ('Muster', 'Jana')");
        $coachId = (int) $pdo->lastInsertId();
        $pdo->exec("INSERT INTO tournaments (title, place, start_date, end_date, base_fee_cents, sibling_pct, cancel_pct)
            VALUES ('A-RLT', 'Friedrichsdorf', '2026-02-27', '2026-03-01', 15000, 75, 50)");
        $t = (int) $pdo->lastInsertId();
        $pdo->exec("INSERT INTO tournament_coaches (tournament_id, coach_id) VALUES ($t, $coachId)");
        $pdo->exec("INSERT INTO tournament_participants (tournament_id, player_id, fee_case, fee_cents) VALUES ($t, $playerId, 'normal', 15000)");
        assertThrows(fn() => $pdo->exec("INSERT INTO tournament_participants (tournament_id, player_id, fee_case, fee_cents) VALUES ($t, $playerId, 'normal', 15000)"),
            PDOException::class);
        $pdo->exec("INSERT INTO tournament_expenses (tournament_id, cost_item, amount_cents, payer_coach_id) VALUES ($t, 'Reisekosten', 520, $coachId)");
        $pdo->exec("INSERT INTO tournament_incomes (tournament_id, description, amount_cents) VALUES ($t, 'Zuschuss Verein für Bälle', 2000)");
        $pdo->exec("INSERT INTO tournament_exports (tournament_id, kind, rows_json) VALUES ($t, 'netxp', '[]')");
        $pdo->exec("DELETE FROM tournaments WHERE id = $t");
        foreach (['tournament_coaches', 'tournament_participants', 'tournament_expenses', 'tournament_incomes', 'tournament_exports'] as $table) {
            assertSame(0, (int) $pdo->query("SELECT COUNT(*) FROM $table")->fetchColumn(), $table);
        }
        assertSame(1, (int) $pdo->query('SELECT COUNT(*) FROM players')->fetchColumn(), 'Spieler bleibt');
        assertSame(1, (int) $pdo->query('SELECT COUNT(*) FROM coaches')->fetchColumn(), 'Betreuer bleibt');
    },
    'players.nuliga_id ist eindeutig, leer mehrfach erlaubt' => function (): void {
        $pdo = migratedPdo();
        $ins = $pdo->prepare('INSERT INTO players (last_name, first_name, nuliga_id) VALUES (?, ?, ?)');
        $ins->execute(['Muster', 'Mia', '08-000123']);
        $ins->execute(['Muster', 'Max', null]);
        $ins->execute(['Muster', 'Moritz', null]);
        assertThrows(fn() => $ins->execute(['Muster', 'Mila', '08-000123']), PDOException::class);
        $cols = $pdo->query("SELECT COLUMN_NAME FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'players' ORDER BY ORDINAL_POSITION")->fetchAll(PDO::FETCH_COLUMN);
        assertSame('nuliga_id', $cols[array_search('list_no', $cols, true) + 1], 'nuliga_id steht nach list_no');
    },
    'lead_coach hat jedes Recht von coach, mindestens in derselben Stufe' => function (): void {
        $pdo = migratedPdo();
        $of = static function (string $role) use ($pdo): array {
            $st = $pdo->prepare('SELECT p.perm_group, p.mode FROM role_permissions p JOIN roles r ON r.id = p.role_id WHERE r.role_key = ?');
            $st->execute([$role]);
            return $st->fetchAll(PDO::FETCH_KEY_PAIR);
        };
        $lead = $of('lead_coach');
        $coach = $of('coach');
        assertTrue(count($coach) > 0, 'coach hat Rechte');
        foreach ($coach as $group => $mode) {
            assertTrue(($lead[$group] ?? null) === 'write' || ($lead[$group] ?? null) === $mode, $group . ' fehlt oder ist schwächer');
        }
    },
    'Kalender: Priorität 1 bis 5 oder offen, am Turnier und je AK' => function () use ($calendarEvent): void {
        $pdo = migratedPdo();
        $id = $calendarEvent($pdo);
        $pdo->exec("INSERT INTO calendar_event_classes (event_id, ak) VALUES ($id, 'U13')");
        foreach (['calendar_events' => 'id', 'calendar_event_classes' => 'event_id'] as $table => $key) {
            foreach (['1', '5', 'NULL'] as $ok) {
                $pdo->exec("UPDATE $table SET priority = $ok WHERE $key = $id");
            }
            foreach (['0', '6'] as $bad) {
                assertThrows(fn() => $pdo->exec("UPDATE $table SET priority = $bad WHERE $key = $id"), PDOException::class);
            }
        }
    },
    'Kalender: Ende vor dem Anfang und unbekannte AK werden abgelehnt' => function () use ($calendarEvent): void {
        $pdo = migratedPdo();
        $id = $calendarEvent($pdo);
        assertThrows(fn() => $pdo->exec("UPDATE calendar_events SET end_date = '2027-01-08' WHERE id = $id"), PDOException::class);
        foreach (['U22', 'U9', ''] as $bad) {
            assertThrows(fn() => $pdo->exec("INSERT INTO calendar_event_classes (event_id, ak) VALUES ($id, '$bad')"), PDOException::class);
        }
        $pdo->exec("INSERT INTO calendar_event_classes (event_id, ak) VALUES ($id, 'O19')");
    },
    'Löschen eines Kalenderturniers löscht AK, Quellen und Vormerkungen' => function () use ($calendarEvent): void {
        $pdo = migratedPdo();
        $id = $calendarEvent($pdo);
        $pdo->exec("INSERT INTO users (subject, name) VALUES ('test:x', 'Xaver Muster')");
        $user = (int) $pdo->lastInsertId();
        $pdo->exec("INSERT INTO calendar_imports (source, format, imported_by) VALUES ('dbv', 'DBV-Export', $user)");
        $import = (int) $pdo->lastInsertId();
        $pdo->exec("INSERT INTO players (last_name, first_name) VALUES ('Muster', 'Mia')");
        $player = (int) $pdo->lastInsertId();
        $pdo->exec("INSERT INTO calendar_event_classes (event_id, ak, disciplines) VALUES ($id, 'U13', 'Einzel/Doppel/Mixed')");
        $pdo->exec("INSERT INTO calendar_event_sources (event_id, source, external_id, source_key, values_json, last_import_id)
            VALUES ($id, 'dbv', NULL, '2027|dbv|muster-cup', '{}', $import)");
        $pdo->exec("INSERT INTO calendar_nominations (event_id, player_id, created_by) VALUES ($id, $player, $user)");
        assertThrows(fn() => $pdo->exec("INSERT INTO calendar_nominations (event_id, player_id, created_by) VALUES ($id, $player, $user)"), PDOException::class);
        $pdo->exec("DELETE FROM calendar_events WHERE id = $id");
        foreach (['calendar_event_classes', 'calendar_event_sources', 'calendar_nominations'] as $table) {
            assertSame(0, (int) $pdo->query("SELECT COUNT(*) FROM $table")->fetchColumn(), $table);
        }
        assertSame(1, (int) $pdo->query('SELECT COUNT(*) FROM players')->fetchColumn(), 'Spieler bleibt');
        assertSame(1, (int) $pdo->query('SELECT COUNT(*) FROM calendar_imports')->fetchColumn(), 'Import bleibt');
    },
    'Löschen des Turniers der Abrechnung löst nur die Verknüpfung im Kalender' => function () use ($calendarEvent): void {
        $pdo = migratedPdo();
        $a = $calendarEvent($pdo);
        $b = $calendarEvent($pdo);
        $pdo->exec("INSERT INTO tournaments (title, place, start_date, end_date, base_fee_cents, sibling_pct, cancel_pct)
            VALUES ('Muster-Cup', 'Musterstadt', '2027-01-09', '2027-01-10', 15000, 75, 50)");
        $t = (int) $pdo->lastInsertId();
        $pdo->exec("UPDATE calendar_events SET tournament_id = $t WHERE id = $a");
        assertThrows(fn() => $pdo->exec("UPDATE calendar_events SET tournament_id = $t WHERE id = $b"), PDOException::class);
        $pdo->exec("DELETE FROM tournaments WHERE id = $t");
        $row = $pdo->query("SELECT title, tournament_id FROM calendar_events WHERE id = $a")->fetch(PDO::FETCH_ASSOC);
        assertSame(['title' => 'Muster-Cup', 'tournament_id' => null], $row);
    },
    'Kalender: Kennung je Quelle eindeutig, ohne Kennung mehrfach erlaubt' => function () use ($calendarEvent): void {
        $pdo = migratedPdo();
        $a = $calendarEvent($pdo);
        $b = $calendarEvent($pdo);
        $ins = $pdo->prepare("INSERT INTO calendar_event_sources (event_id, source, external_id, source_key, values_json) VALUES (?, ?, ?, '2027|x|muster-cup', '{}')");
        $ins->execute([$a, 'bec', 'ABC-1']);
        $ins->execute([$b, 'dbv', 'ABC-1']);
        $ins->execute([$a, 'dbv', null]);
        $ins->execute([$b, 'dbv', null]);
        assertThrows(fn() => $ins->execute([$b, 'bec', 'ABC-1']), PDOException::class);
    },
];
