<script setup lang="ts">
import AppLayout from '@/layout/AppLayout.vue';
import { useLayout } from '@/layout/composables/layout';
import Summary from './Summary.vue';
import type { Analytics } from './types';
import { Link, router } from '@inertiajs/vue3';
import { computed } from 'vue';
import { route } from 'ziggy-js';
import Chart from 'primevue/chart';
import DataTable from 'primevue/datatable';
import Column from 'primevue/column';
import Button from 'primevue/button';
import Tag from 'primevue/tag';
const props = defineProps<{ analytics: Analytics }>();
const { isDarkTheme } = useLayout();
const visit = (filter: Record<string, unknown>) =>
    router.get(
        route('mcp-analytics.index'),
        { days: props.analytics.filters.days, user_id: props.analytics.filters.user_id, tool: props.analytics.filters.tool, ...filter },
        { preserveState: true, preserveScroll: true }
    );
const categories: Record<string, string> = {
    changes: 'Commity i zmiany',
    analysis: 'Analiza rozgrywki',
    maps: 'Mapy i przejścia',
    dialogs: 'Dialogi i pisanie',
    quests: 'Zadania',
    items: 'Przedmioty i sklepy',
    graphics: 'Grafiki i stroje',
    discovery: 'Wyszukiwanie i kontekst'
};
const levels: Record<string, string> = { small: 'Małe', medium: 'Średnie', large: 'Rozbudowane' };
const chart = computed(() => ({
    labels: props.analytics.daily.map(day => day.date),
    datasets: [
        {
            label: 'Wywołania',
            data: props.analytics.daily.map(day => day.calls),
            borderColor: '#6366f1',
            backgroundColor: 'rgba(99,102,241,0.12)',
            fill: true,
            tension: 0.25
        },
        { label: 'Błędy', data: props.analytics.daily.map(day => day.errors), borderColor: '#f87171', tension: 0.25 },
        { label: 'Operacje w wywołaniach', data: props.analytics.daily.map(day => day.operations), borderColor: '#14b8a6', tension: 0.25 }
    ]
}));
const options = computed(() => {
    const color = isDarkTheme.value ? '#cbd5e1' : '#475569';
    return {
        maintainAspectRatio: false,
        plugins: { legend: { labels: { color } } },
        scales: { x: { ticks: { color, maxTicksLimit: 12 } }, y: { beginAtZero: true, ticks: { color, precision: 0 } } }
    };
});
const round = (value: number) => Math.round(Number(value)).toLocaleString('pl-PL');
</script>

