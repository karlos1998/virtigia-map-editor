<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { route } from 'ziggy-js';
import AppLayout from '@/layout/AppLayout.vue';

const props = defineProps<{ enabled: boolean }>();
const form = useForm({ enabled: props.enabled });

const save = (enabled: boolean): void => {
    form.enabled = enabled;
    form.patch(route('administration.quest-analysis.update'), {
        preserveScroll: true,
        onFinish: () => { form.enabled = props.enabled; },
    });
};
</script>

<template>
    <AppLayout>
        <section class="card flex max-w-2xl flex-col gap-3">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <h1 class="m-0 text-xl font-semibold">
                    <label for="quest-analysis">Analiza questów</label>
                </h1>
                <div class="flex items-center gap-3">
                    <span role="status">{{ form.processing ? 'Zapisywanie…' : enabled ? 'Włączona' : 'Wyłączona' }}</span>
                    <ToggleSwitch
                        input-id="quest-analysis"
                        :model-value="form.enabled"
                        :disabled="form.processing"
                        @update:model-value="save"
                    />
                </div>
            </div>
            <p v-if="enabled">Edytor sprawdza, czy da się ukończyć questy. Wyłączenie analizy wstrzyma zadania we wszystkich światach.</p>
            <p v-else>Zadania są wstrzymane we wszystkich światach. Autorzy map widzą komunikat zamiast wyników.</p>
            <Message v-if="form.errors.enabled" severity="error" :closable="false">{{ form.errors.enabled }}</Message>
        </section>
    </AppLayout>
</template>
