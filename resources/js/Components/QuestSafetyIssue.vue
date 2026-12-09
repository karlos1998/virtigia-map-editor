<script setup lang="ts">
import { ref } from 'vue';
import { Link,useForm } from '@inertiajs/vue3';
import { route } from 'ziggy-js';
import type { SafetyIssue,SafetyMap } from '@/Resources/QuestSafety.resource';
import QuestSafetyMap from '@/Components/QuestSafetyMap.vue';
const props=defineProps<{issue:SafetyIssue;maps?:Record<number,SafetyMap>;dialogId?:number}>();
const emit=defineEmits<{focusNode:[id:number]}>();
const statuses=[{label:'Nowe',value:'new'},{label:'Potwierdzone przez administratora',value:'confirmed'},{label:'Świadomy wyjątek',value:'intentional'},{label:'Fałszywy alarm',value:'false_positive'}];
const form=useForm({status:props.issue.status,note:''});
const repair=useForm({});
const expanded=ref(false);
const statusLabels:Record<string,string>={new:'Nowe',confirmed:'Potwierdzone',intentional:'Świadomy wyjątek',false_positive:'Fałszywy alarm',resolved:'Naprawione'};
const eventLabels:Record<string,string>={choose:'Wybór odpowiedzi',node:'Wypowiedź NPC',edge:'Przejście w dialogu',visit:'Dojście do NPC',interrupt:'Przerwanie rozmowy',respawn:'Odrodzenie',battle_loss:'Przegrana walka',battle_win:'Wygrana walka',loot_rejected_or_unassigned:'Nieodebrany lub nieprzydzielony łup',farm_loot:'Zdobycie łupu',buy:'Zakup',death:'Śmierć',destroy_item:'Utrata przedmiotu',auto_progress:'Wykonanie automatycznego celu etapu',daily_reset:'Przejście następnego dnia',gather:'Podniesienie przedmiotu',death_on_route:'Śmierć podczas podróży',leave_through_directed_passage:'Wyjście przejściem jednokierunkowym',use_teleport_item:'Użycie przedmiotu teleportującego',external_teleport:'Wyjście zwojem zdobytym wcześniej',answer_timeout:'Upłynął czas na odpowiedź',close_deposit:'Zamknięcie depozytu',store_in_deposit:'Odłożenie do depozytu',take_from_deposit:'Odbiór z depozytu',lose_item:'Utrata przedmiotu'};
const point=(p:any)=>p?`mapa #${p.map_id}, (${p.x}, ${p.y})`:'';
const describe=(entry:Record<string,any>):string=>{
    if(entry.label||entry.text){return String(entry.label??entry.text);}
    if(entry.type==='visit'){return `NPC #${entry.npc_id}: ${point(entry.from)} → ${point(entry.to)}`;}
    if(entry.to||entry.position){return point(entry.to??entry.position);}
    if(entry.item_id){return `Przedmiot #${entry.item_id}${entry.quantity?`, ilość: ${entry.quantity}`:''}`;}
    if(entry.type==='answer_timeout'){return `${entry.seconds} s · ${entry.action}`;}
    if(entry.node_id||entry.target_node_id){return `Węzeł #${entry.node_id??entry.target_node_id}`;}
    if(entry.npc_id){return `NPC #${entry.npc_id}`;}
    return '';
};
</script>
<template>
    <article class="rounded-lg border border-surface-300 p-4 dark:border-surface-600 flex flex-col gap-3">
        <div class="flex flex-wrap gap-2 items-center">
            <Tag :severity="issue.certainty==='confirmed_in_model'?'danger':'warn'" :value="issue.certainty==='confirmed_in_model'?'Potwierdzone w modelu':'Podejrzenie'" />
            <Tag severity="secondary" :value="statusLabels[issue.status]??issue.status" />
            <h3 class="font-semibold">{{issue.payload.title}}</h3>
        </div>
        <p>{{issue.payload.message}}</p>
        <p class="text-sm">Quest #{{issue.quest_id}} · Etap {{issue.payload.step_id??'—'}} · Dialog {{issue.dialog_id??'—'}} · Węzeł {{issue.payload.node_id??'—'}} · {{issue.code}}</p>
        <p v-if="issue.payload.suggestion" class="text-sm">{{issue.payload.suggestion}}</p>
        <div class="flex flex-wrap gap-2">
            <Button v-if="issue.is_present" label="Rozwiąż problem" icon="pi pi-wrench" size="small" :loading="repair.processing" @click="repair.post(route('quest-repairs.store',{issue:issue.id}))" />
            <Link :href="route('quests.show',{quest:issue.quest_id})"><Button label="Otwórz quest" text size="small" /></Link>
            <Button v-if="dialogId===issue.dialog_id&&issue.payload.node_id" label="Pokaż węzeł" text size="small" @click="emit('focusNode',issue.payload.node_id)" />
            <Link v-else-if="issue.dialog_id" :href="route('dialogs.show',{dialog:issue.dialog_id})"><Button label="Otwórz dialog" text size="small" /></Link>
        </div>
        <p v-if="Object.keys(repair.errors).length" role="alert">{{Object.values(repair.errors).join(' ')}}</p>
        <details @toggle="expanded=($event.target as HTMLDetailsElement).open">
            <summary class="cursor-pointer font-semibold">Scenariusz, droga i stan gracza</summary>
            <div v-if="expanded" class="flex flex-col gap-4 pt-3">
                <div v-if="issue.payload.before&&issue.payload.after" class="grid gap-3 md:grid-cols-2">
                    <div><h4 class="font-semibold">Przed zdarzeniem</h4><pre class="overflow-auto text-xs">{{JSON.stringify(issue.payload.before,null,2)}}</pre></div>
                    <div><h4 class="font-semibold">Po zdarzeniu</h4><pre class="overflow-auto text-xs">{{JSON.stringify(issue.payload.after,null,2)}}</pre></div>
                </div>
                <ol class="list-decimal pl-6 flex flex-col gap-2">
                    <li v-for="(entry,index) in issue.payload.trace" :key="index" class="text-sm break-words"><strong>{{eventLabels[String(entry.type)]??entry.type}}</strong>: {{describe(entry)}}<details><summary class="cursor-pointer text-xs">Dane techniczne zdarzenia</summary><pre class="overflow-auto text-xs">{{JSON.stringify(entry,null,2)}}</pre></details></li>
                </ol>
                <div v-for="diagnostic in issue.payload.return_diagnostics??[]" :key="`${diagnostic.npc_id}-${diagnostic.target.map_id}`" class="flex flex-col gap-2">
                    <p><strong>{{diagnostic.name}}</strong> (#{{diagnostic.npc_id}}), mapa #{{diagnostic.target.map_id}}, ({{diagnostic.target.x}},{{diagnostic.target.y}}): {{diagnostic.route.status}}</p>
                    <p v-if="Object.keys(diagnostic.blocking_npcs).length">Blokują: {{Object.entries(diagnostic.blocking_npcs).map(([id,name])=>`${name} (#${id})`).join(', ')}}</p>
                    <p v-if="diagnostic.path_ignoring_npcs.length" class="text-sm">Zielona linia poniżej pomija NPC — pokazuje, w którym miejscu droga przecina blokującego strażnika. Nie jest potwierdzeniem dostępnej trasy.</p>
                    <QuestSafetyMap v-if="maps?.[diagnostic.target.map_id]" :map="maps[diagnostic.target.map_id]" :start="diagnostic.entry" :goal="diagnostic.target" :path="diagnostic.path_ignoring_npcs" />
                </div>
                <div v-if="issue.payload.assumptions.length"><h4 class="font-semibold">Założenia i nierozstrzygnięte mechaniki</h4><ul class="list-disc pl-6"><li v-for="assumption in issue.payload.assumptions" :key="assumption">{{assumption}}</li></ul></div>
                <p class="text-sm">Pierwsze wykrycie: {{issue.first_seen_at}} · Ostatnie potwierdzenie przez analizator: {{issue.last_seen_at}}</p>
            </div>
        </details>
        <details>
            <summary class="cursor-pointer font-semibold">Ocena administratora i historia</summary>
            <form class="flex flex-col gap-3 pt-3" @submit.prevent="form.patch(route('quest-safety.issues.update',{issue:issue.id}),{preserveScroll:true})">
                <label :for="`safety-status-${issue.id}`">Ocena zgłoszenia</label>
                <Select :input-id="`safety-status-${issue.id}`" v-model="form.status" :options="statuses" option-label="label" option-value="value" />
                <label :for="`safety-note-${issue.id}`">Uzasadnienie</label>
                <Textarea :id="`safety-note-${issue.id}`" v-model="form.note" rows="3" maxlength="5000" />
                <Button type="submit" label="Zapisz ocenę" :loading="form.processing" />
                <p v-if="Object.keys(form.errors).length" role="alert">{{Object.values(form.errors).join(' ')}}</p>
            </form>
            <ol class="list-decimal pl-6"><li v-for="(event,index) in issue.history??[]" :key="index">{{event.created_at}}: {{event.from_status?statusLabels[event.from_status]:'—'}} → {{statusLabels[event.to_status]}} · {{event.note}}</li></ol>
        </details>
    </article>
</template>
