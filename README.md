# Variation Converter for WooCommerce

Many stores list one simple product per color or size: "Classic Tee Black", "Classic Tee Blue", "Classic Tee Red". Search for the product, tick the groups and products that belong together, and Variation Converter turns them into a single variable product. It has already grouped most of them for you. It also works the other way, splitting a variable product into separate simple products.

![The Combine tab after searching for Barista Syrup: two suggested groups and one product not in a group, ticked, with the Combine into one product button.](site/images/search.webp)

**What it does**

- Finds the products to combine with one search, showing the groups it suggests and the products it didn't group.
- Scans your catalog and suggests groups of simple products that are variants of one product.
- Combines products into one attribute (Color), or several groups into two (Flavor and Size).
- Lets you check and edit each group before anything changes.
- Creates one variable product per group, with a variation for each original product.
- Splits a variable product into one simple product per variation.
- Hides the products it converts from. It never deletes them.
- Undoes any conversion in one click.
- Sends visitors of an old product page to the new variable product, with that option already selected.

## Requirements

- WordPress 6.5 or later
- WooCommerce 8.0 or later
- PHP 7.4 or later
- A user role that can manage WooCommerce, such as Shop Manager or Administrator

## Installation

1. Make sure WooCommerce is installed and active.
2. Get the plugin zip, `variation-converter-for-woocommerce.zip`, from the download button on the [project website](https://craigpestell.github.io/variation-converter/).
3. In WordPress, go to **Plugins > Add New > Upload Plugin**, upload the zip and activate it.

Take a database backup before converting many products at once. Undo is there, but a backup is good practice.

## Combine simple products into a variable product

1. Go to **Products > Variation Converter**. On the **Combine** tab, type a product name or SKU in **Find the products to combine** and click **Search**.
2. The results show the suggested groups that match and, below them, **Products not in a group**: matching products the scan didn't group.
3. Tick the groups and products that are one product and click **Combine into one product**. One group opens on its own. Products, or one group with extra products, open as one variable product with one attribute. Two or more groups open as one variable product with two attributes (see below).
4. Check the product name, the attribute (for example Color or Size) and the label of each variant ("Black", "Blue"). Untick any product that doesn't belong. Drag rows to change their order; the first product gives the variable product its image and description.
5. Click **Create variable product**. If a group isn't really one product, click **Skip, not variants** so it stops appearing. **Back to search results** takes you back to your search for the next one.

![A group open for review: product name, attribute and one row per variant.](site/images/combine-card.webp)

**Working through a long list.** The **Ready** view shows groups with no warnings. **Needs review** shows groups with a warning, such as different prices, different categories, missing or repeated labels, long labels, or two products with the same SKU. **Skipped** lists the groups you skipped; you can restore them. Without a search, the tab lists every suggested group. Filter by brand, group size or warning, tick groups and click **Create a product for each group** to create them all (it runs in the background), or use **Bulk actions** to skip or restore many at once.

**Combining groups into one variable product with two attributes.** When each group is one flavor or color of the same product, for example Barista Syrup Vanilla (250ml, 750ml) and Barista Syrup Caramel (250ml, 750ml, 1L), search for "Barista Syrup", tick the groups and any matching products not in a group (such as Barista Syrup Hazelnut 750ml, which becomes a group of its own), and click **Combine into one product**. One card opens with two attributes: one from the groups (Flavor: Vanilla, Caramel) and the groups' own (Volume). The words the group names share become the product name, and the rest of each group's name its label; you can change all of them. A grid shows which product becomes each pair. Pairs that no product has, such as Vanilla 1L, get no variation, so shoppers see them as unavailable. Undo works as for any combine.

![Two groups combined into one product: two attribute columns and the grid of pairs, with one pair not sold.](site/images/combine-grid.webp)

**Combining products the plugin didn't group.** Search for them on the Combine tab, where they show under **Products not in a group**. Or, in **Products > All Products**, tick the products, choose **Combine into variable product** from the bulk actions, and click **Apply**. Their SKUs don't need to match.

**How groups are found.** Only simple products that have a SKU and are shown in the catalog are scanned: published, private, pending and draft ones, as Products > All Products shows them. A product made by Combine or Split takes the status of what it was made from, so splitting a private product makes private products. Products without a SKU are never suggested. Products are grouped when:

- their SKUs belong to one family, such as `SE1421-01` and `SE1421-03`, and
- their names start with the same words. A brand name at the start doesn't count.

Whatever follows the shared words becomes the variant label. The plugin guesses the attribute (Color, Size, Flavor, Scent or Volume, otherwise Option); you can change it. Each group gets one attribute; to make a product with two, combine groups (below). Results are kept for 30 minutes, so click **Scan again** after you change products.

**What the variable product gets.** Each variation takes its original's SKU, regular and sale price, sale dates, stock settings, weight, dimensions and image. The variable product takes the first product's descriptions, image, categories, tags, tax and shipping class, and adds the other products' images to its gallery. It has no SKU of its own. When the products are in different categories, you choose the new product's categories in the group. If WooCommerce fails to save any part, the partial product is removed.

**What happens to the originals.** They move to the Trash, so each SKU is in your store once: on its variation. Before an original moves, the plugin saves a full copy of it (post, every custom field, categories, tags and attached media) in its own table, `wp_varconv_copies`, and reads it back to check it. Undo restores originals from the Trash, and once the Trash is emptied (WordPress does this after 30 days) it rebuilds them from the copies, with their old IDs. Data another plugin keeps about a product in its own tables is not in the copy.

- **Reviews** move to the variable product, and back on Undo.
- **Old URLs.** They redirect (301) to their variation's own URL, the variable product's URL with `attribute_*` query values (`?attribute_color=Black`). The plugin only redirects: WooCommerce preselects the options from those values, and themes with their own variation picker may not.
- **Past orders** aren't changed. A line for an original resolves to its variation, so a refund restocks the product you sell now.
- **Some originals stay hidden instead:** those listed in a grouped product, a Product Bundles bundle or a menu, which would lose a trashed product; any that could not be copied; and all of them where the Trash is turned off (`EMPTY_TRASH_DAYS` is `0`). Return an empty array from `varconv_trash_after_combine` to keep them all hidden.
- **Combines made before this** keep their hidden originals until you choose **Trash originals** on the History row, **Move originals to Trash** in Bulk actions, or `wp varconv trash-originals --all`. While originals are hidden, they are left out of the XML sitemap. WooCommerce's CSV export and [WP All Export](https://wordpress.org/plugins/wp-all-export/) files that include variations list each item once, without the originals; in WP All Export the variation has the original's full name instead of only the variable product's. Other exports and product feeds may still list both until you use **Trash originals**.
- **If you delete the combined product itself,** there is nothing left to undo, but the copies stay: `wp varconv restore-original` lists them and brings them back.
- **Deleting the plugin** leaves the copies, unless `VARCONV_REMOVE_COPIES` is `true` in wp-config.php.

## Split a variable product into simple products

1. Go to **Products > Variation Converter** and open the **Split** tab, or click **Split into simple products** under a variable product in **Products > All Products**.
2. Each variation gets a row with a suggested name, such as "Classic Tee Black". Edit the names, and untick variations you don't want as separate products.
3. Click **Split into N simple products**.

![The Split tab with a variable product open, showing its variations and their new product names.](site/images/split.webp)

Each new product takes its variation's SKU, prices, sale dates, stock, weight, dimensions and image, plus the variable product's descriptions (a variation's own description wins if it has one), categories, tags, other attributes, tax status and purchase note. If a variation uses the variable product's shared stock count, the new product doesn't copy that count, so your stock isn't multiplied.

The variable product then moves to the Trash with its variations, and the plugin keeps its own copy of them all, as it does for a combine's originals. Its reviews move to the first of the new products, its old links lead to the new products, and a refund of a past order restocks the right one. It stays hidden instead when a grouped product, a Product Bundles bundle or a menu lists it, when it can't be copied, or when the Trash is turned off.

You can't split a variation set to "Any" for an attribute (for example "Any Size"). Give it a specific value first. A variable product that the plugin made by combining offers Undo instead of a split, so you get your original products back.

**Make simple** takes only some variations out and keeps the rest variable: check them and click **Make checked simple, keep the rest**, or use **Make simple product** on a variation in the product's Variations tab. The variation moves to the Trash with a copy kept, as originals do after a combine. Undo puts it back, its old link leads to the simple product, and a refund of a past order restocks the simple product. When no variation is left for sale, the whole variable product goes to the Trash with a copy kept.

The new simple products aren't suggested as groups on the Combine tab, since they came from one product, but you can combine them again by hand: search for them on the Combine tab (they show under **Products not in a group**), use the Products list bulk action, or add them to a combined product. While any of them is in another variable product, the split stays in History without Undo; undo that product first, then the split.

## Undo a conversion

Open the **History** tab. It lists every combine and split, newest first. Click **Undo** on a row.

- **Undoing a combine** deletes the variable product and its variations, and shows the original simple products again.
- **Undoing a split** deletes the new simple products and brings the variable product back with its variations and reviews, even after the Trash is emptied. It waits until none of them is in another variable product.

Restored products get back the visibility they had before, plus the current prices and stock from the products being deleted, so sales made in the meantime carry over.

If customers have already ordered the product that Undo deletes, their orders keep the line items and totals, but those lines no longer link to a product. In that case it is usually better to keep the variable product.

![The History tab with an Undo button for each conversion.](site/images/history.webp)

## Good to know

- There is no settings page.
- If you use Relevanssi, changed products are reindexed automatically. Other search plugins pick up the changes on their next reindex.
- Deleting the plugin removes its saved options and cached scan. Products it made, and the products it hid, stay as they are.

## WP-CLI

You can also combine and undo from the command line. There is no command for splitting.

```sh
wp varconv combine --all --dry-run   # list what would be created, with each group's key
wp varconv combine --all --min-size=3 --skip=price,cats
wp varconv combine 3f2a9c81d0e4      # create only the groups with these keys
wp varconv undo 1234                 # undo a combine or split by product ID
wp varconv undo --all --yes          # undo everything, without asking
```

`combine` options: `--limit=<n>` creates at most n groups; `--min-size=<n>` only takes groups of at least n products (default 2); `--skip` leaves out groups with these warnings: `dupes`, `label`, `long`, `price`, `cats`.

Groups are created as suggested, without products you unticked on the admin page. Groups with a missing or repeated label are skipped for you to fix on the admin page. Only one bulk run, from WP-CLI or the admin page, can create products at a time.

## For developers

- Filters: `varconv_scan_products` (leave products out of the scan), `varconv_trash_after_combine` (which originals go to the Trash after a combine), `varconv_trash_made_simple` (which variations go to the Trash after Make simple; the rest stay disabled in the variable product), `varconv_trash_after_split` (`bool $trash, int $product_id`: return `false` to keep a split variable product hidden instead of in the Trash), `varconv_brand_names` (brand names a product name can start with), `varconv_collections` (change the suggested groups), `varconv_redirect_url` (change or turn off the old-URL redirect by returning `''`), `varconv_sitemap_skip_originals` (return `false` to keep hidden originals in the XML sitemap, for example when `varconv_redirect_url` keeps their pages showing), `varconv_export_skip_originals` (`bool $skip, string $source`, the source being `woocommerce` or `wp-all-export`: return `false` to keep hidden originals in that export), `varconv_export_full_titles` (return `false` to keep the variable product's name on every variation in WP All Export files), `varconv_export_as_simple` (`bool $simple, int $export_id`: return `true` for WP All Export files that read as if every variation were a simple product, with no rows for variable products and each original's texts, categories, gallery and custom fields; don't use it for files you will import again) and `varconv_quick_edit_variant_stock` (`bool $applies, WC_Product $product`: show the Quick Edit **Variant stock** box and variant Stock column on other variable products, or turn them off). Click **Scan again** after changing a scan filter.
- Build the plugin zip: `git archive --format=zip --prefix=variation-converter-for-woocommerce/ -o variation-converter-for-woocommerce.zip HEAD`
- Tests and a throwaway WordPress + WooCommerce test site: see [harness/README.md](harness/README.md).

### The admin screens

The page at **Products > Variation Converter** is a React app built from [WordPress's components](https://developer.wordpress.org/block-editor/reference-guides/components/), using the React that ships with WordPress.

- `src/components/`: the plugin's own components (list table, review card, pick table, badges and so on), each with a story beside it. The [component style guide](https://variation-converter.bizrocket.ca/components/) shows them all; `npm run storybook` runs it locally.
- `src/admin/`: the screens (Combine, Split, History, Add to a combined product, Make simple product). They load their data from the plugin's REST routes and pass it to the components.
- `includes/rest*.php`: the REST routes (`varconv/v1`). Each needs the `manage_woocommerce` capability and WordPress's REST nonce, and calls the same functions as WP-CLI does.
- `build/`: the compiled app, which is what WordPress loads. It is committed, so the plugin runs from a plain checkout. After changing anything in `src/`, run `npm install` once, then `npm run build`, and commit `build/` with your change. `npm run lint:js` checks the source.

What WordPress and WooCommerce draw themselves stays PHP: the bulk actions and row action in Products > All Products, the Quick Edit **Variant stock** box, the **Make simple product** link on a variation, and **Rename a value** on the product's Attributes tab.

## License

GPL-2.0-or-later. See [LICENSE](LICENSE).

Made by [Craig Pestell](https://craigpestell.com).
