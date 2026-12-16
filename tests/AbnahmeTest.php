<?php
declare(strict_types=1);

require_once __DIR__ . '/../tools/dev-env/abnahme-lib.php';
require_once __DIR__ . '/../tools/package/Packager.php';

/**
 * Lokale Abnahme mit Apache: Paket auswählen, prüfen und bereitstellen (ohne Datenbank).
 */

function ab_tmp(): string
{
    $dir = sys_get_temp_dir() . '/bvbb-abnahme-' . bin2hex(random_bytes(6));
    mkdir($dir, 0777, true);
    return $dir;
}

/** Legt Dateien relativ zu $base an. */
function ab_files(string $base, array $files): void
{
    foreach ($files as $rel => $content) {
        $path = $base . '/' . $rel;
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0777, true);
        }
        file_put_contents($path, $content);
    }
}

/** Erwartet eine RuntimeException, deren Meldung $part enthält. */
function ab_throws(callable $fn, string $part): void
{
    try {
        $fn();
    } catch (RuntimeException $e) {
        assertTrue(str_contains($e->getMessage(), $part), 'Meldung: ' . $e->getMessage());
        return;
    }
    throw new RuntimeException('keine Ausnahme, erwartet: ' . $part);
}

function ab_dist(): string
{
    $dist = ab_tmp();
    foreach (['1.4.0', '1.10.0', '1.5.0'] as $v) {
        mkdir($dist . '/bvbb-wettkampf-' . $v);
    }
    file_put_contents($dist . '/bvbb-wettkampf-2.0.0.zip', 'zip');
    return $dist;
}

/** Antworten einer korrekt eingerichteten Abnahme; $override ersetzt einzelne ("main /pfad" => [Status, Kopfzeilen, Text]). */
function ab_fetch(array $override = []): callable
{
    $good = [
        'main /api/health' => [200, ['content-type' => 'application/json; charset=utf-8'], '{"ok":true,"version":"1.5.0"}'],
        'main /' => [200, [
            'content-security-policy' => "default-src 'none'; frame-ancestors 'none'",
            'x-frame-options' => 'DENY',
            'x-content-type-options' => 'nosniff',
        ], '<!DOCTYPE html>'],
        'main /api/gibt-es-nicht' => [404, ['content-type' => 'application/json; charset=utf-8'], '{"error":"not_found"}'],
        'prod /api/health' => [500, ['content-type' => 'application/json; charset=utf-8'], '{"error":"server"}'],
    ];
    foreach (['/.htaccess', '/.user.ini', '/src/Config.php', '/migrations/001_core.sql', '/config.php', '/bvbb-app/config.php'] as $p) {
        $good['main ' . $p] = [403, [], 'Forbidden'];
    }
    $all = array_merge($good, $override);
    return static function (string $base, string $path) use ($all): array {
        $key = $base . ' ' . $path;
        if (!isset($all[$key])) {
            throw new RuntimeException('unerwarteter Abruf: ' . $key);
        }
        return $all[$key];
    };
}

/** Fehlerhafte Ergebnisse als label => Fehlertext. */
function ab_errors(callable $fetch): array
{
    $out = [];
    foreach (runChecks(abnahmeChecks('1.5.0'), $fetch) as $r) {
        if ($r['error'] !== null) {
            $out[$r['label']] = $r['error'];
        }
    }
    return $out;
}

const AB_VERSION_PHP = "<?php\nnamespace App;\nfinal class Version\n{\n    public const NUMBER = '%s';\n}\n";


/** Mini-Repository mit allen Quellen aus Packager::MAP und das passende Paket daneben. */
function ab_repo_and_package(): array
{
    $repo = ab_tmp();
    ab_files($repo, [
        'public/index.php' => '<?php', 'public/.htaccess' => 'RewriteEngine On', 'public/js/app.js' => 'alt',
        'src/Version.php' => sprintf(AB_VERSION_PHP, '1.5.0'), 'migrations/001_core.sql' => '--', 'bin/migrate.php' => '<?php',
        '.htaccess' => 'Require all denied', 'config.example.php' => '<?php',
    ]);
    $pkg = ab_tmp();
    foreach (Tools\Package\Packager::MAP as $src => $dst) {
        if (is_file($repo . '/' . $src)) {
            ab_files($pkg, [$dst => file_get_contents($repo . '/' . $src)]);
            continue;
        }
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($repo . '/' . $src, FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            ab_files($pkg, [$dst . '/' . substr($f->getPathname(), strlen($repo . '/' . $src) + 1) => file_get_contents($f->getPathname())]);
        }
    }
    ab_files($pkg, ['HOCHLADEN.txt' => 'Anleitung']);
    return [$repo, $pkg];
}

