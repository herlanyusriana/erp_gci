import '../css/app.css';
import './bootstrap';

import { createInertiaApp } from '@inertiajs/vue3';
import { resolvePageComponent } from 'laravel-vite-plugin/inertia-helpers';
import { createApp, DefineComponent, h } from 'vue';
import { ZiggyVue } from '../../vendor/tightenco/ziggy';
import { i18n, setLocale, synchronizeLocale } from './i18n';
import { installNavigationMemory } from './utils/navigationMemory';
import { configureEcho } from '@laravel/echo-vue';
import type { ReverbClientConfig } from './types';

function applyEchoConfig(reverb?: ReverbClientConfig) {
    if (reverb?.enabled && reverb.key && reverb.host) {
        const useTls = reverb.scheme === 'https';

        configureEcho({
            broadcaster: 'reverb',
            key: reverb.key,
            wsHost: reverb.host,
            wsPort: reverb.port ?? 80,
            wssPort: reverb.port ?? 443,
            forceTLS: useTls,
            enabledTransports: ['ws', 'wss'],
        });

        return;
    }

    if (reverb && !reverb.enabled) {
        configureEcho({ broadcaster: 'null' });

        return;
    }

    configureEcho({
        broadcaster: 'reverb',
    });
}

applyEchoConfig();

const appName = import.meta.env.VITE_APP_NAME || 'Laravel';

createInertiaApp({
    title: (title) => `${title} - ${appName}`,
    resolve: (name) =>
        resolvePageComponent(
            `./Pages/${name}.vue`,
            import.meta.glob<DefineComponent>('./Pages/**/*.vue'),
        ),
    setup({ el, App, props, plugin }) {
        applyEchoConfig((props.initialPage.props as { reverb?: ReverbClientConfig }).reverb);
        setLocale(props.initialPage.props.locale);
        synchronizeLocale();
        installNavigationMemory();
        createApp({ render: () => h(App, props) })
            .use(plugin)
            .use(i18n)
            .use(ZiggyVue)
            .mount(el);
    },
    progress: {
        color: '#24106C',
    },
});
