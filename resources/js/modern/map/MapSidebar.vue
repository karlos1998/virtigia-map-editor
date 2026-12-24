<script setup lang="ts">
import { computed, ref } from 'vue';
import type { DoorResource } from '@/Resources/Door.resource';
import type { NpcWithDetails, NpcWithLocationResource } from '@/Resources/Npc.resource';

type MapNpc = NpcWithLocationResource & NpcWithDetails;

const props = defineProps<{ npcs: MapNpc[]; doors: DoorResource[]; items: any[]; selected: string | null }>();
const emit = defineEmits<{ select: [key: string, x: number, y: number] }>();
const tab = ref<'npcs' | 'doors' | 'items'>('npcs');
const query = ref('');
const matches = (name: string): boolean => name.toLocaleLowerCase('pl').includes(query.value.trim().toLocaleLowerCase('pl'));
const byName = <T extends { name: string }>(left: T, right: T): number => left.name.localeCompare(right.name, 'pl');

const groups = computed(() => {
    const found = props.npcs.filter(npc => matches(npc.name)).sort(byName);

    return [{ label: 'Z dialogiem', npcs: found.filter(npc => npc.dialog) }, { label: 'Pozostałe', npcs: found.filter(npc => !npc.dialog) }].filter(group => group.npcs.length);
});
const foundDoors = computed(() => props.doors.filter(door => matches(door.name)).sort(byName));
const foundItems = computed(() => props.items.filter(item => matches(item.item.name)));
</script>

<template>
    <div class="mx-side">
        <div class="mx-tabs" role="tablist">
            <button type="button" role="tab" :aria-selected="tab === 'npcs'" :class="{ on: tab === 'npcs' }" @click="tab = 'npcs'">NPC {{ npcs.length }}</button>
            <button type="button" role="tab" :aria-selected="tab === 'doors'" :class="{ on: tab === 'doors' }" @click="tab = 'doors'">Przejścia {{ doors.length }}</button>
            <button v-if="items.length" type="button" role="tab" :aria-selected="tab === 'items'" :class="{ on: tab === 'items' }" @click="tab = 'items'">Rzeczy {{ items.length }}</button>
        </div>
        <input v-model="query" type="search" placeholder="Szukaj na tej mapie" aria-label="Szukaj na tej mapie">
        <div class="mx-list">
            <template v-if="tab === 'npcs'">
                <template v-for="group in groups" :key="group.label">
                    <h4>{{ group.label }}</h4>
                    <button v-for="npc in group.npcs" :key="`${npc.id}-${npc.location.x}-${npc.location.y}`" type="button" class="mx-li" :class="{ on: selected === `npc-${npc.id}` }" @click="emit('select', `npc-${npc.id}`, npc.location.x, npc.location.y)">
                        <img :src="npc.src" alt="" loading="lazy"><span>{{ npc.name }}<small>{{ npc.location.x }}, {{ npc.location.y }}{{ Number(npc.lvl) ? `, poziom ${npc.lvl}` : '' }}</small></span>
                    </button>
                </template>
                <p v-if="!groups.length" class="mx-fine">Nie ma takiego NPC na tej mapie.</p>
            </template>
            <template v-else-if="tab === 'doors'">
                <button v-for="door in foundDoors" :key="door.id" type="button" class="mx-li" :class="{ on: selected === `door-${door.id}` }" @click="emit('select', `door-${door.id}`, door.x, door.y)"><span>{{ door.name }}<small>{{ door.x }}, {{ door.y }}</small></span></button>
                <p v-if="!foundDoors.length" class="mx-fine">Nie ma takiego przejścia.</p>
            </template>
            <button v-for="item in tab === 'items' ? foundItems : []" :key="item.id" type="button" class="mx-li" @click="emit('select', '', item.x, item.y)"><img :src="item.item.src" alt=""><span>{{ item.item.name }}<small>{{ item.x }}, {{ item.y }}</small></span></button>
        </div>
    </div>
</template>
