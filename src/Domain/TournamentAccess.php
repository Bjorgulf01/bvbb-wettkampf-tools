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

    public function canDelete(string $status, ?int $createdBy, int $myUserId): bool
    {
        if ($status !== 'planning') {
            return false;
        }
        return $this->isAdmin() || ($this->can('tournaments', Permissions::WRITE) && $createdBy === $myUserId);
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
