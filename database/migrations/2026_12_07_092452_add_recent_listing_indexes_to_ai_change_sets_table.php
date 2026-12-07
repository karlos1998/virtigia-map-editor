<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_change_sets', function (Blueprint $table) {
            $table->index(['world', 'created_at', 'id'], 'ai_change_sets_world_recent_index');
            $table->index(['user_id', 'created_at', 'id'], 'ai_change_sets_user_recent_index');
            $table->index(['user_id', 'world', 'created_at', 'id'], 'ai_change_sets_user_world_recent_index');
        });
    }

    public function down(): void
    {
        Schema::table('ai_change_sets', function (Blueprint $table) {
            $table->dropIndex('ai_change_sets_world_recent_index');
            $table->dropIndex('ai_change_sets_user_recent_index');
            $table->dropIndex('ai_change_sets_user_world_recent_index');
        });
    }
};
