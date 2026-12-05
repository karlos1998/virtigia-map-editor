<?php

namespace App\Rules;

use App\Enums\DialogNodeAdditionalAction;
use App\Models\BaseItem;
use App\Models\QuestStep;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

class DialogNodeAdditionalActionsValidator implements ValidationRule
{
    public const ITEM_BINDINGS = ['none', 'boundToOwner', 'permanentlyBounded'];

    public const ITEM_BINDINGS_ERROR = 'Wiązanie nagród musi zawierać jeden tryb (none, boundToOwner lub permanentlyBounded) dla każdego przedmiotu.';

    public const STAMINA_ERROR = 'Odnawianie wyczerpania wymaga 1–1440 całkowitych minut i opcjonalnego czasu oczekiwania 0–31536000 sekund.';

    public static function hasValidStaminaAction(mixed $action): bool
    {
        return is_array($action)
            && is_int($action['value'] ?? null)
            && $action['value'] >= 1
            && $action['value'] <= 1440
            && (! array_key_exists('value2', $action) || (
                is_int($action['value2']) && $action['value2'] >= 0 && $action['value2'] <= 31536000
            ));
    }

    public static function hasValidItemBindings(array $action): bool
    {
        if (! array_key_exists('bindings', $action)) {
            return true;
        }

        $bindings = $action['bindings'];
        $items = $action['value'] ?? null;

        return is_array($bindings)
            && array_is_list($bindings)
            && is_array($items)
            && array_is_list($items)
            && count($bindings) === count($items)
            && collect($bindings)->every(fn ($binding): bool => in_array($binding, self::ITEM_BINDINGS, true));
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_array($value)) {
            return;
        }

        foreach ($value as $key => $ruleData) {
            $enumRule = DialogNodeAdditionalAction::tryFrom($key);
            if (! $enumRule) {
                $fail("Nieprawidłowy klucz rule: {$key}");

                return;
            }

            if (! isset($ruleData['value'])) {
                $fail("Brak wartości dla rule: {$key}");

                return;
            }

            if ($key === DialogNodeAdditionalAction::ADD_STAMINA->value) {
                if (! self::hasValidStaminaAction($ruleData)) {
                    $fail(self::STAMINA_ERROR);

                    return;
                }
            } elseif ($key === DialogNodeAdditionalAction::ADD_ITEMS->value) {
                if (! is_array($ruleData['value']) || ! collect($ruleData['value'])->every(fn ($itemValue) => is_int($itemValue))) {
                    $fail("Dla rule: {$key}, wartość musi być tablicą liczb całkowitych.");

                    return;
                }

                if (! self::hasValidItemBindings($ruleData)) {
                    $fail(self::ITEM_BINDINGS_ERROR);

                    return;
                }

                $invalidItems = collect($ruleData['value'])
                    ->filter(fn ($id) => ! BaseItem::where('id', $id)->exists());

                if ($invalidItems->isNotEmpty()) {
                    $fail("Dla rule: {$key}, następujące ID nie istnieją: ".$invalidItems->implode(', '));

                    return;
                }
            } elseif ($key === DialogNodeAdditionalAction::SET_QUEST_STEP->value) {
                if (! is_numeric($ruleData['value'])) {
                    $fail("Dla rule: {$key}, wartość musi być liczbą (ID kroku questa).");

                    return;
                }

                if (! QuestStep::where('id', $ruleData['value'])->exists()) {
                    $fail("Dla rule: {$key}, krok questa o ID {$ruleData['value']} nie istnieje.");

                    return;
                }
            } elseif ($key === DialogNodeAdditionalAction::ADD_DIALOG_COUNTER->value) {
                if (! is_numeric($ruleData['value'])) {
                    $fail("Dla rule: {$key}, wartość musi być liczbą (ID licznika).");

                    return;
                }

                if (array_key_exists('value2', $ruleData) && (
                    ! is_int($ruleData['value2']) || $ruleData['value2'] < -2147483648 || $ruleData['value2'] > 2147483647
                )) {
                    $fail("Dla rule: {$key}, zmiana licznika musi być liczbą całkowitą od -2147483648 do 2147483647.");

                    return;
                }
            } elseif ($key === DialogNodeAdditionalAction::BLESSING->value) {
                $blessingValue = $ruleData['value'] ?? null;
                if (! is_numeric($blessingValue)) {
                    $fail("Dla rule: {$key}, wartość musi być liczbą (ID przedmiotu).");

                    return;
                }

                $exists = BaseItem::where('id', $blessingValue)->where('category', 'blessings')->exists();
                if (! $exists) {
                    $fail("Dla rule: {$key}, wybrany przedmiot nie istnieje lub nie jest błogosławieństwem.");

                    return;
                }

                if (array_key_exists('scale', $ruleData) && ! is_bool($ruleData['scale'])) {
                    $fail("Dla rule: {$key}, 'scale' musi być booleanem.");

                    return;
                }
            } elseif ($key === DialogNodeAdditionalAction::SET_OUTFIT->value) {
                $outfitValue = $ruleData['value'] ?? null;
                if (! is_string($outfitValue) || empty(trim($outfitValue))) {
                    $fail("Dla rule: {$key}, wartość musi być niepustym ciągiem znaków (ścieżka do grafiki).");

                    return;
                }

                if (! array_key_exists('duration', $ruleData) || ! is_numeric($ruleData['duration'])) {
                    $fail("Dla rule: {$key}, 'duration' musi być liczbą.");

                    return;
                }

                if ($ruleData['duration'] < 0) {
                    $fail("Dla rule: {$key}, 'duration' nie może być ujemna.");

                    return;
                }
            } elseif ($key === DialogNodeAdditionalAction::ADD_EXP_PERCENT->value) {
                if (! is_numeric($ruleData['value'])) {
                    $fail("Dla rule: {$key}, wartość musi być liczbą.");

                    return;
                }

                $expPercentValue = (float) $ruleData['value'];
                if ($expPercentValue < 0 || $expPercentValue > 100) {
                    $fail("Dla rule: {$key}, wartość musi być w zakresie 0-100.");

                    return;
                }

                if (! preg_match('/^\d+(\.\d{1,2})?$/', (string) $ruleData['value'])) {
                    $fail("Dla rule: {$key}, wartość może mieć maksymalnie 2 miejsca po przecinku.");

                    return;
                }
            } elseif (! is_numeric($ruleData['value'])) {
                $fail("Dla rule: {$key}, wartość musi być liczbą.");

                return;
            }
        }
    }
}
