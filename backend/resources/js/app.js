import { createApp, h } from 'vue';
import { createInertiaApp } from '@inertiajs/vue3';
import AdminLayout from './layouts/AdminLayout.vue';
import PortalLayout from './layouts/PortalLayout.vue';

createInertiaApp({
    title: (title) => {
        const admin = location.pathname.startsWith('/admin');
        const app = admin ? 'Ashlab VPN Admin' : 'Ashlab VPN';
        return title ? `${title} · ${app}` : app;
    },
    resolve: (name) => {
        const pages = import.meta.glob('./pages/**/*.vue', { eager: true });
        const page = pages[`./pages/${name}.vue`];
        if (!page) throw new Error(`Page not found: ${name}`);
        // Admin sign-in pages have their own minimal layout; customer pages use the portal layout.
        if (page.default.layout === undefined && !name.startsWith('Auth/')) {
            page.default.layout = name.startsWith('Portal/') ? PortalLayout : AdminLayout;
        }
        return page;
    },
    setup({ el, App, props, plugin }) {
        createApp({ render: () => h(App, props) }).use(plugin).mount(el);
    },
    progress: { color: '#2f6fed', showSpinner: false },
});
