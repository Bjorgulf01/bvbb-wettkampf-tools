<?php
declare(strict_types=1);

namespace App\Api;

use App\Auth\AuthGuard;
use App\Calendar\CalendarInput;
use App\Calendar\CalendarMatcher;
use App\Calendar\EventMerge;
use App\Http\Request;
use App\Http\Response;
use App\Http\Router;
use App\Rbac\Permissions;
use App\Repo\AuditRepo;
use App\Repo\CalendarRepo;
use Closure;
use PDO;
use Throwable;

/**
 * Turniere im Kalender: Liste, von Hand anlegen, ändern, löschen (Plan Turnierplanung, Task 3).
 * Protokoll mit object_type calendar_event, nur Feldnamen.
 */
final class CalendarController
{
    private const UPDATE_FIELDS = ['title', 'place', 'postal_code', 'country', 'start_date', 'end_date', 'entry_deadline',
        'category', 'tournament_url', 'announcement_url', 'cancelled', 'classes'];
    private const CREATE_FIELDS = [...self::UPDATE_FIELDS, 'organizer'];
    private const DEFAULT_ORGANIZER = 'BVBB';

    private CalendarRepo $calendar;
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
        $this->audit = new AuditRepo($pdo);
        $this->clock = $clock !== null ? Closure::fromCallable($clock) : time(...);
    }

    public function routes(Router $router): void
    {
        $router->add('GET', '/api/calendar/events', $this->list(...));
        $router->add('POST', '/api/calendar/events', $this->create(...));
        $router->add('PUT', '/api/calendar/events/{id}', $this->update(...));
        $router->add('DELETE', '/api/calendar/events/{id}', $this->delete(...));
    }

    /** Turniere, die im Jahr beginnen. Ohne calendar.priority fehlen die Prioritäten ganz. */
    private function list(Request $r, array $params): Response
    {
        if (!$this->can('calendar', Permissions::READ)) {
            return self::forbidden();
        }
        $year = $r->query['year'] ?? gmdate('Y', ($this->clock)());
        if (!is_string($year) || preg_match('/^[1-9]\d{3}$/D', $year) !== 1) {
            return self::invalid(['year']);
        }
        $showPriority = $this->can('calendar.priority', Permissions::READ);
        $events = array_map(static function (array $e) use ($showPriority): array {
            $out = ['id' => $e['id']];
            foreach (EventMerge::FIELDS as $field) {
                $out[$field] = $e[$field];
            }
            $out['sources'] = array_column($e['sources'], 'source');
            $out['classes'] = array_map(static fn(string $ak): array => ['ak' => $ak, 'disciplines' => $e['disciplines'][$ak]]
                + ($showPriority ? ['priority' => $e['class_priorities'][$ak]] : []), $e['classes']);
            return $out + ($showPriority ? ['priority' => $e['priority']] : []);
        }, $this->calendar->events((int) $year));
        return Response::json(['years' => $this->calendar->years(), 'events' => $events]);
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
    private function input(Request $r, array $allowed): array|Response
    {
        if (!$this->can('calendar.import', Permissions::WRITE)) {
            return self::forbidden();
        }
        $body = $r->json;
        if ($body === null || $body === [] || array_is_list($body)) {
            return Response::json(['error' => 'invalid_body'], 422);
        }
        $denied = array_values(array_map('strval', array_diff(array_keys($body), $allowed)));
        return $denied === [] ? $body : Response::json(['error' => 'forbidden', 'fields' => $denied], 403);
    }

    /** Turnier aus dem Pfad, bis zum Ende der Transaktion gesperrt. */
    private function load(array $params): ?array
    {
        $id = $params['id'] ?? '';
        return preg_match('/^[1-9]\d{0,9}$/D', $id) === 1 ? ($this->calendar->events(id: (int) $id, lock: true)[0] ?? null) : null;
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
