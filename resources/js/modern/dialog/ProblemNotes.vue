<script setup lang="ts">
import type { Problem } from './flow';
import { fixLabels } from './fixLabels';
import { useDialogEditor } from './useDialogEditor';

defineProps<{ problems: Problem[] }>();
const editor = useDialogEditor();
</script>

<template>
    <div v-for="problem in problems" :key="problem.id" class="warn">
        <b>{{ problem.title }}.</b> {{ problem.text }}
        <button v-if="problem.fix" type="button" class="mx-btn small mt-2" @click="editor.fixProblem(problem)">{{ fixLabels[problem.fix] }}</button>
    </div>
</template>
