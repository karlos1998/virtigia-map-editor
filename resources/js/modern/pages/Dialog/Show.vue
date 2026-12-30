<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, provide, ref } from 'vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { route } from 'ziggy-js';
import { useConfirm } from 'primevue/useconfirm';
import AppLayout from '@/layout/AppLayout.vue';
import DialogIntegrityPanel from '@/Components/DialogIntegrityPanel.vue';
import QuestAnalysisDisabledNotice from '@/Components/QuestAnalysisDisabledNotice.vue';
import QuestSafetyPanel from '@/Components/QuestSafetyPanel.vue';
import EditDialogNameDialog from '@/Pages/Dialog/Modals/EditDialogNameDialog.vue';
import DialogActivityLogsTable from '@/Pages/Dialog/Partials/DialogActivityLogsTable.vue';
import DialogDebugPanel from '@/Pages/Dialog/Partials/DialogDebugPanel.vue';
import DialogQuestAvailabilityPanel from '@/Pages/Dialog/Partials/DialogQuestAvailabilityPanel.vue';
import type { AdvanceTableResponse } from '@/karlos3098-LaravelPrimevueTable/Services/tableService';
import type { DialogResource } from '@/Resources/Dialog.resource';
import type { DialogIntegrity } from '@/Resources/DialogIntegrity.resource';
import type { DialogQuestAvailability } from '@/Resources/DialogQuestAvailability.resource';
import type { NpcWithLocationsResource } from '@/Resources/Npc.resource';
import type { SimpleQuestResource } from '@/Resources/Quest.resource';
import type { QuestSafety } from '@/Resources/QuestSafety.resource';
import DialogCanvas from '@/modern/dialog/DialogCanvas.vue';
import DialogInspector from '@/modern/dialog/DialogInspector.vue';
import DialogSidebar from '@/modern/dialog/DialogSidebar.vue';
import ImportNodeDialog from '@/modern/dialog/ImportNodeDialog.vue';
import TalkLog from '@/modern/dialog/TalkLog.vue';
import TalkWindow from '@/modern/dialog/TalkWindow.vue';
import TestCharacterPanel from '@/modern/dialog/TestCharacterPanel.vue';
import type { DialogNode } from '@/modern/dialog/flow';
import { createDialogEditor, dialogEditorKey } from '@/modern/dialog/useDialogEditor';

const props = defineProps<{
    dialog: DialogResource;
    integrity: DialogIntegrity;
    questAnalysisEnabled: boolean;
    safety: QuestSafety;
    nodes: DialogNode[];
    npcs: NpcWithLocationsResource[];
    quests: SimpleQuestResource[];
    questAvailability: DialogQuestAvailability;
    professionLabels: Record<string, string>;
    logs: AdvanceTableResponse<unknown>;
    availableRules: never[];
}>();

type View = 'edit' | 'test' | 'relations' | 'quests' | 'history' | 'debug';

const editor = createDialogEditor(Number(props.dialog.id), props.nodes, props.professionLabels);
provide(dialogEditorKey, editor);
editor.loadReferences();

const confirm = useConfirm();
const view = ref<View>('edit');
const canvas = ref<InstanceType<typeof DialogCanvas> | null>(null);
const more = ref<{ toggle: (event: Event) => void } | null>(null);
const renaming = ref(false);
const importing = ref(false);
const npc = computed(() => props.npcs[0]);
const onCanvas = computed(() => view.value === 'edit' || view.value === 'test');
const questProblems = computed(() => props.integrity.reports.reduce((sum, report) => sum + report.issues.length, 0));

const views: { key: View; label: string }[] = [
    { key: 'edit', label: 'Edycja' }, { key: 'test', label: 'Zagraj rozmowę' }, { key: 'relations', label: 'Powiązania' }, { key: 'quests', label: 'Questy' }, { key: 'history', label: 'Historia' },
];

const open = (next: View): void => editor.guard(() => {
    view.value = next;

    if (next === 'edit' || next === 'test') {
        editor.setMode(next);
    } else {
        router.reload({ only: ['npcs', 'quests', 'questAvailability', 'integrity', 'safety', 'logs'] });
    }
});

