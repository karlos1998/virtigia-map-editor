<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { Link, router } from '@inertiajs/vue3';
import { route } from 'ziggy-js';
import { useConfirm } from 'primevue/useconfirm';
import type { NpcWithDetails, NpcWithLocationResource } from '@/Resources/Npc.resource';

type MapNpc = NpcWithLocationResource & NpcWithDetails & { location: { id: number; x: number; y: number } };
type Offset = { x: number; y: number };

const props = defineProps<{ npc: MapNpc }>();
const emit = defineEmits<{ move: []; group: []; offset: [offset: Offset | null] }>();
const confirm = useConfirm();
const shifting = ref(false);
const offset = ref<Offset>({ x: 0, y: 0 });
const saved = computed<Offset>(() => ({ x: props.npc.draw_offset_x ?? 0, y: props.npc.draw_offset_y ?? 0 }));

const close = (): void => {
    shifting.value = false;
    offset.value = { ...saved.value };
    emit('offset', null);
};

watch(() => [props.npc.id, saved.value.x, saved.value.y], close, { immediate: true });

const shift = (axis: 'x' | 'y', value: number): void => {
    offset.value = { ...offset.value, [axis]: Math.max(-256, Math.min(256, Math.trunc(value) || 0)) };
    emit('offset', offset.value);
};

const saveOffset = (): void => router.patch(route('base-npcs.draw-offset.update', props.npc.base_npc_id), { draw_offset_x: offset.value.x, draw_offset_y: offset.value.y }, {
    preserveScroll: true, preserveState: true, onSuccess: close,
});
const leaveGroup = (): void => router.delete(route('npcs.group.detach', { npc: props.npc.id }), { preserveScroll: true, preserveState: true });
const remove = (): void => confirm.require({
    group: 'map-editor', header: 'Usuń NPC z mapy', icon: 'pi pi-exclamation-triangle', message: `Usunąć „${props.npc.name}” z pola ${props.npc.location.x}, ${props.npc.location.y}?`,
    acceptProps: { label: 'Usuń', severity: 'danger' }, rejectProps: { label: 'Anuluj', severity: 'secondary' },
    accept: () => router.delete(route('npcs.locations.destroy', { npc: props.npc.id, npcLocation: props.npc.location.id }), { preserveScroll: true, preserveState: true }),
});
</script>

<template>
    <aside class="mx-paper dlg-paper">
        <h2>{{ npc.name }} <small>#{{ npc.id }}</small></h2>
        <div class="map-portrait">
            <img :src="npc.src" alt="">
            <dl class="kv"><dt>Pole</dt><dd>{{ npc.location.x }}, {{ npc.location.y }}</dd><dt>Poziom</dt><dd>{{ npc.lvl }}</dd><dt>Grupa</dt><dd>{{ npc.group_id ? `#${npc.group_id}` : 'brak' }}</dd><template v-if="!npc.enabled"><dt>Stan</dt><dd>wyłączony</dd></template></dl>
        </div>
        <div class="mx-actions">
            <button type="button" class="mx-btn green" @click="emit('move')">Przenieś</button>
            <button type="button" class="mx-btn" @click="shifting = !shifting">Popraw ustawienie</button>
            <button type="button" class="mx-btn" @click="emit('group')">Dodaj do grupy</button>
            <button v-if="npc.group_id" type="button" class="mx-btn" @click="leaveGroup">Wyklucz z grupy</button>
        </div>
        <div v-if="shifting" class="box">
            <p class="hint">Drobne przesunięcie grafiki w pikselach. Dotyczy każdego NPC z tą samą bazą.</p>
            <label v-for="axis in (['x', 'y'] as const)" :key="axis" class="dlg-inline mt-2">{{ axis === 'x' ? 'W poziomie' : 'W pionie' }}
                <button type="button" class="mx-btn small" :aria-label="axis === 'x' ? 'W lewo' : 'W górę'" @click="shift(axis, offset[axis] - 1)">{{ axis === 'x' ? '←' : '↑' }}</button>
                <input type="number" min="-256" max="256" :value="offset[axis]" @input="shift(axis, Number(($event.target as HTMLInputElement).value))">
                <button type="button" class="mx-btn small" :aria-label="axis === 'x' ? 'W prawo' : 'W dół'" @click="shift(axis, offset[axis] + 1)">{{ axis === 'x' ? '→' : '↓' }}</button>
            </label>
            <div class="mx-actions mt-3"><button type="button" class="mx-btn green" @click="saveOffset">Zapisz</button><button type="button" class="mx-btn" @click="close">Anuluj</button></div>
        </div>
        <h3>Dialog</h3>
        <div v-if="npc.dialog" class="box"><b>{{ npc.dialog.name }}</b><p class="hint">Dialog #{{ npc.dialog.id }}</p><Link :href="route('dialogs.show', { dialog: npc.dialog.id })" class="mx-btn green">Otwórz dialog</Link></div>
        <p v-else class="hint">Ten NPC nie prowadzi rozmowy.</p>
        <h3>Więcej</h3>
        <div class="mx-actions"><Link :href="route('npcs.show', { npc: npc.id })" class="mx-btn">Ustawienia NPC</Link><Link :href="route('base-npcs.show', { baseNpc: npc.base_npc_id })" class="mx-btn">Bazowy NPC</Link></div>
        <div class="dlg-buttons"><button type="button" class="mx-btn red" @click="remove">Usuń z mapy</button></div>
    </aside>
</template>
