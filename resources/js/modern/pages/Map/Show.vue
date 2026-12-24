<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, reactive, ref, toRef, watch } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import { route } from 'ziggy-js';
import AppLayout from '@/layout/AppLayout.vue';
import MapContainer from '@/Pages/Map/Components/MapContainer.vue';
import MapInformation from '@/Pages/Map/Components/MapInformation.vue';
import MapWeatherSettings from '@/Pages/Map/Components/MapWeatherSettings.vue';
import RemoveMap from '@/Pages/Map/Partials/RemoveMap.vue';
import type { DoorResource } from '@/Resources/Door.resource';
import type { MapResource } from '@/Resources/Map.resource';
import type { NpcWithDetails, NpcWithLocationResource } from '@/Resources/Npc.resource';
import DoorPanel from '@/modern/map/DoorPanel.vue';
import MapSidebar from '@/modern/map/MapSidebar.vue';
import NpcPanel from '@/modern/map/NpcPanel.vue';
import TilePanel from '@/modern/map/TilePanel.vue';
import { useMapTiles, type TileLayer } from '@/modern/map/useMapTiles';

type MapNpc = NpcWithLocationResource & NpcWithDetails & { location: { id: number; x: number; y: number } };
type Tool = 'select' | 'add' | TileLayer;
type View = 'map' | 'settings' | 'links';

const props = defineProps<{
    map: MapResource;
    modernBattlegroundOptions: { file: string; src: string }[];
    npcs: MapNpc[];
    doors: DoorResource[];
    pvpTypeList: { value: number; label: string }[];
    parentMapOptions: { id: number; label: string }[];
    mapGroupList: { value: string; label: string }[];
    respawnPoints: any[];
    doorsLeadingToMap: DoorResource[];
    dialogNodesTeleportingToMap: any[];
    itemsTeleportingToMap: any[];
    renewableItems: any[];
}>();

const container = ref<any>(null);
const stage = ref<HTMLElement | null>(null);
const view = ref<View>('map');
const tool = ref<Tool>('select');
const scale = ref(1);
const position = ref({ x: 0, y: 0 });
const selected = ref<string | null>(null);
const pendingAction = ref<string | null>(null);
const offsets = ref<Record<number, { x: number; y: number }>>({});
const layers = reactive({ npcs: true, doors: true, names: true, cols: false, water: false, grid: false, natural: true });
let layerBeforeEditing = false;
const tiles = useMapTiles(toRef(props, 'map'));

const layerLabels = { npcs: 'NPC', doors: 'Przejścia', names: 'Nazwy', cols: 'Kolizje', water: 'Woda', grid: 'Siatka', natural: 'Pełny rozmiar NPC' } as const;
const tools: { key: Tool; label: string; icon: string }[] = [
    { key: 'select', label: 'Wybierz', icon: 'pi pi-arrow-up-left' }, { key: 'add', label: 'Dodaj NPC lub przejście', icon: 'pi pi-plus' }, { key: 'cols', label: 'Kolizje', icon: 'pi pi-ban' }, { key: 'water', label: 'Woda', icon: 'pi pi-cloud' },
];
const views: { key: View; label: string }[] = [{ key: 'map', label: 'Mapa' }, { key: 'settings', label: 'Ustawienia i pogoda' }, { key: 'links', label: 'Co tu prowadzi' }];

const npc = computed(() => props.npcs.find(item => `npc-${item.id}` === selected.value));
const door = computed(() => props.doors.find(item => `door-${item.id}` === selected.value));
const tileLayer = computed<TileLayer | null>(() => (tool.value === 'cols' || tool.value === 'water' ? tool.value : null));
const named = computed(() => props.npcs.filter(item => item.dialog || item === npc.value));
/** Szerokie wejście to kilka przejść obok siebie, więc podpisujemy tylko pierwsze z nich. */
const namedDoors = computed(() => props.doors.filter(item => item === door.value || !props.doors.some(other => other.go_map_id === item.go_map_id
    && ((other.y === item.y && other.x === item.x - 1) || (other.x === item.x && other.y === item.y - 1)))));
const pvp = computed(() => props.pvpTypeList.find(type => type.value === props.map.pvp)?.label ?? 'nieznane');
const linkCount = computed(() => props.doorsLeadingToMap.length + props.dialogNodesTeleportingToMap.length + props.itemsTeleportingToMap.length);

const tileStyle = (x: number, y: number): Record<string, string> => ({ left: `${x * 32 * scale.value}px`, top: `${y * 32 * scale.value}px`, width: `${32 * scale.value}px`, height: `${32 * scale.value}px` });

const cancelPending = (): void => {
    pendingAction.value = null;
    container.value?.setMoveNpcLocationData(null);
};

