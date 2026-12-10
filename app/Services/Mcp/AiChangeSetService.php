<?php

namespace App\Services\Mcp;

use App\Enums\BaseItemCategory;
use App\Enums\BaseItemCurrency;
use App\Enums\BaseItemRarity;
use App\Enums\BaseNpcCategory;
use App\Enums\BaseNpcRank;
use App\Enums\HotelPeriod;
use App\Enums\Profession;
use App\Models\AiChangeSet;
use App\Models\BaseItem;
use App\Models\BaseNpc;
use App\Models\BaseNpcLoot;
use App\Models\Dialog;
use App\Models\DialogEdge;
use App\Models\DialogNode;
use App\Models\DialogNodeOption;
use App\Models\Door;
use App\Models\Hotel;
use App\Models\HotelRoom;
use App\Models\Map as GameMap;
use App\Models\MobSpecies;
use App\Models\Npc;
use App\Models\NpcGroup;
use App\Models\NpcLocation;
use App\Models\Quest;
use App\Models\QuestStep;
use App\Models\QuestStepAutoProgress;
use App\Models\QuestStepAutoProgressMob;
use App\Models\Shop;
use App\Models\ShopItem;
use App\Models\User;
use App\Rules\AssetPath;
use App\Rules\DialogCounterReferences;
use App\Rules\DialogNodeAdditionalActionsValidator;
use App\Rules\DialogNodeEffectRules;
use App\Services\BaseItemService;
use App\Services\BaseNpcService;
use App\Services\DialogLayoutService;
use App\Services\HotelService;
use App\Services\MapService;
use App\Services\NpcTileBlocking;
use App\Services\OutfitAssetService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;

class AiChangeSetService
{
    private const MAX_HOTEL_PERIOD_PRICE = 178_956_970;

    private const OPERATION_TYPES = [
        'create_quest',
        'patch_quest',
        'create_dialog',
        'replace_dialog',
        'patch_dialog',
        'assign_dialog_to_npc',
        'place_npc',
        'create_npc_group',
        'move_npc_location',
        'remove_npc_location',
        'create_base_item',
        'clone_base_item',
        'update_base_item',
        'create_shop',
        'attach_item_to_shop',
        'attach_item_to_base_npc_loot',
        'update_base_npc_loot',
        'create_map',
        'copy_map_bundle',
        'clone_map',
        'create_hotel',
        'replace_hotel_rooms',
        'update_map_image',
        'rename_map',
        'update_map_collisions',
        'create_base_npc',
        'update_base_npc',
        'rename_base_npc',
        'create_map_transition',
        'update_map_transition',
        'delete_map_transition',
    ];

    public function __construct(
        private readonly McpWorldService $worldService,
        private readonly DialogLayoutService $dialogLayoutService,
        private readonly BaseItemService $baseItemService,
        private readonly MapService $mapService,
        private readonly BaseNpcService $baseNpcService,
        private readonly OutfitAssetService $outfits,
        private readonly MapBundleCopyService $mapBundles,
        private readonly HotelService $hotels,
        private readonly MapReachabilityService $mapReachability,
        private readonly MobGroupService $mobGroups,
    ) {}

    /** @param array<int, array<string, mixed>> $operations */
    public function draft(User $user, string $world, string $title, ?string $prompt, array $operations): AiChangeSet
    {
        $world = $this->worldService->use($world);
        $validation = $this->validateOperations($operations);

        if (! $validation['valid']) {
            throw ValidationException::withMessages(['operations' => $validation['errors']]);
        }

        foreach ($operations as &$operation) {
            if (isset($operation['data']['outfit'])) {
                $operation['data']['outfit'] += ['directory' => '', 'duration_minutes' => 0, 'cooldown_minutes' => 2, 'uses' => null];
            }
        }
        unset($operation);

        return AiChangeSet::query()->create([
            'user_id' => $user->id,
            'world' => $world,
            'title' => $title,
            'prompt' => $prompt,
            'status' => AiChangeSet::STATUS_DRAFT,
            'revision' => 1,
            'operations' => $operations,
            'validation' => $validation,
        ]);
    }

    public function apply(User $user, string $changeSetId, int $expectedRevision): AiChangeSet
    {
        $changeSet = $this->findOwned($user, $changeSetId);

        if ($changeSet->status !== AiChangeSet::STATUS_DRAFT) {
            throw ValidationException::withMessages(['change_set' => 'Można zastosować tylko szkic zmian.']);
        }

        if ($changeSet->revision !== $expectedRevision) {
            throw ValidationException::withMessages([
                'revision' => "Wersja szkicu uległa zmianie. Aktualna wersja to {$changeSet->revision}.",
            ]);
        }

        $this->worldService->use($changeSet->world);
        $operations = $changeSet->operations ?? [];
        $validation = $this->validateOperations($operations);

        if (! $validation['valid']) {
            if (isset($changeSet->validation['map_bundle'])) {
                $validation['map_bundle'] = $changeSet->validation['map_bundle'];
            }
            $changeSet->update(['validation' => $validation, 'revision' => $changeSet->revision + 1]);
            throw ValidationException::withMessages(['operations' => $validation['errors']]);
        }

        if (data_get($changeSet->validation, 'map_bundle.fingerprint') !== data_get($validation, 'map_bundle.fingerprint')) {
            throw ValidationException::withMessages(['operations' => 'Pakiet źródłowy lub docelowy zmienił się od utworzenia szkicu. Przygotuj nowy szkic.']);
        }

        if (data_get($changeSet->validation, 'hotel_room_fingerprint') !== data_get($validation, 'hotel_room_fingerprint')) {
            throw ValidationException::withMessages(['operations' => 'Lista pokoi hotelu zmieniła się od przygotowania szkicu.']);
        }

        if (data_get($changeSet->validation, 'mob_groups.fingerprint') !== data_get($validation, 'mob_groups.fingerprint')) {
            throw ValidationException::withMessages(['operations' => 'Kolizje, pozycje lub członkowie grup zmienili się od przygotowania szkicu. Przygotuj nowy szkic.']);
        }

        $claimed = AiChangeSet::query()->whereKey($changeSetId)
            ->where('status', AiChangeSet::STATUS_DRAFT)
            ->where('revision', $expectedRevision)
            ->update([
                'status' => 'applying',
                'validation' => json_encode($validation, JSON_THROW_ON_ERROR),
                'revision' => $expectedRevision + 1,
            ]);

        if ($claimed !== 1) {
            throw ValidationException::withMessages(['change_set' => 'Szkic zmian jest już stosowany lub jego wersja uległa zmianie.']);
        }

        $changeSet->refresh();
        $uploadedOutfits = [];
        $uploadedMapCopyAssets = [];

        try {
            [$result, $beforeSnapshot, $afterSnapshot] = DB::connection($this->connectionName())->transaction(
                function () use ($operations, $changeSet, $user, &$uploadedOutfits, &$uploadedMapCopyAssets): array {
                    app(\App\Services\QuestSafety\RepairApplyGuard::class)->assertApplicable($changeSet, DB::connection($this->connectionName()));
                    app(\App\Services\QuestSafety\WorldAuditInvalidator::class)->invalidate(DB::connection($this->connectionName()));

                    return $this->executeOperations($operations, $changeSet, $user, $uploadedOutfits, $uploadedMapCopyAssets);
                },
            );
        } catch (Throwable $throwable) {
            if ($uploadedMapCopyAssets !== []) {
                Storage::disk('s3')->delete($uploadedMapCopyAssets);
            }

            foreach ($uploadedOutfits as $src) {
                $this->outfits->discard($src);
            }

            $changeSet->update([
                'status' => AiChangeSet::STATUS_DRAFT,
                'revision' => $changeSet->revision + 1,
            ]);

            throw $throwable;
        }

        $changeSet->update([
            'status' => AiChangeSet::STATUS_APPLIED,
            'result' => $result,
            'before_snapshot' => $beforeSnapshot,
            'after_snapshot' => $afterSnapshot,
            'applied_at' => now(),
            'revision' => $changeSet->revision + 1,
        ]);

        app(\App\Services\QuestSafety\RepairApplyGuard::class)->completed($changeSet);

        return $changeSet->fresh();
    }

    public function revert(User $user, string $changeSetId): AiChangeSet
    {
        $changeSet = $this->findOwned($user, $changeSetId);

        if ($changeSet->status !== AiChangeSet::STATUS_APPLIED) {
            throw ValidationException::withMessages(['change_set' => 'Można cofnąć tylko zastosowany commit AI.']);
        }

        $this->worldService->use($changeSet->world);
        $currentSnapshot = $this->snapshotTouchedEntities($changeSet->result ?? []);

        if ($this->canonicalJson($currentSnapshot) !== $this->canonicalJson($changeSet->after_snapshot ?? [])) {
            throw ValidationException::withMessages([
                'change_set' => 'Nie można automatycznie cofnąć zmian, ponieważ część danych była później edytowana.',
            ]);
        }

        $this->assertCreatedEntitiesHaveNoOutsideReferences($changeSet->result ?? []);

        DB::connection($this->connectionName())->transaction(function () use ($changeSet): void {
            app(\App\Services\QuestSafety\WorldAuditInvalidator::class)->invalidate(DB::connection($this->connectionName()));
            $result = $changeSet->result ?? [];
            $before = $changeSet->before_snapshot ?? [];

            if ($result['npc_group_batch'] ?? false) {
                NpcGroup::query()->whereKey($result['created']['npc_groups'])->orderBy('id')->lockForUpdate()->get();
                Npc::query()->whereKey($result['updated']['npcs'])->orWhereIn('group_id', $result['created']['npc_groups'])->orderBy('id')->lockForUpdate()->get();
                NpcLocation::query()->whereIn('npc_id', $result['updated']['npcs'])->orderBy('id')->lockForUpdate()->get();
                if ($this->canonicalJson($this->snapshotTouchedEntities($result)) !== $this->canonicalJson($changeSet->after_snapshot ?? [])) {
                    throw ValidationException::withMessages(['change_set' => 'Grupa lub jej członkowie zmienili się przed cofnięciem zmian.']);
                }
                $this->assertCreatedEntitiesHaveNoOutsideReferences($result);
            }

            if (data_get($result, 'updated.base_npc_loots', []) !== []) {
                BaseNpcLoot::query()->whereKey($result['updated']['base_npc_loots'])->orderBy('id')->lockForUpdate()->get();
                if ($this->canonicalJson($this->snapshotTouchedEntities($result)) !== $this->canonicalJson($changeSet->after_snapshot ?? [])) {
                    throw ValidationException::withMessages(['change_set' => 'Dane łupu zmieniły się przed cofnięciem zmian.']);
                }
            }

            if (data_get($result, 'updated.base_npcs', []) !== []) {
                BaseNpc::query()->whereKey($result['updated']['base_npcs'])->orderBy('id')->lockForUpdate()->get();
                if ($this->canonicalJson($this->snapshotTouchedEntities($result)) !== $this->canonicalJson($changeSet->after_snapshot ?? [])) {
                    throw ValidationException::withMessages(['change_set' => 'Dane BaseNPC zmieniły się przed cofnięciem zmian.']);
                }
            }

            if (data_get($result, 'created.shops', []) !== []) {
                Shop::query()->whereKey($result['created']['shops'])->orderBy('id')->lockForUpdate()->get();
                ShopItem::query()->whereIn('shop_id', $result['created']['shops'])->orderBy('id')->lockForUpdate()->get();
                if ($this->canonicalJson($this->snapshotTouchedEntities($result)) !== $this->canonicalJson($changeSet->after_snapshot ?? [])) {
                    throw ValidationException::withMessages(['change_set' => 'Dane sklepu zmieniły się przed cofnięciem zmian.']);
                }
                $this->assertCreatedEntitiesHaveNoOutsideReferences($result);
            }

            if ($result['map_bundle'] ?? false) {
                $mapIds = array_merge(data_get($result, 'created.maps', []), data_get($result, 'updated.maps', []));
                GameMap::query()->whereKey([...$mapIds, ...data_get($result, 'map_bundle_external_map_ids', [])])->orderBy('id')->lockForUpdate()->get();
                Npc::query()->whereKey([...data_get($result, 'created.npcs', []), ...data_get($result, 'updated.npcs', [])])->orderBy('id')->lockForUpdate()->get();
                NpcLocation::query()->where(fn ($query) => $query->whereIn('map_id', $mapIds)
                    ->orWhereIn('npc_id', [...data_get($result, 'created.npcs', []), ...data_get($result, 'updated.npcs', [])]))
                    ->orderBy('id')->lockForUpdate()->get();
                Door::query()->where(fn ($query) => $query->whereIn('map_id', $mapIds)->orWhereIn('go_map_id', $mapIds))->orderBy('id')->lockForUpdate()->get();
                if ($this->canonicalJson($this->snapshotTouchedEntities($result)) !== $this->canonicalJson($changeSet->after_snapshot ?? [])) {
                    throw ValidationException::withMessages(['change_set' => 'Dane pakietu zmieniły się przed cofnięciem zmian.']);
                }
                $this->assertCreatedEntitiesHaveNoOutsideReferences($result);
            }

            HotelRoom::query()->whereKey(data_get($result, 'created.hotel_rooms', []))->delete();
            Door::query()->whereIn('id', data_get($result, 'created.map_transitions', []))->delete();

            foreach (data_get($before, 'map_transitions', []) as $snapshot) {
                $this->restoreMapTransition($snapshot);
            }

            foreach (Npc::query()->whereIn('id', data_get($result, 'created.npcs', []))->get() as $npc) {
                $npc->locations()->delete();
                $npc->delete();
            }

            foreach (data_get($before, 'hotel_room_sets', []) as $hotelId => $rooms) {
                HotelRoom::query()->where('hotel_id', $hotelId)->delete();
                foreach ($rooms as $attributes) {
                    $room = new HotelRoom;
                    $room->forceFill($attributes)->save();
                }
            }

            foreach (data_get($before, 'npcs', []) as $snapshot) {
                if ($result['npc_group_batch'] ?? false) {
                    Npc::query()->findOrFail($snapshot['id'])->forceFill(Arr::only($snapshot, ['group_id', 'manually_group_detached']))->save();
                } else {
                    $this->restoreNpc($snapshot, rawAttributes: $result['map_bundle'] ?? false);
                }
            }

            NpcGroup::query()->whereKey(data_get($result, 'created.npc_groups', []))->delete();

            $lootUpdatedNpcIds = array_column(array_filter($changeSet->operations ?? [], fn (array $operation): bool => $operation['type'] === 'update_base_npc'), 'base_npc_id');
            foreach (data_get($before, 'base_npcs', []) as $snapshot) {
                $renamed = in_array($snapshot['id'], $result['renamed_base_npcs'] ?? [], true);
                $fields = [];
                if (! $renamed || in_array($snapshot['id'], $lootUpdatedNpcIds, true)) {
                    $fields['guaranteed_loot'] = $snapshot['guaranteed_loot'];
                }
                if ($renamed) {
                    $fields['name'] = $snapshot['name'];
                }
                BaseNpc::query()->findOrFail($snapshot['id'])->forceFill($fields)->save();
            }

            foreach (data_get($before, 'base_npc_loots', []) as $snapshot) {
                BaseNpcLoot::query()->findOrFail($snapshot['id'])->forceFill([
                    'destroy_on_level_gap' => $snapshot['destroy_on_level_gap'],
                ])->save();
            }

            foreach (Dialog::query()->whereIn('id', data_get($result, 'created.dialogs', []))->get() as $dialog) {
                $this->deleteDialogGraph($dialog);
                $dialog->delete();
            }

            foreach (data_get($before, 'dialogs', []) as $snapshot) {
                $this->restoreDialog($snapshot);
            }

            Hotel::query()->whereKey(data_get($result, 'created.hotels', []))->delete();

            foreach (data_get($before, 'quests', []) as $snapshot) {
                $this->restoreQuest($snapshot);
            }

            Quest::query()->whereIn('id', data_get($result, 'created.quests', []))->delete();

            ShopItem::query()->whereIn('id', data_get($result, 'created.shop_items', []))->delete();
            Shop::query()->whereKey(data_get($result, 'created.shops', []))->delete();
            BaseNpcLoot::query()->whereIn('id', data_get($result, 'created.base_npc_loots', []))->delete();

            foreach (BaseNpc::query()->whereIn('id', data_get($result, 'created.base_npcs', []))->get() as $baseNpc) {
                Storage::disk('s3')->delete('img/npc/'.ltrim((string) $baseNpc->src, '/'));
                $baseNpc->delete();
            }

            foreach (data_get($before, 'maps', []) as $snapshot) {
                if ($result['map_bundle'] ?? false) {
                    GameMap::query()->whereKey($snapshot['id'])->getQuery()->update(Arr::except($snapshot, ['id']));
                } else {
                    GameMap::query()->findOrFail($snapshot['id'])->forceFill($snapshot)->save();
                }
            }

            if ($result['map_bundle'] ?? false) {
                GameMap::query()->whereKey($result['created']['maps'])->update(['parent_map_id' => null]);
            }

            foreach (GameMap::query()->whereIn('id', data_get($result, 'created.maps', []))->get() as $map) {
                Storage::disk('s3')->delete('img/locations/'.ltrim((string) $map->src, '/'));
                if ($map->thumbnail_src) {
                    Storage::disk('s3')->delete('img/locations/'.ltrim((string) $map->thumbnail_src, '/'));
                }
                $map->delete();
            }

            foreach (data_get($before, 'base_items', []) as $snapshot) {
                $this->restoreBaseItem($snapshot);
            }

            BaseItem::query()
                ->whereIn('id', data_get($result, 'created.base_items', []))
                ->get()
                ->each(fn (BaseItem $baseItem) => $baseItem->forceDelete());
        });

        if (data_get($changeSet->result, 'map_image_assets', []) !== []) {
            Storage::disk('s3')->delete($changeSet->result['map_image_assets']);
        }

        $changeSet->update([
            'status' => AiChangeSet::STATUS_REVERTED,
            'reverted_at' => now(),
            'revision' => $changeSet->revision + 1,
        ]);

        app(\App\Services\QuestSafety\RepairApplyGuard::class)->reverted($changeSet);

        return $changeSet->fresh();
    }

    /** @return array<int, array<string, mixed>> */
    public function list(User $user, ?string $world, int $limit): array
    {
        return $this->recent($world, $user->id, min(max($limit, 1), 50))
            ->map(fn (AiChangeSet $changeSet): array => $this->present($changeSet))
            ->all();
    }

    /**
     * Sort only identifiers so MySQL never puts large JSON payloads in its sort buffer.
     *
     * @return Collection<int, AiChangeSet>
     */
    public function recent(?string $world, ?int $userId, int $limit): Collection
    {
        $query = AiChangeSet::query()
            ->when($userId !== null, fn (Builder $query): Builder => $query->where('user_id', $userId))
            ->when($world, fn (Builder $query, string $value): Builder => $query->where('world', $value))
            ->orderByDesc('created_at')
            ->orderByDesc('id');
        $ids = $query->limit(min(max($limit, 1), 100))->pluck('id');
        $positions = array_flip($ids->all());

        return $query->reorder()
            ->whereKey($ids->all())
            ->select(['id', 'user_id', 'world', 'title', 'prompt', 'status', 'revision', 'operations', 'validation', 'result', 'applied_at', 'reverted_at', 'created_at'])
            ->with('user:id,name')
            ->get()
            ->sortBy(fn (AiChangeSet $changeSet): int => $positions[$changeSet->id])
            ->values();
    }

    /** @return array<string, mixed> */
    public function review(AiChangeSet $changeSet): array
    {
        $before = $changeSet->before_snapshot ?? [];
        $after = $changeSet->after_snapshot ?? [];
        $maps = [
            ...array_values($before['maps'] ?? []),
            ...array_values($after['maps'] ?? []),
            ...data_get($before, 'map_bundle.maps', []),
            ...data_get($after, 'map_bundle.maps', []),
        ];

        return [
            ...$this->present($changeSet),
            'user' => $changeSet->user?->only(['id', 'name']),
            'before_snapshot' => $before,
            'after_snapshot' => $after,
            'map_images' => collect($maps)->pluck('src')->filter()->unique()
                ->mapWithKeys(fn (string $src): array => [$src => \App\Facades\AssetUrl::map($src)])->all(),
        ];
    }

