<?php

namespace App\Models\QuestSafety;

use App\Services\QuestSafety\QuestSafetyAnalyzer;
use Illuminate\Database\Eloquent\Model;

class QuestSafetyReport extends Model
{
    public $timestamps = false;

    public $incrementing = false;

    protected $primaryKey = 'quest_id';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['dialog_ids' => 'array', 'report' => 'array', 'analyzer_version' => 'integer', 'checked_at' => 'datetime:Y-m-d H:i:s'];
    }

    public function isFreshFor(?QuestSafetyState $state): bool
    {
        return $state !== null && ! $state->is_dirty && $state->source_hash === $this->source_hash && $state->config_hash === $this->config_hash
            && $this->analyzer_version === QuestSafetyAnalyzer::VERSION;
    }
}
