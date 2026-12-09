<script setup lang="ts">
import { computed } from 'vue';
import type { SafetyMap, SafetyPoint } from '@/Resources/QuestSafety.resource';
const props=defineProps<{map:SafetyMap;start?:SafetyPoint|null;goal?:SafetyPoint|null;path?:{x:number;y:number}[]}>();
const walls=computed(()=>{
    let d='';
    for(let y=0;y<props.map.height;y++){
        for(let x=0;x<props.map.width;x++){
            if(props.map.collision[y*props.map.width+x]!=='1')continue;
            const start=x;
            while(x+1<props.map.width&&props.map.collision[y*props.map.width+x+1]==='1')x++;
            d+=`M${start} ${y}h${x-start+1}v1h-${x-start+1}z`;
        }
    }
    return d;
});
const line=computed(()=>props.path?.map(p=>`${p.x+.5},${p.y+.5}`).join(' ')??'');
</script>
<template>
    <figure class="flex flex-col gap-2">
        <figcaption class="font-semibold">{{map.name}} (#{{map.id}}) — siatka zapisana w raporcie</figcaption>
        <div class="overflow-auto rounded border border-surface-300 dark:border-surface-600" tabindex="0" role="region" :aria-label="`Siatka kolizji ${map.name}`">
            <svg :viewBox="`0 0 ${map.width} ${map.height}`" role="img" :aria-label="`Kolizje, NPC i droga na mapie ${map.name}`" class="block w-full bg-slate-100" style="min-width:320px;max-height:500px;aspect-ratio:auto">
                <path :d="walls" fill="#475569" />
                <rect v-for="npc in map.npcs.filter(n=>n.type!==4)" :key="npc.id" :x="npc.x+.1" :y="npc.y+.1" width=".8" height=".8" :fill="npc.category==='MOB'?'#ca8a04':'#dc2626'"><title>{{npc.name}} #{{npc.id}} ({{npc.x}},{{npc.y}})</title></rect>
                <polyline v-if="line" :points="line" fill="none" stroke="#16a34a" stroke-width=".22" />
                <circle v-if="start" :cx="start.x+.5" :cy="start.y+.5" r=".35" fill="#2563eb"><title>Początek ({{start.x}},{{start.y}})</title></circle>
                <circle v-if="goal" :cx="goal.x+.5" :cy="goal.y+.5" r=".38" fill="#f97316"><title>Cel ({{goal.x}},{{goal.y}})</title></circle>
            </svg>
        </div>
        <p class="text-sm">Szare: kolizje · Czerwone: NPC · Żółte: moby · Niebieskie: początek · Pomarańczowe: cel · Zielone: pokazana droga.</p>
    </figure>
</template>
