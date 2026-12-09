<script setup lang="ts">
import { computed } from 'vue';
import { Link, useForm } from '@inertiajs/vue3';
import { route } from 'ziggy-js';
import type { DialogIntegrity, IntegrityResource } from '@/Resources/DialogIntegrity.resource';
import IntegrityRefreshButton from '@/Components/IntegrityRefreshButton.vue';

const props = defineProps<{ integrity: DialogIntegrity; dialogId?: number }>();
const emit = defineEmits<{ focusNode: [id: number] }>();
const form = useForm({});
const issues = computed(() => props.integrity.reports.flatMap(report => report.issues.map(issue => ({ ...issue, report }))));
const resources = (values: IntegrityResource[]) => values.map(value => `${value.quantity}× ${value.item_id ? `${props.integrity.item_names?.[value.item_id] ?? 'Przedmiot'} (#${value.item_id})` : ({ gold: 'złoto', honorPoints: 'punkty honoru', dragonTears: 'smocze łzy' }[value.kind] ?? value.kind)}`).join(', ');
</script>

<template>
    <section class="flex flex-col gap-4" aria-label="Analiza poprawności dialogów">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <h2 class="text-xl font-semibold">Analiza wymian</h2>
            <Button v-if="dialogId" label="Przelicz ten dialog" icon="pi pi-refresh" :loading="form.processing" :disabled="!integrity.available"
                    @click="form.post(route('dialogs.integrity.refresh', { dialog: dialogId }), { preserveScroll: true })" />
            <IntegrityRefreshButton v-else />
        </div>
        <p class="text-sm text-surface-500 dark:text-surface-400">{{ integrity.scope }}</p>
        <Message v-if="!integrity.available" severity="warn" :closable="false">Brak tabeli raportów w tym świecie. Wymagana migracja remote.</Message>
        <Message v-else-if="!integrity.reports.length" severity="info" :closable="false">Brak raportów. Zleć analizę świata. Brak wyniku nie oznacza poprawności questa.</Message>
        <template v-else>
            <p v-if="!issues.length">Nie wykryto ostrzeżeń w sprawdzonym zakresie.</p>
            <p v-if="integrity.reports.some(report => !report.complete)" role="status" class="text-orange-600 dark:text-orange-300">Część analizy jest niepełna — nie udało się zbadać całego grafu w obsługiwanym modelu.</p>
            <p class="text-sm">Raportów: {{ integrity.reports.length }} · Ostrzeżeń: {{ issues.length }}</p>
            <p class="text-sm text-surface-500 dark:text-surface-400">Analiza świata jest ponawiana co 10 minut. Raporty mogą oczekiwać na aktualizację po edycji. Otwórz dialog, aby przeliczyć go od razu.</p>
            <article v-for="issue in issues" :key="`${issue.report.dialog_id}-${issue.fingerprint}`" class="rounded-lg border border-orange-300 bg-orange-50 p-4 dark:border-orange-700 dark:bg-surface-900 flex flex-col gap-3">
                <div class="flex flex-wrap items-center gap-2">
                    <Tag severity="warn" value="Ryzyko — do sprawdzenia" />
                    <h3 class="font-semibold">{{ issue.title }}</h3>
                </div>
                <p>{{ issue.message }}</p>
                <p class="text-sm">Dialog #{{ issue.report.dialog_id }} — {{ issue.report.name }} · Węzeł #{{ issue.node_id }} · Opcja {{ issue.option_id ? `#${issue.option_id}` : 'automatyczna' }} · Krawędź #{{ issue.edge_id ?? 'brak' }}</p>
                <p>Wybór: „{{ issue.option_label }}”</p>
                <p><strong>Pobierane:</strong> {{ resources(issue.consumed) }}</p>
                <blockquote v-if="issue.target_text" class="border-l-4 border-orange-400 pl-3">#{{ issue.target_node_id }}: {{ issue.target_text }}</blockquote>
                <p v-if="issue.later_requirements.length"><strong>Wymagania opcji po pobraniu:</strong> {{ resources(issue.later_requirements) }}</p>
                <p v-if="issue.checked_before_payment.length"><strong>Sprawdzone przy przekazaniu:</strong> {{ resources(issue.checked_before_payment) }}</p>
                <p class="text-sm">{{ issue.suggestion }}</p>
                <details>
                    <summary class="cursor-pointer">Ścieżka w grafie i czas analizy</summary>
                    <p class="break-words text-sm">Krawędzie od startu: {{ issue.path_edge_ids.join(' → ') }}. Ścieżka strukturalna; warunki mogą ograniczać jej dostępność.</p>
                    <p class="text-sm">Wersja {{ issue.report.version }} · {{ issue.report.checked_at }}</p>
                </details>
                <Button v-if="dialogId && issue.target_node_id" label="Pokaż węzeł w grafie" icon="pi pi-map-marker" severity="secondary" @click="emit('focusNode', issue.target_node_id)" />
                <Link v-else :href="route('dialogs.show', { dialog: issue.report.dialog_id })"><Button label="Otwórz dialog" icon="pi pi-external-link" severity="secondary" /></Link>
            </article>
        </template>
    </section>
</template>
