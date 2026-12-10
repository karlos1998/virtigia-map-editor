<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Payload stays a raw string: its sha256 hash is verified byte for byte before decoding. */
class QuestAuditPart extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['meta' => 'array', 'ordinal' => 'integer', 'bytes' => 'integer'];
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(QuestAuditBatch::class, 'batch_id');
    }
}
