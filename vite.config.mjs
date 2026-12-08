import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';

export default defineConfig({
    // IPv4 on purpose: on Windows "localhost" resolves to [::1], and browsers refuse an IPv6 address in
    // the Content-Security-Policy (App\Http\Middleware\SecurityHeaders), so every asset was blocked.
    server: { host: '127.0.0.1' },
    plugins: [
        laravel({
            input: ['resources/css/app.css', 'resources/js/app.js'],
            refresh: [
                'resources/views/**/*.blade.php',
                'app/Livewire/**/*.php',
                'app/Providers/NativeAppServiceProvider.php',
            ],
        }),
    ],
});
