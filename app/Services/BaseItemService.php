<?php

namespace App\Services;

use App\Enums\BaseItemCategory;
use App\Enums\BaseItemCurrency;
use App\Enums\BaseItemRarity;
use App\Enums\ItemBinding;
use App\Enums\LegendaryBonus;
use App\Enums\Profession;
use App\Http\Resources\BaseItemResource;
use App\Models\BaseItem;
use App\Services\Traits\UpdateImage;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Karlos3098\LaravelPrimevueTableService\Enum\TableColumnDataType;
use Karlos3098\LaravelPrimevueTableService\Services\BaseService;
use Karlos3098\LaravelPrimevueTableService\Services\Columns\TableDropdownColumn;
use Karlos3098\LaravelPrimevueTableService\Services\Columns\TableDropdownOptions\TableDropdownOption;
use Karlos3098\LaravelPrimevueTableService\Services\Columns\TableSliderColumn;
use Karlos3098\LaravelPrimevueTableService\Services\Columns\TableTextColumn;
use Karlos3098\LaravelPrimevueTableService\Services\TableService;

final class BaseItemService extends BaseService
{
    use UpdateImage;

    public const int SUSPICIOUS_STACK_VALUE = 10_000_000;

    public function __construct(private readonly BaseItem $baseItemModel) {}

    public function suspiciousStacks(): Paginator
    {
        $query = $this->baseItemModel->newQuery();
        $quantitySelector = $query->getQuery()->getGrammar()->wrap('attributes->quantity');
        $quantity = "CAST({$quantitySelector} AS SIGNED INTEGER)";
        $stackValue = "(price * {$quantity})";

        return $query
            ->select(['id', 'name', 'price'])
            ->selectRaw("{$quantity} AS quantity, {$stackValue} AS stack_value")
            ->where('currency', BaseItemCurrency::GOLD->value)
            ->whereRaw("{$quantity} >= 2")
            ->whereRaw("{$stackValue} >= ?", [self::SUSPICIOUS_STACK_VALUE])
            ->orderByDesc('stack_value')
            ->orderBy('id')
            ->simplePaginate(25, pageName: 'stacks_page')
            ->through(function (BaseItem $item): array {
                $price = (int) $item->price;
                $quantity = (int) $item->quantity;

                return [
                    'id' => $item->id,
                    'name' => $item->name,
                    'price' => $price,
                    'quantity' => $quantity,
                    'stack_value' => (int) $item->stack_value,
                    'suggested_price' => $this->suggestedStackUnitPrice($price, $quantity),
                ];
            });
    }

    public function applySuggestedStackPrice(BaseItem $baseItem, int $expectedPrice, int $expectedQuantity): void
    {
        $baseItem->getConnection()->transaction(function () use ($baseItem, $expectedPrice, $expectedQuantity): void {
            $item = $baseItem->newQuery()->lockForUpdate()->findOrFail($baseItem->getKey());
            $price = (int) $item->price;
            $quantity = (int) ($item->attributes['quantity'] ?? 0);

            if ($item->currency !== BaseItemCurrency::GOLD
                || $price !== $expectedPrice
                || $quantity !== $expectedQuantity
                || $quantity < 2
                || $item->stackValue() < self::SUSPICIOUS_STACK_VALUE) {
                throw ValidationException::withMessages([
                    'expected_price' => 'Dane stosu się zmieniły. Sprawdź aktualny raport przed ponowną próbą.',
                ]);
            }

            $item->update(['price' => $this->suggestedStackUnitPrice($price, $quantity)]);
        });
    }

    private function suggestedStackUnitPrice(int $price, int $quantity): int
    {
        return (int) round($price / $quantity);
    }

