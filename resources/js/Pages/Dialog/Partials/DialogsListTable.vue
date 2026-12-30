<script setup lang="ts">

import AdvanceTable from "@advance-table/Components/AdvanceTable.vue";
import AdvanceColumn from "@advance-table/Components/AdvanceColumn.vue";

import { Link, usePage } from '@inertiajs/vue3';
import {route} from "ziggy-js";
import {DialogResource, DialogWithNpcsResource} from "@/Resources/Dialog.resource";
import {ref, computed} from "vue";
import NpcExpansionColumnTemplate from "@/Components/TableColumnTemplates/NpcExpansionColumnTemplate.vue";


type Data = {
    data: DialogWithNpcsResource
}

const expandedRows = ref();
const page = usePage();
const safetySummary=computed(()=>page.props.safetySummary as Record<number,{count:number;complete:boolean;fresh:boolean}>);
const integritySummary = computed(() => page.props.integritySummary as Record<number, {count: number; complete: boolean}>);

const formatDate = (value: string | null): string => {
    if (! value) {
        return 'Brak historii zmian';
    }

    return new Date(value).toLocaleString();
};
</script>
<template>
    <AdvanceTable
        prop-name="dialogs"
        v-model:expandedRows="expandedRows"
    >

        <template #header="{ globalFilterValue, globalFilterUpdated }">

            <div class="flex flex-wrap gap-2 items-center justify-between">
                <div class="font-extrabold">Lista Dialogów</div>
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

        <AdvanceColumn v-if="page.props.questAnalysisEnabled" field="safety" header="Audyt postępu">
            <template #body="{data}:Data"><Link :href="route('quest-safety.index',{dialog_id:data.id})"><Tag v-if="safetySummary?.[data.id]" :severity="safetySummary[data.id].count?'danger':'secondary'" :value="`${safetySummary[data.id].count} zgłoszeń${safetySummary[data.id].complete?'':' · niepełny'}${safetySummary[data.id].fresh?'':' · nieaktualny'}`" /><span v-else>Nieprzeanalizowany</span></Link></template>
        </AdvanceColumn>

        <AdvanceColumn field="id" header="ID" style="width: 5%" sortable />
        <AdvanceColumn field="integrity" header="Analiza wymian">
            <template #body="{ data }: Data">
                <Tag v-if="integritySummary[data.id]" :severity="integritySummary[data.id].count ? 'warn' : 'secondary'" :value="`${integritySummary[data.id].count} ostrzeżeń${integritySummary[data.id].complete ? '' : ' · niepełna'}`" />
                <span v-else>Nieprzeanalizowany</span>
            </template>
        </AdvanceColumn>

        <Column expander style="width: 5rem" />


        <AdvanceColumn field="name" header="Nazwa" sortable>
            <template #body="{ data }: Data">
                {{ data.name }}
            </template>
        </AdvanceColumn>

        <AdvanceColumn field="last_activity_at" header="Ostatnia edycja" sortable>
            <template #body="{ data }: Data">
                <div class="text-sm font-medium">
                    {{ formatDate(data.last_activity_at) }}
                </div>
            </template>
        </AdvanceColumn>

        <AdvanceColumn field="last_editor_id" header="Ostatnio edytował">
            <template #body="{ data }: Data">
                <span v-if="data.last_editor_name">{{ data.last_editor_name }}</span>
                <span v-else class="text-surface-500">Brak danych</span>
            </template>
        </AdvanceColumn>

        <AdvanceColumn field="info" header="Informacje" >
            <template #body="{ data }: Data">
                <Tag v-if="data.npcs_count > 0" :value="`W użyciu przez ${data.npcs_count} npc `" />
                <Tag v-else severity="warn" value="Ten dialog nie jest używany" />
            </template>
        </AdvanceColumn>


        <Column header="Action">
            <template #body="{data}">
                <Link
                    :href="route('dialogs.show', data.id)"
                >
                    <Button
                        class="px-2"
                        icon="pi pi-eye"
                        label="Podgląd"
                    />
                </Link>
            </template>
        </Column>


        <template #expansion="{data}: Data">
            <NpcExpansionColumnTemplate :npcs="data.npcs" />
        </template>
    </AdvanceTable>
</template>

<style scoped>

</style>
