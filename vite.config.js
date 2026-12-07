import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';

export default defineConfig({
    plugins: [
        laravel({
            input: ['resources/css/app.css', 'resources/css/employee-history-print.css', 'resources/css/cmc-sdm-summary-print.css', 'resources/js/app.js'],
            refresh: true,
        }),
    ],
});