const setTool = (next: Tool): void => tiles.guard(() => {
    cancelPending();
    tool.value = next;
    container.value?.setEditColsOn(next === 'cols');
    container.value?.setEditWaterOn(next === 'water');
});

const setView = (next: View): void => tiles.guard(() => {
    if (next !== 'map') {
        cancelPending();
        tool.value = 'select';
        container.value?.setEditColsOn(false);
        container.value?.setEditWaterOn(false);
    }

    view.value = next;
});

const scrollTo = (x: number, y: number, behavior: ScrollBehavior = 'smooth'): void => {
    const element = stage.value;
    const board = element?.querySelector<HTMLElement>('.map-container');

    if (element && board) {
        element.scrollTo({ left: board.offsetLeft + (x + 0.5) * 32 * scale.value - element.clientWidth / 2, top: board.offsetTop + (y + 0.5) * 32 * scale.value - element.clientHeight / 2, behavior });
    }
};

const select = (key: string, x: number, y: number): void => tiles.guard(() => {
    if (tool.value !== 'select') {
        setTool('select');
    }

    selected.value = key || null;
    scrollTo(x, y);
});

const setScale = async (next: number): Promise<void> => {
    const element = stage.value!;
    const board = element.querySelector<HTMLElement>('.map-container')!;
    const center = { x: (element.scrollLeft + element.clientWidth / 2 - board.offsetLeft) / (32 * scale.value) - 0.5, y: (element.scrollTop + element.clientHeight / 2 - board.offsetTop) / (32 * scale.value) - 0.5 };
    scale.value = Math.max(0.1, Math.min(2, Math.round(next * 100) / 100));
    await nextTick();
    scrollTo(center.x, center.y, 'instant');
};

const fit = (): void => void setScale(Math.min((stage.value!.clientWidth - 40) / (props.map.x * 32), (stage.value!.clientHeight - 40) / (props.map.y * 32)));

const onWheel = (event: WheelEvent): void => {
    if (event.ctrlKey || event.metaKey) {
        event.preventDefault();
        void setScale(scale.value * (event.deltaY < 0 ? 1.12 : 0.89));
    }
};

/** Wspólny MapContainer przesuwa mapę transformacją, a tutaj mapa zwyczajnie się przewija. */
let pan: { x: number; y: number; left: number; top: number; moved: boolean } | null = null;

const onPointerDown = (event: MouseEvent): void => {
    const free = tool.value === 'select' && !pendingAction.value;

    if (!tileLayer.value && (event.button === 1 || event.button === 2 || (event.button === 0 && free))) {
        pan = { x: event.clientX, y: event.clientY, left: stage.value!.scrollLeft, top: stage.value!.scrollTop, moved: false };
        event.preventDefault();

        if (event.button !== 0) {
            event.stopPropagation();
        }
    }
};

const onPointerMove = (event: MouseEvent): void => {
    if (pan && (pan.moved || Math.abs(event.clientX - pan.x) + Math.abs(event.clientY - pan.y) > 5)) {
        pan.moved = true;
        stage.value!.scrollLeft = pan.left - (event.clientX - pan.x);
        stage.value!.scrollTop = pan.top - (event.clientY - pan.y);
    }
};

let justPanned = false;
const onPointerUp = (): void => {
    justPanned = pan?.moved ?? false;
    pan = null;
};

const onClick = (event: MouseEvent): void => {
    const onBoard = (event.target as HTMLElement).classList.contains('map-container');

    if (justPanned) {
        justPanned = false;
        event.stopPropagation();
    } else if (tool.value === 'select' && !pendingAction.value && onBoard) {
        event.stopPropagation();
        selected.value = null;
    } else if (pendingAction.value) {
        pendingAction.value = null;
    }
};

const moveNpc = (): void => {
    container.value.setMoveNpcLocationData(npc.value);
    pendingAction.value = `Kliknij pole, na które ma trafić „${npc.value!.name}”.`;
};
const moveDoor = (): void => {
    container.value.setMoveDoorLocationData(door.value);
    pendingAction.value = 'Kliknij nowe pole dla przejścia.';
};
const groupNpc = (): void => {
    container.value.setAddToGroupMode(npc.value);
    pendingAction.value = 'Kliknij podświetlonego NPC, żeby połączyć ich w grupę.';
};
const previewOffset = (offset: { x: number; y: number } | null): void => {
    offsets.value = offset && npc.value ? { [npc.value.base_npc_id]: offset } : {};
};
const copyMap = (): void => tiles.guard(() => router.post(route('maps.copy', { map: props.map.id })));

const onKeydown = (event: KeyboardEvent): void => {
    if (event.key === 'Escape' && pendingAction.value) {
        cancelPending();
    }

    if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 's' && tiles.dirty.value) {
        event.preventDefault();
        tiles.save();
    }
};
const warnBeforeUnload = (event: BeforeUnloadEvent): void => {
    if (tiles.dirty.value) {
        event.preventDefault();
    }
};
const removeNavigationGuard = router.on('before', event => event.detail.visit.method !== 'get' || event.detail.visit.only.length > 0 || !tiles.dirty.value || window.confirm('Zmiany na mapie nie są zapisane. Wyjść bez zapisywania?'));

