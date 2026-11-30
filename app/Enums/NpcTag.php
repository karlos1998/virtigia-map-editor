<?php

namespace App\Enums;

use App\Enums\Attributes\Description;
use App\Enums\Attributes\GetAttributes;
use App\Enums\Traits\ToDropdownList;

enum NpcTag: string
{
    use GetAttributes;
    use ToDropdownList;

    #[Description('Sklep')]
    case SHOP = 'SHOP';
    #[Description('Aukcjoner')]
    case AUCTION = 'AUCTION';
    #[Description('Depozyt')]
    case DEPOSIT = 'DEPOSIT';
    #[Description('Depozyt klanowy')]
    case CLAN_DEPOSIT = 'CLAN_DEPOSIT';
    #[Description('Poczta')]
    case MAIL = 'MAIL';
    #[Description('Teleport')]
    case TELEPORT = 'TELEPORT';
    #[Description('Karczma')]
    case INN = 'INN';
    #[Description('Uzdrowiciel')]
    case HEAL = 'HEAL';
}
