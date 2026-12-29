<?php
declare(strict_types=1);

use App\Domain\TournamentAccess;
use App\Rbac\Permissions;

/** Erfundene Rechte wie im Seed (Migration 005), nur die Turnierbereiche. */
$perms = new Permissions([
    ['role' => 'admin', 'group' => 'tournaments', 'mode' => 'write'],
    ['role' => 'admin', 'group' => 'tournaments.all', 'mode' => 'write'],
    ['role' => 'reviewer', 'group' => 'tournaments.all', 'mode' => 'read'],
    ['role' => 'reviewer', 'group' => 'tournaments.review', 'mode' => 'write'],
    ['role' => 'reviewer', 'group' => 'tournaments.export', 'mode' => 'write'],
    ['role' => 'coach', 'group' => 'tournaments', 'mode' => 'write'],
    ['role' => 'basic', 'group' => 'coaches', 'mode' => 'read'],
]);
$as = static fn(array $roles, ?int $coachId = null): TournamentAccess => new TournamentAccess($perms, $roles, $coachId);

return [
    'coach sieht nur Turniere, bei denen er Betreuer ist' => function () use ($as): void {
        $a = $as(['coach'], 7);
        assertSame(true, $a->visible([7, 9]));
        assertSame(false, $a->visible([9]));
        assertSame(false, $a->visible([]));
        assertSame(false, $as(['coach'], null)->visible([7]), 'ohne Eintrag in der Betreuerliste');
    },
    'coach bearbeitet eigene Turniere in Planung und Abrechnung' => function () use ($as): void {
        $a = $as(['coach'], 7);
        assertSame(true, $a->canEdit('planning', [7]));
        assertSame(true, $a->canEdit('accounting', [7, 9]));
        assertSame(false, $a->canEdit('planning', [9]));
        assertSame(false, $a->canEdit('review', [7]));
        assertSame(false, $a->canEdit('checked', [7]));
        assertSame(true, $a->canCreate());
        assertSame(false, $a->isAdmin());
    },
    'reviewer sieht alle, bearbeitet nichts' => function () use ($as): void {
        $a = $as(['reviewer']);
        assertSame(true, $a->visible([9]));
        assertSame(true, $a->visible([]));
        assertSame(false, $a->canEdit('planning', [9]));
        assertSame(false, $a->canCreate());
        assertSame(false, $a->canDelete('planning', 5, 5));
        assertSame(false, $a->isAdmin());
    },
    'admin bearbeitet alles bis zur Prüfung' => function () use ($as): void {
        $a = $as(['admin']);
        assertSame(true, $a->visible([]));
        assertSame(true, $a->canEdit('planning', []));
        assertSame(true, $a->canEdit('accounting', [9]));
        assertSame(false, $a->canEdit('review', [9]));
        assertSame(false, $a->canEdit('checked', []));
        assertSame(true, $a->canCreate());
        assertSame(true, $a->isAdmin());
        assertSame(true, $a->canDelete('planning', 5, 1), 'fremd angelegt');
        assertSame(false, $a->canDelete('accounting', 1, 1));
    },
    'coach löscht nur selbst angelegte Turniere in Planung' => function () use ($as): void {
        $a = $as(['coach'], 7);
        assertSame(true, $a->canDelete('planning', 3, 3));
        assertSame(false, $a->canDelete('planning', 4, 3), 'fremd angelegt');
        assertSame(false, $a->canDelete('planning', null, 3), 'Anlegender unbekannt');
        assertSame(false, $a->canDelete('accounting', 3, 3));
    },
    'basic sieht nichts und legt nichts an' => function () use ($as): void {
        $a = $as(['basic'], 7);
        assertSame(false, $a->visible([7]));
        assertSame(false, $a->canEdit('planning', [7]));
        assertSame(false, $a->canCreate());
        assertSame(false, $a->canDelete('planning', 3, 3));
    },
    'mehrere Rollen ergeben die Vereinigung' => function () use ($as): void {
        $a = $as(['coach', 'reviewer'], 7);
        assertSame(true, $a->visible([9]), 'über reviewer');
        assertSame(false, $a->canEdit('planning', [9]), 'reviewer bearbeitet nicht');
        assertSame(true, $a->canEdit('planning', [7]), 'über coach');
        assertSame(false, $as([], 7)->visible([7]), 'keine Rolle');
    },
    'Prüfen, wieder öffnen und exportieren je nach Status' => function () use ($as): void {
        $can = static fn(TournamentAccess $a): array => array_map(
            static fn(string $s): array => [$a->canReview($s), $a->canReopen($s), $a->canExport($s)], ['planning', 'accounting', 'review', 'checked']);
        assertSame([[false, false, false], [false, false, true], [true, false, true], [false, true, true]], $can($as(['reviewer'])));
        assertSame(array_fill(0, 4, [false, false, false]), $can($as(['coach'], 7)));
    },
    'schon geprüft: nie löschbar' => function () use ($as): void {
        assertSame(false, $as(['admin'])->canDelete('planning', 3, 3, 2));
        assertSame(true, $as(['admin'])->canDelete('planning', 3, 3, 1));
    },
];
