// @ts-check
// Runs against the network of tests/multisite/setup.sh (run that first).
const { test, expect } = require('@playwright/test');
const { default: AxeBuilder } = require('@axe-core/playwright');

const SUB_PAGE = '/sub/wp-admin/upload.php?page=lvmu';
const NETWORK_PAGE = '/wp-admin/network/sites.php?page=lvmu-network';

async function login(page, user, pass, path = '/wp-login.php') {
	await page.goto(path);
	await page.getByLabel('Username or Email Address').fill(user);
	await page.getByLabel('Password', { exact: true }).fill(pass);
	await page.getByRole('button', { name: 'Log In' }).click();
	await expect(page).toHaveURL(/wp-admin/);
}

function collectErrors(page) {
	const errors = [];
	page.on('console', (msg) => msg.type() === 'error' && errors.push(msg.text()));
	page.on('pageerror', (err) => errors.push(err.message));
	return errors;
}

async function expectAccessible(page) {
	const results = await new AxeBuilder({ page })
		.include('.lvmu-wrap')
		.withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa'])
		.analyze();
	expect(results.violations.map((v) => `${v.id}: ${v.nodes.map((n) => n.target).join(', ')}`)).toEqual([]);
}

test.describe('site admin of a subsite', () => {
	test('sees the overview but cannot delete', async ({ page }) => {
		const errors = collectErrors(page);
		await login(page, 'siteadmin', 'siteadmin', '/sub/wp-login.php');
		const response = await page.goto(SUB_PAGE);
		expect(response?.status()).toBe(200);

		await expect(page.getByRole('heading', { level: 1, name: 'Media Usage' })).toBeVisible();
		await expect(page.locator('.lvmu-delete-readonly')).toBeVisible();
		await expect(page.locator('table.wp-list-table tbody tr').first()).toBeVisible();

		// No selection, bulk actions or delete links.
		await expect(page.locator('#lvmu-bulk-form')).toHaveCount(0);
		await expect(page.locator('table.wp-list-table input[type="checkbox"]')).toHaveCount(0);
		await expect(page.locator('select[name="action"]')).toHaveCount(0);
		await expect(page.locator('a.submitdelete')).toHaveCount(0);

		await expectAccessible(page);
		expect(errors).toEqual([]);
	});

	test('gets a 403 on a delete request', async ({ page }) => {
		await login(page, 'siteadmin', 'siteadmin', '/sub/wp-login.php');
		const single = await page.goto(`${SUB_PAGE}&lvmu_action=delete&file=1&_wpnonce=x`);
		expect(single?.status()).toBe(403);

		const bulk = await page.request.post(SUB_PAGE, { form: { action: 'lvmu_delete', 'file[]': '1' } });
		expect(bulk.status()).toBe(403);
	});
});

test.describe('super admin', () => {
	test('can select and delete files on a subsite', async ({ page }) => {
		const errors = collectErrors(page);
		await login(page, 'admin', 'admin');
		const response = await page.goto(SUB_PAGE);
		expect(response?.status()).toBe(200);

		await expect(page.locator('.lvmu-delete-readonly')).toHaveCount(0);
		await expect(page.locator('#lvmu-bulk-form')).toHaveCount(1);
		const unused = page.locator('table.wp-list-table tbody tr').filter({ hasText: 'sub-unused.png' }).first();
		await expect(unused.locator('input[name="file[]"]')).toBeEnabled();
		await expect(unused.locator('a.submitdelete')).toHaveCount(1);

		// Files of other sites never show up: the main site lists its own uploads only.
		await page.goto('/wp-admin/upload.php?page=lvmu');
		await expect(page.locator('table.wp-list-table tbody')).not.toContainText('sites/');

		expect(errors).toEqual([]);
	});

	test('network overview lists every site and folders of deleted sites', async ({ page }) => {
		const errors = collectErrors(page);
		await login(page, 'admin', 'admin');
		const response = await page.goto(NETWORK_PAGE);
		expect(response?.status()).toBe(200);

		await expect(page.getByRole('heading', { level: 1, name: 'Media Usage' })).toBeVisible();
		const rows = page.locator('table.lvmu-network-table tbody tr');
		await expect(rows).toHaveCount(3);
		// sub-unused.png and its 150x150 size.
		await expect(rows.filter({ hasText: 'localhost:8099/sub' })).toContainText('2 files');
		await expect(rows.filter({ hasText: 'Subsite' }).getByRole('link')).toHaveAttribute('href', /\/sub\/wp-admin\/upload\.php\?page=lvmu/);
		await expect(page.getByText('uploads/sites/99')).toBeVisible();

		await expectAccessible(page);
		expect(errors).toEqual([]);
	});
});
