<?php

namespace App\Enums;

use App\Enums\Attributes\Description;
use App\Enums\Attributes\GetAttributes;
use App\Enums\Traits\ToDropdownList;
use App\Enums\Traits\ValuesToList;

enum LegendaryBonus: string
{
    use GetAttributes;
    use ToDropdownList;
    use ValuesToList;

    /** `[{"type": "pushBack", "value": 8}, ...]`: an item can have several legendary bonuses. */
    public const ATTRIBUTE = 'legendaryBonuses';

    /** Former single bonus `["pushBack", 8]`, only read to convert old data. */
    public const LEGACY_ATTRIBUTE = 'legendaryBon';

    #[Description('Dotyk anioła')]
    case AngelTouchHealingChance = 'angelTouchHealingChance';

    #[Description('Cios bardzo krytyczny')]
    case SuperCriticalHitChance = 'superCriticalHitChance';

    #[Description('Ochrona żywiołów')]
    case SuperMagicalReduction = 'superMagicalReduction';

    #[Description('Krytyczna osłona')]
    case SuperCriticalReduction = 'superCriticalReduction';

    #[Description('Fizyczna osłona')]
    case SuperPhysicalReduction = 'superPhysicalReduction';

    #[Description('Klątwa')]
    case CurseChanceAfterDoHit = 'curseChanceAfterDoHit';

    #[Description('Odrzut')]
    case PushBack = 'pushBack';

    #[Description('Ostatni ratunek')]
    case SuperHealOnLowHealth = 'superHealOnLowHealth';

    public function bonusValue(): int
    {
        return match ($this) {
            self::AngelTouchHealingChance => 5,
            self::SuperCriticalHitChance => 10,
            self::SuperMagicalReduction => 12,
            self::SuperCriticalReduction => 15,
            self::SuperPhysicalReduction => 12,
            self::CurseChanceAfterDoHit => 7,
            self::PushBack => 8,
            self::SuperHealOnLowHealth => 30,
        };
    }

    /**
     * @return array{type: string, value: int}
     */
    public function entry(?int $value = null): array
    {
        return ['type' => $this->value, 'value' => $value ?? $this->bonusValue()];
    }

    /**
     * Rewrites legendary bonuses into the canonical `legendaryBonuses` list: converts the legacy `legendaryBon`
     * pair, keeps known types only (first entry of a type wins) and stores values as integers.
     *
     * @param  array<string, mixed>|null  $attributes
     * @return array<string, mixed>|null
     */
    public static function normalize(?array $attributes): ?array
    {
        if ($attributes === null
            || (! array_key_exists(self::ATTRIBUTE, $attributes) && ! array_key_exists(self::LEGACY_ATTRIBUTE, $attributes))) {
            return $attributes;
        }

        $entries = $attributes[self::ATTRIBUTE] ?? null;
        if (! is_array($entries)) {
            $legacy = $attributes[self::LEGACY_ATTRIBUTE] ?? null;
            $entries = is_array($legacy) && count($legacy) >= 2
                ? [['type' => $legacy[0] ?? null, 'value' => $legacy[1] ?? null]]
                : [];
        }

        $bonuses = [];
        foreach ($entries as $entry) {
            $type = is_array($entry) ? self::tryFrom((string) ($entry['type'] ?? '')) : null;
            $value = is_array($entry) ? ($entry['value'] ?? null) : null;
            if ($type === null || ! is_numeric($value) || array_key_exists($type->value, $bonuses)) {
                continue;
            }
            $bonuses[$type->value] = $type->entry((int) $value);
        }

        // Rebuild in the original key order, putting the list where the old key was.
        $normalized = [];
        foreach ($attributes as $key => $value) {
            if ($key !== self::ATTRIBUTE && $key !== self::LEGACY_ATTRIBUTE) {
                $normalized[$key] = $value;
            } elseif ($bonuses !== [] && ! array_key_exists(self::ATTRIBUTE, $normalized)) {
                $normalized[self::ATTRIBUTE] = array_values($bonuses);
            }
        }

        if ($normalized === $attributes) {
            return $attributes;
        }

        return $normalized === [] ? null : $normalized;
    }
}
