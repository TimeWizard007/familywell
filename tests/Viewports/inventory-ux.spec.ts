import { expectCleanLayout, expectHttpOk, expectRenderedApp, gotoPage } from './layout-check';
import { expect, test } from './test';

const DESTINATIONS = ['Products', 'Assets', 'Warehouses', 'Locations', 'Operation history', 'Warranties', 'Maintenance', 'Labels', 'Settings'];

test('inventory overview shows labeled destinations and a short Add menu', async ({ page }) => {
    const response = await gotoPage(page, '/m/inventory');
    expectHttpOk(response, '/m/inventory');
    await expectRenderedApp(page, { signedIn: true });

    const nav = page.locator('[data-inventory-nav]');
    await expect(nav).toBeVisible();
    for (const label of DESTINATIONS) {
        await expect(nav.getByRole('link', { name: label })).toBeVisible();
    }
    await expect(nav.getByRole('link', { name: 'Categories' })).toHaveCount(0);

    const scan = page.getByRole('link', { name: 'Scan' }).first();
    await expect(scan).toBeVisible();
    const add = page.locator('[data-inventory-add]');
    await expect(add).toBeVisible();
    await add.click();
    await expect(page.getByRole('menuitem', { name: 'Add product' })).toBeVisible();
    await expect(page.getByRole('menuitem', { name: 'Register asset' })).toBeVisible();
    await expect(page.getByRole('menuitem', { name: 'Add a warehouse' })).toBeVisible();
    await expect(page.getByRole('menuitem', { name: 'Add location' })).toBeVisible();
    await expect(page.getByRole('menuitem', { name: 'Scan' })).toHaveCount(0);
    await expect(page.getByRole('menuitem', { name: 'Receive' })).toHaveCount(0);

    await page.keyboard.press('Escape');
    await expectCleanLayout(page);
});

test('inventory add product opens the create form', async ({ page }) => {
    const response = await gotoPage(page, '/m/inventory/products?new=1');
    expectHttpOk(response, '/m/inventory/products?new=1');
    await expect(page.locator('#product-name')).toBeVisible();
});

test('inventory operation history uses the destination title', async ({ page }) => {
    const response = await gotoPage(page, '/m/inventory/movements');
    expectHttpOk(response, '/m/inventory/movements');
    await expect(page.getByRole('heading', { name: 'Operation history' })).toBeVisible();
});
