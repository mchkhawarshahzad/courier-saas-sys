import { defineConfig, devices } from '@playwright/test';

// Its own database and port, so a run never touches development data.
const port = 8100;
const livePort = 8180;
const env = {
    APP_ENV: 'local', APP_DEBUG: 'true', APP_URL: `http://courier.localhost:${port}`, CENTRAL_DOMAIN: 'courier.localhost',
    DB_DATABASE: process.env.E2E_DATABASE ?? 'courier_e2e', QUEUE_CONNECTION: 'sync', CACHE_STORE: 'array', SESSION_DRIVER: 'file',
    MAIL_MAILER: 'log', MAIL_LOG_CHANNEL: 'mail', PHP_CLI_SERVER_WORKERS: '4',
    BROADCAST_CONNECTION: 'reverb', REVERB_APP_ID: 'e2e', REVERB_APP_KEY: 'e2e-key', REVERB_APP_SECRET: 'e2e-secret', REVERB_SERVER_HOST: '127.0.0.1', REVERB_SERVER_PORT: `${livePort}`,
    REVERB_HOST: '127.0.0.1', REVERB_PORT: `${livePort}`, REVERB_SCHEME: 'http', LIVE_PATH: '', LIVE_PORT: `${livePort}`,
};
const size = (width, height, colorScheme = 'light') => ({ ...devices['Desktop Chrome'], viewport: { width, height }, colorScheme });
const pages = (name, use) => ({ name, use, testMatch: /pages\.spec/, dependencies: ['setup'] });

export default defineConfig({
    testDir: 'e2e',
    outputDir: 'storage/e2e/results',
    fullyParallel: true,
    workers: 4,
    forbidOnly: !!process.env.CI,
    reporter: [['list']],
    timeout: 20_000,
    expect: { timeout: 4000 },
    use: { baseURL: env.APP_URL, actionTimeout: 4000, navigationTimeout: 10_000, trace: 'retain-on-failure', screenshot: 'only-on-failure' },
    projects: [
        { name: 'setup', testMatch: /sign-in\.setup/ },
        { name: 'flows', use: size(1280, 800), testMatch: /(flow|controls)\.spec/ },
        pages('desktop', size(1440, 900)),
        pages('desktop-dark', size(1440, 900, 'dark')),
        pages('laptop', size(1024, 800)),
        pages('tablet-dark', size(768, 1000, 'dark')),
        pages('phone', size(360, 740)),
    ],
    webServer: [{
        // PHP's JIT compiler, which some set-ups turn on, crashes the server.
        // Not "artisan serve": it starts PHP in a process group of its own, which would outlive the test run.
        command: `php artisan migrate:fresh --force && php artisan db:seed --force && BROADCAST_CONNECTION=log php artisan db:seed --class=DemoSeeder --force && cd public && exec php -d opcache.jit_buffer_size=0 -S 127.0.0.1:${port} ../vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php 2>../storage/logs/e2e-server.log`,
        url: `http://127.0.0.1:${port}/up`,
        env: { ...process.env, ...env },
        timeout: 300_000,
        reuseExistingServer: false,
    }, {
        command: 'exec php artisan reverb:start',
        port: livePort,
        env: { ...process.env, ...env },
        reuseExistingServer: false,
    }],
});
