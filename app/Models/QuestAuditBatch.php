<?php

namespace App\Models;

use App\Enums\QuestAuditBatchStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class QuestAuditBatch extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['status' => QuestAuditBatchStatus::class, 'context' => 'array', 'source_sequence' => 'integer', 'analyzer_version' => 'integer', 'finished_at' => 'datetime'];
    }

    public function tasks(): HasMany
    {
        return $this->hasMany(QuestAuditTask::class, 'batch_id');
    }

    public function parts(): HasMany
    {
        return $this->hasMany(QuestAuditPart::class, 'batch_id');
    }

    public function snapshot(): BelongsTo
    {
        return $this->belongsTo(self::class, 'snapshot_id');
    }

    public function isTerminal(): bool
    {
        return $this->status->isTerminal();
    }
}
