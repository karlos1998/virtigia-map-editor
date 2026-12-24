<script setup lang="ts">
import { Link, router } from '@inertiajs/vue3';
import { route } from 'ziggy-js';
import { useConfirm } from 'primevue/useconfirm';
import { useDialog } from 'primevue/usedialog';
import { useToast } from 'primevue/usetoast';
import DoorLevelModal from '@/Pages/Map/Modals/DoorLevelModal.vue';
import DoorRequiredItemModal from '@/Pages/Map/Modals/DoorRequiredItemModal.vue';
import type { DoorResource } from '@/Resources/Door.resource';

const props = defineProps<{ door: DoorResource }>();
const emit = defineEmits<{ move: [] }>();
const confirm = useConfirm();
const dialog = useDialog();
const toast = useToast();

const open = (component: object, header: string): void => {
    dialog.open(component, { props: { header, modal: true, style: { width: '500px', maxWidth: '92vw' } }, data: { door: props.door }, onClose: () => router.reload({ only: ['doors'] }) });
};
const remove = (): void => confirm.require({
    group: 'map-editor', header: 'Usuń przejście', icon: 'pi pi-exclamation-triangle', message: `Usunąć przejście do „${props.door.name}”? Przejście powrotne zostanie.`,
    acceptProps: { label: 'Usuń', severity: 'danger' }, rejectProps: { label: 'Anuluj', severity: 'secondary' },
    accept: () => router.delete(route('doors.destroy', { door: props.door.id }), {
        preserveScroll: true,
        preserveState: true,
        onError: errors => toast.add({ severity: 'error', summary: 'Nie usunięto przejścia', detail: errors.message, life: 6000 }),
    }),
});
</script>

<template>
    <aside class="mx-paper dlg-paper">
        <h2>Przejście <small>#{{ door.id }}</small></h2>
        <dl class="kv">
            <dt>Prowadzi do</dt><dd>{{ door.name }}</dd><dt>Pole tutaj</dt><dd>{{ door.x }}, {{ door.y }}</dd><dt>Pole docelowe</dt><dd>{{ door.go_x }}, {{ door.go_y }}</dd><dt>Powrót</dt><dd>{{ door.double_sided ? 'jest' : 'brak' }}</dd>
            <dt>Poziom</dt><dd>{{ door.min_lvl || door.max_lvl ? `${door.min_lvl ?? 1} – ${door.max_lvl ?? 'bez limitu'}` : 'dowolny' }}</dd><dt>Przedmiot</dt><dd>{{ door.required_base_item?.name ?? 'niepotrzebny' }}</dd>
        </dl>
        <div class="mx-actions mt-4">
            <Link :href="route('maps.show', { map: door.go_map_id })" class="mx-btn green">Otwórz mapę docelową</Link><button type="button" class="mx-btn" @click="emit('move')">Przenieś</button>
            <button type="button" class="mx-btn" @click="open(DoorLevelModal, 'Ustaw poziom przejścia')">Ustaw poziom</button><button type="button" class="mx-btn" @click="open(DoorRequiredItemModal, 'Ustaw wymagany przedmiot')">Ustaw przedmiot</button>
        </div>
        <div class="dlg-buttons"><button type="button" class="mx-btn red" @click="remove">Usuń przejście</button></div>
    </aside>
</template>
