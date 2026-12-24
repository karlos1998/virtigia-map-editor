<script setup lang="ts">
import type { DialogNode } from './flow';
import { useDialogEditor } from './useDialogEditor';

defineProps<{ node: DialogNode }>();
const editor = useDialogEditor();
</script>

<template>
    <div class="dlg-buttons">
        <button type="button" class="mx-btn" @click="editor.guard(() => void editor.copyNode(node.id))">Kopiuj</button>
        <button type="button" class="mx-btn red" @click="editor.removeNode(node.id)">Usuń</button>
    </div>
</template>
