<?php
declare(strict_types=1);

/*
 * Prüft die laufende Apache-Vorschau der lokalen Abnahme (Punkte aus README „Prüfen nach dem Hochladen“, soweit lokal möglich).
 * Aufruf: docker compose -f tools/dev-env/docker-compose.dev.yml run --rm php php tools/dev-env/check-abnahme.php
 * Adressen: ABNAHME_URL (Vorgabe http://abnahme:8090), ABNAHME_PROD_URL (Vorgabe http://abnahme:8091).
 */

require __DIR__ . '/abnahme-lib.php';

$bases = [
    'main' => rtrim((string) (getenv('ABNAHME_URL') ?: 'http://abnahme:8090'), '/'),
    'prod' => rtrim((string) (getenv('ABNAHME_PROD_URL') ?: 'http://abnahme:8091'), '/'),
];

try {
    $version = packageVersion(__DIR__ . '/abnahme');
} catch (RuntimeException $e) {
    fwrite(STDERR, $e->getMessage() . "\nZuerst tools/dev-env/abnahme-vorbereiten.php ausführen.\n");
    exit(1);
}

$fetch = static function (string $base, string $path) use ($bases): array {
    $context = stream_context_create(['http' => ['ignore_errors' => true, 'follow_location' => 0, 'timeout' => 10]]);
    $body = @file_get_contents($bases[$base] . $path, false, $context);
    $lines = $http_response_header ?? [];
    if ($body === false || $lines === []) {
        throw new RuntimeException($bases[$base] . ' nicht erreichbar (läuft „up -d abnahme“?)');
    }
    preg_match('#^HTTP/\S+\s+(\d{3})#', $lines[0], $m);
    $headers = [];
    foreach (array_slice($lines, 1) as $line) {
        if (str_contains($line, ':')) {
            [$name, $value] = explode(':', $line, 2);
            $headers[strtolower(trim($name))] = trim($value);
        }
    }
    return [(int) ($m[1] ?? 0), $headers, $body];
};

echo 'Lokale Abnahme, Paket ', $version, ' (', $bases['main'], ")\n";
$errors = 0;
foreach (runChecks(abnahmeChecks($version), $fetch) as $r) {
    if ($r['error'] === null) {
        echo 'OK     ', $r['label'], "\n";
    } else {
        echo 'FEHLER ', $r['label'], ': ', $r['error'], "\n";
        $errors++;
    }
}
echo "\n", $errors === 0 ? "Alles in Ordnung.\n" : $errors . " Fehler.\n";
exit($errors === 0 ? 0 : 1);