    /**§
     * @param  array{description?: string|null, legendary_bonus?: string|null, attribute_keys?: array<int, string>, shop_ids?: array<int, int>}  $filters
     *
     * @throws \Exception
     */
    public function getAll(array $filters = []): \Illuminate\Http\Resources\Json\AnonymousResourceCollection
    {
        $baseItemsQuery = $this->baseItemModel
            ->newQuery()
            ->select('base_items.*')
            ->leftJoin('base_item_usage_views as usage_view', 'usage_view.base_item_id', '=', 'base_items.id')
            ->with('usageView');

        $this->applyFilters($baseItemsQuery, $filters);

        return $this->fetchData(
            BaseItemResource::class,
            $baseItemsQuery,
            new TableService(
                columns: [
                    'src' => new TableTextColumn(placeholder: 'Nazwa grafiki', sortable: true),

                    'category_name' => new TableDropdownColumn(
                        placeholder: 'Kategoria',
                        options: array_map(function ($category) {
                            return new TableDropdownOption($category->description(), fn ($query) => $query->where('category', $category->value));
                        }, BaseItemCategory::cases())
                    ),

                    'currency_name' => new TableDropdownColumn(
                        placeholder: 'Waluta',
                        options: array_map(function ($currency) {
                            return new TableDropdownOption($currency->description(), fn ($query) => $query->where('currency', $currency->value));
                        }, BaseItemCurrency::cases())
                    ),

                    'need_professions' => new TableDropdownColumn(
                        placeholder: 'Profesja',
                        options: array_map(function ($profession) {
                            return new TableDropdownOption($profession->description(), fn ($query) => $query->whereJsonContains('attributes->needProfessions', $profession->value));
                        }, Profession::cases())
                    ),

                    'need_level' => new TableSliderColumn(
                        placeholder: 'Level',
                        min: 0,
                        max: 300,
                        step: 1,
                        sortable: true,
                        queryPaths: ['attributes->needLevel'],
                        sortPath: 'attributes->needLevel',
                        sortDataType: TableColumnDataType::NUMERIC,
                    ),
                    'rarity' => new TableDropdownColumn(
                        placeholder: 'Rzadkość',
                        options: array_map(function ($rarity) {
                            return new TableDropdownOption($rarity->description(), fn ($query) => $query->where('rarity', $rarity->value));
                        }, BaseItemRarity::cases())
                    ),

                    'in_use' => new TableDropdownColumn(
                        placeholder: 'W Użyciu',
                        options: [
                            new TableDropdownOption('W użyciu', function ($query) {
                                return $query->where('usage_view.is_in_use', true);
                            }),
                            new TableDropdownOption('Nie używany', function ($query) {
                                return $query->where(function ($innerQuery) {
                                    $innerQuery
                                        ->whereNull('usage_view.is_in_use')
                                        ->orWhere('usage_view.is_in_use', false);
                                });
                            }),
                        ]
                    ),
                ],
                globalFilterColumns: ['name', 'src'],
                rowsPerPage: [100, 300, 500]
            )
        );
    }

    /**
     * Items whose `legendaryBonuses` list has an entry of the given type. MySQL matches the object inside the
     * array; SQLite (tests) cannot, so it walks the list with json_each.
     */
    private function whereHasLegendaryBonus(Builder $query, string $type): void
    {
        if ($query->getConnection()->getDriverName() === 'sqlite') {
            $query->whereRaw(
                "exists (select 1 from json_each(base_items.attributes, '$.".LegendaryBonus::ATTRIBUTE."') where json_extract(json_each.value, '$.type') = ?)",
                [$type],
            );

            return;
        }

        $query->whereJsonContains('base_items.attributes->'.LegendaryBonus::ATTRIBUTE, [['type' => $type]]);
    }

