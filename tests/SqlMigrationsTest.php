<?php
declare(strict_types=1);

require_once __DIR__ . '/support/db.php';
require_once __DIR__ . '/../tools/dev-env/sql-file.php';

/**
 * Migrationen als reines SQL einspielen, wie ein Import in phpMyAdmin (lokale Abnahme mit Apache).
 * Jede Datei muss sich selbst in schema_migrations eintragen.
 */

/** Legt einen temporären Ordner mit den angegebenen SQL-Dateien an. */
function sm_dir(array $files): string
{
    $dir = sys_get_temp_dir() . '/bvbb-sqlmig-' . bin2hex(random_bytes(6));
    mkdir($dir);
    foreach ($files as $name => $sql) {
        file_put_contents($dir . '/' . $name, $sql);
    }
    return $dir;
}

const SM_CREATE = "CREATE TABLE IF NOT EXISTS schema_migrations (filename VARCHAR(255) NOT NULL PRIMARY KEY)"
    . " ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;\n";

return [
    'spielt die Migrationen des Repositorys als reines SQL ein' => function (): void {
        $pdo = testPdo();
        $applied = applySqlMigrations($pdo, __DIR__ . '/../migrations');
        $expected = array_map('basename', glob(__DIR__ . '/../migrations/*.sql') ?: []);
        sort($expected);
        assertTrue(count($expected) >= 12, 'Migrationen 001 bis 012 gefunden');
        assertSame($expected, $applied);
        $rows = $pdo->query('SELECT filename FROM schema_migrations ORDER BY filename')->fetchAll(PDO::FETCH_COLUMN);
        assertSame($expected, $rows);
        assertSame(2, (int) $pdo->query("SELECT COUNT(*) FROM information_schema.tables
            WHERE table_schema = DATABASE() AND table_name IN ('tournament_incomes', 'calendar_nominations')")->fetchColumn());
    },

    'bricht ab, wenn sich eine Migration nicht einträgt' => function (): void {
        $pdo = testPdo();
        $dir = sm_dir([
            '001_a.sql' => SM_CREATE . "INSERT INTO schema_migrations (filename) VALUES ('001_a.sql');\n",
            '002_b.sql' => "CREATE TABLE t_b (id INT) ENGINE=InnoDB;\n",
        ]);
        try {
            applySqlMigrations($pdo, $dir);
            throw new RuntimeException('keine Ausnahme');
        } catch (RuntimeException $e) {
            assertTrue(str_contains($e->getMessage(), '002_b.sql'), $e->getMessage());
            assertTrue(str_contains($e->getMessage(), 'schema_migrations'), $e->getMessage());
        }
    },

    'Reihenfolge nach Dateiname' => function (): void {
        $pdo = testPdo();
        $dir = sm_dir([
            '002_b.sql' => "CREATE TABLE t_b (id INT, a_id INT, FOREIGN KEY (a_id) REFERENCES t_a (id)) ENGINE=InnoDB;\n"
                . "INSERT INTO schema_migrations (filename) VALUES ('002_b.sql');\n",
            '001_a.sql' => SM_CREATE . "CREATE TABLE t_a (id INT PRIMARY KEY) ENGINE=InnoDB;\n"
                . "INSERT INTO schema_migrations (filename) VALUES ('001_a.sql');\n",
        ]);
        assertSame(['001_a.sql', '002_b.sql'], applySqlMigrations($pdo, $dir));
    },

    'leerer Ordner' => function (): void {
        $pdo = testPdo();
        $dir = sm_dir([]);
        try {
            applySqlMigrations($pdo, $dir);
            throw new RuntimeException('keine Ausnahme');
        } catch (RuntimeException $e) {
            assertTrue(str_contains($e->getMessage(), 'Keine Migrationen'), $e->getMessage());
        }
    },
];