    public function present(AiChangeSet $changeSet): array
    {
        return [
            'id' => $changeSet->id,
            'world' => $changeSet->world,
            'title' => $changeSet->title,
            'prompt' => $changeSet->prompt,
            'status' => $changeSet->status,
            'revision' => $changeSet->revision,
            'operations' => $this->redactBinaryPayloads($changeSet->operations),
            'validation' => $changeSet->validation,
            'result' => $changeSet->result,
            'applied_at' => $changeSet->applied_at?->toIso8601String(),
            'reverted_at' => $changeSet->reverted_at?->toIso8601String(),
            'created_at' => $changeSet->created_at?->toIso8601String(),
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $operations
     * @return array{valid: bool, errors: array<int, string>, warnings: array<int, string>, map_bundle?: array<string, mixed>}
     */
    public function validateOperations(array $operations): array
    {
        $validator = Validator::make(['operations' => $operations], [
            'operations' => ['required', 'array', 'min:1', 'max:30'],
            'operations.*' => ['required', 'array'],
            'operations.*.type' => ['required', 'string', 'in:'.implode(',', self::OPERATION_TYPES)],
            'operations.*.key' => ['nullable', 'string', 'regex:/^[a-z0-9][a-z0-9_-]{0,63}$/'],
            'operations.*.data' => ['nullable', 'array'],
        ]);

        $errors = $validator->errors()->all();
        $warnings = [];
        $updatedLootPairs = [];

        if ($errors !== []) {
            return ['valid' => false, 'errors' => $errors, 'warnings' => $warnings];
        }

        try {
            $this->mobGroups->assertUngroupedSpatialEdits($operations);
        } catch (ValidationException $exception) {
            return ['valid' => false, 'errors' => $exception->validator->errors()->all(), 'warnings' => []];
        }

        if (in_array('create_npc_group', array_column($operations, 'type'), true)) {
            try {
                $plan = $this->mobGroups->plan($operations);
            } catch (ValidationException $exception) {
                return ['valid' => false, 'errors' => $exception->validator->errors()->all(), 'warnings' => []];
            }

            return ['valid' => true, 'errors' => [], 'warnings' => [], 'mob_groups' => $plan];
        }

        if (in_array('copy_map_bundle', array_column($operations, 'type'), true)) {
            if (count($operations) !== 1) {
                return ['valid' => false, 'errors' => ['copy_map_bundle wymaga osobnego szkicu.'], 'warnings' => []];
            }

            try {
                $plan = $this->mapBundles->plan(reset($operations)['data'] ?? []);
            } catch (ValidationException $exception) {
                return ['valid' => false, 'errors' => $exception->validator->errors()->all(), 'warnings' => []];
            }

            return [
                'valid' => true,
                'errors' => [],
                'warnings' => $plan['warnings'],
                'map_bundle' => $plan['summary'] + ['fingerprint' => $plan['fingerprint']],
            ];
        }

        if (in_array('replace_hotel_rooms', array_column($operations, 'type'), true)) {
            if (count($operations) !== 1) {
                return ['valid' => false, 'errors' => ['replace_hotel_rooms wymaga osobnego szkicu.'], 'warnings' => []];
            }
            $operation = reset($operations);
            $data = $operation['data'] ?? [];
            $validator = Validator::make($operation, [
                'hotel_id' => ['required', 'integer', 'min:1'],
                'data' => ['required', 'array:expected_room_ids,rooms'],
                'data.expected_room_ids' => ['present', 'array', 'list'],
                'data.expected_room_ids.*' => ['required', 'integer', 'min:1', 'distinct'],
            ]);
            $errors = $validator->errors()->all();
            $hotel = $validator->passes() ? Hotel::query()->find($operation['hotel_id']) : null;
            $currentRooms = [];
            if ($hotel === null) {
                $errors[] = 'hotel_id musi wskazywać istniejący hotel.';
            } else {
                $currentRooms = HotelRoom::query()->where('hotel_id', $hotel->id)->orderBy('id')->get()->map->getAttributes()->all();
                $expected = array_map('intval', $data['expected_room_ids']);
                sort($expected);
                if ($expected !== array_column($currentRooms, 'id')) {
                    $errors[] = 'Lista pokoi hotelu zmieniła się od przygotowania szkicu.';
                }
                $references = [];
                $this->validateHotelOperation(['name' => $hotel->name, 'currency' => $hotel->currency->value, 'period' => $hotel->period->value, 'rooms' => $data['rooms'] ?? null], [], [], $references, 'Wymiana pokoi', $errors, (int) $hotel->id);
            }

            return ['valid' => $errors === [], 'errors' => $errors, 'warnings' => [], 'hotel_room_fingerprint' => hash('sha256', $this->canonicalJson($currentRooms))];
        }

        $questKeys = [];
        $stepKeys = [];
        $dialogKeys = [];
        $itemKeys = [];
        $mapKeys = [];
        $baseNpcKeys = [];
        $plannedMaps = [];
        $hotelKeys = [];
        $shopKeys = [];
        $transitionKeys = [];
        $hotelDoorReferences = [];
        $deletedTransitionIds = [];
        $plannedShopPositions = [];
        $plannedBaseNpcLoots = [];
        $plannedTransitionTiles = [];
        $touchedTransitionIds = [];
        $movingLocationIds = $this->movingLocationIds($operations);
        $movingTransitionIds = $this->movingTransitionIds($operations);
        $touchedLocationIds = [];

        foreach ($operations as $index => $operation) {
            $type = $operation['type'];
            $data = $operation['data'] ?? [];
            $prefix = 'Operacja '.($index + 1);

            if (in_array($type, ['create_quest', 'create_dialog', 'create_base_item', 'clone_base_item', 'create_map', 'clone_map', 'create_hotel', 'create_shop', 'create_base_npc'], true)) {
                $key = $operation['key'] ?? null;
                if (! is_string($key) || $key === '') {
                    $errors[] = "{$prefix}: pole key jest wymagane dla {$type}.";

                    continue;
                }

                $bucket = match ($type) {
                    'create_quest' => $questKeys,
                    'create_dialog' => $dialogKeys,
                    'create_map', 'clone_map' => $mapKeys,
                    'create_hotel' => $hotelKeys,
                    'create_shop' => $shopKeys,
                    'create_base_npc' => $baseNpcKeys,
                    default => $itemKeys,
                };
                if (in_array($key, $bucket, true)) {
                    $errors[] = "{$prefix}: key [{$key}] występuje więcej niż raz.";
                }

                if ($type === 'create_quest') {
                    $questKeys[] = $key;
                } elseif ($type === 'create_dialog') {
                    $dialogKeys[] = $key;
                } elseif (in_array($type, ['create_base_item', 'clone_base_item'], true)) {
                    $itemKeys[] = $key;
                } elseif (in_array($type, ['create_map', 'clone_map'], true)) {
                    $mapKeys[] = $key;
                } elseif ($type === 'create_hotel') {
                    $hotelKeys[] = $key;
                } elseif ($type === 'create_shop') {
                    $shopKeys[] = $key;
                } else {
                    $baseNpcKeys[] = $key;
                }
            }

            if ($type === 'create_map') {
                $dimensions = $this->validateCreateMapOperation($data, $prefix, $errors);
                if ($dimensions !== null) {
                    $plannedMaps[(string) $operation['key']] = [...$dimensions, 'name' => (string) ($data['name'] ?? '')];
                }
            }

            if ($type === 'clone_map') {
                $validator = Validator::make($data, [
                    'name' => ['required', 'string', 'max:255'],
                    'source_map_id' => ['required', 'integer', 'min:1'],
                ]);
                foreach ($validator->errors()->all() as $error) {
                    $errors[] = "{$prefix}: {$error}";
                }
                if ($validator->passes()) {
                    $source = GameMap::query()->find($data['source_map_id']);
                    if ($source === null || ! $source->src || ! Storage::disk('s3')->exists('img/locations/'.ltrim($source->src, '/'))) {
                        $errors[] = "{$prefix}: mapa źródłowa musi istnieć w tym świecie i mieć dostępną grafikę.";
                    } else {
                        $plannedMaps[$operation['key']] = ['x' => (int) $source->x, 'y' => (int) $source->y, 'name' => $data['name']];
                    }
                }
            }

            if ($type === 'create_shop') {
                $this->validateCreateShopOperation($data, $itemKeys, $prefix, $errors);
            }

            if ($type === 'create_hotel') {
                $this->validateHotelOperation($data, $itemKeys, $transitionKeys, $hotelDoorReferences, $prefix, $errors);
            }

            if (in_array($type, ['create_dialog', 'replace_dialog', 'patch_dialog'], true)) {
                $this->validateHotelNodeReferences($data, $hotelKeys, $prefix, $errors);
                $this->validateShopNodeReferences($operation, $shopKeys, $prefix, $errors);
            }

            if ($type === 'update_map_image') {
                $map = is_int($operation['map_id'] ?? null) ? GameMap::query()->find($operation['map_id']) : null;
                $imageInfo = $this->decodedImageInfo($data['image_data_uri'] ?? null, ['image/png', 'image/jpeg']);
                if ($map === null || $imageInfo !== [(int) $map->x * 32, (int) $map->y * 32]) {
                    $errors[] = "{$prefix}: podaj istniejący map_id i PNG/JPEG o dokładnych wymiarach mapy.";
                }
                if (! is_string($data['expected_src'] ?? null) || $map?->src !== $data['expected_src']) {
                    $errors[] = "{$prefix}: expected_src musi odpowiadać aktualnej grafice mapy.";
                }
                if (array_diff(array_keys($data), ['image_data_uri', 'expected_src']) !== []) {
                    $errors[] = "{$prefix}: nieobsługiwane pola aktualizacji grafiki.";
                }
            }

            if ($type === 'rename_map') {
                $validator = Validator::make($operation, [
                    'map_id' => ['required', 'integer', 'min:1'],
                    'data' => ['required', 'array:name,expected_name'],
                    'data.name' => ['required', 'string', 'max:255'],
                    'data.expected_name' => ['sometimes', 'required', 'string', 'max:255'],
                ]);
                foreach ($validator->errors()->all() as $error) {
                    $errors[] = "{$prefix}: {$error}";
                }
                if ($validator->passes()) {
                    $map = GameMap::query()->find($operation['map_id']);
                    if ($map === null) {
                        $errors[] = "{$prefix}: map_id nie wskazuje istniejącej mapy w tym świecie.";
                    } elseif (isset($data['expected_name']) && $map->name !== $data['expected_name']) {
                        $errors[] = "{$prefix}: aktualna nazwa mapy różni się od expected_name.";
                    }
                }
            }

            if ($type === 'update_map_collisions') {
                $this->validateMapCollisionOperation($operation, $plannedMaps, $prefix, $errors);
            }

            if ($type === 'create_base_npc') {
                $this->validateCreateBaseNpcOperation($data, $prefix, $errors);
            }

            if ($type === 'update_base_npc') {
                $this->validateBaseNpcLootSettings($operation, $prefix, $errors);
            }

            if ($type === 'rename_base_npc') {
                $validator = Validator::make($operation, [
                    'base_npc_id' => ['required', 'integer', 'min:1'],
                    'data' => ['required', 'array:name,expected_name'],
                    'data.name' => ['required', 'string', 'max:255'],
                    'data.expected_name' => ['required', 'string', 'max:255'],
                ]);
                foreach ($validator->errors()->all() as $error) {
                    $errors[] = "{$prefix}: {$error}";
                }
                if ($validator->passes()) {
                    $baseNpc = BaseNpc::query()->find($operation['base_npc_id']);
                    if ($baseNpc === null) {
                        $errors[] = "{$prefix}: base_npc_id nie wskazuje istniejącego BaseNPC.";
                    } elseif ($baseNpc->name !== $data['expected_name']) {
                        $errors[] = "{$prefix}: aktualna nazwa BaseNPC różni się od expected_name.";
                    }
                }
            }

            if ($type === 'create_quest') {
                $this->validateQuestOperation($data, $prefix, (string) ($operation['key'] ?? ''), $stepKeys, $errors);
            }

            if ($type === 'patch_quest') {
                $this->validateQuestPatchOperation($operation, $prefix, $errors);
            }

            if (in_array($type, ['create_dialog', 'replace_dialog'], true)) {
                if ($type === 'replace_dialog' && ! Dialog::query()->whereKey($operation['dialog_id'] ?? null)->exists()) {
                    $errors[] = "{$prefix}: dialog_id nie wskazuje istniejącego dialogu.";
                }

                $this->validateDialogGraph($data, $prefix, $errors);
            }

            if ($type === 'patch_dialog') {
                $dialog = Dialog::query()->find($operation['dialog_id'] ?? null);
                if ($dialog === null) {
                    $errors[] = "{$prefix}: dialog_id nie wskazuje istniejącego dialogu.";
                } else {
                    $this->validateDialogPatch($dialog, $data, $prefix, $errors);
                }
            }

            if ($type === 'assign_dialog_to_npc') {
                if (! Npc::query()->whereKey($operation['npc_id'] ?? null)->exists()) {
                    $errors[] = "{$prefix}: npc_id nie wskazuje istniejącego NPC.";
                }

                $this->validateDialogReference($operation, $dialogKeys, $prefix, $errors);
            }

            if (in_array($type, ['move_npc_location', 'remove_npc_location'], true)) {
                $this->validateNpcLocationMove($operation, $movingLocationIds, $movingTransitionIds, $plannedTransitionTiles, $touchedLocationIds, $prefix, $errors);
            }

            if ($type === 'place_npc') {
                $this->validateBaseNpcReference($operation, $baseNpcKeys, $prefix, $errors);

                $locations = $operation['locations'] ?? [];
                if (! is_array($locations) || $locations === []) {
                    $errors[] = "{$prefix}: podaj co najmniej jedną lokalizację NPC.";
                } else {
                    foreach ($locations as $locationIndex => $location) {
                        $map = $this->mapDimensionsFromReference($location, $plannedMaps);
                        if ($map === null) {
                            $errors[] = "{$prefix}: lokalizacja ".($locationIndex + 1).' wskazuje nieistniejącą mapę.';

                            continue;
                        }

                        $x = filter_var($location['x'] ?? null, FILTER_VALIDATE_INT);
                        $y = filter_var($location['y'] ?? null, FILTER_VALIDATE_INT);
                        if ($x === false || $y === false || $x < 0 || $y < 0 || $x >= $map['x'] || $y >= $map['y']) {
                            $errors[] = "{$prefix}: lokalizacja ".($locationIndex + 1)." wykracza poza mapę [{$map['name']}].";
                        }
                    }
                }

                if (isset($operation['dialog_id']) || isset($operation['dialog_key'])) {
                    $this->validateDialogReference($operation, $dialogKeys, $prefix, $errors);
                }
            }

            if (in_array($type, ['create_base_item', 'clone_base_item', 'update_base_item'], true)) {
                $this->validateBaseItemOperation($operation, $prefix, $errors);
            }

            if ($type === 'attach_item_to_shop') {
                $this->validateShopItemOperation($operation, $itemKeys, $shopKeys, $plannedShopPositions, $prefix, $errors);
            }

            if ($type === 'attach_item_to_base_npc_loot') {
                $this->validateBaseNpcLootOperation($operation, $itemKeys, $baseNpcKeys, $plannedBaseNpcLoots, $prefix, $errors);
            }

            if ($type === 'update_base_npc_loot') {
                $this->validateBaseNpcLootUpdate($operation, $updatedLootPairs, $prefix, $errors);
            }

            if (in_array($type, ['create_map_transition', 'update_map_transition', 'delete_map_transition'], true)) {
                $this->validateMapTransitionOperation(
                    $operation,
                    $itemKeys,
                    $plannedMaps,
                    $plannedTransitionTiles,
                    $touchedTransitionIds,
                    $movingLocationIds,
                    $movingTransitionIds,
                    $prefix,
                    $errors,
                );
            }

            if ($type === 'create_map_transition' && isset($operation['key'])) {
                if (in_array($operation['key'], $transitionKeys, true)) {
                    $errors[] = "{$prefix}: key przejścia występuje więcej niż raz.";
                }
                $transitionKeys[] = $operation['key'];
            }
            if ($type === 'delete_map_transition' && isset($operation['transition_id'])) {
                $deletedTransitionIds[] = 'id:'.$operation['transition_id'];
            }

            $this->validateExistingItemReferences($operation, $prefix, $errors);
        }

        if ($errors === []) {
            $this->validateNpcPlacementReachability($operations, $errors, $warnings);
        }

        if (array_intersect($deletedTransitionIds, $hotelDoorReferences) !== []) {
            $errors[] = 'Przejście przypisane do pokoju nie może zostać usunięte w tym samym szkicu.';
        }

        foreach ($this->placeholderReferences($operations, '@quest:') as $reference) {
            if (! in_array($reference, $questKeys, true)) {
                $errors[] = "Nieznany tymczasowy quest [{$reference}].";
            }
        }

        foreach ($this->placeholderReferences($operations, '@step:') as $reference) {
            if (! in_array($reference, $stepKeys, true)) {
                $errors[] = "Nieznany tymczasowy krok questa [{$reference}].";
            }
        }

        foreach ($this->placeholderReferences($operations, '@item:') as $reference) {
            if (! in_array($reference, $itemKeys, true)) {
                $errors[] = "Nieznany tymczasowy item [{$reference}].";
            }
        }

        $warnings[] = 'Nowa mapa i nowy BaseNPC wymagają jawnie dostarczonej grafiki. Commit nie generuje ani nie zgaduje assetów.';

        return [
            'valid' => $errors === [],
            'errors' => array_values(array_unique($errors)),
            'warnings' => $warnings,
        ];
    }

    /** @param array<int, string> $stepKeys @param array<int, string> $errors */
    private function validateQuestOperation(array $data, string $prefix, string $questKey, array &$stepKeys, array &$errors): void
    {
        $unknownFields = array_values(array_diff(array_keys($data), ['name', 'steps']));
        if ($unknownFields !== []) {
            $errors[] = "{$prefix}: nieobsługiwane pola questa: ".implode(', ', $unknownFields).'.';
        }

        if (! is_string($data['name'] ?? null) || trim($data['name']) === '') {
            $errors[] = "{$prefix}: quest musi mieć nazwę.";
        }

        if (! is_array($data['steps'] ?? null) || $data['steps'] === []) {
            $errors[] = "{$prefix}: quest musi mieć co najmniej jeden krok.";

            return;
        }

        $localStepKeys = [];
        foreach ($data['steps'] as $stepIndex => $step) {
            if (! is_array($step)) {
                $errors[] = "{$prefix}: krok ".($stepIndex + 1).' musi być obiektem.';

                continue;
            }

            $unknownStepFields = array_values(array_diff(array_keys($step), [
                'key',
                'name',
                'description',
                'visible_in_quest_list',
                'auto_progress',
                'auto_advance_next_day',
                'auto_advance_to_step_key',
            ]));
            if ($unknownStepFields !== []) {
                $errors[] = "{$prefix}: krok ".($stepIndex + 1).' ma nieobsługiwane pola: '.implode(', ', $unknownStepFields).'.';
            }

            $key = $step['key'] ?? null;
            if (! is_string($key) || preg_match('/^[a-z0-9][a-z0-9_-]{0,63}$/', $key) !== 1) {
                $errors[] = "{$prefix}: krok ".($stepIndex + 1).' musi mieć poprawny key.';
            } elseif (in_array($key, $localStepKeys, true)) {
                $errors[] = "{$prefix}: key kroku [{$key}] występuje więcej niż raz w queście.";
            } else {
                $localStepKeys[] = $key;
                $stepKeys[] = $questKey.':'.$key;
            }

            if (! is_string($step['name'] ?? null) || trim($step['name']) === '') {
                $errors[] = "{$prefix}: krok ".($stepIndex + 1).' musi mieć nazwę.';
            }

            if (! is_string($step['description'] ?? null)) {
                $errors[] = "{$prefix}: krok ".($stepIndex + 1).' musi mieć opis.';
            }

            if (array_key_exists('visible_in_quest_list', $step) && ! is_bool($step['visible_in_quest_list'])) {
                $errors[] = "{$prefix}: visible_in_quest_list kroku ".($stepIndex + 1).' musi być wartością logiczną.';
            }

            if (array_key_exists('auto_advance_next_day', $step) && ! is_bool($step['auto_advance_next_day'])) {
                $errors[] = "{$prefix}: auto_advance_next_day kroku ".($stepIndex + 1).' musi być wartością logiczną.';
            }

            if (array_key_exists('auto_progress', $step) && $step['auto_progress'] !== null) {
                $this->validateQuestStepAutoProgress($step['auto_progress'], "{$prefix}, krok ".($stepIndex + 1), $errors);
            }

            if (($step['auto_progress'] ?? null) !== null && ($step['auto_advance_next_day'] ?? false)) {
                $errors[] = "{$prefix}: krok ".($stepIndex + 1).' nie może jednocześnie używać auto_progress i auto_advance_next_day.';
            }
        }

        foreach ($data['steps'] as $stepIndex => $step) {
            if (! is_array($step) || ! array_key_exists('auto_advance_to_step_key', $step)) {
                continue;
            }

            $targetKey = $step['auto_advance_to_step_key'];
            if (! ($step['auto_advance_next_day'] ?? false)) {
                $errors[] = "{$prefix}: auto_advance_to_step_key wymaga auto_advance_next_day w kroku ".($stepIndex + 1).'.';
            }

            if ($targetKey !== null && (! is_string($targetKey) || ! in_array($targetKey, $localStepKeys, true))) {
                $errors[] = "{$prefix}: auto_advance_to_step_key kroku ".($stepIndex + 1).' wskazuje nieistniejący krok tego questa.';
            }
        }
    }

    /** @param array<int, string> $errors */
    private function validateQuestPatchOperation(array $operation, string $prefix, array &$errors): void
    {
        $quest = Quest::query()->with('steps.autoProgress')->find($operation['quest_id'] ?? null);
        if ($quest === null) {
            $errors[] = "{$prefix}: quest_id nie wskazuje istniejącego questa.";

            return;
        }

        $data = $operation['data'] ?? [];
        $unknownFields = array_values(array_diff(array_keys($data), ['name', 'steps']));
        if ($unknownFields !== []) {
            $errors[] = "{$prefix}: nieobsługiwane pola patcha questa: ".implode(', ', $unknownFields).'.';
        }

        if ($data === [] || (array_keys($data) === ['steps'] && ($data['steps'] ?? []) === [])) {
            $errors[] = "{$prefix}: patch questa nie zawiera żadnych zmian.";
        }

        if (array_key_exists('name', $data) && (! is_string($data['name']) || trim($data['name']) === '')) {
            $errors[] = "{$prefix}: nazwa questa nie może być pusta.";
        }

        if (array_key_exists('steps', $data) && ! is_array($data['steps'])) {
            $errors[] = "{$prefix}: data.steps musi być tablicą.";

            return;
        }

        $questStepIds = $quest->steps->pluck('id')->map(fn ($id): int => (int) $id)->all();
        $seenStepIds = [];
        foreach ($data['steps'] ?? [] as $stepIndex => $step) {
            if (! is_array($step)) {
                $errors[] = "{$prefix}: patch kroku ".($stepIndex + 1).' musi być obiektem.';

                continue;
            }

            $unknownStepFields = array_values(array_diff(array_keys($step), [
                'step_id',
                'name',
                'description',
                'visible_in_quest_list',
                'auto_progress',
                'auto_advance_next_day',
                'auto_advance_to_step_id',
            ]));
            if ($unknownStepFields !== []) {
                $errors[] = "{$prefix}: patch kroku ".($stepIndex + 1).' ma nieobsługiwane pola: '.implode(', ', $unknownStepFields).'.';
            }

            $stepId = filter_var($step['step_id'] ?? null, FILTER_VALIDATE_INT);
            if ($stepId === false || ! in_array($stepId, $questStepIds, true)) {
                $errors[] = "{$prefix}: step_id patcha ".($stepIndex + 1).' nie należy do wskazanego questa.';

                continue;
            }

            if (in_array($stepId, $seenStepIds, true)) {
                $errors[] = "{$prefix}: krok [{$stepId}] jest patchowany więcej niż raz.";
            }
            $seenStepIds[] = $stepId;
            $existingStep = $quest->steps->firstWhere('id', $stepId);

            if (count($step) === 1) {
                $errors[] = "{$prefix}: patch kroku [{$stepId}] nie zawiera żadnych zmian.";
            }

            if (array_key_exists('name', $step) && (! is_string($step['name']) || trim($step['name']) === '')) {
                $errors[] = "{$prefix}: nazwa kroku [{$stepId}] nie może być pusta.";
            }

            if (array_key_exists('description', $step) && $step['description'] !== null && ! is_string($step['description'])) {
                $errors[] = "{$prefix}: description kroku [{$stepId}] musi być tekstem albo null.";
            }

            foreach (['visible_in_quest_list', 'auto_advance_next_day'] as $booleanField) {
                if (array_key_exists($booleanField, $step) && ! is_bool($step[$booleanField])) {
                    $errors[] = "{$prefix}: {$booleanField} kroku [{$stepId}] musi być wartością logiczną.";
                }
            }

            if (array_key_exists('auto_progress', $step) && $step['auto_progress'] !== null) {
                $this->validateQuestStepAutoProgress($step['auto_progress'], "{$prefix}, krok [{$stepId}]", $errors);
            }

            $effectiveAutoProgress = array_key_exists('auto_progress', $step)
                ? $step['auto_progress']
                : $existingStep?->autoProgress;
            $effectiveNextDay = array_key_exists('auto_advance_next_day', $step)
                ? $step['auto_advance_next_day']
                : (bool) $existingStep?->auto_advance_next_day;
            if ($effectiveAutoProgress !== null && $effectiveNextDay) {
                $errors[] = "{$prefix}: krok [{$stepId}] nie może jednocześnie używać auto_progress i auto_advance_next_day.";
            }

            if (array_key_exists('auto_advance_to_step_id', $step)) {
                $targetStepId = $step['auto_advance_to_step_id'];
                if (! $effectiveNextDay) {
                    $errors[] = "{$prefix}: auto_advance_to_step_id wymaga auto_advance_next_day w kroku [{$stepId}].";
                }
                if ($targetStepId !== null && (! is_int($targetStepId) || ! in_array($targetStepId, $questStepIds, true))) {
                    $errors[] = "{$prefix}: auto_advance_to_step_id kroku [{$stepId}] nie należy do wskazanego questa.";
                }
            }
        }
    }

    /** @param array<int, string> $errors */
    private function validateQuestStepAutoProgress(mixed $autoProgress, string $prefix, array &$errors): void
    {
        if (! is_array($autoProgress)) {
            $errors[] = "{$prefix}: auto_progress musi być obiektem albo null.";

            return;
        }

        $unknownFields = array_values(array_diff(array_keys($autoProgress), ['type', 'time_seconds', 'mobs']));
        if ($unknownFields !== []) {
            $errors[] = "{$prefix}: auto_progress ma nieobsługiwane pola: ".implode(', ', $unknownFields).'.';
        }

        $type = $autoProgress['type'] ?? null;
        if (! in_array($type, ['time', 'mobs'], true)) {
            $errors[] = "{$prefix}: auto_progress.type musi mieć wartość time albo mobs.";

            return;
        }

        if ($type === 'time') {
            if (! is_int($autoProgress['time_seconds'] ?? null) || $autoProgress['time_seconds'] < 1) {
                $errors[] = "{$prefix}: auto_progress.time_seconds musi być dodatnią liczbą całkowitą.";
            }
            if (($autoProgress['mobs'] ?? []) !== []) {
                $errors[] = "{$prefix}: auto_progress typu time nie może zawierać celów mobs.";
            }

            return;
        }

        if (array_key_exists('time_seconds', $autoProgress) && $autoProgress['time_seconds'] !== null) {
            $errors[] = "{$prefix}: auto_progress typu mobs nie może zawierać time_seconds.";
        }

        $mobs = $autoProgress['mobs'] ?? null;
        if (! is_array($mobs) || $mobs === []) {
            $errors[] = "{$prefix}: auto_progress typu mobs wymaga co najmniej jednego celu.";

            return;
        }

        $seenTargets = [];
        foreach ($mobs as $mobIndex => $mob) {
            if (! is_array($mob)) {
                $errors[] = "{$prefix}: cel ".($mobIndex + 1).' musi być obiektem.';

                continue;
            }

            $unknownMobFields = array_values(array_diff(array_keys($mob), ['type', 'base_npc_id', 'mob_species_id', 'quantity']));
            if ($unknownMobFields !== []) {
                $errors[] = "{$prefix}: cel ".($mobIndex + 1).' ma nieobsługiwane pola: '.implode(', ', $unknownMobFields).'.';
            }

            $targetType = $mob['type'] ?? null;
            if (! in_array($targetType, ['base_npc', 'mob_species'], true)) {
                $errors[] = "{$prefix}: cel ".($mobIndex + 1).' musi mieć type base_npc albo mob_species.';

                continue;
            }

            if (! is_int($mob['quantity'] ?? null) || $mob['quantity'] < 1) {
                $errors[] = "{$prefix}: quantity celu ".($mobIndex + 1).' musi być dodatnią liczbą całkowitą.';
            }

            $targetIdField = $targetType === 'base_npc' ? 'base_npc_id' : 'mob_species_id';
            $otherIdField = $targetType === 'base_npc' ? 'mob_species_id' : 'base_npc_id';
            $targetId = $mob[$targetIdField] ?? null;
            if (! is_int($targetId) || $targetId < 1) {
                $errors[] = "{$prefix}: cel ".($mobIndex + 1)." wymaga poprawnego {$targetIdField}.";
            } elseif ($targetType === 'base_npc' && ! BaseNpc::query()->whereKey($targetId)->exists()) {
                $errors[] = "{$prefix}: BaseNPC [{$targetId}] z celu ".($mobIndex + 1).' nie istnieje.';
            } elseif ($targetType === 'mob_species' && ! MobSpecies::query()->whereKey($targetId)->exists()) {
                $errors[] = "{$prefix}: MobSpecies [{$targetId}] z celu ".($mobIndex + 1).' nie istnieje.';
            }

            if (array_key_exists($otherIdField, $mob) && $mob[$otherIdField] !== null) {
                $errors[] = "{$prefix}: cel ".($mobIndex + 1)." typu {$targetType} nie może zawierać {$otherIdField}.";
            }

            $targetKey = $targetType.':'.$targetId;
            if (in_array($targetKey, $seenTargets, true)) {
                $errors[] = "{$prefix}: cel [{$targetKey}] występuje więcej niż raz.";
            }
            $seenTargets[] = $targetKey;
        }
    }

    /** @param array<int, string> $errors */
    private function validateDialogGraph(array $data, string $prefix, array &$errors): void
    {
        if (! is_string($data['name'] ?? null) || trim($data['name']) === '') {
            $errors[] = "{$prefix}: dialog musi mieć nazwę.";
        }

        $nodes = $data['nodes'] ?? null;
        if (! is_array($nodes) || $nodes === []) {
            $errors[] = "{$prefix}: dialog musi mieć co najmniej jeden węzeł.";

            return;
        }

        $nodeKeys = [];
        $optionKeys = [];

        foreach ($nodes as $nodeIndex => $node) {
            $nodeKey = $node['key'] ?? null;
            if (! is_string($nodeKey) || preg_match('/^[a-z0-9][a-z0-9_-]{0,63}$/', $nodeKey) !== 1) {
                $errors[] = "{$prefix}: węzeł ".($nodeIndex + 1).' musi mieć poprawny key.';

                continue;
            }

            if (in_array($nodeKey, $nodeKeys, true)) {
                $errors[] = "{$prefix}: key węzła [{$nodeKey}] występuje więcej niż raz.";
            }
            $nodeKeys[] = $nodeKey;

            $this->validateDialogContent($node['content'] ?? null, "{$prefix}: węzeł [{$nodeKey}]", $errors);
            $this->validateDialogRewardBinding($node['additional_actions'] ?? null, "{$prefix}: węzeł [{$nodeKey}]", $errors);
            $this->validateDialogEffects($node['action_data']['effects'] ?? null, ($node['type'] ?? 'special') === 'special', "{$prefix}: węzeł [{$nodeKey}]", $errors);

            if (($node['type'] ?? null) === 'profession') {
                $this->validateProfessionLabels(
                    array_map(fn (array $option): mixed => $option['label'] ?? null, $node['options'] ?? []),
                    "{$prefix}: węzeł [{$nodeKey}]",
                    $errors,
                );
            }

            foreach ($node['options'] ?? [] as $optionIndex => $option) {
                $this->validateDialogRewardBinding($option['additional_actions'] ?? null, "{$prefix}: opcja ".($optionIndex + 1), $errors);
                $optionKey = $option['key'] ?? null;
                if (! is_string($optionKey) || preg_match('/^[a-z0-9][a-z0-9_-]{0,63}$/', $optionKey) !== 1) {
                    $errors[] = "{$prefix}: opcja ".($optionIndex + 1)." węzła [{$nodeKey}] musi mieć poprawny key.";

                    continue;
                }

                $compoundKey = $nodeKey.':'.$optionKey;
                if (in_array($compoundKey, $optionKeys, true)) {
                    $errors[] = "{$prefix}: opcja [{$compoundKey}] występuje więcej niż raz.";
                }
                $optionKeys[] = $compoundKey;

                if (! is_string($option['label'] ?? null) || trim($option['label']) === '') {
                    $errors[] = "{$prefix}: opcja [{$compoundKey}] musi mieć etykietę.";
                }
            }
        }

        foreach ($data['edges'] ?? [] as $edgeIndex => $edge) {
            $target = $edge['target_node_key'] ?? null;
            if (! is_string($target) || ! in_array($target, $nodeKeys, true)) {
                $errors[] = "{$prefix}: połączenie ".($edgeIndex + 1).' ma nieprawidłowy target_node_key.';
            }

            $sourceNode = $edge['source_node_key'] ?? null;
            if ($sourceNode !== null && (! is_string($sourceNode) || ! in_array($sourceNode, $nodeKeys, true))) {
                $errors[] = "{$prefix}: połączenie ".($edgeIndex + 1).' ma nieprawidłowy source_node_key.';
            }

            if (isset($edge['source_option_key'])) {
                $compoundKey = $sourceNode.':'.$edge['source_option_key'];
                if (! in_array($compoundKey, $optionKeys, true)) {
                    $errors[] = "{$prefix}: połączenie ".($edgeIndex + 1).' wskazuje nieistniejącą opcję.';
                }
            }
        }
    }

    /** @param array<int, string> $errors */
    private function validateDialogPatch(Dialog $dialog, array $data, string $prefix, array &$errors): void
    {
        $nodeKeys = [];
        $optionKeys = [];
        $dialogNodeTypes = $dialog->nodes()->pluck('type', 'id');
        $dialogNodeIds = $dialogNodeTypes->keys()->map(fn ($id): int => (int) $id)->all();
        $storedOptions = DialogNodeOption::query()
            ->whereIn('node_id', $dialogNodeIds)
            ->get(['id', 'node_id', 'label'])
            ->keyBy('id');
        $dialogOptionIds = $storedOptions->keys()->map(fn ($id): int => (int) $id)->all();
        $removedNodes = array_map('intval', $data['delete_node_ids'] ?? []);
        $removedOptions = array_map('intval', $data['delete_option_ids'] ?? []);
        $remainingLabels = $storedOptions->except($removedOptions)->groupBy('node_id')
            ->map(fn ($options): array => $options->pluck('label', 'id')->all());
        $professionEdits = [];
        foreach ($storedOptions->only($removedOptions) as $option) {
            $nodeId = (int) $option->node_id;
            if ($dialogNodeTypes->get($nodeId) === 'profession' && ! in_array($nodeId, $removedNodes, true)) {
                $professionEdits[$nodeId] = $remainingLabels->get($nodeId, []);
            }
        }
        $dialogEdgeIds = $dialog->edges()->pluck('id')->map(fn ($id): int => (int) $id)->all();

        foreach ($data['nodes'] ?? [] as $nodeIndex => $node) {
            $nodeId = isset($node['id']) && is_numeric($node['id']) ? (int) $node['id'] : null;
            $nodeKey = $node['key'] ?? null;

            if ($nodeId === null && (! is_string($nodeKey) || preg_match('/^[a-z0-9][a-z0-9_-]{0,63}$/', $nodeKey) !== 1)) {
                $errors[] = "{$prefix}: węzeł ".($nodeIndex + 1).' musi wskazywać istniejące id albo mieć poprawny key.';

                continue;
            }

            if ($nodeId !== null && ! in_array($nodeId, $dialogNodeIds, true)) {
                $errors[] = "{$prefix}: węzeł [{$nodeId}] nie należy do tego dialogu.";
            }

            $this->validateDialogContent($node['content'] ?? null, "{$prefix}: węzeł ".($nodeIndex + 1), $errors);
            $this->validateDialogRewardBinding($node['additional_actions'] ?? null, "{$prefix}: węzeł ".($nodeIndex + 1), $errors);
            $nodeType = $node['type'] ?? ($nodeId === null ? 'special' : $dialogNodeTypes->get($nodeId));
            $this->validateDialogEffects($node['action_data']['effects'] ?? null, $nodeType === 'special', "{$prefix}: węzeł ".($nodeIndex + 1), $errors);

            if ($nodeType === 'profession' && ($nodeId === null || isset($node['type']) || ! empty($node['options']))) {
                $nodeRef = $nodeId ?? $nodeKey;
                $professionEdits[$nodeRef] ??= $remainingLabels->get($nodeId, []);
                foreach ($node['options'] ?? [] as $option) {
                    if (isset($option['id'])) {
                        if (array_key_exists('label', $option)) {
                            $professionEdits[$nodeRef][(int) $option['id']] = $option['label'];
                        }
                    } else {
                        $professionEdits[$nodeRef]['new:'.($option['key'] ?? count($professionEdits[$nodeRef]))] = $option['label'] ?? null;
                    }
                }
            } elseif ($nodeId !== null && $nodeType !== 'profession') {
                unset($professionEdits[$nodeId]);
            }

            if (is_string($nodeKey)) {
                if (in_array($nodeKey, $nodeKeys, true)) {
                    $errors[] = "{$prefix}: key węzła [{$nodeKey}] występuje więcej niż raz.";
                }
                $nodeKeys[] = $nodeKey;
            }

            foreach ($node['options'] ?? [] as $optionIndex => $option) {
                $this->validateDialogRewardBinding($option['additional_actions'] ?? null, "{$prefix}: opcja ".($optionIndex + 1), $errors);
                $optionId = isset($option['id']) && is_numeric($option['id']) ? (int) $option['id'] : null;
                $optionKey = $option['key'] ?? null;

                if ($optionId === null && (! is_string($optionKey) || preg_match('/^[a-z0-9][a-z0-9_-]{0,63}$/', $optionKey) !== 1)) {
                    $errors[] = "{$prefix}: opcja ".($optionIndex + 1).' musi wskazywać istniejące id albo mieć poprawny key.';

                    continue;
                }

                if ($optionId !== null && ($nodeId === null || (int) $storedOptions->get($optionId)?->node_id !== $nodeId
                    || in_array($optionId, $removedOptions, true))) {
                    $errors[] = "{$prefix}: opcja [{$optionId}] nie należy do tego węzła albo jest usuwana.";
                }

                if ($optionId === null && (! is_string($option['label'] ?? null) || trim($option['label']) === '')) {
                    $errors[] = "{$prefix}: nowa opcja [{$optionKey}] musi mieć etykietę.";
                }

                if (is_string($optionKey)) {
                    $compoundKey = ($nodeKey ?? 'node-'.$nodeId).':'.$optionKey;
                    if (in_array($compoundKey, $optionKeys, true)) {
                        $errors[] = "{$prefix}: key opcji [{$compoundKey}] występuje więcej niż raz.";
                    }
                    $optionKeys[] = $compoundKey;
                }
            }
        }

        foreach ($professionEdits as $nodeRef => $labels) {
            $this->validateProfessionLabels($labels, "{$prefix}: węzeł [{$nodeRef}]", $errors);
        }

        foreach ($data['edges'] ?? [] as $edgeIndex => $edge) {
            $edgeId = isset($edge['id']) && is_numeric($edge['id']) ? (int) $edge['id'] : null;
            if ($edgeId !== null && ! in_array($edgeId, $dialogEdgeIds, true)) {
                $errors[] = "{$prefix}: połączenie [{$edgeId}] nie należy do tego dialogu.";
            }

            if ($edgeId === null && ! isset($edge['target_node_id']) && ! isset($edge['target_node_key'])) {
                $errors[] = "{$prefix}: nowe połączenie ".($edgeIndex + 1).' musi mieć target_node_id albo target_node_key.';
            }

            foreach (['source_node_id', 'target_node_id'] as $field) {
                if (isset($edge[$field]) && ! in_array((int) $edge[$field], $dialogNodeIds, true)) {
                    $errors[] = "{$prefix}: {$field} połączenia ".($edgeIndex + 1).' nie należy do tego dialogu.';
                }
            }

            if (isset($edge['source_option_id']) && ! in_array((int) $edge['source_option_id'], $dialogOptionIds, true)) {
                $errors[] = "{$prefix}: source_option_id połączenia ".($edgeIndex + 1).' nie należy do tego dialogu.';
            }
        }

        foreach (($data['delete_node_ids'] ?? []) as $id) {
            if (! in_array((int) $id, $dialogNodeIds, true)) {
                $errors[] = "{$prefix}: usuwany węzeł [{$id}] nie należy do tego dialogu.";
            }
        }

        foreach (($data['delete_option_ids'] ?? []) as $id) {
            if (! in_array((int) $id, $dialogOptionIds, true)) {
                $errors[] = "{$prefix}: usuwana opcja [{$id}] nie należy do tego dialogu.";
            }
        }

        foreach (($data['delete_edge_ids'] ?? []) as $id) {
            if (! in_array((int) $id, $dialogEdgeIds, true)) {
                $errors[] = "{$prefix}: usuwane połączenie [{$id}] nie należy do tego dialogu.";
            }
        }

        if (($data['nodes'] ?? []) === [] && ($data['edges'] ?? []) === []
            && ($data['delete_node_ids'] ?? []) === [] && ($data['delete_option_ids'] ?? []) === []
            && ($data['delete_edge_ids'] ?? []) === [] && ! array_key_exists('name', $data)) {
            $errors[] = "{$prefix}: patch dialogu nie zawiera żadnych zmian.";
        }
    }

    /** @param  list<string>  $errors */
    private function validateProfessionLabels(array $labels, string $prefix, array &$errors): void
    {
        $codes = Profession::valuesToList();
        $labels = array_values($labels);
        if (count($labels) !== count($codes)
            || array_filter($labels, fn (mixed $label): bool => in_array($label, $codes, true)) !== $labels
            || count(array_unique($labels)) !== count($codes)) {
            $errors[] = "{$prefix}: węzeł profesji wymaga po jednej opcji z dokładną etykietą: ".implode(', ', $codes).'.';
        }
    }

    /** @param array<int, string> $errors */
    private function validateDialogRewardBinding(mixed $actions, string $prefix, array &$errors): void
    {
        if (is_array($actions) && array_key_exists('addStamina', $actions)
            && ! DialogNodeAdditionalActionsValidator::hasValidStaminaAction($actions['addStamina'])) {
            $errors[] = $prefix.': '.DialogNodeAdditionalActionsValidator::STAMINA_ERROR;
        }

        $reward = $actions['addItems'] ?? null;
        if (is_array($reward) && ! DialogNodeAdditionalActionsValidator::hasValidItemBindings($reward)) {
            $errors[] = $prefix.': '.DialogNodeAdditionalActionsValidator::ITEM_BINDINGS_ERROR;
        }
    }

    /** @param array<int, string> $errors */
    private function validateDialogContent(mixed $content, string $prefix, array &$errors): void
    {
        (new DialogCounterReferences)->validate('content', $content, function (string $message) use ($prefix, &$errors): void {
            $errors[] = "{$prefix}: {$message}";
        });
    }

    /** @param array<int, string> $errors */
    private function validateDialogEffects(mixed $effects, bool $canDisplayEffects, string $prefix, array &$errors): void
    {
        if ($effects === null) {
            return;
        }

        $validator = Validator::make(['effects' => $effects], DialogNodeEffectRules::for('effects', $canDisplayEffects));
        foreach ($validator->errors()->all() as $message) {
            $errors[] = "{$prefix}: {$message}";
        }
    }

    /** @param array<int, string> $dialogKeys @param array<int, string> $errors */
    private function validateDialogReference(array $operation, array $dialogKeys, string $prefix, array &$errors): void
    {
        $dialogId = $operation['dialog_id'] ?? null;
        $dialogKey = $operation['dialog_key'] ?? null;

        if ($dialogId !== null && Dialog::query()->whereKey($dialogId)->exists()) {
            return;
        }

        if (is_string($dialogKey) && in_array($dialogKey, $dialogKeys, true)) {
            return;
        }

        $errors[] = "{$prefix}: podaj istniejący dialog_id albo dialog_key tworzony w tym samym commicie.";
    }

    /**
     * @param  array<int, string>  $errors
     * @return array{x: int, y: int}|null
     */
    private function validateCreateMapOperation(array $data, string $prefix, array &$errors): ?array
    {
        $allowedFields = ['name', 'image_data_uri', 'collision', 'blocked_tiles'];
        $unknownFields = array_values(array_diff(array_keys($data), $allowedFields));
        if ($unknownFields !== []) {
            $errors[] = "{$prefix}: nieobsługiwane pola mapy: ".implode(', ', $unknownFields).'.';
        }

        if (! is_string($data['name'] ?? null) || mb_strlen(trim($data['name'])) < 4 || mb_strlen($data['name']) > 50) {
            $errors[] = "{$prefix}: nazwa mapy musi mieć od 4 do 50 znaków.";
        }

        $imageInfo = $this->decodedImageInfo($data['image_data_uri'] ?? null, ['image/png', 'image/jpeg']);
        if ($imageInfo === null) {
            $errors[] = "{$prefix}: grafika mapy musi być prawidłowym PNG albo JPEG przekazanym jako data URI.";

            return null;
        }

        [$width, $height] = $imageInfo;
        if ($width % 32 !== 0 || $height % 32 !== 0) {
            $errors[] = "{$prefix}: szerokość i wysokość grafiki mapy muszą być podzielne przez 32 px.";
        }
        if ($width > 4096 || $height > 4096) {
            $errors[] = "{$prefix}: mapa może mieć maksymalnie 128 × 128 pól (4096 × 4096 px).";
        }

        $dimensions = ['x' => intdiv($width, 32), 'y' => intdiv($height, 32)];
        if (array_key_exists('collision', $data) && array_key_exists('blocked_tiles', $data)) {
            $errors[] = "{$prefix}: podaj collision albo blocked_tiles, nie oba.";
        }
        if (array_key_exists('collision', $data)) {
            $this->validateCollisionString($data['collision'], $dimensions, $prefix, $errors);
        }
        if (array_key_exists('blocked_tiles', $data)) {
            $this->validateCollisionTiles($data['blocked_tiles'], $dimensions, $prefix, $errors);
        }

        return $dimensions;
    }

    /** @param array<string, array{x: int, y: int, name: string}> $plannedMaps @param array<int, string> $errors */
    private function validateMapCollisionOperation(array $operation, array $plannedMaps, string $prefix, array &$errors): void
    {
        $map = $this->mapDimensionsFromReference($operation, $plannedMaps);
        if ($map === null) {
            $errors[] = "{$prefix}: podaj istniejący map_id albo map_key mapy utworzonej wcześniej w tym commicie.";

            return;
        }

        $data = $operation['data'] ?? [];
        $allowedFields = ['mode', 'collision', 'tiles'];
        $unknownFields = array_values(array_diff(array_keys($data), $allowedFields));
        if ($unknownFields !== []) {
            $errors[] = "{$prefix}: nieobsługiwane pola kolizji: ".implode(', ', $unknownFields).'.';
        }

        $mode = $data['mode'] ?? null;
        if (! in_array($mode, ['replace', 'block', 'unblock'], true)) {
            $errors[] = "{$prefix}: mode kolizji musi mieć wartość replace, block albo unblock.";

            return;
        }

        if ($mode === 'replace') {
            if (array_key_exists('tiles', $data)) {
                $errors[] = "{$prefix}: tryb replace przyjmuje collision, a nie tiles.";
            }
            $this->validateCollisionString($data['collision'] ?? null, $map, $prefix, $errors);
        } else {
            if (array_key_exists('collision', $data)) {
                $errors[] = "{$prefix}: tryb {$mode} przyjmuje tiles, a nie collision.";
            }
            $this->validateCollisionTiles($data['tiles'] ?? null, $map, $prefix, $errors);
        }
    }

    /** @param array{x: int, y: int} $map @param array<int, string> $errors */
    private function validateCollisionString(mixed $collision, array $map, string $prefix, array &$errors): void
    {
        $expectedLength = $map['x'] * $map['y'];
        if (! is_string($collision) || strlen($collision) !== $expectedLength || preg_match('/^[01]+$/', $collision) !== 1) {
            $errors[] = "{$prefix}: collision musi być stringiem dokładnie {$expectedLength} zer i jedynek (wierszami od lewej do prawej).";
        }
    }

    /** @param array{x: int, y: int} $map @param array<int, string> $errors */
    private function validateCollisionTiles(mixed $tiles, array $map, string $prefix, array &$errors): void
    {
        if (! is_array($tiles) || $tiles === []) {
            $errors[] = "{$prefix}: tiles/blocked_tiles musi zawierać co najmniej jedno pole {x, y}.";

            return;
        }

        foreach ($tiles as $index => $tile) {
            if (! is_array($tile) || ! is_int($tile['x'] ?? null) || ! is_int($tile['y'] ?? null)
                || $tile['x'] < 0 || $tile['y'] < 0 || $tile['x'] >= $map['x'] || $tile['y'] >= $map['y']) {
                $errors[] = "{$prefix}: pole kolizji ".($index + 1).' wykracza poza mapę albo nie ma całkowitych x i y.';
            }
        }
    }

    /** @param array<int, string> $errors */
    private function validateBaseNpcLootSettings(array $operation, string $prefix, array &$errors): void
    {
        $data = $operation['data'] ?? [];
        if (array_diff(array_keys($data), ['guaranteed_loot', 'expected_guaranteed_loot']) !== []) {
            $errors[] = "{$prefix}: update_base_npc obsługuje wyłącznie guaranteed_loot i expected_guaranteed_loot.";
        }
        foreach (['guaranteed_loot', 'expected_guaranteed_loot'] as $field) {
            if (! is_bool($data[$field] ?? null)) {
                $errors[] = "{$prefix}: {$field} musi być jawną wartością logiczną.";
            }
        }
        $baseNpc = BaseNpc::query()->find($operation['base_npc_id'] ?? null);
        if ($baseNpc === null) {
            $errors[] = "{$prefix}: base_npc_id nie wskazuje istniejącego BaseNPC.";
        } elseif (is_bool($data['expected_guaranteed_loot'] ?? null)
            && (bool) $baseNpc->guaranteed_loot !== $data['expected_guaranteed_loot']) {
            $errors[] = "{$prefix}: flaga guaranteed_loot zmieniła się od przygotowania szkicu.";
        }
    }

    /** @param array<int, string> $errors */
    private function validateCreateBaseNpcOperation(array $data, string $prefix, array &$errors): void
    {
        $allowedFields = [
            'name', 'image_data_uri', 'level', 'rank', 'category', 'profession', 'type', 'facing',
            'draw_offset_x', 'draw_offset_y', 'is_aggressive', 'divine_intervention', 'guaranteed_loot',
            'min_respawn_time', 'max_respawn_time',
        ];
        $unknownFields = array_values(array_diff(array_keys($data), $allowedFields));
        if ($unknownFields !== []) {
            $errors[] = "{$prefix}: nieobsługiwane pola BaseNPC: ".implode(', ', $unknownFields).'.';
        }

        if (! is_string($data['name'] ?? null) || mb_strlen(trim($data['name'])) < 2 || mb_strlen($data['name']) > 100) {
            $errors[] = "{$prefix}: nazwa BaseNPC musi mieć od 2 do 100 znaków.";
        }
        if (! is_int($data['level'] ?? null) || $data['level'] < 0) {
            $errors[] = "{$prefix}: level BaseNPC musi być nieujemną liczbą całkowitą.";
        }
        $this->validateEnumValue($data, 'rank', BaseNpcRank::valuesToList(), $prefix, $errors);
        $this->validateEnumValue($data, 'category', BaseNpcCategory::valuesToList(), $prefix, $errors);
        $this->validateEnumValue($data, 'profession', Profession::valuesToList(), $prefix, $errors);
        foreach (['rank', 'category'] as $requiredField) {
            if (! array_key_exists($requiredField, $data)) {
                $errors[] = "{$prefix}: data.{$requiredField} jest wymagane dla nowego BaseNPC.";
            }
        }
        if (array_key_exists('type', $data) && ! in_array($data['type'], [0, 4], true)) {
            $errors[] = "{$prefix}: type BaseNPC może mieć wartość 0 (zwykły, interaktywny) albo 4 (warstwa dekoracyjna).";
        }
        if (array_key_exists('facing', $data) && (! is_int($data['facing']) || $data['facing'] < 0 || $data['facing'] > 3)) {
            $errors[] = "{$prefix}: facing musi mieć wartość 0=południe, 1=północ, 2=zachód albo 3=wschód.";
        }
        foreach (['draw_offset_x', 'draw_offset_y'] as $field) {
            if (array_key_exists($field, $data) && (! is_int($data[$field]) || $data[$field] < -256 || $data[$field] > 256)) {
                $errors[] = "{$prefix}: {$field} musi być liczbą całkowitą od -256 do 256.";
            }
        }
        foreach (['is_aggressive', 'divine_intervention', 'guaranteed_loot'] as $field) {
            if (array_key_exists($field, $data) && ! is_bool($data[$field])) {
                $errors[] = "{$prefix}: {$field} musi być wartością logiczną.";
            }
        }
        foreach (['min_respawn_time', 'max_respawn_time'] as $field) {
            if (array_key_exists($field, $data) && $data[$field] !== null && (! is_int($data[$field]) || $data[$field] < 0)) {
                $errors[] = "{$prefix}: {$field} musi być nieujemną liczbą całkowitą albo null.";
            }
        }
        if (isset($data['min_respawn_time'], $data['max_respawn_time']) && $data['max_respawn_time'] < $data['min_respawn_time']) {
            $errors[] = "{$prefix}: max_respawn_time nie może być mniejsze niż min_respawn_time.";
        }

        $imageInfo = $this->decodedImageInfo($data['image_data_uri'] ?? null, ['image/png', 'image/gif']);
        if ($imageInfo === null || $imageInfo[0] > 230 || $imageInfo[1] > 230) {
            $errors[] = "{$prefix}: grafika BaseNPC musi być prawidłowym PNG albo GIF do 230 × 230 px przekazanym jako data URI.";
        }
    }

    /** @param array<int, string> $baseNpcKeys @param array<int, string> $errors */
    private function validateBaseNpcReference(array $operation, array $baseNpcKeys, string $prefix, array &$errors): void
    {
        $baseNpcId = $operation['base_npc_id'] ?? null;
        $baseNpcKey = $operation['base_npc_key'] ?? null;
        if ($baseNpcId !== null && $baseNpcKey !== null) {
            $errors[] = "{$prefix}: podaj base_npc_id albo base_npc_key, nie oba.";

            return;
        }
        if (is_int($baseNpcId) && BaseNpc::query()->whereKey($baseNpcId)->exists()) {
            return;
        }
        if (is_string($baseNpcKey) && in_array($baseNpcKey, $baseNpcKeys, true)) {
            return;
        }

        $errors[] = "{$prefix}: podaj istniejący base_npc_id albo base_npc_key utworzony wcześniej w tym commicie.";
    }

    /**
     * @param  array<string, array{x: int, y: int, name: string}>  $plannedMaps
     * @return array{x: int, y: int, name: string}|null
     */
    private function mapDimensionsFromReference(array $reference, array $plannedMaps): ?array
    {
        $mapId = $reference['map_id'] ?? null;
        $mapKey = $reference['map_key'] ?? null;
        if ($mapId !== null && $mapKey !== null) {
            return null;
        }
        if (is_int($mapId)) {
            $map = GameMap::query()->find($mapId);

            return $map === null ? null : ['x' => (int) $map->x, 'y' => (int) $map->y, 'name' => (string) $map->name];
        }
        if (is_string($mapKey) && isset($plannedMaps[$mapKey])) {
            return $plannedMaps[$mapKey];
        }

        return null;
    }

    /** @param array<int, string> $allowedMimes @return array{0: int, 1: int}|null */
    private function decodedImageInfo(mixed $image, array $allowedMimes): ?array
    {
        if (! is_string($image) || strlen($image) > 30_000_000
            || preg_match('/^data:image\/(png|jpeg|gif);base64,/', $image, $matches) !== 1) {
            return null;
        }
        $comma = strpos($image, ',');
        $decoded = $comma === false ? false : base64_decode(substr($image, $comma + 1), true);
        $imageInfo = is_string($decoded) ? @getimagesizefromstring($decoded) : false;
        $declaredMime = 'image/'.$matches[1];
        if ($imageInfo === false || ($imageInfo['mime'] ?? null) !== $declaredMime || ! in_array($declaredMime, $allowedMimes, true)) {
            return null;
        }

        return [(int) $imageInfo[0], (int) $imageInfo[1]];
    }

    /** @param array<int, string> $errors */
    private function validateBaseItemOperation(array $operation, string $prefix, array &$errors): void
    {
        $type = $operation['type'];
        $data = $operation['data'] ?? [];
        $allowedFields = [
            'name',
            'category',
            'rarity',
            'price',
            'currency',
            'specific_currency_price',
            'attributes',
            'attributes_patch',
            'remove_attributes',
            'attribute_points',
            'manual_attribute_points',
            'reverse_attributes',
            'image_data_uri',
            'outfit',
        ];

        if ($type === 'clone_base_item' && ! BaseItem::query()->whereKey($operation['source_base_item_id'] ?? null)->exists()) {
            $errors[] = "{$prefix}: source_base_item_id nie wskazuje istniejącego BaseItemu.";
        }

        if ($type === 'update_base_item' && ! BaseItem::query()->whereKey($operation['item_id'] ?? null)->exists()) {
            $errors[] = "{$prefix}: item_id nie wskazuje istniejącego BaseItemu.";
        }

        if (! is_array($data)) {
            $errors[] = "{$prefix}: data musi być obiektem.";

            return;
        }

        $unknownFields = array_values(array_diff(array_keys($data), $allowedFields));
        if ($unknownFields !== []) {
            $errors[] = "{$prefix}: nieobsługiwane pola BaseItemu: ".implode(', ', $unknownFields).'.';
        }

        if ($type === 'update_base_item' && $data === []) {
            $errors[] = "{$prefix}: aktualizacja itemu nie zawiera żadnych zmian.";
        }

        $requiredFields = $type === 'create_base_item'
            ? ['name', 'category', 'rarity', 'price', 'currency', 'image_data_uri']
            : [];

        foreach ($requiredFields as $field) {
            if (! array_key_exists($field, $data) || $data[$field] === null || $data[$field] === '') {
                $errors[] = "{$prefix}: pole data.{$field} jest wymagane dla nowego itemu.";
            }
        }

        if (array_key_exists('name', $data) && (! is_string($data['name']) || mb_strlen(trim($data['name'])) < 4 || mb_strlen($data['name']) > 50)) {
            $errors[] = "{$prefix}: nazwa itemu musi mieć od 4 do 50 znaków.";
        }

        $this->validateEnumValue($data, 'category', BaseItemCategory::valuesToList(), $prefix, $errors);
        $this->validateEnumValue($data, 'rarity', BaseItemRarity::valuesToList(), $prefix, $errors);
        $this->validateEnumValue($data, 'currency', BaseItemCurrency::valuesToList(), $prefix, $errors);

        foreach (['price' => 1_000_000_000, 'specific_currency_price' => 1_000_000] as $field => $maximum) {
            if (array_key_exists($field, $data)
                && ($data[$field] !== null && (! is_int($data[$field]) || $data[$field] < 0 || $data[$field] > $maximum))) {
                $errors[] = "{$prefix}: data.{$field} musi być liczbą całkowitą od 0 do {$maximum}.";
            }
        }

        foreach (['attributes', 'attributes_patch', 'attribute_points', 'manual_attribute_points', 'reverse_attributes'] as $field) {
            if (array_key_exists($field, $data) && $data[$field] !== null && ! is_array($data[$field])) {
                $errors[] = "{$prefix}: data.{$field} musi być obiektem JSON albo null.";
            }
        }

        if (array_key_exists('attributes', $data) && array_key_exists('attributes_patch', $data)) {
            $errors[] = "{$prefix}: użyj data.attributes albo data.attributes_patch, nie obu jednocześnie.";
        }

        if (array_key_exists('remove_attributes', $data)
            && (! is_array($data['remove_attributes']) || collect($data['remove_attributes'])->contains(fn ($key): bool => ! is_string($key) || trim($key) === ''))) {
            $errors[] = "{$prefix}: data.remove_attributes musi być listą nazw atrybutów.";
        }

        if (array_key_exists('outfit', $data)) {
            if ($type !== 'clone_base_item' || array_key_exists('image_data_uri', $data)) {
                $errors[] = "{$prefix}: strój z załącznika wymaga clone_base_item z ikoną przedmiotu źródłowego.";
            } else {
                $this->validateItemOutfit($data['outfit'], $prefix, $errors);
            }
        }

        if (array_key_exists('image_data_uri', $data)) {
            $this->validateItemImage($data['image_data_uri'], $prefix, $errors);
        }
    }

    /** @param array<int, string> $allowedValues @param array<int, string> $errors */
    private function validateEnumValue(array $data, string $field, array $allowedValues, string $prefix, array &$errors): void
    {
        if (array_key_exists($field, $data) && ! in_array($data[$field], $allowedValues, true)) {
            $errors[] = "{$prefix}: data.{$field} ma nieobsługiwaną wartość.";
        }
    }

    /** @param array<int, string> $errors */
    private function validateItemOutfit(mixed $outfit, string $prefix, array &$errors): void
    {
        $validator = Validator::make(['outfit' => $outfit], [
            'outfit' => ['required', 'array:image_data_uri,filename,directory,new_directory,duration_minutes,cooldown_minutes,uses'],
            'outfit.image_data_uri' => ['required', 'string'],
            'outfit.filename' => ['required', 'string', new AssetPath(singleSegment: true)],
            'outfit.directory' => ['nullable', 'string'],
            'outfit.new_directory' => ['nullable', 'string', new AssetPath(singleSegment: true), 'not_regex:/[?#]/'],
            'outfit.duration_minutes' => ['sometimes', 'integer', 'between:0,2147483647'],
            'outfit.cooldown_minutes' => ['sometimes', 'integer', 'between:0,2147483647'],
            'outfit.uses' => ['nullable', 'integer', 'between:1,2147483647'],
        ]);

        try {
            $validator->validate();
            $this->outfits->decode($outfit['image_data_uri']);
            $this->outfits->validateDestination($outfit['directory'] ?? '', $outfit['new_directory'] ?? null);
        } catch (ValidationException $exception) {
            foreach ($exception->validator->errors()->all() as $error) {
                $errors[] = "{$prefix}: {$error}";
            }
        }
    }

    private function validateItemImage(mixed $image, string $prefix, array &$errors): void
    {
        if (! is_string($image) || strlen($image) > 200_000
            || preg_match('/^data:image\/(png|gif);base64,/', $image) !== 1) {
            $errors[] = "{$prefix}: grafika itemu musi być PNG lub GIF 32×32 przekazanym jako data URI.";

            return;
        }

        $decoded = base64_decode(substr($image, strpos($image, ',') + 1), true);
        $imageInfo = is_string($decoded) ? @getimagesizefromstring($decoded) : false;

        if ($imageInfo === false || ! in_array($imageInfo['mime'], ['image/png', 'image/gif'], true)
            || $imageInfo[0] !== 32 || $imageInfo[1] !== 32) {
            $errors[] = "{$prefix}: grafika itemu musi być prawidłowym plikiem PNG lub GIF o wymiarach dokładnie 32×32 px.";
        }
    }

    /**
     * @param  array<int, string>  $itemKeys
     * @param  array<int, string>  $shopKeys
     * @param  array<string, array{positions: array<int, int>, items: array<int, string>}>  $plannedShopPositions
     * @param  array<int, string>  $errors
     */
    private function validateShopItemOperation(
        array $operation,
        array $itemKeys,
        array $shopKeys,
        array &$plannedShopPositions,
        string $prefix,
        array &$errors,
    ): void {
        $shopReference = $this->validateShopReference($operation, $shopKeys, $prefix, $errors);
        if ($shopReference === null) {
            return;
        }
        $shop = isset($operation['shop_id']) ? Shop::query()->find($operation['shop_id']) : null;
        $itemReference = $this->validateItemReference($operation, $itemKeys, $prefix, $errors);
        $position = $this->shopPosition($operation, $prefix, $errors);
        if ($itemReference === null || $position === null) {
            return;
        }

        $shopId = $shopReference;
        $shopName = $shop?->name ?? $operation['shop_key'];
        $plannedShopPositions[$shopId] ??= [
            'positions' => $shop?->items()->pluck('shop_items.position')->map(fn ($value): int => (int) $value)->all() ?? [],
            'items' => $shop?->items()->pluck('base_items.id')->map(fn ($value): string => 'id:'.(int) $value)->all() ?? [],
        ];

        if (in_array($position, $plannedShopPositions[$shopId]['positions'], true)) {
            $errors[] = "{$prefix}: pozycja {$position} w sklepie [{$shopName}] jest już zajęta.";
        }

        if (in_array($itemReference, $plannedShopPositions[$shopId]['items'], true)) {
            $errors[] = "{$prefix}: ten item jest już przypisany do sklepu [{$shopName}].";
        }

        $plannedShopPositions[$shopId]['positions'][] = $position;
        $plannedShopPositions[$shopId]['items'][] = $itemReference;
    }

    /** @param array<int, string> $errors */
    private function shopPosition(array $operation, string $prefix, array &$errors): ?int
    {
        $position = $operation['position'] ?? null;
        $row = $operation['row'] ?? null;
        $column = $operation['column'] ?? null;

        if ($position === null && ($row === null || $column === null)) {
            $errors[] = "{$prefix}: podaj position 0–79 albo row 0–9 i column 0–7.";

            return null;
        }

        if (($row === null) !== ($column === null)) {
            $errors[] = "{$prefix}: row i column muszą być podane razem.";

            return null;
        }

        if ($row !== null && (! is_int($row) || $row < 0 || $row > 9 || ! is_int($column) || $column < 0 || $column > 7)) {
            $errors[] = "{$prefix}: sklep ma 10 rzędów 0–9 i 8 kolumn 0–7.";

            return null;
        }

        $gridPosition = $row !== null ? ($row * 8) + $column : null;
        if ($position !== null && (! is_int($position) || $position < 0 || $position > 79)) {
            $errors[] = "{$prefix}: position musi mieścić się w zakresie 0–79.";

            return null;
        }

        if ($position !== null && $gridPosition !== null && $position !== $gridPosition) {
            $errors[] = "{$prefix}: position nie zgadza się z row × 8 + column.";

            return null;
        }

        return $position ?? $gridPosition;
    }

    /** @param array<string, bool> $updatedLootPairs @param array<int, string> $errors */
    private function validateBaseNpcLootUpdate(array $operation, array &$updatedLootPairs, string $prefix, array &$errors): void
    {
        $data = $operation['data'] ?? [];
        if (array_diff(array_keys($data), ['destroy_on_level_gap', 'expected_destroy_on_level_gap']) !== []
            || isset($operation['base_npc_key']) || isset($operation['item_key'])) {
            $errors[] = "{$prefix}: update_base_npc_loot obsługuje istniejące base_npc_id, item_id oraz tylko destroy_on_level_gap i expected_destroy_on_level_gap.";
        }
        if (! is_int($operation['base_npc_id'] ?? null) || ! is_int($operation['item_id'] ?? null)
            || ! is_bool($data['destroy_on_level_gap'] ?? null) || ! is_bool($data['expected_destroy_on_level_gap'] ?? null)) {
            $errors[] = "{$prefix}: wymagane są całkowite base_npc_id i item_id oraz logiczne destroy_on_level_gap i expected_destroy_on_level_gap.";

            return;
        }

        $pair = $operation['base_npc_id'].':'.$operation['item_id'];
        if (isset($updatedLootPairs[$pair])) {
            $errors[] = "{$prefix}: ten wpis łupu jest aktualizowany więcej niż raz.";
        }
        $updatedLootPairs[$pair] = true;
        $loot = BaseNpcLoot::query()->where('base_npc_id', $operation['base_npc_id'])->where('base_item_id', $operation['item_id'])->get();
        if ($loot->count() !== 1) {
            $errors[] = "{$prefix}: para BaseNPC/item musi wskazywać dokładnie jeden istniejący wpis łupu.";
        } elseif ((bool) $loot->first()->destroy_on_level_gap !== $data['expected_destroy_on_level_gap']) {
            $errors[] = "{$prefix}: flaga łupu różni się od expected_destroy_on_level_gap. Odczytaj ją ponownie.";
        }
    }

    /** @param array<int, string> $itemKeys @param array<int, string> $baseNpcKeys @param array<string, array<int, string>> $plannedBaseNpcLoots @param array<int, string> $errors */
    private function validateBaseNpcLootOperation(
        array $operation,
        array $itemKeys,
        array $baseNpcKeys,
        array &$plannedBaseNpcLoots,
        string $prefix,
        array &$errors,
    ): void {
        $data = $operation['data'] ?? [];
        if (array_diff(array_keys($data), ['destroy_on_level_gap']) !== []) {
            $errors[] = "{$prefix}: przypisanie łupu obsługuje wyłącznie data.destroy_on_level_gap.";
        }
        if (array_key_exists('destroy_on_level_gap', $data) && ! is_bool($data['destroy_on_level_gap'])) {
            $errors[] = "{$prefix}: destroy_on_level_gap musi być wartością logiczną.";
        }
        $this->validateBaseNpcReference($operation, $baseNpcKeys, $prefix, $errors);
        $baseNpcId = $operation['base_npc_id'] ?? null;
        $baseNpcKey = $operation['base_npc_key'] ?? null;
        $baseNpcReference = is_int($baseNpcId) ? 'id:'.$baseNpcId : (is_string($baseNpcKey) ? 'key:'.$baseNpcKey : null);

        $itemReference = $this->validateItemReference($operation, $itemKeys, $prefix, $errors);
        if ($itemReference === null || $baseNpcReference === null) {
            return;
        }

        $plannedBaseNpcLoots[$baseNpcReference] ??= is_int($baseNpcId)
            ? BaseNpcLoot::query()
                ->where('base_npc_id', $baseNpcId)
                ->pluck('base_item_id')
                ->map(fn ($value): string => 'id:'.(int) $value)
                ->all()
            : [];

        if (in_array($itemReference, $plannedBaseNpcLoots[$baseNpcReference], true)) {
            $errors[] = "{$prefix}: ten item jest już lootem wskazanego BaseNPC.";
        }

        $plannedBaseNpcLoots[$baseNpcReference][] = $itemReference;
    }

    /** @param array<int, string> $itemKeys @param array<int, string> $errors */
    private function validateItemReference(array $operation, array $itemKeys, string $prefix, array &$errors): ?string
    {
        $itemId = $operation['item_id'] ?? null;
        $itemKey = $operation['item_key'] ?? null;

        if ($itemId !== null && $itemKey !== null) {
            $errors[] = "{$prefix}: podaj item_id albo item_key, nie oba.";

            return null;
        }

        if (is_numeric($itemId) && BaseItem::query()->whereKey((int) $itemId)->exists()) {
            return 'id:'.(int) $itemId;
        }

        if (is_string($itemKey) && in_array($itemKey, $itemKeys, true)) {
            return 'key:'.$itemKey;
        }

        $errors[] = "{$prefix}: podaj istniejący item_id albo item_key utworzony wcześniej w tym commicie.";

        return null;
    }

    private function validateHotelOperation(
        array $data,
        array $itemKeys,
        array $transitionKeys,
        array &$hotelDoorReferences,
        string $prefix,
        array &$errors,
        ?int $replacedHotelId = null,
    ): void {
        $validator = Validator::make($data, [
            'name' => ['required', 'string', 'min:3', 'max:100'],
            'currency' => ['required', Rule::enum(BaseItemCurrency::class)->except(BaseItemCurrency::UNSET)],
            'period' => ['required', Rule::enum(HotelPeriod::class)],
            'rooms' => [$replacedHotelId === null ? 'required' : 'present', 'array', 'list', 'min:'.($replacedHotelId === null ? 1 : 0), 'max:'.($replacedHotelId === null ? 30 : 200)],
            'rooms.*' => ['required', 'array:transition_id,transition_key,item_id,item_key,price'],
            'rooms.*.transition_id' => ['sometimes', 'integer', 'min:1'],
            'rooms.*.transition_key' => ['sometimes', 'string'],
            'rooms.*.item_id' => ['sometimes', 'integer', 'min:1'],
            'rooms.*.item_key' => ['sometimes', 'string'],
            'rooms.*.price' => ['required', 'integer', 'min:0', 'max:'.self::MAX_HOTEL_PERIOD_PRICE],
        ]);
        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $error) {
                $errors[] = "{$prefix}: {$error}";
            }

            return;
        }

        foreach ($data['rooms'] as $index => $room) {
            $roomPrefix = "{$prefix}, pokój ".($index + 1);
            $this->validateItemReference($room, $itemKeys, $roomPrefix, $errors);
            $doorId = $room['transition_id'] ?? null;
            $doorKey = $room['transition_key'] ?? null;
            if (($doorId === null) === ($doorKey === null)
                || ($doorId !== null && ! Door::query()->whereKey($doorId)->exists())
                || ($doorKey !== null && ! in_array($doorKey, $transitionKeys, true))) {
                $errors[] = "{$roomPrefix}: podaj transition_id istniejących drzwi albo transition_key drzwi utworzonych wcześniej.";

                continue;
            }

            $reference = $doorId !== null ? 'id:'.(int) $doorId : 'key:'.$doorKey;
            if (in_array($reference, $hotelDoorReferences, true)
                || ($doorId !== null && HotelRoom::query()->where('door_id', $doorId)->when($replacedHotelId !== null, fn ($query) => $query->where('hotel_id', '!=', $replacedHotelId))->exists())) {
                $errors[] = "{$roomPrefix}: drzwi są już przypisane do pokoju hotelowego.";
            }
            $hotelDoorReferences[] = $reference;
        }
    }

