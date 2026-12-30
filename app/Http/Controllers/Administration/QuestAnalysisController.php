<?php

namespace App\Http\Controllers\Administration;

use App\Http\Controllers\Controller;
use App\Http\Requests\UpdateQuestAnalysisRequest;
use App\Services\QuestSafety\QuestAuditSettings;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;

class QuestAnalysisController extends Controller
{
    public function index(): Response
    {
        return Inertia::render('Administration/QuestAnalysis', [
            'enabled' => QuestAuditSettings::enabled(),
        ]);
    }

    public function update(UpdateQuestAnalysisRequest $request): RedirectResponse
    {
        QuestAuditSettings::setEnabled($request->boolean('enabled'));

        return to_route('administration.quest-analysis.index');
    }
}
