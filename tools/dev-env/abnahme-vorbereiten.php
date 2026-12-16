<?php
declare(strict_types=1);

/*
 * Stellt ein Paket aus dist/ für die lokale Abnahme mit Apache bereit (nach tools/dev-env/abnahme/).
 * Aufruf: docker compose -f tools/dev-env/docker-compose.dev.yml run --rm php php tools/dev-env/abnahme-vorbereiten.php [Version]
 * Ohne Version das neueste Paket. Es muss zur Version in src/Version.php und Datei für Datei zum Repository passen.
 */

require __DIR__ . '/../../src/autoload.php';
require __DIR__ . '/abnahme-lib.php';

$repo = dirname(__DIR__, 2);
try {
    $package = findPackage($repo . '/dist', $argv[1] ?? null);
    assertPackageMatchesRepo($package, App\Version::NUMBER);
    $diff = packageDifferences($package, $repo);
    if ($diff !== []) {
        $more = count($diff) > 5 ? ' und ' . (count($diff) - 5) . ' weitere' : '';
        throw new RuntimeException('Paket ' . packageVersion($package) . ' passt nicht zum Repository (Dateien geändert: '
            . implode(', ', array_slice($diff, 0, 5)) . $more . '). Paket neu bauen.');
    }
    $count = stagePackage($package, __DIR__ . '/abnahme');
    echo 'Abnahme vorbereitet: Paket ', packageVersion($package), ' (', $count, " Dateien)\n";
} catch (RuntimeException $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
}