return [
    'nimmt die höchste Version' => function (): void {
        assertTrue(str_ends_with(findPackage(ab_dist(), null), '/bvbb-wettkampf-1.10.0'));
    },

    'angegebene Version' => function (): void {
        assertTrue(str_ends_with(findPackage(ab_dist(), '1.4.0'), '/bvbb-wettkampf-1.4.0'));
    },

    'angegebene Version fehlt' => function (): void {
        $dist = ab_dist();
        ab_throws(fn () => findPackage($dist, '9.9.9'), 'Paket 9.9.9 nicht in dist/.');
    },

    'leeres dist' => function (): void {
        $dist = ab_tmp();
        ab_throws(fn () => findPackage($dist, null), 'Kein Paket in dist/ gefunden');
    },

    'fehlendes dist' => function (): void {
        ab_throws(fn () => findPackage(ab_tmp() . '/gibt-es-nicht', null), 'Kein Paket in dist/ gefunden');
    },

    'liest die Version aus dem Paket' => function (): void {
        $pkg = ab_tmp();
        ab_files($pkg, ['bvbb-app/src/Version.php' => sprintf(AB_VERSION_PHP, '1.5.0')]);
        assertSame('1.5.0', packageVersion($pkg));
    },

    'Paket ohne Versionsdatei' => function (): void {
        $pkg = ab_tmp();
        ab_throws(fn () => packageVersion($pkg), 'Version.php');
    },

    'Paket passt nicht zum Repository' => function (): void {
        $pkg = ab_tmp();
        ab_files($pkg, ['bvbb-app/src/Version.php' => sprintf(AB_VERSION_PHP, '1.4.0')]);
        ab_throws(fn () => assertPackageMatchesRepo($pkg, '1.5.0'), 'Paket neu bauen');
        ab_throws(fn () => assertPackageMatchesRepo($pkg, '1.5.0'), 'Paket 1.4.0 passt nicht zum Repository (1.5.0)');
    },

    'Paket passt zum Repository' => function (): void {
        $pkg = ab_tmp();
        ab_files($pkg, ['bvbb-app/src/Version.php' => sprintf(AB_VERSION_PHP, '1.5.0')]);
        assertPackageMatchesRepo($pkg, '1.5.0');
        assertTrue(true);
    },

    'stellt bereit samt versteckter Dateien' => function (): void {
        $pkg = ab_tmp();
        ab_files($pkg, [
            'webseiten/.htaccess' => 'RewriteEngine On',
            'webseiten/.user.ini' => 'display_errors = Off',
            'webseiten/index.php' => '<?php',
            'bvbb-app/src/Version.php' => sprintf(AB_VERSION_PHP, '1.5.0'),
            'HOCHLADEN.txt' => 'Anleitung',
        ]);
        $target = ab_tmp() . '/x/tools/dev-env/abnahme';
        $count = stagePackage($pkg, $target);
        foreach (['webseiten/.htaccess', 'webseiten/.user.ini', 'webseiten/index.php', 'bvbb-app/src/Version.php'] as $f) {
            assertTrue(is_file($target . '/' . $f), 'fehlt: ' . $f);
        }
        assertSame(4, $count);
        assertTrue(!file_exists($target . '/HOCHLADEN.txt'), 'HOCHLADEN.txt gehört nicht dazu');
        assertTrue(is_dir($target . '/bvbb-app/sessions'));
        clearstatcache();
        assertSame(0777, fileperms($target . '/bvbb-app/sessions') & 0777);
    },

    'entfernt alte Dateien' => function (): void {
        $pkg = ab_tmp();
        ab_files($pkg, ['webseiten/index.php' => '<?php', 'bvbb-app/src/Version.php' => sprintf(AB_VERSION_PHP, '1.5.0')]);
        $target = ab_tmp() . '/x/tools/dev-env/abnahme';
        ab_files($target, ['webseiten/alt.js' => 'alt', 'bvbb-app/sessions/sess_alt' => 'x']);
        stagePackage($pkg, $target);
        assertTrue(!file_exists($target . '/webseiten/alt.js'));
        assertTrue(!file_exists($target . '/bvbb-app/sessions/sess_alt'));
        assertTrue(is_file($target . '/webseiten/index.php'));
    },

    'behält die eingebundenen Ordner (laufende Container sehen das neue Paket)' => function (): void {
        $pkg = ab_tmp();
        ab_files($pkg, ['webseiten/index.php' => '<?php', 'bvbb-app/src/Version.php' => sprintf(AB_VERSION_PHP, '1.5.0')]);
        $target = ab_tmp() . '/x/tools/dev-env/abnahme';
        stagePackage($pkg, $target);
        // Merkmal, das ein neu angelegter Ordner nicht hätte (Inode-Nummern werden sofort wiederverwendet).
        chmod($target . '/webseiten', 0700);
        chmod($target . '/bvbb-app', 0700);
        file_put_contents($target . '/webseiten/alt.js', 'alt');
        stagePackage($pkg, $target);
        clearstatcache();
        assertSame([0700, 0700], [fileperms($target . '/webseiten') & 0777, fileperms($target . '/bvbb-app') & 0777]);
        assertTrue(!file_exists($target . '/webseiten/alt.js'));
        assertTrue(is_file($target . '/webseiten/index.php'));
    },

    'schützt fremde Ordner' => function (): void {
        $pkg = ab_tmp();
        ab_files($pkg, ['webseiten/index.php' => '<?php']);
        $other = ab_tmp() . '/anderswo';
        ab_files($other, ['wichtig.txt' => 'bleibt']);
        ab_throws(fn () => stagePackage($pkg, $other), 'tools/dev-env/abnahme');
        assertSame('bleibt', file_get_contents($other . '/wichtig.txt'));
    },
    'Prüfungen: alles erfüllt' => function (): void {
        assertSame([], ab_errors(ab_fetch()));
        assertTrue(count(abnahmeChecks('1.5.0')) >= 14, 'zu wenige Prüfungen');
    },

    'Prüfungen: Version falsch' => function (): void {
        $e = ab_errors(ab_fetch(['main /api/health' => [200, [], '{"ok":true,"version":"1.4.0"}']]));
        assertSame(1, count($e));
        assertTrue(str_contains((string) reset($e), '1.5.0'), (string) reset($e));
    },

    'Prüfungen: .htaccess ausgeliefert' => function (): void {
        $e = ab_errors(ab_fetch(['main /.htaccess' => [200, [], 'RewriteEngine On']]));
        assertSame(1, count($e));
        assertTrue(str_contains((string) array_key_first($e), '.htaccess'));
    },

    'Prüfungen: Programmdatei mit 404 ist in Ordnung' => function (): void {
        assertSame([], ab_errors(ab_fetch(['main /config.php' => [404, [], 'Not Found']])));
    },

    'Prüfungen: Kopfzeilen fehlen' => function (): void {
        assertSame(3, count(ab_errors(ab_fetch(['main /' => [200, [], '']]))));
    },

    'Prüfungen: API landet nicht bei index.php' => function (): void {
        $e = ab_errors(ab_fetch(['main /api/gibt-es-nicht' => [404, ['content-type' => 'text/html'], '<html>Not Found']]));
        assertSame(1, count($e));
    },

    'Prüfungen: Gegenprobe läuft durch' => function (): void {
        $e = ab_errors(ab_fetch(['prod /api/health' => [200, [], '{"ok":true,"version":"1.5.0"}']]));
        assertSame(1, count($e));
    },

    'Prüfungen: Fehlertext sichtbar' => function (): void {
        $e = ab_errors(ab_fetch(['prod /api/health' => [500, [], 'Fatal error in /srv/bvbb-app/src/Config.php']]));
        assertSame(1, count($e));
    },

    'Prüfungen: Abruf scheitert' => function (): void {
        $fetch = static function (string $base, string $path): array {
            throw new RuntimeException('Verbindung abgelehnt');
        };
        $e = ab_errors($fetch);
        assertSame(count(abnahmeChecks('1.5.0')), count($e));
        assertTrue(str_contains((string) reset($e), 'Verbindung abgelehnt'));
    },
    'Inhalt: Paket gleich Repository' => function (): void {
        [$repo, $pkg] = ab_repo_and_package();
        assertSame([], packageDifferences($pkg, $repo));
    },

    'Inhalt: geänderte Datei bei gleicher Version' => function (): void {
        [$repo, $pkg] = ab_repo_and_package();
        file_put_contents($repo . '/public/js/app.js', 'neu');
        assertSame(['webseiten/js/app.js'], packageDifferences($pkg, $repo));
    },

    'Inhalt: Datei fehlt im Paket oder ist zu viel' => function (): void {
        [$repo, $pkg] = ab_repo_and_package();
        ab_files($repo, ['src/Neu.php' => '<?php']);
        ab_files($pkg, ['bvbb-app/migrations/alt.sql' => '--']);
        assertSame(['bvbb-app/migrations/alt.sql', 'bvbb-app/src/Neu.php'], packageDifferences($pkg, $repo));
    },

    'Prüfungen: X-Powered-By aus PHP wird erkannt' => function (): void {
        $e = ab_errors(ab_fetch(['main /api/health' => [200, ['x-powered-by' => 'PHP/8.4.0'], '{"ok":true,"version":"1.5.0"}']]));
        assertSame(1, count($e));
        assertTrue(str_contains((string) array_key_first($e), 'X-Powered-By'));
    },

    'Sitzungen der Abnahme liegen nicht im eingebundenen Ordner' => function (): void {
        foreach (['config.abnahme.php', 'config.abnahme-production.php'] as $f) {
            $c = require __DIR__ . '/../tools/dev-env/' . $f;
            assertSame('/var/lib/bvbb-sessions', $c['session_save_path'], $f);
        }
    },
];
