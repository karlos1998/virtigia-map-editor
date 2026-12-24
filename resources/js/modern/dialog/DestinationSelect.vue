<script setup lang="ts">
import { computed } from 'vue';
import { nodeTitle, shorten } from './flow';
import { useDialogEditor } from './useDialogEditor';

defineProps<{ placeholder?: string }>();
const model = defineModel<number | null>({ required: true });
const editor = useDialogEditor();
const options = computed(() => editor.nodes.value.filter(node => node.type !== 'start').map(node => ({ id: node.id, label: `#${node.id} ${shorten(nodeTitle(node), 70)}` })));
</script>

<template>
    <Select v-model="model" :options="options" option-label="label" option-value="id" filter :placeholder="placeholder ?? 'Wybierz kwestię'" filter-placeholder="Szukaj po treści lub numerze" aria-label="Dokąd prowadzi" class="dlg-destination" />
</template>
