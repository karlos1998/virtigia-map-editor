import { computed, reactive, ref, type Ref } from 'vue';
import { router } from '@inertiajs/vue3';
import { route } from 'ziggy-js';
import { useConfirm } from 'primevue/useconfirm';
import type { MapResource } from '@/Resources/Map.resource';

export type TileLayer = 'cols' | 'water';
export type TileCommand = 'undo' | 'redo' | 'fill-selection' | 'erase-selection' | 'clear-selection' | 'save-preset' | 'apply-preset';
export type TileState = { canUndo: boolean; canRedo: boolean; presets: { id: string; name: string; layer: TileLayer; width: number; height: number }[]; selectionSummary: string | null };

/** Zapis i ochrona niezapisanych kolizji oraz wody. Samo malowanie robi wspólny MapContainer. */
export const useMapTiles = (map: Ref<MapResource>) => {
    const confirm = useConfirm();
    const saved = reactive({ cols: map.value.col, water: map.value.water });
    const state = ref<TileState>({ canUndo: false, canRedo: false, presets: [], selectionSummary: null });
    const saving = ref(false);
    const dirty = computed<TileLayer | null>(() => (map.value.col !== saved.cols ? 'cols' : (map.value.water ?? '') !== (saved.water ?? '') ? 'water' : null));

    const remember = (): void => {
        saved.cols = map.value.col;
        saved.water = map.value.water;
    };

    const save = (next?: () => void): void => {
        const layer = dirty.value;

        if (!layer) {
            next?.();

            return;
        }

        const request = layer === 'cols' ? ['maps.update.col', { col: map.value.col }] as const : ['maps.update.water', { water: map.value.water ?? '' }] as const;
        saving.value = true;
        router.patch(route(request[0], { map: map.value.id }), request[1], {
            preserveScroll: true, preserveState: true,
            onSuccess: () => {
                remember();
                next?.();
            },
            onFinish: () => {
                saving.value = false;
            },
        });
    };

    const discard = (next?: () => void): void => router.reload({ only: ['map'], onSuccess: () => {
        remember();
        next?.();
    } });

    const guard = (next: () => void): void => {
        if (!dirty.value) {
            next();

            return;
        }

        confirm.require({
            group: 'map-editor', header: 'Niezapisane zmiany na mapie', icon: 'pi pi-exclamation-triangle',
            message: `${dirty.value === 'cols' ? 'Kolizje' : 'Woda'} nie są jeszcze zapisane. Zapisać przed przejściem dalej?`,
            acceptProps: { label: 'Zapisz' }, rejectProps: { label: 'Odrzuć zmiany', severity: 'secondary' },
            accept: () => save(next), reject: () => discard(next),
        });
    };

    const clear = (layer: TileLayer): void => confirm.require({
        group: 'map-editor', header: layer === 'cols' ? 'Wyczyść kolizje' : 'Wyczyść wodę', icon: 'pi pi-exclamation-triangle',
        message: `Usunąć ${layer === 'cols' ? 'wszystkie kolizje' : 'całą wodę'} z tej mapy? Tego nie da się cofnąć.`,
        acceptProps: { label: 'Wyczyść', severity: 'danger' }, rejectProps: { label: 'Anuluj', severity: 'secondary' },
        accept: () => router.patch(route(layer === 'cols' ? 'maps.clear.collisions' : 'maps.clear.water', { map: map.value.id }), {}, { preserveScroll: true, preserveState: true, onSuccess: remember }),
    });

    return { state, saving, dirty, save, guard, clear };
};
