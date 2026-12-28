<?php
declare(strict_types=1);

use App\Config;
use App\Db;
use App\Migrator;

/**
 * Liefert eine Verbindung zur Test-Datenbank aus TEST_DB_DSN, TEST_DB_USER, TEST_DB_PASS
 * und löscht vorher ALLE Tabellen dieser Datenbank.
 * Ohne gesetzte Variablen wird der Test übersprungen (zählt nicht als Erfolg).
 * Schutz: Der Name der Datenbank muss mit "bvbb_test" beginnen, sonst wird nichts gelöscht.
 */
function testPdo(): PDO
{
    TestSchema::forget();
    $pdo = testConnection();
    $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
    $rows = $pdo->query('SHOW FULL TABLES')->fetchAll(PDO::FETCH_NUM);
    foreach ($rows as [$table, $type]) {
        $kind = $type === 'VIEW' ? 'VIEW' : 'TABLE';
        $pdo->exec('DROP ' . $kind . ' `' . str_replace('`', '``', $table) . '`');
    }
    $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
    return $pdo;
}

/**
 * Wie testPdo(), danach sind alle Migrationen eingespielt. Aufgebaut wird nur einmal je Lauf, das dauert auf dem NAS
 * etwa 12 Sekunden. Danach stellt TestSchema nur die Daten wieder her und prüft, dass der Stand dem frischen Aufbau
 * entspricht. Mit TEST_DB_REBUILD=1 wird vor jedem Test neu aufgebaut
 * (langsam, zum Vergleich, tools/dev-env/README.md).
 */
function migratedPdo(): PDO
{
    if (getenv('TEST_DB_REBUILD') !== '1') {
        $pdo = testConnection();
        if (TestSchema::restore($pdo)) {
            return $pdo;
        }
    }
    $pdo = testPdo();
    (new Migrator($pdo, __DIR__ . '/../../migrations'))->migrate();
    TestSchema::remember($pdo);
    return $pdo;
}

/** Verbindung zur Test-Datenbank, ohne etwas zu löschen. Bricht bei jeder anderen Datenbank ab. */
function testConnection(): PDO
{
    $dsn = getenv('TEST_DB_DSN');
    if ($dsn === false || $dsn === '') {
        skip('keine Test-Datenbank: TEST_DB_DSN nicht gesetzt');
    }
    $pdo = Db::connect(new Config(['db' => [
        'dsn' => $dsn,
        'user' => (string) getenv('TEST_DB_USER'),
        'pass' => (string) getenv('TEST_DB_PASS'),
    ]]));

    $name = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
    if (!str_starts_with($name, 'bvbb_test')) {
        throw new RuntimeException('Abbruch: Datenbank "' . $name . '" ist keine Test-Datenbank (bvbb_test…)');
    }
    // Hält ein gescheiterter Test noch eine Transaktion offen, gibt es eine Meldung statt eines Hängers.
    $pdo->exec('SET SESSION lock_wait_timeout = 15');
    return $pdo;
}

/** Merkt sich den frischen Stand der Test-Datenbank und stellt ihn vor dem nächsten Test wieder her. */
final class TestSchema
{
    /** Zahl der vollständigen Aufbauten in diesem Lauf. */
    public static int $builds = 0;

    /** @var array{structure: string, state: array<string, array{string, ?int}>, rows: array<string, list<array<string, mixed>>>}|null */
    private static ?array $fresh = null;

    public static function forget(): void
    {
        self::$fresh = null;
    }

    public static function remember(PDO $pdo): void
    {
        self::$builds++;
        $tables = $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
        $rows = [];
        foreach ($tables as $table) {
            $rows[$table] = $pdo->query("SELECT * FROM `$table`")->fetchAll();
        }
        self::$fresh = ['structure' => self::structure($pdo), 'state' => self::state($pdo, $tables), 'rows' => $rows];
    }

