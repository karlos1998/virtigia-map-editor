<script setup lang="ts">
import AdvanceTable from "@advance-table/Components/AdvanceTable.vue";
import AdvanceColumn from "@advance-table/Components/AdvanceColumn.vue";

import { Link, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import { route } from "ziggy-js";
import { QuestResource } from "@/Resources/Quest.resource";

type Data = {
    data: QuestResource
}
const page = usePage();
const safetySummary=computed(()=>page.props.safetySummary as Record<number,{count:number;complete:boolean;fresh:boolean}>);
const integritySummary = computed(() => page.props.integritySummary as Record<number, {count: number; complete: boolean}>);
</script>

<template>
    <AdvanceTable
        prop-name="quests"
    >
        <template #header="{ globalFilterValue, globalFilterUpdated }">
            <div class="flex flex-wrap gap-2 items-center justify-between">
                <div class="font-extrabold">Lista Questów</div>
                <IconField>
                    <InputIcon>
                        <i class="pi pi-search" />
                    </InputIcon>
                    <InputText
                        :value="globalFilterValue"
                        @update:model-value="globalFilterUpdated"
                        placeholder="Szukaj po nazwie"
                    />
                </IconField>
            </div>
        </template>

        <AdvanceColumn field="id" header="ID" style="width: 5%" />
        <AdvanceColumn v-if="page.props.questAnalysisEnabled" field="safety" header="Audyt postępu">
            <template #body="{data}:Data"><Link :href="route('quest-safety.index',{quest_id:data.id})"><Tag v-if="safetySummary?.[data.id]" :severity="safetySummary[data.id].count?'danger':'secondary'" :value="`${safetySummary[data.id].count} zgłoszeń${safetySummary[data.id].complete?'':' · niepełny'}${safetySummary[data.id].fresh?'':' · nieaktualny'}`" /><span v-else>Nieprzeanalizowany</span></Link></template>
        </AdvanceColumn>
        <AdvanceColumn field="integrity" header="Analiza wymian">
            <template #body="{ data }: Data">
                <Tag v-if="integritySummary[data.id]" :severity="integritySummary[data.id].count ? 'warn' : 'secondary'" :value="`${integritySummary[data.id].count} ostrzeżeń${integritySummary[data.id].complete ? '' : ' · niepełna'}`" />
                <span v-else>Nieprzeanalizowany</span>
            </template>
        </AdvanceColumn>

        <AdvanceColumn field="name" header="Nazwa">
            <template #body="{ data }: Data">
                {{ data.name }}
            </template>
        </AdvanceColumn>

        <AdvanceColumn field="is_daily" header="Dzienny" style="width: 10%">
            <template #body="{ data }: Data">
                <span v-if="data.is_daily">Tak</span>
                <span v-else>Nie</span>
            </template>
        </AdvanceColumn>

        <AdvanceColumn field="created_at" header="Data utworzenia">
            <template #body="{ data }: Data">
                {{ new Date(data.created_at).toLocaleString() }}
            </template>
        </AdvanceColumn>

        <Column header="Akcje">
            <template #body="{data}">
                <Link
                    :href="route('quests.show', data.id)"
                >
                    <Button
                        class="px-2"
                        icon="pi pi-eye"
                        label="Podgląd"
                    />
                </Link>
            </template>
        </Column>
    </AdvanceTable>
</template>

<style scoped>
</style>
