<?php
declare(strict_types=1);

namespace App\Api;

use App\Auth\AuthGuard;
use App\Calendar\CalendarInput;
use App\Calendar\CalendarMatcher;
use App\Calendar\EventMerge;
use App\Calendar\RowBuilder;
use App\Domain\Fee;
use App\Domain\SeasonAge;
use App\Domain\TournamentAccess;
use App\Domain\TournamentInput;
use App\Http\Request;
use App\Http\Response;
use App\Http\Router;
use App\Rbac\Permissions;
use App\Repo\AuditRepo;
use App\Repo\CalendarRepo;
use App\Repo\CoachRepo;
use App\Repo\PlayerRepo;
use App\Repo\SettingsRepo;
use App\Repo\TournamentRepo;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use PDO;
use Throwable;

/**
 * Turniere im Kalender: Liste mit passenden Kaderathleten, von Hand anlegen, ändern, löschen, bewerten und
 * Athleten vormerken, in die Turnierabrechnung übergeben (Plan Turnierplanung, Task 3, 7 und 9). Namen von Athleten nur mit calendar.nominations.
 * Daten für Schulbefreiungen nur mit calendar.school_letters (Plan Schulbefreiungen, Task 1).
 * Protokoll mit object_type calendar_event, nur Feldnamen; bei den Schulbefreiungen Zahl der Athleten und Zeitraum.
 */
final class CalendarController
{
    private const UPDATE_FIELDS = ['title', 'place', 'postal_code', 'country', 'start_date', 'end_date', 'entry_deadline',
        'category', 'tournament_url', 'announcement_url', 'cancelled', 'classes'];
    private const CREATE_FIELDS = [...self::UPDATE_FIELDS, 'organizer'];
    private const DEFAULT_ORGANIZER = 'BVBB';

    /** Felder bei der Übergabe in die Turnierabrechnung; die Sätze kommen aus der Verwaltung. */
    private const HANDOVER_FIELDS = ['title', 'place', 'start_date', 'end_date', 'base_fee_cents', 'account'];

    /** Felder für die Schulbefreiungen. Die Tage liegen höchstens so weit vor dem Beginn und nach dem Ende des Turniers. */
    private const LETTER_FIELDS = ['player_ids', 'from', 'to'];
    private const LETTER_MARGIN_DAYS = 14;
    private const LETTER_MAX_ATHLETES = 500;

    /** Einzige Spielerfelder der Turnierplanung (S10), dazu die berechnete AK. Ausnahme: die Schule in schoolLetters(). */
    private const PLAYER_FIELDS = ['last_name', 'first_name', 'club_short', 'gender', 'birth_year', 'roster_status'];
    private const TZ = 'Europe/Berlin';

    private CalendarRepo $calendar;
    private PlayerRepo $players;
    private AuditRepo $audit;
    private Closure $clock;

    /** @param (callable(): int)|null $clock Unixzeit, Standard time() */
    public function __construct(
        private PDO $pdo,
        private Permissions $permissions,
        private AuthGuard $guard,
        ?callable $clock = null,
    ) {
        $this->calendar = new CalendarRepo($pdo);
        $this->players = new PlayerRepo($pdo);
        $this->audit = new AuditRepo($pdo);
        $this->clock = $clock !== null ? Closure::fromCallable($clock) : time(...);
    }

    public function routes(Router $router): void
    {
        $router->add('GET', '/api/calendar/events', $this->list(...));
        $router->add('POST', '/api/calendar/events', $this->create(...));
        $router->add('PUT', '/api/calendar/events/{id}', $this->update(...));
        $router->add('DELETE', '/api/calendar/events/{id}', $this->delete(...));
        $router->add('PUT', '/api/calendar/events/{id}/priority', $this->setPriority(...));
        $router->add('GET', '/api/calendar/events/{id}/athletes', $this->eventAthletes(...));
        $router->add('PUT', '/api/calendar/events/{id}/nominations/{player_id}', $this->nominate(...));
        $router->add('DELETE', '/api/calendar/events/{id}/nominations/{player_id}', $this->removeNomination(...));
        $router->add('POST', '/api/calendar/events/{id}/tournament', $this->handover(...));
        $router->add('POST', '/api/calendar/events/{id}/school-letters', $this->schoolLetters(...));
        $router->add('GET', '/api/calendar/athletes', $this->athletes(...));
    }

