import { expectCleanLayout, expectHttpOk, expectRenderedApp, gotoPage, settle } from './layout-check';
import { expect, type Page, test } from './test';

// Every page of the app. Adding a page? Add it here too, or it isn't covered.
const PAGES: [string, string][] = [
    ['dashboard', '/dashboard'],
    ['family-members', '/family/members'],
    ['family-modules', '/family/modules'],
    ['notifications', '/notifications'],
    ['search', '/search?q=banana'],
    ['birthdays', '/m/birthdays'],
    ['days', '/m/days'],
    ['calendar', '/m/calendar'],
    ['contacts', '/m/contacts'],
    ['inventory', '/m/inventory'],
    ['inventory-items', '/m/inventory/items'],
    ['inventory-categories', '/m/inventory/categories'],
    ['inventory-warehouses', '/m/inventory/warehouses'],
    ['inventory-locations', '/m/inventory/locations'],
    ['inventory-products', '/m/inventory/products'],
    ['inventory-products-new', '/m/inventory/products?new=1'],
    ['inventory-assets', '/m/inventory/assets'],
    ['inventory-asset-register', '/m/inventory/assets/register'],
    ['inventory-warranties', '/m/inventory/assets/warranties'],
    ['inventory-maintenance', '/m/inventory/assets/maintenance'],
    ['inventory-asset-summaries', '/m/inventory/assets/summaries'],
    ['inventory-movements', '/m/inventory/movements'],
    ['inventory-receive', '/m/inventory/receive'],
    ['inventory-scan', '/m/inventory/scan'],
    ['inventory-labels', '/m/inventory/labels'],
    ['inventory-needs-attention', '/m/inventory/needs-attention'],
    ['inventory-replenishment', '/m/inventory/replenishment'],
    ['inventory-settings', '/m/inventory/settings'],
    ['notes', '/m/notes'],
    ['wallet', '/m/wallet'],
    ['wallet-new', '/m/wallet/new'],
    ['projects', '/m/projects'],
    ['recipes', '/m/recipes'],
    ['recipes-new', '/m/recipes/new'],
    ['shopping', '/m/shopping'],
    ['shopping-shops', '/m/shopping/shops'],
    ['shopping-dictionary', '/m/shopping/dictionary'],
    ['shopping-settings', '/m/shopping/settings'],
    ['shopping-your-shops', '/m/shopping/settings/shops'],
    ['shopping-units', '/m/shopping/settings/units'],
    ['shopping-departments', '/m/shopping/settings/departments'],
    ['spending', '/m/spending'],
    ['spending-settings', '/m/spending/settings'],
    ['tasks', '/m/tasks'],
    // FW-003 P4: Web Push / notification action confirm surface (GET never mutates).
    ['task-reminder-action', '/m/task-reminders/action?a=snooze_15&task=0'],
    ['vehicles', '/m/vehicles'],
    ['vehicles-new', '/m/vehicles/new'],
    ['vehicles-providers', '/m/vehicles/providers'],
    ['vehicles-settings', '/m/vehicles/settings'],
    ['vehicles-fuel-cards', '/m/vehicles/fuel-cards'],
    ['vehicles-fuel-cards-new', '/m/vehicles/fuel-cards/new'],
    ['vehicles-fuel-conversions', '/m/vehicles/fuel-conversions'],
    ['vehicles-fuel-conversions-new', '/m/vehicles/fuel-conversions/new'],
    ['expense-import', '/m/expense-import'],
    ['expense-import-settings', '/m/expense-import/settings'],
    ['settings', '/settings'],
    ['settings-whats-new', '/settings/whats-new'],
    ['settings-profile', '/settings/profile'],
    ['settings-sign-in', '/settings/sign-in'],
    ['onboarding-about', '/onboarding/about'],
    // Onboarding steps as the demo owner: ?preview=1 renders a step for someone already onboarded (GET only).
    ['onboarding-welcome', '/onboarding?preview=1'],
    ['onboarding-family', '/onboarding/create?preview=1'],
    ['onboarding-invite', '/onboarding/invite?preview=1'],
    ['onboarding-modules', '/onboarding/modules?preview=1'],
    ['onboarding-install', '/onboarding/install?preview=1'],
    ['onboarding-notifications', '/onboarding/notifications?preview=1'],
    ['onboarding-ready', '/onboarding/ready?preview=1'],
    ['settings-appearance', '/settings/appearance'],
    ['settings-language', '/settings/language'],
    ['settings-notifications', '/settings/notifications'],
    ['settings-connected-apps', '/settings/connected-apps'],
    ['settings-media', '/settings/media'],
    ['settings-billing', '/settings/billing'],
    ['settings-recently-deleted', '/settings/recently-deleted'],
    // Settings redesign (design boards 11 + 12): the family hub and the pages it and Me opened.
    ['settings-family', '/settings/family'],
    ['settings-family-look', '/settings/family/look'],
    ['settings-family-region', '/settings/family/region'],
    ['settings-home', '/settings/home'],
    ['settings-delete-account', '/settings/delete-account'],
];

