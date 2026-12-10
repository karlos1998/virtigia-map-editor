<?php

namespace App\Http\Controllers;

use App\Http\Requests\SyncQuestSeasonalEventsRequest;
use App\Http\Resources\QuestResource;
use App\Http\Resources\QuestSearchResource;
use App\Models\Quest;
use App\Services\QuestService;
use App\Services\SeasonalEventService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;

class QuestController extends Controller
{
    public function __construct(
        private readonly QuestService $questService,
    ) {}

    /**
     * Display a listing of the quests.
     */
    public function index(\App\Services\DialogIntegrityService $integrity)
    {
        return Inertia::render('Quest/Index', [
            'quests' => $this->questService->findAll(),
            'integritySummary' => $integrity->summary((new Quest)->getConnection(), true),
            'safetySummary' => app(\App\Services\QuestSafety\QuestSafetyService::class)->summary((new Quest)->getConnection()),
        ]);
    }

    /**
     * Store a newly created quest in storage.
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
        ]);

        $quest = Quest::create($validated);

        return to_route('quests.show', $quest->id);
    }

    /**
     * Display the specified quest.
     */
    public function show(Quest $quest, SeasonalEventService $seasonalEventService, \App\Services\DialogIntegrityService $integrity)
    {
        $quest->load(['seasonalEvents', 'steps', 'steps.autoProgress.mobs.baseNpc', 'steps.autoProgress.mobs.mobSpecies', 'steps.guideView']);

        return Inertia::render('Quest/Show', [
            'quest' => QuestResource::make($quest),
            'integrity' => fn (): array => $integrity->inspect($quest->getConnection(), questId: $quest->id),
            'safetyBadge' => fn (): array => app(\App\Services\QuestSafety\QuestSafetyService::class)->questBadge($quest->getConnection(), $quest->id),
            // Reports carry maps, traces and audit progress; the tab requests them with a partial reload.
            'safety' => Inertia::lazy(fn (): array => app(\App\Services\QuestSafety\QuestSafetyService::class)->inspect($quest->getConnection(), questId: $quest->id)),
            'seasonalEvents' => $seasonalEventService->getAllForList(),
        ]);
    }

    public function syncSeasonalEvents(Quest $quest, SyncQuestSeasonalEventsRequest $request): RedirectResponse
    {
        $this->questService->syncSeasonalEvents($quest, $request->validated('seasonal_event_ids'));

        return to_route('quests.show', $quest->id);
    }

    /**
     * Update the specified quest in storage.
     */
    public function update(Request $request, Quest $quest)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
        ]);

        $quest->update($validated);

        return to_route('quests.show', $quest->id);
    }

    /**
     * Remove the specified quest from storage.
     */
    public function destroy(Quest $quest)
    {
        // Check if the quest can be deleted
        if (! $quest->getDialogs()->isEmpty()) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'message' => 'Nie można usunąć questa, ponieważ jest używany w dialogach.',
            ]);
        }

        $quest->delete();

        return to_route('quests.index');
    }

    /**
     * Search for quests by name.
     */
    public function search(Request $request)
    {
        $query = $request->get('query', '');

        $quests = Quest::query()
            ->where('name', 'like', "%{$query}%")
            ->select(['id', 'name'])
            ->when($request->boolean('with_steps'), function ($questQuery): void {
                $questQuery->with(['steps:id,quest_id,name']);
            })
            ->get();

        return response()->json(QuestSearchResource::collection($quests));
    }

    /**
     * Get steps for a specific quest.
     */
    public function getSteps(Quest $quest)
    {
        return response()->json([
            'steps' => $quest->steps()->get(),
        ]);
    }
}
