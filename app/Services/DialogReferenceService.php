<?php

namespace App\Services;

use App\Enums\DialogNodeAdditionalAction as Action;
use App\Enums\DialogNodeOptionRule as Rule;
use App\Facades\AssetUrl;
use App\Models\BaseItem;
use App\Models\Dialog;
use App\Models\DialogCounter;
use App\Models\DialogEdge;
use App\Models\DialogNode;
use App\Models\DialogNodeOption;
use App\Models\Quest;
use App\Models\QuestStep;
use App\Models\SeasonalEvent;
use Illuminate\Support\Collection;

/**
 * Zamienia identyfikatory z reguł i akcji dialogu na nazwy, żeby edytor nie pokazywał samych numerów.
 */
class DialogReferenceService
{
    private const array QUEST_RULES = [Rule::QUEST_STEP, Rule::QUEST_BEFORE_STEP, Rule::QUEST_AFTER_STEP];

    /**
     * @return array{items: object, quests: object, steps: object, counters: object, events: object}
     */
    public function forDialog(Dialog $dialog): array
    {
        $dialog->loadMissing(['nodes.options', 'edges']);
        $options = $dialog->nodes->flatMap(fn (DialogNode $node): Collection => $node->options);
        $rules = $options
            ->map(fn (DialogNodeOption $option): mixed => $option->rules)
            ->concat($dialog->edges->map(fn (DialogEdge $edge): mixed => $edge->rules))
            ->filter(fn (mixed $value): bool => is_array($value));
        $actions = $options
            ->map(fn (DialogNodeOption $option): mixed => $option->additional_actions)
            ->concat($dialog->nodes->map(fn (DialogNode $node): mixed => $node->additional_actions))
            ->filter(fn (mixed $value): bool => is_array($value));

        $itemIds = $this->values($rules, [Rule::ITEMS, Rule::EQUIPPED_ITEMS])
            ->concat($this->values($actions, [Action::ADD_ITEMS, Action::BLESSING]));
        $counterIds = $this->values($rules, [Rule::DIALOG_COUNTER])
            ->concat($this->values($actions, [Action::ADD_DIALOG_COUNTER, Action::RESET_DIALOG_COUNTER]));
        $questKeys = $this->values($rules, self::QUEST_RULES);
        $stepIds = $this->prefixed($questKeys, 's-')
            ->concat($this->values($actions, [Action::SET_QUEST_STEP])->map(fn (mixed $value): int => (int) ltrim((string) $value, 's-')));

        $steps = QuestStep::query()->whereIn('id', $this->ids($stepIds))->get(['id', 'name', 'quest_id']);
        $quests = Quest::query()
            ->whereIn('id', $this->ids($this->prefixed($questKeys, 'q-')->concat($steps->pluck('quest_id'))))
            ->pluck('name', 'id');

        return [
            'items' => (object) BaseItem::query()->whereIn('id', $this->ids($itemIds))->get(['id', 'name', 'src'])
                ->mapWithKeys(fn (BaseItem $item): array => [$item->id => ['name' => $item->name, 'src' => AssetUrl::item($item->src)]])
                ->all(),
            'quests' => (object) $quests->all(),
            'steps' => (object) $steps
                ->mapWithKeys(fn (QuestStep $step): array => [$step->id => ['name' => $step->name, 'quest_id' => $step->quest_id]])
                ->all(),
            'counters' => (object) DialogCounter::query()->whereIn('id', $this->ids($counterIds))->pluck('name', 'id')->all(),
            'events' => (object) SeasonalEvent::query()
                ->whereIn('id', $this->ids($this->values($rules, [Rule::SEASONAL_EVENT])))
                ->pluck('name', 'id')
                ->all(),
        ];
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $entries
     * @param  array<int, Rule|Action>  $keys
     * @return Collection<int, mixed>
     */
    private function values(Collection $entries, array $keys): Collection
    {
        return $entries
            ->flatMap(fn (array $entry): array => array_map(fn (Rule|Action $key): mixed => data_get($entry, $key->value.'.value'), $keys))
            ->flatten()
            ->filter(fn (mixed $value): bool => is_int($value) || is_string($value))
            ->values();
    }

    /**
     * @param  Collection<int, mixed>  $keys
     * @return Collection<int, int>
     */
    private function prefixed(Collection $keys, string $prefix): Collection
    {
        return $keys
            ->filter(fn (mixed $key): bool => is_string($key) && str_starts_with($key, $prefix))
            ->map(fn (string $key): int => (int) substr($key, strlen($prefix)))
            ->values();
    }

    /**
     * @param  Collection<int, mixed>  $ids
     * @return array<int, int>
     */
    private function ids(Collection $ids): array
    {
        return $ids->map(fn (mixed $id): int => (int) $id)->filter()->unique()->values()->all();
    }
}
