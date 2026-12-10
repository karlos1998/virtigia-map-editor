<script setup lang="ts">
import { computed } from 'vue';
import { Link,router,useForm } from '@inertiajs/vue3';
import { route } from 'ziggy-js';
import type { QuestSafety } from '@/Resources/QuestSafety.resource';
import QuestSafetyIssue from '@/Components/QuestSafetyIssue.vue';
import QuestAuditProgress from '@/Components/QuestAuditProgress.vue';
const props=defineProps<{safety:QuestSafety;questId?:number;dialogId?:number}>();
const emit=defineEmits<{focusNode:[id:number]}>();
const form=useForm({});
const reportLabels:Record<string,string>={analyzed:'Przeanalizowano',conditional:'Wymaga weryfikacji',incomplete:'Analiza niepełna',failed:'Błąd skanowania'};
const active=computed(()=>props.safety.issues.filter(i=>['new','confirmed'].includes(i.status)));
const maps=computed(()=>Object.assign({},...props.safety.reports.map(r=>r.report.maps??{})));
const scan=()=>form.post(props.questId?route('quests.safety.scan',{quest:props.questId}):route('quest-safety.scan'),{preserveScroll:true});
</script>
<template>
    <section class="flex flex-col gap-4" aria-label="Audyt bezpieczeństwa questa">
        <div class="flex flex-wrap gap-3 items-center justify-between">
            <h2 class="text-xl font-semibold">Problemy z postępem questa</h2>
            <div class="flex flex-wrap gap-2"><Button label="Zleć pełny audyt" icon="pi pi-search" :disabled="!safety.available" :loading="form.processing" @click="scan" /><Button label="Odśwież wyniki" text icon="pi pi-refresh" @click="router.reload({only:['safety','safetyBadge'],preserveScroll:true})" /></div>
        </div>
        <p>Analiza obejmuje stan gracza, dialogi, przedmioty, kolizje, NPC, skierowane przejścia i próby wznowienia po zdarzeniach. Znalezienie poprawnej solucji nie oznacza braku blokad.</p>
        <QuestAuditProgress :batches="safety.batches??[]" />
        <Message v-if="!safety.available" severity="warn" :closable="false">Brak tabel audytu w tym świecie. Wymagana migracja remote.</Message>
        <Message v-else-if="!safety.reports.length" severity="info" :closable="false">Nie ma jeszcze raportu. Zleć audyt; brak wyniku nie oznacza poprawności.</Message>
        <p v-if="form.wasSuccessful" role="status">Zlecono analizę w tle. Raport odświeży się po wykonaniu zadania w kolejce.</p>
        <Link :href="route('quest-safety.index',{quest_id:questId,dialog_id:dialogId})">Otwórz listę zgłoszeń i filtrów</Link>
        <div v-for="report in safety.reports" :key="report.quest_id" class="rounded border border-surface-300 p-3 dark:border-surface-600">
            <p>Quest #{{report.quest_id}} · {{report.checked_at}} · <strong>{{reportLabels[report.report.status]??report.report.status}}</strong> · {{report.fresh?'Bieżąca wersja skanu':'Raport poprzedniej wersji danych — oczekuje na aktualizację'}}</p>
            <p class="text-sm">Stanów: {{report.report.metrics.states??'—'}} · Wariantów zdarzeń: {{report.report.metrics.hazards??'—'}} · Zakończeń w grafie stanów: {{report.report.metrics.finishing_states??'—'}}</p>
            <details v-if="report.report.uncertainty.length"><summary class="cursor-pointer font-semibold">Nie zbadano dokładnie: {{report.report.uncertainty.length}} obszarów</summary><ul class="list-disc pl-6"><li v-for="reason in report.report.uncertainty" :key="reason">{{reason}}</li></ul><pre class="overflow-auto text-xs">{{JSON.stringify({model:report.report.model,limits:report.report.limits},null,2)}}</pre></details>
            <p v-if="!report.report.complete" class="text-orange-600 dark:text-orange-300">Ten wynik nie jest potwierdzeniem pełnej poprawności. Sprawdź ograniczenia oraz założenia.</p>
        </div>
        <p v-if="safety.reports.length">Aktywnych zgłoszeń: {{active.length}} · Ocenionych jako wyjątek/fałszywy alarm: {{safety.issues.length-active.length}}</p>
        <QuestSafetyIssue v-for="issue in active" :key="issue.id" :issue="issue" :maps="maps" :dialog-id="dialogId" @focus-node="emit('focusNode',$event)" />
        <details v-if="safety.issues.length>active.length"><summary class="cursor-pointer">Zgłoszenia ocenione przez administratora</summary><div class="flex flex-col gap-3 pt-3"><QuestSafetyIssue v-for="issue in safety.issues.filter(i=>!['new','confirmed'].includes(i.status))" :key="issue.id" :issue="issue" :maps="maps" /></div></details>
    </section>
</template>