    /** Turniere, die im Jahr beginnen, mit ?ak= nur die mit einer dieser Altersklassen. */
    private function list(Request $r, array $params): Response
    {
        if (!$this->can('calendar', Permissions::READ)) {
            return self::forbidden();
        }
        $year = $this->year($r);
        if ($year === null) {
            return self::invalid(['year']);
        }
        $aks = null;
        if (isset($r->query['ak'])) {
            $aks = is_string($r->query['ak']) ? explode(',', $r->query['ak']) : [''];
            if (array_diff($aks, RowBuilder::CLASSES) !== []) {
                return self::invalid(['ak']);
            }
        }
        [$events, $rosterCounts] = $this->plan($year, $aks);
        return Response::json(['years' => $this->calendar->years(), 'roster_counts' => $rosterCounts, 'events' => $events]);
    }

    /**
     * Turniere eines Jahres mit Zahlen, aber ohne Namen von Athleten. Ohne calendar.priority fehlen die Prioritäten
     * und die Überschneidungen, aus denen sie sich ableiten ließen.
     *
     * @param list<string>|null $aks begrenzt Turniere, passende Athleten und Überschneidungen
     * @return array{list<array<string, mixed>>, array<string, int>} Turniere und Zahl der aktiven Athleten je AK
     */
    private function plan(int $year, ?array $aks): array
    {
        // Spieler nur einmal laden und je Turnier in PHP zählen.
        $rosterCounts = array_fill_keys(RowBuilder::CLASSES, 0);
        $ages = [];
        foreach ($this->players->list(['birth_year'], true) as $p) {
            $ages[] = $age = SeasonAge::classes($p['birth_year'], $year);
            foreach ($age['own'] as $ak) {
                $rosterCounts[$ak]++;
            }
        }
        $showPriority = $this->can('calendar.priority', Permissions::READ);
        $details = $this->calendar->planDetails($year);
        $clashes = $showPriority ? $this->calendar->clashes($year, $aks) : [];
        [$access] = $this->tournamentAccess();
        $coachIds = (new TournamentRepo($this->pdo))->coachIdsByTournament();

        $events = [];
        foreach ($this->calendar->events($year) as $e) {
            $counted = $aks === null ? $e['classes'] : array_values(array_intersect($e['classes'], $aks));
            if ($aks !== null && $counted === []) {
                continue;
            }
            $fits = array_count_values(array_filter(array_map(static fn(array $age): ?string => SeasonAge::fit($age, $counted), $ages)));
            $out = ['id' => $e['id']];
            foreach (EventMerge::FIELDS as $field) {
                $out[$field] = $e[$field];
            }
            $out['sources'] = array_column($e['sources'], 'source');
            $out['classes'] = array_map(static fn(string $ak): array => ['ak' => $ak, 'disciplines' => $e['disciplines'][$ak]]
                + ($showPriority ? ['priority' => $e['class_priorities'][$ak]] : []), $e['classes']);
            if ($showPriority) {
                $out += ['priority' => $e['priority'], 'priority_by_name' => $details[$e['id']]['priority_by_name'],
                    'priority_at' => $details[$e['id']]['priority_at'], 'clashes' => $clashes[$e['id']] ?? []];
            }
            $tid = $e['tournament_id'];
            $events[] = $out + [
                'fit_own' => $fits['own'] ?? 0,
                'fit_up' => $fits['up'] ?? 0,
                'nominated' => $details[$e['id']]['nominated'],
                'linked' => $tid !== null,
                'tournament_id_visible' => $tid !== null && $access->visible($coachIds[$tid] ?? []) ? $tid : null,
            ];
        }
        return [$events, $rosterCounts];
    }

