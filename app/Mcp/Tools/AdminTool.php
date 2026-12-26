<?php

namespace App\Mcp\Tools;

use App\Enums\AdminActionKind;
use App\Models\AuditLog;
use App\Models\User;
use App\Services\Mcp\AdminActionCatalogue;
use App\Services\Mcp\AdminActionDescriber;
use App\Services\Mcp\AdminActionException;
use App\Services\Mcp\AdminActionRunner;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Route;
use Illuminate\Support\Str;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;

/**
 * What every admin tool shares: who is asking, which action they mean, and
 * the audit trail of what Claude changed.
 */
abstract class AdminTool extends Tool
{
    public function __construct(
        protected readonly AdminActionCatalogue $catalogue,
        protected readonly AdminActionDescriber $describer,
        protected readonly AdminActionRunner $runner,
    ) {}

    protected function staff(Request $request): User
    {
        $user = $request->user('api');

        if (! $user instanceof User) {
            throw new AdminActionException('Not signed in. Reconnect the Tiro Admin connector in Claude.');
        }

        return $user;
    }

    /**
     * Resolve an action name to its route, refusing one that belongs to a
     * different tool: the tool a person approved must be the tool that runs.
     *
     * @throws AdminActionException
     */
    protected function resolve(User $user, string $action, ?AdminActionKind $expected = null): Route
    {
        $action = Str::after($action, 'admin.');
        $route = $this->catalogue->find($action);

        if ($route === null) {
            throw new AdminActionException("There is no admin action called \"{$action}\". Call list-admin-actions to see the names.");
        }

        if (! $this->catalogue->allows($user, $route)) {
            throw new AdminActionException('Your staff role does not allow this action.');
        }

        $kind = $this->catalogue->kind($action, $route);

        if ($expected !== null && $kind !== $expected) {
            throw new AdminActionException("\"{$action}\" must be run with the ".self::toolFor($kind).' tool.');
        }

        return $route;
    }

    /**
     * Run a write and record it. The panel's own audit entries do not cover
     * every module and cannot tell Claude's work from a person's, so each
     * successful write also gets a `claude.*` entry.
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $data
     * @param  array<string, UploadedFile|list<UploadedFile>>  $files
     *
     * @throws AdminActionException
     */
    protected function write(User $user, Route $route, array $params, array $data, array $files = [], ?string $reason = null, ?string $idempotencyKey = null): Response
    {
        $result = $this->runner->run($user, $route, $params, $data, $files, $idempotencyKey);

        $fileNames = collect($files)->flatten()->map(fn (UploadedFile $file): string => $file->getClientOriginalName())->all();

        AuditLog::create([
            'auditable_type' => User::class,
            'auditable_id' => $user->id,
            'action' => 'claude.'.Str::after((string) $route->getName(), 'admin.'),
            'actor_id' => $user->id,
            'before' => null,
            'after' => array_filter([
                'params' => $params,
                'data' => array_map(fn (mixed $value): mixed => is_string($value) ? Str::limit($value, 500) : $value, $data),
                'files' => $fileNames,
                'reason' => $reason,
            ]),
        ]);

        return Response::json([
            'saved' => true,
            'message' => $result['message'],
            ...($result['data'] === null ? [] : ['data' => $result['data']]),
        ]);
    }

    protected static function toolFor(AdminActionKind $kind): string
    {
        return match ($kind) {
            AdminActionKind::Read => 'read-admin',
            AdminActionKind::Change => 'change-admin',
            AdminActionKind::Sensitive => 'run-sensitive-admin-action',
            AdminActionKind::Upload => 'upload-to-admin',
        };
    }
}
