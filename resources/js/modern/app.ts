import '@/modern/styles/modern.scss';

import type { DefineComponent } from 'vue';
import { createEditorApp } from '@/createEditorApp';
import { useLayout } from '@/layout/composables/layout';
import ModernLayout from '@/modern/layout/ModernLayout.vue';
import { modernPreset } from '@/modern/theme';

const modernPages = import.meta.glob<DefineComponent>('./pages/**/*.vue');
const sharedPages = import.meta.glob<DefineComponent>('../Pages/**/*.vue');

// Wykresy na wspólnych stronach dobierają kolor podpisów do tego ustawienia.
useLayout().layoutConfig.darkTheme = true;

createEditorApp({
    layout: ModernLayout,
    preset: modernPreset,
    progressColor: '#dfcaa2',
    // Strona bez własnej wersji Modern używa treści Classic w ramce Modern.
    resolve: async (name) => {
        const page = modernPages[`./pages/${name}.vue`] ?? sharedPages[`../Pages/${name}.vue`];

        if (!page) {
            throw new Error(`Page not found: ${name}`);
        }

        return page();
    },
});