    /**
     * @param  array{description?: string|null, legendary_bonus?: string|null, attribute_keys?: array<int, string>, shop_ids?: array<int, int>}  $filters
     */
    private function applyFilters(Builder $query, array $filters): void
    {
        $description = trim((string) ($filters['description'] ?? ''));
        $legendaryBonus = trim((string) ($filters['legendary_bonus'] ?? ''));
        $attributeKeys = $filters['attribute_keys'] ?? [];
        $shopIds = $filters['shop_ids'] ?? [];

        if ($description !== '') {
            $query->where('base_items.attributes->description', 'like', "%{$description}%");
        }

        if ($legendaryBonus !== '') {
            $this->whereHasLegendaryBonus($query, $legendaryBonus);
        }

        if ($shopIds !== []) {
            $query->whereHas('shops', function (Builder $shopQuery) use ($shopIds): void {
                $shopQuery->whereIn('shops.id', $shopIds);
            });
        }

        foreach ($attributeKeys as $attributeKey) {
            $query->where(function (Builder $attributeQuery) use ($attributeKey): void {
                $this->whereJsonKeyHasValue($attributeQuery, 'base_items.attributes', $attributeKey);
                $attributeQuery->orWhere(function (Builder $attributePointsQuery) use ($attributeKey): void {
                    $this->whereJsonKeyHasValue($attributePointsQuery, 'base_items.attribute_points', $attributeKey);
                });
                $attributeQuery->orWhere(function (Builder $manualAttributePointsQuery) use ($attributeKey): void {
                    $this->whereJsonKeyHasValue($manualAttributePointsQuery, 'base_items.manual_attribute_points', $attributeKey);
                });
            });
        }
    }

    private function whereJsonKeyHasValue(Builder $query, string $column, string $attributeKey): void
    {
        $path = "{$column}->{$attributeKey}";

        $query
            ->whereNotNull($path)
            ->where($path, '!=', '');
    }

    public function search(string $search = '', ?Collection $ids = null, ?string $category = null): Collection
    {
        $idsArray = $ids?->toArray() ?? [];
        $trimmedSearch = trim($search);
        $searchedId = $this->extractExactIdFromSearch($trimmedSearch);

        // If ids are provided and search is empty, return only those ids (respecting category if set)
        if (! empty($idsArray) && $trimmedSearch === '') {
            $query = $this->baseItemModel->newQuery()->whereIn('id', $idsArray);
            if ($category) {
                $query->where('category', $category);
            }

            return $query->get();
        }

        // Otherwise, return idsResults (items for given ids) on top of regular search results
        $idsQuery = $this->baseItemModel->newQuery();
        if (! empty($idsArray)) {
            $idsQuery->whereIn('id', $idsArray);
            if ($category) {
                $idsQuery->where('category', $category);
            }
            $idsResults = $idsQuery->get();
        } else {
            $idsResults = collect();
        }

        $searchQuery = $this->baseItemModel->newQuery();
        if ($category) {
            $searchQuery->where('category', $category);
        }
        if ($searchedId !== null) {
            $searchQuery->where('id', $searchedId);
        } else {
            $searchQuery->where('name', 'like', '%'.$trimmedSearch.'%');
        }

        $searchItems = $searchQuery->orderBy('id')->limit(30)->get();

        return $idsResults->merge($searchItems)->unique('id')->values();
    }

    /**
     * @return array{items: Collection<int, BaseItem>, hasMore: bool}
     */
    public function searchPaginated(string $search = '', ?string $category = null, int $offset = 0, int $limit = 30): array
    {
        $normalizedLimit = max(1, min(100, $limit));
        $normalizedOffset = max(0, $offset);
        $trimmedSearch = trim($search);
        $searchedId = $this->extractExactIdFromSearch($trimmedSearch);

        $query = $this->baseItemModel->newQuery();
        if ($category) {
            $query->where('category', $category);
        }

        if ($searchedId !== null) {
            $query->where('id', $searchedId);
        } else {
            $query->where('name', 'like', '%'.$trimmedSearch.'%');
        }

        $items = $query
            ->orderBy('id')
            ->offset($normalizedOffset)
            ->limit($normalizedLimit + 1)
            ->get();

        $hasMore = $items->count() > $normalizedLimit;

        return [
            'items' => $items->take($normalizedLimit)->values(),
            'hasMore' => $hasMore,
        ];
    }