// Detail pages: opened from their index via the first matching link, so they follow the seeded data's ids.
// An optional 4th item is a sub-page path appended to that link (e.g. a car's /timeline).
const DETAILS: [string, string, RegExp, string?][] = [
    ['calendar-event', '/m/calendar', /\/m\/calendar\/events\/\d+$/],
    ['calendar-external-event', '/m/calendar', /\/m\/calendar\/external\/\d+$/],
    ['note', '/m/notes', /\/m\/notes\/\d+$/],
    ['wallet-card', '/m/wallet', /\/m\/wallet\/\d+$/],
    ['wallet-card-edit', '/m/wallet', /\/m\/wallet\/\d+$/, '/edit'],
    ['wallet-card-present', '/m/wallet', /\/m\/wallet\/\d+$/, '/present'],
    ['project', '/m/projects', /\/m\/projects\/\d+$/],
    ['recipe', '/m/recipes', /\/m\/recipes\/\d+$/],
    ['shopping-list', '/m/shopping', /\/m\/shopping\/lists\/\d+$/],
    ['shopping-shop', '/m/shopping/shops', /\/m\/shopping\/shops\/\d+$/],
    ['shopping-shop-aisles', '/m/shopping/settings/shops', /\/m\/shopping\/shops\/\d+\/aisles$/],
    ['spending-list', '/m/spending', /\/m\/spending\/events\/\d+$/],
    ['task-list', '/m/tasks', /\/m\/tasks\/lists\/\d+$/],
    ['vehicle', '/m/vehicles', /\/m\/vehicles\/\d+$/],
    ['vehicle-history', '/m/vehicles', /\/m\/vehicles\/\d+$/, '/timeline'],
    ['vehicle-fuel', '/m/vehicles', /\/m\/vehicles\/\d+$/, '/fuel'],
    ['vehicle-analytics', '/m/vehicles', /\/m\/vehicles\/\d+$/, '/analytics'],
    ['fuel-card', '/m/vehicles/fuel-cards', /\/m\/vehicles\/fuel-cards\/\d+$/],
    ['fuel-card-edit', '/m/vehicles/fuel-cards', /\/m\/vehicles\/fuel-cards\/\d+$/, '/edit'],
    ['inventory-item', '/m/inventory/items', /\/m\/inventory\/items\/\d+$/],
    ['inventory-product', '/m/inventory/products', /\/m\/inventory\/products\/[a-f0-9]+$/],
    ['inventory-asset', '/m/inventory/assets', /\/m\/inventory\/assets\/[a-f0-9]+$/],
    ['inventory-location', '/m/inventory/locations', /\/m\/inventory\/l\/[a-f0-9]+$/],
    ['inventory-warehouse', '/m/inventory/warehouses', /\/m\/inventory\/(w|warehouses)\/[a-f0-9]+$/],
    ['expense-import-review', '/m/expense-import', /\/m\/expense-import\/batches\/\d+$/],
];

const shoot = async (page: import('@playwright/test').Page, name: string, project: string) => {
    // Full page plus the first screen: look at both widths before calling UI work done.
    // scale:'css' keeps WebKit under its 32767px screenshot ceiling when deviceScaleFactor is 2
    // (mobile projects). Layout assertions use CSS geometry; evidence screenshots match that.
    const shot = { scale: 'css' as const };
    await page.screenshot({ path: `tests/Viewports/screenshots/${name}-${project}.png`, fullPage: true, ...shot });
    await page.screenshot({ path: `tests/Viewports/screenshots/${name}-${project}-fold.png`, ...shot });
};