    /** @param array<int, string> $itemKeys @param array<int, string> $errors */
    private function validateCreateShopOperation(array $data, array $itemKeys, string $prefix, array &$errors): void
    {
        $validator = Validator::make(['data' => $data], [
            'data' => ['required', 'array:name,buy_price_percent,sell_price_percent,max_buy_price,binds_items_permanently,currency_item_id,currency_item_key'],
            'data.name' => ['required', 'string', 'min:3', 'max:50'],
            'data.buy_price_percent' => ['required', 'integer', 'min:0', 'max:100'],
            'data.sell_price_percent' => ['required', 'integer', 'min:100', 'max:1000'],
            'data.max_buy_price' => ['required', 'integer', 'min:0', 'max:1000000'],
            'data.binds_items_permanently' => ['sometimes', 'boolean'],
            'data.currency_item_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'data.currency_item_key' => ['sometimes', 'string'],
        ]);
        foreach ($validator->errors()->all() as $error) {
            $errors[] = "{$prefix}: {$error}";
        }
        if ($validator->fails()) {
            return;
        }
        if (isset($data['currency_item_key']) || isset($data['currency_item_id'])) {
            $this->validateItemReference([
                'item_id' => $data['currency_item_id'] ?? null,
                'item_key' => $data['currency_item_key'] ?? null,
            ], $itemKeys, $prefix, $errors);
        }
    }

