import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';
import tailwindcss from '@tailwindcss/vite';

export default defineConfig({
    plugins: [
        tailwindcss(),
        laravel({
            input: [
                'resources/css/app.css',
                'resources/css/cardapio.css',
                'resources/js/app.js',
                'resources/js/cardapio/index.js',
                'resources/js/pizza-svg-painel.js',
                'resources/js/garcom-push.js',
                'resources/js/ponto-facial.js',
                'resources/css/filament/admin/theme.css',
                'resources/css/filament/garcom/theme.css',
                'resources/css/filament/cozinha/theme.css',
            ],
            refresh: true,
        }),
    ],
});
