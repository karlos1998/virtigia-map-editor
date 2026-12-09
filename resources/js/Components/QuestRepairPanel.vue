<script setup lang="ts">
import {computed,watch} from 'vue';
import {Link,router,useForm} from '@inertiajs/vue3';
import {route} from 'ziggy-js';
import type {RepairPlanView} from '@/Resources/QuestRepairPlan.resource';
import QuestAuditProgress from '@/Components/QuestAuditProgress.vue';
const props=defineProps<RepairPlanView>();
const form=useForm({revision:props.plan.revision,selected:props.plan.selected??props.plan.groups.filter(g=>g.operations.length).map(g=>g.id),accept_uncertainty:false,note:'',apply_confirmed:false});
const labels:Record<string,string>={draft:'Wybór pakietów',testing:'Trwa symulacja',review:'Ocena symulacji',approved:'Zatwierdzony szkic',applied:'Zastosowano — oczekuje na audyt',reverted:'Cofnięto zastosowane zmiany',failed:'Symulacja nieukończona'};
const events:Record<string,string>={created:'Utworzono plan',revised:'Zmieniono propozycje',simulation_requested:'Zlecono symulację',simulated:'Zakończono symulację',simulation_failed:'Symulacja nieukończona',approved:'Zatwierdzono wybór',approval_revoked:'Wycofano akceptację',applied:'Zastosowano szkic',reverted:'Cofnięto szkic'};
const editable=computed(()=>['draft','review','failed'].includes(props.plan.status));
const matchesSimulation=computed(()=>JSON.stringify([...form.selected].sort())===JSON.stringify([...(props.plan.selected??[])].sort()));
const selectionErrors=computed(()=>props.plan.groups.filter(g=>form.selected.includes(g.id)).flatMap(g=>[
    ...g.depends_on.filter(id=>!form.selected.includes(id)).map(id=>`${g.title}: wymaga pakietu ${id}`),
    ...g.exclusive_with.filter(id=>form.selected.includes(id)).map(id=>`${g.title}: wyklucza pakiet ${id}`)
]));
watch(()=>props.plan.revision,()=>{form.revision=props.plan.revision;form.selected=props.plan.selected??props.plan.groups.filter(g=>g.operations.length).map(g=>g.id);form.accept_uncertainty=false;form.apply_confirmed=false;});
const post=(name:string)=>form.post(route(name,{plan:props.plan.id}),{preserveScroll:true});
</script>
<template>
    <section aria-label="Plan naprawy questa">
        <main class="flex flex-col gap-5">
            <div v-if="batch" class="card"><QuestAuditProgress :batches="[batch]" /></div>
            <section class="card flex flex-col gap-3">
                <h1 class="text-2xl font-bold">{{plan.title}}</h1>
                <p>Plan #{{plan.id}} · {{plan.world}} · Quest #{{plan.quest_id}} · Wersja {{plan.revision}} · <strong>{{labels[plan.status]??plan.status}}</strong></p>
                <p>Wybierz spójne pakiety → sprawdź symulację → zatwierdź szkic → zastosuj. Samo przygotowanie i zatwierdzenie planu nie zmienia gry.</p>
                <div class="flex flex-wrap gap-3"><Link :href="route('quests.show',{quest:plan.quest_id})">Otwórz quest</Link><Link :href="route('quest-safety.index',{issue_id:plan.issue_id})">Otwórz zgłoszenie</Link><Button text label="Odśwież stan" icon="pi pi-refresh" @click="router.reload({preserveScroll:true})" /></div>
                <Message v-if="!fresh&&plan.status!=='applied'" severity="warn" :closable="false">Dane lub konfiguracja zmieniły się. Najpierw wykonaj ponowny audyt i przygotuj nowy plan. Zastosowanie starej wersji jest blokowane również na serwerze.</Message>
                <p v-if="issue">{{issue.message}}</p>
                <details v-if="issue"><summary class="cursor-pointer font-semibold">Scenariusz zgłoszenia i założenia</summary><pre class="overflow-auto text-xs">{{JSON.stringify({trace:issue.trace,assumptions:issue.assumptions},null,2)}}</pre></details>
                <Message v-if="Object.keys(form.errors).length" severity="error" :closable="false"><span role="alert">{{Object.values(form.errors).join(' ')}}</span></Message>
            </section>
            <section class="card flex flex-col gap-4">
                <h2 class="text-xl font-semibold">Pakiety proponowanych zmian</h2>
                <p>Pakiet jest niepodzielny. Zależne pakiety trzeba wybrać razem; alternatyw wykluczających się nie można połączyć. Rozwinięcie planu przez AI: podaj mu ID tego planu i użyj MCP <code>get_quest_repair_plan</code> oraz <code>draft_quest_repair_plan</code>.</p>
                <fieldset :disabled="!editable||form.processing" class="flex flex-col gap-4">
                    <legend class="sr-only">Wybierz pakiety do symulacji</legend>
                    <article v-for="group in plan.groups" :key="group.id" class="rounded-lg border border-surface-300 p-4 dark:border-surface-600 flex flex-col gap-2">
                        <label class="inline-flex min-h-11 items-center gap-3 cursor-pointer">
                            <input type="checkbox" v-model="form.selected" :value="group.id" :disabled="!group.operations.length" class="h-5 w-5 shrink-0 accent-emerald-700 disabled:opacity-50 disabled:cursor-not-allowed" />
                            <span class="font-semibold">{{group.title}} <small>({{group.id}})</small></span>
                        </label>
                        <p>{{group.rationale}}</p><p><strong>Oczekiwany efekt:</strong> {{group.expected_effect}}</p>
                        <p v-if="group.depends_on.length">Wymaga: {{group.depends_on.join(', ')}}</p><p v-if="group.exclusive_with.length">Wyklucza: {{group.exclusive_with.join(', ')}}</p>
                        <ul v-if="group.risks.length" class="list-disc pl-6"><li v-for="risk in group.risks" :key="risk">{{risk}}</li></ul>
                        <div v-if="!group.operations.length"><strong>Do ręcznego opracowania — brak gotowych operacji:</strong><ol class="list-decimal pl-6"><li v-for="instruction in group.manual_instructions" :key="instruction">{{instruction}}</li></ol></div>
                        <details v-else><summary class="cursor-pointer">Dokładne operacje szkicu</summary><pre class="overflow-auto text-xs">{{JSON.stringify(group.operations,null,2)}}</pre></details>
                    </article>
                </fieldset>
                <ul v-if="selectionErrors.length" role="alert" class="list-disc pl-6 text-red-600"><li v-for="error in selectionErrors" :key="error">{{error}}</li></ul>
                <Button v-if="editable" label="Symuluj wybrane pakiety" icon="pi pi-play" :disabled="!fresh||!form.selected.length||!!selectionErrors.length" :loading="form.processing" @click="post('quest-repairs.simulate')" />
                <p v-if="plan.status==='testing'" role="status">Analiza działa w kolejce. Odśwież stan po jej zakończeniu. Możesz w tym czasie opuścić tę stronę.</p>
            </section>
            <section v-if="plan.simulation" class="card flex flex-col gap-4">
                <h2 class="text-xl font-semibold">Wynik symulacji wybranego wariantu</h2>
                <p class="text-sm">Identyfikatory nowych węzłów i opcji w symulacji są robocze. Zastosowanie nada im rzeczywiste ID.</p>
                <Message v-if="plan.simulation.error" severity="error" :closable="false">{{plan.simulation.error}}</Message>
                <Message v-else :severity="plan.simulation.ready?'info':'error'" :closable="false">{{plan.simulation.ready?'Wariant gotowy do oceny. Sprawdź ograniczenia oraz różnice przed akceptacją.':'Wariant nie jest gotowy do zatwierdzenia: brak zmian albo pojawiły się nowe potwierdzone blokady.'}}</Message>
                <p v-if="!matchesSimulation" role="status">Zmieniono wybór pakietów. Przed akceptacją wykonaj nową symulację.</p>
                <p v-if="plan.simulation.unchecked_quest_ids?.length">Nieprzeanalizowane questy współdzielące dialogi (limit kosztu): {{plan.simulation.unchecked_quest_ids.join(', ')}}. Wymagają osobnego sprawdzenia.</p>
                <article v-for="comparison in plan.simulation.comparison??[]" :key="comparison.quest_id" class="rounded border border-surface-300 p-3 dark:border-surface-600 flex flex-col gap-2">
                    <h3 class="font-semibold">Quest #{{comparison.quest_id}}</h3>
                    <p>Zgłoszeń przed: {{comparison.before.issues.length}} · Po: {{comparison.after.issues.length}} · Nowych: {{comparison.introduced.length}}</p>
                    <p>Analiza przed: {{comparison.before.complete?'pełna w modelu':'z ograniczeniami'}} · Po: {{comparison.after.complete?'pełna w modelu':'z ograniczeniami'}}</p>
                    <p v-if="comparison.quest_id===plan.quest_id">Zgłoszony problem: {{!comparison.target_before?'nie został odtworzony w analizie bazowej':comparison.target_after?'nadal występuje w badanym wariancie':'nie został ponownie odtworzony po proponowanej zmianie'}}.</p>
                    <p>Osiągniętych zakończeń po zmianie: {{comparison.after.metrics.finishing_states??0}}</p>
                    <details><summary class="cursor-pointer">Wykryte problemy i ograniczenia obu analiz</summary><pre class="overflow-auto text-xs">{{JSON.stringify(comparison,null,2)}}</pre></details>
                </article>
                <details v-if="plan.simulation.changes?.length"><summary class="cursor-pointer font-semibold">Podgląd wszystkich zmian przed / po</summary><div v-for="(change,index) in plan.simulation.changes" :key="index" class="my-3"><h3 class="font-semibold">{{change.entity}} #{{change.id}} · {{change.field}}</h3><div class="grid gap-3 md:grid-cols-2"><div><strong>Przed</strong><pre class="overflow-auto text-xs">{{JSON.stringify(change.before,null,2)}}</pre></div><div><strong>Po</strong><pre class="overflow-auto text-xs">{{JSON.stringify(change.after,null,2)}}</pre></div></div></div></details>
                <form v-if="plan.status==='review'&&plan.simulation.ready" class="flex flex-col gap-3" @submit.prevent="post('quest-repairs.approve')">
                    <label v-if="plan.simulation.needs_ack" class="inline-flex min-h-11 items-center gap-3"><input type="checkbox" v-model="form.accept_uncertainty" class="h-5 w-5" /><span>Zapoznałem się z ograniczeniami, nieprzeanalizowanymi questami i ewentualnie pozostającym problemem.</span></label>
                    <label for="repair-note">Uzasadnienie akceptacji {{plan.simulation.needs_ack?'(wymagane)':'(opcjonalne)'}}</label><Textarea id="repair-note" v-model="form.note" rows="3" maxlength="5000" :required="plan.simulation.needs_ack" />
                    <Button type="submit" label="Zatwierdź wybór i utwórz szkic zmian" :disabled="!fresh||!matchesSimulation||(plan.simulation.needs_ack&&(!form.accept_uncertainty||!form.note.trim()))" :loading="form.processing" />
                </form>
            </section>
            <section v-if="changeSet" class="card flex flex-col gap-3">
                <h2 class="text-xl font-semibold">Zatwierdzony szkic</h2><p>{{changeSet.id}} · Status: {{changeSet.status}}</p>
                <Link :href="route('ai-change-sets.show',{aiChangeSet:changeSet.id})">Otwórz szkic i podgląd cofnięcia</Link>
                <p v-if="plan.approval_note">Uzasadnienie: {{plan.approval_note}}</p>
                <template v-if="plan.status==='approved'&&changeSet.status==='draft'">
                    <label class="inline-flex min-h-11 items-center gap-3"><input type="checkbox" v-model="form.apply_confirmed" class="h-5 w-5" /><span>Potwierdzam zastosowanie wybranych i sprawdzonych zmian w świecie {{plan.world}}.</span></label>
                    <div class="flex flex-wrap gap-3"><Button label="Zastosuj zatwierdzony szkic" :disabled="!fresh||!form.apply_confirmed" :loading="form.processing" @click="post('quest-repairs.apply')" /><Button label="Wycofaj akceptację i wróć do planu" severity="secondary" :loading="form.processing" @click="post('quest-repairs.revoke')" /></div>
                </template>
                <p v-if="changeSet.status==='applied'">Zmiany są zastosowane. Stan zgłoszenia potwierdzi osobny audyt — samo zastosowanie planu nie oznacza naprawienia wszystkich problemów. Cofnięcie korzysta z istniejących snapshotów szkicu.</p>
            </section>
            <section class="card"><details><summary class="cursor-pointer font-semibold">Historia planu</summary><ol class="list-decimal pl-6"><li v-for="event in history" :key="event.id">{{event.created_at}} · {{events[event.event]??event.event}} · wersja {{event.revision}}<details><summary class="cursor-pointer text-xs">Szczegóły zdarzenia</summary><pre class="overflow-auto text-xs">{{JSON.stringify(event.payload,null,2)}}</pre></details></li></ol></details></section>
        </main>
    </section>
</template>
