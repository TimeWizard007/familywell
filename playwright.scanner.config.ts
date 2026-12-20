import { defineConfig } from '@playwright/test';

export default defineConfig({
    testDir: 'tests/Scanner',
    fullyParallel: false,
    reporter: 'list',
    use: { headless: true },
    projects: [
        { name: 'chromium', use: { browserName: 'chromium' } },
        { name: 'webkit', use: { browserName: 'webkit' } },
    ],
});
