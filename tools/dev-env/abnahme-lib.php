<?php
declare(strict_types=1);

/*
 * Lokale Abnahme mit Apache: Paket aus dist/ auswählen, gegen das Repository prüfen und in den von Git
 * ignorierten Ordner tools/dev-env/abnahme/ kopieren (webseiten/, bvbb-app/, bvbb-app/sessions/).
 * Entwurf: docs/superpowers/specs/2026-12-16-lokale-apache-vorschau-design.md
 */

require_once __DIR__ . '/../package/Packager.php';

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
 * Vergleicht den Inhalt des Pakets mit dem Repository (Zuordnung aus Packager::MAP, HOCHLADEN.txt zählt nicht).
 * Gibt die Paketpfade zurück, die abweichen, fehlen oder zu viel sind, sortiert. Leer = Paket passt.
 * Erkennt ein veraltetes Paket auch bei gleicher Versionsnummer.
 */
function packageDifferences(string $packageDir, string $repoDir): array
{
    $expected = [];
    foreach (Tools\Package\Packager::MAP as $src => $dst) {
        $abs = $repoDir . '/' . $src;
        if (is_file($abs)) {
            $expected[$dst] = $abs;
        } elseif (is_dir($abs)) {
            foreach (abnahmeListFiles($abs) as $rel) {
                $expected[$dst . '/' . $rel] = $abs . '/' . $rel;
            }
        }
    }
    $actual = [];
    foreach (['webseiten', 'bvbb-app'] as $part) {
        if (is_dir($packageDir . '/' . $part)) {
            foreach (abnahmeListFiles($packageDir . '/' . $part) as $rel) {
                $actual[$part . '/' . $rel] = $packageDir . '/' . $part . '/' . $rel;
            }
        }
    }
    $diff = [];
    foreach ($expected + $actual as $path => $unused) {
        if (!isset($expected[$path]) || !isset($actual[$path])
            || hash_file('sha256', $expected[$path]) !== hash_file('sha256', $actual[$path])) {
            $diff[] = $path;
        }
    }
    sort($diff, SORT_STRING);
    return $diff;
}

/** Dateien unter $dir, relativ und mit /. */
function abnahmeListFiles(string $dir): array
{
    $out = [];
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        if ($f->isFile()) {
            $out[] = str_replace('\\', '/', substr($f->getPathname(), strlen($dir) + 1));
        }
    }
    return $out;
}

/**
 * Leert $targetDir (die Ordner webseiten/ und bvbb-app/ selbst bleiben bestehen) und kopiert webseiten/ und bvbb-app/ des Pakets hinein (samt versteckter
 * Dateien), legt bvbb-app/sessions/ mit 0777 an (PHP-FPM läuft als www-data). Gibt die Zahl der Dateien zurück.
 * Aus Vorsicht nur für einen Ordner, dessen Pfad auf tools/dev-env/abnahme endet.
 */
