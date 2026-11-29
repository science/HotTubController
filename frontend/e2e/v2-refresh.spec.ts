import { test, expect, type Page } from '@playwright/test';

/**
 * Dashboard refresh (v2): all data arrives in one GET /api/dashboard, on the schedule
 * the backend sets in `refresh.afterSeconds`, and catches up as soon as the page is
 * visible again after a refresh fell due — the reopened-phone-tab case that used to
 * show this morning's temperature.
 *
 * Time is driven with Playwright's fake clock; `afterSeconds` is pinned by rewriting the
 * real response, so the tests don't depend on the stub ESP32 data's timing.
 */

const DASHBOARD = '**/api/dashboard';
const PINNED_AFTER_SECONDS = 120;

async function login(page: Page) {
	await page.goto('/tub/login');
	await page.fill('#username', 'admin');
	await page.fill('#password', 'password');
	await page.press('#password', 'Enter');
	await expect(page.getByRole('button', { name: 'Logout' })).toBeVisible({ timeout: 15000 });
}

/** Count dashboard requests and pin the refresh delay the backend asks for. */
async function instrument(page: Page) {
	const counter = { dashboard: 0, legacy: [] as string[] };
	page.on('request', (req) => {
		const url = new URL(req.url());
		if (req.method() !== 'GET') return;
		if (url.pathname.endsWith('/api/dashboard')) counter.dashboard++;
		if (
			/\/api\/(health|temperature\/all|schedule|equipment\/heat-to-target)$/.test(url.pathname)
		) {
			counter.legacy.push(url.pathname);
		}
	});
	await page.route(DASHBOARD, async (route) => {
		const response = await route.fetch();
		const body = await response.json();
		body.refresh = { afterSeconds: PINNED_AFTER_SECONDS, reason: 'budget' };
		await route.fulfill({ response, json: body });
	});
	return counter;
}

async function setVisibility(page: Page, state: 'visible' | 'hidden') {
	await page.evaluate((s) => {
		Object.defineProperty(document, 'visibilityState', { configurable: true, get: () => s });
		document.dispatchEvent(new Event('visibilitychange'));
	}, state);
}

async function openHome(page: Page) {
	await page.goto('/tub/');
	await expect(page.getByTestId('v2-home')).toBeVisible({ timeout: 15000 });
	await expect(page.getByTestId('refresh-status')).toContainText('Updated', { timeout: 15000 });
}

test.describe('v2 dashboard refresh', () => {
	// A test can end while a just-triggered refresh is still passing through the
	// rewriting route; drop it quietly rather than erroring on a closed page.
	test.afterEach(async ({ page }) => {
		await page.unrouteAll({ behavior: 'ignoreErrors' });
	});

	test('loads everything in one dashboard request, and nothing from the per-section endpoints', async ({
		page
	}) => {
		await login(page);
		const counter = await instrument(page);

		await openHome(page);
		await page.waitForTimeout(1000); // let any stragglers fire

		expect(counter.dashboard).toBe(1);
		expect(counter.legacy).toEqual([]);
	});

	test('refreshes when the backend-chosen delay elapses', async ({ page }) => {
		await page.clock.install();
		await login(page);
		const counter = await instrument(page);
		await openHome(page);
		expect(counter.dashboard).toBe(1);

		await page.clock.fastForward(100_000);
		await page.waitForTimeout(300);
		expect(counter.dashboard).toBe(1);

		await page.clock.fastForward(25_000);
		await expect.poll(() => counter.dashboard).toBe(2);
	});

	test('waits while hidden, then catches up the moment the page is visible again', async ({
		page
	}) => {
		await page.clock.install();
		await login(page);
		const counter = await instrument(page);
		await openHome(page);

		await setVisibility(page, 'hidden');
		await page.clock.fastForward(30 * 60_000); // the phone sat in a pocket
		await page.waitForTimeout(300);
		expect(counter.dashboard).toBe(1);

		await setVisibility(page, 'visible');
		await expect.poll(() => counter.dashboard).toBe(2);
		await expect(page.getByTestId('refresh-status')).toContainText('Just now');
	});

	test('does not refetch on return before the refresh is due', async ({ page }) => {
		await page.clock.install();
		await login(page);
		const counter = await instrument(page);
		await openHome(page);

		await setVisibility(page, 'hidden');
		await page.clock.fastForward(30_000);
		await setVisibility(page, 'visible');
		await page.waitForTimeout(300);

		expect(counter.dashboard).toBe(1);
	});

	test('the header button and the temperature button both refresh everything', async ({
		page
	}) => {
		await login(page);
		const counter = await instrument(page);
		await openHome(page);

		await page.getByTestId('refresh-all').click();
		await expect.poll(() => counter.dashboard).toBe(2);

		const tempRefresh = page.getByTestId('esp32-refresh');
		if (await tempRefresh.isVisible()) {
			await tempRefresh.click();
			await expect.poll(() => counter.dashboard).toBe(3);
		}
		expect(counter.legacy).toEqual([]);
	});

	test('the header fits a phone screen, including the could-not-refresh state', async ({
		page
	}) => {
		await page.setViewportSize({ width: 375, height: 667 });
		await page.clock.install();
		await login(page);
		await instrument(page);
		await openHome(page);

		const assertFits = async () => {
			const title = await page.getByRole('heading', { name: 'Hot Tub' }).boundingBox();
			const indicator = await page.getByTestId('refresh-indicator').boundingBox();
			const logout = await page.getByRole('button', { name: 'Logout' }).boundingBox();
			expect(title && indicator && logout).toBeTruthy();
			const overlaps = (a: typeof title, b: typeof title) =>
				!!a &&
				!!b &&
				a.x < b.x + b.width &&
				a.x + a.width > b.x &&
				a.y < b.y + b.height &&
				a.y + a.height > b.y;
			expect(overlaps(title, indicator)).toBe(false);
			expect(overlaps(indicator, logout)).toBe(false);
			const overflow = await page.evaluate(
				() => document.documentElement.scrollWidth > window.innerWidth
			);
			expect(overflow).toBe(false);
		};

		await assertFits();

		// Every later refresh fails; once well past due, the indicator says so.
		await page.unroute(DASHBOARD);
		await page.route(DASHBOARD, (route) => route.abort());
		await page.clock.fastForward(PINNED_AFTER_SECONDS * 1000 + 10_000);
		await page.clock.fastForward(5 * 60_000);
		await expect(page.getByTestId('refresh-status')).toContainText("Couldn't refresh");

		await assertFits();
	});

	test('the dashboard endpoint requires a login', async ({ request }) => {
		const res = await request.get('/tub/backend/public/api/dashboard');
		expect(res.status()).toBe(401);
	});
});
