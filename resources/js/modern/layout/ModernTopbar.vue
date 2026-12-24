<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { Link, router, usePage } from '@inertiajs/vue3';
import { route } from 'ziggy-js';
import GlobalSearch from './GlobalSearch.vue';
import MenuLinks from './MenuLinks.vue';
import { administrationGroup, advancedGroup, mainGroups } from './menu';

type TopbarProps = {
    auth: {
        user: { name: string; src: string | null };
        is_administrator: boolean;
        world: string;
        world_templates: { value: string; label: string }[];
    };
};

const page = usePage<TopbarProps>();
const auth = computed(() => page.props.auth);
const root = ref<HTMLElement | null>(null);
const open = ref<'menu' | 'account' | null>(null);

const toggle = (name: 'menu' | 'account'): void => {
    open.value = open.value === name ? null : name;
};

const switchWorld = (event: Event): void => {
    router.post(route('switch-world'), { world: (event.target as HTMLSelectElement).value });
};

const onPointerDown = (event: PointerEvent): void => {
    if (!root.value?.contains(event.target as Node)) {
        open.value = null;
    }
};

let stopNavigation: (() => void) | undefined;

onMounted(() => {
    document.addEventListener('pointerdown', onPointerDown);
    stopNavigation = router.on('navigate', () => {
        open.value = null;
    });
});

onBeforeUnmount(() => {
    document.removeEventListener('pointerdown', onPointerDown);
    stopNavigation?.();
});
</script>

<template>
    <header ref="root" class="mx-top" @keydown.esc="open = null">
        <label class="mx-world">
            <span>Świat</span>
            <select :value="auth.world" @change="switchWorld">
                <option v-if="!auth.world_templates.some(world => world.value === auth.world)" :value="auth.world">{{ auth.world }}</option>
                <option v-for="world in auth.world_templates" :key="world.value" :value="world.value">{{ world.label }}</option>
            </select>
        </label>

        <nav class="mx-ribbon" aria-label="Menu główne">
            <Link :href="route('dashboard')" class="mx-logo" aria-label="Strona główna edytora">M</Link>
            <button v-for="group in mainGroups" :key="group.label" type="button" class="mx-ribbon-group" :class="{ on: open === 'menu' }" :aria-expanded="open === 'menu'" @click="toggle('menu')">{{ group.label }}</button>
            <button type="button" class="mx-ribbon-menu" :aria-expanded="open === 'menu'" @click="toggle('menu')">Menu</button>
            <button type="button" class="mx-me" :aria-expanded="open === 'account'" @click="toggle('account')">
                <span v-if="auth.user.src" class="mx-avatar" :style="{ backgroundImage: `url(${auth.user.src})` }" />
                <span class="mx-me-name">{{ auth.user.name }}</span>
            </button>
        </nav>

        <GlobalSearch />

        <div v-if="open === 'menu'" class="mx-menu">
            <div class="mx-menu-main">
                <MenuLinks v-for="group in mainGroups" :key="group.label" :group="group" />
            </div>
            <div class="mx-menu-extra">
                <MenuLinks :group="advancedGroup" />
                <MenuLinks v-if="auth.is_administrator" :group="administrationGroup" />
            </div>
        </div>

        <div v-if="open === 'account'" class="mx-menu mx-account">
            <Link :href="route('profile')">Profil i wygląd edytora</Link>
            <Link :href="route('api-tokens.index')">Tokeny API</Link>
            <a href="/api/docs">Swagger API</a>
            <Link :href="route('logout')" method="post" as="button">Wyloguj się</Link>
        </div>
    </header>
</template>
