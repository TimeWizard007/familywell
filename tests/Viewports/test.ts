import { test as base, expect } from '@playwright/test';

// Playwright 1.62–1.64 enable PushManager on desktop WebKit through an inspector-only
// override. A registered service worker plus PushManager.getSubscription() then kills
// the WebContent process (microsoft/playwright#44703). FamilyWell's notifications page
// makes that call. Viewport checks still have to open the real page, so desktop WebKit
// stubs only getSubscription() and leaves the rest of the app alone.
export const test = base.extend({
    // Playwright's fixture callback is named `use` in the docs; rename it so
    // eslint's React hooks rule does not treat the fixture API as a Hook call.
    page: async ({ page, browserName, isMobile }, provide) => {
        if (browserName === 'webkit' && !isMobile) {
            await page.addInitScript(() => {
                const proto = window.PushManager?.prototype;
                if (proto) {
                    proto.getSubscription = async () => null;
                }
            });
        }
        await provide(page);
    },
});

export { expect };
export type { Page } from '@playwright/test';
