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
        Schema::create('dialog_integrity_reports', function (Blueprint $table): void {
            $table->foreignId('dialog_id')->primary()->constrained('dialogs')->cascadeOnDelete();
            $table->char('source_hash', 64);
            $table->unsignedSmallInteger('analyzer_version');
            $table->boolean('complete');
            $table->unsignedInteger('issues_count')->index();
            $table->json('quest_ids');
            $table->json('issue_quest_ids');
            $table->json('issues');
            $table->timestamp('checked_at');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('dialog_integrity_reports');
    }
};