    /** @param array<int, string> $shopKeys @param array<int, string> $errors */
    private function validateShopReference(array $reference, array $shopKeys, string $prefix, array &$errors): ?string
    {
        $id = $reference['shop_id'] ?? null;
        $key = $reference['shop_key'] ?? null;
        if (($id === null) === ($key === null)
            || ($id !== null && (! is_int($id) || ! Shop::query()->whereKey($id)->exists()))
            || ($key !== null && (! is_string($key) || ! in_array($key, $shopKeys, true)))) {
            $errors[] = "{$prefix}: podaj shop_id istniejącego sklepu albo shop_key sklepu utworzonego wcześniej w tym commicie.";

            return null;
        }

        return $id !== null ? 'id:'.$id : 'key:'.$key;
    }

    /** @param array<int, string> $shopKeys @param array<int, string> $errors */
    private function validateShopNodeReferences(array $operation, array $shopKeys, string $prefix, array &$errors): void
    {
        $stored = $operation['type'] === 'patch_dialog'
            ? DialogNode::query()->where('source_dialog_id', $operation['dialog_id'] ?? null)->get()->keyBy('id')
            : collect();
        foreach ($operation['data']['nodes'] ?? [] as $node) {
            if (! is_array($node)) {
                continue;
            }
            $existing = $stored->get($node['id'] ?? null);
            $type = $node['type'] ?? $existing?->type ?? 'special';
            if ($type !== 'shop') {
                if (isset($node['shop_key']) || isset($node['shop_id'])) {
                    $errors[] = "{$prefix}: shop_id/shop_key wymaga węzła typu shop.";
                }

                continue;
            }
            if (! array_key_exists('shop_id', $node) && ! array_key_exists('shop_key', $node) && $existing?->shop_id !== null) {
                $node['shop_id'] = (int) $existing->shop_id;
            }
            $this->validateShopReference($node, $shopKeys, $prefix, $errors);
        }
    }

