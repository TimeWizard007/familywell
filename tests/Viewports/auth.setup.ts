import { expect, test as setup } from './test';
import { expectRenderedApp, gotoPage } from './layout-check';

// /demo signs in as the seeded demo family's owner. Done once (it is throttled) and shared by every test.
setup('sign in as the demo family', async ({ page }) => {
    const response = await gotoPage(page, '/demo');
    expect(response?.status(), '/demo').toBeLessThan(400);
    await expect(page).toHaveURL(/\/dashboard/);
    await expectRenderedApp(page, { signedIn: true });
    await expect(page.getByText('The Millers').first()).toBeVisible();
    await page.context().storageState({ path: 'tests/Viewports/.auth/demo.json' });
});
