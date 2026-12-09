<?php

namespace App\Http\Controllers;

use App\Jobs\RefreshDialogIntegrityJob;
use App\Models\Dialog;
use App\Services\DialogIntegrityService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class DialogIntegrityController extends Controller
{
    public function refresh(Request $request, DialogIntegrityService $service): RedirectResponse
    {
        $template = $request->attributes->get('world_template');
        abort_unless($template !== null && $service->available(DB::connection($template->connection_name)), 409, 'Brak tabeli dialog_integrity_reports — uruchom migracje remote.');
        RefreshDialogIntegrityJob::dispatch($template->slug);

        return back()->with('success', 'Analiza została zlecona. Wyniki odświeżą się po wykonaniu zadania w kolejce.');
    }

    public function dialog(Dialog $dialog, DialogIntegrityService $service): RedirectResponse
    {
        abort_unless($service->available($dialog->getConnection()), 409, 'Brak tabeli dialog_integrity_reports — uruchom migracje remote.');
        $service->refresh($dialog->getConnection(), $dialog->id);

        return back();
    }
}
