<?php

namespace Tests\Unit;

use App\Enums\LegendaryBonus;
use PHPUnit\Framework\TestCase;

class LegendaryBonusTest extends TestCase
{
    public function test_normalize_converts_the_legacy_pair(): void
    {
        $this->assertSame(
            ['legendaryBonuses' => [['type' => 'superCriticalHitChance', 'value' => 14]], 'needLevel' => 5],
            LegendaryBonus::normalize(['legendaryBon' => ['superCriticalHitChance', '14'], 'needLevel' => 5]),
        );
    }

    public function test_normalize_keeps_several_bonuses_and_drops_duplicates_and_unknown_types(): void
    {
        $this->assertSame(
            ['legendaryBonuses' => [['type' => 'pushBack', 'value' => 8], ['type' => 'curseChanceAfterDoHit', 'value' => 7]]],
            LegendaryBonus::normalize(['legendaryBonuses' => [
                ['type' => 'pushBack', 'value' => '8'],
                ['type' => 'pushBack', 'value' => 3],
                ['type' => 'glareChanceAfterGetHit', 'value' => 5],
                ['type' => 'curseChanceAfterDoHit', 'value' => 7.0],
                ['type' => 'superCriticalHitChance', 'value' => 'abc'],
            ]]),
        );
    }

    public function test_normalize_removes_empty_bonuses_and_leaves_other_items_unchanged(): void
    {
        $this->assertSame(['needLevel' => 5], LegendaryBonus::normalize(['needLevel' => 5, 'legendaryBonuses' => null]));
        $this->assertSame(['needLevel' => 5], LegendaryBonus::normalize(['needLevel' => 5, 'legendaryBonuses' => []]));
        $this->assertNull(LegendaryBonus::normalize(['legendaryBon' => null]));
        $this->assertSame(['needLevel' => 5], LegendaryBonus::normalize(['needLevel' => 5]));
        $this->assertNull(LegendaryBonus::normalize(null));
    }
}
