<?php

namespace Tests\Unit;

use App\Enums\DialogNodeAdditionalAction;
use App\Rules\DialogNodeAdditionalActionsValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class DialogNodeAdditionalActionsValidatorTest extends TestCase
{
    public function test_stamina_action_accepts_minutes_and_optional_shared_cooldown(): void
    {
        foreach ([['value' => 1], ['value' => 30, 'value2' => 86400], ['value' => 1440, 'value2' => 0]] as $action) {
            $errors = [];
            (new DialogNodeAdditionalActionsValidator)->validate('actions', ['addStamina' => $action],
                function (string $error) use (&$errors): void {
                    $errors[] = $error;
                });
            self::assertSame([], $errors);
        }

        foreach ([[], null, ['value' => 0], ['value' => 1441], ['value' => 1.5], ['value' => '30'],
            ['value' => 30, 'value2' => null], ['value' => 30, 'value2' => -1],
            ['value' => 30, 'value2' => 31536001], ['value' => 30, 'value2' => 1.5]] as $action) {
            self::assertFalse(DialogNodeAdditionalActionsValidator::hasValidStaminaAction($action));
        }
    }

    public function test_existing_counter_actions_without_an_amount_remain_valid(): void
    {
        self::assertSame([], $this->validateAction(['value' => 5]));
    }

    #[DataProvider('validAmounts')]
    public function test_counter_action_accepts_signed_integer_amounts(int $amount): void
    {
        self::assertSame([], $this->validateAction(['value' => 5, 'value2' => $amount]));
    }

    public static function validAmounts(): array
    {
        return [[1], [12], [0], [-7], [-2147483648], [2147483647]];
    }

    #[DataProvider('invalidAmounts')]
    public function test_counter_action_rejects_invalid_amounts(mixed $amount): void
    {
        self::assertNotSame([], $this->validateAction(['value' => 5, 'value2' => $amount]));
    }

    public static function invalidAmounts(): array
    {
        return [[null], [1.5], ['-2'], ['abc'], [true], [false], [[]], [[3]], [-2147483649], [2147483648]];
    }

    public function test_counter_action_still_requires_a_numeric_counter_id(): void
    {
        self::assertNotSame([], $this->validateAction(['value' => 'invalid', 'value2' => 5]));
        self::assertNotSame([], $this->validateAction(['value2' => 5]));
    }

    public function test_reward_binding_modes_follow_the_item_list(): void
    {
        self::assertTrue(DialogNodeAdditionalActionsValidator::hasValidItemBindings(['value' => [5]]));
        self::assertTrue(DialogNodeAdditionalActionsValidator::hasValidItemBindings([
            'value' => [5, 6, 7],
            'bindings' => ['none', 'boundToOwner', 'permanentlyBounded'],
        ]));
        foreach ([[], ['unknown'], ['bindsAfterEquip'], [null], [1 => 'none'], [['none']]] as $bindings) {
            self::assertFalse(DialogNodeAdditionalActionsValidator::hasValidItemBindings([
                'value' => [5],
                'bindings' => $bindings,
            ]));
        }
    }

    /**
     * @param  array<string, mixed>  $action
     * @return list<string>
     */
    private function validateAction(array $action): array
    {
        $errors = [];

        (new DialogNodeAdditionalActionsValidator)->validate('additional_actions', [
            DialogNodeAdditionalAction::ADD_DIALOG_COUNTER->value => $action,
        ], function (string $message) use (&$errors): void {
            $errors[] = $message;
        });

        return $errors;
    }
}
