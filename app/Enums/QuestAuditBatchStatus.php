<?php

namespace App\Enums;

use App\Enums\Traits\ValuesToList;

enum QuestAuditBatchStatus: string
{
    use ValuesToList;

    case PENDING = 'pending';
    case CAPTURING = 'capturing';
    case WAITING_SNAPSHOT = 'waiting_snapshot';
    case ANALYZING = 'analyzing';
    case READY = 'ready';
    case COMPLETED = 'completed';
    case FAILED = 'failed';
    case STALE = 'stale';
    case CANCELLED = 'cancelled';

    /** @return list<self> */
    public static function terminal(): array
    {
        return [self::COMPLETED, self::READY, self::STALE, self::CANCELLED];
    }

    public function isTerminal(): bool
    {
        return in_array($this, self::terminal(), true);
    }
}
