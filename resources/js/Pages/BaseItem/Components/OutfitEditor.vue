<script setup lang="ts">
import { ref, computed, watch } from 'vue';
import InputNumber from 'primevue/inputnumber';
import InputText from 'primevue/inputtext';
import Button from 'primevue/button';
import OutfitBrowserDialog from './OutfitBrowserDialog.vue';
import OutfitUploadDialog from './OutfitUploadDialog.vue';
import axios from 'axios';
import { route } from 'ziggy-js';

// Props to receive and update attributes object directly
const props = defineProps<{
    attributes: any;
    outfitUrl?: string | null;
}>();

const emit = defineEmits<{
    'update:attributes': [attributes: any];
    preview: [outfit: { src: string; url: string }];
}>();

const uploadDialog = ref<InstanceType<typeof OutfitUploadDialog>>();
const uploadStatus = ref('');
const selectedUpload = ref<{ src: string; url: string }>();

// Local state for outfit fields
const useOutfitTime = ref<number>(0);
const useOutfitSrc = ref<string>('');
const cooldownTime = ref<number | null>(null);

// Browser dialog state
const showBrowserDialog = ref(false);

// Initialize values from existing attributes
const initializeFromAttributes = () => {
    const useOutfit = props.attributes?.useOutfit;
    if (useOutfit && typeof useOutfit === 'object') {
        useOutfitTime.value = useOutfit.time ?? 0;
        useOutfitSrc.value = useOutfit.src ?? '';
    } else {
        useOutfitTime.value = 0;
        useOutfitSrc.value = '';
    }

    // Initialize cooldownTime from attributes (stored as array [number])
    const cooldown = props.attributes?.cooldownTime;
    if (cooldown && Array.isArray(cooldown) && cooldown.length > 0) {
        cooldownTime.value = cooldown[0] ?? null;
    } else {
        cooldownTime.value = null;
    }
};

// Initialize on mount
initializeFromAttributes();

// Watch for external changes to attributes
watch(() => props.attributes, () => {
    initializeFromAttributes();
}, { deep: true });

// Check if outfit is configured
const hasOutfit = computed(() => {
    return useOutfitSrc.value !== '' || useOutfitTime.value > 0;
});

// Validate outfit configuration
const isValid = computed(() => {
    // If outfit src is provided, it's valid
    if (useOutfitSrc.value && useOutfitSrc.value.trim() !== '') {
        return true;
    }
    // If no outfit src but no outfit data at all, it's also valid (empty state)
    if (!hasOutfit.value) {
        return true;
    }
    return false;
});

// Auto-save when outfit fields change
watch([useOutfitTime, useOutfitSrc, cooldownTime], () => {
    const updatedAttributes = { ...props.attributes };

    // Handle useOutfit
    if (useOutfitSrc.value && useOutfitSrc.value.trim() !== '') {
        updatedAttributes.useOutfit = {
            time: useOutfitTime.value,
            src: useOutfitSrc.value.trim()
        };
    } else {
        delete updatedAttributes.useOutfit;
    }

    // Handle cooldownTime (stored as array [number])
    if (typeof cooldownTime.value === 'number' && cooldownTime.value > 0) {
        updatedAttributes.cooldownTime = [cooldownTime.value];
    } else {
        // Don't delete cooldownTime if it exists elsewhere (e.g., from teleport)
        // Only delete if we're managing it here and it's null/0
        if (cooldownTime.value === null || cooldownTime.value === 0) {
            delete updatedAttributes.cooldownTime;
        }
    }

    emit('update:attributes', updatedAttributes);
});

// Remove outfit configuration
const removeOutfit = () => {
    const updatedAttributes = { ...props.attributes };
    delete updatedAttributes.useOutfit;
    delete updatedAttributes.cooldownTime;

    emit('update:attributes', updatedAttributes);

    // Clear local state
    useOutfitTime.value = 0;
    useOutfitSrc.value = '';
    cooldownTime.value = null;
};

