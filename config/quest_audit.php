<?php

/*
 * Runtime limits of the quest audit pipeline. These values only control how work is scheduled,
 * so they deliberately live outside quest_safety.php, whose hash invalidates published reports.
 */
return [
    'job_budget_seconds' => (float) env('QUEST_AUDIT_JOB_BUDGET_SECONDS', 20),
    'terminal_retention_hours' => (int) env('QUEST_AUDIT_TERMINAL_RETENTION_HOURS', 24),
    'superseded_snapshot_retention_hours' => (int) env('QUEST_AUDIT_SUPERSEDED_SNAPSHOT_RETENTION_HOURS', 1),
];
