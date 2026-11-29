<?php
declare(strict_types=1);

namespace App\Api;

use App\Auth\AuthGuard;
use App\Domain\PlayerInput;
use App\Http\Request;
use App\Http\Response;
use App\Http\Router;
use App\Rbac\Permissions;
use App\Repo\AuditRepo;
use App\Repo\SettingsRepo;
use PDO;
use PDOException;
use Throwable;

/**
 * Sätze für den Eigenanteil und die Listen der Verwaltung (Plan 2a, Task 4).
 *  GET /api/settings/fees  {fees:{sibling_pct, cancel_pct, guest_pct}, cost_items:[…], accounts:[…]}  (Leserecht settings.fees)
 *  PUT /api/settings/fees  {fees?:{…}, cost_items?:[{id?, label?, active?}], accounts?:[…]}  (Schreibrecht settings.fees)
 *      Listeneinträge mit id ändern label oder active, ohne id werden sie angehängt. Nie löschen:
 *      Fehlende Einträge bleiben unverändert. Die Reihenfolge im Body ergibt die Position. Antwort wie GET.
 * Änderungen an den Sätzen gelten nur für neue Turniere: Turniere kopieren die Sätze beim Anlegen.
 */
final class SettingsController
{
    private const GROUP = 'settings.fees';
    /** Schlüssel im Body und die Art der Liste dazu. */
    private const LISTS = ['cost_items' => 'cost_item', 'accounts' => 'account'];
    private const ITEM_KEYS = ['id', 'label', 'active'];

    private SettingsRepo $settings;
    private AuditRepo $audit;

    public function __construct(
        private PDO $pdo,
        private Permissions $permissions,
        private AuthGuard $guard,
    ) {
        $this->settings = new SettingsRepo($pdo);
        $this->audit = new AuditRepo($pdo);
    }

    public function routes(Router $router): void
    {
        $router->add('GET', '/api/settings/fees', $this->show(...));
        $router->add('PUT', '/api/settings/fees', $this->save(...));
    }

    private function show(Request $r, array $params): Response
    {
        if (!$this->can(Permissions::READ)) {
            return Response::json(['error' => 'forbidden'], 403);
        }
        return Response::json($this->state());
    }

    private function save(Request $r, array $params): Response
    {
        if (!$this->can(Permissions::WRITE)) {
            return Response::json(['error' => 'forbidden'], 403);
        }
        $body = $r->json;
        if (!is_array($body) || $body === [] || array_is_list($body)) {
            return Response::json(['error' => 'invalid_body'], 422);
        }
        if (isset($body['fees']) && (!is_array($body['fees']) || ($body['fees'] !== [] && array_is_list($body['fees'])))) {
            return Response::json(['error' => 'invalid_body'], 422);
        }
        foreach (array_keys(self::LISTS) as $key) {
            if (!array_key_exists($key, $body)) {
                continue;
            }
            $items = $body[$key];
            if (!is_array($items) || !array_is_list($items)) {
                return Response::json(['error' => 'invalid_body'], 422);
            }
            foreach ($items as $item) {
                if (!is_array($item) || $item === [] || array_is_list($item)) {
                    return Response::json(['error' => 'invalid_body'], 422);
                }
            }
        }

        // Unbekannte Schlüssel: 403 für die ganze Anfrage.
        $denied = [];
        foreach (array_keys($body) as $k) {
            if ($k !== 'fees' && !isset(self::LISTS[$k])) {
                $denied[] = (string) $k;
            }
        }
        foreach (array_keys($body['fees'] ?? []) as $k) {
            if (!in_array($k, SettingsRepo::FEE_FIELDS, true)) {
                $denied[] = 'fees.' . $k;
            }
        }
        foreach (self::LISTS as $key => $kind) {
            foreach ($body[$key] ?? [] as $i => $item) {
                foreach (array_keys($item) as $k) {
                    if (!in_array($k, self::ITEM_KEYS, true)) {
                        $denied[] = $key . '.' . $i . '.' . $k;
                    }
                }
            }
        }
        if ($denied !== []) {
            return Response::json(['error' => 'forbidden', 'fields' => $denied], 403);
        }

        $invalid = [];
        $fees = [];
        foreach ($body['fees'] ?? [] as $f => $v) {
            $nullable = $f === 'guest_pct';
            if (($v === null && $nullable) || (is_int($v) && $v >= 0 && $v <= 1000)) {
                $fees[$f] = $v;
            } else {
                $invalid[] = 'fees.' . $f;
            }
        }
        $lists = [];
        $duplicates = [];
        foreach (self::LISTS as $key => $kind) {
            if (!array_key_exists($key, $body)) {
                continue;
            }
            [$items, $bad, $dup] = $this->validateList($key, $kind, $body[$key]);
            array_push($invalid, ...$bad);
            array_push($duplicates, ...$dup);
            $lists[$kind] = $items;
        }
        if ($invalid !== []) {
            return Response::json(['error' => 'invalid', 'fields' => $invalid], 422);
        }
        if ($duplicates !== []) {
            return Response::json(['error' => 'invalid', 'fields' => $duplicates, 'reason' => 'duplicate'], 422);
        }

        $user = $this->guard->currentUser();
        try {
            $this->transaction(function () use ($fees, $lists, $user): void {
                $parts = [];
                if (($changed = $this->settings->saveFees($fees)) !== []) {
                    $parts[] = 'fees: ' . implode(', ', $changed);
                }
                foreach ($lists as $kind => $items) {
                    if (($changed = $this->settings->saveList($kind, $items)) !== []) {
                        $parts[] = array_search($kind, self::LISTS, true) . ': ' . implode(', ', $changed);
                    }
                }
                if ($parts !== []) {
                    $this->audit->log($user?->id, 'settings_update', 'settings', 1, implode('; ', $parts));
                }
            });
        } catch (PDOException $e) {
            // Gleichzeitige Änderung mit demselben Label: der eindeutige Schlüssel der Datenbank entscheidet.
            if (($e->errorInfo[1] ?? null) === 1062) {
                return Response::json(['error' => 'invalid', 'fields' => array_keys(array_intersect(self::LISTS, array_keys($lists))), 'reason' => 'duplicate'], 422);
            }
            throw $e;
        }
        return Response::json($this->state());
    }

