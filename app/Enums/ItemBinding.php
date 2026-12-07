<?php

namespace App\Enums;

/**
 * Binding of an item to its owner, stored as the single `binding` attribute (no attribute = unbound).
 *
 * The legacy boolean flags (`isBoundToOwner`, ...) are only read to convert old input; saving a base item
 * replaces them with `binding`.
 */
enum ItemBinding: string
{
    case BindsOnEquip = 'BINDS_ON_EQUIP';
    case Bound = 'BOUND';
    case PermanentlyBound = 'PERMANENTLY_BOUND';

    public const ATTRIBUTE = 'binding';

    /** Strongest first: decides the binding when several legacy flags were set together. */
    private const PRIORITY = [self::PermanentlyBound, self::Bound, self::BindsOnEquip];

    public function legacyFlag(): string
    {
        return match ($this) {
            self::BindsOnEquip => 'isBindsAfterEquip',
            self::Bound => 'isBoundToOwner',
            self::PermanentlyBound => 'isPermanentlyBounded',
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::BindsOnEquip => 'Wiąże po założeniu',
            self::Bound => 'Związany z właścicielem',
            self::PermanentlyBound => 'Związany z właścicielem na stałe',
        };
    }

    /**
     * @return list<string> The `binding` attribute and every legacy flag.
     */
    public static function attributeKeys(): array
    {
        return [self::ATTRIBUTE, ...array_map(fn (self $binding): string => $binding->legacyFlag(), self::cases())];
    }

    /**
     * @param  array<string, mixed>|null  $attributes
     */
    public static function fromAttributes(?array $attributes): ?self
    {
        if ($attributes === null) {
            return null;
        }

        $stored = self::tryFrom((string) ($attributes[self::ATTRIBUTE] ?? ''));
        if ($stored !== null) {
            return $stored;
        }

        foreach (self::PRIORITY as $binding) {
            if (($attributes[$binding->legacyFlag()] ?? false) === true) {
                return $binding;
            }
        }

        return null;
    }

    /**
     * Replaces every binding attribute with the given binding (null = unbound).
     *
     * @param  array<string, mixed>|null  $attributes
     * @return array<string, mixed>|null
     */
    public static function apply(?array $attributes, ?self $binding): ?array
    {
        $attributes ??= [];
        foreach (self::attributeKeys() as $key) {
            unset($attributes[$key]);
        }

        if ($binding !== null) {
            $attributes[self::ATTRIBUTE] = $binding->value;
        }

        return $attributes === [] ? null : $attributes;
    }

    /**
     * Rewrites any binding (new attribute or legacy flags) into the single `binding` attribute. Attributes without
     * any binding key are returned unchanged.
     *
     * @param  array<string, mixed>|null  $attributes
     * @return array<string, mixed>|null
     */
    public static function normalize(?array $attributes): ?array
    {
        $bindingKeys = array_intersect_key($attributes ?? [], array_flip(self::attributeKeys()));
        if ($bindingKeys === []) {
            return $attributes;
        }

        $binding = self::fromAttributes($attributes);
        if ($binding !== null && $bindingKeys === [self::ATTRIBUTE => $binding->value]) {
            return $attributes;
        }

        return self::apply($attributes, $binding);
    }
}
