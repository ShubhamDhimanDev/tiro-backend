<?php

namespace App\Mcp\Tools;

use App\Enums\AdminActionKind;
use App\Services\Mcp\AdminActionException;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('run-sensitive-admin-action')]
#[Description('Run a live admin action that is hard to undo or reaches a person: delete, refund, cancel, complete an order, move a booking, approve or reject a claim, switch a state on or off, or invite staff. Tell the person exactly what will happen and get their yes first.')]
#[IsReadOnly(false)]
#[IsDestructive]
#[IsOpenWorld]
class RunSensitiveAdminActionTool extends AdminTool
{
    public function handle(Request $request): Response
    {
        $arguments = $request->validate([
            'action' => ['required', 'string'],
            'params' => ['nullable', 'array'],
            'data' => ['nullable', 'array'],
            'reason' => ['required', 'string', 'max:500'],
            'idempotency_key' => ['nullable', 'uuid'],
        ]);

        try {
            $user = $this->staff($request);
            $route = $this->resolve($user, $arguments['action'], AdminActionKind::Sensitive);

            return $this->write(
                $user,
                $route,
                $arguments['params'] ?? [],
                $arguments['data'] ?? [],
                reason: $arguments['reason'],
                idempotencyKey: $arguments['idempotency_key'] ?? null,
            );
        } catch (AdminActionException $e) {
            return Response::error($e->getMessage());
        }
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'action' => $schema->string()->description('A run-sensitive-admin-action name from list-admin-actions, for example "orders.cancel".')->required(),
            'params' => $schema->object()->description('URL parameters by name, for example {"order": 12}.'),
            'data' => $schema->object()->description('The form fields, as shown by describe-admin-action.'),
            'reason' => $schema->string()->description('Why the person asked for this, in one sentence. Kept in the audit log.')->required(),
            'idempotency_key' => $schema->string()->description('A UUID, required for refunds. Reuse the same one when retrying the same refund, so money is never returned twice.'),
        ];
    }
}
