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
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('read-admin')]
#[Description('Read any admin panel screen: lists, one record, reports, the dispatch board or the audit log. Changes nothing.')]
#[IsReadOnly]
#[IsOpenWorld(false)]
class ReadAdminTool extends AdminTool
{
    /**
     * Largest answer returned in one call, in bytes of JSON.
     */
    private const MAX_BYTES = 60_000;

    public function handle(Request $request): Response
    {
        $arguments = $request->validate([
            'action' => ['required', 'string'],
            'params' => ['nullable', 'array'],
            'query' => ['nullable', 'array'],
            'pick' => ['nullable', 'string'],
            'offset' => ['nullable', 'integer', 'min:0'],
            'limit' => ['nullable', 'integer', 'min:1'],
        ]);

        try {
            $user = $this->staff($request);
            $route = $this->resolve($user, $arguments['action'], AdminActionKind::Read);
            $data = $this->runner->run($user, $route, $arguments['params'] ?? [], $arguments['query'] ?? [])['data'];
        } catch (AdminActionException $e) {
            return Response::error($e->getMessage());
        }

        $pick = $arguments['pick'] ?? null;

        if ($pick !== null) {
            $data = data_get($data, $pick);

            if ($data === null) {
                return Response::error("There is nothing at \"{$pick}\" in this answer. Read it without \"pick\" to see its parts.");
            }
        }

        $total = null;

        if (is_array($data) && array_is_list($data) && (isset($arguments['offset']) || isset($arguments['limit']))) {
            $total = count($data);
            $data = array_slice($data, $arguments['offset'] ?? 0, $arguments['limit'] ?? null);
        }

        if (strlen((string) json_encode($data)) > self::MAX_BYTES) {
            return Response::json([
                'too_large' => true,
                'parts' => is_array($data) ? $this->outline($data) : null,
                'note' => 'Nothing is missing from the panel, this answer is just too big. Narrow it with "query" filters, or read one part with "pick" (a dot path such as "orders.data"), adding "offset" and "limit" for a long list.',
            ]);
        }

        return Response::json($total === null ? $data : ['total' => $total, 'items' => $data]);
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'action' => $schema->string()->description('A read-admin action name from list-admin-actions, for example "orders.index".')->required(),
            'params' => $schema->object()->description('URL parameters by name, for example {"order": 12}.'),
            'query' => $schema->object()->description('Filters and paging, for example {"search": "Smith", "page": 2}.'),
            'pick' => $schema->string()->description('Return only this dot path of the answer, for example "orders.data".'),
            'offset' => $schema->integer()->description('Skip this many items when the picked part is a list.'),
            'limit' => $schema->integer()->description('Return at most this many items when the picked part is a list.'),
        ];
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @return array<array-key, mixed>
     */
    private function outline(array $data): array
    {
        if (array_is_list($data)) {
            return ['items' => count($data), 'bytes' => strlen((string) json_encode($data))];
        }

        return array_map(fn (mixed $part): array => array_filter([
            'items' => is_array($part) && array_is_list($part) ? count($part) : null,
            'keys' => is_array($part) && ! array_is_list($part) ? array_slice(array_keys($part), 0, 30) : null,
            'bytes' => strlen((string) json_encode($part)),
        ], fn (mixed $value): bool => $value !== null), $data);
    }
}
