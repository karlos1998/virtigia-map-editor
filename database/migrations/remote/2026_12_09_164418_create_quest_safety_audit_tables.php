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
        Schema::create('quest_safety_state', function (Blueprint $table): void {
            $table->unsignedTinyInteger('id')->primary();
            $table->char('source_hash', 64);
            $table->char('config_hash', 64);
            $table->unsignedInteger('analyzer_version');
            $table->timestamp('requested_at');
            $table->boolean('is_dirty')->default(false);
        });
        Schema::create('quest_safety_reports', function (Blueprint $table): void {
            $table->foreignId('quest_id')->primary()->constrained('quests')->cascadeOnDelete();
            $table->char('source_hash', 64);
            $table->char('config_hash', 64);
            $table->unsignedInteger('analyzer_version');
            $table->string('status')->index();
            $table->json('dialog_ids');
            $table->json('report');
            $table->timestamp('checked_at');
        });
        Schema::create('quest_safety_issues', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('quest_id')->constrained('quests')->cascadeOnDelete();
            $table->unsignedBigInteger('dialog_id')->nullable()->index();
            $table->char('fingerprint', 64)->unique();
            $table->string('code')->index();
            $table->string('certainty')->index();
            $table->string('severity')->index();
            $table->string('status')->default('new')->index();
            $table->boolean('is_present')->default(true)->index();
            $table->json('payload');
            $table->timestamp('first_seen_at');
            $table->timestamp('last_seen_at');
            $table->timestamp('resolved_at')->nullable();
        });
        Schema::create('quest_safety_issue_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('issue_id')->constrained('quest_safety_issues')->cascadeOnDelete();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('from_status')->nullable();
            $table->string('to_status');
            $table->text('note')->nullable();
            $table->timestamp('created_at');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('quest_safety_issue_events');
        Schema::dropIfExists('quest_safety_issues');
        Schema::dropIfExists('quest_safety_reports');
        Schema::dropIfExists('quest_safety_state');
    }
};
