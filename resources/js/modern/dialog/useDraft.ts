import { computed, onBeforeUnmount, ref, watch, type ComputedRef, type Ref } from 'vue';
import { clone, useDialogEditor } from './useDialogEditor';

type Draft<T> = { draft: Ref<T>; dirty: ComputedRef<boolean>; save: () => Promise<boolean>; reset: () => void };

/** Robocza kopia zaznaczonego elementu. Edytor pyta o nią, zanim użytkownik przejdzie gdzie indziej. */
export const useDraft = <T>(source: () => T, persist: (draft: T) => Promise<boolean>): Draft<T> => {
    const editor = useDialogEditor();
    const draft = ref(clone(source())) as Ref<T>;
    const baseline = ref(JSON.stringify(source()));
    const dirty = computed(() => JSON.stringify(draft.value) !== baseline.value);

    const reset = (): void => {
        draft.value = clone(source());
        baseline.value = JSON.stringify(draft.value);
    };

    const save = async (): Promise<boolean> => {
        if (!dirty.value) {
            return true;
        }

        const saved = await persist(clone(draft.value));

        if (saved) {
            reset();
        }

        return saved;
    };

    // Dodanie lub usunięcie przejścia zmienia źródło. Zmiany wpisane w panelu zostają.
    watch(() => JSON.stringify(source()), (next, previous) => {
        const sourceValue = JSON.parse(next);
        const oldValue = JSON.parse(previous);
        const current = clone(draft.value) as Record<string, unknown>;

        Object.keys(sourceValue).forEach((key) => {
            if (key === 'edges') {
                const kept = current.edges as Record<string, unknown>;
                current.edges = Object.fromEntries(Object.entries(sourceValue.edges).map(([id, rules]) => [
                    id, id in kept && JSON.stringify(kept[id]) !== JSON.stringify(oldValue.edges[id]) ? kept[id] : rules,
                ]));
            } else if (JSON.stringify(current[key]) === JSON.stringify(oldValue[key])) {
                current[key] = sourceValue[key];
            }
        });

        draft.value = current as T;
        baseline.value = next;
    });

    const pending = { isDirty: () => dirty.value, save };
    editor.setPending(pending);
    onBeforeUnmount(() => editor.setPending(null));

    return { draft, dirty, save, reset };
};
