<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('quest_repair_plans', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('world', 64)->index();
            $table->unsignedBigInteger('quest_id');
            $table->unsignedBigInteger('issue_id');
            $table->char('issue_fingerprint', 64);
            $table->char('source_hash', 64);
            $table->char('config_hash', 64);
            $table->unsignedInteger('analyzer_version');
            $table->unsignedInteger('revision')->default(1);
            $table->string('status')->default('draft');
            $table->string('title');
            $table->json('groups');
            $table->json('selected')->nullable();
            $table->json('simulation')->nullable();
            $table->foreignUuid('change_set_id')->nullable()->unique()->constrained('ai_change_sets')->nullOnDelete();
            $table->unsignedBigInteger('approved_by')->nullable();
            $table->text('approval_note')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->index(['world', 'quest_id', 'created_at']);
            $table->timestamps();
        });
        Schema::create('quest_repair_plan_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('plan_id')->constrained('quest_repair_plans')->cascadeOnDelete();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->unsignedInteger('revision');
            $table->string('event');
            $table->json('payload');
            $table->timestamp('created_at');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('quest_repair_plan_events');
        Schema::dropIfExists('quest_repair_plans');
    }
};
