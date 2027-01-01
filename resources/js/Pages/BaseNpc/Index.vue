<script setup lang="ts">

import AppLayout from "@/layout/AppLayout.vue";
import AdvanceTable from "@advance-table/Components/AdvanceTable.vue";
import AdvanceColumn from "@advance-table/Components/AdvanceColumn.vue";
import {BaseNpcResource} from "@/Resources/BaseNpc.resource";
import { Link } from '@inertiajs/vue3';
import {route} from "ziggy-js";
import NpcAdvancedFilters, {type NpcFilters} from '@/Components/NpcAdvancedFilters.vue';

defineProps<{
    filters: NpcFilters;
    selectedMap: { id: number; name: string } | null;
    selectedDialog: { id: number; name: string } | null;
    selectedBaseNpc: { id: number; name: string } | null;
}>();

type Data = {
    data: BaseNpcResource
}
</script>

<template>
    <AppLayout>

        <div class="card">
            <div class="flex gap-2">
                <Link :href="route('base-npcs.create')">
                    <Button label="Dodaj bazowego NPC (prosty)" icon="pi pi-plus" />
                </Link>
                <Link :href="route('base-npcs.create-advanced')">
                    <Button label="Dodaj bazowego NPC (zaawansowany)" icon="pi pi-plus" severity="secondary" />
                </Link>
            </div>
        </div>

        <div class="card">

            <NpcAdvancedFilters :filters="filters" :selected-map="selectedMap" :selected-dialog="selectedDialog" :selected-base-npc="selectedBaseNpc" base-list />
            <AdvanceTable
                prop-name="baseNpcs"
            >

                <template #header="{ globalFilterValue, globalFilterUpdated }">

                    <div class="flex flex-wrap gap-2 items-center justify-between">
                        <h4 class="m-0">Lista Bazowych Npc</h4>
                        <IconField>
                            <InputIcon>
                                <i class="pi pi-search" />
                            </InputIcon>
                            <InputText
                                :value="globalFilterValue"
                                @update:model-value="globalFilterUpdated"
                                placeholder="Szukaj"
                            />
                        </IconField>
                    </div>
                </template>

                <AdvanceColumn field="id" header="ID" style="width: 5%" />

                <Column header="Action" style="width: var(--mx-preview-width, 20%)">
                    <template #body="{data}">
                        <div style="white-space: nowrap">
                            <span class="p-buttonset">
                                <Link
                                    :href="route('base-npcs.show', {baseNpc: data.id})"
                                >
                                    <Button
                                        class="px-2"
                                        icon="pi pi-eye"
                                        label="Podgląd"
                                    />
                                </Link>


                                <!-- @click="navigateToApiKeysShow(slotProps.data.id)" -->
                                <!--                                        <Button class="px-5" label="Edytuj" icon="pi pi-pencil"/>-->
                                <!--                                        <Button class="px-2" severity="danger" icon="pi pi-trash"/>-->
                            </span>
                        </div>
                    </template>
                </Column>

                <Column header="Grafika" style="width: 25%">
                    <template #body="{ data }: Data">

                        <img
                            v-tip.npc="data"
                            :src="data.src"
                        />
                    </template>
                </Column>

                <AdvanceColumn field="name" header="Name" style="width: 25%">
                    <template #body="{ data }: Data">
                        {{ data.name }}
                    </template>
                </AdvanceColumn>

                <AdvanceColumn field="lvl" header="Lvl">
                    <template #body="{ data }: Data">
                        <Badge style="background: #31c1d0" class="w-full">
                            {{ data.lvl }}
                        </Badge>
                    </template>
                </AdvanceColumn>

                <AdvanceColumn field="rank" header="Rank">
                    <template #body="{ data }: Data">
                        <Badge style="background: #4caf50" class="w-full">
                            {{ data.rank }}
                        </Badge>
                    </template>
                </AdvanceColumn>

                <AdvanceColumn field="category" header="Category">
                    <template #body="{ data }: Data">
                        <Badge style="background: #ff9800" class="w-full">
                            {{ data.category }}
                        </Badge>
                    </template>
                </AdvanceColumn>

                <AdvanceColumn field="profession" header="Profession">
                    <template #body="{ data }: Data">
                        <Badge style="background: #9c27b0" class="w-full">
                            {{ data.profession_name }}
                        </Badge>
                    </template>
                </AdvanceColumn>

                <AdvanceColumn field="type" header="Type">
                    <template #body="{ data }: Data">
                        <Badge style="background: #607d8b" class="w-full">
                            {{ data.type }}
                        </Badge>
                    </template>
                </AdvanceColumn>

                <AdvanceColumn field="location_count" header="Ilość Wystąpień">
                    <template #body="{ data }: Data">
                        <Badge style="background: #31c1d0" class="w-full">
                            {{ data.location_count }}
                        </Badge>
                    </template>
                </AdvanceColumn>

                <AdvanceColumn field="loot_counts.total" header="Looty">
                    <template #body="{ data }: Data">
                        <div class="flex flex-column gap-1">
                            <Badge style="background: #607d8b" class="w-full">
                                Razem: {{ data.loot_counts.total }}
                            </Badge>
                            <div class="flex gap-1 justify-content-between">
                                <Badge v-if="data.loot_counts.legendary > 0" style="background: #ff9800" class="flex-1">
                                    L: {{ data.loot_counts.legendary }}
                                </Badge>
                                <Badge v-if="data.loot_counts.heroic > 0" style="background: #2196f3" class="flex-1">
                                    H: {{ data.loot_counts.heroic }}
                                </Badge>
                                <Badge v-if="data.loot_counts.unique > 0" style="background: #4caf50" class="flex-1">
                                    U: {{ data.loot_counts.unique }}
                                </Badge>
                                <Badge v-if="data.loot_counts.common > 0" style="background: #9e9e9e" class="flex-1">
                                    C: {{ data.loot_counts.common }}
                                </Badge>
                            </div>
                        </div>
                    </template>
                </AdvanceColumn>

                <AdvanceColumn field="is_aggressive" header="Agresywny">
                    <template #body="{ data }: Data">
                        <Badge :style="{ background: data.is_aggressive ? '#f44336' : '#4caf50' }" class="w-full">
                            {{ data.is_aggressive ? 'Tak' : 'Nie' }}
                        </Badge>
                    </template>
                </AdvanceColumn>
                <AdvanceColumn field="src" header="Nazwa grafiki">
                    <template #body="{ data }: Data">
                        <span class="text-sm text-surface-500 dark:text-surface-400 break-all" :title="data.src">
                            {{ data.src?.split('/').pop() || '—' }}
                        </span>
                    </template>
                </AdvanceColumn>
            </AdvanceTable>
        </div>
    </AppLayout>

</template>

<style scoped>
</style>
