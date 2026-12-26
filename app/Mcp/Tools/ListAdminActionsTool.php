<?php

namespace App\Mcp\Tools;

use App\Services\Mcp\AdminActionException;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('list-admin-actions')]
#[Description('List every admin panel action the signed-in staff member may use, with the URL parameters it needs and the tool that runs it. Start here.')]
#[IsReadOnly]
#[IsOpenWorld(false)]
class ListAdminActionsTool extends AdminTool
{
    public function handle(Request $request): Response
    {
        try {
            $user = $this->staff($request);
        } catch (AdminActionException $e) {
            return Response::error($e->getMessage());
        }

        $search = strtolower(trim((string) $request->get('search', '')));
        $actions = [];

        foreach ($this->catalogue->forUser($user) as $name => $route) {
            if ($search !== '' && ! str_contains($name, $search)) {
                continue;
            }

            $actions[] = array_filter([
                'action' => $name,
                'tool' => self::toolFor($this->catalogue->kind($name, $route)),
                'params' => $route->parameterNames(),
            ]);
        }

        return Response::json([
            'signed_in_as' => $user->only(['name', 'email']),
            'roles' => $user->getRoleNames(),
            'actions' => $actions,
        ]);
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'search' => $schema->string()->description('Only actions whose name contains this, for example "orders" or "products.models".'),
        ];
    }
}