    /** Priorität des Turniers oder mit ak die Abweichung einer Altersklasse. null heißt offen beziehungsweise wie das Turnier. */
    private function setPriority(Request $r, array $params): Response
    {
        $body = $this->input($r, ['ak', 'priority'], 'calendar.priority');
        if ($body instanceof Response) {
            return $body;
        }
        return $this->transaction(function () use ($body, $params): Response {
            $event = $this->load($params);
            if ($event === null) {
                return self::notFound();
            }
            $ak = $body['ak'] ?? null;
            $invalid = array_key_exists('ak', $body) && !in_array($ak, $event['classes'], true) ? ['ak'] : [];
            $priority = $body['priority'] ?? null;
            if (!array_key_exists('priority', $body) || !in_array($priority, [null, 1, 2, 3, 4, 5], true)) {
                $invalid[] = 'priority';
            }
            if ($invalid !== []) {
                return self::invalid($invalid);
            }
            if ($priority !== ($ak === null ? $event['priority'] : $event['class_priorities'][$ak])) {
                $userId = $this->guard->currentUser()?->id;
                $this->calendar->setPriority($event['id'], $ak, $priority, $userId);
                $this->audit->log($userId, 'priority', 'calendar_event', $event['id'], 'fields: priority' . ($ak === null ? '' : " ($ak)"));
            }
            [$events] = $this->plan((int) substr($event['start_date'], 0, 4), null);
            return Response::json(array_column($events, null, 'id')[$event['id']]);
        });
    }

    /** Alle aktiven Athleten zu einem Turnier, dazu Vorgemerkte, die inzwischen passiv sind (unter exceptions). */
    private function eventAthletes(Request $r, array $params): Response
    {
        if (!$this->can('calendar.nominations', Permissions::READ)) {
            return self::forbidden();
        }
        $event = $this->load($params, lock: false);
        if ($event === null) {
            return self::notFound();
        }
        $year = (int) substr($event['start_date'], 0, 4);
        $nominated = array_flip($this->calendar->nominatedPlayers($event['id']));
        $parallel = $this->calendar->parallelNominations($event['id']);
        $out = ['own' => [], 'up' => [], 'exceptions' => [], 'others' => []];
        foreach ($this->players->list([...self::PLAYER_FIELDS, 'active']) as $p) {
            $isNominated = isset($nominated[$p['id']]);
            if (!$p['active'] && !$isNominated) {
                continue;
            }
            $age = SeasonAge::classes($p['birth_year'], $year);
            $group = ($p['active'] ? SeasonAge::fit($age, $event['classes']) : null) ?? ($isNominated ? 'exceptions' : 'others');
            $out[$group][] = self::player($p, $age) + ['nominated' => $isNominated, 'other_events' => $parallel[$p['id']] ?? []];
        }
        return Response::json($out);
    }

    private function nominate(Request $r, array $params): Response
    {
        return $this->changeNomination($params, function (array $event, array $player, ?int $userId): Response {
            if (!$player['active']) {
                return self::invalid(['player_id']);
            }
            if ($this->calendar->nominate($event['id'], $player['id'], $userId)) {
                $this->audit->log($userId, 'nomination_add', 'calendar_event', $event['id'], 'player: ' . $player['id']);
            }
            return Response::json(['nominated' => true]);
        });
    }

    private function removeNomination(Request $r, array $params): Response
    {
        return $this->changeNomination($params, function (array $event, array $player, ?int $userId): Response {
            if ($this->calendar->removeNomination($event['id'], $player['id'])) {
                $this->audit->log($userId, 'nomination_remove', 'calendar_event', $event['id'], 'player: ' . $player['id']);
            }
            return Response::json(['nominated' => false]);
        });
    }

