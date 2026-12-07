<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mcp_tool_calls', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('world', 64)->nullable();
            $table->string('tool', 128);
            $table->string('category', 32);
            $table->boolean('succeeded');
            $table->unsignedBigInteger('duration_ms');
            $table->unsignedBigInteger('argument_bytes');
            $table->unsignedInteger('input_fields');
            $table->unsignedInteger('operation_count');
            $table->json('targets')->nullable();
            $table->uuid('change_set_id')->nullable()->index();
            $table->timestamps();
            $table->index(['world', 'created_at']);
            $table->index(['user_id', 'created_at']);
            $table->index(['tool', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mcp_tool_calls');
    }
};
