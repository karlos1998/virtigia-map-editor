<script setup lang="ts">
import {onMounted,onBeforeUnmount,ref,watch} from 'vue';
import {router,useForm} from '@inertiajs/vue3';
import {route} from 'ziggy-js';
import type {QuestAuditBatch} from '@/Resources/QuestAuditBatch.resource';
const props=defineProps<{batches:QuestAuditBatch[]}>();
const runs=ref(props.batches);const pollingError=ref('');const form=useForm({});
const statuses:Record<string,string>={pending:'W kolejce',queued:'W kolejce',blocked:'Oczekuje na poprzedni etap',running:'W trakcie',capturing:'Odczyt snapshotu',waiting_snapshot:'Oczekuje na snapshot',analyzing:'Analiza',completed:'Ukończono',ready:'Snapshot gotowy',failed:'Wymaga wznowienia',stale:'Dane zmieniły się — zleć nowy audyt',cancelled:'Anulowano'};
const active=(r:QuestAuditBatch)=>!['completed','ready','stale','cancelled'].includes(r.status);
watch(()=>props.batches,value=>{runs.value=value;});
let timer:ReturnType<typeof setInterval>|undefined;let request:AbortController|undefined;let busy=false;
const stopPolling = () => {
    if (timer) clearInterval(timer);
    request?.abort();
};
const refresh=async()=>{
    if(busy||document.hidden)return;
    busy=true;request=new AbortController();
    try{
        const updates=await Promise.all(runs.value.map(async run=>{
            if(!active(run))return run;
            const response=await fetch(route('quest-audit-batches.progress',{batch:run.id}),{headers:{Accept:'application/json'},signal:request!.signal});
            if (response.status === 409 && !request?.signal.aborted) {
                stopPolling();
                router.reload({ only: ['questAnalysisEnabled'] });
                return run;
            }
            if(!response.ok)throw new Error('Nie udało się odświeżyć postępu. Poprzedni wynik pozostaje widoczny.');
            return await response.json() as QuestAuditBatch;
        }));
        runs.value=updates;pollingError.value='';
    }catch(error){if(!request?.signal.aborted)pollingError.value=error instanceof Error?error.message:'Błąd odczytu postępu.';}
    finally{busy=false;}
};
onMounted(()=>{timer=setInterval(refresh,5000);});
onBeforeUnmount(stopPolling);
</script>
<template>
    <section v-if="runs.length" class="flex flex-col gap-3" aria-label="Postęp audytów">
        <h2 class="text-xl font-semibold">Postęp i wznawianie</h2>
        <p>Stan zadań i checkpointy są zapisane w bazie. Restart workera nie usuwa ukończonych etapów. Postęp aktywnych uruchomień odświeża się co 5 sekund.</p>
        <p v-if="pollingError" role="status">{{pollingError}}</p>
        <article v-for="run in runs" :key="run.id" class="rounded border border-surface-300 p-3 dark:border-surface-600 flex flex-col gap-2">
            <p :id="`batch-label-${run.id}`" role="status">{{run.kind==='repair'?'Symulacja naprawy':'Audyt'}} · {{statuses[run.status]??run.status}} · <strong>{{run.done}} / {{run.total}} zadań</strong></p>
            <progress :value="run.done" :max="Math.max(1,run.total)" :aria-labelledby="`batch-label-${run.id}`" class="audit-progress w-full h-3">{{run.done}} / {{run.total}}</progress>
            <p v-if="run.error" class="text-red-600">{{run.error}}</p>
            <div v-if="run.snapshot" class="flex flex-col gap-2 pl-3 border-l-2 border-surface-300">
                <p :id="`snapshot-label-${run.id}`">Snapshot: {{statuses[run.snapshot.status]??run.snapshot.status}} · {{run.snapshot.done}} / {{run.snapshot.total}} zadań odczytu i weryfikacji</p>
                <progress :value="run.snapshot.done" :max="Math.max(1,run.snapshot.total)" :aria-labelledby="`snapshot-label-${run.id}`" class="audit-progress w-full h-3">{{run.snapshot.done}} / {{run.snapshot.total}}</progress>
                <p v-if="run.snapshot.error">{{run.snapshot.error}}</p>
            </div>
            <Button v-if="run.status==='failed'||run.snapshot?.status==='failed'" label="Wznów nieukończone zadania" icon="pi pi-refresh" :loading="form.processing" @click="form.post(route('quest-audit-batches.resume',{batch:run.id}),{preserveScroll:true})" />
            <details><summary class="cursor-pointer font-semibold">Etapy, checkpointy i błędy</summary>
                <p class="text-xs break-all">Uruchomienie: {{run.id}}</p>
                <ul class="list-disc pl-6"><li v-for="task in [...run.tasks,...(run.snapshot?.tasks??[])]" :key="task.id" class="my-2 break-words">
                    <strong>{{task.task_key}}</strong>: {{statuses[task.status]??task.status}}
                    <span v-if="task.cursor?.rows!==undefined"> · rekordów: {{task.cursor.rows}}</span>
                    <span v-if="task.cursor?.processed_states!==undefined"> · zbadanych stanów: {{task.cursor.processed_states}} / dotąd znalezionych: {{task.cursor.queued_states}}</span>
                    <p v-if="task.error" class="text-red-600">{{task.error}}</p>
                </li></ul>
                <p v-if="(run.tasks_hidden??0)+(run.snapshot?.tasks_hidden??0)>0" class="text-sm">Pokazano pierwsze zadania (najpierw błędy i trwające). Pozostałe ukończone/oczekujące: {{(run.tasks_hidden??0)+(run.snapshot?.tasks_hidden??0)}}.</p>
            </details>
        </article>
        <p v-if="Object.keys(form.errors).length" role="alert">{{Object.values(form.errors).join(' ')}}</p>
    </section>
</template>
<style scoped>
.audit-progress { accent-color:#047857; }
@supports not (accent-color:#047857) {
    .audit-progress { appearance:none;border:0;background:#cbd5e1;border-radius:4px; }
    .audit-progress::-webkit-progress-bar { background:#cbd5e1;border-radius:4px; }
    .audit-progress::-webkit-progress-value { background:#047857;border-radius:4px; }
    .audit-progress::-moz-progress-bar { background:#047857;border-radius:4px; }
}
</style>
