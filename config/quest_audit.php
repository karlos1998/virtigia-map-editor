<?php

/*
 * Runtime limits of the quest audit pipeline. These values only control how work is scheduled,
 * so they deliberately live outside quest_safety.php, whose hash invalidates published reports.
 */
return [
    'job_budget_seconds' => (float) env('QUEST_AUDIT_JOB_BUDGET_SECONDS', 20),
    // Checkpoint and end the job once it holds this much memory; workers run with memory_limit=512M.
    'job_memory_bytes' => (int) env('QUEST_AUDIT_JOB_MEMORY_BYTES', 268435456),
    // Tasks queued or running at once across all batches; keeps the Redis queue shorter than the 5-minute requeue in recover().
    'max_in_flight' => (int) env('QUEST_AUDIT_MAX_IN_FLIGHT', 8),
    'terminal_retention_hours' => (int) env('QUEST_AUDIT_TERMINAL_RETENTION_HOURS', 24),
    'superseded_snapshot_retention_hours' => (int) env('QUEST_AUDIT_SUPERSEDED_SNAPSHOT_RETENTION_HOURS', 1),
];
