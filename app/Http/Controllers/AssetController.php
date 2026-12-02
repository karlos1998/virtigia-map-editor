<?php

namespace App\Http\Controllers;

use App\Facades\AssetUrl;
use App\Http\Requests\SaveOutfitAssetRequest;
use App\Models\BaseNpc;
use App\Rules\AssetPath;
use App\Services\AssetService;
use App\Services\OutfitAssetService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AssetController extends Controller
{
    public function __construct(private readonly AssetService $assetService) {}

    public function searchNpcs(Request $request)
    {

        /**
         * Todo: Do refaktoryzacji...
         */
        $validatedData = $request->validate([
            'path' => ['required', 'string', function ($attribute, $value, $fail) {
                if (! str_starts_with($value, 'img/npc')) {
                    $fail('The path must start with "img/npc".');
                }
            }],
        ]);

        $onlyUnused = $request->boolean('only_unused');

        $items = $this->assetService->search($validatedData['path']);

        if ($onlyUnused) {

            $filePaths = collect($items)->where('type', 'file')->map(fn ($item) => str_replace('img/npc/', '', $item['path']))->toArray();

            $existingPaths = BaseNpc::whereIn('src', $filePaths)->pluck('src')->toArray();

            $filteredItems = collect($items)->filter(function ($item) use ($existingPaths) {
                if ($item['type'] === 'dir') {
                    return true;
                }

                return ! in_array(str_replace('img/npc/', '', $item['path']), $existingPaths);
            })->map(fn ($item) => [
                ...$item,
                'url' => $item['type'] === 'file' ? AssetUrl::fromPath($item['path']) : null,
            ]);

            return response()->json($filteredItems->values());
        }

        return response()->json(collect($items)->map(fn ($item) => [
            ...$item,
            'url' => $item['type'] === 'file' ? AssetUrl::fromPath($item['path']) : null,
        ]));
    }

    public function searchOutfits(Request $request)
    {
        $validatedData = $request->validate([
            'path' => ['required', 'string', new AssetPath, function ($attribute, $value, $fail) {
                $root = config('assets.dirs.outfits');
                if ($value !== $root && ! str_starts_with($value, $root.'/')) {
                    $fail('The path must start with "img/outfits".');
                }
            }],
        ]);

        $items = $this->assetService->search($validatedData['path']);

        return response()->json(collect($items)->map(fn ($item) => [
            ...$item,
            'url' => $item['type'] === 'file' ? AssetUrl::fromPath($item['path']) : null,
        ]));
    }

    public function outfitDirectories(SaveOutfitAssetRequest $request, OutfitAssetService $outfits): JsonResponse
    {
        return response()->json(['directories' => $outfits->directories($request->directory())]);
    }

    public function createOutfitDirectory(SaveOutfitAssetRequest $request, OutfitAssetService $outfits): JsonResponse
    {
        $directory = $outfits->createDirectory($request->user(), $request->directory(), $request->directoryName(), 'editor');

        return response()->json(['directory' => $directory], 201);
    }

    public function uploadOutfit(SaveOutfitAssetRequest $request, OutfitAssetService $outfits): JsonResponse
    {
        $src = $outfits->upload($request->user(), $request->directory(), $request->outfitFile(), 'editor');

        return response()->json(['src' => $src, 'url' => AssetUrl::outfit($src)], 201);
    }

    public function signUrl(Request $request)
    {
        $validatedData = $request->validate([
            'path' => ['required', 'string', function ($attribute, $value, $fail) {
                if (! str_starts_with($value, 'img/')) {
                    $fail('The path must start with "img/".');
                }
            }],
        ]);

        return response()->json([
            'url' => AssetUrl::fromPath($validatedData['path']),
        ]);
    }
}
