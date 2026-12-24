import '@/assets/styles.scss';

import Aura from '@primevue/themes/aura';
import { resolvePageComponent } from 'laravel-vite-plugin/inertia-helpers';
import type { DefineComponent } from 'vue';
import { createEditorApp } from '@/createEditorApp';
import ClassicLayout from '@/layout/ClassicLayout.vue';

createEditorApp({
    layout: ClassicLayout,
    preset: Aura,
    progressColor: '#29d',
    resolve: (name) => resolvePageComponent(`./Pages/${name}.vue`, import.meta.glob<DefineComponent>('./Pages/**/*.vue')),
});