    /**
     * @param list<array<string, mixed>> $items
     * @return array{0: list<array<string, mixed>>, 1: list<string>, 2: list<string>} [Einträge, ungültige Pfade, doppelte Labels]
     */
    private function validateList(string $key, string $kind, array $items): array
    {
        $current = array_column($this->settings->list($kind, false), 'label', 'id');
        $valid = [];
        $invalid = [];
        foreach ($items as $i => $item) {
            $entry = [];
            $path = $key . '.' . $i . '.';
            if (array_key_exists('id', $item)) {
                if (is_int($item['id']) && isset($current[$item['id']])) {
                    $entry['id'] = $item['id'];
                } else {
                    $invalid[] = $path . 'id';
                }
            } elseif (!array_key_exists('label', $item)) {
                $invalid[] = $path . 'label'; // neuer Eintrag ohne Label
            }
            if (array_key_exists('label', $item)) {
                $label = is_string($item['label']) && mb_check_encoding($item['label'], 'UTF-8')
                    ? (string) preg_replace(PlayerInput::EDGE_SPACE, '', $item['label']) : null;
                if ($label === null || $label === '' || mb_strlen($label, 'UTF-8') > 100 || preg_match('/\p{Cc}/u', $label) === 1) {
                    $invalid[] = $path . 'label';
                } else {
                    $entry['label'] = $label;
                }
            }
            if (array_key_exists('active', $item)) {
                if (is_bool($item['active'])) {
                    $entry['active'] = $item['active'];
                } else {
                    $invalid[] = $path . 'active';
                }
            }
            $valid[] = $entry;
        }
        if ($invalid !== []) {
            return [$valid, $invalid, []];
        }

        // Labels nach dem Speichern: je Eintrag im Body der neue, sonst der gespeicherte Text.
        $final = [];
        foreach ($current as $id => $label) {
            $final['id' . $id] = $label;
        }
        foreach ($valid as $i => $entry) {
            $slot = isset($entry['id']) ? 'id' . $entry['id'] : 'new' . $i;
            if (isset($entry['label']) || !isset($final[$slot])) {
                $final[$slot] = $entry['label'] ?? $final[$slot];
            }
        }
        $count = array_count_values(array_map(static fn(string $l): string => mb_strtolower($l, 'UTF-8'), $final));
        $duplicates = [];
        foreach ($valid as $i => $entry) {
            $slot = isset($entry['id']) ? 'id' . $entry['id'] : 'new' . $i;
            if ($count[mb_strtolower($final[$slot], 'UTF-8')] > 1) {
                $duplicates[] = $key . '.' . $i . '.label';
            }
        }
        return [$valid, [], $duplicates];
    }

    /** @return array{fees: array, cost_items: list<array>, accounts: list<array>} */
    private function state(): array
    {
        return [
            'fees' => $this->settings->fees(),
            'cost_items' => $this->settings->list('cost_item', false),
            'accounts' => $this->settings->list('account', false),
        ];
    }

    private function can(string $mode): bool
    {
        return $this->permissions->can($this->guard->currentUser()?->roles ?? [], self::GROUP, $mode);
    }

    private function transaction(callable $fn): void
    {
        $this->pdo->beginTransaction();
        try {
            $fn();
            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }
}
