<script setup lang="ts">
import { computed } from 'vue';
import { asActions, asRules, exitsOf } from './flow';
import { weekdays } from './rules';
import { useDialogEditor } from './useDialogEditor';

const editor = useDialogEditor();
const character = editor.character;

/** Pokazujemy tylko te cechy postaci, od których ten dialog naprawdę zależy. */
const usage = computed(() => {
    const rules = editor.allEdges.value.map(({ edge }) => asRules(edge.rules)).concat(editor.nodes.value.flatMap(node => (node.data.options ?? []).map(option => asRules(option.rules))));
    const actions = editor.nodes.value.flatMap(node => [asActions(node.data.additional_actions), ...(node.data.options ?? []).map(option => asActions(option.additional_actions))]);
    const values = (key: string): number[] => [...new Set([...rules, ...actions].flatMap((entry) => {
        const value = entry[key]?.value;

        return Array.isArray(value) ? value : value ? [value] : [];
    }).map(value => Number(value)).filter(Number.isInteger))];

    return {
        keys: new Set(rules.flatMap(entry => Object.keys(entry))),
        items: [...new Set([...values('items'), ...values('addItems')])],
        equipped: values('equippedItems'),
        counters: [...new Set([...values('dialogCounter'), ...values('addDialogCounter'), ...values('resetDialogCounter')])],
        events: values('seasonalEvent'),
    };
});

const quests = computed(() => Object.entries(editor.references.value.quests).map(([id, name]) => ({
    id: Number(id), name,
    steps: Object.entries(editor.references.value.steps).filter(([, step]) => step.quest_id === Number(id)).map(([stepId, step]) => ({ id: Number(stepId), name: step.name })).sort((left, right) => left.id - right.id),
})));

const hasProfession = computed(() => editor.nodes.value.some(node => node.type === 'profession' && exitsOf(node).some(exit => exit.edges.length)));
const changed = computed(() => JSON.stringify(character) !== editor.startedWith.value);
const itemName = (id: number): string => editor.references.value.items[id]?.name ?? `Przedmiot #${id}`;

const setQuest = (questId: number, event: Event): void => {
    const step = Number((event.target as HTMLSelectElement).value);

    if (step < 0) {
        delete character.quests[questId];
    } else {
        character.quests[questId] = step;
    }
};

const changeItem = (id: number, amount: number): void => {
    character.items[id] = Math.max(0, (character.items[id] ?? 0) + amount);
};

const toggle = (list: number[], id: number): void => {
    const index = list.indexOf(id);

    if (index >= 0) {
        list.splice(index, 1);
    } else {
        list.push(id);
    }
};
</script>

<template>
    <div class="mx-side">
        <div class="dlg-hero">
            <h3>Postać testowa</h3>
            <p>Widać tylko to, co ten dialog sprawdza. Nic tutaj nie zmienia prawdziwych postaci.</p>
            <label v-for="quest in quests" :key="quest.id">Quest „{{ quest.name }}”
                <select :value="character.quests[quest.id] ?? -1" @change="setQuest(quest.id, $event)">
                    <option :value="-1">nierozpoczęty</option>
                    <option v-if="!quest.steps.length" :value="0">rozpoczęty</option>
                    <option v-for="step in quest.steps" :key="step.id" :value="step.id">{{ step.name }}</option>
                </select>
            </label>
            <label v-if="hasProfession">Profesja<select v-model="character.profession"><option v-for="(label, code) in editor.professionLabels" :key="code" :value="code">{{ label }}</option></select></label>
            <label>Poziom<input v-model.number="character.level" type="number" min="1"></label>
            <label>Złoto<input v-model.number="character.gold" type="number" min="0"></label>
            <label v-if="usage.keys.has('honorPoints')">Punkty honoru<input v-model.number="character.honorPoints" type="number" min="0"></label>
            <label v-if="usage.keys.has('dragonTears')">Smocze łzy<input v-model.number="character.dragonTears" type="number" min="0"></label>
            <label v-if="usage.keys.has('activePlayersOnMap')">Gracze na mapie<input v-model.number="character.playersOnMap" type="number" min="1"></label>
            <label v-if="usage.keys.has('timeAfter') || usage.keys.has('timeBefore')">Godzina<input v-model="character.time" type="time"></label>
            <label v-if="usage.keys.has('weekday')">Dzień tygodnia<select v-model.number="character.weekday"><option v-for="(day, index) in weekdays" :key="day" :value="index + 1">{{ day }}</option></select></label>
            <label v-for="id in usage.counters" :key="`counter-${id}`">Licznik „{{ editor.references.value.counters[id] ?? `#${id}` }}”<input type="number" min="0" :value="character.counters[id] ?? 0" @input="character.counters[id] = Number(($event.target as HTMLInputElement).value)"></label>

            <div v-if="usage.items.length" class="dlg-bag">
                <span>Torba</span>
                <div v-for="id in usage.items" :key="id">
                    <img v-if="editor.references.value.items[id]?.src" :src="editor.references.value.items[id].src!" alt=""><i v-else />
                    <span>{{ itemName(id) }}</span>
                    <button type="button" :aria-label="`Mniej: ${itemName(id)}`" @click="changeItem(id, -1)">−</button><b>{{ character.items[id] ?? 0 }}</b><button type="button" :aria-label="`Więcej: ${itemName(id)}`" @click="changeItem(id, 1)">+</button>
                </div>
            </div>
            <label v-for="id in usage.equipped" :key="`equipped-${id}`" class="check"><input type="checkbox" :checked="character.equipped.includes(id)" @change="toggle(character.equipped, id)">Ma założone: {{ itemName(id) }}</label>
            <label v-for="id in usage.events" :key="`event-${id}`" class="check"><input type="checkbox" :checked="character.events.includes(id)" @change="toggle(character.events, id)">Trwa „{{ editor.references.value.events[id] ?? `wydarzenie #${id}` }}”</label>
            <label v-if="usage.keys.has('brotherhood')" class="check"><input v-model="character.brotherhood" type="checkbox">Należy do bractwa</label>
            <label v-if="usage.keys.has('birthday')" class="check"><input v-model="character.birthday" type="checkbox">Ma dziś urodziny</label>
            <label v-if="usage.keys.has('hasActiveBlessing')" class="check"><input v-model="character.blessing" type="checkbox">Ma błogosławieństwo</label>
        </div>
        <div class="dlg-hero-foot">
            <p v-if="changed">Zmiany postaci zadziałają od nowej rozmowy.</p>
            <button type="button" class="mx-btn green w-full" @click="editor.restartConversation()">Zacznij od nowa</button>
        </div>
    </div>
</template>
