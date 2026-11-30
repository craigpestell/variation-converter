// Add attribute on a one-attribute combine card, on the harness demo catalog:
//   harness/wp-harness reset && harness/wp-harness browse tests/browser-add-attribute.mjs --out shots
// The V-Neck tees (Size) get a second attribute, Color; Create waits for its name and labels, then makes a product
// with both.
import { watch, check, text, open, settled, row, notice } from './lib/browser.mjs';

export default async function ({ page, go, shot, problems }) {
	watch(page, problems);
	const card = page.locator('.varconv-table__panel .varconv-card');
	const create = card.getByRole('button', { name: 'Create variable product' });
	await open(page, go);
	await row(page, 'Organic V-Neck Tee').locator('.varconv-row-title').click();
	await card.waitFor();
	await shot('one-attribute', card);

	await card.getByRole('button', { name: 'Add attribute' }).click();
	check(await card.getByRole('combobox', { name: 'First attribute' }).inputValue() === 'Size', 'Size becomes the first attribute');
	check(await card.getByRole('combobox', { name: 'Second attribute' }).inputValue() === '', 'the second attribute starts empty');
	check(await create.isDisabled(), 'Create waits for the second attribute');
	await shot('added', card);

	await card.getByRole('combobox', { name: 'Second attribute' }).fill('Color');
	const colors = card.getByLabel(/^Color for SKU/);
	const n = await colors.count();
	check(n === 4, 'four Color fields: ' + n);
	for (let i = 0; i < n; i++) {
		await colors.nth(i).fill(i < 2 ? 'White' : 'Black');
	}
	check(!(await create.isDisabled()), 'Create is on once every product has a Color');
	check(await card.locator('.varconv-pair-grid').count() === 1, 'the pair table shows');
	await shot('labeled', card);

	await create.click();
	await notice(page).waitFor();
	await settled(page);
	check(/Created/.test(await text(notice(page))), 'the product is created: ' + (await text(notice(page))).slice(0, 80));
}
