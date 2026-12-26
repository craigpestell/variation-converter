// The one request for a review, on a store with 30 combines:
//   harness/wp-harness reset && harness/wp-harness eval tests/seed-history.php
//   harness/wp-harness browse tests/browser-review-request.mjs --out shots
// Checks it is not there on load, comes with the next conversion, opens the reviews page in a new tab, closes, and
// does not come back.
import { watch, check, until, text, open, settled, row, notice } from './lib/browser.mjs';

export default async function ({ page, go, shot, problems }) {
	watch(page, problems);
	const request = page.locator('.varconv-review-request');
	const create = async (name) => {
		await row(page, name).locator('.varconv-row-title').click();
		await page.locator('.varconv-table__panel').getByRole('button', { name: 'Create variable product' }).click();
		await until(page, async () => /Created/.test(await text(page.locator('.varconv-notices'))) && (await text(page.locator('.varconv-notices'))).includes(name), `${name} is created`);
		await settled(page);
	};
	await open(page, go);
	check(await request.count() === 0, 'no request just for opening the page');

	await create('Soy Candle');
	check(/converted 31 products/.test(await text(request)), 'the next conversion brings the request');
	check(/Created/.test(await text(notice(page))), 'below the notice for the conversion');
	const asked = [];
	page.on('request', (r) => { if (r.url().includes('review') && r.method() === 'POST') asked.push(r.url()); });
	const seen = page.waitForResponse((r) => r.url().includes('review/seen') || r.url().includes('review%2Fseen'));
	check(asked.length === 0, 'out of view, it does not count as seen');
	await page.evaluate(() => window.scrollTo(0, 0));
	check((await seen).ok(), 'scrolled into view, it does');
	await shot('request');
	await page.setViewportSize({ width: 390, height: 800 });
	await shot('request-phone');
	await page.setViewportSize({ width: 1280, height: 900 });

	await page.context().route('https://wordpress.org/**', (route) => route.fulfill({ body: 'reviews' }));
	const [tab] = await Promise.all([page.waitForEvent('popup'), request.getByRole('link', { name: /Leave a review/ }).click()]);
	await tab.waitForURL(/wordpress\.org\/support\/plugin\/variation-converter-for-woocommerce\/reviews/);
	check(true, 'the link opens the reviews page in a new tab');
	await tab.close();
	check(await request.count() === 0, 'and closes the request');

	await create('Enamel Camp Mug');
	check(await request.count() === 0, 'the conversion after that has no request');
	await open(page, go);
	check(await request.count() === 0, 'nor does loading the page again');
	if (problems.length) throw new Error(problems.join('\n'));
}