    private function extractExactIdFromSearch(string $search): ?int
    {
        if (preg_match('/^\#(\d+)$/', $search, $matches) !== 1) {
            return null;
        }

        return (int) $matches[1];
    }

    /**
     * Update item attributes with proper merging and save separate point allocations
     *
     * @param  BaseItem  $baseItem  The item to update
     * @param  mixed  $newAttributes  New attributes from scale calculation
     * @param  array  $attributePoints  Regular attribute points allocation
     * @param  array  $manualAttributePoints  Manual attribute points allocation
     */
    public function updateAttributes(
        BaseItem $baseItem,
        mixed $newAttributes,
        array $attributePoints = [],
        array $manualAttributePoints = [],
        ?bool $suggestDestroyOnLevelGap = null
    ): void {
        // Get current attributes to preserve existing data
        $oldAttributes = $baseItem->attributes ?? [];

        // Merge attributes: new attributes override old ones, but unique old attributes are preserved
        // This preserves things like legendary bonuses, owner binding, etc.
        //        $mergedAttributes = array_merge($oldAttributes, $newAttributes ?? []);
        $mergedAttributes = $newAttributes;

        // Update the item with all three fields, converting empty arrays to null
        $baseItem->update([
            'attributes' => empty($mergedAttributes) ? null : $mergedAttributes,
            'attribute_points' => empty($attributePoints) ? null : $attributePoints,
            'manual_attribute_points' => empty($manualAttributePoints) ? null : $manualAttributePoints,
            'edited_manually' => true,
            ...($suggestDestroyOnLevelGap === null ? [] : ['suggest_destroy_on_level_gap' => $suggestDestroyOnLevelGap]),
        ]);

        // Log the update for auditing
        Log::info('Item attributes updated', [
            'item_id' => $baseItem->id,
            'old_attributes_count' => count($oldAttributes),
            'new_attributes_count' => count($newAttributes ?? []),
            'merged_attributes_count' => count($mergedAttributes),
            'attribute_points_count' => count($attributePoints),
            'manual_attribute_points_count' => count($manualAttributePoints),
        ]);
    }

    public function delete(BaseItem $baseItem)
    {
        abort_if($baseItem->isInUse(), 422, 'Nie możesz usunąć używanego przedmiotu');
        $baseItem->delete();
    }

    public function copy(BaseItem $baseItem)
    {
        $newBaseItem = $baseItem->replicate();
        $newBaseItem->stats = '';
        $newBaseItem->save();

        return $newBaseItem;
    }

    public function update(BaseItem $baseItem, array $validated)
    {
        $baseItem->update([
            ...$validated,
            'edited_manually' => true,
        ]);
    }

    /**
     * @param  array<int, int>  $baseItemIds
     */
    public function bulkUpdateDescriptions(array $baseItemIds, string $searchPhrase, string $replacementPhrase): int
    {
        $query = $this->baseItemModel
            ->newQuery()
            ->whereIn('id', $baseItemIds)
            ->where('attributes->description', 'like', "%{$searchPhrase}%");

        $connection = $query->getModel()->getConnection();

        return $query->update([
            'attributes' => $connection->raw($this->bulkDescriptionReplacementExpression(
                $connection->getDriverName(),
                $connection->escape($searchPhrase),
                $connection->escape($replacementPhrase),
            )),
            'edited_manually' => true,
        ]);
    }

