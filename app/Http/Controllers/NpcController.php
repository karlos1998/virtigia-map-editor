<?php

namespace App\Http\Controllers;

use App\Enums\NpcTag;
use App\Http\Requests\AddNpcToGroupRequest;
use App\Http\Requests\BulkUpdateNpcsRequest;
use App\Http\Requests\CreateNpcGroupRequest;
use App\Http\Requests\IndexNpcRequest;
use App\Http\Requests\StoreNpcLocationRequest;
use App\Http\Requests\StoreNpcRequest;
use App\Http\Requests\UpdateNpcLocationRequest;
use App\Http\Requests\UpdateNpcRequest;
use App\Http\Requests\UpdateNpcTagsRequest;
use App\Http\Resources\BaseNpcResource;
use App\Http\Resources\DialogResource;
use App\Http\Resources\NpcResource;
use App\Models\Npc;
use App\Models\NpcLocation;
use App\Services\NpcService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

class NpcController extends Controller
{
    public function __construct(private readonly NpcService $npcService) {}

    public function index(IndexNpcRequest $request): \Inertia\Response
    {
        return Inertia::render('Npc/Index', [
            'npcs' => $this->npcService->getAll(filters: $request->validated()),
            ...app(\App\Services\NpcFilterService::class)->options($request->validated()),
            'availableRanks' => \App\Enums\BaseNpcRank::toDropdownList(),
        ]);
    }

    public function bulkUpdate(BulkUpdateNpcsRequest $request): \Illuminate\Http\RedirectResponse
    {
        $updated = $this->npcService->bulkUpdate($request->validated());

        if (in_array($request->input('operation'), ['enable_aggression', 'disable_aggression'], true)) {
            return back()->with('success', "Zmieniono agresywność {$updated} bazowych mobów (wszystkie ich instancje).");
        }

        return back()->with('success', "Zaktualizowano {$updated} instancji NPC.");
    }

    public function show(Npc $npc): \Inertia\Response
    {
        return Inertia::render('Npc/Show', [
            'availableTags' => NpcTag::toDropdownList(),
            'baseNpc' => BaseNpcResource::make($npc->base),
            'npc' => NpcResource::make($npc->load(['locations.map', 'dialog', 'tags'])),
        ]);
    }

    public function store(StoreNpcRequest $request): void
    {
        $this->npcService->store($request->validated());
    }

    public function destroyLocation(Npc $npc, NpcLocation $npcLocation): void
    {
        $this->npcService->destroyLocation($npc, $npcLocation);
    }

    public function update(Npc $npc, UpdateNpcRequest $request): void
    {
        $this->npcService->update($npc, $request->validated());
    }

    public function updateTags(Npc $npc, UpdateNpcTagsRequest $request): \Illuminate\Http\RedirectResponse
    {
        $this->npcService->updateTags($npc, $request->tags());

        return back()->with('success', 'Zapisano tagi NPC.');
    }

    public function createAndAssignDialog(Npc $npc): JsonResponse
    {
        $dialog = $this->npcService->createAndAssignDialog($npc);

        return response()->json([
            'dialog' => DialogResource::make($dialog),
        ]);
    }

    /**
     * @throws ValidationException
     */
    public function updateLocation(Npc $npc, NpcLocation $npcLocation, UpdateNpcLocationRequest $request): void
    {
        $this->npcService->updateLocation($npc, $npcLocation, $request->validated());
    }

    public function detachGroup(Npc $npc): void
    {
        $this->npcService->detachGroup($npc);
    }

    public function addToGroup(AddNpcToGroupRequest $request): void
    {
        $validated = $request->validated();

        $sourceNpc = Npc::findOrFail($validated['source_npc_id']);
        $targetNpc = Npc::findOrFail($validated['target_npc_id']);

        $this->npcService->addToGroup($sourceNpc, $targetNpc);
    }

    public function createGroup(CreateNpcGroupRequest $request): void
    {
        $validated = $request->validated();

        $npcs = Npc::whereIn('id', $validated['npc_ids'])->get();

        $this->npcService->createGroup($npcs);
    }

    public function searchHero(Request $request)
    {
        return response()->json($this->npcService->searchHero((string) $request->input('query')));
    }

    public function storeLocation(Npc $npc, StoreNpcLocationRequest $request): void
    {

        $this->npcService->storeLocation($npc, $request->validated());
    }

    public function toggleEnabled(Npc $npc): void
    {
        $npc->enabled = ! $npc->enabled;
        $npc->save();
    }
}