    /**
     * Gemeinsame Prüfung beim Vormerken und Entfernen. Nach der Übergabe führt das Turnier der Abrechnung.
     * @param callable(array<string, mixed>, array<string, mixed>, ?int): Response $change Turnier, Athlet, handelnde Person
     */
    private function changeNomination(array $params, callable $change): Response
    {
        if (!$this->can('calendar.nominations', Permissions::WRITE)) {
            return self::forbidden();
        }
        return $this->transaction(function () use ($params, $change): Response {
            $event = $this->load($params);
            $playerId = self::id($params['player_id'] ?? '');
            $player = $playerId === null ? null : $this->players->find($playerId, ['active']);
            if ($event === null || $player === null) {
                return self::notFound();
            }
            if ($event['tournament_id'] !== null) {
                return Response::json(['error' => 'linked'], 409);
            }
            return $change($event, $player, $this->guard->currentUser()?->id);
        });
    }

    /**
     * Legt aus dem Plan ein Turnier der Abrechnung an, mit den Vorgemerkten (S8). Rechte, Prüfung und Sätze wie bei
     * POST /api/tournaments. Wer sich nicht berechnen lässt (Gast ohne Satz), wird nicht übernommen und in skipped genannt.
     * Wegen dieser Namen gehört das Leserecht auf Vormerkungen dazu.
     */
    private function handover(Request $r, array $params): Response
    {
        [$access, $coachId] = $this->tournamentAccess();
        if (!$this->can('calendar', Permissions::READ) || !$this->can('calendar.nominations', Permissions::READ) || !$access->canCreate()) {
            return self::forbidden();
        }
        if (!$access->isAdmin() && $coachId === null) {
            return Response::json(['error' => 'no_coach_link'], 403);
        }
        $body = self::body($r, self::HANDOVER_FIELDS);
        if ($body instanceof Response) {
            return $body;
        }
        $settings = new SettingsRepo($this->pdo);
        [$data, $invalid] = TournamentInput::validateNew($body, self::HANDOVER_FIELDS, array_column($settings->list('account', true), 'label'));
        if ($invalid !== []) {
            return self::invalid($invalid);
        }
        $data += $settings->fees();
        return $this->transaction(function () use ($params, $data, $coachId): Response {
            $event = $this->load($params); // gesperrt: Von zwei gleichzeitigen Anfragen sieht die zweite die Verknüpfung.
            if ($event === null) {
                return self::notFound();
            }
            if ($event['tournament_id'] !== null) {
                return Response::json(['error' => 'linked'], 409);
            }
            $userId = $this->guard->currentUser()?->id;
            $tournaments = new TournamentRepo($this->pdo);
            $id = $tournaments->create($data, $userId, $coachId);
            $added = 0;
            $skipped = [];
            foreach ($this->calendar->nominees($event['id']) as $p) {
                $case = Fee::defaultCase($p['club_id']);
                $fee = Fee::resolve($case, null, null, $data['base_fee_cents'], $data['sibling_pct'], $data['cancel_pct'], $data['guest_pct']);
                if (!$fee['ok']) {
                    $skipped[] = ['player_id' => $p['id'], 'name' => $p['last_name'] . ', ' . $p['first_name'], 'reason' => 'needs_override'];
                    continue;
                }
                $tournaments->addParticipant($id, $p['id'], ['fee_case' => $case, 'fee_cents' => $fee['fee_cents'], 'fee_overridden' => false, 'fee_reason' => null]);
                $added++;
            }
            $this->calendar->linkTournament($event['id'], $id);
            $this->audit->log($userId, 'create', 'tournament', $id, 'fields: ' . implode(', ', array_keys($data)));
            if ($added > 0) {
                $this->audit->log($userId, 'participant_add', 'tournament', $id, "from calendar_event: $added");
            }
            $this->audit->log($userId, 'handover', 'calendar_event', $event['id'], 'tournament: ' . $id);
            return Response::json(['tournament_id' => $id, 'added' => $added, 'skipped' => $skipped], 201);
        });
    }

    /** @return array{TournamentAccess, ?int} Rechte in der Turnierabrechnung und eigener Eintrag in der Betreuerliste */
    private function tournamentAccess(): array
    {
        $user = $this->guard->currentUser();
        $coachId = $user === null ? null : (new CoachRepo($this->pdo))->idForUser($user->id);
        return [new TournamentAccess($this->permissions, $user?->roles ?? [], $coachId), $coachId];
    }

