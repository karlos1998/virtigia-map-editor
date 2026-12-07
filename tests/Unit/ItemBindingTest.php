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

    public function test_normalize_writes_binding_with_one_legacy_flag_and_keeps_other_attributes(): void
    {
        $this->assertSame(
            ['needLevel' => 5, 'binding' => 'PERMANENTLY_BOUND', 'isPermanentlyBounded' => true],
            ItemBinding::normalize(['needLevel' => 5, 'isBindsAfterEquip' => true, 'isPermanentlyBounded' => true]),
        );
        $this->assertSame(['needLevel' => 5], ItemBinding::normalize(['needLevel' => 5]));
        $this->assertNull(ItemBinding::normalize(null));
    }

    public function test_apply_null_removes_every_binding_key(): void
    {
        $this->assertSame(['needLevel' => 5], ItemBinding::apply(['needLevel' => 5, 'binding' => 'BOUND', 'isBoundToOwner' => true], null));
        $this->assertNull(ItemBinding::apply(['binding' => 'BOUND', 'isBoundToOwner' => true], null));
    }
}
