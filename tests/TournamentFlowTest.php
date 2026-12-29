<?php
declare(strict_types=1);

use App\Domain\TournamentFlow;

return [
    'dueStatus: in Abrechnung erst am Tag nach dem Enddatum' => function (): void {
        assertSame('planning', TournamentFlow::dueStatus('planning', '2026-03-01', '2026-02-28'));
        assertSame('planning', TournamentFlow::dueStatus('planning', '2026-03-01', '2026-03-01'), 'am letzten Tag noch Planung');
        assertSame('accounting', TournamentFlow::dueStatus('planning', '2026-03-01', '2026-03-02'));
        assertSame('accounting', TournamentFlow::dueStatus('planning', '2026-12-31', '2027-01-01'), 'Jahreswechsel');
    },
    'dueStatus: Enddatum heute oder später geht zurück auf Planung' => function (): void {
        assertSame('planning', TournamentFlow::dueStatus('accounting', '2026-03-02', '2026-03-02'));
        assertSame('planning', TournamentFlow::dueStatus('accounting', '2026-03-03', '2026-03-02'));
        assertSame('accounting', TournamentFlow::dueStatus('accounting', '2026-03-01', '2026-03-02'));
    },
    'dueStatus: Zur Prüfung und Geprüft ändern sich nie' => function (): void {
        foreach (['review', 'checked'] as $status) {
            foreach (['2026-03-01', '2026-03-02', '2026-03-03'] as $today) {
                assertSame($status, TournamentFlow::dueStatus($status, '2026-03-02', $today), "$status $today");
            }
        }
    },
    'readyForReview: alle bestätigt, mindestens einer reicht ein, Aufteilung möglich' => function (): void {
        assertSame(true, TournamentFlow::readyForReview(['submitted'], 'split'));
        assertSame(true, TournamentFlow::readyForReview(['submitted', 'none'], 'bvbb'));
        assertSame(false, TournamentFlow::readyForReview([], 'split'), 'ohne Betreuer');
        assertSame(false, TournamentFlow::readyForReview(['submitted', null], 'split'), 'einer fehlt');
        assertSame(false, TournamentFlow::readyForReview(['none', 'none'], 'split'), 'niemand reicht ein');
        assertSame(false, TournamentFlow::readyForReview(['submitted'], 'blocked'));
    },
    'Sperren: was außer offenen Bestätigungen fehlt' => function (): void {
        assertSame([], TournamentFlow::blockers(['submitted', null], 3, 0));
        assertSame(['no_coach', 'no_athletes'], TournamentFlow::blockers([], 0, 0));
        assertSame(['no_submission', 'no_state'], TournamentFlow::blockers(['none', 'none'], 3, 1));
        assertSame([], TournamentFlow::blockers(['none', null], 3, 0), 'einer kann noch einreichen');
    },
];