    /** Aktive Athleten eines Jahres. Wer noch nirgends vorgemerkt ist, steht oben, darin wer die wenigsten passenden Turniere hat. */
    private function athletes(Request $r, array $params): Response
    {
        if (!$this->can('calendar.nominations', Permissions::READ)) {
            return self::forbidden();
        }
        $year = $this->year($r);
        if ($year === null) {
            return self::invalid(['year']);
        }
        // Turniere je AK mit wirksamer Priorität 1 oder 2, ohne abgesagte. Nur mit Leserecht für Prioritäten.
        $showPriority = $this->can('calendar.priority', Permissions::READ);
        $matching = [];
        $cancelled = [];
        foreach ($this->calendar->events($year) as $e) {
            if ($e['cancelled']) {
                $cancelled[] = $e['id'];
                continue;
            }
            foreach ($e['classes'] as $ak) {
                if ($showPriority && in_array($e['class_priorities'][$ak] ?? $e['priority'], [1, 2], true)) {
                    $matching[$ak][] = $e['id'];
                }
            }
        }
        $nominated = $this->calendar->nominationsByPlayer($year);
        $rows = [];
        foreach ($this->players->list(self::PLAYER_FIELDS, true) as $p) {
            $age = SeasonAge::classes($p['birth_year'], $year);
            $row = self::player($p, $age);
            $rows[] = $row + ['up_class' => $age['up'][0] ?? null, 'matching' => $matching[$row['ak']] ?? [], 'nominated' => $nominated[$p['id']] ?? []];
        }
        // Vormerkungen für abgesagte Turniere zählen für die Reihenfolge nicht. Bei Gleichstand bleibt die Reihenfolge nach Name (usort ist stabil). Ohne AK zuletzt.
        $rank = array_flip([...RowBuilder::CLASSES, '']);
        $key = static fn(array $a): array => [count(array_diff($a['nominated'], $cancelled)), count($a['matching']), $rank[$a['ak']]];
        usort($rows, static fn(array $a, array $b): int => $key($a) <=> $key($b));
        return Response::json(['athletes' => $rows]);
    }

    /**
     * Stammfelder eines Athleten, genau die nach S10 erlaubten.
     * @param array{own: list<string>, up: list<string>} $age
     */
    private static function player(array $p, array $age): array
    {
        return ['player_id' => $p['id'], 'last_name' => $p['last_name'], 'first_name' => $p['first_name'], 'club_short' => $p['club_short'],
            'gender' => $p['gender'], 'birth_year' => $p['birth_year'], 'ak' => $age['own'][0] ?? '', 'roster_status' => $p['roster_status']];
    }

    /**
     * Daten für die Schreiben an die Schulen: das Turnier und die Schule der ausgewählten Vorgemerkten.
     * POST, damit keine Personendaten in der Adresse stehen. Gespeichert wird nur der Protokolleintrag, ohne Namen und Schule.
     */
    private function schoolLetters(Request $r, array $params): Response
    {
        foreach (['calendar', 'calendar.nominations', 'calendar.school_letters'] as $group) {
            if (!$this->can($group, Permissions::READ)) {
                return self::forbidden();
            }
        }
        $body = self::body($r, self::LETTER_FIELDS);
        if ($body instanceof Response) {
            return $body;
        }
        return $this->transaction(function () use ($body, $params): Response {
            $event = $this->load($params);
            if ($event === null) {
                return self::notFound();
            }
            if ($event['cancelled']) {
                return Response::json(['error' => 'cancelled'], 409);
            }
            $body += array_fill_keys(self::LETTER_FIELDS, null);
            $invalid = self::invalidLetterFields($body, $event);
            if ($invalid !== []) {
                return self::invalid($invalid);
            }
            $athletes = $this->calendar->nomineeSchools($event['id'], $body['player_ids']);
            if (count($athletes) !== count($body['player_ids'])) {
                return self::invalid(['player_ids']);
            }
            $this->audit->log($this->guard->currentUser()?->id, 'school_letters', 'calendar_event', $event['id'],
                sprintf('athletes: %d, %s to %s', count($athletes), $body['from'], $body['to']));
            return Response::json([
                'event' => array_intersect_key($event, array_flip(['title', 'place', 'country', 'start_date', 'end_date'])),
                'athletes' => array_map(static function (array $a): array {
                    $school = trim((string) $a['school']);
                    return array_replace($a, ['school' => $school === '' ? null : $school]);
                }, $athletes),
            ]);
        });
    }

