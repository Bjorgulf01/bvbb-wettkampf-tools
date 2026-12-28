<?php
declare(strict_types=1);

namespace App\Api;

use App\Auth\AuthGuard;
use App\Calendar\CalendarFileException;
use App\Calendar\CsvReader;
use App\Calendar\FormatDetector;
use App\Calendar\ImportPlan;
use App\Http\Request;
use App\Http\Response;
use App\Http\Router;
use App\Rbac\Permissions;
use App\Repo\AuditRepo;
use App\Repo\CalendarRepo;
use PDO;
use Throwable;

/**
 * Turniere aus einer Datei übernehmen (Plan Turnierplanung, Task 3). Vorschau und Übernehmen rechnen gleich,
 * der Server verlässt sich beim Übernehmen nicht auf die Vorschau.
 * Protokoll mit object_type calendar_import: nur Quelle und Zahlen.
 */
final class CalendarImportController
{
    private const FIELDS = ['content_base64', 'dry_run', 'decisions'];
    private const MAX_BYTES = 2 * 1024 * 1024;
    private const MAX_ROWS = 2000;

    private CalendarRepo $calendar;
    private AuditRepo $audit;

    public function __construct(
        private PDO $pdo,
        private Permissions $permissions,
        private AuthGuard $guard,
    ) {
        $this->calendar = new CalendarRepo($pdo);
        $this->audit = new AuditRepo($pdo);
    }

    public function routes(Router $router): void
    {
        $router->add('GET', '/api/calendar/sources', $this->sources(...));
        $router->add('POST', '/api/calendar/import', $this->import(...));
    }

    private function sources(Request $r, array $params): Response
    {
        if (!$this->allowed()) {
            return Response::json(['error' => 'forbidden'], 403);
        }
        $out = [];
        foreach ($this->calendar->lastImports() as $key => $last) {
            $out[] = ['key' => (string) $key, 'last_import' => $last];
        }
        return Response::json(['sources' => $out]);
    }

    private function import(Request $r, array $params): Response
    {
        if (!$this->allowed()) {
            return Response::json(['error' => 'forbidden'], 403);
        }
        $body = $r->json;
        if ($body === null || $body === [] || array_is_list($body)) {
            return Response::json(['error' => 'invalid_body'], 422);
        }
        $denied = array_values(array_map('strval', array_diff(array_keys($body), self::FIELDS)));
        if ($denied !== []) {
            return Response::json(['error' => 'forbidden', 'fields' => $denied], 403);
        }
        $bytes = is_string($body['content_base64'] ?? null) ? base64_decode($body['content_base64'], true) : false;
        $dryRun = $body['dry_run'] ?? null;
        $decisions = self::decisions($body['decisions'] ?? []);
        $invalid = array_keys(array_filter(['content_base64' => $bytes === false, 'dry_run' => !is_bool($dryRun), 'decisions' => $decisions === null]));
        if ($invalid !== []) {
            return Response::json(['error' => 'invalid', 'fields' => $invalid], 422);
        }
        if (strlen($bytes) > self::MAX_BYTES) {
            return Response::json(['error' => 'too_large'], 413);
        }
        try {
            $csv = CsvReader::read($bytes, self::MAX_ROWS);
            $format = FormatDetector::detect($csv['header'], $csv['rows']);
        } catch (CalendarFileException $e) {
            if ($e->reason === 'too_many_rows') {
                return Response::json(['error' => 'too_large'], 413);
            }
            return Response::json(['error' => 'bad_file', 'reason' => $e->reason] + ($e->columns === [] ? [] : ['columns' => $e->columns])
                + ($e->detail === '' ? [] : ['detail' => $e->detail]), 422);
        }
        $file = $format->parse($csv['header'], $csv['rows']);
        foreach ($csv['broken'] as $line) {
            $file['issues'][] = ['line' => $line, 'code' => 'broken_row', 'detail' => ''];
        }
        usort($file['issues'], static fn(array $a, array $b): int => $a['line'] <=> $b['line']);

        $head = [
            'format' => $format->name(),
            'source' => $file['source'],
            'list_date' => $file['list_date'],
            'source_is_new' => !array_key_exists($file['source'], $this->calendar->lastImports()),
        ];
        if ($dryRun) {
            $plan = ImportPlan::build($file['source'], $file['rows'], $this->calendar->events(), $decisions, $file['dropped']);
        } else {
            $result = $this->save($head, $file, $decisions);
            if ($result instanceof Response) {
                return $result;
            }
            $plan = $result;
        }
        if ($plan['bad_decisions'] !== []) {
            return self::badDecisions($plan);
        }
        return Response::json($head + ['items' => $plan['items'], 'missing' => $plan['missing'], 'issues' => $file['issues'],
            'unknown_columns' => $file['unknown'], 'counts' => $plan['counts']]);
    }

