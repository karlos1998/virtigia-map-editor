<?php

namespace App\Models;

use App\Enums\QuestAuditTaskStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class QuestAuditTask extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['status' => QuestAuditTaskStatus::class, 'context' => 'array', 'cursor' => 'array', 'attempts' => 'integer', 'checkpoint_version' => 'integer', 'lease_until' => 'datetime', 'dispatched_at' => 'datetime'];
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(QuestAuditBatch::class, 'batch_id');
    }
}
