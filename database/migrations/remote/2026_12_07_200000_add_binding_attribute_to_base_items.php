<?php

use App\Enums\ItemBinding;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Phase 1 of the item binding refactor: writes the single `binding` attribute from the legacy boolean flags.
 * The matching legacy flag stays next to it, so an older engine image still reads the binding after a rollback.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('base_items')
            ->select(['id', 'attributes'])
            ->where(function ($query): void {
                foreach (ItemBinding::cases() as $binding) {
                    $query->orWhere('attributes', 'like', '%"'.$binding->legacyFlag().'"%');
                }
            })
            ->orderBy('id')
            ->chunkById(500, function ($baseItems): void {
                foreach ($baseItems as $baseItem) {
                    $attributes = json_decode((string) $baseItem->attributes, true);
                    if (! is_array($attributes)) {
                        continue;
                    }

                    $normalized = ItemBinding::normalize($attributes);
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
        // Legacy flags are kept, so older code keeps working without removing `binding`.
    }
};
