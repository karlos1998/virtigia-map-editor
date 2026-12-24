<?php

namespace App\Http\Controllers;

use App\Enums\BaseNpcCategory;
use App\Enums\BaseNpcRank;
use App\Enums\Profession;
use App\Http\Requests\AttachBaseNpcLootRequest;
use App\Http\Requests\StoreBaseNpcRequest;
use App\Http\Requests\StoreSimpleBaseNpcRequest;
use App\Http\Requests\SyncBaseNpcMobSpeciesRequest;
use App\Http\Requests\SyncBaseNpcSeasonalEventsRequest;
use App\Http\Requests\UpdateBaseNpcImageRequest;
use App\Http\Requests\UpdateBaseNpcLootRequest;
use App\Http\Requests\UpdateBaseNpcRequest;
use App\Http\Resources\ActivityLogResource;
use App\Http\Resources\BaseNpcResource;
use App\Models\BaseNpc;
use App\Services\BaseNpcService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response;
use Spatie\Activitylog\Models\Activity;

class BaseNpcController extends Controller
{
    public function __construct(private readonly BaseNpcService $baseNpcService) {}

    /**
     * Display a listing of the resource.
     */
    public function index(\App\Http\Requests\IndexNpcRequest $request)
    {
        return Inertia::render('BaseNpc/Index', [
            'baseNpcs' => $this->baseNpcService->getAll($request->validated()),
            ...app(\App\Services\NpcFilterService::class)->options($request->validated()),
            'availableRanks' => BaseNpcRank::toDropdownList(),
        ]);
    }

    public function indexJson()
    {
        return response()->json(
            $this->baseNpcService->getAll()->jsonSerialize(),
        );
    }

