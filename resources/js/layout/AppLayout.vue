<script setup lang="ts">
import { inject } from 'vue';
import { editorLayoutKey } from '@/layout/editorLayout';

defineOptions({ inheritAttrs: false });
defineProps<{ focus?: boolean }>();

const layout = inject(editorLayoutKey);
</script>

<template>
    <component :is="layout" :focus="focus">
        <slot />
    </component>
</template>
