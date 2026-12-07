<script setup lang="ts">
import { computed, ref } from 'vue';
import { VueFlow, MarkerType } from '@vue-flow/core';
import '@vue-flow/core/dist/style.css';
import '@vue-flow/core/dist/theme-default.css';
import Button from 'primevue/button';
import Tag from 'primevue/tag';
const props = defineProps<{ before: Record<string, any>; after: Record<string, any>; images: Record<string, string> }>();
const version = ref<'before' | 'after'>('after');
const snapshot = computed(() => (version.value === 'after' ? props.after : props.before));
const dialogs = computed(() => Object.values(snapshot.value.dialogs ?? {}) as any[]);
const quests = computed(() => Object.values(snapshot.value.quests ?? {}) as any[]);
const maps = computed(
    () =>
        [
            ...new Map(
                [...(snapshot.value.map_bundle?.maps ?? []), ...Object.values(snapshot.value.maps ?? {})].map((map: any) => [map.id, map])
            ).values()
        ] as any[]
);
const nodes = (dialog: any) =>
    (dialog.nodes ?? []).map((node: any, index: number) => ({
        id: String(node.id),
        position: node.position && typeof node.position.x === 'number' ? node.position : { x: (index % 3) * 280, y: Math.floor(index / 3) * 180 },
        data: { label: `#${node.id} · ${node.type}\n${String(node.content ?? '').slice(0, 130)}` }
    }));
const edges = (dialog: any) =>
    (dialog.edges ?? []).map((edge: any) => ({
        id: String(edge.id),
        source: String(edge.source_node_id),
        target: String(edge.target_node_id),
        label: edge.source_option_id ? `Odpowiedź #${edge.source_option_id}` : 'Dalej',
        markerEnd: { type: MarkerType.ArrowClosed }
    }));
const safeImage = (map: any) => props.images[map.src] ?? null;
function collisions(map: any): string {
    if (!map.x || !map.y || typeof map.col !== 'string') return '';
    return [...map.col].flatMap((tile, index) => (tile === '1' ? [`M${index % map.x},${Math.floor(index / map.x)}h1v1h-1z`] : [])).join('');
}
</script>

<template>
    <section class="card m-0 min-w-0">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <h2 class="text-xl">Ilustracja zapisanych zmian</h2>
            <div class="flex gap-2">
                <Button label="Przed" :outlined="version !== 'before'" @click="version = 'before'" /><Button
                    label="Po"
                    :outlined="version !== 'after'"
                    @click="version = 'after'"
                />
            </div>
        </div>
        <p class="text-sm text-surface-500 dark:text-surface-400">
            Historyczny stan map, przebieg zadań i połączenia dialogów. Pełne reguły, warunki i wartości znajdziesz w porównaniu poniżej.
        </p>
        <div class="grid gap-6">
            <div
                v-if="!dialogs.length && !quests.length && !maps.length"
                class="rounded-lg bg-surface-100 p-5 text-surface-500 dark:text-surface-400 dark:bg-surface-800"
            >
                Brak map, zadań lub dialogów w tej migawce. Pozostałe obiekty opisuje plan operacji i porównanie pól.
            </div>
            <article v-for="map in maps" :key="map.id" class="rounded-lg border border-surface-200 p-4 dark:border-surface-700">
                <h3 class="text-lg">Mapa #{{ map.id }} · {{ map.name }}</h3>
                <div class="text-sm text-surface-500 dark:text-surface-400">{{ map.x }} × {{ map.y }} pól · czerwone pola: kolizja</div>
                <svg
                    v-if="map.x && map.y"
                    :viewBox="`0 0 ${map.x} ${map.y}`"
                    class="mt-3 max-h-96 w-full rounded bg-surface-100 dark:bg-surface-800"
                    role="img"
                    :aria-label="`Mapa ${map.name}, ${map.x} na ${map.y} pól. Czerwone pola oznaczają kolizje.`"
                >
                    <image v-if="safeImage(map)" :href="safeImage(map)!" :width="map.x" :height="map.y" style="image-rendering: pixelated" />
                    <path :d="collisions(map)" fill="#ef4444" fill-opacity="0.45" />
                </svg>
            </article>
            <article v-for="quest in quests" :key="quest.id">
                <h3 class="text-lg">Zadanie #{{ quest.id }} · {{ quest.name }}</h3>
                <ol class="grid list-none gap-3 p-0 md:grid-cols-2 xl:grid-cols-3">
                    <li v-for="(step, index) in quest.steps" :key="step.id" class="rounded-lg border border-surface-200 p-4 dark:border-surface-700">
                        <div class="text-xs font-semibold text-primary-600 dark:text-primary-300">KROK {{ Number(index) + 1 }} · #{{ step.id }}</div>
                        <h4 class="my-2 text-base">{{ step.name }}</h4>
                        <p class="whitespace-pre-wrap break-words text-sm">{{ step.description }}</p>
                        <Tag v-if="step.auto_progress" :value="`Automatycznie: ${step.auto_progress.type ?? 'warunek'}`" severity="info" />
                        <div v-if="step.auto_advance_to_step_id" class="mt-2 text-sm">→ Krok #{{ step.auto_advance_to_step_id }}</div>
                    </li>
                </ol>
            </article>
            <article v-for="dialog in dialogs" :key="dialog.id">
                <h3 class="text-lg">Dialog #{{ dialog.id }} · {{ dialog.name }}</h3>
                <div class="h-96 overflow-hidden rounded-lg border border-surface-200 bg-surface-100 dark:border-surface-700 dark:bg-surface-800">
                    <VueFlow
                        :id="`${version}-dialog-${dialog.id}`"
                        :key="`${version}-${dialog.id}`"
                        :nodes="nodes(dialog)"
                        :edges="edges(dialog)"
                        :nodes-draggable="false"
                        :nodes-connectable="false"
                        :zoom-on-scroll="false"
                        fit-view-on-init
                        :min-zoom="0.05"
                        :max-zoom="2"
                    />
                </div>
                <details class="mt-3">
                    <summary class="cursor-pointer text-sm text-primary-600 dark:text-primary-300">
                        Treści i odpowiedzi ({{ dialog.nodes?.length ?? 0 }} węzłów)
                    </summary>
                    <div class="mt-3 grid gap-3 md:grid-cols-2">
                        <div v-for="node in dialog.nodes" :key="node.id" class="rounded-lg border border-surface-200 p-3 dark:border-surface-700">
                            <strong class="text-sm">#{{ node.id }} · {{ node.type }}</strong>
                            <p class="whitespace-pre-wrap break-words text-sm">{{ node.content }}</p>
                            <ul>
                                <li v-for="option in node.options" :key="option.id" class="text-sm">#{{ option.id }}: {{ option.label }}</li>
                            </ul>
                        </div>
                    </div>
                </details>
            </article>
        </div>
    </section>
</template>

<style scoped>
:deep(.vue-flow__node-default) {
    white-space: pre-wrap;
    overflow-wrap: anywhere;
    width: 220px;
    font-size: 12px;
    background: var(--p-content-background);
    color: var(--p-text-color);
    border-color: var(--p-content-border-color);
}
</style>
