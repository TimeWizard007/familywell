import { defineConfig } from '@playwright/test';

// Isolated WebKit viewport suite. CI still runs Chromium through playwright.config.ts.
const baseURL = process.env.VIEWPORTS_URL ?? 'http://127.0.0.1:8123';

export default defineConfig({
    testDir: 'tests/Viewports',
    fullyParallel: false,
    forbidOnly: !!process.env.CI,
    workers: 1,
    reporter: 'list',
    outputDir: 'tests/Viewports/results-webkit',
    timeout: 30_000,
    use: { baseURL, trace: 'retain-on-failure' },
    projects: [
        { name: 'auth', testMatch: /auth\.setup\.ts/ },
        {
            name: 'webkit-mobile',
            dependencies: ['auth'],
            testIgnore: /mcp-widgets|harness-negative/,
            use: {
                browserName: 'webkit',
                viewport: { width: 390, height: 844 },
                isMobile: true,
                hasTouch: true,
                deviceScaleFactor: 2,
                storageState: 'tests/Viewports/.auth/demo.json',
            },
        },
        {
            name: 'webkit-desktop',
            dependencies: ['auth'],
            testIgnore: /mcp-widgets|harness-negative/,
            use: {
                browserName: 'webkit',
                viewport: { width: 1280, height: 800 },
                storageState: 'tests/Viewports/.auth/demo.json',
            },
        },
        {
            name: 'webkit-harness',
            testMatch: /harness-negative\.spec\.ts/,
            use: { browserName: 'webkit', viewport: { width: 1280, height: 800 } },
        },
    ],
});
