<script setup lang="ts">
import { computed } from 'vue';
import RuleChips from './RuleChips.vue';
import { asRules, nodeTitle, shorten, summarizePath, SUCCESS_HANDLE, type DialogNode, type PathStep } from './flow';
import { describeRules, type Chip } from './rules';
import { useDialogEditor } from './useDialogEditor';

const props = defineProps<{ node: DialogNode }>();
const editor = useDialogEditor();

const steps = computed(() => editor.paths.value.get(props.node.id));
const summary = computed(() => summarizePath(steps.value ?? []));
const entries = computed(() => editor.allEdges.value.filter(({ edge }) => edge.node?.id === props.node.id));
const chips = (rules: Parameters<typeof describeRules>[0]): Chip[] => describeRules(rules, editor.references.value);
const chipList = (list: Parameters<typeof describeRules>[0][]): Chip[] => list.flatMap((rules, index) => chips(rules).map(chip => ({ ...chip, key: `${index}-${chip.key}` })));
const stepRules = (step: PathStep): Chip[] => chipList([asRules(step.exit.option?.rules), asRules(step.edge.rules)]);

const exitTitle = (exit: PathStep['exit']): string => {
    switch (exit.kind) {
        case 'start': return 'Gracz zagaduje NPC';
        case 'randomizer': return 'Losowanie';
        case 'profession': return `Profesja: ${editor.professionLabels[exit.option!.label] ?? exit.option!.label}`;
        case 'minigame': return exit.handle === SUCCESS_HANDLE ? 'Wygrana w minigrze' : 'Przegrana w minigrze';
        default: return `„${shorten(exit.option!.label, 90)}”`;
    }
};
</script>

<template>
    <div v-if="!steps" class="warn"><b>Nie da się tu dojść.</b> Przeciągnij kropkę przy dowolnej odpowiedzi na tę kwestię.</div>
    <template v-else>
        <div class="box">
            <dl class="dlg-sum">
                <dt>Potrzebuje</dt><dd><RuleChips v-if="summary.requires.length" :chips="chipList(summary.requires)" /><template v-else>niczego</template></dd>
                <dt>Odda</dt><dd><RuleChips v-if="summary.takes.length" :chips="chipList(summary.takes)" /><template v-else>nic</template></dd>
            </dl>
        </div>
        <div v-if="summary.conflict" class="warn"><b>Ta droga ma sprzeczne warunki.</b> {{ summary.conflict }}</div>
        <ol class="dlg-route">
            <li v-for="(step, index) in steps" :key="step.edge.edge_id">
                <span class="num">{{ index + 1 }}</span>
                <button type="button" @click="editor.select({ nodeId: step.exit.node.id, optionId: step.exit.option?.id, edgeId: step.edge.edge_id }, true)">{{ exitTitle(step.exit) }}</button>
                <RuleChips :chips="stepRules(step)" />
                <p v-for="blocker in step.blockers" :key="blocker.edge_id" class="dlg-blocker">
                    <template v-if="Object.keys(asRules(blocker.rules)).length">Gracz pójdzie gdzie indziej, jeśli: <RuleChips :chips="chips(asRules(blocker.rules))" /></template>
                    <template v-else>Wcześniejsze przejście bez warunków zawsze wygra z tym.</template>
                </p>
            </li>
        </ol>
        <button v-if="editor.routeTo.value !== node.id" type="button" class="mx-btn" @click="editor.showRoute(node.id)">Pokaż tę drogę na planszy</button>
    </template>
    <template v-if="entries.length > 1">
        <h3>Wszystkie wejścia ({{ entries.length }})</h3>
        <button v-for="{ exit, edge } in entries" :key="edge.edge_id" type="button" class="dlg-entry" @click="editor.select({ nodeId: exit.node.id, optionId: exit.option?.id, edgeId: edge.edge_id }, true)">
            {{ exitTitle(exit) }}<small>{{ shorten(nodeTitle(exit.node), 60) }}</small>
            <RuleChips :chips="chipList([asRules(exit.option?.rules), asRules(edge.rules)])" />
        </button>
    </template>
</template>