    /**
     * @param  array{
     *     item_ids: array<int, int>,
     *     operation: string,
     *     value?: mixed,
     *     enabled?: bool,
     *     attribute_key?: string,
     *     attribute_paths?: array<int, string>,
     *     name_mode?: string,
     *     search_phrase?: string|null,
     *     replacement_phrase?: string|null,
     *     prices?: array<int, array{item_id: int, price: int}>
     * }  $payload
     */
    public function bulkUpdate(array $payload): int
    {
        $baseItems = $this->baseItemModel
            ->newQuery()
            ->whereIn('id', $payload['item_ids'])
            ->get();
        $pricesByItemId = collect($payload['prices'] ?? [])->keyBy('item_id');

        return $this->baseItemModel->getConnection()->transaction(function () use (
            $baseItems,
            $payload,
            $pricesByItemId,
        ): int {
            foreach ($baseItems as $baseItem) {
                $updates = ['edited_manually' => true];
                $operation = $payload['operation'];
                $value = $payload['value'] ?? null;

                if ($operation === 'binding') {
                    $updates['attributes'] = ItemBinding::apply(
                        $baseItem->attributes,
                        $value === 'none' ? null : ItemBinding::from($value),
                    );
                }

                if ($operation === 'boolean_attribute') {
                    $attributes = $baseItem->attributes ?? [];

                    if ($payload['enabled']) {
                        $attributes[$value] = true;
                    } else {
                        unset($attributes[$value]);
                    }

                    $updates['attributes'] = $attributes === [] ? null : $attributes;
                }

                if ($operation === 'rarity') {
                    $updates['rarity'] = $value;
                }

                if ($operation === 'currency') {
                    $updates['currency'] = $value;
                }

                if ($operation === 'category') {
                    $updates['category'] = $value;
                }

                if ($operation === 'specific_currency_price') {
                    $updates['specific_currency_price'] = $value;
                }

                if ($operation === 'required_level') {
                    $attributes = $baseItem->attributes ?? [];
                    $attributes['needLevel'] = $value;
                    $updates['attributes'] = $attributes === [] ? null : $attributes;
                }

                if ($operation === 'legendary_bonus') {
                    $attributes = $baseItem->attributes ?? [];

                    unset($attributes[LegendaryBonus::LEGACY_ATTRIBUTE]);
                    if ($value === 'none') {
                        unset($attributes[LegendaryBonus::ATTRIBUTE]);
                    } else {
                        $attributes[LegendaryBonus::ATTRIBUTE] = [LegendaryBonus::from($value)->entry()];
                    }

                    $updates['attributes'] = $attributes === [] ? null : $attributes;
                }

                if ($operation === 'lifespan') {
                    $attributes = $baseItem->attributes ?? [];
                    $attributeKey = $payload['attribute_key'];

                    if ($value === null) {
                        unset($attributes[$attributeKey]);
                    } else {
                        $attributes[$attributeKey] = $value;
                    }

                    $updates['attributes'] = $attributes === [] ? null : $attributes;
                }

                if ($operation === 'clear_attributes') {
                    $this->clearBaseItemAttributePaths($baseItem, $payload['attribute_paths'], $updates);
                }

                if ($operation === 'name') {
                    $updates['name'] = $this->updatedBulkBaseItemName($baseItem->name, $payload);
                }

                $priceData = $pricesByItemId->get($baseItem->id);
                if (is_array($priceData)) {
                    $updates['price'] = $priceData['price'];
                }

                $baseItem->update($updates);
            }

            return $baseItems->count();
        });
    }

    /**
     * @param  array<int, string>  $attributePaths
     * @param  array<string, mixed>  $updates
     */
    private function clearBaseItemAttributePaths(BaseItem $baseItem, array $attributePaths, array &$updates): void
    {
        $attributeColumns = [
            'attributes' => $baseItem->attributes ?? [],
            'attribute_points' => $baseItem->attribute_points ?? [],
            'manual_attribute_points' => $baseItem->manual_attribute_points ?? [],
        ];
        $changedColumns = [];

        foreach ($attributePaths as $attributePath) {
            [$column, $key] = explode(':', $attributePath, 2);
            // The binding lives in several keys; clearing one of them alone would let it be restored from another.
            $keys = $column === 'attributes' && in_array($key, ItemBinding::attributeKeys(), true)
                ? ItemBinding::attributeKeys()
                : [$key];
            foreach ($keys as $clearedKey) {
                unset($attributeColumns[$column][$clearedKey]);
            }
            $changedColumns[$column] = true;
        }

        foreach (array_keys($changedColumns) as $column) {
            $updates[$column] = $attributeColumns[$column] === [] ? null : $attributeColumns[$column];
        }
    }

