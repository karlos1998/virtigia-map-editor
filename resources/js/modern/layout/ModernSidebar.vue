<script setup lang="ts">
import { computed, onBeforeUnmount, ref } from 'vue';
import { Link, router, usePage } from '@inertiajs/vue3';
import Drawer from 'primevue/drawer';
import { route } from 'ziggy-js';
import GlobalSearch from './GlobalSearch.vue';
import MenuLinks from './MenuLinks.vue';
import { useModernMenuStore } from './menu';

const props = defineProps<{ focus?: boolean }>();
const page = usePage<{
    auth: { world: string; world_templates: { value: string; label: string }[] };
}>();
const auth = computed(() => page.props.auth);
const worldLabel = computed(() => auth.value.world_templates.find(world => world.value === auth.value.world)?.label ?? auth.value.world);
const menu = useModernMenuStore();
const compact = computed(() => props.focus ? menu.workspaceCompact : menu.compact);
const toggleLabel = computed(() => compact.value ? 'Rozwiń menu' : 'Zwiń menu');
const mobileScreen = window.matchMedia('(max-width: 1000px)');
const mobile = ref(mobileScreen.matches);
const drawerOpen = ref(false);

const toggleMenu = (): void => {
    if (props.focus) {
        menu.workspaceCompact = !menu.workspaceCompact;
    } else {
        menu.compact = !menu.compact;
    }
};

const switchWorld = (event: Event): void => {
    router.post(route('switch-world'), { world: (event.target as HTMLSelectElement).value });
};

const updateScreen = (): void => {
    mobile.value = mobileScreen.matches;
    drawerOpen.value = false;
};

mobileScreen.addEventListener('change', updateScreen);
const stopNavigation = router.on('navigate', () => {
    drawerOpen.value = false;
});

onBeforeUnmount(() => {
    mobileScreen.removeEventListener('change', updateScreen);
    stopNavigation();
});
</script>

<template>
    <aside class="mx-sidebar" :class="{ 'mx-compact': !mobile && compact }">
        <button v-if="mobile" type="button" class="mx-menu-toggle" aria-label="Otwórz menu" :aria-expanded="drawerOpen" @click="drawerOpen = true">
            <i class="pi pi-bars" aria-hidden="true" />
        </button>
        <div v-else class="mx-brand">
            <Link :href="route('dashboard')" aria-label="Strona główna edytora">
                <img :src="'/favicon.svg'" width="36" height="36" alt="">
                <span>Margatron<small>Edytor map</small></span>
            </Link>
            <button type="button" class="mx-menu-toggle" :aria-label="toggleLabel" :title="toggleLabel" :aria-expanded="!compact" @click="toggleMenu">
                <i class="pi" :class="compact ? 'pi-angle-double-right' : 'pi-angle-double-left'" aria-hidden="true" />
            </button>
        </div>

        <div class="mx-sidebar-tools">
            <label class="mx-world" :title="worldLabel">
                <i class="pi pi-globe" aria-hidden="true" />
                <span>Świat</span>
                <select aria-label="Świat" :value="auth.world" @change="switchWorld">
                    <option v-if="!auth.world_templates.some(world => world.value === auth.world)" :value="auth.world">{{ auth.world }}</option>
                    <option v-for="world in auth.world_templates" :key="world.value" :value="world.value">{{ world.label }}</option>
                </select>
            </label>
            <GlobalSearch />
        </div>

        <Drawer v-if="mobile" v-model:visible="drawerOpen" header="Edytor map" class="mx-menu-drawer">
            <MenuLinks />
        </Drawer>
        <MenuLinks v-else :compact="compact" />
    </aside>
</template>