function stagePackage(string $packageDir, string $targetDir): int
{
    $targetDir = rtrim(str_replace('\\', '/', $targetDir), '/');
    if (!str_ends_with($targetDir, '/tools/dev-env/abnahme')) {
        throw new RuntimeException('Bereitstellen nur nach tools/dev-env/abnahme, nicht nach ' . $targetDir . '.');
    }
    // Nur die Inhalte leeren, nicht die Ordner selbst: Laufende Container binden webseiten/ und bvbb-app/ ein
    // und sähen nach einem Neuanlegen nur noch den gelöschten, leeren Ordner.
    foreach (is_dir($targetDir) ? (scandir($targetDir) ?: []) : [] as $name) {
        if ($name === '.' || $name === '..') {
            continue;
        }
        if (in_array($name, ['webseiten', 'bvbb-app'], true) && is_dir($targetDir . '/' . $name) && !is_link($targetDir . '/' . $name)) {
            foreach (scandir($targetDir . '/' . $name) ?: [] as $inner) {
                if ($inner !== '.' && $inner !== '..') {
                    abnahmeRemoveTree($targetDir . '/' . $name . '/' . $inner);
                }
            }
        } else {
            abnahmeRemoveTree($targetDir . '/' . $name);
        }
    }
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

/**
 * Prüfungen der lokalen Abnahme (Entwurf, Abschnitt „Automatische Prüfung“). Je Prüfung: label, base ('main' = 8090,
 * 'prod' = 8091 mit unsicherer Konfiguration), path, expect(Status, Kopfzeilen kleingeschrieben, Text): null oder Fehlertext.
 */
function abnahmeChecks(string $version): array
{
    $status = static fn (array $allowed) => static fn (int $s): ?string
        => in_array($s, $allowed, true) ? null : 'Status ' . $s . ', erwartet ' . implode(' oder ', $allowed);
    $header = static fn (string $name, string $contains) => static fn (int $s, array $h): ?string
        => str_contains((string) ($h[$name] ?? ''), $contains) ? null : $name . ' fehlt oder ohne „' . $contains . '“';
    $health = '{"ok":true,"version":"' . $version . '"}';

    $checks = [[
        'label' => 'Health meldet Version ' . $version, 'base' => 'main', 'path' => '/api/health',
        'expect' => static fn (int $s, array $h, string $b): ?string
            => $s === 200 && trim($b) === $health ? null : 'Status ' . $s . ', Antwort ' . trim($b) . ', erwartet ' . $health,
    ]];
    foreach (['/.htaccess', '/.user.ini'] as $p) {
        $checks[] = ['label' => $p . ' gesperrt', 'base' => 'main', 'path' => $p, 'expect' => $status([403])];
    }
    foreach (['/src/Config.php', '/migrations/001_core.sql', '/config.php', '/bvbb-app/config.php'] as $p) {
        $checks[] = ['label' => $p . ' nicht erreichbar', 'base' => 'main', 'path' => $p, 'expect' => $status([403, 404])];
    }
    $checks[] = ['label' => "Content-Security-Policy mit frame-ancestors 'none'", 'base' => 'main', 'path' => '/',
        'expect' => $header('content-security-policy', "frame-ancestors 'none'")];
    $checks[] = ['label' => 'X-Frame-Options: DENY', 'base' => 'main', 'path' => '/', 'expect' => $header('x-frame-options', 'DENY')];
    $checks[] = ['label' => 'X-Content-Type-Options: nosniff', 'base' => 'main', 'path' => '/',
        'expect' => $header('x-content-type-options', 'nosniff')];
    $checks[] = ['label' => 'kein X-Powered-By (Antwort aus PHP)', 'base' => 'main', 'path' => '/api/health',
        'expect' => static fn (int $s, array $h): ?string => isset($h['x-powered-by']) ? 'X-Powered-By: ' . $h['x-powered-by'] : null];
    $checks[] = ['label' => '/api/… geht an index.php (JSON)', 'base' => 'main', 'path' => '/api/gibt-es-nicht',
        'expect' => static fn (int $s, array $h): ?string => str_starts_with((string) ($h['content-type'] ?? ''), 'application/json')
            ? null : 'Content-Type ' . ($h['content-type'] ?? 'fehlt') . ' (Umschreibung in .htaccess wirkt nicht?)'];
    $checks[] = ['label' => 'Gegenprobe Echtbetrieb mit Testanmeldung: 500', 'base' => 'prod', 'path' => '/api/health',
        'expect' => $status([500])];
    $checks[] = ['label' => 'Gegenprobe: keine Fehlertexte im Browser', 'base' => 'prod', 'path' => '/api/health',
        'expect' => static function (int $s, array $h, string $b): ?string {
            foreach (['Exception', 'Stack', '/srv/', 'Fatal error'] as $needle) {
                if (str_contains($b, $needle)) {
                    return 'Antwort enthält „' . $needle . '“';
                }
            }
            return null;
        }];
    return $checks;
}

/** Führt die Prüfungen aus. $fetch(base, path) liefert [Status, Kopfzeilen, Text]; jede Adresse wird einmal abgerufen. */
function runChecks(array $checks, callable $fetch): array
{
    $cache = [];
    $results = [];
    foreach ($checks as $c) {
        $key = $c['base'] . ' ' . $c['path'];
        if (!array_key_exists($key, $cache)) {
            try {
                $cache[$key] = $fetch($c['base'], $c['path']);
            } catch (Throwable $e) {
                $cache[$key] = $e;
            }
        }
        $r = $cache[$key];
        $error = $r instanceof Throwable ? 'Abruf gescheitert: ' . $r->getMessage() : ($c['expect'])($r[0], $r[1], $r[2]);
        $results[] = ['label' => $c['label'], 'error' => $error];
    }
    return $results;
}