for (const [name, path] of PAGES) {
    test(name, async ({ page }, info) => {
        const response = await gotoPage(page, path);
        await expectHttpOk(response, path);
        await expectRenderedApp(page);
        await expectCleanLayout(page, () => shoot(page, name, info.project.name));
    });
}

for (const [name, index, href, sub = ''] of DETAILS) {
    test(name, async ({ page }, info) => {
        const indexResponse = await gotoPage(page, index);
        await expectHttpOk(indexResponse, index);
        await expectRenderedApp(page);
        const findDetail = async () => {
            const links = await page.locator('a[href]').evaluateAll((as) => as.map((a) => (a as HTMLAnchorElement).href));
            return links.find((h) => href.test(new URL(h).pathname));
        };
        let url = await findDetail();
        if (!url) {
            await expect
                .poll(findDetail, { timeout: 5000 })
                .toBeTruthy()
                .catch(() => undefined);
            url = await findDetail();
        }
        test.skip(!url, `no ${name} link on ${index} in the seeded data`);
        const detailResponse = await gotoPage(page, url! + sub);
        await expectHttpOk(detailResponse, url! + sub);
        await expectRenderedApp(page);
        if (name === 'wallet-card' || name === 'wallet-card-present') {
            const code = page.locator('[data-wallet-code]');
            if (await code.count()) await expect(code).toHaveAttribute('data-wallet-code', 'ready');
        }
        if (name === 'wallet-card') {
            const photos = page.locator('img[src*="/photos/"]');
            for (let i = 0; i < (await photos.count()); i++) {
                await expect
                    .poll(async () => photos.nth(i).evaluate((img: HTMLImageElement) => img.complete && img.naturalWidth > 0))
                    .toBeTruthy();
            }
            await expect(page.getByText(/^(EAN-8|EAN-13|UPC-A|UPC-E|CODE 128|CODE 39|QR CODE|KOD QR|DATA MATRIX|AZTEC|PDF417)$/i)).toHaveCount(0);
        }
        await expectCleanLayout(page, () => shoot(page, name, info.project.name));
    });
}

for (const scheme of ['light', 'dark'] as const) {
    test(`wallet-card-present-${scheme}`, async ({ page }, info) => {
        await page.addInitScript((mode) => localStorage.setItem('appearance', mode), scheme);
        const indexResponse = await gotoPage(page, '/m/wallet');
        await expectHttpOk(indexResponse, '/m/wallet');
        await expectRenderedApp(page);
        const hrefs = await page.locator('a[href]').evaluateAll((as) => as.map((a) => (a as HTMLAnchorElement).href));
        const card = hrefs.find((h) => /\/m\/wallet\/\d+$/.test(new URL(h).pathname));
        test.skip(!card, 'no wallet card link in the seeded data');
        const present = `${card}/present`;
        const presentResponse = await gotoPage(page, present);
        await expectHttpOk(presentResponse, present);
        await expectRenderedApp(page);
        const code = page.locator('[data-wallet-code]');
        if (await code.count()) await expect(code).toHaveAttribute('data-wallet-code', 'ready');
        await expect(page.locator('.bg-white').first()).toHaveCSS('background-color', 'rgb(255, 255, 255)');
        await expect(page.getByText(/^(EAN-8|EAN-13|UPC-A|UPC-E|CODE 128|CODE 39|QR CODE|DATA MATRIX|AZTEC|PDF417)$/i)).toHaveCount(0);
        await expectCleanLayout(page, () => shoot(page, `wallet-card-present-${scheme}`, info.project.name));
    });
}

test.describe('signed out', () => {
    test.use({ storageState: { cookies: [], origins: [] } });
    for (const [name, path] of [['login', '/login']] as const) {
        test(name, async ({ page }, info) => {
            const response = await gotoPage(page, path);
            await expectHttpOk(response, path);
            await expectRenderedApp(page, { signedIn: false });
            await expect(page.locator('input[type="email"], input[name="email"]').first()).toBeVisible();
            await expectCleanLayout(page, () => shoot(page, name, info.project.name));
        });
    }
});

