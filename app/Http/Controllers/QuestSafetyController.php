<?php

namespace App\Http\Controllers;

use App\Http\Requests\QuestSafetyIssueRequest;
use App\Http\Requests\UpdateQuestSafetyIssueRequest;
use App\Jobs\PlanQuestSafetyAudit;
use App\Models\Quest;
use App\Models\QuestSafety\QuestSafetyIssue;
use App\Models\QuestSafety\QuestSafetyState;
use App\Services\QuestSafety\QuestAuditSettings;
use App\Services\QuestSafety\QuestSafetyService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class QuestSafetyController extends Controller
{
    public function index(QuestSafetyIssueRequest $request, QuestSafetyService $service): Response
    {
        $connection = QuestAuditSettings::enabled() ? $service->connection($this->world($request)) : null;
        if ($connection === null || ! $service->available($connection)) {
            return Inertia::render('QuestSafety/Index', ['available' => false, 'issues' => null, 'filters' => $request->validated(), 'codes' => [], 'state' => null]);
        }
        $filters = $request->validated();
        $query = QuestSafetyIssue::on($connection->getName())->from('quest_safety_issues as issue')->join('quests', 'quests.id', '=', 'issue.quest_id')->leftJoin('dialogs', 'dialogs.id', '=', 'issue.dialog_id')
            ->with(['events' => fn ($events) => $events->orderByDesc('id')]);
        foreach (['quest_id', 'dialog_id', 'code', 'certainty', 'issue_id'] as $field) {
            if (! isset($filters[$field])) {
                continue;
            }
            $query->where('issue.'.($field === 'issue_id' ? 'id' : $field), $filters[$field]);
        }
        if (! isset($filters['issue_id'])) {
            if (($filters['status'] ?? null) === 'all') {
            } elseif (isset($filters['status'])) {
                $query->where('issue.status', $filters['status']);
            } else {
                $query->where('issue.is_present', true)->whereIn('issue.status', ['new', 'confirmed']);
            }
        }
        $issues = $query->orderByDesc('issue.is_present')->orderByDesc('issue.last_seen_at')->orderBy('issue.id')->select(['issue.*', 'quests.name as quest_name', 'dialogs.name as dialog_name'])->paginate(30)->withQueryString();
        $issues->through(fn (QuestSafetyIssue $issue) => [...$issue->withoutRelations()->toArray(), 'history' => $issue->events->toArray()]);

        return Inertia::render('QuestSafety/Index', ['available' => true, 'issues' => $issues, 'filters' => $filters,
            'codes' => QuestSafetyIssue::on($connection->getName())->distinct()->orderBy('code')->pluck('code'),
            'state' => QuestSafetyState::row($connection)->first(),
            'batches' => app(\App\Services\QuestSafety\AuditBatches::class)->latest($this->world($request))]);
    }

    public function scan(Request $request): RedirectResponse
    {
        PlanQuestSafetyAudit::dispatch($this->world($request), null, true);

        return back()->with('success', 'Zlecono pełny audyt. Wyniki pojawią się po wykonaniu zadań w kolejce.');
    }

    public function quest(Request $request, Quest $quest): RedirectResponse
    {
        PlanQuestSafetyAudit::dispatch($this->world($request), $quest->id, true);

        return back()->with('success', 'Zlecono ponowny audyt questa.');
    }

    public function update(UpdateQuestSafetyIssueRequest $request, int $issue, QuestSafetyService $service): RedirectResponse
    {
        $service->triage($service->connection($this->world($request)), $issue, $request->validated('status'), $request->validated('note'), $request->user()->id);

        return back();
    }

    private function world(Request $request): string
    {
        $world = $request->attributes->get('world_template')?->slug;
        abort_if($world === null, 404);

        return $world;
    }
}
