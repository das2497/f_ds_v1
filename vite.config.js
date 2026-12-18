import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';

export default defineConfig({
    plugins: [
        laravel({
            input: [
                'resources/css/app.css',
                'resources/js/app.js',
                'resources/js/charts-dashboard.js',
                'resources/js/charts-utm.js',
                'resources/js/charts-demand.js',
                'resources/js/charts-ga4.js',
                'resources/js/ai-research-chat.js',
                'resources/js/vendor-research.js',
                'resources/js/admin-design-canvas.js',
                'resources/js/customer-design-canvas.js',
                'resources/js/admin-image-crop.js',
                'resources/js/rich-text-editor.js',
            ],
            refresh: true,
        }),
    ],
});
