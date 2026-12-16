<?php
declare(strict_types=1);

/*
 * Lokale Abnahme mit Apache: Paket aus dist/ auswählen, gegen das Repository prüfen und in den von Git
 * ignorierten Ordner tools/dev-env/abnahme/ kopieren (webseiten/, bvbb-app/, bvbb-app/sessions/).
 * Entwurf: docs/superpowers/specs/2026-12-16-lokale-apache-vorschau-design.md
 */

const ABNAHME_PREFIX = 'bvbb-wettkampf-';

/** Pfad zum Paketordner. Ohne Version das höchste nach Versionsnummer; ZIP-Dateien zählen nicht. */
function findPackage(string $distDir, ?string $version): string
{
    $found = [];
    foreach (is_dir($distDir) ? (scandir($distDir) ?: []) : [] as $name) {
        if (str_starts_with($name, ABNAHME_PREFIX) && is_dir($distDir . '/' . $name)) {
            $found[substr($name, strlen(ABNAHME_PREFIX))] = $distDir . '/' . $name;
        }
    }
    if ($found === []) {
        throw new RuntimeException('Kein Paket in dist/ gefunden. Zuerst tools/package.php ausführen.');
    }
    if ($version !== null) {
        if (!isset($found[$version])) {
            throw new RuntimeException('Paket ' . $version . ' nicht in dist/.');
        }
        return $found[$version];
    }
    uksort($found, 'version_compare');
    return end($found);
}

/** Version des Pakets aus bvbb-app/src/Version.php (gelesen, nicht ausgeführt). */
function packageVersion(string $packageDir): string
{
    $file = $packageDir . '/bvbb-app/src/Version.php';
    $code = is_file($file) ? file_get_contents($file) : false;
    if ($code === false || preg_match("/NUMBER\\s*=\\s*'([^']+)'/", $code, $m) !== 1) {
        throw new RuntimeException('Version nicht lesbar: ' . $file . ' (bvbb-app/src/Version.php fehlt im Paket?)');
    }
    return $m[1];
}

function assertPackageMatchesRepo(string $packageDir, string $repoVersion): void
{
    $version = packageVersion($packageDir);
    if ($version !== $repoVersion) {
        throw new RuntimeException('Paket ' . $version . ' passt nicht zum Repository (' . $repoVersion . '). Paket neu bauen.');
    }
}

/**
 * Leert $targetDir vollständig und kopiert webseiten/ und bvbb-app/ des Pakets hinein (samt versteckter
 * Dateien), legt bvbb-app/sessions/ mit 0777 an (PHP-FPM läuft als www-data). Gibt die Zahl der Dateien zurück.
 * Aus Vorsicht nur für einen Ordner, dessen Pfad auf tools/dev-env/abnahme endet.
 */
function stagePackage(string $packageDir, string $targetDir): int
{
    $targetDir = rtrim(str_replace('\\', '/', $targetDir), '/');
    if (!str_ends_with($targetDir, '/tools/dev-env/abnahme')) {
        throw new RuntimeException('Bereitstellen nur nach tools/dev-env/abnahme, nicht nach ' . $targetDir . '.');
    }
    abnahmeRemoveTree($targetDir);
    $count = 0;
    foreach (['webseiten', 'bvbb-app'] as $part) {
        if (is_dir($packageDir . '/' . $part)) {
            $count += abnahmeCopyTree($packageDir . '/' . $part, $targetDir . '/' . $part);
        }
    }
    $sessions = $targetDir . '/bvbb-app/sessions';
    if (!is_dir($sessions)) {
        mkdir($sessions, 0777, true);
    }
    chmod($sessions, 0777);
    return $count;
}

function abnahmeRemoveTree(string $path): void
{
    if (is_link($path) || is_file($path)) {
        unlink($path);
        return;
    }
    if (!is_dir($path)) {
        return;
    }
    foreach (scandir($path) ?: [] as $name) {
        if ($name !== '.' && $name !== '..') {
            abnahmeRemoveTree($path . '/' . $name);
        }
    }
    rmdir($path);
}

function abnahmeCopyTree(string $from, string $to): int
{
    if (!is_dir($to)) {
        mkdir($to, 0777, true);
    }
    $count = 0;
    foreach (scandir($from) ?: [] as $name) {
        if ($name === '.' || $name === '..') {
            continue;
        }
        if (is_dir($from . '/' . $name)) {
            $count += abnahmeCopyTree($from . '/' . $name, $to . '/' . $name);
        } else {
            copy($from . '/' . $name, $to . '/' . $name);
            $count++;
        }
    }
    return $count;
}
