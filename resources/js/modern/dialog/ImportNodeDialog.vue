<script setup lang="ts">
import { ref } from 'vue';
import { usePage } from '@inertiajs/vue3';
import { useDialogEditor } from './useDialogEditor';

const visible = defineModel<boolean>('visible', { required: true });
const editor = useDialogEditor();
const lists = usePage<Record<string, { value: string }[]>>().props;
const input = ref(JSON.stringify({ node: { type: 'special', position: { x: 220, y: 120 }, content: 'Witaj, podróżniku.' }, options: [{ label: 'Czym handlujesz?', rules: { gold: { value: 100 } } }, { label: 'Do widzenia.' }] }, null, 2));
const error = ref<string | null>(null);
const names = (key: string): string => lists[key]?.map(item => item.value).join(', ') || 'brak';

const submit = async (): Promise<void> => {
    error.value = null;
    let payload: unknown;

    try {
        payload = JSON.parse(input.value);
    } catch {
        error.value = 'To nie jest poprawny JSON.';

        return;
    }

    visible.value = !await editor.importNode(payload);
};
</script>

<template>
    <Dialog v-model:visible="visible" modal header="Dodaj kwestię z JSON" :style="{ width: '760px', maxWidth: '95vw' }">
        <p class="mb-3">Obiekt <code>node</code> i lista <code>options</code>. Zwykła kwestia potrzebuje co najmniej jednej odpowiedzi.</p>
        <Textarea v-model="input" rows="16" class="w-full font-mono" aria-label="JSON kwestii" />
        <Message v-if="error" severity="error" class="mt-2">{{ error }}</Message>
        <details class="mt-3">
            <summary class="cursor-pointer">Dostępne wartości</summary>
            <dl class="mt-2 text-sm">
                <dt><b>node.type</b></dt><dd>special, shop, hotel, teleportation, randomizer, profession, minigame</dd>
                <dt><b>rules</b></dt><dd>{{ names('availableRules') }}</dd>
                <dt><b>additional_actions</b></dt><dd>{{ names('dialogNodeAdditionalActionsList') }}</dd>
                <dt><b>options[].additional_action</b></dt><dd>{{ names('dialogNodeOptionAdditionalActionsList') }}</dd>
                <dt><b>profession</b></dt><dd>po jednej odpowiedzi z label: w, p, m, b, t, h</dd>
            </dl>
        </details>
        <template #footer>
            <Button label="Anuluj" severity="secondary" @click="visible = false" />
            <Button label="Dodaj" @click="submit" />
        </template>
    </Dialog>
</template>