// The phone navigation overlays: the sidebar drawer and the bottom bar's More sheet. They only exist below md,
// so desktop skips them. Besides the layout check, every row/card must be a comfortable tap target (>= 48px).
test.describe('phone navigation', () => {
    test.skip(({ isMobile }) => !isMobile, 'phone-only overlays');

    const minHeights = async (page: import('@playwright/test').Page, selector: string) =>
        page.locator(selector).evaluateAll((els) => els.map((e) => [e.textContent?.trim(), Math.round(e.getBoundingClientRect().height)] as const));

    test('nav-drawer', async ({ page }, info) => {
        // A page opened straight (no history) gets the family top bar on phones, and a page reached from inside the app
        // gets a back button (lib/nav-origin); a page with its own header actions (a project) keeps the sidebar toggle.
        const projectsResponse = await gotoPage(page, '/m/projects');
        await expectHttpOk(projectsResponse, '/m/projects');
        await expectRenderedApp(page);
        const project = await page.locator('a[href*="/m/projects/"]').first().getAttribute('href');
        const projectResponse = await gotoPage(page, project!);
        await expectHttpOk(projectResponse, project!);
        await expectRenderedApp(page);
        await page.getByRole('button', { name: 'Toggle Sidebar' }).click();
        const drawer = page.locator('[data-mobile="true"]');
        await expect(drawer).toBeVisible();
        await expectCleanLayout(page, () => shoot(page, 'nav-drawer', info.project.name));
        for (const [label, h] of await minHeights(page, '[data-mobile="true"] [data-sidebar="menu-button"]')) {
            expect(h, `drawer row "${label}"`).toBeGreaterThanOrEqual(48);
        }
        // The "more below" fade: on while the list can scroll further, off once it reaches the bottom (and never
        // shown when everything fits).
        const list = drawer.locator('[data-sidebar="content"]');
        const scrolls = await list.evaluate((e) => e.scrollHeight > e.clientHeight + 1);
        if (scrolls) {
            await expect(list).toHaveAttribute('data-more', 'true');
            await list.evaluate((e) => e.scrollTo(0, e.scrollHeight));
        }
        await expect(list).not.toHaveAttribute('data-more');
    });

    test('nav-more', async ({ page }, info) => {
        const dashboardResponse = await gotoPage(page, '/dashboard');
        await expectHttpOk(dashboardResponse, '/dashboard');
        await expectRenderedApp(page);
        await page.locator('nav').getByRole('button', { name: 'More' }).click();
        await expect(page.getByRole('dialog')).toBeVisible();
        await expectCleanLayout(page, () => shoot(page, 'nav-more', info.project.name));
        for (const [label, h] of await minHeights(page, '[role="dialog"] .grid > a')) {
            expect(h, `More card "${label}"`).toBeGreaterThanOrEqual(48);
        }
        for (const [label, h] of await minHeights(page, 'nav a, nav button')) {
            expect(h, `bottom bar "${label}"`).toBeGreaterThanOrEqual(44); // the pill cells; the + is 56px
        }
    });
});

// Family settings > Module settings: one link per enabled module that has a settings page (pages/settings/family.tsx).
// Every link must open a real page, so a module that moves or drops its settings URL fails here.
test('settings-modules', async ({ page }) => {
    const familyResponse = await gotoPage(page, '/settings/family');
    await expectHttpOk(familyResponse, '/settings/family');
    await expectRenderedApp(page);
    const group = page.getByRole('group', { name: 'Module settings' });
    await expect(group).toBeVisible();
    const hrefs = await group.getByRole('link').evaluateAll((as) => as.map((a) => (a as HTMLAnchorElement).getAttribute('href')!));
    expect(hrefs.length).toBeGreaterThan(0);
    for (const href of hrefs) {
        const res = await gotoPage(page, href);
        expect(res?.status(), href).toBe(200);
        await expect(page).toHaveURL(new RegExp(`${href.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')}(?:\\?|$)`));
        await expectRenderedApp(page);
        await settle(page);
    }
});

