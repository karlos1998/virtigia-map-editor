<script setup lang="ts">
import { computed, ref } from 'vue';
import AdditionalActionsEditor from '@/Pages/Dialog/Componnts/AdditionalActionsEditor.vue';
import RuleChips from './RuleChips.vue';
import { asActions, type Actions } from './flow';
import { describeActions } from './rules';
import { clone, useDialogEditor } from './useDialogEditor';

defineProps<{ empty: string }>();
const model = defineModel<Actions>({ required: true });
const editor = useDialogEditor();
const visible = ref(false);
const working = ref<Actions>({});
const actionsEditor = ref<{ getPayload: () => Actions | null } | null>(null);
const chips = computed(() => describeActions(model.value, null, editor.references.value));

const open = (): void => {
    working.value = clone(asActions(model.value));
    visible.value = true;
};

const accept = (): void => {
    const payload = actionsEditor.value?.getPayload();

    if (payload) {
        model.value = clone(payload);
        visible.value = false;
    }
};
</script>

<template>
    <div>
        <RuleChips v-if="chips.length" :chips="chips" /><p v-else class="hint">{{ empty }}</p>
        <button type="button" class="plus" @click="open">{{ chips.length ? 'Zmień nagrody i skutki' : '+ nagroda lub skutek' }}</button>
        <Dialog v-model:visible="visible" modal header="Nagrody i skutki" :style="{ width: '760px', maxWidth: '95vw' }">
            <AdditionalActionsEditor ref="actionsEditor" v-model:actions="working" />
            <template #footer>
                <Button label="Anuluj" severity="secondary" @click="visible = false" />
                <Button label="Gotowe" @click="accept" />
            </template>
        </Dialog>
    </div>
</template>
