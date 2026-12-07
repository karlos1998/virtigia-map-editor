<script setup lang="ts">
import { computed } from 'vue';
const props = defineProps<{ value: unknown }>();
const entries = computed(() => (props.value && typeof props.value === 'object' ? Object.entries(props.value) : null));
</script>

<template>
    <div class="min-w-0">
        <dl v-if="entries?.length" class="grid gap-2">
            <div v-for="[key, child] in entries" :key="key" class="min-w-0 border-l-2 border-surface-200 pl-3 dark:border-surface-700">
                <details v-if="child && typeof child === 'object'">
                    <summary class="cursor-pointer text-sm font-medium text-surface-500 dark:text-surface-400">
                        {{ key }} <span class="text-xs">({{ Object.keys(child).length }})</span>
                    </summary>
                    <StructuredValue :value="child" class="pt-2" />
                </details>
                <template v-else>
                    <dt class="text-xs text-surface-500 dark:text-surface-400">{{ key }}</dt>
                    <dd class="m-0 whitespace-pre-wrap break-words text-sm">
                        {{ child === null ? '∅' : child === true ? 'Tak' : child === false ? 'Nie' : child === '' ? '(puste)' : child }}
                    </dd>
                </template>
            </div>
        </dl>
        <span v-else class="whitespace-pre-wrap break-words">{{ entries ? '(puste)' : value === null ? '∅' : value }}</span>
    </div>
</template>
