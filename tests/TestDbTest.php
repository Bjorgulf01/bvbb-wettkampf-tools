<?php
declare(strict_types=1);

require_once __DIR__ . '/support/db.php';

/*
 * Prüft den schnellen Aufbau der Test-Datenbank (migratedPdo): Nach dem Zurücksetzen muss alles so sein wie nach
 * einem frischen Aufbau, sonst könnten sich Tests gegenseitig verfälschen.
 */

/** Alles, was ein Test sehen kann: Tabellenaufbau samt Zähler und alle Zeilen. */
$dump = static function (PDO $pdo): array {
    $out = [];
    foreach ($pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $table) {
        $rows = array_map('serialize', $pdo->query("SELECT * FROM `$table`")->fetchAll());
        sort($rows);
        $out[$table] = [$pdo->query("SHOW CREATE TABLE `$table`")->fetch(PDO::FETCH_NUM)[1], $rows];
    }
    return $out;
};
$connectionId = static fn(PDO $pdo): int => (int) $pdo->query('SELECT CONNECTION_ID()')->fetchColumn();

/** Prüft immer den schnellen Weg, auch wenn der Lauf mit TEST_DB_REBUILD=1 gestartet wurde. */
$fast = static fn(callable $test): callable => static function () use ($test): void {
    $before = getenv('TEST_DB_REBUILD');
    putenv('TEST_DB_REBUILD');
    try {
        $test();
    } finally {
        putenv($before === false ? 'TEST_DB_REBUILD' : 'TEST_DB_REBUILD=' . $before);
    }
};

return [
    'nach Änderungen an Daten entspricht der Stand einem frischen Aufbau, ohne neu aufzubauen' => $fast(function () use ($dump, $connectionId): void {
        assertSame([], testPdo()->query('SHOW TABLES')->fetchAll());
        $builds = TestSchema::$builds + 1;
        $pdo = migratedPdo();
        assertSame($builds, TestSchema::$builds, 'nach testPdo wird neu aufgebaut');
        $fresh = $dump($pdo);
        $first = $connectionId($pdo);

        $pdo->exec("INSERT INTO clubs (name, state) VALUES ('Verein A', 'BER')");
        $club = (int) $pdo->lastInsertId();
        $pdo->exec("INSERT INTO players (last_name, first_name, club_id) VALUES ('Köppen', 'Arvid', $club)");
        $pdo->exec("INSERT INTO player_private (player_id, birth_date) SELECT id, '2014-09-14' FROM players");
        $pdo->exec("INSERT INTO users (subject, name) VALUES ('ab12', 'Erika Beispiel')");
        $pdo->exec("DELETE FROM role_permissions LIMIT 3");
        $pdo->exec("UPDATE roles SET role_key = CONCAT(role_key, '_x')");
        // Zurückgerollt: keine Zeile, aber der Zähler ist weiter
        $pdo->beginTransaction();
        $pdo->exec("INSERT INTO coaches (last_name, first_name) VALUES ('Muster', 'Max')");
        $pdo->rollBack();
        assertTrue($dump($pdo) !== $fresh, 'der Test hat wirklich etwas verändert');

        $again = migratedPdo();
        assertTrue($connectionId($again) !== $first, 'jeder Test bekommt eine eigene Verbindung');
        assertSame($fresh, $dump($again));
        assertSame($builds, TestSchema::$builds, 'nicht neu aufgebaut');
        assertSame(1, (int) $again->query('SELECT @@foreign_key_checks')->fetchColumn(), 'Fremdschlüssel werden wieder geprüft');
    }),
    'veränderte Tabellen führen zu einem neuen Aufbau' => $fast(function () use ($dump): void {
        $pdo = migratedPdo();
        $tables = array_keys($dump($pdo));
        $builds = TestSchema::$builds;
        foreach ([
            'ALTER TABLE audit_log MODIFY summary VARCHAR(60) NOT NULL DEFAULT \'\'',
            'ALTER TABLE coaches ADD INDEX ix_test (first_name)',
            'ALTER TABLE coaches DROP FOREIGN KEY fk_coaches_user',
            'ALTER TABLE calendar_events DROP CONSTRAINT ck_calendar_events_priority',
            'CREATE TRIGGER tr_test BEFORE INSERT ON clubs FOR EACH ROW SET NEW.name = UPPER(NEW.name)',
            'ALTER TABLE coaches COLLATE utf8mb4_bin',
            'CREATE TABLE t_rest (id INT PRIMARY KEY) ENGINE=InnoDB',
        ] as $sql) {
            $before = TestSchema::structure($pdo);
            $pdo->exec($sql);
            assertTrue(TestSchema::structure($pdo) !== $before, 'nicht bemerkt: ' . $sql);
        }
        $pdo = migratedPdo();
        assertSame($builds + 1, TestSchema::$builds);
        assertSame($tables, array_keys($dump($pdo)));
        assertSame([], $pdo->query('SHOW TRIGGERS')->fetchAll());

        // Nicht herstellbarer Stand: Der gemerkte Zähler liegt über dem, den die Zeilen ergeben.
        $skipId = static function () use ($pdo): void {
            $pdo->beginTransaction();
            $pdo->exec("INSERT INTO roles (role_key) VALUES ('x')");
            $pdo->rollBack();
        };
        $skipId();
        TestSchema::remember($pdo);
        $skipId();
        $builds = TestSchema::$builds;
        migratedPdo();
        assertSame($builds + 1, TestSchema::$builds, 'der Vergleich am Ende bemerkt den falschen Stand');
    }),
];
