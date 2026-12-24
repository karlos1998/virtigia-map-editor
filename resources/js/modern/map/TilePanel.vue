<script setup lang="ts">
import { computed, reactive, watch } from 'vue';
import type { TileCommand, TileLayer, TileState } from './useMapTiles';

const props = defineProps<{ layer: TileLayer; state: TileState; dirty: boolean; saving: boolean }>();
const emit = defineEmits<{ settings: [settings: typeof settings]; command: [command: TileCommand]; save: []; clear: [] }>();

const settings = reactive<{ tool: 'brush' | 'rectangle' | 'preset'; brushSize: number; waterDepth: number; selectedPresetId: string | null }>({ tool: 'brush', brushSize: 1, waterDepth: 1, selectedPresetId: null });
const tools = [{ key: 'brush', label: 'Pędzel' }, { key: 'rectangle', label: 'Prostokąt' }, { key: 'preset', label: 'Wzór' }] as const;
const presets = computed(() => props.state.presets.filter(preset => preset.layer === props.layer));

watch(settings, () => emit('settings', { ...settings }), { immediate: true });
watch(() => props.layer, () => {
    settings.selectedPresetId = null;
});
</script>

<template>
    <aside class="mx-paper dlg-paper">
        <h2>{{ layer === 'cols' ? 'Kolizje' : 'Woda' }}</h2>
        <p class="hint">Lewy przycisk myszy maluje, prawy czyści. Zmiany trafiają do gry dopiero po zapisaniu.</p>
        <div class="dlg-seg"><button v-for="tool in tools" :key="tool.key" type="button" :class="{ on: settings.tool === tool.key }" :aria-pressed="settings.tool === tool.key" @click="settings.tool = tool.key">{{ tool.label }}</button></div>
        <label v-if="settings.tool === 'brush'" class="dlg-field">Rozmiar pędzla: {{ settings.brushSize }}<input v-model.number="settings.brushSize" type="range" min="1" max="12"></label>
        <label v-if="layer === 'water' && settings.tool !== 'preset'" class="dlg-field">Głębokość: {{ settings.waterDepth }}<input v-model.number="settings.waterDepth" type="range" min="1" max="9"></label>
        <template v-if="settings.tool === 'rectangle'">
            <p class="hint mt-3">{{ state.selectionSummary ? `Zaznaczenie: ${state.selectionSummary}` : 'Przeciągnij po mapie, żeby zaznaczyć obszar.' }}</p>
            <div v-if="state.selectionSummary" class="mx-actions">
                <button type="button" class="mx-btn green" @click="emit('command', 'fill-selection')">Wypełnij</button><button type="button" class="mx-btn" @click="emit('command', 'erase-selection')">Wyczyść obszar</button>
                <button type="button" class="mx-btn" @click="emit('command', 'save-preset')">Zapisz jako wzór</button><button type="button" class="mx-btn" @click="emit('command', 'clear-selection')">Odznacz</button>
            </div>
        </template>
        <template v-if="settings.tool === 'preset'">
            <label class="dlg-field">Wzór<select v-model="settings.selectedPresetId"><option :value="null">Wybierz wzór</option><option v-for="preset in presets" :key="preset.id" :value="preset.id">{{ preset.name }} ({{ preset.width }}×{{ preset.height }})</option></select></label>
            <p v-if="!presets.length" class="hint mt-2">Nie masz jeszcze wzorów. Zaznacz obszar prostokątem i zapisz go jako wzór.</p>
            <button v-else type="button" class="mx-btn mt-3" :disabled="!settings.selectedPresetId" @click="emit('command', 'apply-preset')">Nałóż wzór</button>
        </template>
        <div class="mx-actions mt-5">
            <button type="button" class="mx-btn" :disabled="!state.canUndo" @click="emit('command', 'undo')">Cofnij</button><button type="button" class="mx-btn" :disabled="!state.canRedo" @click="emit('command', 'redo')">Ponów</button>
        </div>
        <div class="dlg-buttons"><button type="button" class="mx-btn red" @click="emit('clear')">Wyczyść całą mapę</button></div>
        <div v-if="dirty" class="dlg-save"><span>Niezapisane zmiany</span><button type="button" class="mx-btn green" :disabled="saving" @click="emit('save')">{{ saving ? 'Zapisuję…' : 'Zapisz' }}</button></div>
    </aside>
</template>
