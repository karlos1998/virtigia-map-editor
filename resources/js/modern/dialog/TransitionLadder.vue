<script setup lang="ts">
import { computed, ref } from 'vue';
import DestinationSelect from './DestinationSelect.vue';
import RuleList from './RuleList.vue';
import { asRules, orderTransitions, ruleCount, type Exit, type Rules } from './flow';
import { useDialogEditor } from './useDialogEditor';

const props = defineProps<{ exit: Exit }>();
const rules = defineModel<Record<string, Rules>>({ required: true });
const editor = useDialogEditor();
const choosing = ref(false);

/** Kolejność liczona z wersji roboczej, więc od razu widać, co gra sprawdzi najpierw. */
const transitions = computed(() => orderTransitions(props.exit.edges.map(edge => ({ ...edge, rules: rules.value[edge.edge_id] ?? asRules(edge.rules) }))));
const random = computed(() => props.exit.kind === 'randomizer');
const gap = computed(() => !random.value && transitions.value.length > 0 && transitions.value.every(edge => ruleCount(edge) > 0));
const single = computed(() => ['minigame', 'profession'].includes(props.exit.kind));
const chance = (edge: Exit['edges'][number]): number => Number(asRules(edge.rules).percentageChance?.value ?? 0);
const total = computed(() => transitions.value.reduce((sum, edge) => sum + chance(edge), 0));

const setRules = (edgeId: number, value: Rules): void => {
    rules.value = { ...rules.value, [edgeId]: value };
};

const setChance = (edgeId: number, event: Event): void => {
    const value = Math.max(0, Math.min(100, Number((event.target as HTMLInputElement).value || 0)));
    const current = rules.value[edgeId] ?? {};
    setRules(edgeId, value ? { ...current, percentageChance: { value2: null, consume: false, ...current.percentageChance, value } } : Object.fromEntries(Object.entries(current).filter(([key]) => key !== 'percentageChance')));
};

const title = (edge: Exit['edges'][number], index: number): string => {
    if (random.value) {
        return `Wynik ${index + 1}`;
    }

    return ruleCount(edge) ? 'Jeśli gracz spełnia:' : transitions.value.length > 1 ? 'W przeciwnym razie' : 'Zawsze';
};

const tied = (edge: Exit['edges'][number]): boolean => !random.value && ruleCount(edge) > 0 && transitions.value.some(other => other.edge_id !== edge.edge_id && ruleCount(other) === ruleCount(edge));

const connect = async (targetId: number | null): Promise<void> => {
    if (targetId) {
        choosing.value = false;
        await editor.addEdge(props.exit, targetId);
    }
};

const removeEdge = (edgeId: number): void => editor.confirmRemoval('Usunąć to przejście razem z jego warunkami?', () => void editor.removeEdge(edgeId));
</script>

<template>
    <div>
        <p v-if="transitions.length > 1 && !random" class="hint">Gra sprawdza po kolei i bierze pierwsze pasujące. Najpierw idą przejścia z większą liczbą warunków.</p>
        <p v-if="random && transitions.length" class="hint">{{ total ? `Szanse razem: ${total}%.` : 'Bez ustawionych szans gra losuje po równo.' }}</p>
        <div v-for="(edge, index) in transitions" :key="edge.edge_id" class="box" :class="{ on: editor.selection.value?.edgeId === edge.edge_id }">
            <div class="dlg-step"><span class="num">{{ index + 1 }}</span><b>{{ title(edge, index) }}</b><button type="button" class="x" aria-label="Usuń przejście" @click="removeEdge(edge.edge_id)">×</button></div>
            <label v-if="random" class="dlg-inline">Szansa <input type="number" min="0" max="100" :value="chance(edge)" @input="setChance(edge.edge_id, $event)"> %</label>
            <RuleList v-else add-label="+ warunek" :model-value="rules[edge.edge_id] ?? {}" @update:model-value="setRules(edge.edge_id, $event)" />
            <div class="dlg-dest">
                <span aria-hidden="true">→</span>
                <DestinationSelect :model-value="edge.node?.id ?? null" @update:model-value="editor.retargetEdge(edge.edge_id, $event!)" />
                <button v-if="edge.node" type="button" class="mx-btn small icon" aria-label="Pokaż kwestię docelową" title="Pokaż kwestię docelową" @click="editor.select({ nodeId: edge.node.id }, true)"><i class="pi pi-arrow-right" /></button>
            </div>
            <p v-if="tied(edge)" class="dlg-note">Inne przejście ma tyle samo warunków. Gdy gracz spełni oba zestawy, zwykle wygra starsze przejście.</p>
        </div>

        <div v-if="gap" class="warn">
            <b>Brak wyjścia awaryjnego.</b> Gdy gracz nie spełni warunków, {{ exit.kind === 'start' ? 'NPC nic nie powie' : 'okno zamknie się bez komunikatu' }}.
            <button v-if="!single" type="button" class="mx-btn small green mt-2" @click="editor.guard(() => void editor.addConnectedNode(exit))">Dodaj „w przeciwnym razie”</button>
        </div>
        <div v-if="!transitions.length" class="box">{{ exit.kind === 'start' ? 'Rozmowa nie ma od czego się zacząć.' : '■ Tu rozmowa się kończy.' }}</div>

        <template v-if="!single || !transitions.length">
            <DestinationSelect v-if="choosing" class="mt-2 w-full" :model-value="null" placeholder="Wybierz kwestię docelową" @update:model-value="connect" />
            <div class="dlg-pair">
                <button type="button" class="plus" @click="editor.guard(() => void editor.addConnectedNode(exit))">+ nowa kwestia</button>
                <button type="button" class="plus" @click="choosing = !choosing">+ do istniejącej</button>
            </div>
        </template>
    </div>
</template>
