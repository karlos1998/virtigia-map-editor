<script setup lang="ts">

import AppLayout from "@/layout/AppLayout.vue";
import IntegrityRefreshButton from '@/Components/IntegrityRefreshButton.vue';
import QuestAnalysisDisabledNotice from '@/Components/QuestAnalysisDisabledNotice.vue';
import DialogsListTable from "@/Pages/Dialog/Partials/DialogsListTable.vue";
import CreateDialogNodeModal from "../../Components/CreateDialogNodeModal.vue";
import {ref} from "vue";
import {Link} from '@inertiajs/vue3';
import {route} from 'ziggy-js';

defineProps<{ questAnalysisEnabled: boolean }>();
const isCreateDialogNodeModalVisible = ref(false);
</script>

<template>
    <AppLayout>

        <div class="card">
            <CreateDialogNodeModal v-model:visible="isCreateDialogNodeModalVisible" />
            <Button label="Utwórz nowy" @click="isCreateDialogNodeModalVisible = true" />
            <IntegrityRefreshButton class="mt-3" />
            <Link v-if="questAnalysisEnabled" :href="route('quest-safety.index')" class="block mt-3">Problemy z questami — filtruj także po źródłowym dialogu</Link>
            <QuestAnalysisDisabledNotice v-else class="mt-3" />
        </div>

        <div class="card">
            <DialogsListTable />
        </div>
    </AppLayout>

</template>

<style scoped>
</style>
