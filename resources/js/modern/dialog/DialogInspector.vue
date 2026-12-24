<script setup lang="ts">
import { computed } from 'vue';
import DirectInspector from './DirectInspector.vue';
import OptionInspector from './OptionInspector.vue';
import StatementInspector from './StatementInspector.vue';
import TargetInspector from './TargetInspector.vue';
import { useDialogEditor } from './useDialogEditor';

const editor = useDialogEditor();
const node = computed(() => editor.nodesById.value.get(editor.selection.value?.nodeId ?? 0));
const optionId = computed(() => (editor.findOption(node.value?.id ?? 0, editor.selection.value?.optionId) ? editor.selection.value!.optionId! : null));
</script>

<template>
    <OptionInspector v-if="node && optionId" :key="`option-${optionId}`" :node="node" :option-id="optionId" />
    <StatementInspector v-else-if="node?.type === 'special'" :key="node.id" :node="node" />
    <DirectInspector v-else-if="node && ['start', 'randomizer', 'minigame'].includes(node.type)" :key="node.id" :node="node" />
    <TargetInspector v-else-if="node" :key="node.id" :node="node" />
    <aside v-else class="mx-paper dlg-paper">
        <h2>Nic nie wybrano</h2>
        <p>Kliknij kwestię, odpowiedź albo przejście, żeby je zmienić.</p>
        <h3>Jak łączyć kwestie</h3>
        <p class="hint">Przeciągnij kropkę z prawej strony odpowiedzi na inną kwestię. Upuszczona na pustym miejscu tworzy nową kwestię. Kropka przy istniejącym przejściu zmienia jego cel.</p>
        <h3>Kolory</h3>
        <p class="hint">Przerywana żółta linia to przejście pod warunkiem. Czerwona obwódka oznacza problem opisany w lewej kolumnie.</p>
    </aside>
</template>
