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
    // Vitals start here, once the first page is known: Inertia announces that
    // page with a navigate event before a later import could listen for it,
    // so its component is handed over instead.
    setup({ el, App, props, plugin }) {
        import('./vitals').then(({ initVitals }) => initVitals(router, props.initialPage.component));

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
