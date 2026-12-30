<?php

namespace App\Services\QuestSafety;

use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

final class QuestAuditSettings
{
    public const string DISABLED_MESSAGE = 'Analiza questów jest wyłączona.';

    /** The web app, scheduler and workers share this persistent disk, even after a Redis restart. */
    private const string DISABLED_FILE = 'quest-audits.disabled';

    public static function enabled(): bool
    {
        $disk = Storage::disk('local');
        clearstatcache(true, $disk->path(self::DISABLED_FILE));

        return $disk->fileMissing(self::DISABLED_FILE);
    }

    public static function setEnabled(bool $enabled): void
    {
        $disk = Storage::disk('local');
        $saved = $enabled ? $disk->delete(self::DISABLED_FILE) : $disk->put(self::DISABLED_FILE, 'disabled');

        if (! $saved) {
            throw ValidationException::withMessages(['enabled' => 'Nie udało się zapisać ustawienia analizy questów.']);
        }
    }
}
