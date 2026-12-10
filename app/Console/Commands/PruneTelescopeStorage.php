<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class PruneTelescopeStorage extends Command
{
    protected $signature = 'telescope:prune-bounded';

    protected $description = 'Keep recent Telescope errors within the configured age and entry count';

    public function handle(): int
    {
        $connection = DB::connection(config('telescope.storage.database.connection'));
        $table = $connection->table('telescope_entries');
        $latest = (clone $table)->max('sequence');
        $countCutoff = (clone $table)->orderByDesc('sequence')->offset(max(1, (int) config('telescope.retention.max_entries', 10000)))->value('sequence');
        $before = now()->subHours(max(1, (int) config('telescope.retention.hours', 4)));
        $deleted = 0;
        do {
            $ids = (clone $table)->where('sequence', '<=', $latest)->where(function ($query) use ($countCutoff, $before): void {
                $query->where('created_at', '<', $before);
                if ($countCutoff !== null) {
                    $query->orWhere('sequence', '<=', $countCutoff);
                }
            })->orderBy('sequence')->limit(500)->pluck('sequence');
            if ($ids->isNotEmpty()) {
                $deleted += (clone $table)->whereIn('sequence', $ids)->delete();
            }
        } while ($ids->isNotEmpty());
        $this->info('Usunięto wpisów Telescope: '.$deleted);

        return self::SUCCESS;
    }
}
