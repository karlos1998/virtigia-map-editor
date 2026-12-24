<script setup lang="ts">
import { computed } from 'vue';
import ProblemNotes from './ProblemNotes.vue';
import SaveBar from './SaveBar.vue';
import TransitionLadder from './TransitionLadder.vue';
import RouteSummary from './RouteSummary.vue';
import NodeButtons from './NodeButtons.vue';
import { asRules, exitsOf, nodeTitle, SUCCESS_HANDLE, type DialogNode, type Rules } from './flow';
import { useDialogEditor } from './useDialogEditor';
import { useDraft } from './useDraft';

type DirectDraft = { edges: Record<string, Rules>; minigame: { type: string; difficulty: number } | null };

const props = defineProps<{ node: DialogNode }>();
const editor = useDialogEditor();
const exits = computed(() => exitsOf(props.node));
const problems = computed(() => editor.problems.value.filter(problem => problem.nodeId === props.node.id && problem.fix !== 'add-fallback'));
const headings: Record<string, string> = { start: 'Od czego zacząć rozmowę', randomizer: 'Wyniki losowania' };

const { draft, dirty, save, reset } = useDraft<DirectDraft>(() => ({
    edges: Object.fromEntries((props.node.data.edges ?? []).map(edge => [edge.edge_id, asRules(edge.rules)])),
    minigame: props.node.type === 'minigame' ? { type: 'pipes', difficulty: 1, ...props.node.data.action_data?.minigame } : null,
}), async (value) => {
    const saved = await editor.saveTransitions(props.node.id, Object.entries(value.edges).map(([id, rules]) => ({ edge_id: Number(id), rules })));

    return saved && (!value.minigame || await editor.saveNodeTarget(props.node.id, 'action', { minigame: value.minigame }));
});
</script>

<template>
    <aside class="mx-paper dlg-paper">
        <h2>{{ nodeTitle(node) }} <small>#{{ node.id }}</small></h2>
        <ProblemNotes :problems="problems" />
        <template v-if="draft.minigame">
            <label class="dlg-field">Gra
                <select v-model="draft.minigame.type"><option value="pipes">Rurki</option><option value="saper">Kryształy</option><option value="mastermind">Kolory</option><option value="random">Losowa</option></select>
            </label>
            <label class="dlg-field">Poziom trudności
                <select v-model.number="draft.minigame.difficulty"><option :value="1">1</option><option :value="2">2</option><option :value="3">3</option></select>
            </label>
        </template>
        <template v-for="exit in exits" :key="exit.handle ?? 'direct'">
            <h3>{{ exit.kind === 'minigame' ? (exit.handle === SUCCESS_HANDLE ? 'Po wygranej' : 'Po przegranej') : headings[node.type] }}</h3>
            <TransitionLadder v-model="draft.edges" :exit="exit" />
        </template>
        <template v-if="node.type !== 'start'">
            <h3>Jak gracz tu dojdzie</h3>
            <RouteSummary :node="node" />
            <NodeButtons :node="node" />
        </template>
        <SaveBar :dirty="dirty" :save="save" :reset="reset" />
    </aside>
</template>
