<script setup lang="ts">
import type { Chip } from './rules';

defineProps<{ chips: Chip[]; label?: string }>();
</script>

<template>
    <div v-if="chips.length" class="mx-chips">
        <span v-if="label" class="dlg-label">{{ label }}</span>
        <span v-for="chip in chips" :key="chip.key" class="mx-chip" :class="chip.tone">
            <img v-if="chip.image" :src="chip.image" alt="">{{ chip.text }}
        </span>
    </div>
</template>
