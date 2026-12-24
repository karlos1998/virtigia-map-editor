<script setup lang="ts">
import { computed } from 'vue';
import { usePage } from '@inertiajs/vue3';
import ActionsField from './ActionsField.vue';
import ProblemNotes from './ProblemNotes.vue';
import RuleList from './RuleList.vue';
import SaveBar from './SaveBar.vue';
import TransitionLadder from './TransitionLadder.vue';
import { asActions, asRules, exitsOf, type Actions, type DialogNode, type Rules } from './flow';
import { closingActions } from './rules';
import { useDialogEditor } from './useDialogEditor';
import { useDraft } from './useDraft';

type OptionDraft = { label: string; rules: Rules; cooldown: number | null; additional_action: string | null; additional_actions: Actions; edges: Record<string, Rules> };

const props = defineProps<{ node: DialogNode; optionId: number }>();
const editor = useDialogEditor();
const optionActions = usePage<{ dialogNodeOptionAdditionalActionsList: { value: string; label: string }[] }>().props.dialogNodeOptionAdditionalActionsList;

const exit = computed(() => exitsOf(props.node).find(item => item.option?.id === props.optionId)!);
const option = computed(() => exit.value.option!);
const profession = computed(() => props.node.type === 'profession');
const problems = computed(() => editor.problems.value.filter(problem => problem.optionId === props.optionId && problem.fix !== 'add-fallback'));

const { draft, dirty, save, reset } = useDraft<OptionDraft>(() => ({
    label: option.value.label,
    rules: asRules(option.value.rules),
    cooldown: option.value.cooldown ?? null,
    additional_action: option.value.additional_action || null,
    additional_actions: asActions(option.value.additional_actions),
    edges: Object.fromEntries(option.value.edges.map(edge => [edge.edge_id, asRules(edge.rules)])),
}), value => editor.saveOption(props.node.id, props.optionId, { ...value, edges: Object.entries(value.edges).map(([id, rules]) => ({ edge_id: Number(id), rules })) }));

const setCooldown = (event: Event): void => {
    draft.value.cooldown = Number((event.target as HTMLInputElement).value) || null;
};
</script>

<template>
    <aside class="mx-paper dlg-paper">
        <h2>{{ profession ? editor.professionLabels[option.label] : 'Odpowiedź gracza' }} <small>#{{ option.id }}</small></h2>
        <template v-if="!profession">
            <textarea v-model="draft.label" maxlength="1000" rows="3" aria-label="Treść odpowiedzi" />
            <ProblemNotes :problems="problems" />
            <h3>Kiedy gracz ją widzi</h3>
            <RuleList v-model="draft.rules" add-label="+ warunek widoczności" empty="Zawsze." :hidden="['messageContent']" />
        </template>
        <ProblemNotes v-else :problems="problems" />

        <h3>Dokąd prowadzi</h3>
        <p v-if="closingActions.includes(draft.additional_action ?? '') && option.edges.length" class="warn">Wybrana akcja zamyka rozmowę, więc gra nie dojdzie do tych przejść.</p>
        <TransitionLadder v-model="draft.edges" :exit="exit" />

        <template v-if="!profession">
            <h3>Po kliknięciu</h3>
            <ActionsField v-model="draft.additional_actions" empty="Nic dodatkowego się nie dzieje." />
            <label class="dlg-field">Akcja specjalna
                <Select v-model="draft.additional_action" :options="optionActions" option-label="label" option-value="value" show-clear placeholder="Brak" />
            </label>
            <label class="dlg-field">Przerwa przed ponownym wyborem, w sekundach
                <input type="number" min="1" placeholder="Bez przerwy" :value="draft.cooldown" @input="setCooldown">
            </label>
            <button v-if="(node.data.options?.length ?? 0) > 1" type="button" class="mx-btn red mt-5" @click="editor.removeOption(node.id, option.id)">Usuń odpowiedź</button>
        </template>
        <SaveBar :dirty="dirty" :save="save" :reset="reset" />
    </aside>
</template>
