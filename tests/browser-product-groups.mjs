// Products > All Products: combined products as groups, on the harness demo catalog after a combine:
//   harness/wp-harness reset && harness/wp-harness eval tests/seed-product-groups.php
//   harness/wp-harness browse tests/browser-product-groups.mjs --out shots
// Checks the hidden originals are left out of the list, a combined product's toggle shows its variants beneath it,
// Expand all and Collapse all, that turning grouping off lists the hidden originals again, and that History offers
// "Trash originals" only for the combine whose originals are still hidden.
import { watch, check, until, open, row } from './lib/browser.mjs';

export default async function ({ page, go, shot, problems }) {
	watch(page, problems);
	const original = 'Organic V-Neck Tee (Medium)';
	await go('edit.php?post_type=product&orderby=title&order=asc');
	const names = await page.locator('#the-list .column-name .row-title').allInnerTexts();
	check(names.includes('Classic Crew Tee'), 'the combined product is listed');
	check(!names.includes('Classic Crew Tee Black'), 'its originals are not');
	check(names.includes('Organic V-Neck Tee') && !names.includes(original), 'nor are originals that stayed hidden');
	const toggles = page.locator('#the-list .varconv-group-toggle');
	check(await toggles.count() >= 1, 'combined products have a variants toggle');
	await shot('groups-collapsed');

	const tee = page.locator('#the-list tr', { has: page.locator('.row-title', { hasText: /^Classic Crew Tee$/ }) });
	await tee.locator('.varconv-group-toggle').click();
	const children = page.locator('#the-list tr.varconv-child:not(.varconv-child-message)');
	await until(page, async () => (await children.count()) === 4, 'the tee shows its four variants');
	check(/Original, in the Trash/.test(await children.first().innerText()), 'each variant links its original in the Trash');
	await page.waitForTimeout(300);
	await shot('groups-one-open');

	await page.locator('.varconv-expand-all').click();
	await until(page, async () => (await page.locator('#the-list tr.varconv-open').count()) === (await toggles.count()), 'Expand all opens every group');
	await until(page, async () => (await page.locator('#the-list tr.varconv-loading').count()) === 0, 'every group loads');
	await page.waitForTimeout(300);
	check(/Hidden original/.test(await page.locator('#the-list').innerText()), 'the older combine links its hidden originals');
	await shot('groups-all-open');

	await page.locator('.varconv-collapse-all').click();
	check((await page.locator('#the-list tr.varconv-child').count()) === 0, 'Collapse all closes every group');

	// Grouping off lists the originals again, then back on.
	await page.locator('.varconv-group-switch').click();
	await page.waitForLoadState('load');
	await go('edit.php?post_type=product&s=Organic');
	const all = await page.locator('#the-list .column-name .row-title').allInnerTexts();
	check(all.includes(original), 'with grouping off, hidden originals are listed');
	await page.locator('.varconv-group-switch').click();
	await page.waitForLoadState('load');
	await go('edit.php?post_type=product&s=Organic');
	check(!(await page.locator('#the-list .column-name .row-title').allInnerTexts()).includes(original), 'grouping back on');

	await open(page, go, '&tab=history');
	// The actions show on hover, so each row is hovered first and its Undo is checked along with it.
	const actions = async (name) => {
		await row(page, name).hover();
		return row(page, name).getByRole('button').allInnerTexts();
	};
	const now = await actions('Classic Crew Tee');
	check(now.includes('Undo') && !now.includes('Trash originals'), 'History has no Trash originals for a new combine');
	const older = await actions('Organic V-Neck Tee');
	check(older.includes('Undo') && older.includes('Trash originals'), 'and has it where originals are still hidden');
	await shot('groups-history');

	await page.setViewportSize({ width: 390, height: 844 });
	await go('edit.php?post_type=product&orderby=title&order=asc');
	await page.locator('.varconv-expand-all').click();
	await until(page, async () => (await page.locator('#the-list tr.varconv-loading').count()) === 0 && (await children.count()) > 0, 'phone: groups load');
	await page.waitForTimeout(300);
	await shot('groups-phone');
}
