<script setup>
import { computed, ref } from 'vue';
import AppMenuItem from './AppMenuItem.vue';
import { useLayout } from '@/layout/composables/layout';
import { usePage } from '@inertiajs/vue3';
// import { hasRole } from '@/roles.ts';

const { isHorizontal, isSlim, isSlimPlus } = useLayout();
const page = usePage();
const isAdministrator = computed(() => page.props.auth?.is_administrator === true);

const model = ref([
    {
        label: 'General',
        icon: 'pi pi-compass',
        items: [
            {
                label: 'Dashboard',
                icon: 'pi pi-fw pi-home',
                route: 'dashboard',
                badge: 'New',
                badgeClass: 'bg-accent-500 text-white',
            },
        ],
    },
    {
        label: 'Edycja',
        icon: 'pi pi-pencil',
        // hidden: !hasRole('system-admin'),
        items: [
            {
                label: 'Mapy',
                icon: 'pi pi-map',
                route: 'maps.index',
                badge: '5',
                badgeClass: 'bg-primary-500 text-white',
            },
            {
                label: 'Bazowe Npc',
                icon: 'pi pi-user',
                route: 'base-npcs.index',
            },
            {
                label: 'Rozmieszczone Npc',
                icon: 'pi pi-users',
                route: 'npcs.index',
                badge: '12',
                badgeClass: 'bg-secondary-500 text-white',
            },
            {
                label: 'Dialogi Npc',
                icon: 'pi pi-comments',
                route: 'dialogs.index',
            },
            { label: 'Problemy z questami', icon: 'pi pi-exclamation-triangle', route: 'quest-safety.index' },
            {
                label: 'Sklepy',
                icon: 'pi pi-shopping-cart',
                route: 'shops.index',
            },
            {
                label: 'Hotele',
                icon: 'pi pi-building',
                route: 'hotels.index',
            },
            {
                label: 'Bazowe Przedmioty',
                icon: 'pi pi-box',
                route: 'base-items.index',
            },
            {
                label: 'Duplikaty Przedmiotów',
                icon: 'pi pi-clone',
                route: 'base-items.duplicates.index',
            },
            {
                label: 'Książki',
                icon: 'pi pi-book',
                route: 'books.index',
            },
            {
                label: 'Pliki audio',
                icon: 'pi pi-volume-up',
                route: 'audios.index',
            },
            {
                label: 'Odnawialne Przedmioty',
                icon: 'pi pi-box',
                route: 'renewable-items.index',
            },
            {
                label: 'Questy',
                icon: 'pi pi-box',
                route: 'quests.index',
            },
            {
                label: 'Gatunki Mobów',
                icon: 'pi pi-tags',
                route: 'mob-species.index',
            },
            {
                label: 'Miejsca odrodzenia',
                icon: 'pi pi-box',
                route: 'respawn-points.index',
            },
            {
                label: 'Punkty startowe profesji',
                icon: 'pi pi-user-plus',
                route: 'spawn-points.index',
            },
            {
                label: 'Przejścia na tytanów',
                icon: 'pi pi-user-plus',
                route: 'titan-doors.index',
            },
            {
                label: 'Kalendarze nagród',
                icon: 'pi pi-calendar',
                route: 'reward-calendars.index',
            },
            {
                label: 'Mapa Świata',
                icon: 'pi pi-map',
                route: 'maps.world',
            },
            {
                label: 'Ciosy Specjalne',
                icon: 'pi pi-map',
                route: 'special-attacks.index',
            },
            {
                label: 'Liczniki Dialogowe',
                icon: 'pi pi-hashtag',
                route: 'dialog-counters.index',
            },
            {
                label: 'Trasy i checkpointy',
                icon: 'pi pi-flag',
                route: 'map-tracks.index',
            },
            {
                label: 'Wydarzenia sezonowe',
                icon: 'pi pi-calendar',
                route: 'seasonal-events.index',
            },
            {
                label: 'Generator dla forum',
                icon: 'pi pi-megaphone',
                route: 'base-npcs.forum-generator.create',
            },
        ],
    },
    {
        label: 'Zaawansowane',
        icon: 'pi pi-cog',
        items: [
            {
                label: 'Logi zmian',
                icon: 'pi pi-history',
                route: 'activity-logs.index',
            },
            {
                label: 'Commity AI',
                icon: 'pi pi-sparkles',
                route: 'ai-change-sets.index',
            },
            {
                label: 'Statystyki MCP',
                icon: 'pi pi-chart-line',
                route: 'mcp-analytics.index',
            },
            {
                label: 'Tokeny API',
                icon: 'pi pi-key',
                route: 'api-tokens.index',
            },
            {
                label: 'Swagger API',
                icon: 'pi pi-book',
                url: '/api/docs',
            },
            {
                label: 'Informacje o świecie',
                icon: 'pi pi-info-circle',
                route: 'world-info.index',
            },
            {
                label: 'Użytkownicy',
                icon: 'pi pi-users',
                route: 'users.index',
            },
            {
                label: 'Problemy z assetami',
                icon: 'pi pi-exclamation-triangle',
                route: 'problem-assets.index',
            },
            {
                label: 'Batchy',
                icon: 'pi pi-play-circle',
                route: 'batches.index',
            },
        ],
    },
]);

