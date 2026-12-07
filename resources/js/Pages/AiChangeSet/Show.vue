<script setup lang="ts">
import AppLayout from '@/layout/AppLayout.vue';
import StructuredValue from './StructuredValue.vue';
import SnapshotIllustration from './SnapshotIllustration.vue';
import { Link } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import { route } from 'ziggy-js';
import DataTable from 'primevue/datatable';
import Column from 'primevue/column';
import Tag from 'primevue/tag';
import InputText from 'primevue/inputtext';

type Json = Record<string, any>;
const props = defineProps<{
    changeSet: {
        id: string;
        title: string;
        prompt: string | null;
        world: string;
        revision: number;
        status: string;
        user: { name: string } | null;
        operations: Json[];
        validation: Json | null;
        result: Json | null;
        before_snapshot: Json;
        after_snapshot: Json;
        map_images: Record<string, string>;
        created_at: string;
        applied_at: string | null;
        reverted_at: string | null;
    };
}>();
const search = ref('');
const labels: Record<string, string> = {
    create_quest: 'Nowe zadanie',
    patch_quest: 'Zmiana zadania',
    create_dialog: 'Nowy dialog',
    patch_dialog: 'Zmiana dialogu',
    replace_dialog: 'Zastąpienie dialogu',
    assign_dialog_to_npc: 'Przypisanie dialogu',
    place_npc: 'Umieszczenie NPC',
    move_npc_location: 'Przeniesienie NPC',
    remove_npc_location: 'Usunięcie wystąpienia NPC',
    create_base_item: 'Nowy przedmiot',
    clone_base_item: 'Kopia przedmiotu',
    update_base_item: 'Zmiana przedmiotu',
    attach_item_to_shop: 'Dodanie do sklepu',
    attach_item_to_base_npc_loot: 'Dodanie do łupów',
    create_map: 'Nowa mapa',
    copy_map_bundle: 'Kopia pakietu map',
    clone_map: 'Kopia mapy',
    rename_map: 'Zmiana nazwy mapy',
    update_map_image: 'Grafika mapy',
    update_map_collisions: 'Kolizje mapy',
    create_base_npc: 'Nowy wzorzec NPC',
    create_map_transition: 'Nowe przejście',
    update_map_transition: 'Zmiana przejścia',
    delete_map_transition: 'Usunięcie przejścia',
    create_hotel: 'Nowy hotel',
    replace_hotel_rooms: 'Zmiana pokoi hotelu'
};
const statuses: Record<string, string> = { draft: 'Szkic', applied: 'Zastosowany', reverted: 'Cofnięty' };
const date = (value: string | null) => (value ? new Date(value).toLocaleString('pl-PL') : '—');
const groups = computed(() =>
    Object.entries(
        props.changeSet.operations.reduce<Record<string, number>>((acc, op) => {
            acc[op.type] = (acc[op.type] ?? 0) + 1;
            return acc;
        }, {})
    )
);
function flatten(value: unknown, prefix = '', output: Record<string, unknown> = {}) {
    if (value && typeof value === 'object' && Object.keys(value).length) {
        for (const [key, child] of Array.isArray(value) && value.every(item => item && typeof item === 'object' && 'id' in item)
            ? value.map(item => [`#${item.id}`, item])
            : Object.entries(value))
            flatten(child, prefix ? `${prefix}.${key}` : key, output);
    } else output[prefix] = value;
    return output;
}
const differences = computed(() => {
    const before = flatten(props.changeSet.before_snapshot);
    const after = flatten(props.changeSet.after_snapshot);
    return [...new Set([...Object.keys(before), ...Object.keys(after)])]
        .filter(key => key && JSON.stringify(before[key]) !== JSON.stringify(after[key]))
        .map(key => ({ key, before: before[key], after: after[key], kind: !(key in before) ? 'Dodane' : !(key in after) ? 'Usunięte' : 'Zmienione' }))
        .filter(row => `${row.key} ${JSON.stringify(row.before)} ${JSON.stringify(row.after)}`.toLowerCase().includes(search.value.toLowerCase()));
});
const format = (value: unknown) =>
    value === undefined ? '—' : value === null ? '∅' : typeof value === 'object' ? JSON.stringify(value) : String(value);
