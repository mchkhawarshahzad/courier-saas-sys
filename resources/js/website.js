import { createApp } from 'vue';
import { t } from './t';

const mount = (id, component) => {
    const root = document.getElementById(id);
    if (!root) return;
    component().then(({ default: view }) => {
        const app = createApp(view, JSON.parse(root.dataset.props));
        app.config.globalProperties.t = t;
        app.mount(root);
    });
};
mount('page-builder', () => import('./website/PageBuilder.vue'));
mount('menu-editor', () => import('./website/MenuEditor.vue'));