const administrationModel = computed(() => {
    if (!isAdministrator.value) {
        return [];
    }

    return [
        {
            label: 'Administracja',
            icon: 'pi pi-shield',
            items: [
                {
                    label: 'Grafiki i pliki S3',
                    icon: 'pi pi-images',
                    route: 'administration.assets.index',
                },
                {
                    label: 'Dump bazy danych',
                    icon: 'pi pi-database',
                    route: 'administration.database-dumps.index',
                },
                {
                    label: 'Analiza questów',
                    icon: 'pi pi-search',
                    route: 'administration.quest-analysis.index',
                },
                {
                    label: 'Template\'y światów',
                    icon: 'pi pi-globe',
                    route: 'administration.world-templates.index',
                },
            ],
        },
    ];
});
</script>

<template>
    <div class="menu-wrapper" :class="{ 'horizontal': isHorizontal, 'slim': isSlim, 'slim-plus': isSlimPlus }">
        <ul class="layout-menu" :class="{ 'horizontal-menu': isHorizontal }">
            <template v-for="(item, i) in model" :key="item">
                <div class="menu-category" v-if="!isSlim && !isSlimPlus && !isHorizontal">
                    <span class="menu-category-label">{{ item.label }}</span>
                </div>

                <AppMenuItem :item="item" root :index="i" />

                <li class="menu-separator" v-if="i < model.length - 1 && !isHorizontal"></li>
            </template>
        </ul>

        <ul v-if="administrationModel.length" class="layout-menu administration-menu" :class="{ 'horizontal-menu': isHorizontal }">
            <template v-for="(item, i) in administrationModel" :key="item.label">
                <li class="menu-separator" v-if="!isHorizontal"></li>

                <div class="menu-category" v-if="!isSlim && !isSlimPlus && !isHorizontal">
                    <span class="menu-category-label">{{ item.label }}</span>
                </div>

                <AppMenuItem :item="item" root :index="model.length + i" />
            </template>
        </ul>
    </div>
</template>

<style lang="scss" scoped>
.menu-wrapper {
    @apply flex min-h-full w-full flex-col;
}

.menu-wrapper.horizontal {
    @apply w-full flex flex-col items-center;
}

.menu-wrapper.slim,
.menu-wrapper.slim-plus {
    @apply w-full flex flex-col items-center;
}

.administration-menu {
    @apply mt-auto pt-3;
}

.menu-search {
    @apply px-2;
}

.menu-category {
    @apply px-3 py-2;
}

.menu-category-label {
    @apply text-xs font-semibold uppercase;
    color: var(--root-menuitem-text-color);
}

.layout-menu {
    @apply list-none p-0 m-0;
}

.layout-menu.horizontal-menu {
    @apply flex flex-row flex-wrap justify-center gap-2;
}

.menu-separator {
    @apply border-t my-2;
    border-color: var(--menu-border-color);
}

:deep(.p-inputtext) {
    @apply py-1.5 text-sm;
}

:deep(.layout-menuitem-root) {
    @apply mb-1;
}

:deep(.layout-menuitem-root > .layout-menuitem-link) {
    @apply rounded-lg transition-colors duration-200;
}

:deep(.layout-menuitem-text) {
    @apply font-medium;
}

:deep(.layout-submenu-toggler) {
    color: var(--menuitem-icon-color);
}

:deep(.layout-menuitem-badge) {
    @apply rounded-full text-xs font-medium px-2 py-0.5 ml-auto;
}
</style>
