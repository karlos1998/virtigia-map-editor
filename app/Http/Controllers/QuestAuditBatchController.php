<?php

namespace App\Http\Controllers;

use App\Enums\QuestAuditBatchStatus;
use App\Models\QuestAuditBatch;
use Illuminate\Http\Request;

class QuestAuditBatchController extends Controller
{
    public function progress(Request $request, string $batch, \App\Services\QuestSafety\AuditBatches $batches): \Illuminate\Http\JsonResponse
    {
        $this->scope($request, $batch);
        $progress = $batches->progress($batch);
        $progress['snapshot'] = $batches->snapshotProgress($progress['snapshot_id']);

        return response()->json($progress);
    }

    public function resume(Request $request, string $batch, \App\Services\QuestSafety\AuditBatches $batches): \Illuminate\Http\RedirectResponse
    {
        $this->scope($request, $batch);
        $run = QuestAuditBatch::query()->findOrFail($batch);
        if ($run->snapshot_id && $run->status === QuestAuditBatchStatus::WAITING_SNAPSHOT) {
            $batches->resume($run->snapshot_id, true);
        }
        $batches->resume($batch, true);

        return back()->with('success', 'Wznowiono nieukończone zadania od zapisanych checkpointów.');
    }

    private function scope(Request $request, string $batch): void
    {
        $world = $request->attributes->get('world_template')?->slug;
        abort_unless(QuestAuditBatch::query()->whereKey($batch)->where('world', $world)->exists(), 404);
    }
}
