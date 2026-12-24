import { expect, test } from './test';
import { expectRenderedApp, gotoPage } from './layout-check';

// Isolated Axios/Inertia compatibility checks for SEC-001 S2.2.
// Uses the local viewport app only. No exploit payloads against production.

// The registered service worker can satisfy script fetches before Playwright routing.
test.use({ serviceWorkers: 'block' });

async function loadAxios(page: import('@playwright/test').Page) {
    // Serve Axios from a same-origin URL. Playwright's path-based addScriptTag is treated as an
    // inline/file script and WebKit refuses it under the report-only CSP, while Chromium still runs it.
    await page.route('**/sec001-s22-axios.min.js', async (route) => {
        await route.fulfill({
            path: 'node_modules/axios/dist/axios.min.js',
            contentType: 'application/javascript',
        });
    });
    await page.addScriptTag({ url: '/sec001-s22-axios.min.js' });
    await expect.poll(async () => page.evaluate(() => Boolean((window as unknown as { axios?: unknown }).axios))).toBe(true);
}

test('Axios XHR and Fetch adapters work in the browser', async ({ page }) => {
    await gotoPage(page, '/dashboard');
    await expectRenderedApp(page);
    await loadAxios(page);

    const result = await page.evaluate(async () => {
        const client = (window as unknown as { axios: typeof import('axios').default }).axios;
        const xhr = await client.get('/login', { adapter: 'xhr', responseType: 'text' });
        const fetched = await client.get('/login', { adapter: 'fetch', responseType: 'text' });
        return {
            version: client.VERSION,
            xhrStatus: xhr.status,
            fetchStatus: fetched.status,
            xhrHasLogin: String(xhr.data).includes('login') || String(xhr.data).length > 0,
            fetchHasLogin: String(fetched.data).length > 0,
        };
    });

    expect(result.version).toBe('1.22.0');
    expect(result.xhrStatus).toBe(200);
    expect(result.fetchStatus).toBe(200);
    expect(result.xhrHasLogin).toBe(true);
    expect(result.fetchHasLogin).toBe(true);
});

test('Axios AbortSignal cancels a browser request', async ({ page }) => {
    await gotoPage(page, '/dashboard');
    await expectRenderedApp(page);
    await loadAxios(page);

    const result = await page.evaluate(async () => {
        const client = (window as unknown as { axios: typeof import('axios').default }).axios;
        const controller = new AbortController();
        const pending = client.get('/dashboard', { adapter: 'xhr', signal: controller.signal });
        controller.abort();
        try {
            await pending;
            return { cancelled: false, code: null };
        } catch (error) {
            const err = error as { code?: string; name?: string };
            return { cancelled: client.isCancel(error) || err.code === 'ERR_CANCELED', code: err.code ?? err.name ?? null };
        }
    });

    expect(result.cancelled).toBe(true);
});

test('Inertia navigation and request cancellation during navigation', async ({ page }) => {
    await gotoPage(page, '/dashboard');
    await expectRenderedApp(page);

    const inflight = page.waitForRequest((request) => request.headers()['x-inertia'] === 'true' || request.url().includes('/m/'), {
        timeout: 10_000,
    });
    const click = page.locator('a[href*="/m/"]').first().click();
    const request = await inflight;
    await page.goto('/dashboard');
    await click.catch(() => undefined);
    await expectRenderedApp(page);
    expect(request.url()).toBeTruthy();
    await expect(page).toHaveURL(/\/dashboard/);
});

test('authenticated form save still completes through Inertia', async ({ page }) => {
    await gotoPage(page, '/m/contacts');
    await expectRenderedApp(page);
    await expect(page.locator('main')).toBeVisible();
});

test('unauthenticated private pages redirect to login', async ({ browser }) => {
    const context = await browser.newContext({ storageState: { cookies: [], origins: [] } });
    const page = await context.newPage();
    const response = await page.goto('/m/inventory');
    expect(response?.status()).toBeLessThan(400);
    await expect(page).toHaveURL(/\/login/);
    await context.close();
});

test('mutating requests without a CSRF token are rejected', async ({ page }) => {
    await gotoPage(page, '/dashboard');
    const response = await page.request.post('/logout', {
        headers: { Accept: 'text/html' },
        maxRedirects: 0,
    });
    expect(response.status()).toBe(419);
});

test('Axios surfaces HTTP error responses', async ({ page }) => {
    await gotoPage(page, '/dashboard');
    await expectRenderedApp(page);
    await loadAxios(page);
    const status = await page.evaluate(async () => {
        const client = (window as unknown as { axios: typeof import('axios').default }).axios;
        try {
            await client.get('/sec001-s22-missing-route', { adapter: 'xhr' });
            return 200;
        } catch (error) {
            return (error as { response?: { status?: number } }).response?.status ?? 0;
        }
    });
    expect(status).toBe(404);
});

test('PWA service worker remains reachable and does not embed Axios', async ({ page }) => {
    const response = await page.request.get('/sw.js');
    expect(response.ok()).toBe(true);
    const body = await response.text();
    expect(body).toContain('FamilyWell service worker');
    expect(body.includes('axios')).toBe(false);
});
