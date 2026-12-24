<script setup lang="ts">
import { onBeforeUnmount, onMounted, ref } from 'vue';

const props = defineProps<{ dirty: boolean; save: () => Promise<boolean>; reset: () => void }>();
const saving = ref(false);

const submit = async (): Promise<void> => {
    if (props.dirty && !saving.value) {
        saving.value = true;
        await props.save();
        saving.value = false;
    }
};

const onKeydown = (event: KeyboardEvent): void => {
    if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 's') {
        event.preventDefault();
        void submit();
    }
};

onMounted(() => window.addEventListener('keydown', onKeydown));
onBeforeUnmount(() => window.removeEventListener('keydown', onKeydown));
</script>

<template>
    <div v-if="dirty" class="dlg-save">
        <span>Niezapisane zmiany</span>
        <button type="button" class="mx-btn" @click="reset()">Cofnij</button>
        <button type="button" class="mx-btn green" :disabled="saving" @click="submit">{{ saving ? 'Zapisuję…' : 'Zapisz' }}</button>
    </div>
</template>
