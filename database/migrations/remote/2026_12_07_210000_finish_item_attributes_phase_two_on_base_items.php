<?php

use App\Enums\ItemBinding;
use App\Enums\LegendaryBonus;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Phase 2 of the item attributes refactor (virtigia-engine docs/item-attributes-refactor.md):
 * - removes the legacy binding flags, `binding` is the only binding attribute;
 * - rewrites `legendaryBon: [type, value]` into `legendaryBonuses: [{type, value}]`.
 */
return new class extends Migration
{
    public function up(): void
    {
        $legacyKeys = [
            ...array_map(fn (ItemBinding $binding): string => $binding->legacyFlag(), ItemBinding::cases()),
            'isBindPermanentlyAfterBuy',
            LegendaryBonus::LEGACY_ATTRIBUTE,
        ];

        DB::table('base_items')
            ->select(['id', 'attributes'])
            ->where(function ($query) use ($legacyKeys): void {
                foreach ($legacyKeys as $key) {
                    $query->orWhere('attributes', 'like', '%"'.$key.'"%');
                }
            })
            ->orderBy('id')
            ->chunkById(500, function ($baseItems) use ($legacyKeys): void {
                foreach ($baseItems as $baseItem) {
                    $attributes = json_decode((string) $baseItem->attributes, true);
                    if (! is_array($attributes)) {
                        continue;
                    }

                    $normalized = LegendaryBonus::normalize(ItemBinding::normalize($attributes));
                    if (is_array($normalized)) {
                        $normalized = array_diff_key($normalized, array_flip($legacyKeys));
                        $normalized = $normalized === [] ? null : $normalized;
                    }
                    if ($normalized === $attributes) {
                        continue;
                    }

                    DB::table('base_items')
                        ->where('id', $baseItem->id)
                        ->update(['attributes' => $normalized === null ? null : json_encode($normalized, JSON_UNESCAPED_UNICODE)]);
                }
            });
    }

    public function down(): void
    {
        // The legacy formats are not restored.
    }
};