// FW-003 P5.1: authenticated confirm page (ok=true) at mobile + desktop — not the task=0 smoke URL.
test('task-reminder-action-authenticated', async ({ page }, info) => {
    const listHref = await nthTaskListHref(page, 0);
    const listId = listHref.match(/\/lists\/(\d+)/)?.[1];
    expect(listId).toBeTruthy();

    await gotoPage(page, listHref);
    await expectRenderedApp(page);

    const title = `FW003 confirm ${info.project.name} ${Date.now()}`;
    const dueDate = '2030-06-15';
    const dueTime = '15:00';
    const xsrf = (await page.context().cookies()).find((c) => c.name === 'XSRF-TOKEN')?.value;
    expect(xsrf, 'XSRF-TOKEN cookie').toBeTruthy();

    const create = await page.request.post(`/m/tasks/lists/${listId}/tasks`, {
        form: {
            title,
            due_date: dueDate,
            due_time: dueTime,
            remind_offset_minutes: '15',
        },
        headers: {
            'X-XSRF-TOKEN': decodeURIComponent(xsrf!),
            Accept: 'text/html, application/xhtml+xml',
        },
        maxRedirects: 5,
    });
    expect(create.ok(), `create task status ${create.status()}`).toBeTruthy();

    await gotoPage(page, listHref);
    await expectRenderedApp(page);
    await expect(page.getByRole('button', { name: title })).toBeVisible();

    const task = await inertiaTaskByTitle(page, title);
    expect(task?.id, 'created task id').toBeTruthy();
    expect(task?.remind_offset_minutes).toBe(15);

    const occ = typeof task.remind_occurrence_key === 'string' && task.remind_occurrence_key ? task.remind_occurrence_key : `${dueDate}T${dueTime}`;
    const actionResponse = await gotoPage(page, `/m/task-reminders/action?a=snooze_15&task=${task.id}&occ=${encodeURIComponent(occ)}`);
    await expectHttpOk(actionResponse, 'task-reminder-action');
    await expectRenderedApp(page);
    await expect(page.getByTestId('remind-action-confirm')).toBeVisible();
    await expect(page.getByText(title)).toBeVisible();
    await expectCleanLayout(page, () => shoot(page, 'task-reminder-action-authenticated', info.project.name));
});

