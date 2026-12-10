<?php

namespace App\Services\QuestSafety;

use App\Enums\QuestAuditBatchStatus;
use App\Models\QuestAuditBatch;
use App\Models\QuestAuditPart;
use App\Models\QuestSafety\QuestSafetyState;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class SnapshotRepository
{
    private ?array $cachedWorld = null;

    public function __construct(private readonly WorldLoader $loader) {}

    public function initialize(Connection $connection): array
    {
        return $connection->transaction(function () use ($connection): array {
            $state = QuestSafetyState::row($connection)->lockForUpdate()->first();
            if ($state === null) {
                QuestSafetyState::on($connection->getName())->create(['id' => QuestSafetyState::ROW_ID, 'source_hash' => str_repeat('0', 64), 'config_hash' => app(QuestSafetyService::class)->configHash(), 'analyzer_version' => QuestSafetyAnalyzer::VERSION, 'requested_at' => now(), 'is_dirty' => true, 'change_sequence' => 0, 'world_epoch' => (string) \Illuminate\Support\Str::uuid()]);
            } elseif ($state->world_epoch === null) {
                $state->update(['world_epoch' => (string) \Illuminate\Support\Str::uuid()]);
            }
            $tables = [];
            $missing = [];
            foreach (WorldLoader::TABLES as $table) {
                if (! $connection->getSchemaBuilder()->hasTable($table)) {
                    $missing[] = $table;

                    continue;
                }
                $columns = $connection->getSchemaBuilder()->getColumnListing($table);
                $hasId = in_array('id', $columns, true);
                $size = (int) config('quest_safety.snapshot_page_rows.'.$table, config('quest_safety.snapshot_page_rows.default', 150));
                $tables[$table] = ['table' => $table, 'columns' => $columns, 'has_id' => $hasId, 'upper' => $hasId ? $connection->table($table)->max('id') : null, 'count' => $connection->table($table)->count(), 'size' => max(1, $size)];
            }

            return ['sequence' => $this->sequence($connection), 'epoch' => $this->epoch($connection), 'tables' => $tables, 'missing' => $missing, 'connection' => $connection->getName(), 'default_respawn' => config('quest_safety.default_respawns.'.$connection->getName())];
        });
    }

    public function sequence(Connection $connection): int
    {
        return (int) QuestSafetyState::row($connection)->value('change_sequence');
    }

    public function assertCurrent(Connection $connection, QuestAuditBatch $snapshot): void
    {
        if (! $this->isCurrent($connection, $snapshot)) {
            throw ValidationException::withMessages(['snapshot' => 'Dane świata zmieniły się podczas audytu. Snapshot został unieważniony.']);
        }
    }

    public function isCurrent(Connection $connection, QuestAuditBatch $snapshot): bool
    {
        $state = QuestSafetyState::row($connection)->first();

        return $state !== null && $state->change_sequence === $snapshot->source_sequence && $state->world_epoch === ($snapshot->context['epoch'] ?? null);
    }

    public function epoch(Connection $connection): ?string
    {
        return QuestSafetyState::row($connection)->value('world_epoch');
    }

    public function page(Connection $connection, array $descriptor, array $cursor): array
    {
        $query = $connection->table($descriptor['table']);
        if ($descriptor['has_id']) {
            if ($descriptor['upper'] !== null) {
                $query->where('id', '<=', $descriptor['upper']);
            }
            $query->where('id', '>', (int) ($cursor['last_id'] ?? 0))->orderBy('id');
        } else {
            foreach ($descriptor['columns'] as $column) {
                $query->orderBy($column);
            }
            $query->offset((int) ($cursor['rows'] ?? 0));
        }
        $rows = $query->limit($descriptor['size'])->get()->map(fn ($r) => (array) $r)->all();
        $json = json_encode($rows, JSON_THROW_ON_ERROR);
        if (strlen($json) > (int) config('quest_safety.snapshot_max_page_bytes', 4194304)) {
            throw ValidationException::withMessages(['snapshot' => 'Strona snapshotu jest za duża. Zmniejsz snapshot_page_rows dla tabeli '.$descriptor['table'].'.']);
        }

        return ['rows' => $rows, 'json' => $json, 'cursor' => ['last_id' => $rows === [] ? ($cursor['last_id'] ?? 0) : ($rows[array_key_last($rows)]['id'] ?? 0), 'rows' => (int) ($cursor['rows'] ?? 0) + count($rows), 'page' => (int) ($cursor['page'] ?? 0) + 1]];
    }

    public function current(Connection $connection): WorldSnapshot
    {
        $state = QuestSafetyState::row($connection)->first();
        if ($state === null || $state->is_dirty) {
            throw ValidationException::withMessages(['snapshot' => 'Brak bieżącego snapshotu. Zleć audyt i poczekaj na etap snapshotu.']);
        }
        $snapshot = QuestAuditBatch::query()->where('kind', 'snapshot')->where('status', QuestAuditBatchStatus::READY)->where('context->connection', $connection->getName())->where('source_hash', $state->source_hash)->orderByDesc('created_at')->first();
        if ($snapshot === null) {
            throw ValidationException::withMessages(['snapshot' => 'Nie ma trwałego snapshotu dla tej wersji danych. Zleć audyt.']);
        }
        $this->assertCurrent($connection, $snapshot);

        return $this->world($snapshot->id);
    }

    public function releaseWorld(): void
    {
        $this->cachedWorld = null;
        gc_collect_cycles();
    }

    public function world(string $id): WorldSnapshot
    {
        if (($this->cachedWorld['id'] ?? null) === $id) {
            return $this->cachedWorld['world'];
        }
        $this->releaseWorld();
        $snapshot = QuestAuditBatch::query()->whereKey($id)->where('status', QuestAuditBatchStatus::READY)->first();
        if ($snapshot === null) {
            throw ValidationException::withMessages(['snapshot' => 'Snapshot nie jest kompletny.']);
        }
        $context = $snapshot->context;
        $tables = array_fill_keys(WorldLoader::TABLES, []);
        $mapParts = [];
        $startMemory = memory_get_usage(true);
        foreach (QuestAuditPart::query()->where('batch_id', $id)->where('part_key', 'like', 'table:%')->lazyById(1) as $part) {
            $table = substr($part->part_key, 6);
            if (! hash_equals($part->hash, hash('sha256', $part->payload))) {
                throw ValidationException::withMessages(['snapshot' => 'Uszkodzona część snapshotu.']);
            }
            foreach (json_decode($part->payload, true, flags: JSON_THROW_ON_ERROR) as $row) {
                $tables[$table][] = $this->loader->compact($table, $row);
                if ($table === 'maps') {
                    $mapParts[$row['id']] = $part->id;
                }
            }
            if (memory_get_usage(true) - $startMemory > (int) config('quest_safety.metadata_memory_bytes', 134217728)) {
                throw ValidationException::withMessages(['snapshot' => 'Metadane przekraczają limit pamięci. Analiza została zatrzymana bez publikacji raportu.']);
            }
        }

        $world = $this->loader->normalize($tables, $context['missing'], $context['connection'], $snapshot->source_hash, function (int $map) use ($mapParts): ?string {
            if (! isset($mapParts[$map])) {
                return null;
            }
            $part = QuestAuditPart::query()->find($mapParts[$map]);
            if ($part === null || ! hash_equals($part->hash, hash('sha256', $part->payload))) {
                throw ValidationException::withMessages(['snapshot' => 'Brak lub uszkodzenie geometrii mapy.']);
            }
            foreach (json_decode($part->payload, true, flags: JSON_THROW_ON_ERROR) as $row) {
                if ((int) $row['id'] === $map) {
                    return $row['col'] ?? null;
                }
            }

            return null;
        });
        $this->cachedWorld = ['id' => $id, 'world' => $world, 'map_parts' => $mapParts];

        return $world;
    }

    public function geometryIndex(string $snapshot, array $maps): array
    {
        $this->world($snapshot);

        return array_intersect_key($this->cachedWorld['map_parts'], array_fill_keys($maps, true));
    }

    /** A profile worker needs only its quest scope and a small immutable geometry index. */
    public function scopedWorld(string $snapshot, array $data, array $index): WorldSnapshot
    {
        return new WorldSnapshot($data, function (int $map) use ($snapshot, $index): ?string {
            if (! isset($index[$map])) {
                return null;
            }
            $part = QuestAuditPart::query()->where('batch_id', $snapshot)->find($index[$map]);
            if ($part === null || ! hash_equals($part->hash, hash('sha256', $part->payload))) {
                throw ValidationException::withMessages(['snapshot' => 'Brak lub uszkodzenie geometrii mapy.']);
            }
            foreach (json_decode($part->payload, true, flags: JSON_THROW_ON_ERROR) as $row) {
                if ((int) $row['id'] === $map) {
                    return $row['col'] ?? null;
                }
            }

            return null;
        });
    }

    public function write(string $batch, string $key, mixed $data): void
    {
        $this->writePaged($batch, $key, $data);
    }

    /** Encode bounded pieces, rather than simultaneously materializing JSON, gzip and base64 for the entire graph. */
    private function writePaged(string $batch, string $key, mixed $data): void
    {
        DB::transaction(function () use ($batch, $key, $data): void {
            QuestAuditPart::query()->where('batch_id', $batch)->where('part_key', $key)->delete();
            $ordinal = $unpacked = $compressed = 0;
            $append = function (array $piece) use ($batch, $key, &$ordinal, &$unpacked, &$compressed): void {
                $json = json_encode($piece, JSON_THROW_ON_ERROR);
                $encoded = gzencode($json, 3);
                $unpacked += array_key_exists('value', $piece) ? strlen(json_encode($piece['value'], JSON_THROW_ON_ERROR)) : 0;
                $compressed += strlen($encoded);
                if ($unpacked > (int) config('quest_safety.checkpoint_unpacked_bytes', 67108864) || $compressed > (int) config('quest_safety.checkpoint_max_bytes', 16777216)) {
                    throw ValidationException::withMessages(['checkpoint' => 'Checkpoint przekracza limit rozmiaru.']);
                }
                $payload = base64_encode($encoded);
                QuestAuditPart::query()->create(['batch_id' => $batch, 'part_key' => $key, 'ordinal' => $ordinal++, 'payload' => $payload, 'hash' => hash('sha256', $payload), 'bytes' => strlen($payload), 'meta' => ['format' => 2]]);
            };
            $wrapped = ! is_array($data);
            $fields = $wrapped ? ['value' => $data] : $data;
            $append(['format' => 2, 'wrapped' => $wrapped]);
            foreach ($fields as $field => $value) {
                if (! is_array($value) || $value === []) {
                    $append(['field' => $field, 'array' => false, 'value' => $value]);

                    continue;
                }
                $piece = [];
                foreach ($value as $entryKey => $entry) {
                    $piece[$entryKey] = $entry;
                    if (count($piece) >= 200) {
                        $append(['field' => $field, 'array' => true, 'value' => $piece]);
                        $piece = [];
                    }
                }
                if ($piece !== []) {
                    $append(['field' => $field, 'array' => true, 'value' => $piece]);
                }
            }
            $append(['complete' => true, 'parts' => $ordinal + 1]);
        });
    }

    private function readPaged(string $batch, string $key): mixed
    {
        $data = [];
        $index = 0;
        $unpacked = $compressed = 0;
        $manifest = [];
        $complete = false;
        foreach (QuestAuditPart::query()->where('batch_id', $batch)->where('part_key', $key)->orderBy('ordinal')->cursor() as $part) {
            if ($complete || $part->ordinal !== $index++ || ! hash_equals($part->hash, hash('sha256', $part->payload))) {
                throw ValidationException::withMessages(['checkpoint' => 'Uszkodzony checkpoint.']);
            }
            $encoded = base64_decode($part->payload, true);
            $compressed += $encoded === false ? 0 : strlen($encoded);
            $json = $encoded === false ? false : gzdecode($encoded, (int) config('quest_safety.checkpoint_unpacked_bytes', 67108864) + 1024);
            if ($json === false || $compressed > (int) config('quest_safety.checkpoint_max_bytes', 16777216)) {
                throw ValidationException::withMessages(['checkpoint' => 'Nie można odtworzyć checkpointu.']);
            }
            $piece = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
            $unpacked += array_key_exists('value', $piece) ? strlen(json_encode($piece['value'], JSON_THROW_ON_ERROR)) : 0;
            if ($unpacked > (int) config('quest_safety.checkpoint_unpacked_bytes', 67108864)) {
                throw ValidationException::withMessages(['checkpoint' => 'Nie można odtworzyć checkpointu.']);
            }
            if ($part->ordinal === 0) {
                $manifest = $piece;
            } elseif ($piece['complete'] ?? false) {
                $complete = $piece['parts'] === $index;
                if (! $complete) {
                    throw ValidationException::withMessages(['checkpoint' => 'Niekompletny checkpoint.']);
                }
            } elseif ($piece['array']) {
                foreach ($piece['value'] as $entryKey => $entry) {
                    $data[$piece['field']][$entryKey] = $entry;
                }
            } else {
                $data[$piece['field']] = $piece['value'];
            }
        }

        if (! $complete) {
            throw ValidationException::withMessages(['checkpoint' => 'Niekompletny checkpoint.']);
        }

        return ($manifest['wrapped'] ?? false) ? ($data['value'] ?? null) : $data;
    }

    public function read(string $batch, string $key): mixed
    {
        $meta = QuestAuditPart::query()->where('batch_id', $batch)->where('part_key', $key)->where('ordinal', 0)->first(['meta'])?->meta ?? [];
        if (($meta['format'] ?? null) === 2) {
            return $this->readPaged($batch, $key);
        }
        $encoded = '';
        $index = 0;
        foreach (QuestAuditPart::query()->where('batch_id', $batch)->where('part_key', $key)->orderBy('ordinal')->cursor() as $part) {
            if ($part->ordinal !== $index++ || ! hash_equals($part->hash, hash('sha256', $part->payload))) {
                throw ValidationException::withMessages(['checkpoint' => 'Uszkodzony checkpoint.']);
            }
            $encoded .= $part->payload;
        }
        if ($encoded === '') {
            return null;
        }
        $decoded = gzdecode(base64_decode($encoded, true), (int) config('quest_safety.checkpoint_unpacked_bytes', 67108864));
        if ($decoded === false) {
            throw ValidationException::withMessages(['checkpoint' => 'Nie można odtworzyć checkpointu.']);
        }

        return json_decode($decoded, true, flags: JSON_THROW_ON_ERROR);
    }
}
