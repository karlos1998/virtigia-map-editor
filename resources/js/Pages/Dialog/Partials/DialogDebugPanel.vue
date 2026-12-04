<script setup lang="ts">
import axios from 'axios';
import { onMounted, ref } from 'vue';
import { route } from 'ziggy-js';

const props = defineProps<{ dialogId: number }>();
const codeId = `dialog-${props.dialogId}-debug-json`;
const json = ref('');
const loading = ref(true);
const loadFailed = ref(false);
const copyStatus = ref('');

async function loadGraph(): Promise<void> {
    loading.value = true;
    loadFailed.value = false;

    try {
        const { data } = await axios.get<Record<string, unknown>>(route('dialogs.debug', { dialog: props.dialogId }));
        json.value = JSON.stringify(data, null, 2);
    } catch {
        loadFailed.value = true;
    } finally {
        loading.value = false;
    }
}

async function copyJson(): Promise<void> {
    copyStatus.value = '';
    try {
        await navigator.clipboard.writeText(json.value);
        copyStatus.value = 'JSON skopiowany.';
    } catch {
        copyStatus.value = 'Nie udało się skopiować JSON-u. Możesz zaznaczyć tekst i skopiować go ręcznie.';
    }
}

function copyWithoutInvokerCommands(): void {
    if (!('CommandEvent' in window)) {
        void copyJson();
    }
}

onMounted(loadGraph);
</script>

<template>
    <section class="min-w-0" aria-label="JSON dialogu">
        <p v-if="loading" role="status">Wczytywanie JSON-u dialogu…</p>
        <div v-else-if="loadFailed" class="flex flex-wrap items-center gap-3">
            <p role="alert">Nie udało się wczytać JSON-u dialogu.</p>
            <Button type="button" label="Spróbuj ponownie" severity="secondary" @click="loadGraph" />
        </div>
        <template v-else>
            <div class="mb-3 flex flex-wrap items-center gap-3">
                <Button
                    type="button"
                    icon="pi pi-copy"
                    label="Kopiuj JSON"
                    severity="secondary"
                    command="--copy"
                    :commandfor="codeId"
                    @click="copyWithoutInvokerCommands"
                />
                <span role="status">{{ copyStatus }}</span>
            </div>
            <pre class="m-0 max-w-full overflow-auto rounded bg-surface-100 p-4 text-xs dark:bg-surface-800" tabindex="0" role="region" aria-label="Kod JSON dialogu"><code :id="codeId" @command="copyJson">{{ json }}</code></pre>
        </template>
    </section>
</template>
