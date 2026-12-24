<script setup lang="ts">
import { onBeforeUnmount, onMounted, ref } from 'vue';
import axios from 'axios';
import { route } from 'ziggy-js';

type SearchResult = { type: string; id: number; name: string; route: string; src?: string | null };

const typeLabels: Record<string, string> = {
    map: 'Mapa', baseitem: 'Przedmiot', basenpc: 'Bazowy NPC', dialog: 'Dialog', quest: 'Quest', shop: 'Sklep',
};

const root = ref<HTMLElement | null>(null);
const input = ref<HTMLInputElement | null>(null);
const query = ref('');
const results = ref<SearchResult[]>([]);
const open = ref(false);
const status = ref<'idle' | 'loading' | 'done' | 'error'>('idle');
let timeout: ReturnType<typeof setTimeout> | undefined;
let requestId = 0;

const search = (): void => {
    clearTimeout(timeout);
    const phrase = query.value.trim();

    if (phrase.length < 2) {
        open.value = false;
        results.value = [];

        return;
    }

    timeout = setTimeout(async () => {
        const current = ++requestId;
        open.value = true;
        status.value = 'loading';

        try {
            const { data } = await axios.get<SearchResult[]>(route('search'), { params: { query: phrase } });

            if (current === requestId) {
                results.value = data;
                status.value = 'done';
            }
        } catch {
            if (current === requestId) {
                results.value = [];
                status.value = 'error';
            }
        }
    }, 250);
};

const close = (): void => {
    open.value = false;
};

const onKeydown = (event: KeyboardEvent): void => {
    if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 'k') {
        event.preventDefault();
        input.value?.focus();
        input.value?.select();
    }
};

const onPointerDown = (event: PointerEvent): void => {
    if (!root.value?.contains(event.target as Node)) {
        close();
    }
};

onMounted(() => {
    document.addEventListener('keydown', onKeydown);
    document.addEventListener('pointerdown', onPointerDown);
});

onBeforeUnmount(() => {
    clearTimeout(timeout);
    document.removeEventListener('keydown', onKeydown);
    document.removeEventListener('pointerdown', onPointerDown);
});
</script>

<template>
    <div ref="root" class="mx-find" @keydown.esc="close">
        <i class="pi pi-search" aria-hidden="true" />
        <input ref="input" v-model="query" type="search" placeholder="Szukaj w świecie" aria-label="Szukaj w świecie" @input="search" @focus="results.length && (open = true)">
        <kbd>Ctrl K</kbd>
        <div v-if="open" class="mx-find-results" aria-live="polite">
            <p v-if="status === 'loading'">Szukam…</p>
            <p v-else-if="status === 'error'">Nie udało się wyszukać. Spróbuj ponownie.</p>
            <p v-else-if="!results.length">Brak wyników dla „{{ query.trim() }}”.</p>
            <a v-for="result in results" v-else :key="`${result.type}-${result.id}`" :href="result.route">
                <span class="mx-find-image"><img v-if="result.src" :src="result.src" alt=""></span>
                <span><b>{{ result.name }}</b><small>{{ typeLabels[result.type] ?? result.type }} #{{ result.id }}</small></span>
            </a>
        </div>
    </div>
</template>
