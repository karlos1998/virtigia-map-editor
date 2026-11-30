<script setup lang="ts">
import { watch } from 'vue';
import { useForm, Link } from '@inertiajs/vue3';
import { route } from 'ziggy-js';
import Select from 'primevue/select';
import { MapResource } from '@/Resources/Map.resource';

const props = defineProps<{ map: MapResource; options: {id: number; label: string}[] }>();
const form = useForm({parent_map_id: props.map.parent_map_id ?? null});
watch(() => props.map.parent_map_id, value => { form.parent_map_id = value ?? null; });
const save = () => form.patch(route('maps.update.parent', props.map.id), {preserveScroll: true});
</script>

<template>
    <form class="mb-4" @submit.prevent="save">
        <label for="parent-map" class="block font-semibold mb-2">Mapa nadrzędna na powierzchni</label>
        <p v-if="map.parent_map" class="mb-2">
            <Link :href="route('maps.show', map.parent_map.id)">{{ map.parent_map.name }} [{{ map.parent_map.id }}]</Link>
        </p>
        <p v-else class="mb-2">Brak przypisanej mapy nadrzędnej.</p>
        <div class="flex items-center gap-2">
            <Select v-model="form.parent_map_id" input-id="parent-map" :options="options.filter(option => option.id !== map.id)" option-label="label" option-value="id" filter show-clear placeholder="Brak — automatyczne przypisanie" class="w-full" :disabled="form.processing" />
            <Button type="submit" label="Zapisz" :loading="form.processing" />
        </div>
        <small class="block mt-2">Brak przypisania: automat szuka mapy raz na godzinę. Wybrane przypisanie nie zostanie nadpisane.</small>
        <Message v-if="form.errors.parent_map_id" severity="error">{{ form.errors.parent_map_id }}</Message>
    </form>
</template>
