<script setup lang="ts">
import { computed, onMounted, ref } from 'vue';
import { Link, usePage } from '@inertiajs/vue3';
import { route } from 'ziggy-js';
import UserAvatar from '@/layout/UserAvatar.vue';
import { administrationGroup, mainGroups } from './menu';

defineProps<{ compact?: boolean }>();

const page = usePage<{
    auth: { user: { name: string; src: string | null }; is_administrator: boolean };
}>();
const user = computed(() => page.props.auth.user);
const groups = computed(() => page.props.auth.is_administrator ? [...mainGroups, administrationGroup] : mainGroups);
const navigation = ref<HTMLElement | null>(null);
const menuRoutes = new Set([...mainGroups, administrationGroup].flatMap(group => group.entries.map(entry => entry.route)));

const isCurrent = (name: string): boolean => {
    const current = route().current();

    return current === name || (!menuRoutes.has(current) && route().current(name.replace(/\.index$/, '.*')));
};

onMounted(() => {
    navigation.value?.querySelector('[aria-current="page"]')?.scrollIntoView({ block: 'nearest' });
});
</script>

<template>
    <div class="mx-menu">
        <nav ref="navigation" aria-label="Menu główne">
            <Link :href="route('dashboard')" :aria-current="route().current('dashboard') ? 'page' : undefined" :title="compact ? 'Pulpit' : undefined">
                <i class="pi pi-home" aria-hidden="true" />
                <span>Pulpit</span>
            </Link>
            <section v-for="group in groups" :key="group.label">
                <h3>{{ group.label }}</h3>
                <template v-for="entry in group.entries" :key="entry.label">
                    <Link v-if="entry.route" :href="route(entry.route)" :aria-current="isCurrent(entry.route) ? 'page' : undefined" :title="compact ? entry.label : undefined">
                        <i class="pi" :class="entry.icon" aria-hidden="true" />
                        <span>{{ entry.label }}</span>
                    </Link>
                    <a v-else :href="entry.url" :title="compact ? entry.label : undefined">
                        <i class="pi" :class="entry.icon" aria-hidden="true" />
                        <span>{{ entry.label }}</span>
                    </a>
                </template>
            </section>
        </nav>

        <div class="mx-account">
            <Link :href="route('profile')" aria-label="Profil i wygląd edytora" title="Profil i wygląd edytora" :aria-current="route().current('profile') ? 'page' : undefined">
                <UserAvatar v-if="user.src" class="shrink-0" />
                <i v-else class="pi pi-user" aria-hidden="true" />
                <span><b class="block truncate">{{ user.name }}</b><small>Profil i wygląd edytora</small></span>
            </Link>
            <Link :href="route('logout')" method="post" as="button" aria-label="Wyloguj się" title="Wyloguj się">
                <i class="pi pi-sign-out" aria-hidden="true" />
            </Link>
        </div>
    </div>
</template>
