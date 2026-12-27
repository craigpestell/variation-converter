// Rename a value on the product edit screen, on the harness demo catalog:
//   harness/wp-harness reset && harness/wp-harness browse tests/browser-rename-value.mjs --out shots
import { watch, check, until, text, open, row } from './lib/browser.mjs';

export default async function ({ page, go, shot, problems }) {
	watch(page, problems);
	await open(page, go, '&tab=split');
	const id = (await row(page, 'Canvas Apron').locator('a[href*="post="]').first().getAttribute('href')).match(/post=(\d+)/)[1];
	await go(`post.php?post=${id}&action=edit`);
	await page.locator('.attribute_options a').click();
	const box = page.locator('.woocommerce_attribute').first();
	await box.locator('h3').click();
	const values = box.locator('.varconv-values');
	await values.waitFor();
	const list = box.locator('textarea');
	const before = (await list.inputValue()).split('|').map((v) => v.trim());
	check(/1 variation/.test(await text(values)), 'each value shows how many variations use it');
	await page.waitForTimeout(500); // WooCommerce slides the attribute open.
	await shot('rename-list');

	// The variations are on the page too, one with a change not saved yet.
	await page.locator('.variations_options a').click();
	const variation = page.locator('.woocommerce_variation').first();
	await variation.waitFor();
	await page.locator('#variable_product_options .expand_all').first().click();
	await variation.locator('input[name^="variable_regular_price"]').fill('77');
	await page.locator('.attribute_options a').click();

	// Another value's name is refused; Escape puts the row back.
	await values.locator('.varconv-value-rename').first().click();
	const input = values.locator('.varconv-value-input');
	await input.fill(before[1]);
	await input.press('Enter');
	await until(page, async () => /already a value/.test(await text(values.locator('.varconv-values-message'))), 'a value that exists is refused');
	check(/action=edit/.test(page.url()), 'Enter does not submit the product form');
	await input.fill('Natural Sand');
	await shot('rename-edit');
	await input.press('Enter');
	await until(page, async () => /on 1 variation\./.test(await text(values.locator('.varconv-values-message'))), 'the value is renamed');
	await shot('rename-done');
	check((await list.inputValue()) === ['Natural Sand', ...before.slice(1)].join(' | '), 'the text box has the new value');
	const selects = () => page.locator('#variable_product_options select[name^="attribute_"]').evaluateAll((els) => els.map((e) => e.value));
	check((await selects()).includes('Natural Sand'), 'the variation shows the new value');

	// Update keeps it, and the change that was waiting.
	await page.locator('#publish').click();
	await page.locator('#message, .notice-success').first().waitFor();
	await page.locator('.attribute_options a').click();
	await page.locator('.woocommerce_attribute').first().locator('h3').click();
	check((await list.inputValue()).startsWith('Natural Sand'), 'Update keeps the new value');
	check(/Natural Sand 1 variation/.test(await text(values)), 'and the variation keeps it');
	await page.locator('.variations_options a').click();
	await variation.waitFor();
	check((await variation.locator('input[name^="variable_regular_price"]').inputValue()).startsWith('77'), 'the unsaved price was kept and saved');

	// WooCommerce draws the attributes again after "Save attributes".
	await page.locator('.attribute_options a').click();
	await list.fill((await list.inputValue()) + ' | Olive');
	await page.locator('.save_attributes').click();
	await until(page, async () => /Olive 0 variations/.test((await values.count()) ? await text(values).catch(() => '') || (await values.textContent()).replace(/\s+/g, ' ') : ''), 'a value just added is listed');

	// The old variant link goes to the new one.
	const url = await page.locator('#sample-permalink a, #view-post-btn a').first().getAttribute('href');
	const key = await values.getAttribute('data-key');
	await page.goto(`${url}?attribute_${key}=${encodeURIComponent(before[0])}&utm_source=x`);
	check(page.url().includes('Natural%20Sand') && page.url().includes('utm_source=x'), 'the old variant link leads to the new one: ' + page.url());
	check((await page.locator('table.variations select').first().inputValue()) === 'Natural Sand', 'and the shop has it chosen');
	// Expected: the one 400 for the value refused above, and Chrome's notice about WordPress's own unload handler here.
	const refused = problems.findIndex((p) => /^400 .*\/rename-value/.test(p));
	const left = problems.filter((p, i) => i !== refused && !/unload is not allowed in this document/.test(p));
	if (left.length) throw new Error(left.join('\n'));
}
