<script setup lang="ts">
import { computed, nextTick, ref, watch } from 'vue';
import { useVueFlow, VueFlow, type Connection, type Edge, type Node } from '@vue-flow/core';
import { MiniMap } from '@vue-flow/minimap';
import NodeCard from './NodeCard.vue';
import { exitsOf, ruleCount } from './flow';
import { useDialogEditor, type NodeSize } from './useDialogEditor';

const editor = useDialogEditor();
const { fitView, zoomIn, zoomOut, viewport, screenToFlowCoordinate, onConnect, onConnectStart, onConnectEnd, onNodeDragStop, onEdgeClick, onPaneClick, onNodesInitialized, updateNodeInternals, findNode } = useVueFlow({ id: 'dialog-editor' });

const templates = [
    { type: 'special', label: 'Kwestia' }, { type: 'shop', label: 'Sklep' }, { type: 'hotel', label: 'Hotel' }, { type: 'teleportation', label: 'Teleport' },
    { type: 'randomizer', label: 'Losowanie' }, { type: 'profession', label: 'Profesje' }, { type: 'minigame', label: 'Minigra' },
];

const stage = ref<HTMLElement | null>(null);
const far = computed(() => viewport.value.zoom < 0.5);
const editable = computed(() => editor.mode.value === 'edit');
const dimmed = computed(() => editor.highlighted.value.nodes.size > 0);

const flowNodes = computed<Node[]>(() => editor.nodes.value.map(node => ({ id: String(node.id), type: 'card', position: { ...node.position } })));
const flowEdges = computed<Edge[]>(() => editor.allEdges.value
    .filter(({ edge }) => edge.node && editor.nodesById.value.has(edge.node.id))
    .map(({ exit, edge }) => {
        const hot = editor.highlighted.value.edges.has(edge.edge_id);
        const sel = editor.selection.value?.edgeId === edge.edge_id;

        return {
            id: String(edge.edge_id), source: String(exit.node.id), sourceHandle: `edge-${edge.edge_id}`, target: String(edge.node!.id), targetHandle: 'in', type: 'default',
            class: { cond: ruleCount(edge) > 0, hot, sel }, zIndex: hot || sel ? 10 : 0,
        };
    }));

/** Wiersze przejść zmieniają miejsce bez zmiany wysokości karty, więc punkty zaczepienia trzeba odświeżyć samemu. */
const handleLayout = computed(() => new Map(editor.nodes.value.map(node => [node.id, `${editor.selection.value?.nodeId === node.id ? editor.selection.value.optionId : ''}|${exitsOf(node)
    .map(exit => `${exit.option?.order ?? ''}:${exit.option?.id ?? exit.handle}:${exit.edges.map(edge => `${edge.edge_id}.${ruleCount(edge)}`).join()}`).join('|')}`])));

watch(handleLayout, async (next, previous) => {
    const changed = [...next].filter(([id, value]) => previous.get(id) !== value).map(([id]) => String(id));

    if (changed.length) {
        await nextTick();
        updateNodeInternals(changed);
    }
});

const showNodes = async (ids?: number[]): Promise<void> => {
    await nextTick();
    await fitView({ nodes: ids?.map(String), padding: ids && ids.length < 3 ? 0.35 : 0.18, maxZoom: 1, minZoom: 0.08, duration: 250 });
};

let ready = false;
onNodesInitialized(() => {
    if (!ready) {
        ready = true;
        const requested = Number(new URLSearchParams(window.location.search).get('node'));
        void showNodes(editor.nodesById.value.has(requested) ? [requested] : undefined);
    }
});

watch(editor.focusRequest, (ids) => {
    if (ids) {
        void showNodes(ids);
    }
});

let source: { handle: string; nodeId: number } | null = null;
let connected = false;

const connect = (targetId: number): void => {
    if (!source) {
        return;
    }

    const { handle, nodeId } = source;

    if (handle.startsWith('edge-')) {
        void editor.retargetEdge(Number(handle.slice(5)), targetId);

        return;
    }

    const exit = exitsOf(editor.nodesById.value.get(nodeId)!).find(item => handle === `new-${item.option?.id ?? item.handle ?? 'direct'}`);

    if (exit) {
        void editor.addEdge(exit, targetId);
    }
};

onConnectStart(({ handleId, nodeId }) => {
    source = handleId && nodeId ? { handle: handleId, nodeId: Number(nodeId) } : null;
    connected = false;
});

onConnect((connection: Connection) => {
    connected = true;
    connect(Number(connection.target));
});

