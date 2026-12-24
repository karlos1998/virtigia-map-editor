<script setup lang="ts">
import { computed } from 'vue';
import { useDialog } from 'primevue/usedialog';
import TeleportationSelectModal from '@/Components/TeleportationSelectModal.vue';
import EditHotelNodeDialog from '@/Pages/Dialog/Modals/EditHotelNodeDialog.vue';
import EditShopNodeDialog from '@/Pages/Dialog/Modals/EditShopNodeDialog.vue';
import NodeButtons from './NodeButtons.vue';
import ProblemNotes from './ProblemNotes.vue';
import RouteSummary from './RouteSummary.vue';
import { exitsOf, type DialogNode } from './flow';
import { clone, useDialogEditor } from './useDialogEditor';

const props = defineProps<{ node: DialogNode }>();
const editor = useDialogEditor();
const dialog = useDialog();
const problems = computed(() => editor.problems.value.filter(problem => problem.nodeId === props.node.id));
const titles: Record<string, string> = { shop: 'Sklep', hotel: 'Hotel', teleportation: 'Teleport', profession: 'Wybór według profesji' };
const target = computed(() => props.node.data.action_data?.teleportation);
const chosen = computed(() => Boolean(props.node.data.shop || props.node.data.hotel || target.value?.mapId));

const choose = (): void => {
    const windows = { shop: EditShopNodeDialog, hotel: EditHotelNodeDialog, teleportation: TeleportationSelectModal } as Record<string, object>;
    dialog.open(windows[props.node.type], {
        props: { header: `Wybierz: ${titles[props.node.type].toLowerCase()}`, modal: true, style: { maxWidth: '92vw' } },
        data: { teleportation: target.value ? clone(target.value) : undefined },
        onClose: (result) => {
            const data = result?.data;

            if (data?.shop) {
                void editor.saveNodeTarget(props.node.id, 'shop', { shop_id: data.shop.id });
            } else if (data?.hotel) {
                void editor.saveNodeTarget(props.node.id, 'hotel', { hotel_id: data.hotel.id });
            } else if (data?.teleportation) {
                void editor.saveNodeTarget(props.node.id, 'action', { teleportation: data.teleportation });
            }
        },
    });
};
</script>

<template>
    <aside class="mx-paper dlg-paper">
        <h2>{{ titles[node.type] ?? node.type }} <small>#{{ node.id }}</small></h2>
        <ProblemNotes :problems="problems" />
        <template v-if="node.type === 'profession'">
            <p class="hint">Gra sama wybiera drogę według profesji postaci.</p>
            <button v-for="exit in exitsOf(node)" :key="exit.option!.id" type="button" class="dlg-entry" @click="editor.select({ nodeId: node.id, optionId: exit.option!.id })">
                {{ editor.professionLabels[exit.option!.label] ?? exit.option!.label }}<small>{{ exit.edges.length ? 'prowadzi dalej' : 'kończy rozmowę' }}</small>
            </button>
        </template>
        <template v-else>
            <dl v-if="chosen" class="kv">
                <template v-if="node.data.shop"><dt>Sklep</dt><dd><a :href="route('shops.show', { shop: node.data.shop.id })" target="_blank">{{ node.data.shop.name }}</a></dd><dt>Przedmioty</dt><dd>{{ node.data.shop.items_count }}</dd></template>
                <template v-if="node.data.hotel"><dt>Hotel</dt><dd>{{ node.data.hotel.name }}</dd><dt>Pokoje</dt><dd>{{ node.data.hotel.rooms_count }}</dd></template>
                <template v-if="target?.mapId">
                    <dt>Mapa</dt><dd><a :href="route('maps.show', { map: target.mapId })" target="_blank">{{ target.mapName ?? `#${target.mapId}` }}</a></dd><dt>Pole</dt><dd>{{ target.x }}, {{ target.y }}</dd>
                    <dt>Osobna mapa</dt><dd>{{ target.createInstance ? 'tak' : 'nie' }}</dd>
                </template>
            </dl>
            <button type="button" class="mx-btn green mt-3" @click="choose">{{ chosen ? 'Zmień' : 'Wybierz' }}</button>
        </template>
        <h3>Jak gracz tu dojdzie</h3>
        <RouteSummary :node="node" />
        <NodeButtons :node="node" />
    </aside>
</template>
