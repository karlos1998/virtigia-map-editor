<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;

class QuestAuditBatchController extends Controller
{
    public function progress(Request $request, string $batch, \App\Services\QuestSafety\AuditBatches $batches): \Illuminate\Http\JsonResponse
    {
        $this->scope($request, $batch);
        $progress = $batches->progress($batch);
        $progress['snapshot'] = $progress['snapshot_id'] ? $batches->progress($progress['snapshot_id']) : null;

        return response()->json($progress);
    }

    public function resume(Request $request, string $batch, \App\Services\QuestSafety\AuditBatches $batches): \Illuminate\Http\RedirectResponse
    {
        $this->scope($request, $batch);
        $run = \Illuminate\Support\Facades\DB::table('quest_audit_batches')->find($batch);
        if ($run->snapshot_id && $run->status === 'waiting_snapshot') {
            $batches->resume($run->snapshot_id, true);
        }
        $batches->resume($batch, true);

        return back()->with('success', 'Wznowiono nieukończone zadania od zapisanych checkpointów.');
    }

    private function scope(Request $request, string $batch): void
    {
        $world = $request->attributes->get('world_template')?->slug;
        abort_unless(\Illuminate\Support\Facades\DB::table('quest_audit_batches')->where('id', $batch)->where('world', $world)->exists(), 404);
    }
}
