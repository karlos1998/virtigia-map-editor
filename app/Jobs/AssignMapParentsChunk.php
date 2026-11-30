<?php

namespace App\Jobs;

use App\Models\Map;
use App\Models\WorldMinimapNode;
use App\Services\WorldTemplateConnectionResolver;
use Illuminate\Bus\Batchable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class AssignMapParentsChunk implements ShouldQueue
{
    use Batchable, Queueable;

    public int $timeout = 60;

    public array $backoff = [10, 30, 60];

    public int $tries = 3;

    /** @param array<int, int> $assignments */
    public function __construct(public readonly string $world, public readonly array $assignments) {}

    public function handle(WorldTemplateConnectionResolver $resolver): void
    {
        if ($this->batch()?->cancelled()) {
            return;
        }
        $connection = $resolver->connectionNameFor($this->world);
        if ($connection === null) {
            return;
        }
        $roots = WorldMinimapNode::on($connection)->pluck('map_id')->all();
        (new Map)->setConnection($connection)->getConnection()->transaction(function () use ($connection, $roots): void {
            $maps = Map::on($connection)->whereIn('id', array_keys($this->assignments))->whereNull('parent_map_id')->whereNotIn('id', $roots)->lockForUpdate()->get();
            foreach ($maps as $map) {
                $parentId = $this->assignments[$map->id];
                if (in_array($parentId, $roots)) {
                    $map->update(['parent_map_id' => $parentId]);
                }
            }
        });
    }

    public function failed(\Throwable $exception): void
    {
        \Illuminate\Support\Facades\Log::error('Map parent assignment failed.', ['world' => $this->world, 'exception' => $exception]);
    }
}
