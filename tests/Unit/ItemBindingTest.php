<?php

namespace Tests\Unit;

use App\Enums\ItemBinding;
use PHPUnit\Framework\TestCase;

class ItemBindingTest extends TestCase
{
    public function test_stored_binding_wins_over_legacy_flags(): void
    {
        $this->assertSame(ItemBinding::Bound, ItemBinding::fromAttributes(['binding' => 'BOUND', 'isPermanentlyBounded' => true]));
    }

    public function test_mixed_legacy_flags_resolve_to_the_strongest_binding(): void
    {
        $this->assertSame(
            ItemBinding::PermanentlyBound,
            ItemBinding::fromAttributes(['isBindsAfterEquip' => true, 'isBoundToOwner' => true, 'isPermanentlyBounded' => true]),
        );
        $this->assertSame(ItemBinding::BindsOnEquip, ItemBinding::fromAttributes(['isBindsAfterEquip' => true]));
        $this->assertNull(ItemBinding::fromAttributes(['isBoundToOwner' => false]));
        $this->assertNull(ItemBinding::fromAttributes(null));
    }

    public function test_normalize_replaces_legacy_flags_with_binding_and_keeps_other_attributes(): void
    {
        $this->assertSame(
            ['needLevel' => 5, 'binding' => 'PERMANENTLY_BOUND'],
            ItemBinding::normalize(['needLevel' => 5, 'isBindsAfterEquip' => true, 'isPermanentlyBounded' => true]),
        );
        $this->assertSame(['binding' => 'BOUND'], ItemBinding::normalize(['binding' => 'BOUND', 'isBoundToOwner' => true]));
        $this->assertSame(['needLevel' => 5], ItemBinding::normalize(['needLevel' => 5, 'isBoundToOwner' => false]));
        $this->assertSame(['binding' => 'BOUND', 'needLevel' => 5], ItemBinding::normalize(['binding' => 'BOUND', 'needLevel' => 5]));
        $this->assertSame(['needLevel' => 5], ItemBinding::normalize(['needLevel' => 5]));
        $this->assertNull(ItemBinding::normalize(null));
    }

    public function test_apply_null_removes_every_binding_key(): void
    {
        $this->assertSame(['needLevel' => 5], ItemBinding::apply(['needLevel' => 5, 'binding' => 'BOUND', 'isBoundToOwner' => true], null));
        $this->assertNull(ItemBinding::apply(['binding' => 'BOUND', 'isBoundToOwner' => true], null));
    }
}
