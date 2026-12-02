<?php

namespace App\Mcp\Tools\Virtigia;

use App\Services\OutfitAssetService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

#[Description('List direct child folders under img/outfits. Use the returned relative paths for the outfit.directory field when cloning an item with an attached outfit.')]
#[IsReadOnly]
class ListOutfitDirectoriesTool extends VirtigiaTool
{
    protected string $name = 'list_outfit_directories';

    public function __construct(private readonly OutfitAssetService $outfits) {}

    public function handle(Request $request): ResponseFactory
    {
        $validated = $request->validate(['directory' => ['nullable', 'string']]);
        $directory = $validated['directory'] ?? '';

        try {
            return Response::structured([
                'directory' => $directory,
                'directories' => $this->outfits->directories($directory),
            ]);
        } catch (ValidationException $exception) {
            return Response::structured(['ok' => false, 'errors' => $exception->errors()]);
        } catch (NotFoundHttpException $exception) {
            return Response::structured(['ok' => false, 'errors' => ['directory' => [$exception->getMessage()]]]);
        }
    }

    /** @return array<string, \Illuminate\JsonSchema\Types\Type> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'directory' => $schema->string()->description('Folder relative to img/outfits. Omit for the root.'),
        ];
    }
}
