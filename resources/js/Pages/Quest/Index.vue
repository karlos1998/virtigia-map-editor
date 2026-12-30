<script setup lang="ts">
import AppLayout from "@/layout/AppLayout.vue";
import IntegrityRefreshButton from '@/Components/IntegrityRefreshButton.vue';
import QuestAnalysisDisabledNotice from '@/Components/QuestAnalysisDisabledNotice.vue';
import QuestsListTable from "@/Pages/Quest/Partials/QuestsListTable.vue";
import CreateQuestModal from "@/Pages/Quest/Modals/CreateQuestModal.vue";
import {ref} from "vue";
import {Link} from '@inertiajs/vue3';
import {route} from 'ziggy-js';

defineProps<{ questAnalysisEnabled: boolean }>();
const isCreateQuestModalVisible = ref(false);
</script>

<template>
    <AppLayout>
        <div class="card">
            <CreateQuestModal v-model:visible="isCreateQuestModalVisible" />
            <Button label="Utwórz nowy" @click="isCreateQuestModalVisible = true" />
            <IntegrityRefreshButton class="mt-3" />
            <Link v-if="questAnalysisEnabled" :href="route('quest-safety.index')" class="block mt-3">Problemy z questami — filtruj blokady dojścia, utraty przedmiotów i powrotu po śmierci</Link>
            <QuestAnalysisDisabledNotice v-else class="mt-3" />
        </div>

        <div class="card">
            <QuestsListTable />
        </div>
    </AppLayout>
</template>

<style scoped>
</style>
