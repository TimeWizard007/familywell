import { expect, test } from './test';
import { expectHttpOk, expectRenderedApp, gotoPage } from './layout-check';

// Negative controls: the harness must reject broken isolated responses. These pages
// are fulfilled in the browser; they do not need the demo family or a writable app.
test.use({ storageState: { cookies: [], origins: [] } });

async function expectRejected(page: import('@playwright/test').Page, path: string, signedIn = true) {
    let failed = false;
    try {
        const response = await gotoPage(page, path);
        await expectHttpOk(response, path);
        await expectRenderedApp(page, { signedIn });
    } catch {
        failed = true;
    }
    expect(failed, `${path} must not pass the harness`).toBe(true);
}

test('harness rejects an HTTP 500 page', async ({ page }) => {
    await page.route('**/sec001-negative/500', async (route) => {
        await route.fulfill({
            status: 500,
            contentType: 'text/html',
            body: '<!doctype html><html><body><h1>500 SERVER ERROR</h1><p>Internal Server Error</p></body></html>',
        });
    });
    await expectRejected(page, '/sec001-negative/500');
});

test('harness rejects a blank page', async ({ page }) => {
    await page.route('**/sec001-negative/blank', async (route) => {
        await route.fulfill({
            status: 200,
            contentType: 'text/html',
            body: '<!doctype html><html><body></body></html>',
        });
    });
    await expectRejected(page, '/sec001-negative/blank');
});

test('harness rejects an unexpected login redirect', async ({ page }) => {
    await page.route('**/sec001-negative/app', async (route) => {
        await route.fulfill({
            status: 200,
            contentType: 'text/html',
            body: '<!doctype html><html><body><div id="app" data-page=\'{"component":"auth/login"}\'><h1>Sign in</h1><p>Continue to FamilyWell</p></div></body></html>',
        });
    });
    await page.route('**/login', async (route) => {
        await route.fulfill({
            status: 200,
            contentType: 'text/html',
            body: '<!doctype html><html><body><div id="app" data-page=\'{"component":"auth/login"}\'><h1>Sign in</h1><p>Continue to FamilyWell</p></div></body></html>',
        });
    });
    await gotoPage(page, '/sec001-negative/app');
    await page.evaluate(() => history.replaceState({}, '', '/login'));
    let failed = false;
    try {
        await expectRenderedApp(page, { signedIn: true });
    } catch {
        failed = true;
    }
    expect(failed, 'login redirect must not pass as an authenticated page').toBe(true);
});

test('harness rejects missing application content', async ({ page }) => {
    await page.route('**/sec001-negative/empty-app', async (route) => {
        await route.fulfill({
            status: 200,
            contentType: 'text/html',
            body: '<!doctype html><html><body><div id="app"></div><p>placeholder text that is long enough to fool a length check</p></body></html>',
        });
    });
    await expectRejected(page, '/sec001-negative/empty-app');
});

test('harness rejects failed JavaScript initialization', async ({ page }) => {
    await page.route('**/sec001-negative/no-js', async (route) => {
        await route.fulfill({
            status: 200,
            contentType: 'text/html',
            body: '<!doctype html><html><body><div id="app" data-page=""><p>FamilyWell shell without a usable Inertia payload for the page</p></div></body></html>',
        });
    });
    await expectRejected(page, '/sec001-negative/no-js');
});
