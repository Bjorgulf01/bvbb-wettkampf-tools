<?php
declare(strict_types=1);

require_once __DIR__ . '/../tools/dev-env/abnahme-lib.php';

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

const AB_VERSION_PHP = "<?php\nnamespace App;\nfinal class Version\n{\n    public const NUMBER = '%s';\n}\n";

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

    'schützt fremde Ordner' => function (): void {
        $pkg = ab_tmp();
        ab_files($pkg, ['webseiten/index.php' => '<?php']);
        $other = ab_tmp() . '/anderswo';
        ab_files($other, ['wichtig.txt' => 'bleibt']);
        ab_throws(fn () => stagePackage($pkg, $other), 'tools/dev-env/abnahme');
        assertSame('bleibt', file_get_contents($other . '/wichtig.txt'));
    },
];
