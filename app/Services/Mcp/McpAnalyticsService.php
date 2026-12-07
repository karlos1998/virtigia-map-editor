<?php

namespace App\Services\Mcp;

use App\Models\AiChangeSet;
use App\Models\McpToolCall;
use Carbon\CarbonPeriod;
use Illuminate\Database\Eloquent\Builder;

class McpAnalyticsService
{
    /** @return array<string, mixed> */
    public function analytics(int $days, string $world, ?int $userId = null, ?string $tool = null, bool $details = true): array
    {
        $from = now()->startOfDay()->subDays($days - 1);
        $until = now();
        $scope = McpToolCall::query()
            ->where(fn (Builder $query) => $query->where('world', $world)->orWhereNull('world'))
            ->when($userId, fn (Builder $query) => $query->where('user_id', $userId))
            ->when($tool, fn (Builder $query) => $query->where('tool', $tool));
        $query = (clone $scope)->whereBetween('created_at', [$from, $until]);
        $summary = $this->summary(clone $query);
        $previous = $this->summary((clone $scope)->whereBetween('created_at', [$from->copy()->subDays($days), $from->copy()->subMicrosecond()]));
        $changes = AiChangeSet::query()->where('world', $world)->whereBetween('created_at', [$from, $until])
            ->when($userId, fn (Builder $query) => $query->where('user_id', $userId));

        $overview = [
            'filters' => ['days' => $days, 'world' => $world, 'user_id' => $userId, 'tool' => $tool, 'from' => $from->toDateString(), 'to' => $until->toDateString()],
            'summary' => $summary,
            'previous' => $previous,
            'recorded_since' => (clone $scope)->min('created_at'),
            'change_sets' => (clone $changes)->select('status')->selectRaw('COUNT(*) as count')->groupBy('status')->pluck('count', 'status'),
        ];
        if (! $details) {
            return $overview;
        }

        $daily = (clone $query)->selectRaw('DATE(created_at) as date, COUNT(*) as calls, SUM(CASE WHEN succeeded = 0 THEN 1 ELSE 0 END) as errors, SUM(operation_count) as operations')
            ->groupByRaw('DATE(created_at)')->get()->keyBy('date');
        $groupColumns = 'COUNT(*) as calls, SUM(CASE WHEN succeeded = 0 THEN 1 ELSE 0 END) as errors, AVG(duration_ms) as avg_ms, SUM(argument_bytes) as bytes, SUM(operation_count) as operations';

        return [
            ...$overview,
            'daily' => collect(CarbonPeriod::create($from, $until))->map(fn ($date): array => [
                'date' => $date->toDateString(),
                'calls' => (int) ($daily->get($date->toDateString())?->calls ?? 0),
                'errors' => (int) ($daily->get($date->toDateString())?->errors ?? 0),
                'operations' => (int) ($daily->get($date->toDateString())?->operations ?? 0),
            ])->all(),
            'users' => (clone $query)->select('user_id')->selectRaw($groupColumns)->with('user:id,name')->groupBy('user_id')->orderByDesc('calls')->get()
                ->map(fn (McpToolCall $row): array => [...$row->only(['user_id', 'calls', 'errors', 'avg_ms', 'bytes', 'operations']), 'name' => $row->user?->name ?? 'Usunięte konto'])->all(),
            'tools' => (clone $query)->select('tool')->selectRaw($groupColumns)->groupBy('tool')->orderByDesc('calls')->get()->toArray(),
            'categories' => (clone $query)->select('category')->selectRaw('COUNT(*) as calls')->groupBy('category')->orderByDesc('calls')->get()->toArray(),
            'complexity' => (clone $query)->selectRaw("CASE WHEN operation_count >= 10 OR input_fields >= 100 THEN 'large' WHEN operation_count >= 2 OR input_fields >= 20 THEN 'medium' ELSE 'small' END as level, COUNT(*) as calls")
                ->groupBy('level')->get()->toArray(),
            'recent_change_sets' => (clone $changes)->select(['id', 'user_id', 'title', 'status', 'created_at'])->with('user:id,name')->latest()->limit(8)->get(),
            'recent_calls' => (clone $query)->with('user:id,name')->latest('id')->limit(30)->get(),
        ];
    }

    /** @return array{calls: int, users: int, errors: int, avg_ms: float, bytes: int, operations: int} */
    private function summary(Builder $query): array
    {
        $row = $query->selectRaw('COUNT(*) as calls, COUNT(DISTINCT user_id) as users, SUM(CASE WHEN succeeded = 0 THEN 1 ELSE 0 END) as errors, AVG(duration_ms) as avg_ms, SUM(argument_bytes) as bytes, SUM(operation_count) as operations')->first();

        return ['calls' => (int) $row->calls, 'users' => (int) $row->users, 'errors' => (int) $row->errors, 'avg_ms' => round((float) $row->avg_ms), 'bytes' => (int) $row->bytes, 'operations' => (int) $row->operations];
    }
}
