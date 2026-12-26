<?php

namespace App\Services\Mcp;

use App\Enums\AdminActionKind;
use App\Models\User;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use Illuminate\Support\Str;

/**
 * Every admin-panel route the Claude connector can use, read from the live
 * route table. A new admin screen therefore becomes available without any
 * change here, with the permission it already declares.
 */
class AdminActionCatalogue
{
    /**
     * Upload actions, and the file field each one validates.
     *
     * @var array<string, string>
     */
    public const UPLOAD_FIELDS = [
        'media.store' => 'files',
        'products.import.store' => 'file',
        'locations.suburbs.import.store' => 'file',
        'vehicles.import.store' => 'file',
    ];

    /**
     * Create/update actions that contact a person or grant panel access.
     *
     * @var list<string>
     */
    private const SENSITIVE_WRITES = [
        'users.store',
        'bookings.technicians.login.store',
        'orders.status.update',
    ];

    /**
     * Not useful to Claude: the spreadsheet download is a binary stream, and
     * the import "index" pages are empty upload forms.
     *
     * @var list<string>
     */
    private const EXCLUDED = [
        'products.export.download',
        'products.import.index',
        'locations.suburbs.import.index',
        'vehicles.import.index',
    ];

    public function __construct(private readonly Router $router) {}

    /**
     * The actions this staff member's role allows, keyed by action name.
     *
     * @return array<string, Route>
     */
    public function forUser(User $user): array
    {
        return array_filter($this->all(), fn (Route $route): bool => $this->allows($user, $route));
    }

    public function find(string $action): ?Route
    {
        return $this->all()[$action] ?? null;
    }

    public function kind(string $action, Route $route): AdminActionKind
    {
        if (in_array('GET', $route->methods(), true)) {
            return AdminActionKind::Read;
        }

        if (array_key_exists($action, self::UPLOAD_FIELDS)) {
            return AdminActionKind::Upload;
        }

        // Anything that is not a plain create or update (delete, cancel,
        // refund, approve, move...) is sensitive unless proven otherwise.
        $isPlainWrite = Str::endsWith($action, ['.store', '.update']);

        return $isPlainWrite && ! in_array($action, self::SENSITIVE_WRITES, true)
            ? AdminActionKind::Change
            : AdminActionKind::Sensitive;
    }

    public function allows(User $user, Route $route): bool
    {
        foreach ($route->gatherMiddleware() as $middleware) {
            if (is_string($middleware) && str_starts_with($middleware, 'permission:')) {
                $permissions = explode('|', Str::before(Str::after($middleware, 'permission:'), ','));

                if (! $user->canAny($permissions)) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * @return array<string, Route>
     */
    private function all(): array
    {
        $actions = [];

        foreach ($this->router->getRoutes()->getRoutesByName() as $name => $route) {
            if ($name !== 'dashboard' && ! str_starts_with($name, 'admin.')) {
                continue;
            }

            $action = Str::after($name, 'admin.');

            if (! in_array($action, self::EXCLUDED, true)) {
                $actions[$action] = $route;
            }
        }

        ksort($actions);

        return $actions;
    }
}