<template>
    <AppLayout>
        <div class="grid min-w-0 grid-cols-1 gap-6">
            <header class="flex flex-wrap items-center justify-between gap-4">
                <div>
                    <h1 class="m-0 text-3xl">Korzystanie z MCP</h1>
                    <p class="text-surface-500 dark:text-surface-400">
                        {{ analytics.filters.world }} · {{ analytics.filters.from }} — {{ analytics.filters.to }}
                    </p>
                </div>
                <div class="flex flex-wrap gap-2">
                    <Button
                        v-for="days in [7, 14, 30, 90]"
                        :key="days"
                        :label="`${days} dni`"
                        :outlined="days !== analytics.filters.days"
                        @click="visit({ days })"
                    />
                </div>
            </header>
            <div v-if="analytics.filters.user_id || analytics.filters.tool" class="flex flex-wrap items-center gap-3">
                <Tag
                    v-if="analytics.filters.user_id"
                    :value="`Gracz: ${analytics.users.find(user => user.user_id === analytics.filters.user_id)?.name ?? analytics.filters.user_id}`"
                /><Tag v-if="analytics.filters.tool" :value="analytics.filters.tool" /><Button
                    label="Wyczyść filtry"
                    icon="pi pi-filter-slash"
                    text
                    @click="visit({ user_id: null, tool: null })"
                />
            </div>
            <Summary :analytics="analytics" />
            <section class="card m-0">
                <h2 class="text-xl">Aktywność na przestrzeni czasu</h2>
                <p class="text-sm text-surface-500 dark:text-surface-400">
                    Każdy dzień, również bez aktywności. Liczymy wywołania narzędzi, bez technicznych żądań inicjalizacji i listowania MCP.
                </p>
                <Chart type="line" :data="chart" :options="options" class="h-80" />
                <div class="sr-only">
                    Dane wykresu:
                    <span v-for="day in analytics.daily" :key="day.date"
                        >{{ day.date }}: {{ day.calls }} wywołań, {{ day.errors }} błędów, {{ day.operations }} operacji.
                    </span>
                </div>
            </section>
            <div class="grid gap-6 lg:grid-cols-2">
                <section class="card m-0">
                    <h2 class="text-xl">Co robią gracze?</h2>
                    <div class="grid gap-4">
                        <div v-for="category in analytics.categories" :key="category.category">
                            <div class="flex justify-between gap-4 text-sm">
                                <span>{{ categories[category.category] ?? category.category }}</span><strong>{{ category.calls }}</strong>
                            </div>
                            <div class="mt-2 h-2 overflow-hidden rounded bg-surface-100 dark:bg-surface-800">
                                <div
                                    class="h-full rounded bg-primary-500"
                                    :style="{ width: `${(Number(category.calls) / Math.max(analytics.summary.calls, 1)) * 100}%` }"
                                />
                            </div>
                        </div>
                        <p v-if="!analytics.categories.length" class="text-surface-500 dark:text-surface-400">Brak wywołań w tym okresie.</p>
                    </div>
                </section>
                <section class="card m-0">
                    <h2 class="text-xl">Zakres żądań</h2>
                    <p class="text-sm text-surface-500 dark:text-surface-400">
                        Pomiar struktury argumentów, bez oceny trudności zadania ani tokenów modelu. Średnie: ≥2 operacje lub ≥20 pól; rozbudowane:
                        ≥10 operacji lub ≥100 pól (łącznie z polami zagnieżdżonymi).
                    </p>
                    <div class="grid grid-cols-1 gap-3 sm:grid-cols-3">
                        <div v-for="level in ['small', 'medium', 'large']" :key="level" class="rounded-lg bg-surface-100 p-4 dark:bg-surface-800">
                            <div class="text-sm">{{ levels[level] }}</div>
                            <strong class="text-2xl">{{ analytics.complexity.find(row => row.level === level)?.calls ?? 0 }}</strong>
                        </div>
                    </div>
                    <p class="mt-4 text-xs text-surface-500 dark:text-surface-400">
                        Wielkość argumentów obejmuje załączniki. Szkic, zastosowanie, cofnięcie i ponowienia liczymy jako osobne wywołania z
                        operacjami. Telemetria przechowuje metryki, bez treści poleceń, argumentów i tokenów dostępowych.
                    </p>
                </section>
            </div>
            <section class="card m-0 min-w-0">
                <h2 class="text-xl">Gracze</h2>
                <p class="text-sm text-surface-500 dark:text-surface-400">Kliknij gracza, aby zawęzić wszystkie zestawienia.</p>
                <div tabindex="0" role="region" aria-label="Statystyki graczy MCP" class="overflow-auto">
                    <DataTable :value="analytics.users" paginator :rows="15" sort-field="calls" :sort-order="-1"
                        ><Column field="name" header="Gracz" sortable
                            ><template #body="{ data }"
                                ><Button :label="data.name" text @click="visit({ user_id: data.user_id })" /></template></Column
                        ><Column field="calls" header="Wywołania" sortable /><Column field="errors" header="Błędy" sortable /><Column
                            field="operations"
                            header="Operacje w wywołaniach"
                            sortable
                        /><Column field="avg_ms" header="Średnio (ms)" sortable
                            ><template #body="{ data }">{{ round(data.avg_ms) }}</template></Column
                        ><Column field="bytes" header="Argumenty (KiB)" sortable
                            ><template #body="{ data }">{{ round(data.bytes / 1024) }}</template></Column
                        ><template #empty>Brak aktywności.</template></DataTable
                    >
                </div>
            </section>
            <section class="card m-0 min-w-0">
                <h2 class="text-xl">Narzędzia</h2>
                <div tabindex="0" role="region" aria-label="Statystyki narzędzi MCP" class="overflow-auto">
                    <DataTable :value="analytics.tools" paginator :rows="10"
                        ><Column field="tool" header="Narzędzie" sortable
                            ><template #body="{ data }"><Button :label="data.tool" text @click="visit({ tool: data.tool })" /></template></Column
                        ><Column field="calls" header="Wywołania" sortable /><Column field="errors" header="Błędy" sortable /><Column
                            field="avg_ms"
                            header="Średnio (ms)"
                            sortable
                            ><template #body="{ data }">{{ round(data.avg_ms) }}</template></Column
                        ><Column field="bytes" header="Argumenty (KiB)" sortable
                            ><template #body="{ data }">{{ round(data.bytes / 1024) }}</template></Column
                        ><template #empty>Brak wywołań.</template></DataTable
                    >
                </div>
            </section>
            <section class="card m-0">
                <h2 class="text-xl">Commity AI w tym okresie</h2>
                <p class="text-sm text-surface-500 dark:text-surface-400">
                    Według daty utworzenia i obecnego statusu. Filtr narzędzia dotyczy wywołań, a ta historia obejmuje wszystkie commity wybranego
                    gracza.
                </p>
                <div class="mb-4 flex flex-wrap gap-2">
                    <Tag :value="`Szkice: ${analytics.change_sets.draft ?? 0}`" severity="warn" /><Tag
                        :value="`Zastosowane: ${analytics.change_sets.applied ?? 0}`"
                        severity="success"
                    /><Tag :value="`Cofnięte: ${analytics.change_sets.reverted ?? 0}`" severity="secondary" />
                </div>
                <div class="grid gap-3">
                    <Link
                        v-for="commit in analytics.recent_change_sets"
                        :key="commit.id"
                        :href="route('ai-change-sets.show', commit.id)"
                        class="flex flex-wrap justify-between gap-2 rounded-lg border border-surface-200 p-3 hover:border-primary-500 dark:border-surface-700"
                        ><span class="font-medium text-primary-600 dark:text-primary-300">{{ commit.title }} →</span
                        ><span class="text-sm text-surface-500 dark:text-surface-400">{{ commit.user?.name }} · {{ commit.status }}</span></Link
                    >
                </div>
            </section>
            <section class="card m-0 min-w-0">
                <h2 class="text-xl">Ostatnie 30 wywołań</h2>
                <div tabindex="0" role="region" aria-label="Ostatnie wywołania MCP" class="overflow-auto">
                    <DataTable :value="analytics.recent_calls" paginator :rows="10"
                        ><Column header="Kiedy"
                            ><template #body="{ data }">{{ new Date(data.created_at).toLocaleString('pl-PL') }}</template></Column
                        ><Column header="Gracz"
                            ><template #body="{ data }">{{ data.user?.name ?? 'Usunięte konto' }}</template></Column
                        ><Column field="tool" header="Narzędzie" /><Column header="Świat"
                            ><template #body="{ data }">{{ data.world ?? 'Globalne' }}</template></Column
                        ><Column header="Wynik"
                            ><template #body="{ data }"
                                ><Tag :value="data.succeeded ? 'OK' : 'Błąd'" :severity="data.succeeded ? 'success' : 'danger'" /></template></Column
                        ><Column field="duration_ms" header="ms" /><Column field="input_fields" header="Pola" />
                        <Column header="Obiekty"
                            ><template #body="{ data }"
                                ><div v-for="(ids, field) in data.targets" :key="field" class="whitespace-nowrap text-xs">
                                    {{ field }}: {{ ids.join(', ') }}
                                </div></template
                            ></Column
                        ><Column field="operation_count" header="Operacje" /><Column header="Commit"
                            ><template #body="{ data }"
                                ><Link
                                    v-if="data.change_set_id && data.world === analytics.filters.world"
                                    :href="route('ai-change-sets.show', data.change_set_id)"
                                    class="text-primary-600 dark:text-primary-300"
                                    >Zobacz →</Link
                                ></template
                            ></Column
                        ><template #empty>Brak zarejestrowanych wywołań.</template></DataTable
                    >
                </div>
                <p class="mt-3 text-xs text-surface-500 dark:text-surface-400">
                    Pierwszy zapis w wybranym zakresie świata i filtrów:
                    {{ analytics.recorded_since ? new Date(analytics.recorded_since).toLocaleString('pl-PL') : 'brak' }}. Starszych wywołań nie
                    rekonstruujemy z commitów.
                </p>
            </section>
        </div>
    </AppLayout>
</template>
