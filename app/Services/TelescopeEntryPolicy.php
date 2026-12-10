<?php

namespace App\Services;

use Laravel\Telescope\IncomingEntry;

class TelescopeEntryPolicy
{
    public function accepts(IncomingEntry $entry): bool
    {
        $error = $entry->isReportableException() || $entry->isFailedRequest() || $entry->isFailedJob()
            || ($entry->type === 'log' && in_array(strtolower($entry->content['level'] ?? ''), ['error', 'critical', 'alert', 'emergency'], true));
        if (! $error) {
            return false;
        }
        $limit = max(4096, (int) config('telescope.retention.max_entry_bytes', 65536));
        $bytes = strlen(json_encode($entry->content, JSON_THROW_ON_ERROR));
        if ($bytes > $limit) {
            $summary = ['telescope_truncated' => true, 'original_content_bytes' => $bytes];
            foreach (['class', 'file', 'line', 'message', 'method', 'uri', 'response_status', 'name', 'status', 'level', 'connection', 'queue', 'tries', 'timeout'] as $field) {
                $value = $entry->content[$field] ?? null;
                if (is_scalar($value)) {
                    $summary[$field] = is_string($value) ? mb_strcut($value, 0, 1000, 'UTF-8') : $value;
                }
            }
            if ($entry->type === 'job') {
                $summary['data'] = [];
                $summary['exception'] = [
                    'message' => mb_strcut((string) ($entry->content['exception']['message'] ?? ''), 0, 1000, 'UTF-8'),
                    'line' => $entry->content['exception']['line'] ?? null,
                    'trace' => [],
                    'line_preview' => [],
                ];
            }
            $entry->content = strlen(json_encode($summary, JSON_THROW_ON_ERROR)) <= $limit
                ? $summary : ['telescope_truncated' => true, 'original_content_bytes' => $bytes];
        }

        return true;
    }
}
