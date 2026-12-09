<?php

namespace App\Http\Controllers;

use App\Http\Requests\ReviewQuestRepairPlanRequest;
use App\Models\QuestRepairPlan;
use App\Services\QuestSafety\QuestSafetyService;
use App\Services\QuestSafety\RepairWorkflow;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class QuestRepairPlanController extends Controller
{
    public function store(Request $request, int $issue, RepairWorkflow $workflow): RedirectResponse
    {
        $plan = $workflow->create($request->user(), $this->world($request), $issue);

        return to_route('quest-repairs.show', $plan);
    }

    public function show(Request $request, QuestRepairPlan $plan, RepairWorkflow $workflow, QuestSafetyService $safety): Response
    {
        $this->scope($request, $plan, $workflow);
        $connection = $safety->connection($plan->world);
        $issue = $connection->table('quest_safety_issues')->where('id', $plan->issue_id)->first();
        $state = $connection->table('quest_safety_state')->where('id', 1)->first();
        $history = DB::table('quest_repair_plan_events')->where('plan_id', $plan->id)->orderByDesc('id')->get()->map(fn ($event) => [...(array) $event, 'payload' => json_decode($event->payload, true, flags: JSON_THROW_ON_ERROR)]);

        $batch = DB::table('quest_audit_batches')->where('world', $plan->world)->where('kind', 'repair')->where('context->plan_id', $plan->id)->latest('created_at')->value('id');

        return Inertia::render('QuestSafety/Repair', ['batch' => $batch ? app(\App\Services\QuestSafety\AuditBatches::class)->progress($batch) : null, 'plan' => $plan, 'issue' => $issue === null ? null : json_decode($issue->payload, true, flags: JSON_THROW_ON_ERROR), 'fresh' => $state !== null && ! $state->is_dirty && $state->source_hash === $plan->source_hash && $plan->config_hash === $safety->configHash(), 'history' => $history, 'changeSet' => $plan->change_set_id ? \App\Models\AiChangeSet::query()->find($plan->change_set_id)?->only(['id', 'status', 'revision']) : null]);
    }

    public function simulate(ReviewQuestRepairPlanRequest $request, QuestRepairPlan $plan, RepairWorkflow $workflow): RedirectResponse
    {
        $this->scope($request, $plan, $workflow);
        $workflow->requestSimulation($request->user(), $plan, $request->integer('revision'), $request->validated('selected', []));

        return back();
    }

    public function approve(ReviewQuestRepairPlanRequest $request, QuestRepairPlan $plan, RepairWorkflow $workflow): RedirectResponse
    {
        $this->scope($request, $plan, $workflow);
        $workflow->approve($request->user(), $plan, $request->integer('revision'), $request->boolean('accept_uncertainty'), $request->validated('note'));

        return back();
    }

    public function apply(ReviewQuestRepairPlanRequest $request, QuestRepairPlan $plan, RepairWorkflow $workflow): RedirectResponse
    {
        $this->scope($request, $plan, $workflow);
        $workflow->apply($request->user(), $plan, $request->integer('revision'));

        return back()->with('success', 'Zastosowano zatwierdzony szkic. Zlecono audyt świata; zgłoszenie pozostanie widoczne do weryfikacji.');
    }

    public function revoke(ReviewQuestRepairPlanRequest $request, QuestRepairPlan $plan, RepairWorkflow $workflow): RedirectResponse
    {
        $this->scope($request, $plan, $workflow);
        $workflow->revoke($request->user(), $plan, $request->integer('revision'));

        return back();
    }

    private function scope(Request $request, QuestRepairPlan $plan, RepairWorkflow $workflow): void
    {
        abort_unless($plan->world === $this->world($request), 404);
        $workflow->authorize($request->user(), $plan);
    }

    private function world(Request $request): string
    {
        $world = $request->attributes->get('world_template')?->slug;
        abort_if($world === null, 404);

        return $world;
    }
}
