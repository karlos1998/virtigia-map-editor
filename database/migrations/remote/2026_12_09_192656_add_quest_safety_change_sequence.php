<?php

use App\Services\QuestSafety\WorldChangeTracking;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('quest_safety_state', 'change_sequence')) {
            Schema::table('quest_safety_state', function (Blueprint $t): void {
                $t->unsignedBigInteger('change_sequence')->default(0);
            });
        }
        if (! Schema::hasColumn('quest_safety_state', 'world_epoch')) {
            Schema::table('quest_safety_state', function (Blueprint $t): void {
                $t->uuid('world_epoch')->nullable();
            });
        }
        Schema::getConnection()->table('quest_safety_state')->whereNull('world_epoch')->update(['world_epoch' => (string) \Illuminate\Support\Str::uuid()]);
        app(WorldChangeTracking::class)->install(Schema::getConnection());
    }

    public function down(): void
    {
        app(WorldChangeTracking::class)->remove(Schema::getConnection());
        Schema::table('quest_safety_state', function (Blueprint $t): void {
            $t->dropColumn('change_sequence');
            $t->dropColumn('world_epoch');
        });
    }
};
