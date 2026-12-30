<script setup lang="ts">
import { router, useForm } from '@inertiajs/vue3';
import { route } from 'ziggy-js';
const form = useForm({});
</script>

<template>
    <div class="flex flex-wrap items-center gap-2">
        <Button label="Zleć analizę wymian w świecie" icon="pi pi-search" severity="secondary" :loading="form.processing"
                @click="form.post(route('dialog-integrity.refresh'), { preserveScroll: true })" />
        <Button label="Odśwież wyniki" icon="pi pi-refresh" severity="secondary" text @click="router.reload({ preserveScroll: true })" />
        <span v-if="form.wasSuccessful" role="status" class="text-sm">Zlecono analizę wymian. Odśwież listę po zakończeniu zadania w kolejce.</span>
    </div>
</template>
