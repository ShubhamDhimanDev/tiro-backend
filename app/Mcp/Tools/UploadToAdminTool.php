<?php

namespace App\Mcp\Tools;

use App\Enums\AdminActionKind;
use App\Services\Mcp\AdminActionCatalogue;
use App\Services\Mcp\AdminActionException;
use App\Services\Media\RemoteImageFetcher;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Http\UploadedFile;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Str;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Throwable;

#[Name('upload-to-admin')]
#[Description('Upload images to the live media library, or run a bulk import (products, suburbs, vehicle fitments) from a CSV or JSON file. For an import, send data {"dry_run": true} first, show the person the result, and only then run it for real.')]
#[IsReadOnly(false)]
#[IsDestructive]
#[IsOpenWorld]
class UploadToAdminTool extends AdminTool
{
    public function handle(Request $request, RemoteImageFetcher $images): Response
    {
        $arguments = $request->validate([
            'action' => ['required', 'string'],
            'data' => ['nullable', 'array'],
            'files' => ['required', 'array', 'min:1', 'max:20'],
            'files.*.name' => ['required', 'string', 'max:255'],
            'files.*.text' => ['nullable', 'string'],
            'files.*.base64' => ['nullable', 'string'],
            'files.*.image_url' => ['nullable', 'string', 'max:2048'],
        ]);

        $paths = [];

        try {
            $user = $this->staff($request);
            $route = $this->resolve($user, $arguments['action'], AdminActionKind::Upload);
            $field = AdminActionCatalogue::UPLOAD_FIELDS[Str::after((string) $route->getName(), 'admin.')];

            if ($field === 'file' && count($arguments['files']) > 1) {
                throw new AdminActionException('An import takes one file at a time.');
            }

            $uploads = [];

            foreach ($arguments['files'] as $file) {
                $paths[] = $path = (string) tempnam(sys_get_temp_dir(), 'mcp-upload-');
                file_put_contents($path, $this->contents($file, $images));

                // "test" only skips the is_uploaded_file() check, which a file
                // that did not arrive as multipart form data can never pass.
                $uploads[] = new UploadedFile($path, basename($file['name']), test: true);
            }

            return $this->write($user, $route, [], $arguments['data'] ?? [], [
                $field => $field === 'files' ? $uploads : $uploads[0],
            ]);
        } catch (AdminActionException $e) {
            return Response::error($e->getMessage());
        } finally {
            foreach ($paths as $path) {
                @unlink($path);
            }
        }
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'action' => $schema->string()->description('An upload-to-admin action name from list-admin-actions, for example "media.store".')->required(),
            'files' => $schema->array()->items($schema->object([
                'name' => $schema->string()->description('File name with its extension, for example "hero.jpg" or "suburbs.csv".')->required(),
                'image_url' => $schema->string()->description('Public address of an image to download. Images only.'),
                'text' => $schema->string()->description('The file\'s contents, for CSV or JSON.'),
                'base64' => $schema->string()->description('The file\'s contents in base64, for a small binary file.'),
            ]))->description('Give each file a name and exactly one of image_url, text or base64.')->required(),
            'data' => $schema->object()->description('Other form fields, for example {"dry_run": true} for an import.'),
        ];
    }

    /**
     * @param  array{name: string, text?: string|null, base64?: string|null, image_url?: string|null}  $file
     *
     * @throws AdminActionException
     */
    private function contents(array $file, RemoteImageFetcher $images): string
    {
        $sources = array_filter([$file['text'] ?? null, $file['base64'] ?? null, $file['image_url'] ?? null], is_string(...));

        if (count($sources) !== 1) {
            throw new AdminActionException("Give \"{$file['name']}\" exactly one of image_url, text or base64.");
        }

        if (isset($file['image_url'])) {
            try {
                return $images->fetch($file['image_url']);
            } catch (Throwable $e) {
                throw new AdminActionException("Could not download \"{$file['name']}\": {$e->getMessage()}", previous: $e);
            }
        }

        if (isset($file['base64'])) {
            $decoded = base64_decode($file['base64'], true);

            return $decoded !== false ? $decoded : throw new AdminActionException("The base64 for \"{$file['name']}\" is not valid.");
        }

        return $file['text'] ?? '';
    }
}
