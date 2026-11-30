<script setup lang="ts">

import AppLayout from "@/layout/AppLayout.vue";
import {BaseNpcResource} from "@/Resources/BaseNpc.resource";
import {NpcResource, NpcWithDetails} from "@/Resources/Npc.resource";
import {route} from "ziggy-js";
import {router, useForm} from "@inertiajs/vue3";
import ItemHeader from "@/Components/ItemHeader.vue";
import DetailsCardList from "@/Components/DetailsCardList.vue";
import DetailsCardListItem from "@/Components/DetailsCardListItem.vue";
import { Link } from '@inertiajs/vue3';
import NpcAdvanceCard from "./Partials/NpcAdvanceCard.vue";
import InputSwitch from 'primevue/inputswitch';
import {ref, defineProps} from 'vue';
import NpcLocationMapPreview from "@/Components/NpcLocationMapPreview.vue";

const props = defineProps<{
    baseNpc: BaseNpcResource
    availableTags: {label: string, value: string}[]
    npc: NpcWithDetails
}>()

const npcData = ref(props.npc);
const tagsForm = useForm({tags: [...(props.npc.tags ?? [])]});
const saveTags = () => tagsForm.patch(route('npcs.tags.update', props.npc.id), {preserveScroll: true});

const updateEnabled = async (enabled: boolean) => {
    try {
        await router.patch(route('npcs.toggle-enabled', npcData.value.id));
        // Update local state
        npcData.value.enabled = enabled;
    } catch (error) {
        console.error('Failed to update enabled status:', error);
        // Revert on error
        npcData.value.enabled = !enabled;
    }
}

</script>
<template>
    <AppLayout>

        <ItemHeader
            :route-back="route('npcs.index')"
        >
            <template #header>
                <img v-tooltip="baseNpc.src" :src="baseNpc.src"  alt=""/>
                #{{ npcData.id }} - {{ npcData.name }}
            </template>
        </ItemHeader>

        <Message class="mb-8">
            <div>Przeglądasz konkretnego NPC umieszczonego w konkretnym miescu na mapie. Jeśli widzisz kilka miejsc występowania znaczy, że po zabiciu może odrodzić się w jednej z tych lokalizacji, ale to wciąż ten sam NPC którego można spotkać tylko w jednym miejscu na raz.</div>
        </Message>

        <DetailsCardList title="Informacje Podstawowe" >
            <DetailsCardListItem label="Nazwa" :value="npcData.name"/>
<!--            <DetailsCardListItem label="Link do grafiki" :value="'https://s3.letscode.it/virtigia-assets/img/npc/' + baseNpc.src" />-->
            <DetailsCardListItem label="Lvl" :value="npcData.lvl"/>
<!--            <DetailsCardListItem label="Type" :value="npc.type" />-->
            <DetailsCardListItem label="W Grupie" :value="npcData.in_group"/>
            <DetailsCardListItem label="Enabled">
                <template #value>
                    <InputSwitch v-model="npcData.enabled" @update:model-value="updateEnabled"/>
                </template>
            </DetailsCardListItem>
            <DetailsCardListItem label="Bazowy NPC">
                <template #value>
                    <Link :href="route('base-npcs.show', baseNpc.id)">
                        <Button label="Przejdź" size="small" severity="info" />
                    </Link>
                </template>
            </DetailsCardListItem>
        </DetailsCardList>

        <DetailsCardList title="Tagi usług NPC">
            <li>
            <form class="flex flex-col gap-3" :action="route('npcs.tags.update', npcData.id)" method="post" aria-label="Tagi usług NPC" @submit.prevent="saveTags">
                <input type="hidden" name="_method" value="patch" />
                <label for="npc-tags">Dostępne usługi</label>
                <MultiSelect inputId="npc-tags" v-model="tagsForm.tags" name="tags" :options="availableTags" optionLabel="label" optionValue="value" display="chip" placeholder="Bez tagów" :aria-invalid="!!tagsForm.errors.tags" aria-describedby="npc-tags-help npc-tags-errors" />
                <p id="npc-tags-help">Oznaczenia są widoczne nad NPC tylko w kliencie Modern. Dostępność questów jest ustalana automatycznie.</p>
                <p id="npc-tags-errors" role="alert">{{ tagsForm.errors.tags }}</p>
                <Button type="submit" label="Zapisz tagi" :loading="tagsForm.processing" />
                <p role="status">{{ tagsForm.recentlySuccessful ? 'Zapisano tagi NPC.' : '' }}</p>
            </form>
            </li>
        </DetailsCardList>

        <NpcAdvanceCard :npc="npcData" :baseNpc="baseNpc"/>

        <DetailsCardList title="Miejsce/a wystąpienia" >
            <DetailsCardListItem
                v-for="location in npcData.locations"
                :key="location.id"
            >
                <template #label>
                    <span class="font-bold">Resp #{{ location.id }}</span>
                </template>
                <template #value>
                    <NpcLocationMapPreview :location="location" :npc-src="baseNpc.src" />
                </template>
            </DetailsCardListItem>
        </DetailsCardList>
    </AppLayout>
</template>

<style scoped>

</style>