// FW-004: the authenticated task-sheet reminder picker, at the phone and desktop projects.
test('reminder-sheet', async ({ page }) => {
    const listHref = await nthTaskListHref(page, 0);
    const listId = listHref.match(/\/lists\/(\d+)/)?.[1];
    expect(listId).toBeTruthy();
    await gotoPage(page, listHref);
    await expectRenderedApp(page);

    const title = `FW004 sheet ${Date.now()}`;
    const xsrf = (await page.context().cookies()).find((c) => c.name === 'XSRF-TOKEN')?.value;
    expect(xsrf, 'XSRF-TOKEN cookie').toBeTruthy();
    const create = await page.request.post(`/m/tasks/lists/${listId}/tasks`, {
        form: { title, due_date: '2030-06-15', due_time: '15:00', remind_offset_minutes: '15' },
        headers: { 'X-XSRF-TOKEN': decodeURIComponent(xsrf!), Accept: 'text/html' },
        maxRedirects: 5,
    });
    expect(create.ok(), `create task status ${create.status()}`).toBeTruthy();

    const openTask = async () => {
        await gotoPage(page, listHref);
        await expectRenderedApp(page);
        await page.getByRole('button', { name: title }).first().click();
        await expect(page.getByTestId('reminder-field')).toBeVisible();
    };
    const openPicker = async () => {
        if (!(await page.getByTestId('reminder-picker').count())) {
            await page.getByTestId('reminder-field').click();
        }
        await expect(page.getByTestId('reminder-picker')).toBeVisible();
    };
    const done = () => page.getByRole('button', { name: 'Done', exact: true });

    await openTask();
    await openPicker();
    await expectCleanLayout(page);

    const labels = await page.getByRole('group', { name: 'Reminder' }).getByRole('button').allTextContents();
    expect(labels.map((s) => s.trim())).toEqual([
        'Off',
        'At due time',
        '5 minutes before',
        '15 minutes before',
        '30 minutes before',
        '1 hour before',
        '2 hours before',
        '1 day before',
        '1 week before',
        'Custom…',
    ]);
    await expect(page.getByRole('button', { name: '15 minutes before', exact: true })).toHaveAttribute('aria-pressed', 'true');
    const heights = await page
        .getByTestId('reminder-picker')
        .getByRole('button')
        .evaluateAll((els) => els.map((el) => Math.round(el.getBoundingClientRect().height)));
    expect(Math.min(...heights)).toBeGreaterThanOrEqual(44);
    await expect(page.getByTestId('reminder-picker').locator('[data-scroll-x]')).toHaveCount(0);

    const snoozeOrder = () =>
        page.locator('[data-testid="reminder-snooze"] [role="group"] button').evaluateAll((els) => els.map((el) => el.getAttribute('data-testid')));
    expect(await snoozeOrder()).toEqual(['snooze-5', 'snooze-10', 'snooze-default', 'snooze-30', 'snooze-60']);
    await expect(page.getByTestId('snooze-default')).toHaveAttribute('aria-pressed', 'false');
    await expect(page.getByTestId('snooze-cancel')).toHaveCount(0);

    await page.getByTestId('reminder-advanced-toggle').click();
    await expect(page.getByTestId('reminder-advanced-toggle')).toHaveAttribute('aria-expanded', 'true');
    await expect(page.getByTestId('remind-notify-at-due')).toBeVisible();
    await expect(page.getByTestId('remind-repeat-every')).toBeVisible();
    await expect(page.getByTestId('remind-overdue-every')).toBeVisible();
    await page.getByTestId('reminder-advanced-toggle').click();
    await expect(page.getByTestId('reminder-advanced')).toHaveCount(0);

    await page.getByRole('button', { name: 'Custom…' }).click();
    await page.getByTestId('reminder-custom').fill('45');
    await page.getByTestId('reminder-custom').blur();
    await expect(page.getByTestId('reminder-preview')).toContainText('45 minutes before');
    await expect(page.getByRole('button', { name: 'Custom…' })).toHaveAttribute('aria-pressed', 'true');
    await done().click();
    await expect(page.getByTestId('reminder-field')).toContainText('45 minutes before');
    await page.getByRole('button', { name: 'Save', exact: true }).click();
    await expect(page.getByRole('dialog')).toBeHidden();

    await openTask();
    await expect(page.getByTestId('reminder-field')).toContainText('45 minutes before');
    await openPicker();
    await expect(page.getByRole('button', { name: 'Custom…' })).toHaveAttribute('aria-pressed', 'true');
    await expect(page.getByTestId('reminder-custom')).toHaveValue('45');

    await page.getByRole('button', { name: '15 minutes before', exact: true }).click();
    await page.getByTestId('snooze-30').click();
    await expect(page.getByTestId('snooze-30')).toHaveAttribute('aria-pressed', 'true');
    await expect(page.getByTestId('snooze-15')).toHaveAttribute('aria-pressed', 'false');
    expect(await snoozeOrder()).toEqual(['snooze-5', 'snooze-10', 'snooze-15', 'snooze-30', 'snooze-60']);
    await expect(page.getByTestId('snooze-cancel')).toBeVisible();
    await done().click();
    await expect(page.getByTestId('reminder-field')).toContainText('15 minutes before');
    await expect(page.getByTestId('reminder-field')).toContainText('Snoozed');

    await openPicker();
    await page.getByTestId('snooze-cancel').click();
    await expect(page.getByTestId('snooze-cancel')).toHaveCount(0);
    await expect(page.getByTestId('snooze-default')).toHaveAttribute('aria-pressed', 'false');
    await done().click();

    await page.getByTestId('reminder-field').focus();
    await page.keyboard.press('Enter');
    await expect(page.getByTestId('reminder-picker')).toBeVisible();
    await page.getByRole('button', { name: 'Off', exact: true }).focus();
    expect(await page.evaluate(() => getComputedStyle(document.activeElement!).boxShadow !== 'none')).toBe(true);
    await done().focus();
    await page.keyboard.press('Enter');
    await expect(page.getByTestId('reminder-picker')).toHaveCount(0);
    await expect(page.getByTestId('reminder-field')).toBeFocused();

    expect(await page.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth + 1)).toBe(true);
});

