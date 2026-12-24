<script setup lang="ts">
import { computed } from 'vue';
import { useDialog } from 'primevue/usedialog';
import draggable from 'vuedraggable';
import EditDialog from '@/Pages/Dialog/Modals/EditDialog.vue';
import ActionsField from './ActionsField.vue';
import NodeButtons from './NodeButtons.vue';
import ProblemNotes from './ProblemNotes.vue';
import RouteSummary from './RouteSummary.vue';
import SaveBar from './SaveBar.vue';
import { asActions, sortOptions, type Actions, type DialogNode, type DialogOption } from './flow';
import { clone, useDialogEditor } from './useDialogEditor';
import { useDraft } from './useDraft';

const props = defineProps<{ node: DialogNode }>();
const editor = useDialogEditor();
const dialog = useDialog();
const problems = computed(() => editor.problems.value.filter(problem => problem.nodeId === props.node.id && !problem.optionId));

const { draft, dirty, save, reset } = useDraft<{ content: string; additional_actions: Actions }>(
    () => ({ content: props.node.data.content ?? '', additional_actions: asActions(props.node.data.additional_actions) }),
    value => editor.saveNode(props.node.id, value),
);

const options = computed<DialogOption[]>({
    get: () => sortOptions(props.node.data.options ?? []),
    set: value => void editor.reorderOptions(props.node.id, value.map(option => option.id)),
});

const openDetails = (): void => editor.guard(() => {
    dialog.open(EditDialog, {
        props: { header: 'Kamera, czas na odpowiedź i efekty', modal: true, style: { width: '820px', maxWidth: '95vw' } },
        data: clone({
            content: props.node.data.content ?? '', options: props.node.data.options, dialog_id: editor.dialogId, node_id: props.node.id,
            action_data: props.node.data.action_data, additional_actions: asActions(props.node.data.additional_actions),
        }),
        onClose: (result) => {
            const data = result?.data;

            if (data?.newNode) {
                editor.nodes.value.push(data.newNode);
                editor.select({ nodeId: data.newNode.id }, true);
            } else if (data?.content) {
                editor.applyNodeData(props.node.id, { content: data.content, action_data: data.action_data ?? null, additional_actions: data.additional_actions ?? {} });
            }
        },
    });
});
</script>

<template>
    <aside class="mx-paper dlg-paper">
        <h2>Kwestia NPC <small>#{{ node.id }}</small></h2>
        <textarea v-model="draft.content" maxlength="2000" rows="6" placeholder="Co mówi NPC?" aria-label="Treść kwestii" />
        <ProblemNotes :problems="problems" />
        <h3>Odpowiedzi gracza</h3>
        <draggable v-model="options" item-key="id" handle=".dlg-grip">
            <template #item="{ element }">
                <div class="dlg-answer">
                    <i class="dlg-grip pi pi-bars" title="Przeciągnij, aby zmienić kolejność" />
                    <button type="button" @click="editor.select({ nodeId: node.id, optionId: element.id })">{{ element.label }}</button>
                </div>
            </template>
        </draggable>
        <button type="button" class="plus" @click="editor.guard(() => void editor.addOption(node.id))">+ odpowiedź</button>

        <h3>Gdy gracz to zobaczy</h3>
        <ActionsField v-model="draft.additional_actions" empty="Nic dodatkowego się nie dzieje." />
        <button type="button" class="plus" @click="openDetails">Kamera, czas na odpowiedź, efekty i liczniki w treści</button>

        <h3>Jak gracz tu dojdzie</h3>
        <RouteSummary :node="node" />
        <NodeButtons :node="node" />
        <SaveBar :dirty="dirty" :save="save" :reset="reset" />
    </aside>
</template>
