<script setup lang="ts">
import { computed } from 'vue';
import { usePage } from '@inertiajs/vue3';
import DynamicDialog from 'primevue/dynamicdialog';
import { RockTip } from 'virtigia-tips';
import AppBreadcrumb from '@/layout/AppBreadcrumb.vue';
import ModernSidebar from './ModernSidebar.vue';

defineProps<{ focus?: boolean }>();

type LayoutProps = {
    breadcrumbs?: { url: string; name: string }[];
    queueHealth?: { is_stale: boolean; read_error: boolean; last_ran_at: string | null; threshold_minutes: number };
};

const page = usePage<LayoutProps>();
const queueWarning = computed<string | null>(() => {
    const health = page.props.queueHealth;

    if (!health?.is_stale) {
        return null;
    }

    if (health.read_error) {
        return 'Nie można odczytać stanu kolejki z Redis.';
    }

    const lastRun = health.last_ran_at ? new Date(health.last_ran_at).toLocaleString('pl-PL') : 'brak zapisu';

    return `Kolejka nie potwierdziła działania od ponad ${health.threshold_minutes} min. Ostatni sygnał: ${lastRun}.`;
});
</script>

<template>
    <div class="mx-app" :class="{ 'mx-focus': focus }">
        <ModernSidebar :focus="focus" />
        <RockTip />
        <main v-if="focus" class="mx-workspace"><slot /></main>
        <main v-else class="mx-page">
            <div class="mx-page-inner">
                <Message v-if="queueWarning" severity="warn" class="mb-4" :closable="false">{{ queueWarning }}</Message>
                <AppBreadcrumb v-if="page.props.breadcrumbs?.length" />
                <slot />
            </div>
        </main>
        <Toast position="bottom-right" />
        <DynamicDialog />
    </div>
</template>
