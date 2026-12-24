<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { route } from 'ziggy-js';
import { administrationGroup, advancedGroup, mainGroups, type MenuGroup } from './menu';

defineProps<{ group: MenuGroup }>();

const menuRoutes = new Set([...mainGroups, advancedGroup, administrationGroup].flatMap(group => group.entries.map(entry => entry.route)));

const isCurrent = (name: string): boolean => {
    const current = route().current();

    return current === name || (!menuRoutes.has(current) && route().current(name.replace(/\.index$/, '.*')));
};
</script>

<template>
    <div>
        <h3>{{ group.label }}</h3>
        <template v-for="entry in group.entries" :key="entry.label">
            <Link v-if="entry.route" :href="route(entry.route)" :class="{ on: isCurrent(entry.route) }">{{ entry.label }}</Link>
            <a v-else :href="entry.url">{{ entry.label }}</a>
        </template>
    </div>
</template>