    /**
     * @param  array{name_mode: string, search_phrase?: string|null, replacement_phrase?: string|null}  $payload
     */
    private function updatedBulkBaseItemName(string $name, array $payload): string
    {
        $text = (string) ($payload['replacement_phrase'] ?? '');
        $updatedName = match ($payload['name_mode']) {
            'replace' => str_replace((string) $payload['search_phrase'], $text, $name),
            'prefix' => rtrim($text).' '.$name,
            'suffix' => $name.' '.ltrim($text),
        };

        if (mb_strlen($updatedName) < 4 || mb_strlen($updatedName) > 50) {
            throw ValidationException::withMessages([
                'replacement_phrase' => "Nazwa przedmiotu {$name} po zmianie musi mieć od 4 do 50 znaków.",
            ]);
        }

        return $updatedName;
    }

    private function bulkDescriptionReplacementExpression(string $driverName, string $searchPhrase, string $replacementPhrase): string
    {
        if ($driverName === 'sqlite') {
            return "json_set(coalesce(attributes, json('{}')), '$.description', replace(json_extract(attributes, '$.description'), {$searchPhrase}, {$replacementPhrase}))";
        }

        return "json_set(coalesce(attributes, json_object()), '$.description', replace(json_unquote(json_extract(attributes, '$.description')), {$searchPhrase}, {$replacementPhrase}))";
    }

    public function create(array $validated)
    {
        // Extract image data before creating the item
        $imageData = $validated['image'] ?? null;
        unset($validated['image']);
        $validated['suggest_destroy_on_level_gap'] ??= ! in_array($validated['category'] ?? null, ['quests', 'neutrals'], true);

        return \DB::transaction(function () use ($validated, $imageData) {
            $baseItem = $this->baseItemModel->create([
                ...$validated,
                'edited_manually' => true,
                'src' => '',
                'stats' => '',
            ]);

            // If an image was provided, update it
            if (! empty($imageData)) {
                $this->updateImageFromBase64($baseItem, Str::of($imageData), Str::of($baseItem->name), 'img');
            }

            return $baseItem;
        });
    }

    /**
     * Update pet image from base64 string
     * Stores in img/pets/ folder on S3 and updates petSrc in attributes
     *
     * @param  BaseItem  $baseItem  The item to update
     * @param  \Illuminate\Support\Stringable  $base64  Base64 encoded image
     * @param  \Illuminate\Support\Stringable  $name  Filename
     * @return string The petSrc filename
     */
    public function updatePetImageFromBase64(BaseItem $baseItem, \Illuminate\Support\Stringable $base64, \Illuminate\Support\Stringable $name): string
    {
        preg_match('/^data:image\/(png|gif);base64,/', $base64, $matches);
        $extension = $matches[1] ?? 'png';

        $imageData = substr($base64, strpos($base64, ',') + 1);
        $decodedImage = base64_decode($imageData);

        $fileName = $name->isNotEmpty() ? Str::slug(pathinfo($name->value(), PATHINFO_FILENAME)) : Str::uuid();

        $storagePath = 'img/pets/';
        $filePath = "{$storagePath}{$fileName}.{$extension}";

        // Check if file exists and add UUID if needed
        if (\Storage::disk('s3')->exists($filePath)) {
            $fileName = Str::uuid()."-{$fileName}";
            $filePath = "{$storagePath}{$fileName}.{$extension}";
        }

        \Storage::disk('s3')->put($filePath, $decodedImage);

        // Update petSrc in attributes
        $attributes = $baseItem->attributes ?? [];
        $petSrc = "{$fileName}.{$extension}";
        $attributes['petSrc'] = $petSrc;

        $baseItem->update([
            'attributes' => $attributes,
            'edited_manually' => true,
        ]);

        Log::info('Pet image updated', [
            'item_id' => $baseItem->id,
            'file_path' => $filePath,
            'pet_src' => $petSrc,
        ]);

        return $petSrc;
    }
}