const focusNode = (nodeId: number): void => {
    view.value = 'edit';
    editor.setMode('edit');
    editor.select({ nodeId: Number(nodeId) }, true);
};

const arrange = (): void => confirm.require({
    group: 'dialog-editor', header: 'Poukładaj kwestie', icon: 'pi pi-sitemap',
    message: 'Kwestie ułożą się od lewej do prawej według kolejności rozmowy. Obecne położenie zostanie nadpisane.',
    acceptProps: { label: 'Poukładaj' }, rejectProps: { label: 'Anuluj', severity: 'secondary' },
    accept: async () => {
        if (await editor.arrangeNodes(canvas.value!.sizes())) {
            await canvas.value!.showNodes();
        }
    },
});

const copyForm = useForm({});
const deleteForm = useForm({});
const copyDialog = (): void => confirm.require({
    group: 'dialog-editor', header: 'Kopiuj dialog', icon: 'pi pi-copy', message: `Powstanie nowy dialog „${props.dialog.name} - kopia”.`,
    acceptProps: { label: 'Kopiuj' }, rejectProps: { label: 'Anuluj', severity: 'secondary' },
    accept: () => copyForm.post(route('dialogs.copy', { dialog: props.dialog.id })),
});
const deleteDialog = (): void => confirm.require({
    group: 'dialog-editor', header: 'Usuń dialog', icon: 'pi pi-exclamation-triangle', message: `Usunąć dialog „${props.dialog.name}”? Powiązane NPC zostaną bez dialogu.`,
    acceptProps: { label: 'Usuń', severity: 'danger' }, rejectProps: { label: 'Anuluj', severity: 'secondary' },
    accept: () => deleteForm.delete(route('dialogs.destroy', { dialog: props.dialog.id })),
});

const menu = [
    { label: 'Zmień nazwę', icon: 'pi pi-pencil', command: () => { renaming.value = true; } },
    { label: 'Dodaj kwestię z JSON', icon: 'pi pi-code', command: () => editor.guard(() => { importing.value = true; }) },
    { label: 'Kopiuj dialog', icon: 'pi pi-copy', command: copyDialog },
    { label: 'Debug', icon: 'pi pi-wrench', command: () => open('debug') },
    { separator: true },
    { label: 'Usuń dialog', icon: 'pi pi-trash', command: deleteDialog },
];

const warnBeforeUnload = (event: BeforeUnloadEvent): void => {
    if (editor.hasUnsavedChanges()) {
        event.preventDefault();
    }
};

const onKeydown = (event: KeyboardEvent): void => {
    const target = event.target as HTMLElement;
    const selection = editor.selection.value;

    if (view.value !== 'edit' || !selection?.edgeId || !['Delete', 'Backspace'].includes(event.key) || target.closest('input, textarea, select, [contenteditable], .p-dialog, .p-select')) {
        return;
    }

    const edgeId = selection.edgeId;
    event.preventDefault();
    editor.confirmRemoval('Usunąć to przejście razem z jego warunkami?', () => void editor.removeEdge(edgeId));
};

const removeNavigationGuard = router.on('before', event => event.detail.visit.only.length > 0 || !editor.hasUnsavedChanges() || window.confirm('Zmiany w panelu nie są zapisane. Wyjść bez zapisywania?'));

onMounted(() => {
    window.addEventListener('beforeunload', warnBeforeUnload);
    window.addEventListener('keydown', onKeydown);
});
onBeforeUnmount(() => {
    window.removeEventListener('beforeunload', warnBeforeUnload);
    window.removeEventListener('keydown', onKeydown);
    removeNavigationGuard();
});
</script>