    /** Stellt den gemerkten Stand her. false: nichts gemerkt oder nicht herstellbar, dann neu aufbauen. */
    public static function restore(PDO $pdo): bool
    {
        if (self::$fresh === null || self::structure($pdo) !== self::$fresh['structure']) {
            return false;
        }
        $tables = array_keys(self::$fresh['rows']);
        $now = self::state($pdo, $tables);
        $changed = array_filter($tables, static fn(string $t): bool => $now[$t] !== self::$fresh['state'][$t]);
        if ($changed === []) {
            return true;
        }
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        // TRUNCATE setzt den Zähler zurück, braucht auf dem NAS aber viel länger als DELETE.
        foreach ($changed as $table) {
            if ($now[$table][1] !== self::$fresh['state'][$table][1]) {
                $pdo->exec("TRUNCATE TABLE `$table`");
            }
        }
        $pdo->beginTransaction();
        foreach ($changed as $table) {
            $pdo->exec("DELETE FROM `$table`");
            self::insert($pdo, $table, self::$fresh['rows'][$table]);
        }
        $pdo->commit();
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
        return self::state($pdo, $tables) === self::$fresh['state'];
    }

    /** Prüfsumme über Tabellen, Spalten, Indizes, Fremdschlüssel, Prüfregeln und Trigger aller Tabellen. */
    public static function structure(PDO $pdo): string
    {
        $parts = [];
        foreach ([
            'SELECT TABLE_NAME, ENGINE, TABLE_COLLATION FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() ORDER BY 1',
            'SELECT TABLE_NAME, COLUMN_NAME, ORDINAL_POSITION, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, EXTRA, COLLATION_NAME
             FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() ORDER BY 1, 3',
            'SELECT TABLE_NAME, INDEX_NAME, SEQ_IN_INDEX, COLUMN_NAME, NON_UNIQUE
             FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() ORDER BY 1, 2, 3',
            'SELECT TABLE_NAME, CONSTRAINT_NAME, REFERENCED_TABLE_NAME, UPDATE_RULE, DELETE_RULE
             FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() ORDER BY 1, 2',
            'SELECT TABLE_NAME, CONSTRAINT_NAME, CHECK_CLAUSE
             FROM information_schema.CHECK_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() ORDER BY 1, 2',
            'SELECT TRIGGER_NAME, EVENT_OBJECT_TABLE, ACTION_STATEMENT
             FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE() ORDER BY 1',
        ] as $sql) {
            $parts[] = $pdo->query($sql)->fetchAll(PDO::FETCH_NUM);
        }
        return md5(serialize($parts));
    }

    /**
     * Prüfsumme der Zeilen und nächster Zähler je Tabelle.
     *
     * @param list<string> $tables
     * @return array<string, array{string, ?int}>
     */
    private static function state(PDO $pdo, array $tables): array
    {
        $next = $pdo->query('SELECT TABLE_NAME, AUTO_INCREMENT FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()')
            ->fetchAll(PDO::FETCH_KEY_PAIR);
        $sums = $pdo->query('CHECKSUM TABLE `' . implode('`, `', $tables) . '`')->fetchAll(PDO::FETCH_COLUMN, 1);
        $state = [];
        foreach ($tables as $i => $table) {
            $state[$table] = [(string) $sums[$i], $next[$table] === null ? null : (int) $next[$table]];
        }
        return $state;
    }

    /** @param list<array<string, mixed>> $rows */
    private static function insert(PDO $pdo, string $table, array $rows): void
    {
        if ($rows === []) {
            return;
        }
        $values = array_map(static fn(array $row): string => '('
            . implode(', ', array_map(static fn(mixed $v): string => $v === null ? 'NULL' : $pdo->quote((string) $v), $row)) . ')', $rows);
        $pdo->exec("INSERT INTO `$table` (`" . implode('`, `', array_keys($rows[0])) . '`) VALUES ' . implode(', ', $values));
    }
}
