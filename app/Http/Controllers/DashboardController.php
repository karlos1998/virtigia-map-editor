<?php

namespace App\Http\Controllers;

use App\Http\Requests\DashboardRequest;
use App\Services\DashboardActivityService;
use App\Services\Mcp\McpAnalyticsService;
use Inertia\Inertia;
use Inertia\Response;

class DashboardController extends Controller
{
    public function __construct(
        private readonly DashboardActivityService $dashboardActivityService,
        private readonly McpAnalyticsService $mcpAnalyticsService,
    ) {}

    public function __invoke(DashboardRequest $request): Response
    {
        return Inertia::render(
            'Dashboard',
            [
                ...$this->dashboardActivityService->getAnalytics(
                    $request->days(),
                    $request->session()->get('world')
                ),
                'mcp' => $this->mcpAnalyticsService->analytics($request->days(), (string) $request->session()->get('world'), details: false),
            ]
        );
    }

    public function locked(): Response
    {
        return Inertia::render('Locked', []);
    }
}
