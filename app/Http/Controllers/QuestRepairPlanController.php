<?php

namespace App\Http\Controllers;

use App\Http\Requests\ReviewQuestRepairPlanRequest;
use App\Models\QuestAuditBatch;
use App\Models\QuestRepairPlan;
use App\Models\QuestSafety\QuestSafetyIssue;
use App\Models\QuestSafety\QuestSafetyState;
use App\Services\QuestSafety\QuestSafetyService;
use App\Services\QuestSafety\RepairWorkflow;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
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
        $issue = QuestSafetyIssue::on($connection->getName())->find($plan->issue_id);
        $state = QuestSafetyState::row($connection)->first();
        $history = $plan->events()->orderByDesc('id')->get();

        $batch = QuestAuditBatch::query()->where('world', $plan->world)->where('kind', 'repair')->where('context->plan_id', $plan->id)->latest('created_at')->value('id');

        return Inertia::render('QuestSafety/Repair', ['batch' => $batch ? app(\App\Services\QuestSafety\AuditBatches::class)->progress($batch) : null, 'plan' => $plan, 'issue' => $issue?->payload, 'fresh' => $state !== null && ! $state->is_dirty && $state->source_hash === $plan->source_hash && $plan->config_hash === $safety->configHash(), 'history' => $history, 'changeSet' => $plan->change_set_id ? \App\Models\AiChangeSet::query()->find($plan->change_set_id)?->only(['id', 'status', 'revision']) : null]);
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