    private function validateHotelNodeReferences(array $data, array $hotelKeys, string $prefix, array &$errors): void
    {
        foreach ($data['nodes'] ?? [] as $node) {
            if (! is_array($node) || ! array_key_exists('hotel_key', $node)) {
                continue;
            }

            if (($node['type'] ?? null) !== 'hotel'
                || isset($node['hotel_id'])
                || ! is_string($node['hotel_key'])
                || ! in_array($node['hotel_key'], $hotelKeys, true)) {
                $errors[] = "{$prefix}: hotel_key wymaga węzła typu hotel i musi wskazywać hotel utworzony wcześniej w tym commicie.";
            }
        }
    }

    /**
     * Blocking NPCs placed or moved onto existing maps must stay reachable and must not wall off transitions, NPCs or entrances.
     *
     * @param  array<int, array<string, mixed>>  $operations
     * @param  array<int, string>  $errors
     * @param  array<int, string>  $warnings
     */
    private function validateNpcPlacementReachability(array $operations, array &$errors, array &$warnings): void
    {
        $createdBaseNpcs = [];
        foreach ($operations as $operation) {
            if ($operation['type'] === 'create_base_npc' && isset($operation['key'])) {
                $createdBaseNpcs[$operation['key']] = ['type' => $operation['data']['type'] ?? 0, 'category' => $operation['data']['category'] ?? null];
            }
        }
        $baseNpcIds = array_filter(array_map(fn (array $operation): mixed => $operation['type'] === 'place_npc' ? ($operation['base_npc_id'] ?? null) : null, $operations), 'is_int');
        $baseNpcs = BaseNpc::query()->whereIn('id', $baseNpcIds)->get(['id', 'type', 'category'])->keyBy('id');
        $movedNpcs = Npc::query()
            ->whereIn('id', array_filter(array_map(fn (array $operation): mixed => $operation['type'] === 'move_npc_location' ? ($operation['npc_id'] ?? null) : null, $operations), 'is_int'))
            ->with('base:id,type,category')
            ->get(['id', 'base_npc_id'])
            ->keyBy('id');

        $placementsByMap = [];
        foreach ($operations as $index => $operation) {
            $prefix = 'Operacja '.($index + 1);
            if ($operation['type'] === 'place_npc') {
                $base = isset($operation['base_npc_key'])
                    ? ($createdBaseNpcs[$operation['base_npc_key']] ?? null)
                    : $baseNpcs->get($operation['base_npc_id'] ?? 0)?->only(['type', 'category']);
                if ($base === null || ! NpcTileBlocking::blocksTile($base['type'])) {
                    continue;
                }
                foreach ((array) ($operation['locations'] ?? []) as $locationIndex => $location) {
                    if (is_int($location['map_id'] ?? null) && is_int($location['x'] ?? null) && is_int($location['y'] ?? null)) {
                        $placementsByMap[$location['map_id']][] = [
                            'x' => $location['x'],
                            'y' => $location['y'],
                            'label' => "{$prefix}, lokalizacja ".($locationIndex + 1),
                            'category' => NpcTileBlocking::isMob($base['category']) ? 'MOB' : 'NPC',
                            'move' => false,
                        ];
                    }
                }
            }
            if ($operation['type'] === 'move_npc_location') {
                $base = $movedNpcs->get($operation['npc_id'] ?? 0)?->base;
                $data = $operation['data'] ?? [];
                if ($base === null || ! NpcTileBlocking::blocksTile($base->type) || ! is_int($data['map_id'] ?? null)) {
                    continue;
                }
                $placementsByMap[$data['map_id']][] = [
                    'x' => (int) $data['x'],
                    'y' => (int) $data['y'],
                    'label' => $prefix,
                    'category' => NpcTileBlocking::isMob($base->category) ? 'MOB' : 'NPC',
                    'move' => true,
                ];
            }
        }

        $ignoredLocationIds = $this->movingLocationIds($operations);
        $alreadyValidatedForMoves = ['out_of_bounds', 'tile_blocked_by_collision', 'tile_occupied_by_npc', 'duplicate_tile', 'tile_is_transition'];
        foreach ($placementsByMap as $mapId => $placements) {
            $map = GameMap::query()->find($mapId);
            if ($map === null) {
                continue;
            }
            $check = $this->mapReachability->checkPlacements($this->mapReachability->context($map), $placements, null, 0, $ignoredLocationIds);
            if (! $check['checked']) {
                $warnings[] = "Mapa [{$map->name}]: nie sprawdzono osiągalności stawianych NPC/mobów. {$check['errors'][0]}";

                continue;
            }
            foreach ($check['placements'] as $row) {
                $placement = $placements[$row['index']];
                foreach ($row['errors'] as $code) {
                    if ($placement['move'] && in_array($code, $alreadyValidatedForMoves, true)) {
                        continue;
                    }
                    $message = "{$placement['label']}: pole ({$row['x']},{$row['y']}) na mapie [{$map->name}] – ".$this->mapReachability->placementMessage($code);
                    if (in_array($code, ['unreachable', 'enclosed_by_other_placements'], true) && $placement['category'] !== 'MOB') {
                        $warnings[] = $message;
                    } else {
                        $errors[] = $message;
                    }
                }
            }
            $described = $this->mapReachability->describeCutOff($check['cut_off']);
            foreach ($described['errors'] as $message) {
                $errors[] = "Mapa [{$map->name}]: {$message} Sprawdź pozycje narzędziem check_mob_placements.";
            }
            foreach ($described['warnings'] as $message) {
                $warnings[] = "Mapa [{$map->name}]: {$message}";
            }
        }
    }

    /** @param array<int, array<string, mixed>> $operations @return array<int, int> */
    private function movingLocationIds(array $operations): array
    {
        return array_map('intval', array_column(array_column(array_filter($operations, fn (array $operation): bool => in_array($operation['type'], ['move_npc_location', 'remove_npc_location'], true)), 'data'), 'location_id'));
    }

    /** @param array<int, array<string, mixed>> $operations @return array<int, int> */
    private function movingTransitionIds(array $operations): array
    {
        return array_map('intval', array_column(array_filter($operations, fn (array $operation): bool => in_array($operation['type'], ['update_map_transition', 'delete_map_transition'], true)), 'transition_id'));
    }

    /**
     * @param  array<string, mixed>  $operation
     * @param  array<int, int>  $movingLocationIds
     * @param  array<int, int>  $movingTransitionIds
     * @param  array<int, string>  $plannedTiles
     * @param  array<int, int>  $touchedLocationIds
     * @param  array<int, string>  $errors
     */
    private function validateNpcLocationMove(array $operation, array $movingLocationIds, array $movingTransitionIds, array &$plannedTiles, array &$touchedLocationIds, string $prefix, array &$errors): void
    {
        $data = $operation['data'] ?? [];
        $removing = $operation['type'] === 'remove_npc_location';
        $fields = ['location_id', 'expected_map_id', 'expected_x', 'expected_y'];
        if (! $removing) {
            $fields = array_merge($fields, ['map_id', 'x', 'y']);
        }
        $validator = Validator::make(['npc_id' => $operation['npc_id'] ?? null, 'data' => $data], [
            'npc_id' => ['required', 'integer', 'min:1'],
            'data' => ['required', 'array:'.implode(',', $fields)],
            'data.location_id' => ['required', 'integer', 'min:1'],
            'data.expected_map_id' => ['required', 'integer', 'min:1'],
            'data.expected_x' => ['required', 'integer', 'min:0'],
            'data.expected_y' => ['required', 'integer', 'min:0'],
            'data.map_id' => [$removing ? 'prohibited' : 'required', 'integer', 'min:1'],
            'data.x' => [$removing ? 'prohibited' : 'required', 'integer', 'min:0'],
            'data.y' => [$removing ? 'prohibited' : 'required', 'integer', 'min:0'],
        ]);
        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $message) {
                $errors[] = "{$prefix}: {$message}";
            }