const savedOutfitSrc = props.attributes?.useOutfit?.src;
const previewImageSrc = ref('');
const previewError = ref(false);

watch(useOutfitSrc, async (value, _previous, onCleanup) => {
    const src = value.trim();
    const controller = new AbortController();
    onCleanup(() => controller.abort());
    previewImageSrc.value = '';
    previewError.value = false;

    if (!src) {
        return;
    }

    const knownUrl = selectedUpload.value?.src === src
        ? selectedUpload.value.url
        : src === savedOutfitSrc ? props.outfitUrl : null;

    if (knownUrl) {
        previewImageSrc.value = knownUrl;
        emit('preview', { src, url: knownUrl });
        return;
    }

    try {
        const { data } = await axios.get<{ url: string }>(route('assets.sign-url', {
            path: `img/outfits/${src}`,
        }), { signal: controller.signal });

        if (!controller.signal.aborted) {
            previewImageSrc.value = data.url;
            emit('preview', { src, url: data.url });
        }
    } catch {
        if (!controller.signal.aborted) {
            previewError.value = true;
        }
    }
}, { immediate: true });

function selectUploadedOutfit(outfit: { src: string; url: string }) {
    selectedUpload.value = outfit;
    if (!useOutfitSrc.value && cooldownTime.value === null) {
        cooldownTime.value = 2;
    }
    useOutfitSrc.value = outfit.src;
    uploadStatus.value = 'Strój został przesłany i wybrany.';
}

function setUses(value: number | null) {
    const attributes = { ...props.attributes };
    if (value === null) {
        delete attributes.quantity;
        delete attributes.maxQuantity;
    } else {
        attributes.quantity = value;
    }
    emit('update:attributes', attributes);
}

// Open browser dialog
const openBrowser = () => {
    showBrowserDialog.value = true;
};

// Handle outfit selection from dialog
const handleOutfitSelected = (relativePath: string) => {
    useOutfitSrc.value = relativePath;
};
</script>