<template>
    <AppLayout focus>
        <Head :title="dialog.name" />
        <ConfirmDialog group="dialog-editor" />
        <EditDialogNameDialog v-model:visible="renaming" :dialog="dialog" />
        <ImportNodeDialog v-model:visible="importing" />

        <div class="mx-editor">
            <header class="mx-doc">
                <Link :href="route('dialogs.index')" class="mx-btn icon" aria-label="Lista dialogów" title="Lista dialogów"><i class="pi pi-arrow-left" /></Link>
                <div class="mx-who">
                    <span v-if="npc" class="mx-who-image"><img :src="npc.src" alt=""></span>
                    <div><h1>{{ dialog.name }}</h1><small>Dialog #{{ dialog.id }}, kwestii: {{ editor.nodes.value.length - 1 }}</small></div>
                </div>
                <nav class="mx-modes" aria-label="Widok dialogu">
                    <button v-for="item in views" :key="item.key" type="button" :class="{ on: view === item.key }" :aria-pressed="view === item.key" @click="open(item.key)">
                        {{ item.label }} <span v-if="item.key === 'quests' && questProblems" class="mx-badge">{{ questProblems }}</span>
                    </button>
                </nav>
                <span class="mx-saving" role="status">{{ editor.busy.value ? 'Zapisuję…' : '' }}</span>
                <button v-if="view === 'edit'" type="button" class="mx-btn" @click="arrange">Poukładaj</button>
                <button type="button" class="mx-btn" aria-haspopup="true" @click="more?.toggle($event)">Więcej ▾</button>
                <Menu ref="more" :model="menu" popup />
            </header>

            <div v-show="onCanvas" class="dlg-layout">
                <TestCharacterPanel v-if="editor.mode.value === 'test'" />
                <DialogSidebar v-else />
                <DialogCanvas ref="canvas"><TalkWindow v-if="editor.mode.value === 'test'" :npc-name="npc?.name ?? dialog.name" /></DialogCanvas>
                <TalkLog v-if="editor.mode.value === 'test'" />
                <DialogInspector v-else />
            </div>

            <div v-if="!onCanvas" class="mx-page dlg-scroll">
                <div class="mx-page-inner">
                    <div v-if="view === 'relations'" class="dlg-relations">
                        <section>
                            <h2>NPC z tym dialogiem ({{ npcs.length }})</h2>
                            <p v-if="!npcs.length">Żaden NPC nie używa jeszcze tego dialogu.</p>
                            <Link v-for="item in npcs" :key="item.id" :href="route('npcs.show', { npc: item.id })" class="dlg-relation">
                                <img :src="item.src" alt=""><span>{{ item.name }}<small>#{{ item.id }}, poziom {{ item.lvl }}{{ item.enabled ? '' : ', wyłączony' }}</small><small v-for="location in item.locations" :key="location.id">{{ location.map_name }} ({{ location.x }}, {{ location.y }})</small></span>
                            </Link>
                        </section>
                        <section>
                            <h2>Questy w tym dialogu ({{ quests.length }})</h2>
                            <p v-if="!quests.length">Dialog nie sprawdza ani nie zmienia żadnego questa.</p>
                            <Link v-for="quest in quests" :key="quest.id" :href="route('quests.show', { quest: quest.id })" class="dlg-relation"><i class="pi pi-book" /><span>{{ quest.name }}<small>#{{ quest.id }}{{ quest.is_daily ? ', dzienny' : '' }}</small></span></Link>
                        </section>
                    </div>
                    <template v-else-if="view === 'quests'">
                        <QuestAnalysisDisabledNotice v-if="!questAnalysisEnabled" class="mb-6" />
                        <DialogQuestAvailabilityPanel :availability="questAvailability" :rules="availableRules" :profession-labels="professionLabels" />
                        <div v-if="questAnalysisEnabled" class="mt-6"><QuestSafetyPanel :safety="safety" :dialog-id="dialog.id" @focus-node="focusNode" /></div>
                        <div class="mt-6"><DialogIntegrityPanel :integrity="integrity" :dialog-id="dialog.id" @focus-node="focusNode" /></div>
                    </template>
                    <DialogActivityLogsTable v-else-if="view === 'history'" :logs="logs" />
                    <DialogDebugPanel v-else :dialog-id="dialog.id" />
                </div>
            </div>
        </div>
    </AppLayout>
</template>
