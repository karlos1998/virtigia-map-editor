<?php

namespace App\Http\Middleware;

use App\Services\QuestSafety\QuestAuditSettings;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureQuestAnalysisEnabled
{
    /**
     * Handle an incoming request.
     *
     * @param  \Closure(\Illuminate\Http\Request): (\Symfony\Component\HttpFoundation\Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (QuestAuditSettings::enabled()) {
            return $next($request);
        }

        if ($request->expectsJson()) {
            return response()->json(['message' => QuestAuditSettings::DISABLED_MESSAGE], 409);
        }

        if ($request->isMethod('GET')) {
            return to_route('quest-safety.index');
        }

        return back()->withErrors(['analysis' => QuestAuditSettings::DISABLED_MESSAGE]);
    }
}
