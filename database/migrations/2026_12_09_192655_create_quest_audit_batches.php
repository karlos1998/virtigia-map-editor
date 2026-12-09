<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('quest_audit_batches', function (Blueprint $t): void {
            $t->uuid('id')->primary();
            $t->string('world', 64)->index();
            $t->string('kind', 24);
            $t->string('status', 24)->index();
            $t->string('active_key', 190)->nullable()->unique();
            $t->uuid('snapshot_id')->nullable()->index();
            $t->unsignedBigInteger('source_sequence')->default(0);
            $t->char('source_hash', 64)->nullable();
            $t->char('config_hash', 64);
            $t->unsignedInteger('analyzer_version');
            $t->json('context');
            $t->text('error')->nullable();
            $t->timestamp('finished_at')->nullable();
            $t->timestamps();
        });
        Schema::create('quest_audit_tasks', function (Blueprint $t): void {
            $t->id();
            $t->foreignUuid('batch_id')->constrained('quest_audit_batches')->cascadeOnDelete();
            $t->string('task_key', 190);
            $t->string('kind', 32);
            $t->string('status', 24)->index();
            $t->json('context');
            $t->json('cursor')->nullable();
            $t->unsignedInteger('checkpoint_version')->default(0);
            $t->unsignedInteger('attempts')->default(0);
            $t->uuid('token')->nullable();
            $t->timestamp('lease_until')->nullable()->index();
            $t->timestamp('dispatched_at')->nullable();
            $t->text('error')->nullable();
            $t->timestamps();
            $t->unique(['batch_id', 'task_key']);
        });
        Schema::create('quest_audit_parts', function (Blueprint $t): void {
            $t->id();
            $t->foreignUuid('batch_id')->constrained('quest_audit_batches')->cascadeOnDelete();
            $t->string('part_key', 190);
            $t->unsignedInteger('ordinal');
            $t->char('hash', 64);
            $t->longText('payload');
            $t->json('meta')->nullable();
            $t->unsignedInteger('bytes');
            $t->timestamps();
            $t->unique(['batch_id', 'part_key', 'ordinal']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('quest_audit_parts');
        Schema::dropIfExists('quest_audit_tasks');
        Schema::dropIfExists('quest_audit_batches');
    }
};
