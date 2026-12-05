import { test, expect, Page } from '@playwright/test';

// Host base URL — override with APP_URL when Sail maps to a non-default port.
const BASE = process.env.APP_URL ?? 'http://localhost';

// Seeded admin credentials, created for admin-metrics-page verification (reused here).
const ADMIN_EMAIL = process.env.E2E_ADMIN_EMAIL ?? 'e2e-admin@example.com';
const ADMIN_PASSWORD = process.env.E2E_ADMIN_PASSWORD ?? 'password';

// Seeded non-admin credentials (see database/seeders; used for the Stats page e2e specs too).
const USER_EMAIL = process.env.E2E_USER_EMAIL ?? 'e2e-stats@example.com';
const USER_PASSWORD = process.env.E2E_USER_PASSWORD ?? 'password';

const METRIC_NAMES = ['LCP', 'INP', 'CLS', 'TTFB'];

// Logs in through the UI; returns false when the seeded user is unavailable
// so callers can skip instead of failing on fixture-less environments.
async function login(page: Page, email: string, password: string): Promise<boolean> {
    await page.goto(`${BASE}/login`);
    await page.fill('#email', email);
    await page.fill('#password', password);
    await page.click('button[type="submit"]');
    await page.waitForURL((url) => !url.pathname.includes('login'), { timeout: 15000 }).catch(() => {});
    return !page.url().includes('/login');
}

const loginAsAdmin = (page: Page) => login(page, ADMIN_EMAIL, ADMIN_PASSWORD);
const loginAsUser = (page: Page) => login(page, USER_EMAIL, USER_PASSWORD);

test.describe('Admin web vitals page', () => {
    test('redirects guests to the login page', async ({ page }) => {
        await page.goto(`${BASE}/admin/vitals`);
        await expect(page).toHaveURL(`${BASE}/login`);
    });

    test.describe('when authenticated as a non-admin', () => {
        test('is forbidden', async ({ page }) => {
            test.skip(!(await loginAsUser(page)), 'seeded non-admin test user is unavailable in this environment');

            const response = await page.goto(`${BASE}/admin/vitals`);
            expect(response?.status()).toBe(403);
        });
    });

    test.describe('when authenticated as an admin', () => {
        test.beforeEach(async ({ page }) => {
            test.skip(!(await loginAsAdmin(page)), 'seeded admin test user is unavailable in this environment');
            await page.goto(`${BASE}/admin/vitals`);
        });

        test('renders a panel for each core web vital', async ({ page }) => {
            const panels = page.locator('.admin-vitals__panel');
            await expect(panels).toHaveCount(4);

            for (const name of METRIC_NAMES) {
                await expect(page.locator('.admin-vitals__panel-title', { hasText: name })).toBeVisible();
            }
        });

        test('shows a p75 stat with rating breakdown, or an empty state, per panel', async ({ page }) => {
            const panels = page.locator('.admin-vitals__panel');
            const count = await panels.count();

            for (let i = 0; i < count; i++) {
                const panel = panels.nth(i);
                const hasStat = (await panel.locator('.admin-vitals__stat-value').count()) > 0;
                const hasEmptyState = (await panel.locator('.admin-vitals__empty').count()) > 0;
                expect(hasStat || hasEmptyState).toBe(true);

                if (hasStat) {
                    await expect(panel.locator('.admin-vitals__stat-value')).toHaveText(/^([\d.]+ms|[\d.]+|—)$/);
                    await expect(panel.locator('.admin-vitals__legend')).toContainText('Good:');
                    await expect(panel.locator('.admin-vitals__legend')).toContainText('Needs improvement:');
                    await expect(panel.locator('.admin-vitals__legend')).toContainText('Poor:');
                }
            }
        });

        // Posts an INP beacon the way the browser does (a text/plain body), so
        // the samples table always has a row to show whatever was recorded
        // before, then checks that every field of it reaches the page.
        test('lists a posted sample with every field it carried', async ({ page }) => {
            const route = `E2e/Vitals${Date.now()}`;

            const response = await page.request.post(`${BASE}/api/vitals`, {
                headers: { 'Content-Type': 'text/plain' },
                data: JSON.stringify({
                    name: 'INP',
                    value: 640,
                    route,
                    target: 'button.e2e-target',
                    type: 'pointer',
                    inputDelay: 12,
                    processing: 500,
                    presentation: 128,
                }),
            });
            expect(response.status()).toBe(204);

            await page.reload();

            const samples = page.locator('.admin-vitals__samples');
            await samples.getByRole('tab', { name: /^INP/ }).click();
            await expect(samples.getByRole('tab', { name: /^INP/ })).toHaveAttribute('aria-selected', 'true');

            const row = samples.locator('.admin-vitals__sample', { hasText: route });
            await expect(row).toHaveCount(1);
            await expect(row).toContainText('640ms');
            await expect(row).toContainText('Poor');
            await expect(row).toContainText('button.e2e-target');
            await expect(row).toContainText('pointer');
            await expect(row).toContainText('12ms');
            await expect(row).toContainText('500ms');
            await expect(row).toContainText('128ms');
            await expect(samples.locator('th', { hasText: 'Input delay' })).toBeVisible();
        });

        // Each tab selects its metric and shows its table or its empty state;
        // the interaction columns belong to INP alone.
        test('switches the samples table between metrics', async ({ page }) => {
            const samples = page.locator('.admin-vitals__samples');

            for (const name of METRIC_NAMES) {
                const tab = samples.getByRole('tab', { name: new RegExp(`^${name} \\(`) });
                await tab.click();
                await expect(tab).toHaveAttribute('aria-selected', 'true');
                await expect(samples.locator('.admin-vitals__table, .admin-vitals__empty')).toHaveCount(1);

                if (name !== 'INP' && (await samples.locator('.admin-vitals__table').count()) > 0) {
                    await expect(samples.locator('th', { hasText: 'Input delay' })).toHaveCount(0);
                }
            }
        });

        test('breadcrumb links back to the admin panel', async ({ page }) => {
            await expect(page.getByRole('banner').getByRole('link', { name: 'Admin' })).toHaveAttribute('href', `${BASE}/admin`);
            await expect(page.getByText('Web Vitals')).toBeVisible();
        });

        test('is reachable from the admin panel nav card', async ({ page }) => {
            await page.goto(`${BASE}/admin`);
            await page.getByRole('link', { name: /Web Vitals/ }).click();
            await expect(page).toHaveURL(`${BASE}/admin/vitals`);
        });
    });
});

// vanilla-cookieconsent hides itself from automated browsers, so the banner
// only appears once navigator.webdriver is masked, as in cookie-consent.spec.
// After consent, a fresh load of the welcome page must send its TTFB labelled
// with the Welcome component rather than a placeholder: Inertia announces the
// first page before the vitals module loads, so the label comes from there.
test.describe('Web vitals beacon', () => {
    test('labels the first page load with its component', async ({ page }) => {
        await page.addInitScript(() => {
            Object.defineProperty(navigator, 'webdriver', { get: () => false });
        });

        await page.goto(`${BASE}/`);
        await page.getByRole('button', { name: 'Accept all' }).first().click();

        const beacon = page.waitForRequest((request) =>
            request.url().endsWith('/api/vitals') && JSON.parse(request.postData() ?? '{}').name === 'TTFB',
        );

        await page.reload();

        expect(JSON.parse((await beacon).postData() ?? '{}').route).toBe('Welcome');
    });
});
