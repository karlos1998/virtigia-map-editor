<?php

namespace App\Enums;

use App\Enums\Traits\ValuesToList;

enum QuestAuditTaskStatus: string
{
    use ValuesToList;

    case PENDING = 'pending';
    case QUEUED = 'queued';
    case RUNNING = 'running';
    case BLOCKED = 'blocked';
    case COMPLETED = 'completed';
    case FAILED = 'failed';
    case CANCELLED = 'cancelled';
}