    /** @return list<string> ungültige Felder in der Reihenfolge von LETTER_FIELDS */
    private static function invalidLetterFields(array $body, array $event): array
    {
        $ids = $body['player_ids'];
        $validIds = is_array($ids) && $ids !== [] && array_is_list($ids) && count($ids) <= self::LETTER_MAX_ATHLETES
            && array_filter($ids, static fn(mixed $id): bool => !is_int($id) || $id < 1) === [] && count(array_unique($ids)) === count($ids);
        $day = static fn(string $date, string $sign): string => (new DateTimeImmutable($date))->modify($sign . self::LETTER_MARGIN_DAYS . ' days')->format('Y-m-d');
        $validFrom = CalendarInput::isDate($body['from']) && $body['from'] >= $day($event['start_date'], '-');
        $validTo = CalendarInput::isDate($body['to']) && $body['to'] <= $day($event['end_date'], '+')
            && (!$validFrom || $body['to'] >= $body['from']);
        return array_keys(array_filter(['player_ids' => !$validIds, 'from' => !$validFrom, 'to' => !$validTo]));
    }

    /** Jahr der Anfrage, null wenn ungültig. Ohne Angabe das laufende, ab Oktober das folgende, wenn es dort Turniere gibt. */
    private function year(Request $r): ?int
    {
        if (isset($r->query['year'])) {
            $year = $r->query['year'];
            return is_string($year) && preg_match('/^[1-9]\d{3}$/D', $year) === 1 ? (int) $year : null;
        }
        $today = (new DateTimeImmutable('@' . ($this->clock)()))->setTimezone(new DateTimeZone(self::TZ));
        $year = (int) $today->format('Y');
        return (int) $today->format('n') >= 10 && in_array($year + 1, $this->calendar->years(), true) ? $year + 1 : $year;
    }

    private function create(Request $r, array $params): Response
    {
        $body = $this->input($r, self::CREATE_FIELDS);
        if ($body instanceof Response) {
            return $body;
        }
        $body += ['title' => null, 'start_date' => null, 'end_date' => null, 'classes' => null, 'cancelled' => false, 'organizer' => self::DEFAULT_ORGANIZER];
        [$data, $invalid] = CalendarInput::validate($body, null);
        if (($data['classes'] ?? null) === []) {
            $invalid[] = 'classes';
        }
        if ($invalid !== []) {
            return self::invalid(array_intersect(self::CREATE_FIELDS, $invalid));
        }
        $data['classes'] = array_fill_keys($data['classes'], null);
        $user = $this->guard->currentUser();
        $id = $this->transaction(function () use ($data, $r, $user): int {
            $id = $this->calendar->create($data, null, $user?->id);
            $values = EventMerge::sourceValues($data + array_fill_keys(EventMerge::FIELDS, null));
            $key = CalendarMatcher::sourceKey($data['start_date'], $data['organizer'], $data['title']);
            $this->calendar->saveSource(null, $id, 'manual', null, $key, $values, null);
            $fields = array_intersect(self::CREATE_FIELDS, [...array_keys((array) $r->json), 'organizer']);
            $this->audit->log($user?->id, 'create', 'calendar_event', $id, 'fields: ' . implode(', ', $fields));
            return $id;
        });
        return Response::json(['id' => $id], 201);
    }

