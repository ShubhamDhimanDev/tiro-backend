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

#[Name('change-admin')]
#[Description('Create or update a record in the live admin panel, such as a product, price, promotion, page, FAQ, stock level or shift. Read the record first and send every field back, because an update validates the whole form.')]
#[IsReadOnly(false)]
#[IsDestructive]
#[IsOpenWorld(false)]
class ChangeAdminTool extends AdminTool
{
    public function handle(Request $request): Response
    {
        $arguments = $request->validate([
            'action' => ['required', 'string'],
            'params' => ['nullable', 'array'],
            'data' => ['nullable', 'array'],
        ]);

        try {
            $user = $this->staff($request);
            $route = $this->resolve($user, $arguments['action'], AdminActionKind::Change);

            return $this->write($user, $route, $arguments['params'] ?? [], $arguments['data'] ?? []);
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
            'action' => $schema->string()->description('A change-admin action name from list-admin-actions, for example "products.variants.update".')->required(),
            'params' => $schema->object()->description('URL parameters by name, for example {"tyreVariant": 40}.'),
            'data' => $schema->object()->description('The form fields, as shown by describe-admin-action.'),
        ];
    }
}
