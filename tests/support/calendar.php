<?php
declare(strict_types=1);

use App\Api\AuthController;
use App\Api\CalendarController;
use App\Api\CalendarImportController;
use App\Auth\AuthGuard;
use App\Auth\Session;
use App\Auth\TestAuthProvider;
use App\Config;
use App\Http\Request;
use App\Http\Response;
use App\Http\Router;
use App\Rbac\Permissions;
use App\Repo\UserRepo;

require_once __DIR__ . '/db.php';

/** Stichtag der Tests: 01.03.2027. */
const CALENDAR_NOW = 1803902400;

/** Kalenderschnittstelle mit angemeldeten Testpersonen, für die Tests der Turnierplanung. */
final class CalendarTestEnv
{
    /** Aktuelle Zeit der Schnittstelle. */
    public int $now = CALENDAR_NOW;

    private array $sessions = [];

    public function __construct(public PDO $pdo)
    {
    }

    /** Anfrage als Testperson, die Anmeldung bleibt je Person bestehen. */
    public function send(string $person, string $method, string $uri, mixed $body = null): Response
    {
        [$router, $token] = $this->sessions[$person] ??= $this->login($person);
        parse_str((string) parse_url($uri, PHP_URL_QUERY), $query);
        return $router->dispatch(Request::fromParts($method, $uri, $query,
            ['Content-Type' => 'application/json', 'X-CSRF-Token' => $token], $body === null ? '' : json_encode($body)));
    }

    /** Datei hochladen; ohne $decisions fehlt das Feld. */
    public function import(string $csv, bool $dryRun, ?array $decisions = null, string $person = 'trainer-leitung'): Response
    {
        return $this->send($person, 'POST', '/api/calendar/import', ['content_base64' => base64_encode($csv), 'dry_run' => $dryRun]
            + ($decisions === null ? [] : ['decisions' => $decisions]));
    }

    private function login(string $person): array
    {
        $store = [];
        $clock = fn(): int => $this->now;
        $session = new Session($store, static function (): void {
        });
        $users = new UserRepo($this->pdo);
        $guard = new AuthGuard($session, $users, 3600, $clock);
        $router = new Router($guard, static function (string $line): void {
            fwrite(STDERR, $line . "\n");
        });
        (new AuthController($session, $users, $guard, new TestAuthProvider(TestAuthProvider::defaultPersonas()),
            new Config(['env' => 'development', 'test_auth' => true]), $clock))->routes($router);
        $permissions = Permissions::fromDb($this->pdo);
        (new CalendarImportController($this->pdo, $permissions, $guard))->routes($router);
        (new CalendarController($this->pdo, $permissions, $guard, $clock))->routes($router);
        $res = $router->dispatch(Request::fromParts('POST', '/api/auth/test-login', [], ['Content-Type' => 'application/json'], json_encode(['person' => $person])));
        if ($res->status !== 200) {
            throw new RuntimeException('Anmeldung fehlgeschlagen: ' . $person);
        }
        return [$router, $res->body['csrf']];
    }

    public function one(string $sql): mixed
    {
        return $this->pdo->query($sql)->fetchColumn();
    }

    /** Alles, was ein Import ändern könnte. */
    public function snapshot(): string
    {
        $out = [];
        foreach (['calendar_events', 'calendar_event_classes', 'calendar_event_sources', 'calendar_imports', 'calendar_nominations', 'audit_log'] as $t) {
            $out[$t] = $this->pdo->query("SELECT * FROM $t ORDER BY 1, 2")->fetchAll();
        }
        return json_encode($out, JSON_THROW_ON_ERROR);
    }

    /** Turnier aus der Liste, gesucht nach dem Anfang des Namens. */
    public function event(string $title, string $person = 'trainer-leitung'): ?array
    {
        foreach ($this->send($person, 'GET', '/api/calendar/events?year=2027')->body['events'] as $e) {
            if (str_starts_with($e['title'], $title)) {
                return $e;
            }
        }
        return null;
    }
}
