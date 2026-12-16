<?php
declare(strict_types=1);

use App\Migrator;

if (!class_exists(Migrator::class)) {
    require_once __DIR__ . '/../../src/autoload.php';
}

/**
 * Führt eine SQL-Datei Anweisung für Anweisung aus (Zerlegung wie bei den Migrationen) und gibt die Zahl
 * der Anweisungen zurück. Die Transaktion öffnet und schließt der SQL-Text selbst (START TRANSACTION … COMMIT).
 * Bei einem Fehler wird ein ROLLBACK ausgeführt (dessen eigene Fehler werden ignoriert), dann wird der Fehler
 * weitergegeben. So bleibt nichts halb angelegt.
 */
function runSqlFile(PDO $pdo, string $path): int
{
    $sql = file_get_contents($path);
    if ($sql === false) {
        throw new RuntimeException('SQL-Datei nicht lesbar: ' . $path);
    }
    $statements = Migrator::splitStatements($sql);
    try {
        foreach ($statements as $statement) {
            $pdo->exec($statement);
        }
    } catch (Throwable $e) {
        try {
            $pdo->exec('ROLLBACK');
        } catch (Throwable) {
            // Der ursprüngliche Fehler zählt.
        }
        throw $e;
    }
    return count($statements);
}

/**
 * Spielt alle *.sql aus $dir in Namensreihenfolge als reines SQL ein, wie ein Import in phpMyAdmin
 * (lokale Abnahme mit Apache). Nach jeder Datei muss ihr Name in schema_migrations stehen: Jede
 * Migrationsdatei trägt sich selbst ein. Gibt die Dateinamen in Reihenfolge zurück.
 */
function applySqlMigrations(PDO $pdo, string $dir): array
{
    $files = glob(rtrim($dir, '/') . '/*.sql') ?: [];
    if ($files === []) {
        throw new RuntimeException('Keine Migrationen in ' . $dir . '.');
    }
    $names = array_map('basename', $files);
    sort($names, SORT_STRING);
    foreach ($names as $name) {
        runSqlFile($pdo, rtrim($dir, '/') . '/' . $name);
        try {
            $registered = $pdo->prepare('SELECT COUNT(*) FROM schema_migrations WHERE filename = ?');
            $registered->execute([$name]);
            $ok = (int) $registered->fetchColumn() === 1;
        } catch (PDOException) {
            $ok = false; // Tabelle fehlt: dann hat sich auch nichts eingetragen
        }
        if (!$ok) {
            throw new RuntimeException('Migration ' . $name . ' trägt sich nicht in schema_migrations ein.');
        }
    }
    return $names;
}