    /**
     * Show the form for creating a new resource with advanced options.
     */
    public function createAdvanced()
    {
        return Inertia::render('BaseNpc/Create', [
            'availableRanks' => BaseNpcRank::toDropdownList(),
        ]);
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create()
    {
        return Inertia::render('BaseNpc/SimpleCreate', [
            'availableRanks' => BaseNpcRank::toDropdownList(),
            'availableCategories' => BaseNpcCategory::toDropdownList(),
        ]);
    }

    public function createForumGenerator(): Response
    {
        return Inertia::render('BaseNpc/ForumGenerator', [
            'availableRanks' => BaseNpcRank::toDropdownList(),
        ]);
    }

    /**
     * Store a newly created resource in storage using the advanced form.
     */
    public function store(StoreBaseNpcRequest $request)
    {
        $model = $this->baseNpcService->store($request->validated());

        return to_route('base-npcs.show', $model->id);
    }

    /**
     * Store a newly created resource in storage with image upload.
     */
    public function storeSimple(StoreSimpleBaseNpcRequest $request)
    {
        $baseNpc = $this->baseNpcService->storeSimple($request->validated());

        return to_route('base-npcs.show', $baseNpc->id);
    }

    /**
     * Display the specified resource.
     *
     * @throws \Exception
     */
    public function show(BaseNpc $baseNpc)
    {
        // Get activity logs for this base NPC
        $logs = Activity::where('subject_type', BaseNpc::class)
            ->where('subject_id', $baseNpc->id)
            ->orWhere(function ($query) use ($baseNpc) {
                // Also get logs for loot changes related to this NPC
                $query->where('description', 'like', '%loot%')
                    ->where('properties->attributes->base_npc_id', $baseNpc->id);
            })
            ->orderBy('created_at', 'desc')
            ->get();

        return Inertia::render('BaseNpc/Show', [
            'baseNpc' => BaseNpcResource::make($baseNpc->load(['loots', 'specialAttacks.effects', 'specialAttacks.damages', 'mobSpecies', 'seasonalEvents'])->loadCount(['locations as dialog_instances_count' => fn ($query) => $query->whereNotNull('dialog_id')])),
            'locations' => $this->baseNpcService->getLocations($baseNpc),
            'logs' => ActivityLogResource::collection($logs),
            'similarBaseNpcs' => Inertia::lazy(fn () => $this->baseNpcService->findSimilarBaseNpcs($baseNpc)),

            'availableRanks' => BaseNpcRank::toDropdownList(),
            'availableCategories' => BaseNpcCategory::toDropdownList(),
            'availableProfessions' => Profession::toDropdownList(),
        ]);
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit(BaseNpc $baseNpc)
    {
        //
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(UpdateBaseNpcRequest $request, BaseNpc $baseNpc)
    {
        $this->baseNpcService->update($baseNpc, $request->validated());
    }

    public function updateDrawOffset(Request $request, BaseNpc $baseNpc): void
    {
        $validated = $request->validate([
            'draw_offset_x' => ['required', 'integer', 'min:-256', 'max:256'],
            'draw_offset_y' => ['required', 'integer', 'min:-256', 'max:256'],
        ]);

        $this->baseNpcService->update($baseNpc, $validated);
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(BaseNpc $baseNpc)
    {
        $this->baseNpcService->destroy($baseNpc);

        return to_route('base-npcs.index');
    }

    public function search(Request $request)
    {
        return response()->json($this->baseNpcService->search((string) $request->input('query')));
    }

    public function searchHero(Request $request)
    {
        return response()->json($this->baseNpcService->searchHero((string) $request->input('query')));
    }

    public function attachLoot(BaseNpc $baseNpc, AttachBaseNpcLootRequest $request): RedirectResponse
    {
        $this->baseNpcService->attachLoot($baseNpc, $request->get('baseItemId'));

        return back();
    }

    public function updateLoot(BaseNpc $baseNpc, int $loot, UpdateBaseNpcLootRequest $request): RedirectResponse
    {
        $this->baseNpcService->updateLootLevelGapRule($baseNpc, $loot, $request->shouldDestroyOnLevelGap());

        return back();
    }

    public function detachLoot(BaseNpc $baseNpc, int $loot)
    {
        $this->baseNpcService->detachLoot($baseNpc, $loot);
    }

    public function attachLootsFromBaseNpc(BaseNpc $baseNpc, Request $request): RedirectResponse
    {
        $this->baseNpcService->attachLootsFromBaseNpc($baseNpc, $request->get('sourceBaseNpcId'));

        return back();
    }

    public function updateImage(BaseNpc $baseNpc, UpdateBaseNpcImageRequest $request)
    {
        $this->baseNpcService->updateImageFromBase64($baseNpc, $request->string('image'), $request->string('name'), 'img/npc');
    }

    public function toggleGuaranteed(BaseNpc $baseNpc, Request $request)
    {
        $guaranteed = $request->boolean('guaranteed');
        $this->baseNpcService->setGuaranteedLoot($baseNpc, $guaranteed);
    }

    // metoda dosc tymczasowa...
    public function forumGenerator()
    {
        $npcs = BaseNpc::with('loots', 'locations.locations.map')->where('rank', request()->enum('rank', BaseNpcRank::class))->orderBy('lvl', 'asc')->get();
        $format = request()->string('format')->toString();

        if (! in_array($format, ['bbcode', 'markdown'], true)) {
            $format = 'bbcode';
        }

        return view('npcs-forum-generator', [
            'format' => $format,
            'npcs' => $npcs,
        ]);
    }

    /**
     * Find similar base NPCs with the exact same name
     */
    public function findSimilarBaseNpcs(BaseNpc $baseNpc)
    {
        return response()->json([
            'similarBaseNpcs' => $this->baseNpcService->findSimilarBaseNpcs($baseNpc),
        ]);
    }

    /**
     * Transfer NPCs from one base NPC to another
     */
    public function transferNpcs(BaseNpc $sourceBaseNpc, Request $request)
    {
        $targetBaseNpc = BaseNpc::findOrFail($request->get('targetBaseNpcId'));
        $this->baseNpcService->transferNpcs($sourceBaseNpc, $targetBaseNpc);
    }

    /**
     * Convert a BaseNpc to a layer (type 4)
     */
    public function convertToLayer(BaseNpc $baseNpc)
    {
        $this->baseNpcService->update($baseNpc, ['type' => 4]);

        return back();
    }

    /**
     * How a layer is drawn relative to characters
     */
    public function updateLayerDepth(Request $request, BaseNpc $baseNpc)
    {
        $validated = $request->validate([
            'layer_depth' => ['required', 'string', 'in:Y_SORT,ABOVE,BELOW'],
        ]);

        $this->baseNpcService->update($baseNpc, $validated);

        return back();
    }

    /**
     * Revert a BaseNpc from a layer to a regular NPC (type 0)
     */
    public function revertFromLayer(BaseNpc $baseNpc)
    {
        $this->baseNpcService->update($baseNpc, ['type' => 0]);

        return back();
    }

    public function attachSpecialAttack(BaseNpc $baseNpc, Request $request)
    {
        $this->baseNpcService->attachSpecialAttack($baseNpc, $request->get('specialAttackId'));
    }

    public function detachSpecialAttack(BaseNpc $baseNpc, int $specialAttackId)
    {
        $this->baseNpcService->detachSpecialAttack($baseNpc, $specialAttackId);
    }

    public function listSpecialAttacks(BaseNpc $baseNpc)
    {
        return response()->json([
            'specialAttacks' => $baseNpc->specialAttacks()->with(['effects', 'damages'])->get(),
        ]);
    }

    public function syncMobSpecies(BaseNpc $baseNpc, SyncBaseNpcMobSpeciesRequest $request)
    {
        $this->baseNpcService->syncMobSpecies($baseNpc, $request->validated('mob_species_ids', []));
    }

    public function syncSeasonalEvents(BaseNpc $baseNpc, SyncBaseNpcSeasonalEventsRequest $request)
    {
        $this->baseNpcService->syncSeasonalEvents($baseNpc, $request->validated('seasonal_event_ids', []));
    }
}