<template>
    <div>
        <h3 class="text-xl font-bold mb-4">Edytor Stroju (Outfit)</h3>

        <div class="mb-4">
            <p class="text-muted-color mb-4">
                Skonfiguruj strój dla tego przedmiotu. Strój określa wygląd gracza po użyciu przedmiotu.
            </p>
        </div>

        <!-- Current outfit status -->
        <div v-if="hasOutfit" class="mb-4 p-3 bg-green-50 dark:bg-green-950 border border-green-200 dark:border-green-800 rounded">
            <div class="flex items-center justify-between mb-2">
                <span class="font-semibold text-green-700 dark:text-green-300">
                    <i class="pi pi-check-circle mr-2"></i>
                    Strój jest skonfigurowany
                </span>
                <Button
                    label="Usuń strój"
                    icon="pi pi-trash"
                    severity="danger"
                    text
                    size="small"
                    @click="removeOutfit"
                />
            </div>
            <div class="text-sm text-muted-color">
                <p>Źródło grafiki: <strong>{{ useOutfitSrc || 'Nie ustawiono' }}</strong></p>
                <p>Czas trwania: <strong>{{ useOutfitTime }} min</strong></p>
                <p v-if="cooldownTime">Czas odnowienia: <strong>{{ cooldownTime }} min</strong></p>
            </div>
        </div>

        <div v-else class="mb-4 p-3 bg-blue-50 dark:bg-blue-950 border border-blue-200 dark:border-blue-800 rounded">
            <p class="text-blue-700 dark:text-blue-300">
                <i class="pi pi-info-circle mr-2"></i>
                Ten przedmiot nie ma skonfigurowanego stroju
            </p>
        </div>

        <!-- Outfit configuration -->
        <div class="space-y-4">
            <!-- Outfit source (image filename) -->
            <div class="field">
                <label for="outfitSrc" class="block font-semibold mb-2">
                    Grafika stroju <span class="text-red-500 dark:text-red-300">*</span>
                </label>
                <div class="flex flex-wrap gap-2">
                    <InputText
                        id="outfitSrc"
                        v-model="useOutfitSrc"
                        placeholder="np. grzyb.gif"
                        class="flex-1"
                    />
                    <Button
                        type="button"
                        label="Przeglądaj"
                        icon="pi pi-folder-open"
                        @click="openBrowser"
                        severity="secondary"
                    />
                    <Button type="button" label="Prześlij strój" icon="pi pi-upload" @click="uploadDialog?.open()" />
                </div>
                <p v-if="uploadStatus" role="status" class="mt-2 text-sm text-green-700 dark:text-green-300">{{ uploadStatus }}</p>
            </div>

            <!-- Preview image -->
            <div v-if="previewImageSrc && !previewError" class="field">
                <label class="block font-semibold mb-2">Podgląd:</label>
                <img
                    :src="previewImageSrc"
                    alt="Podgląd stroju"
                    class="h-auto w-auto max-h-80 max-w-full self-start rounded border border-surface object-contain [image-rendering:pixelated]"
                    @error="previewError = true"
                />
            </div>

            <p v-if="previewError" role="status" class="text-sm text-muted-color">Nie można wyświetlić grafiki stroju.</p>

            <!-- Outfit time (duration) -->
            <div class="field">
                <label for="outfitTime" class="block font-semibold mb-2">
                    Czas Trwania (minuty)
                </label>
                <InputNumber
                    v-model="useOutfitTime"
                    :min="0"
                    placeholder="Czas w minutach"
                    class="w-full"
                    :useGrouping="false"
                    suffix=" min"
                />
                <small class="text-muted-color">Czas przez który strój jest aktywny (0 = permanentny)</small>
            </div>

            <!-- Cooldown time -->
            <div class="field">
                <label for="cooldownTime" class="block font-semibold mb-2">
                    Czas Odnowienia (opcjonalny)
                </label>
                <InputNumber
                    v-model="cooldownTime"
                    :min="0"
                    placeholder="Czas w minutach"
                    class="w-full"
                    :useGrouping="false"
                    suffix=" min"
                />
                <small class="text-muted-color">Czas w minutach przed ponownym użyciem stroju</small>
            </div>

            <div class="field">
                <label for="outfitUses" class="mb-2 block font-semibold">Liczba użyć</label>
                <InputNumber
                    input-id="outfitUses"
                    :model-value="attributes?.quantity ?? null"
                    :min="1"
                    :max="2147483647"
                    :use-grouping="false"
                    placeholder="Bez limitu"
                    class="w-full"
                    @update:model-value="setUses"
                />
                <small class="text-muted-color">Puste pole oznacza nieograniczoną liczbę użyć.</small>
            </div>
        </div>

        <!-- Validation message -->
        <div v-if="!isValid" class="mt-3 p-3 bg-red-50 dark:bg-red-950 border border-red-200 dark:border-red-800 rounded">
            <p class="text-red-700 dark:text-red-300 text-sm">
                <i class="pi pi-exclamation-triangle mr-2"></i>
                Wypełnij wymagane pole: Źródło Grafiki
            </p>
        </div>

        <!-- Success message -->
        <div v-if="isValid && hasOutfit" class="mt-3 p-3 bg-green-50 dark:bg-green-950 border border-green-200 dark:border-green-800 rounded">
            <p class="text-green-700 dark:text-green-300 text-sm">
                <i class="pi pi-check-circle mr-2"></i>
                Strój jest poprawnie skonfigurowany. Pamiętaj aby zapisać zmiany głównym przyciskiem "Zapisz" na górze
                strony.
            </p>
        </div>

        <!-- Browser Dialog Component -->
        <OutfitUploadDialog ref="uploadDialog" @uploaded="selectUploadedOutfit" />
        <OutfitBrowserDialog
            v-model:visible="showBrowserDialog"
            @select="handleOutfitSelected"
        />
    </div>
</template>

<style scoped>
.field {
    display: flex;
    flex-direction: column;
}
</style>
