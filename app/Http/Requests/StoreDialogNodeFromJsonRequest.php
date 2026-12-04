<?php

namespace App\Http\Requests;

use App\Enums\DialogNodeOptionAdditionalAction;
use App\Enums\Profession;
use App\Rules\DialogAnswerTimeout;
use App\Rules\DialogCounterReferences;
use App\Rules\DialogNodeAdditionalActionsValidator;
use App\Rules\DialogNodeEffectRules;
use App\Rules\DialogOptionRuleValidator;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rules\Enum;

class StoreDialogNodeFromJsonRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $professionNode = $this->input('node.type') === 'profession';

        return [
            ...DialogNodeEffectRules::for('node.action_data.effects', $this->input('node.type') === 'special'),
            'node.action_data.answerTimeout' => ['nullable', new DialogAnswerTimeout(
                fn () => $this->input('options', []),
                fn () => $this->input('node.type'),
            )],
            'options.*.id' => ['sometimes', 'integer', 'min:1', 'distinct'],
            'node' => ['required', 'array'],
            'node.type' => ['required', 'in:special,shop,hotel,teleportation,randomizer,profession,minigame'],
            'node.position' => ['required', 'array'],
            'node.position.x' => ['required', 'numeric'],
            'node.position.y' => ['required', 'numeric'],
            'node.content' => ['nullable', 'string', 'min:3', 'max:2000', new DialogCounterReferences],
            'node.additional_actions' => [
                'nullable',
                'array',
                new DialogNodeAdditionalActionsValidator,
            ],
            'node.action_data' => ['nullable', 'required_if:node.type,minigame', 'array'],
            'node.action_data.minigame' => ['required_if:node.type,minigame', 'array'],
            'node.action_data.minigame.type' => ['required_if:node.type,minigame', 'in:pipes,saper,mastermind,random'],
            'node.action_data.minigame.difficulty' => ['required_if:node.type,minigame', 'integer', 'min:1', 'max:3'],
            'node.action_data.focus' => ['nullable', 'array'],
            'node.action_data.focus.type' => ['required_with:node.action_data.focus', 'in:npc,coordinates,reset'],
            'node.action_data.focus.npcId' => ['nullable', 'required_if:node.action_data.focus.type,npc', 'integer'],
            'node.action_data.focus.locationId' => ['nullable', 'integer'],
            'node.action_data.focus.mapId' => ['nullable', 'integer'],
            'node.action_data.focus.x' => ['nullable', 'required_if:node.action_data.focus.type,npc,coordinates', 'integer'],
            'node.action_data.focus.y' => ['nullable', 'required_if:node.action_data.focus.type,npc,coordinates', 'integer'],
            'options' => $professionNode ? ['required', 'array', 'size:'.count(Profession::cases())] : [
                'nullable',
                'array',
                function (string $attribute, mixed $value, Closure $fail): void {
                    $nodeType = $this->input('node.type');

                    if ($nodeType === 'special' && (empty($value) || ! is_array($value))) {
                        $fail('Dla node typu special wymagane jest co najmniej jedno option.');
                    }
                },
            ],
            'options.*' => ['required', 'array'],
            'options.*.label' => $professionNode
                ? ['required', 'string', 'distinct:strict', new Enum(Profession::class)]
                : ['required', 'string', 'min:3', 'max:1000'],
            'options.*.additional_action' => ['nullable', new Enum(DialogNodeOptionAdditionalAction::class)],
            'options.*.additional_actions' => ['nullable', 'array', new DialogNodeAdditionalActionsValidator],
            'options.*.cooldown' => ['nullable', 'integer', 'min:1'],
            'options.*.rules' => ['nullable', 'array', new DialogOptionRuleValidator],
        ];
    }
}
