<script setup lang="ts">
import AppLayout from '@/layout/AppLayout.vue';
import QuestAnalysisDisabledNotice from '@/Components/QuestAnalysisDisabledNotice.vue';
import QuestAuditProgress from '@/Components/QuestAuditProgress.vue';
import { Link,router,useForm } from '@inertiajs/vue3';
import { route } from 'ziggy-js';
import type { SafetyIssue } from '@/Resources/QuestSafety.resource';
import QuestSafetyIssue from '@/Components/QuestSafetyIssue.vue';
const props=defineProps<{questAnalysisEnabled:boolean;available:boolean;issues:{data:(SafetyIssue&{quest_name:string;dialog_name:string|null})[];links:{url:string|null;label:string;active:boolean}[];total:number}|null;filters:Record<string,string|number>;codes:string[];state:unknown;batches?:import('@/Resources/QuestAuditBatch.resource').QuestAuditBatch[]}>();
const filters=useForm({quest_id:props.filters.quest_id??null,dialog_id:props.filters.dialog_id??null,status:props.filters.status??null,certainty:props.filters.certainty??null,code:props.filters.code??null});
const scan=useForm({});
const statuses=[{label:'Aktywne (nowe i potwierdzone)',value:null},{label:'Nowe',value:'new'},{label:'Potwierdzone',value:'confirmed'},{label:'Świadomy wyjątek',value:'intentional'},{label:'Fałszywy alarm',value:'false_positive'},{label:'Naprawione',value:'resolved'},{label:'Wszystkie',value:'all'}];
const certainties=[{label:'Każda pewność',value:null},{label:'Potwierdzone w modelu',value:'confirmed_in_model'},{label:'Podejrzenie',value:'suspected'}];
</script>
<template>
    <AppLayout>
        <div class="card flex flex-col gap-4">
            <h1 class="text-2xl font-bold">Problemy z questami</h1>
            <QuestAnalysisDisabledNotice v-if="!questAnalysisEnabled" />
            <template v-else>
                <p>To raport możliwych blokad oraz braków w modelu. Ocena administratora nie zmienia automatycznie zawartości gry.</p>
                <div class="flex flex-wrap gap-2"><Button label="Zleć audyt świata" icon="pi pi-search" :disabled="!available" :loading="scan.processing" @click="scan.post(route('quest-safety.scan'),{preserveScroll:true})" /><Button label="Odśwież wyniki" icon="pi pi-refresh" severity="secondary" @click="router.reload({preserveScroll:true})" /></div>
                <Message v-if="!available" severity="warn" :closable="false">Brak tabel audytu. Wymagana migracja remote.</Message>
                <p v-if="scan.wasSuccessful" role="status">Zlecono analizę w tle.</p>
                <form class="grid gap-3 md:grid-cols-3" @submit.prevent="filters.get(route('quest-safety.index'),{preserveScroll:true,preserveState:true})">
                    <div class="flex flex-col gap-2"><label for="safety-quest">Quest ID</label><InputNumber input-id="safety-quest" v-model="filters.quest_id" :min="1" :use-grouping="false" /></div>
                    <div class="flex flex-col gap-2"><label for="safety-dialog">Źródłowy dialog ID</label><InputNumber input-id="safety-dialog" v-model="filters.dialog_id" :min="1" :use-grouping="false" /></div>
                    <div class="flex flex-col gap-2"><label for="safety-status">Status oceny</label><Select input-id="safety-status" v-model="filters.status" :options="statuses" option-label="label" option-value="value" /></div>
                    <div class="flex flex-col gap-2"><label for="safety-certainty">Pewność analizy</label><Select input-id="safety-certainty" v-model="filters.certainty" :options="certainties" option-label="label" option-value="value" /></div>
                    <div class="flex flex-col gap-2"><label for="safety-code">Typ problemu</label><Select input-id="safety-code" v-model="filters.code" :options="codes" show-clear placeholder="Wszystkie typy" /></div>
                    <Button type="submit" label="Filtruj zgłoszenia" class="self-end" :loading="filters.processing" />
                </form>
                <p v-if="Object.keys(filters.errors).length" role="alert">{{Object.values(filters.errors).join(' ')}}</p>
            </template>
        </div>
        <div v-if="questAnalysisEnabled" class="card"><QuestAuditProgress :batches="batches??[]" /></div>
        <div v-if="questAnalysisEnabled && issues" class="card flex flex-col gap-4">
            <p role="status">Wyników: {{issues.total}}</p>
            <p v-if="!issues.data.length">Brak zgłoszeń pasujących do filtrów. Sprawdź również, czy audyt został wykonany.</p>
            <div v-for="issue in issues.data" :key="issue.id" class="flex flex-col gap-2">
                <p class="font-semibold">{{issue.quest_name}} · {{issue.dialog_name??'wiele dialogów'}}</p>
                <QuestSafetyIssue :issue="issue" />
            </div>
            <nav aria-label="Strony zgłoszeń" class="flex flex-wrap gap-2"><template v-for="(link,index) in issues.links" :key="index"><Link v-if="link.url" :href="link.url" :aria-current="link.active?'page':undefined"><Button :label="link.label.replace(/&laquo;/g,'«').replace(/&raquo;/g,'»')" :severity="link.active?'primary':'secondary'" size="small" /></Link></template></nav>
        </div>
    </AppLayout>
</template>