            return;
        }
        $location = NpcLocation::query()->where('npc_id', $operation['npc_id'])->find($data['location_id']);
        if ($location === null) {
            $errors[] = "{$prefix}: lokalizacja nie należy do wskazanego NPC.";

            return;
        }
        if (in_array((int) $location->id, $touchedLocationIds, true)) {
            $errors[] = "{$prefix}: lokalizacja jest zmieniana więcej niż raz.";
        }
        $touchedLocationIds[] = (int) $location->id;
        foreach (['map_id', 'x', 'y'] as $field) {
            if ((int) $location->{$field} !== (int) $data['expected_'.$field]) {
                $errors[] = "{$prefix}: lokalizacja NPC zmieniła się od przygotowania szkicu.";
            }
        }
        if ($removing) {
            return;
        }
        $map = GameMap::query()->find($data['map_id']);
        if ($map === null || $data['x'] >= $map->x || $data['y'] >= $map->y) {
            $errors[] = "{$prefix}: pozycja docelowa wykracza poza istniejącą mapę.";

            return;
        }
        if (substr((string) $map->col, (int) $data['y'] * (int) $map->x + (int) $data['x'], 1) !== '0') {
            $errors[] = "{$prefix}: pole docelowe NPC jest zablokowane kolizją.";
        }
        $tile = "id:{$map->id}:{$data['x']}:{$data['y']}";
        $occupiedNpc = NpcLocation::query()->where('map_id', $map->id)->where('x', $data['x'])->where('y', $data['y'])->whereNotIn('id', $movingLocationIds)->exists();
        $occupiedDoor = Door::query()->where('map_id', $map->id)->where('x', $data['x'])->where('y', $data['y'])->whereNotIn('id', $movingTransitionIds)->exists();
        if ($occupiedNpc || $occupiedDoor || in_array($tile, $plannedTiles, true)) {
            $errors[] = "{$prefix}: pole docelowe NPC jest zajęte.";
        }
        $plannedTiles[] = $tile;
    }

    /**
     * @param  array<int, string>  $itemKeys
     * @param  array<int, string>  $plannedTransitionTiles
     * @param  array<int, int>  $touchedTransitionIds
     * @param  array<int, string>  $errors
     */
    private function validateMapTransitionOperation(
        array $operation,
        array $itemKeys,
        array $plannedMaps,
        array &$plannedTransitionTiles,
        array &$touchedTransitionIds,
        array $movingLocationIds,
        array $movingTransitionIds,
        string $prefix,
        array &$errors,
    ): void {
        $type = $operation['type'];
        $data = $operation['data'] ?? [];
        $transition = null;

        if ($type !== 'create_map_transition') {
            $transitionId = filter_var($operation['transition_id'] ?? null, FILTER_VALIDATE_INT);
            $transition = $transitionId === false ? null : Door::query()->find($transitionId);
            if ($transition === null) {
                $errors[] = "{$prefix}: transition_id nie wskazuje istniejącego przejścia.";

                return;
            }

            if (in_array($transition->id, $touchedTransitionIds, true)) {
                $errors[] = "{$prefix}: przejście [{$transition->id}] jest zmieniane więcej niż raz w tym commicie.";

                return;
            }
            $touchedTransitionIds[] = $transition->id;
        }

        if ($type === 'delete_map_transition') {
            if ($data !== []) {
                $errors[] = "{$prefix}: delete_map_transition nie przyjmuje pola data.";
            }
            if (HotelRoom::query()->where('door_id', $transition->id)->exists()) {
                $errors[] = "{$prefix}: przejście [{$transition->id}] należy do pokoju hotelowego i nie może zostać usunięte przez commit AI.";
            }

            return;
        }

        $allowedFields = [
            'source_map_id',
            'source_map_key',
            'source_x',
            'source_y',
            'destination_map_id',
            'destination_map_key',
            'destination_x',
            'destination_y',
            'min_level',
            'max_level',
            'required_base_item_id',
            'required_base_item_key',
        ];
        $unknownFields = array_values(array_diff(array_keys($data), $allowedFields));
        if ($unknownFields !== []) {
            $errors[] = "{$prefix}: nieobsługiwane pola przejścia: ".implode(', ', $unknownFields).'.';
        }
        if ($type === 'update_map_transition' && $data === []) {
            $errors[] = "{$prefix}: update_map_transition nie zawiera żadnych zmian.";

            return;
        }

        $sourceMapKey = $data['source_map_key'] ?? null;
        $destinationMapKey = $data['destination_map_key'] ?? null;
        $sourceMapId = array_key_exists('source_map_id', $data) ? $data['source_map_id'] : ($sourceMapKey === null ? $transition?->map_id : null);
        $destinationMapId = array_key_exists('destination_map_id', $data) ? $data['destination_map_id'] : ($destinationMapKey === null ? $transition?->go_map_id : null);
        $sourceX = array_key_exists('source_x', $data) ? $data['source_x'] : $transition?->x;
        $sourceY = array_key_exists('source_y', $data) ? $data['source_y'] : $transition?->y;
        $destinationX = array_key_exists('destination_x', $data) ? $data['destination_x'] : $transition?->go_x;
        $destinationY = array_key_exists('destination_y', $data) ? $data['destination_y'] : $transition?->go_y;
        $sourceMap = $this->mapDimensionsFromReference(['map_id' => $sourceMapId, 'map_key' => $sourceMapKey], $plannedMaps);
        $destinationMap = $this->mapDimensionsFromReference(['map_id' => $destinationMapId, 'map_key' => $destinationMapKey], $plannedMaps);

        if ($sourceMap === null) {
            $errors[] = "{$prefix}: podaj source_map_id istniejącej mapy albo source_map_key mapy z tego szkicu.";
        }
        if ($destinationMap === null) {
            $errors[] = "{$prefix}: podaj destination_map_id istniejącej mapy albo destination_map_key mapy z tego szkicu.";
        }

        if ($sourceMap !== null && (! is_int($sourceX) || ! is_int($sourceY)
            || $sourceX < 0 || $sourceY < 0 || $sourceX >= $sourceMap['x'] || $sourceY >= $sourceMap['y'])) {
            $errors[] = "{$prefix}: pozycja źródłowa wykracza poza mapę [{$sourceMap['name']}].";
        }
        if ($destinationMap !== null && (! is_int($destinationX) || ! is_int($destinationY)
            || $destinationX < 0 || $destinationY < 0 || $destinationX >= $destinationMap['x'] || $destinationY >= $destinationMap['y'])) {
            $errors[] = "{$prefix}: pozycja docelowa wykracza poza mapę [{$destinationMap['name']}].";
        }

        if ($sourceMap !== null && is_int($sourceX) && is_int($sourceY)) {
            $occupiedByTransition = $sourceMapId !== null && Door::query()
                ->where('map_id', $sourceMapId)
                ->where('x', $sourceX)
                ->where('y', $sourceY)
                ->when($transition, fn ($query) => $query->where('id', '!=', $transition->id))
                ->whereNotIn('id', $movingTransitionIds)
                ->exists();
            $occupiedByNpc = $sourceMapId !== null && NpcLocation::query()
                ->whereNotIn('id', $movingLocationIds)
                ->where('map_id', $sourceMapId)
                ->where('x', $sourceX)
                ->where('y', $sourceY)
                ->exists();
            $mapReference = $sourceMapId !== null ? "id:{$sourceMapId}" : "key:{$sourceMapKey}";
            $tileKey = "{$mapReference}:{$sourceX}:{$sourceY}";
            if ($occupiedByTransition || $occupiedByNpc || in_array($tileKey, $plannedTransitionTiles, true)) {
                $errors[] = "{$prefix}: na polu źródłowym {$tileKey} istnieje już NPC albo przejście.";
            }
            $plannedTransitionTiles[] = $tileKey;
        }

        $minLevel = array_key_exists('min_level', $data) ? $data['min_level'] : $transition?->min_lvl;
        $maxLevel = array_key_exists('max_level', $data) ? $data['max_level'] : $transition?->max_lvl;
        if ($minLevel !== null && (! is_int($minLevel) || $minLevel < 0)) {
            $errors[] = "{$prefix}: min_level musi być nieujemną liczbą całkowitą albo null.";
        }
        if ($maxLevel !== null && (! is_int($maxLevel) || $maxLevel < 0)) {
            $errors[] = "{$prefix}: max_level musi być nieujemną liczbą całkowitą albo null.";
        }
        if (is_int($minLevel) && is_int($maxLevel) && $maxLevel < $minLevel) {
            $errors[] = "{$prefix}: max_level nie może być mniejszy niż min_level.";
        }

        $requiredBaseItemId = $data['required_base_item_id'] ?? null;
        $requiredBaseItemKey = $data['required_base_item_key'] ?? null;
        if ($requiredBaseItemId !== null && $requiredBaseItemKey !== null) {
            $errors[] = "{$prefix}: podaj required_base_item_id albo required_base_item_key, nie oba.";
        }
        if ($requiredBaseItemId !== null
            && (! is_int($requiredBaseItemId) || ! BaseItem::query()->whereKey($requiredBaseItemId)->exists())) {
            $errors[] = "{$prefix}: required_base_item_id nie wskazuje istniejącego BaseItemu.";
        }
        if ($requiredBaseItemKey !== null
            && (! is_string($requiredBaseItemKey) || ! in_array($requiredBaseItemKey, $itemKeys, true))) {
            $errors[] = "{$prefix}: required_base_item_key musi wskazywać BaseItem utworzony wcześniej w tym commicie.";
        }
    }

    /** @param array<int, string> $errors */
    private function validateExistingItemReferences(array $operation, string $prefix, array &$errors): void
    {
        $itemIds = [];
        $this->collectItemIds($operation, $itemIds);
        $itemIds = array_values(array_unique(array_filter($itemIds, fn ($id): bool => is_int($id) && $id > 0)));

        if ($itemIds === []) {
            return;
        }

        $existingIds = BaseItem::query()->whereIn('id', $itemIds)->pluck('id')->map(fn ($id): int => (int) $id)->all();
        $missingIds = array_values(array_diff($itemIds, $existingIds));

        if ($missingIds !== []) {
            $errors[] = "{$prefix}: itemy [".implode(', ', $missingIds).'] nie istnieją; użyj istniejących ID albo placeholderów @item:key z tego commita.';
        }
    }

    /** @param array<int, int> $itemIds */
    private function collectItemIds(mixed $value, array &$itemIds, ?string $parentKey = null): void
    {
        if (! is_array($value)) {
            return;
        }

        foreach ($value as $key => $child) {
            $keyName = is_string($key) ? $key : $parentKey;

            if (in_array($keyName, ['addItems', 'removeItems', 'items', 'equippedItems'], true) && is_array($child)) {
                foreach (Arr::wrap(data_get($child, 'value')) as $itemId) {
                    if (is_numeric($itemId)) {
                        $itemIds[] = (int) $itemId;
                    }
                }
            }

            if ($keyName === 'blessing' && is_array($child) && is_numeric(data_get($child, 'value'))) {
                $itemIds[] = (int) data_get($child, 'value');
            }

            $this->collectItemIds($child, $itemIds, $keyName);
        }
    }

    /**
     * @param  array<int, array<string, mixed>>  $operations
     * @return array{0: array<string, mixed>, 1: array<string, mixed>, 2: array<string, mixed>}
     */
    private function executeOperations(array $operations, AiChangeSet $changeSet, User $user, array &$uploadedOutfits, array &$uploadedMapCopyAssets): array
    {
        $world = $changeSet->world;
        $result = [
            'created' => [
                'quests' => [],
                'dialogs' => [],
                'npcs' => [],
                'base_items' => [],
                'shops' => [],
                'shop_items' => [],
                'base_npc_loots' => [],
                'map_transitions' => [],
                'maps' => [],
                'base_npcs' => [],
                'hotels' => [],
                'hotel_rooms' => [],
            ],
            'updated' => ['quests' => [], 'dialogs' => [], 'npcs' => [], 'base_npcs' => [], 'base_items' => [], 'map_transitions' => [], 'maps' => []],
            'deleted' => ['map_transitions' => []],
            'references' => ['quests' => [], 'steps' => [], 'dialogs' => [], 'items' => [], 'maps' => [], 'base_npcs' => [], 'hotels' => [], 'shops' => [], 'map_transitions' => []],
        ];
        $before = ['quests' => [], 'dialogs' => [], 'npcs' => [], 'base_npcs' => [], 'base_items' => [], 'map_transitions' => [], 'maps' => []];

        $firstOperation = reset($operations);
        $this->mobGroups->assertUngroupedSpatialEdits($operations, lock: true);
        if ($firstOperation['type'] === 'create_npc_group') {
            $plan = $this->mobGroups->plan($operations, lock: true);
            if ($plan['fingerprint'] !== data_get($changeSet->validation, 'mob_groups.fingerprint')) {
                throw ValidationException::withMessages(['operations' => 'Dane grup zmieniły się przed zapisem. Przygotuj nowy szkic.']);
            }
            $result['npc_group_batch'] = true;
            $result['created']['npc_groups'] = [];
            foreach ($plan['groups'] as $groupPlan) {
                $group = NpcGroup::query()->create();
                $result['created']['npc_groups'][] = (int) $group->id;
                foreach ($groupPlan['members'] as $member) {
                    $npc = Npc::query()->findOrFail($member['npc_id']);
                    $before['npcs'][(string) $npc->id] = $this->snapshotNpc($npc);
                    $npc->forceFill(['group_id' => $group->id, 'manually_group_detached' => false])->save();
                    $result['updated']['npcs'][] = (int) $npc->id;
                }
            }

            return [$result, $before, $this->snapshotTouchedEntities($result)];
        }

        if ($firstOperation['type'] === 'copy_map_bundle') {
            $plan = $this->mapBundles->plan($firstOperation['data'], lockLinkedMaps: true);
            if ($plan['fingerprint'] !== data_get($changeSet->validation, 'map_bundle.fingerprint')) {
                throw ValidationException::withMessages(['operations' => 'Pakiet źródłowy lub dane docelowe zmieniły się od utworzenia szkicu. Przygotuj nowy szkic.']);
            }

            foreach ($plan['replacement']['maps'] as $map) {
                $before['maps'][(string) $map['id']] = $map;
                $result['updated']['maps'][] = $map['id'];
            }
            foreach ($plan['replacement']['doors'] as $door) {
                $before['map_transitions'][(string) $door['id']] = $door;
                $result['deleted']['map_transitions'][] = $door['id'];
            }
            foreach ($plan['npc_links'] as $npcId) {
                $npc = Npc::query()->with('locations')->findOrFail($npcId);
                $before['npcs'][(string) $npcId] = [
                    ...$npc->getAttributes(),
                    'locations' => $npc->locations->sortBy('id')->map->getAttributes()->values()->all(),
                ];
                $result['updated']['npcs'][] = $npcId;
            }
            $result['created'] = array_replace($result['created'], $this->mapBundles->copy($plan, $world, $uploadedMapCopyAssets));
            $result['map_bundle'] = true;
            $result['map_image_assets'] = $uploadedMapCopyAssets;
            $result['map_bundle_version'] = 2;
            $result['map_bundle_external_map_ids'] = array_column($plan['summary']['external_maps'], 'id');

            return [$result, $before, $this->snapshotTouchedEntities($result)];
        }

        if ($firstOperation['type'] === 'replace_hotel_rooms') {
            $hotel = Hotel::query()->lockForUpdate()->findOrFail($firstOperation['hotel_id']);
            $currentRooms = HotelRoom::query()->where('hotel_id', $hotel->id)->orderBy('id')->lockForUpdate()->get();
            $validation = $this->validateOperations($operations);
            if (! $validation['valid'] || $validation['hotel_room_fingerprint'] !== data_get($changeSet->validation, 'hotel_room_fingerprint')) {
                throw ValidationException::withMessages(['operations' => $validation['errors'] ?: ['Lista pokoi hotelu zmieniła się od przygotowania szkicu.']]);
            }
            $before['hotel_room_sets'][(string) $hotel->id] = $currentRooms->map->getAttributes()->all();
            $result['updated']['hotel_room_hotels'] = [$hotel->id];
            $keptIds = [];
            foreach ($firstOperation['data']['rooms'] as $roomData) {
                $door = Door::query()->lockForUpdate()->findOrFail($roomData['transition_id']);
                if (HotelRoom::query()->where('door_id', $door->id)->where('hotel_id', '!=', $hotel->id)->lockForUpdate()->first() !== null) {
                    throw ValidationException::withMessages(['operations' => 'Drzwi są już przypisane do innego hotelu.']);
                }
                $room = $currentRooms->firstWhere('door_id', $door->id);
                $attributes = ['hotel_id' => $hotel->id, 'door_id' => $door->id, 'base_item_id' => $roomData['item_id'], 'price' => $roomData['price']];
                if ($room === null) {
                    $room = $this->hotels->createRoom($hotel, Arr::except($attributes, ['hotel_id']));
                    $result['created']['hotel_rooms'][] = $room->id;
                } else {
                    $room->forceFill($attributes)->save();
                }
                $keptIds[] = $room->id;
            }
            HotelRoom::query()->where('hotel_id', $hotel->id)->whereNotIn('id', $keptIds)->delete();

            return [$result, $before, $this->snapshotTouchedEntities($result)];
        }

        $movingLocationIds = $this->movingLocationIds($operations);
        if ($movingLocationIds !== []) {
            $locations = NpcLocation::query()->whereKey($movingLocationIds)->orderBy('id')->lockForUpdate()->get();
            Npc::query()->whereKey($locations->pluck('npc_id'))->orderBy('id')->lockForUpdate()->get();
            $mapIds = array_merge($locations->pluck('map_id')->all(), array_column(array_column(array_filter($operations, fn (array $operation): bool => $operation['type'] === 'move_npc_location'), 'data'), 'map_id'));
            GameMap::query()->whereKey($mapIds)->orderBy('id')->lockForUpdate()->get();
            Door::query()->whereKey($this->movingTransitionIds($operations))->orderBy('id')->lockForUpdate()->get();
            $validation = $this->validateOperations($operations);
            if (! $validation['valid']) {
                throw ValidationException::withMessages(['operations' => $validation['errors']]);
            }
            foreach ($operations as $operation) {
                if (! in_array($operation['type'], ['move_npc_location', 'remove_npc_location'], true)) {
                    continue;
                }
                $data = $operation['data'];
                $location = $locations->firstWhere('id', $data['location_id']);
                $npc = Npc::query()->findOrFail($operation['npc_id']);
                $before['npcs'][(string) $npc->id] ??= $this->snapshotNpc($npc);
                if ($operation['type'] === 'remove_npc_location') {
                    $location->delete();
                } else {
                    $location->forceFill(Arr::only($data, ['map_id', 'x', 'y']))->save();
                }
                $result['updated']['npcs'][] = $npc->id;
            }
        }

        foreach ($operations as $operation) {
            if ($operation['type'] === 'clone_map') {
                $data = $operation['data'];
                $source = GameMap::query()->findOrFail($data['source_map_id']);
                $map = $this->mapBundles->cloneMap($source, $data['name'], $world, $uploadedMapCopyAssets);
                $result['created']['maps'][] = $map->id;
                $result['references']['maps'][$operation['key']] = $map->id;
            }

            if ($operation['type'] === 'create_map') {
                $data = $operation['data'];
                $mime = str_starts_with($data['image_data_uri'], 'data:image/png') ? 'png' : 'jpg';
                $fileName = Str::slug($data['name']).'-'.Str::lower(Str::random(10)).'.'.$mime;
                $map = $this->mapService->store($data['image_data_uri'], $fileName, $data['name'], $world);
                if (isset($data['collision'])) {
                    $map->forceFill(['col' => $data['collision']])->save();
                } elseif (isset($data['blocked_tiles'])) {
                    $map->forceFill(['col' => $this->collisionWithTiles($map, $data['blocked_tiles'], '1')])->save();
                }
                $result['created']['maps'][] = $map->id;
                $result['references']['maps'][$operation['key']] = $map->id;
            }

            if ($operation['type'] === 'create_base_npc') {
                $data = $operation['data'];
                $baseNpc = $this->baseNpcService->storeSimpleForWorld([
                    'image' => $data['image_data_uri'],
                    'name' => $data['name'],
                    'lvl' => $data['level'],
                    'rank' => $data['rank'],
                    'category' => $data['category'],
                ], $world);
                $baseNpc->forceFill([
                    'profession' => $data['profession'] ?? Profession::w->value,
                    'type' => $data['type'] ?? 0,
                    'wt' => $data['facing'] ?? 0,
                    'draw_offset_x' => $data['draw_offset_x'] ?? 0,
                    'draw_offset_y' => $data['draw_offset_y'] ?? 0,
                    'is_aggressive' => $data['is_aggressive'] ?? ($data['category'] === BaseNpcCategory::MOB->value),
                    'divine_intervention' => $data['divine_intervention'] ?? false,
                    'guaranteed_loot' => $data['guaranteed_loot'] ?? false,
                    'min_respawn_time' => $data['min_respawn_time'] ?? null,
                    'max_respawn_time' => $data['max_respawn_time'] ?? null,
                ])->save();
                $result['created']['base_npcs'][] = $baseNpc->id;
                $result['references']['base_npcs'][$operation['key']] = $baseNpc->id;
            }
        }

        foreach ($operations as $operation) {
            if (! in_array($operation['type'], ['rename_map', 'update_map_collisions', 'update_map_image'], true)) {
                continue;
            }

            $map = GameMap::query()->lockForUpdate()->findOrFail($this->resolveMapId($operation, $result['references']));
            if (! in_array($map->id, $result['created']['maps'], true)) {
                $before['maps'][(string) $map->id] ??= $this->snapshotMap($map);
                $result['updated']['maps'][] = $map->id;
            }
            $data = $operation['data'];
            if ($operation['type'] === 'update_map_image') {
                if ($map->src !== $data['expected_src']) {
                    throw ValidationException::withMessages(['operations' => 'Grafika mapy zmieniła się od przygotowania szkicu.']);
                }
                $assetsBefore = count($uploadedMapCopyAssets);
                $this->mapService->replaceImageForWorld($map, $data['image_data_uri'], $world, $uploadedMapCopyAssets);
                $result['map_image_assets'] = array_merge(
                    $result['map_image_assets'] ?? [],
                    array_slice($uploadedMapCopyAssets, $assetsBefore),
                );

                continue;
            }

            if ($operation['type'] === 'rename_map') {
                if (isset($data['expected_name']) && $map->name !== $data['expected_name']) {
                    throw ValidationException::withMessages(['operations' => 'Aktualna nazwa mapy różni się od expected_name.']);
                }
                $this->mapService->updateName($map, $data['name']);

                continue;
            }

            $collision = $data['mode'] === 'replace'
                ? $data['collision']
                : $this->collisionWithTiles($map, $data['tiles'], $data['mode'] === 'block' ? '1' : '0');
            $map->forceFill(['col' => $collision])->save();
        }

        foreach ($operations as $operation) {
            if (! in_array($operation['type'], ['create_base_item', 'clone_base_item', 'update_base_item'], true)) {
                continue;
            }

            $data = $operation['data'] ?? [];
            if ($operation['type'] === 'create_base_item') {
                $baseItem = new BaseItem;
                $baseItem->forceFill([
                    'name' => $data['name'],
                    'category' => $data['category'],
                    'rarity' => $data['rarity'],
                    'price' => $data['price'],
                    'currency' => $data['currency'],
                    'specific_currency_price' => $data['specific_currency_price'] ?? null,
                    'attributes' => $data['attributes'] ?? null,
                    'attribute_points' => $data['attribute_points'] ?? null,
                    'manual_attribute_points' => $data['manual_attribute_points'] ?? null,
                    'reverse_attributes' => $data['reverse_attributes'] ?? null,
                    'edited_manually' => true,
                    'src' => '',
                    'stats' => '',
                    'cl' => 0,
                    'pr' => 0,
                ])->save();
            } elseif ($operation['type'] === 'clone_base_item') {
                $sourceBaseItem = BaseItem::query()->findOrFail($operation['source_base_item_id']);
                $baseItem = $sourceBaseItem->replicate();
                $baseItem->forceFill(['stats' => '', 'edited_manually' => true])->save();
                $this->applyBaseItemData($baseItem, $data);
                if (isset($data['outfit'])) {
                    $outfit = $data['outfit'];
                    $directory = $outfit['directory'] ?? '';
                    if (! empty($outfit['new_directory'])) {
                        $directory = $this->outfits->createDirectory($user, $directory, $outfit['new_directory'], 'mcp', $world);
                    }

                    $src = $this->outfits->uploadDataUri($user, $directory, $outfit['image_data_uri'], $outfit['filename'], $world);
                    $uploadedOutfits[] = $src;
                    $this->assignClonedItemOutfit($baseItem, $outfit, $src);
                    $result['outfits'][] = ['base_item_id' => $baseItem->id, 'src' => $src];
                }
            } else {
                $baseItem = BaseItem::query()->findOrFail($operation['item_id']);
                $before['base_items'][(string) $baseItem->id] ??= $this->snapshotBaseItem($baseItem);
                $this->applyBaseItemData($baseItem, $data);
                $result['updated']['base_items'][] = $baseItem->id;
            }

            if ($operation['type'] !== 'update_base_item') {
                if ($operation['type'] === 'create_base_item') {
                    $this->applyBaseItemData($baseItem, $data);
                }
                $result['created']['base_items'][] = $baseItem->id;
                $result['references']['items'][$operation['key']] = $baseItem->id;
            }
        }

        foreach ($operations as $operation) {
            if (! in_array($operation['type'], ['create_map_transition', 'update_map_transition', 'delete_map_transition'], true)) {
                continue;
            }

            if ($operation['type'] === 'create_map_transition') {
                $transition = new Door;
                $transition->forceFill($this->mapTransitionFields($operation['data'], $result['references']))->save();
                $result['created']['map_transitions'][] = $transition->id;
                if (isset($operation['key'])) {
                    $result['references']['map_transitions'][$operation['key']] = $transition->id;
                }

                continue;
            }

            $transition = Door::query()->lockForUpdate()->findOrFail($operation['transition_id']);
            $before['map_transitions'][(string) $transition->id] ??= $this->snapshotMapTransition($transition);

            if ($operation['type'] === 'delete_map_transition') {
                if (HotelRoom::query()->where('door_id', $transition->id)->lockForUpdate()->first() !== null) {
                    throw ValidationException::withMessages(['operations' => 'Drzwi są już przypisane do pokoju hotelowego.']);
                }
                $result['deleted']['map_transitions'][] = $transition->id;
                $transition->delete();

                continue;
            }

            $transition->forceFill($this->mapTransitionFields(
                $operation['data'],
                $result['references'],
                $transition,
            ))->save();
            $result['updated']['map_transitions'][] = $transition->id;
        }

        foreach ($operations as $operation) {
            if ($operation['type'] !== 'create_shop') {
                continue;
            }
            $data = $operation['data'];
            $fields = Arr::only($data, ['name', 'buy_price_percent', 'sell_price_percent', 'max_buy_price', 'binds_items_permanently', 'currency_item_id']);
            $fields['binds_items_permanently'] ??= false;
            if (isset($data['currency_item_key'])) {
                $fields['currency_item_id'] = $result['references']['items'][$data['currency_item_key']];
            }
            $shop = Shop::query()->create($fields);
            $result['created']['shops'][] = $shop->id;
            $result['references']['shops'][$operation['key']] = $shop->id;
        }

        foreach ($operations as $operation) {
            if ($operation['type'] !== 'create_hotel') {
                continue;
            }

            $data = $operation['data'];
            $hotel = $this->hotels->create(Arr::only($data, ['name', 'currency', 'period']));
            $result['created']['hotels'][] = $hotel->id;
            $result['references']['hotels'][$operation['key']] = $hotel->id;

            foreach ($data['rooms'] as $room) {
                $doorId = $room['transition_id'] ?? $result['references']['map_transitions'][$room['transition_key']];
                $door = Door::query()->lockForUpdate()->findOrFail($doorId);
                if (HotelRoom::query()->where('door_id', $door->id)->lockForUpdate()->first() !== null) {
                    throw ValidationException::withMessages(['operations' => 'Drzwi są już przypisane do pokoju hotelowego.']);
                }

                $hotelRoom = $this->hotels->createRoom($hotel, [
                    'door_id' => $door->id,
                    'base_item_id' => $this->resolveItemId($room, $result['references']),
                    'price' => $room['price'],
                ]);
                $result['created']['hotel_rooms'][] = $hotelRoom->id;
            }
        }

        foreach ($operations as $operation) {
            if ($operation['type'] !== 'create_quest') {
                continue;
            }

            $quest = Quest::query()->create(['name' => $operation['data']['name']]);
            $result['created']['quests'][] = $quest->id;
            $result['references']['quests'][$operation['key']] = $quest->id;
            $stepsByKey = [];

            foreach ($operation['data']['steps'] as $stepData) {
                $step = $quest->steps()->create([
                    'name' => $stepData['name'],
                    'description' => $stepData['description'],
                    'visible_in_quest_list' => $stepData['visible_in_quest_list'] ?? true,
                    'auto_advance_next_day' => $stepData['auto_advance_next_day'] ?? false,
                    'auto_advance_to_step_id' => null,
                ]);
                $stepsByKey[$stepData['key']] = $step;
                $result['references']['steps'][$operation['key'].':'.$stepData['key']] = $step->id;
            }

            foreach ($operation['data']['steps'] as $stepData) {
                $step = $stepsByKey[$stepData['key']];
                if (isset($stepData['auto_progress'])) {
                    $this->replaceQuestStepAutoProgress($step, $stepData['auto_progress']);
                }

                if (array_key_exists('auto_advance_to_step_key', $stepData)) {
                    $step->forceFill([
                        'auto_advance_to_step_id' => $stepData['auto_advance_to_step_key'] === null
                            ? null
                            : $stepsByKey[$stepData['auto_advance_to_step_key']]->id,
                    ])->save();
                }
            }
        }

        foreach ($operations as $operation) {
            if ($operation['type'] !== 'patch_quest') {
                continue;
            }

            $quest = Quest::query()->findOrFail($operation['quest_id']);
            $before['quests'][(string) $quest->id] ??= $this->snapshotQuest($quest);
            $data = $operation['data'];

            if (array_key_exists('name', $data)) {
                $quest->forceFill(['name' => $data['name']])->save();
            }

            foreach ($data['steps'] ?? [] as $stepData) {
                $step = $quest->steps()->findOrFail($stepData['step_id']);
                $fields = Arr::only($stepData, [
                    'name',
                    'description',
                    'visible_in_quest_list',
                    'auto_advance_next_day',
                    'auto_advance_to_step_id',
                ]);
                if (array_key_exists('auto_advance_next_day', $stepData)
                    && $stepData['auto_advance_next_day'] === false
                    && ! array_key_exists('auto_advance_to_step_id', $stepData)) {
                    $fields['auto_advance_to_step_id'] = null;
                }
                if ($fields !== []) {
                    $step->forceFill($fields)->save();
                }

                if (array_key_exists('auto_progress', $stepData)) {
                    $this->replaceQuestStepAutoProgress($step, $stepData['auto_progress']);
                }
            }

            $result['updated']['quests'][] = $quest->id;
        }

        foreach ($operations as $operation) {
            if (! in_array($operation['type'], ['create_dialog', 'replace_dialog', 'patch_dialog'], true)) {
                continue;
            }

            $data = $this->resolvePlaceholders($operation['data'], $result['references']);
            $nodes = $data['nodes'] ?? [];
            foreach ($nodes as &$node) {
                if (isset($node['shop_key'])) {
                    $node['shop_id'] = $result['references']['shops'][$node['shop_key']];
                    unset($node['shop_key']);
                }
                if (isset($node['hotel_key'])) {
                    $node['hotel_id'] = $result['references']['hotels'][$node['hotel_key']];
                    unset($node['hotel_key']);
                }
            }
            unset($node);
            $data['nodes'] = $nodes;

            if ($operation['type'] === 'patch_dialog') {
                $dialog = Dialog::query()->findOrFail($operation['dialog_id']);
                $before['dialogs'][(string) $dialog->id] ??= $this->snapshotDialog($dialog);
                $result['updated']['dialogs'][] = $dialog->id;
                $this->patchDialogGraph($dialog, $data);

                continue;
            }

            if ($operation['type'] === 'create_dialog') {
                $dialog = Dialog::query()->create(['name' => $data['name']]);
                $result['created']['dialogs'][] = $dialog->id;
                $result['references']['dialogs'][$operation['key']] = $dialog->id;
            } else {
                $dialog = Dialog::query()->findOrFail($operation['dialog_id']);
                $before['dialogs'][(string) $dialog->id] = $this->snapshotDialog($dialog);
                $result['updated']['dialogs'][] = $dialog->id;
                $this->deleteDialogGraph($dialog);
                $dialog->update(['name' => $data['name']]);
            }

            $this->createDialogGraph($dialog, $data);
        }

        foreach ($operations as $operation) {
            if ($operation['type'] === 'assign_dialog_to_npc') {
                $npc = Npc::query()->findOrFail($operation['npc_id']);
                $before['npcs'][(string) $npc->id] ??= $this->snapshotNpc($npc);
                $npc->forceFill(['dialog_id' => $this->resolveDialogId($operation, $result['references'])])->save();
                $result['updated']['npcs'][] = $npc->id;
            }

            if ($operation['type'] === 'place_npc') {
                $npc = new Npc;
                $npc->forceFill([
                    'base_npc_id' => $this->resolveBaseNpcId($operation, $result['references']),
                    'dialog_id' => isset($operation['dialog_id']) || isset($operation['dialog_key'])
                        ? $this->resolveDialogId($operation, $result['references'])
                        : null,
                    'enabled' => $operation['enabled'] ?? true,
                    'auto_start_dialog' => $operation['auto_start_dialog'] ?? false,
                    'auto_start_dialog_range' => $operation['auto_start_dialog_range'] ?? 1,
                ])->save();

                foreach ($operation['locations'] as $location) {
                    $npc->locations()->create([
                        'map_id' => $this->resolveMapId($location, $result['references']),
                        'x' => $location['x'],
                        'y' => $location['y'],
                    ]);
                }

                $result['created']['npcs'][] = $npc->id;
            }

            if ($operation['type'] === 'attach_item_to_shop') {
                $shopId = $operation['shop_id'] ?? $result['references']['shops'][$operation['shop_key']];
                Shop::query()->lockForUpdate()->findOrFail($shopId);
                $itemId = $this->resolveItemId($operation, $result['references']);
                $position = $this->resolvedShopPosition($operation);
                if (ShopItem::query()->where('shop_id', $shopId)
                    ->where(fn ($query) => $query->where('position', $position)->orWhere('item_id', $itemId))->exists()) {
                    throw ValidationException::withMessages(['operations' => 'Pozycja lub przedmiot w sklepie są już zajęte. Przygotuj nowy szkic.']);
                }
                $shopItem = new ShopItem;
                $shopItem->forceFill([
                    'shop_id' => $shopId,
                    'item_id' => $itemId,
                    'position' => $position,
                ])->save();
                $result['created']['shop_items'][] = $shopItem->id;
            }

            if ($operation['type'] === 'update_base_npc') {
                $npc = BaseNpc::query()->lockForUpdate()->findOrFail($operation['base_npc_id']);
                if ((bool) $npc->guaranteed_loot !== $operation['data']['expected_guaranteed_loot']) {
                    throw ValidationException::withMessages(['operations' => 'Flaga guaranteed_loot zmieniła się przed zastosowaniem szkicu.']);
                }
                $before['base_npcs'][(string) $npc->id] ??= $this->snapshotBaseNpc($npc);
                $npc->forceFill(['guaranteed_loot' => $operation['data']['guaranteed_loot']])->save();
                $result['updated']['base_npcs'][] = $npc->id;
            }

            if ($operation['type'] === 'rename_base_npc') {
                $npc = BaseNpc::query()->lockForUpdate()->findOrFail($operation['base_npc_id']);
                if ($npc->name !== $operation['data']['expected_name']) {
                    throw ValidationException::withMessages(['operations' => 'Nazwa BaseNPC zmieniła się przed zastosowaniem szkicu.']);
                }
                $before['base_npcs'][(string) $npc->id] ??= $this->snapshotBaseNpc($npc);
                $npc->forceFill(['name' => $operation['data']['name']])->save();
                $result['updated']['base_npcs'][] = $npc->id;
                $result['renamed_base_npcs'][] = $npc->id;
            }

            if ($operation['type'] === 'attach_item_to_base_npc_loot') {
                $npc = BaseNpc::query()->findOrFail($this->resolveBaseNpcId($operation, $result['references']));
                $item = BaseItem::query()->findOrFail($this->resolveItemId($operation, $result['references']));
                $baseNpcLoot = new BaseNpcLoot;
                $baseNpcLoot->forceFill([
                    'base_npc_id' => $npc->id,
                    'base_item_id' => $item->id,
                    'destroy_on_level_gap' => $operation['data']['destroy_on_level_gap'] ?? BaseNpcLoot::suggestDestroyOnLevelGap($npc, $item),
                ])->save();
                $result['created']['base_npc_loots'][] = $baseNpcLoot->id;
            }

            if ($operation['type'] === 'update_base_npc_loot') {
                $loot = BaseNpcLoot::query()->where('base_npc_id', $operation['base_npc_id'])
                    ->where('base_item_id', $operation['item_id'])->lockForUpdate()->sole();
                if ((bool) $loot->destroy_on_level_gap !== $operation['data']['expected_destroy_on_level_gap']) {
                    throw ValidationException::withMessages(['operations' => 'Flaga łupu zmieniła się przed zastosowaniem szkicu.']);
                }
                $before['base_npc_loots'][(string) $loot->id] = $this->snapshotBaseNpcLoot($loot, includePolicy: true);
                $loot->forceFill(['destroy_on_level_gap' => $operation['data']['destroy_on_level_gap']])->save();
                $result['updated']['base_npc_loots'][] = $loot->id;
            }
        }

        $result['created'] = array_map(fn (array $ids): array => array_values(array_unique($ids)), $result['created']);
        $result['updated'] = array_map(fn (array $ids): array => array_values(array_unique($ids)), $result['updated']);
        $result['deleted'] = array_map(fn (array $ids): array => array_values(array_unique($ids)), $result['deleted']);

        $this->assertQuestProgressOperationsApplied($operations, $result['references']);

        return [$result, $before, $this->snapshotTouchedEntities($result)];
    }

    /** @param array<string, mixed>|null $autoProgressData */
    private function replaceQuestStepAutoProgress(QuestStep $step, ?array $autoProgressData): void
    {
        $existingAutoProgress = $step->autoProgress()->first();
        if ($autoProgressData === null) {
            if ($existingAutoProgress !== null) {
                $existingAutoProgress->mobs()->delete();
                $existingAutoProgress->delete();
            }

            return;
        }

        $autoProgress = $step->autoProgress()->updateOrCreate([], [
            'type' => $autoProgressData['type'],
            'time_seconds' => $autoProgressData['type'] === 'time' ? $autoProgressData['time_seconds'] : null,
        ]);
        $autoProgress->mobs()->delete();

        if ($autoProgressData['type'] !== 'mobs') {
            return;
        }

        foreach ($autoProgressData['mobs'] as $mobData) {
            $autoProgress->mobs()->create([
                'base_npc_id' => $mobData['type'] === 'base_npc' ? $mobData['base_npc_id'] : null,
                'mob_species_id' => $mobData['type'] === 'mob_species' ? $mobData['mob_species_id'] : null,
                'quantity' => $mobData['quantity'],
            ]);
        }
    }

    /** @return array<string, mixed>|null */
    private function normalizedQuestStepAutoProgress(?QuestStepAutoProgress $autoProgress): ?array
    {
        if ($autoProgress === null) {
            return null;
        }

        return $this->normalizedQuestStepAutoProgressData([
            'type' => $autoProgress->type,
            'time_seconds' => $autoProgress->time_seconds,
            'mobs' => $autoProgress->mobs->map(fn (QuestStepAutoProgressMob $mob): array => [
                'type' => $mob->mob_species_id === null ? 'base_npc' : 'mob_species',
                'base_npc_id' => $mob->base_npc_id,
                'mob_species_id' => $mob->mob_species_id,
                'quantity' => $mob->quantity,
            ])->all(),
        ]);
    }

    /** @param array<string, mixed>|null $autoProgressData @return array<string, mixed>|null */
    private function normalizedQuestStepAutoProgressData(?array $autoProgressData): ?array
    {
        if ($autoProgressData === null) {
            return null;
        }

        $type = $autoProgressData['type'];
        $mobs = collect($autoProgressData['mobs'] ?? [])
            ->map(fn (array $mob): array => [
                'type' => $mob['type'],
                'base_npc_id' => $mob['type'] === 'base_npc' ? (int) $mob['base_npc_id'] : null,
                'mob_species_id' => $mob['type'] === 'mob_species' ? (int) $mob['mob_species_id'] : null,
                'quantity' => (int) $mob['quantity'],
            ])
            ->sortBy(fn (array $mob): string => $mob['type'].':'.($mob['base_npc_id'] ?? $mob['mob_species_id']))
            ->values()
            ->all();

        return [
            'type' => $type,
            'time_seconds' => $type === 'time' ? (int) $autoProgressData['time_seconds'] : null,
            'mobs' => $type === 'mobs' ? $mobs : [],
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $operations
     * @param  array<string, mixed>  $references
     */
    private function assertQuestProgressOperationsApplied(array $operations, array $references): void
    {
        foreach ($operations as $operation) {
            if (! in_array($operation['type'], ['create_quest', 'patch_quest'], true)) {
                continue;
            }

            foreach ($operation['data']['steps'] ?? [] as $stepData) {
                $progressFields = ['auto_progress', 'auto_advance_next_day', 'auto_advance_to_step_key', 'auto_advance_to_step_id'];
                if (array_intersect($progressFields, array_keys($stepData)) === []) {
                    continue;
                }

                $stepId = $operation['type'] === 'create_quest'
                    ? data_get($references, 'steps.'.$operation['key'].':'.$stepData['key'])
                    : $stepData['step_id'];
                $step = QuestStep::query()->with('autoProgress.mobs')->findOrFail($stepId);

                if (array_key_exists('auto_progress', $stepData)) {
                    $actual = $this->normalizedQuestStepAutoProgress($step->autoProgress);
                    $expected = $this->normalizedQuestStepAutoProgressData($stepData['auto_progress']);
                    if ($this->canonicalJson($actual ?? []) !== $this->canonicalJson($expected ?? [])) {
                        throw ValidationException::withMessages([
                            'operations' => "Odczyt kontrolny kroku questa [{$stepId}] nie potwierdził zapisania automatycznego postępu.",
                        ]);
                    }
                }

                if (array_key_exists('auto_advance_next_day', $stepData)
                    && (bool) $step->auto_advance_next_day !== $stepData['auto_advance_next_day']) {
                    throw ValidationException::withMessages([
                        'operations' => "Odczyt kontrolny kroku questa [{$stepId}] nie potwierdził przejścia następnego dnia.",
                    ]);
                }

                $targetField = $operation['type'] === 'create_quest'
                    ? 'auto_advance_to_step_key'
                    : 'auto_advance_to_step_id';
                if (! array_key_exists($targetField, $stepData)) {
                    continue;
                }

                $expectedTargetStepId = $operation['type'] === 'create_quest' && $stepData[$targetField] !== null
                    ? data_get($references, 'steps.'.$operation['key'].':'.$stepData[$targetField])
                    : $stepData[$targetField];
                if ($step->auto_advance_to_step_id !== $expectedTargetStepId) {
                    throw ValidationException::withMessages([
                        'operations' => "Odczyt kontrolny kroku questa [{$stepId}] nie potwierdził docelowego kroku automatycznego przejścia.",
                    ]);
                }
            }
        }
    }

    /** @param array<string, mixed> $data */
    private function createDialogGraph(Dialog $dialog, array $data): void
    {
        $nodes = [];
        $options = [];

        foreach ($data['nodes'] as $nodeData) {
            $node = $dialog->nodes()->create([
                'type' => $nodeData['type'] ?? 'special',
                'position' => $nodeData['position'] ?? ['x' => 0, 'y' => 0],
                'content' => $nodeData['content'] ?? null,
                'action_data' => $nodeData['action_data'] ?? null,
                'additional_actions' => $nodeData['additional_actions'] ?? null,
                'shop_id' => $nodeData['shop_id'] ?? null,
                'hotel_id' => $nodeData['hotel_id'] ?? null,
            ]);
            $nodes[$nodeData['key']] = $node;

            foreach ($nodeData['options'] ?? [] as $optionIndex => $optionData) {
                $option = $node->options()->create([
                    'label' => $optionData['label'],
                    'rules' => $optionData['rules'] ?? null,
                    'additional_action' => $optionData['additional_action'] ?? null,
                    'additional_actions' => $optionData['additional_actions'] ?? null,
                    'cooldown' => $optionData['cooldown'] ?? null,
                    'order' => $optionData['order'] ?? $optionIndex,
                ]);
                $options[$nodeData['key'].':'.$optionData['key']] = $option;
            }
        }

        foreach ($data['edges'] ?? [] as $edgeData) {
            $edge = new DialogEdge;
            $edge->forceFill([
                'source_dialog_id' => $dialog->id,
                'source_node_id' => isset($edgeData['source_node_key']) ? $nodes[$edgeData['source_node_key']]->id : null,
                'source_option_id' => isset($edgeData['source_option_key'])
                    ? $options[$edgeData['source_node_key'].':'.$edgeData['source_option_key']]->id
                    : null,
                'source_handle' => $edgeData['source_handle'] ?? null,
                'target_node_id' => $nodes[$edgeData['target_node_key']]->id,
                'rules' => $edgeData['rules'] ?? null,
            ])->save();
        }
    }

    /** @param array<string, mixed> $data */
    private function patchDialogGraph(Dialog $dialog, array $data): void
    {
        if (array_key_exists('name', $data)) {
            $dialog->update(['name' => $data['name']]);
        }

        $deleteNodeIds = array_map('intval', $data['delete_node_ids'] ?? []);
        $deleteOptionIds = array_map('intval', $data['delete_option_ids'] ?? []);
        $deleteEdgeIds = array_map('intval', $data['delete_edge_ids'] ?? []);

        if ($deleteNodeIds !== []) {
            $optionIds = DialogNodeOption::query()->whereIn('node_id', $deleteNodeIds)->pluck('id');
            DialogEdge::query()
                ->where('source_dialog_id', $dialog->id)
                ->where(function ($query) use ($deleteNodeIds, $optionIds): void {
                    $query->whereIn('source_node_id', $deleteNodeIds)
                        ->orWhereIn('target_node_id', $deleteNodeIds)
                        ->orWhereIn('source_option_id', $optionIds);
                })
                ->delete();
            DialogNodeOption::query()->whereIn('node_id', $deleteNodeIds)->delete();
            DialogNode::query()->whereIn('id', $deleteNodeIds)->delete();
        }

        if ($deleteOptionIds !== []) {
            DialogEdge::query()->where('source_dialog_id', $dialog->id)->whereIn('source_option_id', $deleteOptionIds)->delete();
            DialogNodeOption::query()->whereIn('id', $deleteOptionIds)->delete();
        }

        if ($deleteEdgeIds !== []) {
            DialogEdge::query()->where('source_dialog_id', $dialog->id)->whereIn('id', $deleteEdgeIds)->delete();
        }

        $nodesByKey = [];
        $optionsByKey = [];

        foreach ($data['nodes'] ?? [] as $nodeData) {
            if (isset($nodeData['id'])) {
                $node = DialogNode::query()
                    ->where('source_dialog_id', $dialog->id)
                    ->findOrFail($nodeData['id']);
            } else {
                $node = $dialog->nodes()->create([
                    'type' => $nodeData['type'] ?? 'special',
                    'position' => $nodeData['position'] ?? ['x' => 0, 'y' => 0],
                    'content' => $nodeData['content'] ?? null,
                    'action_data' => $nodeData['action_data'] ?? null,
                    'additional_actions' => $nodeData['additional_actions'] ?? null,
                    'shop_id' => $nodeData['shop_id'] ?? null,
                    'hotel_id' => $nodeData['hotel_id'] ?? null,
                ]);
            }

            $nodeFields = array_intersect_key($nodeData, array_flip([
                'type', 'position', 'content', 'action_data', 'additional_actions', 'shop_id', 'hotel_id',
            ]));
            if (is_array($nodeFields['action_data'] ?? null)
                && ($nodeFields['type'] ?? $node->type) === 'special'
                && ! array_key_exists('effects', $nodeFields['action_data'])
                && isset($node->action_data['effects'])) {
                $nodeFields['action_data']['effects'] = $node->action_data['effects'];
            }
            if ($node->exists && $nodeFields !== []) {
                $node->forceFill($nodeFields)->save();
            }

            if (isset($nodeData['key'])) {
                $nodesByKey[$nodeData['key']] = $node;
            }

            foreach ($nodeData['options'] ?? [] as $optionIndex => $optionData) {
                if (isset($optionData['id'])) {
                    $option = $node->options()->findOrFail($optionData['id']);
                } else {
                    $option = $node->options()->create([
                        'label' => $optionData['label'],
                        'rules' => $optionData['rules'] ?? null,
                        'additional_action' => $optionData['additional_action'] ?? null,
                        'additional_actions' => $optionData['additional_actions'] ?? null,
                        'cooldown' => $optionData['cooldown'] ?? null,
                        'order' => $optionData['order'] ?? $optionIndex,
                    ]);
                }

                $optionFields = array_intersect_key($optionData, array_flip([
                    'label', 'rules', 'additional_action', 'additional_actions', 'cooldown', 'order',
                ]));
                if ($option->exists && $optionFields !== []) {
                    $option->forceFill($optionFields)->save();
                }

                if (isset($optionData['key'])) {
                    $optionsByKey[($nodeData['key'] ?? 'node-'.$node->id).':'.$optionData['key']] = $option;
                }
            }
        }

        foreach ($data['edges'] ?? [] as $edgeData) {
            $edge = isset($edgeData['id'])
                ? $dialog->edges()->findOrFail($edgeData['id'])
                : new DialogEdge;

            $fields = array_intersect_key($edgeData, array_flip(['source_handle', 'rules']));
            $fields['source_dialog_id'] = $dialog->id;

            foreach (['source_node', 'target_node'] as $reference) {
                $idField = $reference.'_id';
                $keyField = $reference.'_key';
                if (array_key_exists($idField, $edgeData)) {
                    $fields[$idField] = $edgeData[$idField];
                } elseif (isset($edgeData[$keyField])) {
                    $fields[$idField] = $nodesByKey[$edgeData[$keyField]]->id;
                }
            }

            if (array_key_exists('source_option_id', $edgeData)) {
                $fields['source_option_id'] = $edgeData['source_option_id'];
            } elseif (isset($edgeData['source_option_key'])) {
                $sourceNodeReference = $edgeData['source_node_key'] ?? 'node-'.$edgeData['source_node_id'];
                $fields['source_option_id'] = $optionsByKey[$sourceNodeReference.':'.$edgeData['source_option_key']]->id;
            }

            $edge->forceFill($fields)->save();
        }

        $dialog->unsetRelation('nodes')->unsetRelation('edges');
        $positions = $this->dialogLayoutService->calculate($dialog->fresh());
        $this->dialogLayoutService->save($dialog, $positions);
    }

    private function deleteDialogGraph(Dialog $dialog): void
    {
        $dialog->edges()->delete();
        DialogNodeOption::query()->whereIn('node_id', $dialog->nodes()->pluck('id'))->delete();
        $dialog->nodes()->delete();
    }

    /** @return array<string, mixed> */
    private function snapshotTouchedEntities(array $result): array
    {
        $questIds = array_values(array_unique(array_merge(
            data_get($result, 'created.quests', []),
            data_get($result, 'updated.quests', []),
        )));
        $dialogIds = array_values(array_unique(array_merge(
            data_get($result, 'created.dialogs', []),
            data_get($result, 'updated.dialogs', []),
        )));
        $npcIds = array_values(array_unique(array_merge(
            data_get($result, 'created.npcs', []),
            data_get($result, 'updated.npcs', []),
        )));
        $baseItemIds = array_values(array_unique(array_merge(
            data_get($result, 'created.base_items', []),
            data_get($result, 'updated.base_items', []),
        )));
        $shopItemIds = data_get($result, 'created.shop_items', []);
        $baseNpcLootIds = array_values(array_unique(array_merge(
            data_get($result, 'created.base_npc_loots', []),
            data_get($result, 'updated.base_npc_loots', []),
        )));
        $mapTransitionIds = array_values(array_unique(array_merge(
            data_get($result, 'created.map_transitions', []),
            data_get($result, 'updated.map_transitions', []),
            data_get($result, 'deleted.map_transitions', []),
        )));
        $mapIds = array_values(array_unique(array_merge(
            data_get($result, 'created.maps', []),
            data_get($result, 'updated.maps', []),
        )));
        $baseNpcIds = array_values(array_unique(array_merge(
            data_get($result, 'created.base_npcs', []),
            data_get($result, 'updated.base_npcs', []),
        )));

        $bundleSnapshots = [];
        if ($result['map_bundle'] ?? false) {
            $bundleSnapshots['map_bundle'] = [
                'maps' => GameMap::query()->whereKey($mapIds)->orderBy('id')->get()->map->getAttributes()->all(),
                'base_npcs' => BaseNpc::query()->whereKey($baseNpcIds)->orderBy('id')->get()->map->getAttributes()->all(),
                'npcs' => Npc::query()->whereKey($npcIds)->orderBy('id')->get()->map->getAttributes()->all(),
                ...(($result['map_bundle_version'] ?? 1) >= 2 ? [
                    'locations' => NpcLocation::query()->whereIn('map_id', $mapIds)->orderBy('id')->get()->map->getAttributes()->all(),
                    'doors' => Door::query()->where(fn ($query) => $query->whereIn('map_id', $mapIds)->orWhereIn('go_map_id', $mapIds))
                        ->orderBy('id')->get()->map->getAttributes()->all(),
                ] : []),
            ];
        }

        $groupSnapshots = [];
        if (data_get($result, 'created.npc_groups', []) !== []) {
            $groupSnapshots['npc_groups'] = NpcGroup::query()->whereKey($result['created']['npc_groups'])
                ->with(['npcs' => fn ($query) => $query->orderBy('id')])->orderBy('id')->get()
                ->map(fn (NpcGroup $group): array => ['id' => (int) $group->id, 'npc_ids' => $group->npcs->pluck('id')->all()])->all();
        }
        $shopSnapshots = [];
        if (data_get($result, 'created.shops', []) !== []) {
            $shopSnapshots['shops'] = Shop::query()->whereKey($result['created']['shops'])->orderBy('id')->get()->map->getAttributes()->all();
        }

        $hotelSnapshots = [];
        $hotelIds = array_values(array_unique(array_merge(data_get($result, 'created.hotels', []), data_get($result, 'updated.hotel_room_hotels', []))));
        if ($hotelIds !== []) {
            $hotelSnapshots['hotels'] = Hotel::query()->whereKey($hotelIds)
                ->with(['rooms' => fn ($rooms) => $rooms->orderBy('id'), 'rooms.door'])
                ->orderBy('id')->get()->map(fn (Hotel $hotel): array => [
                    'hotel' => $hotel->getAttributes(),
                    'rooms' => $hotel->rooms->map(fn (HotelRoom $room): array => [
                        'room' => $room->getAttributes(),
                        'door' => $this->snapshotMapTransition($room->door),
                    ])->all(),
                ])->all();
        }

        return [
            ...$bundleSnapshots,
            ...$groupSnapshots,
            ...$hotelSnapshots,
            ...$shopSnapshots,
            'quests' => Quest::query()->whereIn('id', $questIds)->orderBy('id')->get()
                ->mapWithKeys(fn (Quest $quest): array => [(string) $quest->id => $this->snapshotQuest($quest)])->all(),
            'dialogs' => Dialog::query()->whereIn('id', $dialogIds)->orderBy('id')->get()
                ->mapWithKeys(fn (Dialog $dialog): array => [(string) $dialog->id => $this->snapshotDialog($dialog)])->all(),
            'npcs' => Npc::query()->whereIn('id', $npcIds)->orderBy('id')->get()
                ->mapWithKeys(fn (Npc $npc): array => [(string) $npc->id => $this->snapshotNpc($npc)])->all(),
            'base_items' => BaseItem::query()->whereIn('id', $baseItemIds)->orderBy('id')->get()
                ->mapWithKeys(fn (BaseItem $baseItem): array => [(string) $baseItem->id => $this->snapshotBaseItem($baseItem)])->all(),
            'shop_items' => ShopItem::query()->whereIn('id', $shopItemIds)->orderBy('id')->get()
                ->mapWithKeys(fn (ShopItem $shopItem): array => [(string) $shopItem->id => $this->snapshotShopItem($shopItem)])->all(),
            'base_npc_loots' => BaseNpcLoot::query()->whereIn('id', $baseNpcLootIds)->orderBy('id')->get()
                ->mapWithKeys(fn (BaseNpcLoot $baseNpcLoot): array => [(string) $baseNpcLoot->id => $this->snapshotBaseNpcLoot($baseNpcLoot, includePolicy: in_array($baseNpcLoot->id, data_get($result, 'updated.base_npc_loots', []), true))])->all(),
            'map_transitions' => Door::query()->whereIn('id', $mapTransitionIds)->orderBy('id')->get()
                ->mapWithKeys(fn (Door $transition): array => [(string) $transition->id => $this->snapshotMapTransition($transition)])->all(),
            'maps' => GameMap::query()->whereIn('id', $mapIds)->orderBy('id')->get()
                ->mapWithKeys(fn (GameMap $map): array => [(string) $map->id => $this->snapshotMap($map)])->all(),
            'base_npcs' => BaseNpc::query()->whereIn('id', $baseNpcIds)->orderBy('id')->get()
                ->mapWithKeys(fn (BaseNpc $baseNpc): array => [(string) $baseNpc->id => $this->snapshotBaseNpc($baseNpc)])->all(),
        ];
    }

    /** @return array<string, mixed> */
    private function snapshotQuest(Quest $quest): array
    {
        $quest->load('steps.autoProgress.mobs');

        return [
            'id' => $quest->id,
            'name' => $quest->name,
            'steps' => $quest->steps->sortBy('id')->map(fn (QuestStep $step): array => [
                'id' => $step->id,
                'quest_id' => $step->quest_id,
                'name' => $step->name,
                'description' => $step->description,
                'visible_in_quest_list' => $step->visible_in_quest_list,
                'auto_advance_next_day' => $step->auto_advance_next_day,
                'auto_advance_to_step_id' => $step->auto_advance_to_step_id,
                'auto_progress' => $this->normalizedQuestStepAutoProgress($step->autoProgress),
            ])->values()->all(),
        ];
    }

    /** @return array<string, mixed> */
    private function snapshotDialog(Dialog $dialog): array
    {
        $dialog->load(['nodes.options', 'edges']);

        return [
            'id' => $dialog->id,
            'name' => $dialog->name,
            'nodes' => $dialog->nodes->sortBy('id')->map(fn (DialogNode $node): array => [
                'id' => $node->id,
                'source_dialog_id' => $node->source_dialog_id,
                'type' => $node->type,
                'position' => $node->position,
                'content' => $node->content,
                'action_data' => $node->action_data,
                'additional_actions' => $node->additional_actions,
                'shop_id' => $node->shop_id,
                'hotel_id' => $node->hotel_id,
                'options' => $node->options->sortBy('id')->map(fn (DialogNodeOption $option): array => [
                    'id' => $option->id,
                    'node_id' => $option->node_id,
                    'label' => $option->label,
                    'rules' => $option->rules,
                    'additional_action' => $option->additional_action?->value,
                    'additional_actions' => $option->additional_actions,
                    'order' => $option->order,
                    'cooldown' => $option->cooldown,
                ])->values()->all(),
            ])->values()->all(),
            'edges' => $dialog->edges->sortBy('id')->map(fn (DialogEdge $edge): array => [
                'id' => $edge->id,
                'source_dialog_id' => $edge->source_dialog_id,
                'source_node_id' => $edge->source_node_id,
                'source_option_id' => $edge->source_option_id,
                'source_handle' => $edge->source_handle,
                'target_node_id' => $edge->target_node_id,
                'rules' => $edge->rules,
            ])->values()->all(),
        ];
    }

    /** @return array<string, mixed> */
    private function snapshotNpc(Npc $npc): array
    {
        $npc->load('locations');

        return [
            'id' => $npc->id,
            'base_npc_id' => $npc->base_npc_id,
            'dialog_id' => $npc->dialog_id,
            'group_id' => $npc->group_id,
            'manually_group_detached' => $npc->manually_group_detached,
            'enabled' => $npc->enabled,
            'auto_start_dialog' => $npc->auto_start_dialog,
            'auto_start_dialog_range' => $npc->auto_start_dialog_range,
            'locations' => $npc->locations->sortBy('id')->map(fn ($location): array => [
                'id' => $location->id,
                'npc_id' => $location->npc_id,
                'map_id' => $location->map_id,
                'x' => $location->x,
                'y' => $location->y,
            ])->values()->all(),
        ];
    }

    /** @return array<string, mixed> */
    private function snapshotBaseItem(BaseItem $baseItem): array
    {
        return [
            'id' => $baseItem->id,
            'name' => $baseItem->name,
            'src' => $baseItem->src,
            'stats' => $baseItem->stats,
            'cl' => $baseItem->cl,
            'pr' => $baseItem->pr,
            'edited_manually' => $baseItem->edited_manually,
            'attributes' => $baseItem->attributes,
            'attribute_points' => $baseItem->attribute_points,
            'manual_attribute_points' => $baseItem->manual_attribute_points,
            'reverse_attributes' => $baseItem->reverse_attributes,
            'category' => $baseItem->category?->value,
            'currency' => $baseItem->currency?->value,
            'price' => $baseItem->price,
            'specific_currency_price' => $baseItem->specific_currency_price,
            'rarity' => $baseItem->rarity,
        ];
    }

    /** @return array<string, mixed> */
    private function snapshotShopItem(ShopItem $shopItem): array
    {
        return [
            'id' => $shopItem->id,
            'shop_id' => $shopItem->shop_id,
            'item_id' => $shopItem->item_id,
            'position' => $shopItem->position,
        ];
    }

    /** @return array<string, mixed> */
    private function snapshotBaseNpcLoot(BaseNpcLoot $baseNpcLoot, bool $includePolicy = false): array
    {
        return [
            'id' => $baseNpcLoot->id,
            'base_npc_id' => $baseNpcLoot->base_npc_id,
            'base_item_id' => $baseNpcLoot->base_item_id,
            ...($includePolicy ? ['destroy_on_level_gap' => (bool) $baseNpcLoot->destroy_on_level_gap] : []),
        ];
    }

    /** @return array<string, mixed> */
    private function snapshotMapTransition(Door $transition): array
    {
        return [
            'id' => $transition->id,
            'map_id' => $transition->map_id,
            'x' => $transition->x,
            'y' => $transition->y,
            'go_map_id' => $transition->go_map_id,
            'go_x' => $transition->go_x,
            'go_y' => $transition->go_y,
            'min_lvl' => $transition->min_lvl,
            'max_lvl' => $transition->max_lvl,
            'required_base_item_id' => $transition->required_base_item_id,
        ];
    }

    /** @return array<string, mixed> */
    private function snapshotMap(GameMap $map): array
    {
        return [
            'id' => $map->id,
            'name' => $map->name,
            'src' => $map->src,
            'thumbnail_src' => $map->thumbnail_src,
            'x' => $map->x,
            'y' => $map->y,
            'col' => $map->col,
            'battleground' => $map->battleground,
            'battleground2' => $map->battleground2,
            'battleground3' => $map->battleground3,
            'water' => $map->water,
            'pvp' => $map->pvp?->value ?? $map->getRawOriginal('pvp'),
            'is_teleport_locked' => $map->is_teleport_locked,
            'is_grouping_locked' => $map->is_grouping_locked,
        ];
    }

    /** @return array<string, mixed> */
    private function snapshotBaseNpc(BaseNpc $baseNpc): array
    {
        return [
            'id' => $baseNpc->id,
            'name' => $baseNpc->name,
            'src' => $baseNpc->src,
            'lvl' => $baseNpc->lvl,
            'type' => $baseNpc->type,
            'wt' => $baseNpc->wt,
            'draw_offset_x' => $baseNpc->draw_offset_x,
            'draw_offset_y' => $baseNpc->draw_offset_y,
            'rank' => $baseNpc->rank?->value,
            'category' => $baseNpc->category?->value,
            'profession' => $baseNpc->profession?->value,
            'is_aggressive' => $baseNpc->is_aggressive,
            'divine_intervention' => $baseNpc->divine_intervention,
            'guaranteed_loot' => $baseNpc->guaranteed_loot,
            'min_respawn_time' => $baseNpc->min_respawn_time,
            'max_respawn_time' => $baseNpc->max_respawn_time,
        ];
    }

    /** @param array<string, mixed> $snapshot */
    private function restoreDialog(array $snapshot): void
    {
        $dialog = Dialog::query()->findOrFail($snapshot['id']);
        $this->deleteDialogGraph($dialog);
        $dialog->forceFill(['name' => $snapshot['name']])->save();

        foreach ($snapshot['nodes'] as $nodeData) {
            $options = $nodeData['options'];
            unset($nodeData['options']);
            $node = new DialogNode;
            $node->forceFill($nodeData)->save();

            foreach ($options as $optionData) {
                $option = new DialogNodeOption;
                $option->forceFill($optionData)->save();
            }
        }

        foreach ($snapshot['edges'] as $edgeData) {
            $edge = new DialogEdge;
            $edge->forceFill($edgeData)->save();
        }
    }

    /** @param array<string, mixed> $snapshot */
    private function restoreQuest(array $snapshot): void
    {
        $quest = Quest::query()->findOrFail($snapshot['id']);
        $quest->forceFill(['name' => $snapshot['name']])->save();

        foreach ($snapshot['steps'] as $stepData) {
            $autoProgress = $stepData['auto_progress'];
            unset($stepData['auto_progress']);
            $step = $quest->steps()->findOrFail($stepData['id']);
            $step->forceFill($stepData)->save();
            $this->replaceQuestStepAutoProgress($step, $autoProgress);
        }
    }

    /** @param array<string, mixed> $snapshot */
    private function restoreNpc(array $snapshot, bool $rawAttributes = false): void
    {
        $locations = $snapshot['locations'];
        unset($snapshot['locations']);
        $npc = Npc::query()->findOrFail($snapshot['id']);
        if ($rawAttributes) {
            Npc::query()->whereKey($snapshot['id'])->getQuery()->update(Arr::except($snapshot, ['id']));
        } else {
            $npc->forceFill($snapshot)->save();
        }
        $npc->locations()->delete();

        foreach ($locations as $locationData) {
            $location = $npc->locations()->make();
            $location->forceFill($locationData)->save();
        }
    }

    /** @param array<string, mixed> $snapshot */
    private function restoreBaseItem(array $snapshot): void
    {
        BaseItem::query()->findOrFail($snapshot['id'])->forceFill($snapshot)->save();
    }

    /** @param array<string, mixed> $snapshot */
    private function restoreMapTransition(array $snapshot): void
    {
        $transition = Door::query()->find($snapshot['id']) ?? new Door;
        $transition->forceFill($snapshot)->save();
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $references
     * @return array<string, mixed>
     */
    private function mapTransitionFields(array $data, array $references, ?Door $transition = null): array
    {
        $fields = [];
        $mapping = [
            'source_map_id' => 'map_id',
            'source_x' => 'x',
            'source_y' => 'y',
            'destination_map_id' => 'go_map_id',
            'destination_x' => 'go_x',
            'destination_y' => 'go_y',
            'min_level' => 'min_lvl',
            'max_level' => 'max_lvl',
            'required_base_item_id' => 'required_base_item_id',
        ];

        foreach ($mapping as $input => $column) {
            if (array_key_exists($input, $data)) {
                $fields[$column] = $data[$input];
            }
        }

        foreach (['source_map_key' => 'map_id', 'destination_map_key' => 'go_map_id'] as $input => $column) {
            if (isset($data[$input])) {
                $fields[$column] = $references['maps'][$data[$input]];
            }
        }

        if (array_key_exists('required_base_item_key', $data)) {
            $fields['required_base_item_id'] = $data['required_base_item_key'] === null
                ? null
                : $references['items'][$data['required_base_item_key']];
        }

        if ($transition === null) {
            $fields += [
                'min_lvl' => null,
                'max_lvl' => null,
                'required_base_item_id' => null,
            ];
        }

        return $fields;
    }

    /** @param array<string, mixed> $data */
    private function assignClonedItemOutfit(BaseItem $baseItem, array $outfit, string $src): void
    {
        $attributes = Arr::except($baseItem->attributes ?? [], [
            'quantity', 'maxQuantity', 'cooldownTime',
            'combatSelfHeal', 'combatFlee', 'openDeposit', 'openClanDeposit', 'openMail', 'openShop', 'openAuction',
            'findDetailedHeroNpc', 'findHeroNpc', 'stamina', 'restoreHealthPoints', 'healRemaining',
            'healthRestorationPercent', 'teleportTo',
        ]);
        $attributes['useOutfit'] = ['src' => $src, 'time' => (int) ($outfit['duration_minutes'] ?? 0)];

        $cooldown = (int) ($outfit['cooldown_minutes'] ?? 2);
        if ($cooldown > 0) {
            $attributes['cooldownTime'] = [$cooldown];
        }

        if (isset($outfit['uses'])) {
            $attributes['quantity'] = (int) $outfit['uses'];
        }

        $baseItem->forceFill(['category' => BaseItemCategory::CONSUMABLE, 'attributes' => $attributes])->save();
    }

    private function applyBaseItemData(BaseItem $baseItem, array $data): void
    {
        $fields = Arr::only($data, [
            'name',
            'category',
            'rarity',
            'price',
            'currency',
            'specific_currency_price',
            'attribute_points',
            'manual_attribute_points',
            'reverse_attributes',
        ]);

        if (array_key_exists('attributes', $data)) {
            $fields['attributes'] = $data['attributes'] === [] ? null : $data['attributes'];
        } elseif (array_key_exists('attributes_patch', $data) || array_key_exists('remove_attributes', $data)) {
            $attributes = $baseItem->attributes ?? [];
            foreach ($data['attributes_patch'] ?? [] as $key => $value) {
                if ($value === null) {
                    unset($attributes[$key]);
                } else {
                    $attributes[$key] = $value;
                }
            }
            foreach ($data['remove_attributes'] ?? [] as $key) {
                unset($attributes[$key]);
            }
            $fields['attributes'] = $attributes === [] ? null : $attributes;
        }

        $baseItem->forceFill([...$fields, 'edited_manually' => true])->save();

        if (isset($data['image_data_uri'])) {
            $this->baseItemService->updateImageFromBase64(
                $baseItem,
                Str::of($data['image_data_uri']),
                Str::of($baseItem->name),
                'img',
            );
        }
    }

    private function assertCreatedEntitiesHaveNoOutsideReferences(array $result): void
    {
        if (Npc::query()->whereIn('group_id', data_get($result, 'created.npc_groups', []))
            ->whereNotIn('id', data_get($result, 'updated.npcs', []))->exists()) {
            throw ValidationException::withMessages(['change_set' => 'Do utworzonej grupy dołączono później innego NPC.']);
        }
        $createdTransitionIds = data_get($result, 'created.map_transitions', []);
        $createdHotelRoomIds = data_get($result, 'created.hotel_rooms', []);
        if (HotelRoom::query()->whereIn('door_id', $createdTransitionIds)->whereNotIn('id', $createdHotelRoomIds)->exists()) {
            throw ValidationException::withMessages([
                'change_set' => 'Nie można cofnąć commita: utworzone przejście zostało później przypisane do pokoju hotelowego.',
            ]);
        }

        $createdNpcIds = data_get($result, 'created.npcs', []);
        $createdMapIds = data_get($result, 'created.maps', []);
        $touchedMapIds = array_merge($createdMapIds, data_get($result, 'updated.maps', []));
        $touchedNpcIds = array_merge($createdNpcIds, data_get($result, 'updated.npcs', []));
        if (GameMap::query()->whereIn('parent_map_id', $createdMapIds)->whereNotIn('id', $touchedMapIds)->exists()) {
            throw ValidationException::withMessages(['change_set' => 'Utworzona mapa została później przypisana jako mapa nadrzędna.']);
        }
        foreach (GameMap::query()->whereKey($createdMapIds)->get() as $map) {
            $outsideDoor = Door::query()
                ->where(fn ($query) => $query->where('map_id', $map->id)->orWhere('go_map_id', $map->id))
                ->whereNotIn('id', array_merge($createdTransitionIds, data_get($result, 'updated.map_transitions', [])))
                ->exists();
            $outsideNpc = NpcLocation::query()
                ->where('map_id', $map->id)
                ->whereNotIn('npc_id', $touchedNpcIds)
                ->exists();
            if ($outsideDoor || $outsideNpc || $this->mapService->getDialogNodesTeleportingToMap($map)->isNotEmpty()
                || $this->mapService->getItemsTeleportingToMap($map)->isNotEmpty()) {
                throw ValidationException::withMessages([
                    'change_set' => "Nie można cofnąć commita: utworzona mapa [{$map->id}] została później użyta poza tym commitem.",
                ]);
            }
        }

        $createdBaseNpcLootIds = data_get($result, 'created.base_npc_loots', []);
        foreach (BaseNpc::query()->whereIn('id', data_get($result, 'created.base_npcs', []))->get() as $baseNpc) {
            $outsideNpc = Npc::query()->where('base_npc_id', $baseNpc->id)->whereNotIn('id', $createdNpcIds)->exists();
            $outsideLoot = BaseNpcLoot::query()->where('base_npc_id', $baseNpc->id)->whereNotIn('id', $createdBaseNpcLootIds)->exists();
            if ($outsideNpc || $outsideLoot || $baseNpc->specialAttacks()->exists()
                || $baseNpc->mobSpecies()->exists() || $baseNpc->seasonalEvents()->exists()) {
                throw ValidationException::withMessages([
                    'change_set' => "Nie można cofnąć commita: utworzony BaseNPC [{$baseNpc->id}] został później użyty poza tym commitem.",
                ]);
            }
        }

        $createdDialogIds = data_get($result, 'created.dialogs', []);
        $touchedNpcIds = array_merge(data_get($result, 'created.npcs', []), data_get($result, 'updated.npcs', []));
        $outsideNpc = Npc::query()
            ->whereIn('dialog_id', $createdDialogIds)
            ->whereNotIn('id', $touchedNpcIds)
            ->exists();

        if ($outsideNpc) {
            throw ValidationException::withMessages([
                'change_set' => 'Nie można cofnąć commita: utworzony dialog został później przypisany do innego NPC.',
            ]);
        }

        $touchedDialogIds = array_merge($createdDialogIds, data_get($result, 'updated.dialogs', []));
        if (DialogNode::query()->whereIn('hotel_id', data_get($result, 'created.hotels', []))
            ->whereNotIn('source_dialog_id', $touchedDialogIds)->exists()) {
            throw ValidationException::withMessages([
                'change_set' => 'Nie można cofnąć commita: utworzony hotel został później użyty w innym dialogu.',
            ]);
        }

        $createdShopIds = data_get($result, 'created.shops', []);
        if (DialogNode::query()->whereIn('shop_id', $createdShopIds)->whereNotIn('source_dialog_id', $touchedDialogIds)->exists()
            || ShopItem::query()->whereIn('shop_id', $createdShopIds)->whereNotIn('id', data_get($result, 'created.shop_items', []))->exists()) {
            throw ValidationException::withMessages(['change_set' => 'Nie można cofnąć commita: utworzony sklep został później użyty lub uzupełniony.']);
        }

        foreach (Quest::query()->whereIn('id', data_get($result, 'created.quests', []))->get() as $quest) {
            $outsideDialogs = $quest->getDialogs()->pluck('id')->diff($touchedDialogIds);
            if ($outsideDialogs->isNotEmpty()) {
                throw ValidationException::withMessages([
                    'change_set' => 'Nie można cofnąć commita: utworzony quest jest używany przez później zmieniony dialog.',
                ]);
            }
        }

        $createdItemIds = data_get($result, 'created.base_items', []);
        $createdShopItemIds = data_get($result, 'created.shop_items', []);
        foreach (BaseItem::query()->whereIn('id', $createdItemIds)->get() as $baseItem) {
            $hasOutsideShop = ShopItem::query()
                ->where('item_id', $baseItem->id)
                ->whereNotIn('id', $createdShopItemIds)
                ->exists();
            $hasOutsideLoot = BaseNpcLoot::query()
                ->where('base_item_id', $baseItem->id)
                ->whereNotIn('id', $createdBaseNpcLootIds)
                ->exists();
            $outsideDialogs = $baseItem->dialogs()->pluck('dialogs.id')->diff($touchedDialogIds);

            if ($hasOutsideShop || $hasOutsideLoot || $outsideDialogs->isNotEmpty() || $baseItem->hotelRooms()->whereNotIn('id', $createdHotelRoomIds)->exists()) {
                throw ValidationException::withMessages([
                    'change_set' => "Nie można cofnąć commita: utworzony item [{$baseItem->id}] został później użyty poza tym commitem.",
                ]);
            }
        }
    }

    /** @param array<string, mixed> $references */
    private function resolvePlaceholders(mixed $value, array $references, array $path = []): mixed
    {
        if (is_array($value)) {
            $resolved = [];
            foreach ($value as $key => $child) {
                $resolved[$key] = $this->resolvePlaceholders($child, $references, [...$path, (string) $key]);
            }

            return $resolved;
        }

        if (! is_string($value)) {
            return $value;
        }

        if (str_starts_with($value, '@quest:')) {
            return 'q-'.data_get($references, 'quests.'.substr($value, 7));
        }

        if (str_starts_with($value, '@step:')) {
            $id = data_get($references, 'steps.'.substr($value, 6));

            return str_ends_with(implode('.', $path), 'setQuestStep.value') ? $id : 's-'.$id;
        }

        if (str_starts_with($value, '@item:')) {
            return (int) data_get($references, 'items.'.substr($value, 6));
        }

        return $value;
    }

    /** @param array<string, mixed> $references */
    private function resolveDialogId(array $operation, array $references): int
    {
        return isset($operation['dialog_id'])
            ? (int) $operation['dialog_id']
            : (int) data_get($references, 'dialogs.'.$operation['dialog_key']);
    }

    /** @param array<string, mixed> $references */
    private function resolveItemId(array $operation, array $references): int
    {
        return isset($operation['item_id'])
            ? (int) $operation['item_id']
            : (int) data_get($references, 'items.'.$operation['item_key']);
    }

    /** @param array<string, mixed> $references */
    private function resolveMapId(array $reference, array $references): int
    {
        return isset($reference['map_id'])
            ? (int) $reference['map_id']
            : (int) data_get($references, 'maps.'.$reference['map_key']);
    }

    /** @param array<string, mixed> $references */
    private function resolveBaseNpcId(array $operation, array $references): int
    {
        return isset($operation['base_npc_id'])
            ? (int) $operation['base_npc_id']
            : (int) data_get($references, 'base_npcs.'.$operation['base_npc_key']);
    }

    /** @param array<int, array{x: int, y: int}> $tiles */
    private function collisionWithTiles(GameMap $map, array $tiles, string $value): string
    {
        $collision = str_pad((string) $map->col, (int) $map->x * (int) $map->y, '0');
        foreach ($tiles as $tile) {
            $collision[((int) $tile['y'] * (int) $map->x) + (int) $tile['x']] = $value;
        }

        return $collision;
    }

    private function resolvedShopPosition(array $operation): int
    {
        return isset($operation['position'])
            ? (int) $operation['position']
            : ((int) $operation['row'] * 8) + (int) $operation['column'];
    }

    /** @return array<int, string> */
    private function placeholderReferences(mixed $value, string $prefix): array
    {
        if (is_string($value)) {
            return str_starts_with($value, $prefix) ? [substr($value, strlen($prefix))] : [];
        }

        if (! is_array($value)) {
            return [];
        }

        return collect($value)
            ->flatMap(fn ($child) => $this->placeholderReferences($child, $prefix))
            ->unique()
            ->values()
            ->all();
    }

    private function findOwned(User $user, string $changeSetId): AiChangeSet
    {
        return AiChangeSet::query()
            ->where('user_id', $user->id)
            ->findOrFail($changeSetId);
    }

    private function connectionName(): string
    {
        return (string) (new Quest)->getConnectionName();
    }

    private function canonicalJson(array $value): string
    {
        $this->sortRecursively($value);

        return (string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
    }

    private function sortRecursively(array &$value): void
    {
        foreach ($value as &$child) {
            if (is_array($child)) {
                $this->sortRecursively($child);
            }
        }

        if (! array_is_list($value)) {
            ksort($value);
        }
    }

    private function redactBinaryPayloads(mixed $value, ?string $key = null): mixed
    {
        if ($key === 'image_data_uri' && is_string($value)) {
            return '[image data omitted; '.strlen($value).' bytes]';
        }

        if (! is_array($value)) {
            return $value;
        }

        return collect($value)
            ->mapWithKeys(fn ($child, $childKey): array => [
                $childKey => $this->redactBinaryPayloads($child, is_string($childKey) ? $childKey : null),
            ])
            ->all();
    }
}
