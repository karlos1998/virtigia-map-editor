import './bootstrap';
import '@/assets/tailwind.css';
import 'virtigia-tips/style.css';

import { createApp, h, type Component, type DefineComponent } from 'vue';
import { createInertiaApp } from '@inertiajs/vue3';
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome';
import { fas } from '@fortawesome/free-solid-svg-icons';
import { library } from '@fortawesome/fontawesome-svg-core';
import { ZiggyVue } from 'ziggy-js';
import { createPinia } from 'pinia';
import piniaPluginPersistedstate from 'pinia-plugin-persistedstate';
import PrimeVue from 'primevue/config';
import ConfirmationService from 'primevue/confirmationservice';
import DialogService from 'primevue/dialogservice';
import ToastService from 'primevue/toastservice';
import Tooltip from 'primevue/tooltip';
import { usePrimeVueLocalePL } from '@advance-table/PrimeVueLocale';
import { editorTooltip } from '@/Components/editorTooltip';
import { editorLayoutKey } from '@/layout/editorLayout';

type EditorAppearance = {
    layout: Component;
    preset: unknown;
    progressColor: string;
    resolve: (name: string) => Promise<DefineComponent>;
};

/** Wspólny start edytora. Classic i Modern różnią się tylko przekazaną ramką, motywem i zestawem stron. */
export const createEditorApp = ({ layout, preset, progressColor, resolve }: EditorAppearance): void => {
    library.add(fas);

    const appName = import.meta.env.VITE_APP_NAME || 'Laravel';
    const pinia = createPinia();
    pinia.use(piniaPluginPersistedstate);

    void createInertiaApp({
        progress: { delay: 250, color: progressColor, includeCSS: true, showSpinner: true },
        title: (title) => `${title} - ${appName}`,
        resolve,
        setup({ el, App, props, plugin }) {
            createApp({ render: () => h(App, props) })
                .provide(editorLayoutKey, layout)
                .use(plugin)
                .use(ZiggyVue)
                .component('font-awesome-icon', FontAwesomeIcon)
                .use(PrimeVue, {
                    ...usePrimeVueLocalePL({}),
                    theme: { preset, options: { darkModeSelector: '.app-dark' } },
                })
                .use(ToastService)
                .use(ConfirmationService)
                .use(DialogService)
                .directive('tooltip', Tooltip)
                .use(pinia)
                .directive('tip', editorTooltip)
                .mount(el);
        },
    });
};
