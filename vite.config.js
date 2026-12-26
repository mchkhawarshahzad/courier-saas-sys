import { defineConfig } from 'vite';
import vue from '@vitejs/plugin-vue';
import laravel from 'laravel-vite-plugin';
import postcss from 'postcss';
import rtlcss from 'rtlcss';

// Files named *.rtl.scss hold the same rules mirrored, for Arabic and Urdu.
const mirror = {
    postcssPlugin: 'mirror',
    OnceExit(root, { result }) {
        if (/\.rtl\.scss($|\?)/.test(result.opts.from ?? '')) root.replaceWith(postcss([rtlcss()]).process(root, { from: undefined }).root);
    },
};

export default defineConfig({
    plugins: [
        vue(),
        laravel({
            input: [
                'resources/css/app.scss', 'resources/css/app.rtl.scss', 'resources/css/site.scss', 'resources/css/site.rtl.scss',
                'resources/js/app.js', 'resources/js/site.js', 'resources/js/booking.js', 'resources/js/website.js',
            ],
            refresh: true,
        }),
    ],
    css: {
        postcss: { plugins: [mirror] },
        preprocessorOptions: {
            // Bootstrap 5.3 still uses @import and old colour functions internally.
            scss: { quietDeps: true, silenceDeprecations: ['import', 'global-builtin', 'color-functions', 'if-function'] },
        },
    },
    server: { watch: { ignored: ['**/storage/framework/views/**'] } },
});
