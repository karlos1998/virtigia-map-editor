<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import BaseItemSearchSelect from '@/Components/BaseItemSearchSelect.vue';
import QuestRuleSelector from '@/Pages/Dialog/Componnts/QuestRuleSelector.vue';
import type { BaseItemResource } from '@/Resources/BaseItem.resource';
import RulePicker from './RulePicker.vue';
import { asRules, contradiction, type Rules } from './flow';
import { consumableRules, createRule, ruleLabel, weekdays } from './rules';
import { useDialogEditor } from './useDialogEditor';

const props = defineProps<{ addLabel: string; hidden?: string[]; empty?: string }>();
const model = defineModel<Rules>({ required: true });
const editor = useDialogEditor();
const picking = ref(false);
const itemSearch = ref(0);

const rules = computed(() => asRules(model.value));
const problem = computed(() => {
    const complete = Object.values(rules.value).every(rule => rule.value !== null && rule.value !== '' && !(Array.isArray(rule.value) && !rule.value.length));

    return complete ? contradiction(rules.value) : null;
});

const numericRules = ['gold', 'honorPoints', 'dragonTears', 'level', 'levelBelow', 'activePlayersOnMap', 'percentageChance'];
const questRules = ['questStep', 'questBeforeStep', 'questAfterStep'];
const descriptions: Record<string, string> = {
    questStep: 'Cały quest: gracz ma go rozpoczętego. Etap: gracz jest dokładnie na nim.',
    questBeforeStep: 'Cały quest: gracz go nie ma. Etap: gracz ma quest i jest wcześniej.',
    questAfterStep: 'Wybierz etap: gracz jest już dalej. Dla całego questa gra sprawdza, czy gracz go nie ma.',
    birthday: 'Gracz ma dziś urodziny.', brotherhood: 'Postać należy do Karmazynowego bractwa.', hasActiveBlessing: 'Postać ma założone błogosławieństwo.',
};

watch(rules, (value) => {
    if (questRules.some(key => value[key])) {
        editor.loadQuests();
    }

    if (value.dialogCounter) {
        void editor.loadLookup('counters');
    }

    if (value.seasonalEvent) {
        void editor.loadLookup('events');
    }
}, { immediate: true });

const update = (key: string, change: Partial<Rules[string]>): void => {
    model.value = { ...rules.value, [key]: { ...rules.value[key], ...change } };
};

const add = (key: string): void => {
    model.value = { ...rules.value, [key]: createRule(key) };
};

const remove = (key: string): void => {
    model.value = Object.fromEntries(Object.entries(rules.value).filter(([name]) => name !== key));
};

const itemIds = (key: string): number[] => (rules.value[key].value as number[] | null) ?? [];
const amounts = (key: string): number[] => {
    const values = rules.value[key].value2 as number[] | null;

    return itemIds(key).map((_, index) => values?.[index] ?? 1);
};

const addItem = (key: string, item: BaseItemResource | null): void => {
    if (!item?.id || itemIds(key).includes(item.id)) {
        return;
    }

    editor.references.value.items[item.id] = { name: item.name, src: item.src };
    update(key, { value: [...itemIds(key), item.id], value2: key === 'items' ? [...amounts(key), 1] : null });
    itemSearch.value++;
};

const removeItem = (key: string, index: number): void => update(key, {
    value: itemIds(key).filter((_, position) => position !== index),
    value2: key === 'items' ? amounts(key).filter((_, position) => position !== index) : null,
});

const setAmount = (key: string, index: number, amount: number): void => update(key, { value2: amounts(key).map((current, position) => (position === index ? Math.max(1, amount || 1) : current)) });

const toggleDay = (day: number): void => {
    const days = (rules.value.weekday.value as number[]).map(Number);
    update('weekday', { value: days.includes(day) ? days.filter(item => item !== day) : [...days, day].sort() });
};

const counter = computed(() => (Array.isArray(rules.value.dialogCounter?.value2) ? rules.value.dialogCounter.value2 as [string, number] : ['=', 0] as [string, number]));
const number = (event: Event): number => Number((event.target as HTMLInputElement).value || 0);
const text = (event: Event): string => (event.target as HTMLInputElement).value;
</script>