    /**
     * Rechnet neu und speichert alles oder nichts.
     * @param array<int, array{action: string, event_id?: int}> $decisions
     * @return array<string, mixed>|Response der Plan mit den neuen Kennungen, oder der Grund, warum nichts gespeichert wurde
     */
    private function save(array $head, array $file, array $decisions): array|Response
    {
        if (!$this->calendar->lockImport()) {
            return Response::json(['error' => 'busy'], 409);
        }
        try {
            $this->pdo->beginTransaction();
            $plan = ImportPlan::build($head['source'], $file['rows'], $this->calendar->events(lock: true), $decisions, $file['dropped']);
            if ($plan['bad_decisions'] !== [] || $plan['undecided'] !== []) {
                $this->pdo->rollBack();
                return $plan['bad_decisions'] !== [] ? self::badDecisions($plan)
                    : Response::json(['error' => 'undecided', 'lines' => $plan['undecided']], 409);
            }
            $userId = (int) $this->guard->currentUser()?->id;
            $counts = $plan['counts'];
            $importId = $this->calendar->createImport($head['source'], $head['format'], $head['list_date'], $userId, $counts);
            foreach ($plan['writes'] as $i => $write) {
                $eventId = $write['event_id'];
                if ($eventId === null) {
                    $eventId = $this->calendar->create($write['values'], $write['priority'], $userId);
                    $plan['items'][$i]['event_id'] = $eventId;
                } else {
                    $this->calendar->update($eventId, $write['set']);
                    if ($write['classes'] !== null) {
                        $this->calendar->setClasses($eventId, $write['classes']);
                    }
                }
                $this->calendar->saveSource($write['source_id'], $eventId, $head['source'], $write['external_id'], $write['source_key'], $write['values'], $importId);
            }
            $this->audit->log($userId, 'import', 'calendar_import', $importId, sprintf(
                'source: %s, created: %d, updated: %d, unchanged: %d, merged: %d, skipped: %d',
                $head['source'], $counts['new'], $counts['updated'], $counts['unchanged'], $counts['merged'], $counts['skipped']
            ));
            $this->pdo->commit();
            return $plan;
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        } finally {
            $this->calendar->unlockImport();
        }
    }

    private function allowed(): bool
    {
        return $this->permissions->can($this->guard->currentUser()?->roles ?? [], 'calendar.import', Permissions::WRITE);
    }

    private static function badDecisions(array $plan): Response
    {
        return Response::json(['error' => 'invalid', 'fields' => ['decisions'], 'lines' => $plan['bad_decisions']], 422);
    }

    /** @return array<int, array{action: string, event_id?: int}>|null Schlüssel ist die Zeile, null bei falschem Aufbau */
    private static function decisions(mixed $value): ?array
    {
        if (!is_array($value) || !array_is_list($value)) {
            return null;
        }
        $out = [];
        foreach ($value as $d) {
            $line = is_array($d) ? ($d['line'] ?? null) : null;
            $action = is_array($d) ? ($d['action'] ?? null) : null;
            if (!is_int($line) || isset($out[$line]) || ($action !== 'new' && ($action !== 'merge' || !is_int($d['event_id'] ?? null)))) {
                return null;
            }
            $out[$line] = $action === 'new' ? ['action' => 'new'] : ['action' => 'merge', 'event_id' => $d['event_id']];
        }
        return $out;
    }
}