test('shopping-item-sheet', async ({ page }, info) => {
    const xsrfOf = async () => decodeURIComponent((await page.context().cookies()).find((c) => c.name === 'XSRF-TOKEN')?.value ?? '');
    await gotoPage(page, '/m/shopping');
    await expectRenderedApp(page);
    const xsrf = await xsrfOf();
    expect(xsrf, 'XSRF-TOKEN cookie').toBeTruthy();

    const title = `FW005 list ${info.project.name} ${Date.now()}`;
    const store = `FW005 shop ${info.project.name} ${Date.now()}`;
    const created = await page.request.post('/m/shopping/lists', {
        form: { name: title, store },
        headers: { 'X-XSRF-TOKEN': xsrf, Accept: 'text/html' },
        maxRedirects: 5,
    });
    expect(created.ok(), `create list status ${created.status()}`).toBeTruthy();
    const listId = created.url().match(/\/lists\/(\d+)/)?.[1];
    expect(listId).toBeTruthy();

    const addAisle = async (name: string) => {
        const res = await page.request.post(`/m/shopping/lists/${listId}/aisles`, {
            data: { name, icon: 'cup-soda', store },
            headers: { 'X-XSRF-TOKEN': await xsrfOf(), Accept: 'application/json' },
        });
        expect(res.ok(), `aisle ${name} status ${res.status()}`).toBeTruthy();
        return res.json();
    };
    const first = await addAisle('Napoje gazowane');
    const slug = (first.aisles as { name: string; slug: string }[]).find((a) => a.name === 'Napoje gazowane')?.slug;
    expect(slug).toBeTruthy();

    const item = await page.request.post(`/m/shopping/lists/${listId}/items`, {
        form: { name: 'Cola', quantity: '3 zgrzewki', department: slug!, store },
        headers: { 'X-XSRF-TOKEN': await xsrfOf(), Accept: 'text/html' },
        maxRedirects: 5,
    });
    expect(item.ok(), `create item status ${item.status()}`).toBeTruthy();

    const openAdd = async () => {
        await gotoPage(page, `/m/shopping/lists/${listId}`);
        await expectRenderedApp(page);
        await page.getByRole('button', { name: 'Add item…' }).click();
        await expect(page.getByRole('dialog')).toBeVisible();
        await expect(page.getByTestId('department-selected')).toBeVisible();
    };
    const noPageOverflow = async () => {
        expect(await page.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth + 1)).toBe(true);
    };

    await openAdd();
    await expect(page.getByTestId('department-search')).toHaveCount(0);
    await page.getByTestId('department-selected').click();
    const chip = page.getByTestId(`department-${slug}`);
    await expect(chip).toBeVisible();
    await expect(chip).toContainText('Napoje gazowane');
    await expect(page.getByTestId('department-chips').locator('[data-scroll-x]')).toHaveCount(0);
    expect(await page.getByTestId('department-chips').evaluate((el) => getComputedStyle(el).overflowY)).toBe('auto');
    const box = await page.getByTestId('quantity-increase').boundingBox();
    expect(box && box.width >= 44 && box.height >= 44).toBe(true);
    await page.getByTestId('quantity-mode-text').click();

    const quantity = page.getByTestId('quantity-input');
    await quantity.fill('3 zgrzewki');
    await page.getByTestId('quantity-increase').click();
    await expect(quantity).toHaveValue('4 zgrzewki');
    await page.getByTestId('quantity-decrease').click();
    await expect(quantity).toHaveValue('3 zgrzewki');
    await quantity.fill('1,5 kg');
    await page.getByTestId('quantity-increase').click();
    await expect(quantity).toHaveValue('2,5 kg');
    await quantity.fill('1.5 kg');
    await page.getByTestId('quantity-decrease').click();
    await expect(quantity).toHaveValue('0.5 kg');
    await quantity.fill('kilka');
    await expect(page.getByTestId('quantity-increase')).toBeDisabled();
    await expect(quantity).toHaveValue('kilka');
    await quantity.fill('');
    await page.getByTestId('quantity-increase').click();
    await expect(quantity).toHaveValue('1');
    await page.getByTestId('quantity-decrease').click();
    await expect(quantity).toHaveValue('0');

    await quantity.focus();
    await page.keyboard.press('Tab');
    await expect(page.getByTestId('quantity-increase')).toBeFocused();
    expect(await page.evaluate(() => getComputedStyle(document.activeElement!).boxShadow !== 'none')).toBe(true);
    await chip.focus();
    await page.keyboard.press('Shift+Tab');
    await page.keyboard.press('Tab');
    await expect(chip).toBeFocused();
    expect(await page.evaluate(() => getComputedStyle(document.activeElement!).boxShadow !== 'none')).toBe(true);
    await noPageOverflow();

    await page.keyboard.press('Escape');
    await page.keyboard.press('Escape');
    await page.getByRole('button', { name: /Cola/ }).click();
    await expect(quantity).toHaveValue('3 zgrzewki');
    await page.getByTestId('department-selected').click();
    await expect(chip).toHaveAttribute('aria-pressed', 'true');

    const widths = info.project.name === 'mobile' ? [320, 360, 390, 430] : [1280];
    for (const width of widths) {
        await page.setViewportSize({ width, height: 800 });
        await expect(chip).toBeVisible();
        await noPageOverflow();
    }

    for (let i = 0; i < 4; i++) await addAisle(`Dział ${i} z bardzo długą nazwą`);
    await openAdd();
    await page.getByTestId('department-selected').click();
    await expect(page.getByTestId('department-search')).toBeVisible();
    expect(await page.getByTestId('department-chips').evaluate((el) => getComputedStyle(el).overflowY)).toBe('auto');
    await page.getByTestId('department-search').fill('Napoje');
    await expect(chip).toBeVisible();
    await expect(page.getByTestId('department-produce')).toHaveCount(0);
    await noPageOverflow();

    await page.getByTestId('quantity-amount').fill('1,5');
    await page.getByTestId('quantity-increase').click();
    await expect(page.getByTestId('quantity-amount')).toHaveValue('2.5');
    await page.getByTestId('quantity-unit').click();
    await page.getByTestId('unit-kg').click();
    await expect(page.getByTestId('quantity-preview')).toContainText('2.5 kg');
    await expect(page.getByTestId('quantity-unit-chips')).toHaveCount(0);
    const unitName = `zgrzewki-${info.project.name}-${Date.now()}`;
    await page.getByTestId('quantity-unit').click();
    await page.getByTestId('unit-custom-name').fill(unitName);
    const createdUnit = page.waitForResponse((res) => res.url().includes('/m/shopping/units') && res.request().method() === 'POST');
    await page.getByTestId('unit-custom-add').click();
    const unitPayload = await (await createdUnit).json();
    await expect(page.getByTestId('quantity-unit')).toContainText(unitName);
    await expect(page.getByTestId('quantity-preview')).toContainText(`2.5 ${unitName}`);
    await expect(page.getByTestId('quantity-unit-chips')).toHaveCount(0);
    await page.getByTestId('quantity-unit').click();
    expect(await page.getByTestId('quantity-unit-chips').evaluate((el) => getComputedStyle(el).overflowY)).toBe('auto');
    await page.getByTestId('unit-kg').focus();
    await page.keyboard.press('Tab');
    expect(await page.evaluate(() => getComputedStyle(document.activeElement!).boxShadow !== 'none')).toBe(true);
    if (info.project.name === 'mobile') await page.setViewportSize({ width: 320, height: 800 });
    await noPageOverflow();

    if (unitPayload?.id) {
        await page.request.patch(`/m/shopping/units/${unitPayload.id}`, {
            data: { archived: true },
            headers: { 'X-XSRF-TOKEN': await xsrfOf(), Accept: 'application/json' },
        });
    }
    await page.request.delete(`/m/shopping/lists/${listId}`, {
        headers: { 'X-XSRF-TOKEN': await xsrfOf(), Accept: 'text/html' },
        maxRedirects: 5,
    });
});

