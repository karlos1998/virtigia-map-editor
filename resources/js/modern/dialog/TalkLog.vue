<script setup lang="ts">
import { nextTick, ref, watch } from 'vue';
import RuleChips from './RuleChips.vue';
import { describeActions, describeRules, type Chip } from './rules';
import type { LogEntry, TransitionTry } from './simulator';
import { useDialogEditor } from './useDialogEditor';

const editor = useDialogEditor();
const panel = ref<HTMLElement | null>(null);
const effects = (entry: LogEntry): Chip[] => [...describeRules(entry.takes, editor.references.value), ...describeActions(entry.actions, entry.optionAction, editor.references.value)];
const conditions = (attempt: TransitionTry): Chip[] => describeRules(Object.fromEntries(attempt.checks.map(check => [check.key, check.rule])), editor.references.value);

watch(editor.conversation, async () => {
    await nextTick();
    panel.value?.scrollTo({ top: panel.value.scrollHeight, behavior: 'smooth' });
});
</script>

<template>
    <aside ref="panel" class="mx-paper dlg-paper">
        <h2>Przebieg rozmowy</h2>
        <ol class="dlg-log">
            <li v-for="(entry, index) in editor.conversation.value?.log" :key="index">
                <b>{{ entry.title }}</b>
                <RuleChips :chips="effects(entry)" />
                <div v-for="(attempt, position) in entry.tries.length > 1 || entry.tries[0]?.checks.length ? entry.tries : []" :key="attempt.edge.edge_id" class="dlg-try">
                    {{ position + 1 }}. <RuleChips v-if="attempt.checks.length" :chips="conditions(attempt)" /><template v-else>w przeciwnym razie</template>
                    <strong :class="{ ok: attempt.passed }">{{ attempt.passed ? 'pasuje' : 'nie pasuje' }}</strong>
                </div>
                <p v-if="entry.note" class="hint">{{ entry.note }}</p>
            </li>
            <li v-if="editor.conversation.value?.ending">{{ editor.conversation.value.ending }}</li>
        </ol>
    </aside>
</template>
