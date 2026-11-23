import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import inertia from '@inertiajs/vite';
import { wayfinder } from '@laravel/vite-plugin-wayfinder';
import tailwindcss from '@tailwindcss/vite';
import vue from '@vitejs/plugin-vue';
import laravel from 'laravel-vite-plugin';
import { bunny } from 'laravel-vite-plugin/fonts';
import { loadEnv } from 'vite';
import { defineConfig, lazyPlugins } from 'vite-plus';

export default defineConfig(({ command, mode }) => {
    const { APP_URL } = loadEnv(mode, process.cwd(), 'APP_URL');
    const appUrl = APP_URL ? new URL(APP_URL) : undefined;
    const appHost = appUrl?.hostname;
    const viteTls = command === 'serve' && appUrl?.protocol === 'https:'
        ? {
              key: readFileSync(resolve('.frankenphp/localhost.key')),
              cert: readFileSync(resolve('.frankenphp/localhost.crt')),
          }
        : undefined;

    return {
        plugins: lazyPlugins(() => [
            laravel({
                input: [
                    'resources/css/app.css',
                    'resources/js/app.ts',
                    'resources/offline.html',
                ],
                refresh: true,
                fonts: [
                    bunny('Instrument Sans', {
                        weights: [400, 500, 600],
                    }),
                ],
            }),
            inertia(),
            tailwindcss(),
            vue({
                template: {
                    transformAssetUrls: {
                        base: null,
                        includeAbsolute: false,
                    },
                },
            }),
            wayfinder({
                formVariants: true,
            }),
        ]),
        server: {
            host: true,
            port: 5173,
            strictPort: true,
            cors: true,
            https: viteTls,
            ...(appHost && {
                allowedHosts: [appHost],
                hmr: { host: appHost },
            }),
            watch: {
                ignored: [
                    '**/.agents/**',
                    '**/.claude/**',
                    '**/.cursor/**',
                    '**/.junie/**',
                    '**/vendor/**',
                ],
            },
        },
        lint: {
            ignorePatterns: [
                'vendor/**',
                'node_modules/**',
                'public/**',
                'bootstrap/ssr/**',
                'tailwind.config.js',
                'resources/js/actions/**',
                'resources/js/components/ui/*',
                'resources/js/routes/**',
                'resources/js/wayfinder/**',
            ],
            options: {
                denyWarnings: true,
                typeAware: true,
            },
        },
        fmt: {
            printWidth: 80,
            tabWidth: 4,
            singleQuote: true,
            semi: true,
            singleAttributePerLine: false,
            htmlWhitespaceSensitivity: 'css',
            ignorePatterns: [
                '.github/**',
                'composer.json',
                'resources/js/components/ui/*',
                'resources/views/mail/*',
            ],
            sortTailwindcss: {
                functions: ['clsx', 'cn', 'cva'],
                entryPoint: 'resources/css/app.css',
            },
        },
    };
});
