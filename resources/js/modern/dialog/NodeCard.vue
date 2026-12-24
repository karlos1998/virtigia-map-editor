<script setup lang="ts">
import { computed } from 'vue';
import { Handle, Position } from '@vue-flow/core';
import RuleChips from './RuleChips.vue';
import TransitionRow from './TransitionRow.vue';
import { asActions, asRules, exitsOf, hasFallback, nodeTitle, orderTransitions, SUCCESS_HANDLE, type DialogOption, type Exit } from './flow';
import { describeActions, describeRules, type Chip } from './rules';
import { useDialogEditor } from './useDialogEditor';

const props = defineProps<{ id: string }>();
const editor = useDialogEditor();

const node = computed(() => editor.nodesById.value.get(Number(props.id)));
const exits = computed(() => (node.value ? exitsOf(node.value) : []));
const direct = computed(() => exits.value.filter(exit => !exit.option));
const options = computed(() => exits.value.filter(exit => exit.option));
const selected = computed(() => editor.selection.value?.nodeId === Number(props.id));

const nodeChips = computed<Chip[]>(() => {
    const data = node.value?.data;
    const action = data?.action_data;
    const chips = describeActions(data?.additional_actions, null, editor.references.value);

    if (node.value?.type === 'special') {
        if (action?.answerTimeout) {
            chips.push({ key: 'timeout', text: `czas na odpowiedź: ${action.answerTimeout.seconds} s`, tone: 'need' });
        }

        if (action?.focus) {
            chips.push({ key: 'focus', text: action.focus.type === 'reset' ? 'kamera wraca do gracza' : 'ustawia kamerę', tone: 'need' });
        }

        if (action?.effects) {
            chips.push({ key: 'effects', text: 'efekty specjalne', tone: 'need' });
        }
    }

    return chips;
});

const minigames: Record<string, string> = { pipes: 'Rurki', saper: 'Kryształy', mastermind: 'Kolory', random: 'Losowa gra' };
const summary = computed<string | null>(() => {
    const data = node.value?.data;

    switch (node.value?.type) {
        case 'shop': return data?.shop ? `${data.shop.items_count} przedmiotów w sklepie` : null;
        case 'hotel': return data?.hotel ? `${data.hotel.rooms_count} pokoi w hotelu` : null;
        case 'minigame': return `${minigames[data?.action_data?.minigame?.type] ?? 'Rurki'}, poziom trudności ${data?.action_data?.minigame?.difficulty ?? 1}`;
        case 'teleportation': {
            const target = data?.action_data?.teleportation;

            return target?.mapId ? `Pole ${target.x}, ${target.y}${target.createInstance ? ', osobna mapa dla gracza' : ''}` : null;
        }
        default: return null;
    }
});

const optionLabel = (option: DialogOption): string => (node.value?.type === 'profession' ? editor.professionLabels[option.label] ?? option.label : option.label);

const optionIcon = (option: DialogOption): string => {
    const target = option.edges[0]?.node?.type;
    const actions = asActions(option.additional_actions);

    if (!option.edges.length && !option.additional_action && !Object.keys(actions).length) {
        return 'exit';
    }

    if (target === 'shop' || target === 'hotel') {
        return 'shop';
    }

    return actions.setQuestStep || asRules(option.rules).questStep ? 'quest' : options.value.length === 1 ? 'next' : '';
};

const optionChips = (option: DialogOption): Chip[] => {
    const chips = describeActions(option.additional_actions, option.additional_action, editor.references.value);

    return option.cooldown ? [...chips, { key: 'cooldown', text: `raz na ${option.cooldown} s`, tone: 'need' }] : chips;
};

const outcomeCaption = (exit: Exit): string | undefined => (exit.kind === 'minigame' ? (exit.handle === SUCCESS_HANDLE ? 'po wygranej' : 'po przegranej') : undefined);
const openHandle = (exit: Exit): string => `new-${exit.option?.id ?? exit.handle ?? 'direct'}`;
const isGap = (exit: Exit): boolean => exit.kind !== 'randomizer' && exit.edges.length > 0 && !hasFallback(exit);
const select = (optionId?: number, edgeId?: number): void => editor.select({ nodeId: Number(props.id), optionId, edgeId });
</script>

<template>
    <section
        v-if="node"
        class="dlg-node"
        :class="[node.type, { sel: selected, hot: editor.highlighted.value.nodes.has(node.id), now: editor.mode.value === 'test' && editor.conversation.value?.node?.id === node.id, bad: editor.problemNodes.value.has(node.id) }]"
    >
        <Handle v-if="node.type !== 'start'" id="in" type="target" :position="Position.Left" class="dlg-in" />
        <header class="dlg-say" @click="select()">
            <i>#{{ node.id }}</i>
            <p :class="{ strong: node.type !== 'special' }">{{ nodeTitle(node) }}</p>
            <small v-if="summary">{{ summary }}</small>
        </header>
        <RuleChips v-if="nodeChips.length" class="dlg-does" :chips="nodeChips" @click="select()" />

        <div v-for="exit in direct" :key="openHandle(exit)" class="dlg-direct">
            <TransitionRow v-for="edge in orderTransitions(exit.edges)" :key="edge.edge_id" :edge="edge" :kind="exit.kind" :many="exit.edges.length > 1" :caption="outcomeCaption(exit)" @click="select(undefined, edge.edge_id)" />
            <div v-if="isGap(exit)" class="dlg-go gap">w przeciwnym razie rozmowa się nie zacznie</div>
            <div v-if="exit.kind !== 'minigame' || !exit.edges.length" class="dlg-end" @click="select()">
                {{ exit.kind === 'minigame' ? `${outcomeCaption(exit)}: koniec rozmowy` : '+ kolejne przejście' }}
                <Handle :id="openHandle(exit)" type="source" :position="Position.Right" class="dlg-port" />
            </div>
        </div>

        <div v-for="exit in options" :key="exit.option!.id" class="dlg-opt" :class="{ sel: editor.selection.value?.optionId === exit.option!.id }" @click="select(exit.option!.id)">
            <i class="dlg-icon" :class="optionIcon(exit.option!)" />
            <p>{{ optionLabel(exit.option!) }}</p>
            <RuleChips :chips="describeRules(asRules(exit.option!.rules), editor.references.value)" label="widoczna, gdy" />
            <RuleChips :chips="optionChips(exit.option!)" />
            <TransitionRow v-for="edge in orderTransitions(exit.edges)" :key="edge.edge_id" :edge="edge" :kind="exit.kind" :many="exit.edges.length > 1" @click.stop="select(exit.option!.id, edge.edge_id)" />
            <div v-if="isGap(exit)" class="dlg-go gap">w przeciwnym razie okno się zamyka</div>
            <div v-if="!exit.edges.length || (exit.kind === 'option' && editor.selection.value?.optionId === exit.option!.id)" class="dlg-end">
                {{ exit.edges.length ? '+ kolejne przejście' : '■ kończy rozmowę' }}
                <Handle :id="openHandle(exit)" type="source" :position="Position.Right" class="dlg-port" />
            </div>
        </div>
    </section>
</template>
