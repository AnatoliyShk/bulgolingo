import '../css/app.css';

import { createInertiaApp, router } from '@inertiajs/vue3';
import { resolvePageComponent } from 'laravel-vite-plugin/inertia-helpers';
import { createSSRApp, h } from 'vue';
import { ZiggyVue } from 'ziggy-js';

import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome';
import './icons';

const appName = 'BalkanBuddy';

createInertiaApp({
    title: (title) => `${title} - ${appName}`,
    resolve: (name) =>
        resolvePageComponent(
            `./Pages/${name}.vue`,
            import.meta.glob('./Pages/**/*.vue'),
        ),
    setup({ el, App, props, plugin }) {
        return createSSRApp({ render: () => h(App, props) })
            .use(plugin)
            .use(ZiggyVue)
            .component('font-awesome-icon', FontAwesomeIcon)
            .mount(el);
    },
    progress: {
        color: '#ff8a47',
        includeCSS: false,
        showSpinner: false,
    },
});

import { initCookieConsent } from './cookieConsent';

initCookieConsent();

import('./vitals').then(({ initVitals }) => initVitals(router));
