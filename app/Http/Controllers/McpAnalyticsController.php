<?php

namespace App\Http\Controllers;

use App\Http\Requests\McpAnalyticsRequest;
use App\Services\Mcp\McpAnalyticsService;
use Inertia\Inertia;
use Inertia\Response;

class McpAnalyticsController extends Controller
{
    public function __invoke(McpAnalyticsRequest $request, McpAnalyticsService $analytics): Response
    {
        return Inertia::render('McpAnalytics/Index', [
            'analytics' => $analytics->analytics($request->days(), (string) $request->session()->get('world'), $request->userId(), $request->tool()),
        ]);
    }
}
