<?php

namespace App\Mcp\Tools;

use App\Enums\AdminActionKind;
use App\Services\Mcp\AdminActionException;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Str;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('describe-admin-action')]
#[Description('Show what one admin action does and the fields it accepts, with their rules and allowed values. Call it before the first write of each kind.')]
#[IsReadOnly]
#[IsOpenWorld(false)]
class DescribeAdminActionTool extends AdminTool
{
    public function handle(Request $request): Response
    {
        $arguments = $request->validate(['action' => ['required', 'string']]);

        try {
            $route = $this->resolve($this->staff($request), $arguments['action']);
        } catch (AdminActionException $e) {
            return Response::error($e->getMessage());
        }

        $action = Str::after((string) $route->getName(), 'admin.');
        $kind = $this->catalogue->kind($action, $route);
        $fields = $this->describer->fields($route);

        return Response::json([
            'action' => $action,
            'tool' => self::toolFor($kind),
            'params' => $route->parameterNames(),
            'summary' => $this->describer->summary($route),
            'needs_idempotency_key' => in_array('idempotency', $route->gatherMiddleware(), true),
            'fields' => $fields,
            'note' => match (true) {
                $fields !== null => 'Rules are Laravel validation rules. Cross-field checks may add more errors when you run it.',
                $kind === AdminActionKind::Read => 'Filters are sent in "query". The answer\'s "filters" lists the ones this screen supports; long lists also take "page".',
                default => 'This action takes no fields, only its params.',
            },
        ]);
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'action' => $schema->string()->description('Action name from list-admin-actions.')->required(),
        ];
    }
}