watch(tileLayer, (layer, previous) => {
    if (previous) {
        layers[previous] = layerBeforeEditing;
    }

    if (layer) {
        layerBeforeEditing = layers[layer];
        layers[layer] = true;
    }
});

onMounted(() => {
    window.addEventListener('keydown', onKeydown);
    window.addEventListener('mousemove', onPointerMove);
    window.addEventListener('mouseup', onPointerUp);
    window.addEventListener('beforeunload', warnBeforeUnload);
    scrollTo(props.map.x / 2, props.map.y / 2, 'instant');
});
onBeforeUnmount(() => {
    window.removeEventListener('keydown', onKeydown);
    window.removeEventListener('mousemove', onPointerMove);
    window.removeEventListener('mouseup', onPointerUp);
    window.removeEventListener('beforeunload', warnBeforeUnload);
    removeNavigationGuard();
});
</script>

<template>
    <AppLayout focus>
        <Head :title="map.name" />
        <ConfirmDialog group="map-editor" />
        <ConfirmDialog />
        <div class="mx-editor">
            <header class="mx-doc">
                <Link :href="route('maps.index')" class="mx-btn icon" aria-label="Lista map" title="Lista map"><i class="pi pi-arrow-left" /></Link>
                <div class="mx-who"><div><h1>{{ map.name }}</h1><small>Mapa #{{ map.id }}, {{ map.x }} × {{ map.y }} pól</small></div></div>
                <nav class="mx-modes" aria-label="Widok mapy"><button v-for="item in views" :key="item.key" type="button" :class="{ on: view === item.key }" :aria-pressed="view === item.key" @click="setView(item.key)">{{ item.label }}{{ item.key === 'links' ? ` (${linkCount})` : '' }}</button></nav>
                <button type="button" class="mx-btn" @click="copyMap">Kopiuj mapę</button>
            </header>

            <div v-show="view === 'map'" class="map-layout">
                <MapSidebar :npcs="npcs" :doors="doors" :items="renewableItems" :selected="selected" @select="select" />
                <div class="map-frame">
                    <div
                        ref="stage" class="map-stage" :class="[`tool-${tool}`, { pending: pendingAction, 'no-npcs': !layers.npcs, 'no-doors': !layers.doors, 'no-cols': !layers.cols, 'no-water': !layers.water }]"
                        @mousedown.capture="onPointerDown" @click.capture="onClick" @wheel="onWheel" @contextmenu.prevent
                    >
                        <MapContainer
                            ref="container" :map="map" :npcs="npcs" :doors="doors" :renewable-items="renewableItems" :scale="scale" :natural-npc-size="layers.natural" :npc-draw-offset-overrides="offsets"
                            @show-npc-confirm-dialog="(_event, item) => { selected = `npc-${item.id}`; }" @show-door-confirm-dialog="(_event, item) => { selected = `door-${item.id}`; }"
                            @tracker-position-changed="position = $event" @tile-editor-state-changed="tiles.state.value = $event"
                        >
                            <div v-if="layers.grid" class="map-grid" :style="{ backgroundSize: `${32 * scale}px ${32 * scale}px` }" />
                            <template v-if="layers.names && scale >= 0.5">
                                <span v-for="item in layers.doors ? namedDoors : []" :key="`door-${item.id}`" class="map-label door-label" :class="{ on: item === door }" :style="{ left: `${(item.x + 0.5) * 32 * scale}px`, top: `${(item.y + 1) * 32 * scale + 2}px` }">{{ item.name }}</span>
                                <span v-for="item in layers.npcs ? named : []" :key="`npc-${item.id}`" class="map-label" :class="{ on: item === npc }" :style="{ left: `${(item.location.x + 0.5) * 32 * scale}px`, top: `${(item.location.y + 1) * 32 * scale + 2}px` }">{{ item.name }}</span>
                            </template>
                            <i v-if="npc" class="map-marker" :style="tileStyle(npc.location.x, npc.location.y)" /><i v-if="door" class="map-marker" :style="tileStyle(door.x, door.y)" />
                        </MapContainer>
                    </div>
                    <div class="map-tools"><button v-for="item in tools" :key="item.key" type="button" :class="{ on: tool === item.key }" :aria-pressed="tool === item.key" :title="item.label" :aria-label="item.label" @click="setTool(item.key)"><i :class="item.icon" />{{ item.label }}</button></div>
                    <div v-if="pendingAction" class="dlg-flag">{{ pendingAction }}<button type="button" class="mx-btn small" @click="cancelPending">Anuluj</button></div>
                    <div class="map-layers"><label v-for="(label, key) in layerLabels" :key="key"><input v-model="layers[key]" type="checkbox">{{ label }}</label></div>
                    <div class="dlg-zoom"><span v-if="position.x >= 0" class="map-position">{{ position.x }}, {{ position.y }}</span><button type="button" class="mx-btn icon" aria-label="Oddal" @click="setScale(scale - 0.15)">−</button><button type="button" class="mx-btn icon" aria-label="Przybliż" @click="setScale(scale + 0.15)">+</button><button type="button" class="mx-btn" @click="fit">Całość</button></div>
                </div>
                <TilePanel v-if="tileLayer" :layer="tileLayer" :state="tiles.state.value" :dirty="tiles.dirty.value === tileLayer" :saving="tiles.saving.value" @settings="container?.setTileEditorSettings($event)" @command="container?.runTileEditorCommand($event)" @save="tiles.save()" @clear="tiles.clear(tileLayer)" />
                <NpcPanel v-else-if="npc" :npc="npc" @move="moveNpc" @group="groupNpc" @offset="previewOffset" />
                <DoorPanel v-else-if="door" :door="door" @move="moveDoor" />
                <aside v-else class="mx-paper dlg-paper">
                    <h2>{{ map.name }}</h2>
                    <dl class="kv"><dt>Rozmiar</dt><dd>{{ map.x }} × {{ map.y }} pól</dd><dt>PvP</dt><dd>{{ pvp }}</dd><dt>Miasto</dt><dd>{{ map.is_city ? 'tak' : 'nie' }}</dd><dt>Odrodzenie</dt><dd>{{ map.respawn_point ? `${map.respawn_point.map_name} (${map.respawn_point.x}, ${map.respawn_point.y})` : 'nie ustawiono' }}</dd></dl>
                    <button type="button" class="mx-btn mt-4" @click="setView('settings')">Zmień ustawienia</button>
                    <h3>Jak pracować na mapie</h3>
                    <p class="hint">Kliknij NPC albo przejście, żeby zobaczyć szczegóły. Przeciągnij mapę myszą, a Ctrl i kółko zmieniają przybliżenie.</p>
                    <p class="hint">Żeby coś postawić, wybierz „Dodaj NPC lub przejście” i kliknij pole.</p>
                </aside>
            </div>

            <div v-if="view !== 'map'" class="mx-page dlg-scroll"><div class="mx-page-inner">
                <template v-if="view === 'settings'">
                    <MapInformation :map="map" :pvp-type-list="pvpTypeList" :map-group-list="mapGroupList" :parent-map-options="parentMapOptions" :modern-battleground-options="modernBattlegroundOptions" :respawn-points="respawnPoints" />
                    <MapWeatherSettings :map="map" />
                    <div class="mt-6 max-w-xs"><RemoveMap :map="map" /></div>
                </template>
                <div v-else class="map-links">
                    <section>
                        <h2>Przejścia ({{ doorsLeadingToMap.length }})</h2><p v-if="!doorsLeadingToMap.length">Żadne przejście tu nie prowadzi.</p>
                        <Link v-for="item in doorsLeadingToMap" :key="item.id" :href="route('maps.show', { map: item.map_id })" class="dlg-relation"><span>{{ item.map?.name ?? 'Nieznana mapa' }}<small>z pola {{ item.x }}, {{ item.y }} na {{ item.go_x }}, {{ item.go_y }}</small></span></Link>
                    </section>
                    <section>
                        <h2>Dialogi ({{ dialogNodesTeleportingToMap.length }})</h2><p v-if="!dialogNodesTeleportingToMap.length">Żaden dialog tu nie przenosi.</p>
                        <component :is="node.dialog ? Link : 'div'" v-for="node in dialogNodesTeleportingToMap" :key="node.id" :href="node.dialog ? `${route('dialogs.show', { dialog: node.dialog.id })}?node=${node.id}` : undefined" class="dlg-relation"><span>{{ node.dialog?.name ?? 'Nieznany dialog' }}<small>na pole {{ node.action_data?.teleportation?.x }}, {{ node.action_data?.teleportation?.y }}</small></span></component>
                    </section>
                    <section>
                        <h2>Przedmioty ({{ itemsTeleportingToMap.length }})</h2><p v-if="!itemsTeleportingToMap.length">Żaden przedmiot tu nie przenosi.</p>
                        <Link v-for="item in itemsTeleportingToMap" :key="item.id" :href="route('base-items.show', { baseItem: item.id })" class="dlg-relation"><span>{{ item.name }}<small>na pole {{ item.attributes?.teleportTo?.[1] }}, {{ item.attributes?.teleportTo?.[2] }}</small></span></Link>
                    </section>
                </div>
            </div></div>
        </div>
    </AppLayout>
</template>
