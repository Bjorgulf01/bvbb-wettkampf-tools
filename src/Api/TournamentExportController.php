<?php
declare(strict_types=1);

namespace App\Api;

use App\Auth\AuthGuard;
use App\Domain\NetxpExport;
use App\Http\Request;
use App\Http\Response;
use App\Http\Router;
use App\Rbac\Permissions;
use PDO;

/**
 * Liste für netXP und Gastspielerliste (Plan 2c, Task 4; Entwurf 8.10). Jeder Export wird mit seinen Zeilen gespeichert.
 * Prüfreihenfolge: Turnier (404), fremde Felder (403), Werte (422), Recht (403), Status und Inhalt (409).
 * Im Protokoll stehen nur Art und Anzahl, nie Namen oder Beträge.
 */
final class TournamentExportController
{
    use TournamentRequests;

    /** @param (callable(): int)|null $clock Unixzeit, Standard time() */
    public function __construct(
        private PDO $pdo,
        private Permissions $permissions,
        private AuthGuard $guard,
        ?callable $clock = null,
    ) {
        $this->connect($clock);
    }

    public function routes(Router $router): void
    {
        $router->add('POST', '/api/tournaments/{id}/exports', $this->writing($this->export(...)));
    }

    private function export(Request $r, array $params): Response
    {
        [$t, $access] = $this->load($params);
        if ($t === null) {
            return self::notFound();
        }
        $body = self::object($r->json);
        if ($body === null) {
            return Response::json(['error' => 'invalid_body'], 422);
        }
        if (($denied = self::denied($body, ['kind'])) !== null) {
            return $denied;
        }
        $kind = $body['kind'];
        if (!in_array($kind, NetxpExport::KINDS, true)) {
            return self::invalid(['kind']);
        }
        if (!$access->mayExport()) {
            return Response::json(['error' => 'forbidden'], 403);
        }
        if (!$access->canExport($t['status'])) {
            return Response::json(['error' => 'wrong_status'], 409);
        }
        $participants = $this->exports->participants($t['id']);
        $rows = NetxpExport::rows($t, $participants, $kind);
        // Leer nur, wenn es schon einen Export gibt: Danach ist der Hinweis auf Änderungen wieder weg.
        if ($rows === [] && !$this->exports->exists($t['id'], $kind)) {
            return Response::json(['error' => 'empty'], 409);
        }
        if ($kind === 'netxp' && ($missing = self::withoutNumber($rows, $participants)) !== null) {
            return Response::json(['error' => 'member_no_missing'] + $missing, 409);
        }
        $user = $this->user();
        $this->exports->save($t['id'], $kind, $rows, $user?->id, gmdate('Y-m-d H:i:s', ($this->clock)()));
        $this->audit->log($user?->id, 'export', 'tournament', $t['id'], $kind . ', ' . count($rows) . ' rows');
        return Response::json(['filename' => NetxpExport::filename($t, $kind), 'csv' => NetxpExport::csv($rows)]);
    }

    /**
     * Vereine ohne Nummer und Athleten ohne Verein der Vereinsliste, null wenn nichts fehlt.
     * @return array{clubs: list<string>, athletes: list<string>}|null
     */
    private static function withoutNumber(array $rows, array $participants): ?array
    {
        $listed = array_column($participants, 'club_id', 'player_id');
        $clubs = $athletes = [];
        foreach ($rows as $r) {
            if ($r['member_no'] !== null) {
                continue;
            }
            if ($listed[$r['player_id']] !== null) {
                $clubs[] = (string) $r['club'];
            } else {
                $athletes[] = $r['name'];
            }
        }
        return $clubs === [] && $athletes === [] ? null : ['clubs' => array_values(array_unique($clubs)), 'athletes' => $athletes];
    }
}
