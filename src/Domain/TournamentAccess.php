<?php
declare(strict_types=1);

namespace App\Domain;

use App\Rbac\Permissions;

/**
 * Wer welches Turnier sieht und ändern darf (Plan 2a, Festlegungen: Rechte).
 * tournaments = eigene Turniere (Betreuer des Turniers), tournaments.all = alle Turniere.
 */
final class TournamentAccess
{
    /** Status, in denen Turniere noch bearbeitet werden können. */
    private const EDITABLE = ['planning', 'accounting'];

    /**
     * @param list<string> $roles Rollen der angemeldeten Person
     * @param int|null $myCoachId ihr aktiver Eintrag in der Betreuerliste
     */
    public function __construct(
        private readonly Permissions $p,
        private readonly array $roles,
        private readonly ?int $myCoachId,
    ) {
    }

    public function canCreate(): bool
    {
        return $this->can('tournaments', Permissions::WRITE) || $this->isAdmin();
    }

    /** @param list<int> $coachIds Betreuer des Turniers */
    public function visible(array $coachIds): bool
    {
        return $this->can('tournaments.all', Permissions::READ)
            || ($this->can('tournaments', Permissions::READ) && $this->isOwn($coachIds));
    }

    /** @param list<int> $coachIds Betreuer des Turniers */
    public function canEdit(string $status, array $coachIds): bool
    {
        if (!in_array($status, self::EDITABLE, true)) {
            return false;
        }
        return $this->isAdmin() || ($this->can('tournaments', Permissions::WRITE) && $this->isOwn($coachIds));
    }

    /** Ein schon einmal geprüftes Turnier (revision > 1) bleibt erhalten, auch wenn sein Enddatum verschoben wird. */
    public function canDelete(string $status, ?int $createdBy, int $myUserId, int $revision = 1): bool
    {
        if ($status !== 'planning' || $revision > 1) {
            return false;
        }
        return $this->isAdmin() || ($this->can('tournaments', Permissions::WRITE) && $createdBy === $myUserId);
    }

    /** Recht zum Prüfen, unabhängig vom Status: Prüfer und Administrator. */
    public function isReviewer(): bool
    {
        return $this->can('tournaments.review', Permissions::WRITE);
    }

    public function canReview(string $status): bool
    {
        return $status === 'review' && $this->isReviewer();
    }

    public function canReopen(string $status): bool
    {
        return $status === 'checked' && $this->isReviewer();
    }

    public function canExport(string $status): bool
    {
        return $status !== 'planning' && $this->mayExport();
    }

    /** Exportrecht unabhängig vom Status. */
    public function mayExport(): bool
    {
        return $this->can('tournaments.export', Permissions::WRITE);
    }

    /**
     * Was die Person bei diesem Betreuer festhalten darf (Plan 2c, Task 3, Tabelle), ohne Rücksicht auf Auslagen.
     * @param list<int> $coachIds Betreuer des Turniers
     * @param ?string $current gespeicherte Bestätigung
     * @return list<'submitted'|'none'|'undo'>
     */
    public function confirmRights(string $status, array $coachIds, int $coachId, ?string $current): array
    {
        if ($status !== 'accounting') {
            return [];
        }
        if ($this->isReviewer() || ($coachId === $this->myCoachId && $this->canEdit($status, $coachIds))) {
            return ['submitted', 'none', 'undo'];
        }
        if (!$this->canEdit($status, $coachIds)) {
            return [];
        }
        return $current === 'submitted' ? ['none'] : ['none', 'undo'];
    }

    public function isAdmin(): bool
    {
        return $this->can('tournaments.all', Permissions::WRITE);
    }

    /** @param list<int> $coachIds */
    private function isOwn(array $coachIds): bool
    {
        return $this->myCoachId !== null && in_array($this->myCoachId, $coachIds, true);
    }

    private function can(string $group, string $mode): bool
    {
        return $this->p->can($this->roles, $group, $mode);
    }
}
