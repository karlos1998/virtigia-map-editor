<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { route } from 'ziggy-js';
import type { Overview } from './types';
defineProps<{ analytics: Overview }>();
const number = (value: number) => new Intl.NumberFormat('pl-PL', { maximumFractionDigits: 0 }).format(value);
</script>

<template>
    <section class="mcp-summary mx-paper-panel card m-0 border-t-4 border-primary-500">
        <div class="mcp-summary-header flex flex-wrap items-center justify-between gap-3">
            <div>
                <h2 class="m-0 text-xl">Aktywność MCP</h2>
                <p class="mt-1 text-sm text-surface-500 dark:text-surface-400">
                    {{ analytics.filters.world }} · ostatnie {{ analytics.filters.days }} dni · także narzędzia globalne
                </p>
            </div>
            <Link
                :href="route('mcp-analytics.index', { days: analytics.filters.days })"
                class="mx-btn text-primary-600 dark:text-primary-300 hover:underline"
                >Pełne statystyki →</Link
            >
        </div>
        <div class="mcp-metrics grid gap-5 sm:grid-cols-2 xl:grid-cols-4">
            <div>
                <div class="text-sm text-surface-500 dark:text-surface-400">Wywołania narzędzi</div>
                <strong class="text-3xl">{{ number(analytics.summary.calls) }}</strong>
                <div class="text-xs text-surface-500 dark:text-surface-400">
                    Poprzednie {{ analytics.filters.days }} dni: {{ number(analytics.previous.calls) }}
                </div>
            </div>
            <div>
                <div class="text-sm text-surface-500 dark:text-surface-400">Aktywni gracze</div>
                <strong class="text-3xl">{{ number(analytics.summary.users) }}</strong>
                <div class="text-xs text-surface-500 dark:text-surface-400" :class="{ 'mcp-errors': analytics.summary.errors > 0 }">
                    {{ number(analytics.summary.errors) }} nieudanych wywołań
                </div>
            </div>
            <div>
                <div class="text-sm text-surface-500 dark:text-surface-400">Średni czas narzędzia</div>
                <strong class="text-3xl">{{ number(analytics.summary.avg_ms) }} <span class="text-base font-normal">ms</span></strong>
                <div class="text-xs text-surface-500 dark:text-surface-400">Argumenty: {{ number(analytics.summary.bytes / 1024) }} KiB</div>
            </div>
            <div>
                <div class="text-sm text-surface-500 dark:text-surface-400">Operacje w wywołaniach</div>
                <strong class="text-3xl">{{ number(analytics.summary.operations) }}</strong>
                <div class="text-xs text-surface-500 dark:text-surface-400">
                    Commity w okresie: {{ Object.values(analytics.change_sets).reduce((a, b) => a + Number(b), 0) }}
                </div>
            </div>
        </div>
        <p v-if="!analytics.recorded_since" class="mt-4 text-sm text-surface-500 dark:text-surface-400">
            Brak zarejestrowanych wywołań. Pomiar rozpoczyna się po wdrożeniu; wcześniejsze commity są dostępne w historii AI.
        </p>
    </section>
</template>