    /** Geänderte Felder gelten als von Hand gesetzt, ein Import überschreibt sie nicht mehr. */
    private function update(Request $r, array $params): Response
    {
        $body = $this->input($r, self::UPDATE_FIELDS);
        if ($body instanceof Response) {
            return $body;
        }
        return $this->transaction(function () use ($body, $params): Response {
            $event = $this->load($params);
            if ($event === null) {
                return self::notFound();
            }
            [$data, $invalid] = CalendarInput::validate($body, $event);
            if ($invalid !== []) {
                return self::invalid(array_intersect(self::UPDATE_FIELDS, $invalid));
            }
            $changed = array_values(array_filter(self::UPDATE_FIELDS,
                static fn(string $f): bool => array_key_exists($f, $data) && $data[$f] !== $event[$f]));
            if ($changed !== []) {
                $this->calendar->update($event['id'], array_diff_key(array_intersect_key($data, array_flip($changed)), ['classes' => true]));
                if (in_array('classes', $changed, true)) {
                    $this->calendar->setClasses($event['id'], array_fill_keys($data['classes'], null));
                }
                $this->calendar->setManualFields($event['id'], array_values(array_unique([...$event['manual_fields'], ...$changed])));
                $this->audit->log($this->guard->currentUser()?->id, 'update', 'calendar_event', $event['id'], 'fields: ' . implode(', ', $changed));
            }
            return Response::json(['id' => $event['id'], 'changed' => $changed]);
        });
    }

    /** Nur von Hand angelegte Turniere ohne Vormerkung und ohne Abrechnung. */
    private function delete(Request $r, array $params): Response
    {
        if (!$this->can('calendar.import', Permissions::WRITE)) {
            return self::forbidden();
        }
        return $this->transaction(function () use ($params): Response {
            $event = $this->load($params);
            if ($event === null) {
                return self::notFound();
            }
            if (array_column($event['sources'], 'source') !== ['manual'] || $event['tournament_id'] !== null || $this->calendar->hasNominations($event['id'])) {
                return Response::json(['error' => 'not_deletable'], 409);
            }
            $this->calendar->delete($event['id']);
            $this->audit->log($this->guard->currentUser()?->id, 'delete', 'calendar_event', $event['id'], 'calendar_event');
            return Response::json(['deleted' => true]);
        });
    }

    /**
     * Prüft Recht, Aufbau und Feldnamen einer Anfrage zum Speichern.
     * @param list<string> $allowed
     * @return array<string, mixed>|Response
     */
    private function input(Request $r, array $allowed, string $group = 'calendar.import'): array|Response
    {
        if (!$this->can($group, Permissions::WRITE)) {
            return self::forbidden();
        }
        return self::body($r, $allowed);
    }

    /**
     * @param list<string> $allowed
     * @return array<string, mixed>|Response
     */
    private static function body(Request $r, array $allowed): array|Response
    {
        $body = $r->json;
        if ($body === null || $body === [] || array_is_list($body)) {
            return Response::json(['error' => 'invalid_body'], 422);
        }
        $denied = array_values(array_map('strval', array_diff(array_keys($body), $allowed)));
        return $denied === [] ? $body : Response::json(['error' => 'forbidden', 'fields' => $denied], 403);
    }

    /** Turnier aus dem Pfad, mit $lock bis zum Ende der Transaktion gesperrt. */
    private function load(array $params, bool $lock = true): ?array
    {
        $id = self::id($params['id'] ?? '');
        return $id === null ? null : ($this->calendar->events(id: $id, lock: $lock)[0] ?? null);
    }

    private static function id(string $raw): ?int
    {
        return preg_match('/^[1-9]\d{0,9}$/D', $raw) === 1 ? (int) $raw : null;
    }

    private function can(string $group, string $mode): bool
    {
        return $this->permissions->can($this->guard->currentUser()?->roles ?? [], $group, $mode);
    }

    private static function forbidden(): Response
    {
        return Response::json(['error' => 'forbidden'], 403);
    }

    private static function notFound(): Response
    {
        return Response::json(['error' => 'not_found'], 404);
    }

    private static function invalid(array $fields): Response
    {
        return Response::json(['error' => 'invalid', 'fields' => array_values($fields)], 422);
    }

    private function transaction(callable $fn): mixed
    {
        $this->pdo->beginTransaction();
        try {
            $result = $fn();
            $this->pdo->commit();
            return $result;
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }
}
