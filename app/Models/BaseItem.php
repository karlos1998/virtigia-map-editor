<?php

namespace App\Models;

use App\Enums\BaseItemCategory;
use App\Enums\BaseItemCurrency;
use App\Enums\ItemBinding;
use App\Enums\LegendaryBonus;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Laravel\Scout\Engines\MeilisearchEngine;

// use Laravel\Scout\Searchable;

class BaseItem extends DynamicModel
{
    use SoftDeletes;
    //    use Searchable;

    /**
     * Get the name of the index associated with the model.
     */
    public function searchableAs(): string
    {
        return 'base_items_'.$this->getConnectionName();
    }

    public function toSearchableArray(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
        ];
    }

    //    public function searchableUsing()
    //    {
    //        return app(MeiliSearchEngine::class)->setConnection('retro');
    //    }

    protected $fillable = [
        'name',
        'src',
        'stats',
        'cl',
        'pr',
        'edited_manually',
        'attributes',
        'attribute_points',
        'manual_attribute_points',
        'reverse_attributes',
        'rarity',
        'category',
        'price',
        'currency',
        'specific_currency_price',
        'suggest_destroy_on_level_gap',
    ];

    protected $casts = [
        'attributes' => 'json',
        'attribute_points' => 'json',
        'manual_attribute_points' => 'json',
        'reverse_attributes' => 'json',
        'category' => BaseItemCategory::class,
        'edited_manually' => 'boolean',
        'suggest_destroy_on_level_gap' => 'boolean',
        'currency' => BaseItemCurrency::class,
    ];

    protected static function booted(): void
    {
        static::saving(function (BaseItem $baseItem): void {
            $baseItem->setAttribute('attributes', LegendaryBonus::normalize(ItemBinding::normalize($baseItem->getAttribute('attributes'))));

            foreach (['attribute_points', 'manual_attribute_points'] as $field) {
                $value = $baseItem->getAttributes()[$field] ?? null;
                if (is_string($value) && json_decode($value) === []) {
                    $baseItem->setAttribute($field, (object) []);
                }
            }
        });
    }

    /**
     * Keep empty JSON arrays distinct from objects when detecting point allocation changes.
     */
    public function originalIsEquivalent(mixed $key): bool
    {
        if (in_array($key, ['attribute_points', 'manual_attribute_points'], true)
            && ($this->attributes[$key] ?? null) === '{}'
            && is_string($this->original[$key] ?? null)
            && json_decode($this->original[$key]) === []) {
            return false;
        }

        return parent::originalIsEquivalent($key);
    }

    public function stackValue(): int
    {
        $price = (int) $this->price;
        $itemAttributes = $this->getAttribute('attributes');
        $quantity = max(1, (int) ($itemAttributes['quantity'] ?? 1));

        return $this->currency === BaseItemCurrency::DRAGON_TEAR ? $price : $price * $quantity;
    }

    public function shops()
    {
        return $this->belongsToMany(Shop::class, ShopItem::class, 'item_id', 'shop_id')
            ->withPivot('position');
    }

    public function baseNpcs()
    {
        return $this->belongsToMany(BaseNpc::class, BaseNpcLoot::class, 'base_item_id', 'base_npc_id')->withPivot('destroy_on_level_gap');
    }

    public function usageView(): HasOne
    {
        return $this->hasOne(BaseItemUsageView::class, 'base_item_id');
    }

    public function hasMissingAttributePoints(): bool
    {
        return empty($this->attribute_points)
            && empty($this->manual_attribute_points)
            && empty($this->reverse_attributes['approved_at']);
    }

    public function hotelRooms()
    {
        return $this->hasMany(HotelRoom::class, 'base_item_id');
    }

    public function isInUse()
    {
        return $this->shops()->exists() ||
            $this->baseNpcs()->exists() ||
            $this->dialogs()->exists() ||
            $this->hotelRooms()->exists();
    }

    /**
     * Get all dialogs where this item is used in dialog node options.
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsToMany
     */
    public function dialogs()
    {
        return $this->belongsToMany(Dialog::class, 'dialog_nodes', 'id', 'source_dialog_id')
            ->distinct()
            ->whereRaw('1=0') // Start with an impossible condition
            ->orWhereHas('nodes.options', function ($query) {
                $query->whereRaw('JSON_CONTAINS(rules, ?, \'$.items.value\')', [$this->id])
                    ->orWhereRaw('JSON_CONTAINS(additional_actions, ?, \'$.addItems.value\')', [$this->id]);
            })
            ->orWhereHas('nodes', function ($query) {
                $query->whereRaw('JSON_CONTAINS(additional_actions, ?, \'$.addItems.value\')', [$this->id]);
            });
    }
}