test('wallet-list', async ({ page }, info) => {
    const response = await gotoPage(page, '/m/wallet');
    await expectHttpOk(response, '/m/wallet');
    await expectRenderedApp(page);
    await page.getByRole('button', { name: /^(List|Lista)$/ }).click();
    await expect(page.locator('[data-wallet-display="list"]')).toBeVisible();
    await expectCleanLayout(page, () => shoot(page, 'wallet-list', info.project.name));
    await page.getByRole('button', { name: /^(Tiles|Kafelki)$/ }).click();
    await expect(page.locator('[data-wallet-display="tile"]')).toBeVisible();
});

async function nthTaskListHref(page: Page, n: number) {
    await gotoPage(page, '/m/tasks');
    await expectRenderedApp(page);
    const hrefs = await page.locator('a[href]').evaluateAll((as) => as.map((a) => (a as HTMLAnchorElement).href));
    const href = [...new Set(hrefs.filter((h) => /\/m\/tasks\/lists\/\d+$/.test(new URL(h).pathname)))][n];
    expect(href, `task list link #${n}`).toBeTruthy();
    return href!;
}

async function inertiaTaskByTitle(page: Page, title: string) {
    const raw = await page.locator('#app').getAttribute('data-page');
    expect(raw, 'Inertia data-page').toBeTruthy();
    const parsed = JSON.parse(raw!) as { props?: { tasks?: Array<Record<string, unknown>> } };
    return (parsed.props?.tasks ?? []).find((t) => t.title === title) as
        | { id: number; remind_offset_minutes?: number; remind_occurrence_key?: string }
        | undefined;
}
