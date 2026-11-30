<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('npc_tags', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('npc_id')->constrained('npcs')->cascadeOnDelete();
            $table->string('tag', 32);
            $table->unique(['npc_id', 'tag']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('npc_tags');
    }
};
