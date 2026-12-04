<?php

namespace App\Enums;

use App\Enums\Traits\ValuesToList;

enum MinigameOutcome: string
{
    use ValuesToList;

    case SUCCESS = 'source-success';
    case FAILURE = 'source-fail';
}
