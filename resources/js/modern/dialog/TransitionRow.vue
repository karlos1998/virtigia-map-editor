<script setup lang="ts">
import { computed } from 'vue';
import { Handle, Position } from '@vue-flow/core';
import RuleChips from './RuleChips.vue';
import { asRules, nodeTitle, ruleCount, shorten, type DialogEdge, type ExitKind } from './flow';
import { describeRules } from './rules';
import { useDialogEditor } from './useDialogEditor';

const props = defineProps<{ edge: DialogEdge; kind: ExitKind; many: boolean; caption?: string }>();
const editor = useDialogEditor();

const conditional = computed(() => ruleCount(props.edge) > 0);
const chips = computed(() => describeRules(asRules(props.edge.rules), editor.references.value));
const target = computed(() => shorten(nodeTitle(editor.nodesById.value.get(props.edge.node?.id ?? 0)), 44));
</script>

<template>
    <div class="dlg-go" :class="{ cond: conditional, sel: editor.selection.value?.edgeId === edge.edge_id, hot: editor.highlighted.value.edges.has(edge.edge_id) }">
        <span v-if="caption" class="dlg-label">{{ caption }}</span>
        <RuleChips v-if="conditional" :chips="chips" :label="kind === 'randomizer' ? undefined : 'jeśli'" />
        <span v-else-if="many && kind !== 'randomizer'" class="dlg-label">w przeciwnym razie</span>
        <span class="dlg-to">→ {{ target }}</span>
        <Handle :id="`edge-${edge.edge_id}`" type="source" :position="Position.Right" class="dlg-port" />
    </div>
</template>
