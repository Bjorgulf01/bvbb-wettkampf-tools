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
