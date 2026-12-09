<script setup lang="ts">
import AppLayout from '@/layout/AppLayout.vue';
import QuestRepairPanel from '@/Components/QuestRepairPanel.vue';
import type {RepairPlanView} from '@/Resources/QuestRepairPlan.resource';
const props=defineProps<RepairPlanView>();
</script>
<template><AppLayout><QuestRepairPanel v-bind="props" /></AppLayout></template>