const entities = computed(() =>
    ['created', 'updated', 'deleted'].flatMap(action =>
        Object.entries(props.changeSet.result?.[action] ?? {}).flatMap(([kind, ids]) =>
            (Array.isArray(ids) ? ids : []).map(id => ({ action, kind, id }))
        )
    )
);
const entityRoute = (kind: string, id: number) => {
    const names: Record<string, string> = {
        maps: 'maps.show',
        quests: 'quests.show',
        dialogs: 'dialogs.show',
        npcs: 'npcs.show',
        base_items: 'base-items.show',
        base_npcs: 'base-npcs.show'
    };
    return names[kind] ? route(names[kind], id) : null;
};
const actionLabels: Record<string, string> = { created: 'Utworzone', updated: 'Zmienione', deleted: 'Usunięte' };
</script>

<template>
    <AppLayout>
        <div class="grid min-w-0 gap-6">
            <div class="card m-0 overflow-hidden border-t-4 border-primary-500">
                <Link :href="route('ai-change-sets.index')" class="text-primary-600 dark:text-primary-300 hover:underline">← Commity AI</Link>
                <div class="mt-4 flex flex-wrap items-start justify-between gap-4">
                    <div class="min-w-0">
                        <div class="text-sm text-surface-500 dark:text-surface-400">
                            {{ changeSet.world }} · rewizja {{ changeSet.revision }} · {{ changeSet.user?.name ?? 'Usunięte konto' }}
                        </div>
                        <h1 class="mt-2 text-3xl font-semibold">{{ changeSet.title }}</h1>
                        <p class="break-all font-mono text-xs text-surface-500 dark:text-surface-400">{{ changeSet.id }}</p>
                    </div>
                    <Tag
                        :value="statuses[changeSet.status]"
                        :severity="changeSet.status === 'applied' ? 'success' : changeSet.status === 'draft' ? 'warn' : 'secondary'"
                    />
                </div>
                <div class="mt-4 flex flex-wrap gap-2">
                    <Tag v-for="[type, count] in groups" :key="type" :value="`${labels[type] ?? type} × ${count}`" severity="secondary" />
                </div>
            </div>
            <div class="grid gap-6 lg:grid-cols-3">
                <section class="card m-0 lg:col-span-2">
                    <h2 class="text-xl">Oryginalne polecenie</h2>
                    <p class="whitespace-pre-wrap break-words leading-relaxed">{{ changeSet.prompt || 'Nie zapisano polecenia.' }}</p>
                </section>
                <section class="card m-0">
                    <h2 class="text-xl">Przebieg commita</h2>
                    <ol class="grid list-none gap-5 p-0">
                        <li
                            v-for="[label, value] in [
                                ['Utworzono', changeSet.created_at],
                                ['Zastosowano', changeSet.applied_at],
                                ['Cofnięto', changeSet.reverted_at]
                            ]"
                            :key="label"
                            class="border-l-2 border-primary-500 pl-4"
                        >
                            <strong class="block">{{ label }}</strong><span class="text-sm text-surface-500 dark:text-surface-400">{{
                                date(value)
                            }}</span>
                        </li>
                    </ol>
                </section>
            </div>
            <section v-if="changeSet.validation" class="card m-0">
                <h2 class="text-xl">Walidacja szkicu</h2>
                <Tag
                    :value="changeSet.validation.valid ? 'Poprawny' : 'Wymaga poprawy'"
                    :severity="changeSet.validation.valid ? 'success' : 'danger'"
                />
                <p
                    v-for="(message, index) in [...(changeSet.validation.errors ?? []), ...(changeSet.validation.warnings ?? [])]"
                    :key="index"
                    class="text-sm"
                >
                    {{ message }}
                </p>
            </section>
            <section v-if="entities.length" class="card m-0">
                <h2 class="text-xl">Obiekty objęte zmianą</h2>
                <div class="flex flex-wrap gap-3">
                    <div v-for="(entity, index) in entities" :key="index" class="rounded-lg border border-surface-200 p-3 dark:border-surface-700">
                        <div class="text-xs text-surface-500 dark:text-surface-400">{{ actionLabels[entity.action] }} · {{ entity.kind }}</div>
                        <Link
                            v-if="entity.action !== 'deleted' && entityRoute(entity.kind, entity.id)"
                            :href="entityRoute(entity.kind, entity.id)!"
                            class="text-primary-600 dark:text-primary-300 hover:underline"
                            >#{{ entity.id }} ↗</Link
                        ><span v-else>#{{ entity.id }}</span>
                    </div>
                </div>
            </section>
            <section class="grid gap-4">
                <h2 class="m-0 text-xl">Plan operacji · {{ changeSet.operations.length }}</h2>
                <article v-for="(operation, index) in changeSet.operations" :key="index" class="card m-0">
                    <div class="flex items-start gap-4">
                        <span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-full bg-primary-500 font-bold text-white">{{
                            index + 1
                        }}</span>
                        <div class="min-w-0 flex-1">
                            <h3 class="m-0 text-lg">
                                {{ labels[operation.type] ?? operation.type }}
                                <span v-if="operation.data?.name" class="font-normal">· {{ operation.data.name }}</span>
                            </h3>
                            <div class="mt-1 break-words text-xs text-surface-500 dark:text-surface-400">
                                {{ operation.type }} <span v-if="operation.key">· klucz: {{ operation.key }}</span>
                            </div>
                            <div class="mt-4">
                                <StructuredValue
                                    :value="Object.fromEntries(Object.entries(operation).filter(([key]) => !['type', 'key'].includes(key)))"
                                />
                            </div>
                        </div>
                    </div>
                </article>
            </section>
            <SnapshotIllustration :before="changeSet.before_snapshot" :after="changeSet.after_snapshot" :images="changeSet.map_images ?? {}" />
            <section class="card m-0 min-w-0">
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <h2 class="text-xl">Dokładne zmiany · przed / po</h2>
                    <InputText v-model="search" placeholder="Filtruj pola i wartości" aria-label="Filtruj porównanie" />
                </div>
                <p class="text-sm text-surface-500 dark:text-surface-400">
                    Zapisane migawki z chwili zastosowania commita. Szkic zawiera plan operacji powyżej; nie ma jeszcze migawek.
                </p>
                <div tabindex="0" role="region" aria-label="Porównanie danych przed i po" class="overflow-auto">
                    <DataTable :value="differences" paginator :rows="25" striped-rows
                        ><Column field="key" header="Pole" /><Column field="kind" header="Zmiana" /><Column header="Przed"
                            ><template #body="{ data }"
                                ><div class="max-w-lg whitespace-pre-wrap break-all text-red-600 dark:text-red-300">
                                    {{ format(data.before) }}
                                </div></template
                            ></Column
                        ><Column header="Po"
                            ><template #body="{ data }"
                                ><div class="max-w-lg whitespace-pre-wrap break-all text-green-700 dark:text-green-300">
                                    {{ format(data.after) }}
                                </div></template
                            ></Column
                        ><template #empty>Brak różnic dla wybranego filtra.</template></DataTable
                    >
                </div>
            </section>
            <details class="card m-0">
                <summary class="cursor-pointer font-medium">Wynik techniczny i pełna walidacja</summary>
                <StructuredValue :value="{ result: changeSet.result, validation: changeSet.validation }" class="mt-4" />
            </details>
        </div>
    </AppLayout>
</template>
