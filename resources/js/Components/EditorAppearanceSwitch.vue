<script setup lang="ts">
import { computed } from 'vue';
import { useForm, usePage } from '@inertiajs/vue3';
import { route } from 'ziggy-js';

type Appearance = 'classic' | 'modern';

const page = usePage<{ auth: { appearance: Appearance } }>();
const current = computed(() => page.props.auth.appearance);
const form = useForm<{ appearance: Appearance }>({ appearance: current.value });
const options: { value: Appearance; label: string; description: string }[] = [
    { value: 'classic', label: 'Classic', description: 'Dotychczasowy układ z menu bocznym i dotychczasowym edytorem dialogów.' },
    { value: 'modern', label: 'Modern', description: 'Styl Margatron Modern z nowym edytorem dialogów i mapy.' },
];

const choose = (appearance: Appearance): void => {
    if (appearance === current.value || form.processing) {
        return;
    }

    form.appearance = appearance;
    form.patch(route('profile.appearance.update'));
};
</script>

<template>
    <section class="card" aria-labelledby="editor-appearance-title">
        <h2 id="editor-appearance-title" class="mb-1 text-xl font-semibold">Wygląd edytora</h2>
        <p class="mb-4 text-muted-color">Wybór zapisuje się na Twoim koncie. Możesz go zmienić w każdej chwili, dane są te same w obu wyglądach.</p>
        <div class="grid gap-3 md:grid-cols-2" role="radiogroup" aria-labelledby="editor-appearance-title">
            <button
                v-for="option in options"
                :key="option.value"
                type="button"
                role="radio"
                :aria-checked="option.value === current"
                :disabled="form.processing"
                class="flex items-start gap-3 rounded-lg border p-4 text-left transition-colors hover:bg-emphasis"
                :class="option.value === current ? 'border-primary bg-emphasis' : 'border-surface'"
                @click="choose(option.value)"
            >
                <i class="pi mt-1" :class="form.processing && form.appearance === option.value ? 'pi-spin pi-spinner' : option.value === current ? 'pi-check-circle' : 'pi-circle'" aria-hidden="true" />
                <span>
                    <span class="block font-semibold text-color">{{ option.label }}</span>
                    <span class="block text-sm text-muted-color">{{ option.description }}</span>
                </span>
            </button>
        </div>
        <p v-if="form.errors.appearance" class="mt-3 text-red-500">{{ form.errors.appearance }}</p>
    </section>
</template>