<template>
    <div>
        <p v-if="!Object.keys(rules).length && props.empty" class="hint">{{ props.empty }}</p>
        <div v-for="(rule, key) in rules" :key="key" class="dlg-rule" :class="{ take: rule.consume }">
            <b>{{ ruleLabel(key) }}</b>
            <button type="button" class="x" :aria-label="`Usuń warunek ${ruleLabel(key)}`" @click="remove(key)">×</button>
            <div class="dlg-rule-fields">
                <template v-if="numericRules.includes(key)">
                    <input type="number" min="0" :max="key === 'percentageChance' ? 100 : 2000000000" :value="rule.value" :aria-label="ruleLabel(key)" @input="update(key, { value: number($event) })">
                    <span v-if="key === 'percentageChance'">%</span>
                </template>
                <input v-else-if="key === 'timeAfter' || key === 'timeBefore'" type="time" :value="rule.value" :aria-label="ruleLabel(key)" @input="update(key, { value: text($event) || null })">
                <input v-else-if="key === 'messageContent'" class="grow" maxlength="100" placeholder="Tekst, który ma wpisać gracz" :value="rule.value" :aria-label="ruleLabel(key)" @input="update(key, { value: text($event) })">
                <div v-else-if="key === 'weekday'" class="dlg-days">
                    <button v-for="(day, index) in weekdays" :key="day" type="button" :title="day" :class="{ on: (rule.value as unknown[]).map(Number).includes(index + 1) }" :aria-pressed="(rule.value as unknown[]).map(Number).includes(index + 1)" @click="toggleDay(index + 1)">{{ day.slice(0, 2) }}</button>
                </div>
                <template v-else-if="key === 'items' || key === 'equippedItems'">
                    <div v-for="(id, index) in itemIds(key)" :key="id" class="dlg-item">
                        <img v-if="editor.references.value.items[id]?.src" :src="editor.references.value.items[id].src!" alt="">
                        <span>{{ editor.references.value.items[id]?.name ?? `Przedmiot #${id}` }}</span>
                        <input v-if="key === 'items'" type="number" min="1" max="1000" :value="amounts(key)[index]" aria-label="Ilość" @change="setAmount(key, index, number($event))">
                        <button type="button" class="x" aria-label="Usuń przedmiot" @click="removeItem(key, index)">×</button>
                    </div>
                    <BaseItemSearchSelect :key="itemSearch" class="w-full" :model-value="null" placeholder="+ przedmiot: nazwa lub #id" @update:model-value="addItem(key, $event as BaseItemResource)" />
                </template>
                <QuestRuleSelector
                    v-else-if="questRules.includes(key)" class="w-full" :model-value="rule.value as string | string[]" :quests="editor.quests.questNodes.value" :loading="editor.quests.loading.value"
                    :context-label="ruleLabel(key)" :context-description="descriptions[key]" @update:model-value="update(key, { value: $event })"
                />
                <template v-else-if="key === 'dialogCounter'">
                    <Select class="w-full" :model-value="rule.value" :options="editor.lookups.counters" option-label="name" option-value="id" filter placeholder="Wybierz licznik" aria-label="Licznik" @update:model-value="update(key, { value: $event })" />
                    <select :value="counter[0]" aria-label="Porównanie" @change="update(key, { value2: [text($event), counter[1]] })"><option value=">">większy niż</option><option value="=">równy</option><option value="<">mniejszy niż</option></select>
                    <input type="number" min="0" :value="counter[1]" aria-label="Wartość licznika" @input="update(key, { value2: [counter[0], number($event)] })">
                </template>
                <Select v-else-if="key === 'seasonalEvent'" class="w-full" :model-value="rule.value" :options="editor.lookups.events" option-label="name" option-value="id" filter placeholder="Wybierz wydarzenie" aria-label="Wydarzenie" @update:model-value="update(key, { value: $event })" />
                <span v-else class="hint !mb-0">{{ descriptions[key] ?? 'Warunek bez dodatkowych ustawień.' }}</span>
                <p v-if="key === 'questAfterStep' && (Array.isArray(rule.value) ? rule.value : [rule.value]).some(value => String(value).startsWith('q-'))" class="dlg-note">{{ descriptions.questAfterStep }}</p>
                <div v-if="consumableRules.includes(key)" class="dlg-seg">
                    <button type="button" :class="{ on: !rule.consume }" :aria-pressed="!rule.consume" @click="update(key, { consume: false })">Tylko sprawdź</button>
                    <button type="button" class="take" :class="{ on: rule.consume }" :aria-pressed="Boolean(rule.consume)" @click="update(key, { consume: true })">Zabierz graczowi</button>
                </div>
            </div>
        </div>
        <div v-if="problem" class="warn">{{ problem }}</div>
        <button type="button" class="plus" @click="picking = true">{{ addLabel }}</button>
        <RulePicker v-model:visible="picking" :used="Object.keys(rules)" :hidden="hidden" @pick="add" />
    </div>
</template>