onConnectEnd((event) => {
    if (!event || connected || !source) {
        return;
    }

    const point = 'changedTouches' in event ? event.changedTouches[0] : event;
    const element = document.elementFromPoint(point.clientX, point.clientY);
    const card = element?.closest<HTMLElement>('.vue-flow__node');

    if (card) {
        const targetId = Number(card.dataset.id);

        if (editor.nodesById.value.get(targetId)?.type !== 'start') {
            connect(targetId);
        }
    } else if (element?.closest('.vue-flow__pane') && source.handle.startsWith('new-')) {
        const { handle, nodeId } = source;
        const exit = exitsOf(editor.nodesById.value.get(nodeId)!).find(item => handle === `new-${item.option?.id ?? item.handle ?? 'direct'}`);
        const position = screenToFlowCoordinate({ x: point.clientX, y: point.clientY });

        if (exit) {
            editor.guard(() => void editor.addConnectedNode(exit, { x: position.x, y: position.y - 24 }));
        }
    }
});

onNodeDragStop(({ nodes }) => nodes.forEach(node => editor.moveNode(Number(node.id), { x: node.position.x, y: node.position.y })));

onEdgeClick(({ edge }) => {
    const found = editor.findEdge(Number(edge.id));

    if (found && editable.value) {
        editor.select({ nodeId: found.exit.node.id, optionId: found.exit.option?.id, edgeId: found.edge.edge_id });
    }
});

onPaneClick(() => {
    if (editable.value) {
        editor.select(null);
    }
});

const add = (type: string, point?: { x: number; y: number }): void => editor.guard(async () => {
    const box = stage.value!.getBoundingClientRect();
    const node = await editor.addNode(type, screenToFlowCoordinate(point ?? { x: box.left + box.width / 2 - 170 * viewport.value.zoom, y: box.top + box.height / 3 }));

    if (node) {
        editor.select({ nodeId: node.id });
    }
});

const startDrag = (event: DragEvent, type: string): void => event.dataTransfer?.setData('application/x-dialog-node-type', type);

const drop = (event: DragEvent): void => {
    const type = event.dataTransfer?.getData('application/x-dialog-node-type');

    if (type) {
        add(type, { x: event.clientX, y: event.clientY });
    }
};

const sizes = (): Record<number, NodeSize> => Object.fromEntries(editor.nodes.value.flatMap((node) => {
    const dimensions = findNode(String(node.id))?.dimensions;

    return dimensions?.height ? [[node.id, { width: Math.ceil(dimensions.width), height: Math.ceil(dimensions.height) }]] : [];
}));

defineExpose({ showNodes, sizes });
</script>

<template>
    <div ref="stage" class="dlg-stage" :class="{ far, dim: dimmed }" @dragover.prevent @drop.prevent="drop">
        <VueFlow
            id="dialog-editor"
            :nodes="flowNodes"
            :edges="flowEdges"
            :min-zoom="0.08"
            :max-zoom="1.4"
            :connection-radius="34"
            :delete-key-code="null"
            :nodes-connectable="editable"
            :nodes-draggable="editable"
            :elements-selectable="false"
            :node-drag-threshold="4"
            :zoom-on-double-click="false"
        >
            <template #node-card="{ id }"><NodeCard :id="id" /></template>
            <MiniMap v-if="editable" pannable zoomable :width="170" :height="110" mask-color="#0b0705b0" node-color="#8d7b5e" />
        </VueFlow>

        <div v-if="editable && !editor.routeTo.value" class="dlg-add" aria-label="Dodaj do dialogu">
            <button v-for="template in templates" :key="template.type" type="button" class="mx-btn small" draggable="true" @dragstart="startDrag($event, template.type)" @click="add(template.type)">+ {{ template.label }}</button>
        </div>
        <div v-if="editable && editor.routeTo.value" class="dlg-flag">
            Droga do kwestii #{{ editor.routeTo.value }}
            <button type="button" class="mx-btn small" @click="editor.showRoute(null)">Zakończ podgląd</button>
        </div>
        <div class="dlg-legend">
            <span><i />zawsze</span><span><i class="cond" />pod warunkiem</span><span v-if="dimmed"><i class="hot" />droga gracza</span>
        </div>
        <div class="dlg-zoom">
            <button type="button" class="mx-btn icon" aria-label="Oddal" @click="zoomOut()">−</button>
            <button type="button" class="mx-btn icon" aria-label="Przybliż" @click="zoomIn()">+</button>
            <button type="button" class="mx-btn" @click="showNodes()">Całość</button>
        </div>
        <slot />
    </div>
</template>
