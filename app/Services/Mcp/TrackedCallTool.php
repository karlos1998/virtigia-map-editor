<?php

namespace App\Services\Mcp;

use App\Models\AiChangeSet;
use App\Models\McpToolCall;
use Generator;
use Illuminate\Support\Facades\Auth;
use Laravel\Mcp\Server\Methods\CallTool;
use Laravel\Mcp\Server\ServerContext;
use Laravel\Mcp\Server\Transport\JsonRpcRequest;
use Laravel\Mcp\Server\Transport\JsonRpcResponse;
use Throwable;

class TrackedCallTool extends CallTool
{
    public function handle(JsonRpcRequest $request, ServerContext $context): Generator|JsonRpcResponse
    {
        $started = hrtime(true);
        $succeeded = false;

        try {
            $response = parent::handle($request, $context);
            if ($response instanceof Generator) {
                return $this->trackStream($response, $request, $started);
            }
            $succeeded = $this->succeeded($response);

            return $response;
        } finally {
            if (! isset($response) || ! $response instanceof Generator) {
                $this->record($request, $started, $succeeded, $response ?? null);
            }
        }
    }

    private function trackStream(Generator $stream, JsonRpcRequest $request, int $started): Generator
    {
        $succeeded = true;
        try {
            foreach ($stream as $response) {
                $succeeded = $succeeded && $this->succeeded($response);
                yield $response;
            }
        } catch (Throwable $exception) {
            $succeeded = false;
            throw $exception;
        } finally {
            $this->record($request, $started, $succeeded && ! $stream->valid(), $response ?? null);
        }
    }

    private function succeeded(JsonRpcResponse $response): bool
    {
        $payload = $response->toArray();

        return ! isset($payload['error']) && ! ($payload['result']['isError'] ?? false)
            && data_get($payload, 'result.structuredContent.ok') !== false;
    }

    private function record(JsonRpcRequest $request, int $started, bool $succeeded, ?JsonRpcResponse $response = null): void
    {
        try {
            $durationMs = (int) round((hrtime(true) - $started) / 1_000_000);
            $arguments = $request->params['arguments'] ?? [];
            $arguments = is_array($arguments) ? $arguments : [];
            $tool = (string) ($request->params['name'] ?? 'unknown');
            $payload = $response?->toArray() ?? [];
            $changeSetId = $arguments['change_set_id'] ?? data_get($payload, 'result.structuredContent.change_set.id');
            $changeSet = is_string($changeSetId) ? AiChangeSet::query()->select(['id', 'world'])->find($changeSetId) : null;
            $world = $changeSet?->world ?? ($arguments['world'] ?? null);
            $world = is_string($world) ? strtolower(trim($world)) : null;
            $globalTools = ['profile', 'list_outfit_directories', 'list_change_sets'];
            if (! $world && ! in_array($tool, $globalTools, true)) {
                $world = config('services.virtigia_mcp.default_world', 'retro');
            }
            $operations = $arguments['operations'] ?? data_get($payload, 'result.structuredContent.change_set.operations', []);
            $targets = collect($arguments)->only(['map_id', 'map_ids', 'npc_id', 'base_npc_id', 'base_item_id', 'quest_id', 'dialog_id', 'shop_id'])
                ->map(fn (mixed $ids): array => collect(is_array($ids) ? $ids : [$ids])->filter(fn (mixed $id): bool => is_numeric($id) && (int) $id > 0)->take(100)->map(fn (mixed $id): int => (int) $id)->values()->all())
                ->filter()->all();
            McpToolCall::query()->create([
                'user_id' => Auth::id(),
                'world' => $world ? mb_substr($world, 0, 64) : null,
                'tool' => mb_substr($tool, 0, 128),
                'category' => match (true) {
                    str_contains($tool, 'change_set') => 'changes',
                    str_contains($tool, 'retro') => 'analysis',
                    str_contains($tool, 'map') => 'maps',
                    str_contains($tool, 'dialog'), str_contains($tool, 'writing') => 'dialogs',
                    str_contains($tool, 'quest') => 'quests',
                    str_contains($tool, 'item'), str_contains($tool, 'shop') => 'items',
                    str_contains($tool, 'visual'), str_contains($tool, 'outfit') => 'graphics',
                    default => 'discovery',
                },
                'succeeded' => $succeeded,
                'duration_ms' => $durationMs,
                'argument_bytes' => strlen(json_encode($arguments, JSON_INVALID_UTF8_SUBSTITUTE)),
                'input_fields' => count($arguments, COUNT_RECURSIVE),
                'operation_count' => is_array($operations) ? count($operations) : 0,
                'targets' => $targets,
                'change_set_id' => $changeSet?->id,
            ]);
        } catch (Throwable $exception) {
            report($exception);
        }
    }
}
