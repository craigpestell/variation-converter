<?php
/**
 * Reading the catalog for the scan, and making (or undoing) a variable product from an approved collection.
 *
 * Markers:
 *   _varconv_collection         on the new variable product: JSON list of the source simple product IDs
 *   _varconv_collection_parent  on each source: the variable product made from it
 *   _varconv_collection_hidden  on each source: its catalog visibility before it was hidden
 * The variations reuse the sources' SKUs, prices, stock and images (same attachments), so each SKU exists twice
 * (the simple product and the variation) while the sources are kept, hidden or in the Trash, for Undo.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const VARCONV_META = '_varconv_collection';
const VARCONV_PARENT_META = '_varconv_collection_parent';
const VARCONV_HIDDEN_META = '_varconv_collection_hidden';
// On the product an Undo deletes (a combine's variation, a split's simple product): the ID of its twin on the other side.
const VARCONV_TWIN_META = '_varconv_twin';
// When a product was combined or split here, for History.
const VARCONV_TIME_META = '_varconv_time';
/**
 * The product statuses the plugin works with, most visible first: the ones an admin sees in Products > All Products,
 * apart from scheduled products.
 */
const VARCONV_STATUSES = array( 'publish', 'private', 'pending', 'draft' );

/** Whether a product's status is one the plugin works with. */
function varconv_status_ok( string $status ): bool {
	return in_array( $status, VARCONV_STATUSES, true );
}

/**
 * The status for a product made from products with these statuses: the most visible of them, so combining private
 * products makes a private product, and one published member makes it published.
 *
 * @param string[] $statuses
 */
function varconv_status_for( array $statuses ): string {
	foreach ( VARCONV_STATUSES as $status ) {
		if ( in_array( $status, $statuses, true ) ) {
			return $status;
		}
	}
	return 'draft';
}
const VARCONV_DISMISSED_OPTION = 'varconv_dismissed';
const VARCONV_SCAN_TRANSIENT = 'varconv_scan';
// Members the admin unchecked, by collection key; bulk runs leave them out too.
const VARCONV_EXCLUDED_OPTION = 'varconv_excluded';
// Held while a bulk run creates products; its value is the time it expires.
const VARCONV_LOCK_OPTION = 'varconv_lock';

/**
 * Simple products with a SKU (published, private, pending or draft), shown in the catalog, not already in a collection.
 * Products made by Make simple or by a split are only included with $by_hand, marked with made_simple or split: the
 * scan leaves them out (the admin took them out of a variable product), but they can be picked by hand.
 *
 * @return array<int,array{id:int,sku:string,name:string,title:string,price:string,stock:string,cats:int[],brands:string[],made_simple:bool,split:bool}>
 */
function varconv_products( bool $by_hand = false ): array {
	global $wpdb;
	// One query for the whole catalog: WC_Product_Query would load every product object. The result is cached by
	// varconv_candidates().
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$rows = $wpdb->get_results( $wpdb->prepare(
		"SELECT p.ID, p.post_title, p.post_status, sku.meta_value AS sku, COALESCE( NULLIF( price.meta_value, '' ), active.meta_value ) AS price, stock.meta_value AS stock, taken.meta_value AS taken, split.meta_value AS split
		FROM {$wpdb->posts} p
		JOIN {$wpdb->term_relationships} tr ON tr.object_id = p.ID
		JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id AND tt.taxonomy = 'product_type'
		JOIN {$wpdb->terms} t ON t.term_id = tt.term_id AND t.slug = 'simple'
		JOIN {$wpdb->postmeta} sku ON sku.post_id = p.ID AND sku.meta_key = '_sku' AND sku.meta_value <> ''
		LEFT JOIN {$wpdb->postmeta} price ON price.post_id = p.ID AND price.meta_key = '_regular_price'
		LEFT JOIN {$wpdb->postmeta} active ON active.post_id = p.ID AND active.meta_key = '_price'
		LEFT JOIN {$wpdb->postmeta} stock ON stock.post_id = p.ID AND stock.meta_key = '_stock_status'
		LEFT JOIN {$wpdb->postmeta} taken ON taken.post_id = p.ID AND taken.meta_key = %s
		LEFT JOIN {$wpdb->postmeta} split ON split.post_id = p.ID AND split.meta_key = %s
		WHERE p.post_type = 'product' AND p.post_status IN ( 'publish', 'private', 'pending', 'draft' )
		AND p.ID NOT IN ( SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s )
		AND p.ID NOT IN ( SELECT vr.object_id FROM {$wpdb->term_relationships} vr
			JOIN {$wpdb->term_taxonomy} vt ON vt.term_taxonomy_id = vr.term_taxonomy_id AND vt.taxonomy = 'product_visibility'
			JOIN {$wpdb->terms} v ON v.term_id = vt.term_id AND v.slug = 'exclude-from-catalog' )",
		VARCONV_TAKEN_META,
		VARCONV_SPLIT_FROM_META,
		VARCONV_PARENT_META
	) );
	$cats = array();
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	foreach ( $wpdb->get_results(
		"SELECT tr.object_id, tt.term_id FROM {$wpdb->term_relationships} tr
		JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id AND tt.taxonomy = 'product_cat'"
	) as $row ) {
		$cats[ (int) $row->object_id ][] = (int) $row->term_id;
	}
	$brands = array();
	if ( taxonomy_exists( 'product_brand' ) ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		foreach ( $wpdb->get_results(
			"SELECT tr.object_id, t.name FROM {$wpdb->term_relationships} tr
			JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id AND tt.taxonomy = 'product_brand'
			JOIN {$wpdb->terms} t ON t.term_id = tt.term_id"
		) as $row ) {
			$brands[ (int) $row->object_id ][] = html_entity_decode( (string) $row->name, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		}
	}
	$products = array();
	foreach ( $rows as $row ) {
		$taken = '' !== (string) $row->taken;
		$split = '' !== (string) $row->split;
		if ( ( $taken || $split ) && ! $by_hand ) {
			continue;
		}
		$id = (int) $row->ID;
		$products[] = array(
			'id'    => $id,
			'sku'   => (string) $row->sku,
			// Plain text, without a leading SKU.
			'name'  => varconv_clean_name( (string) $row->post_title, (string) $row->sku ),
			'title' => (string) $row->post_title,
			'price' => (string) $row->price,
			'stock' => (string) $row->stock,
			'status' => (string) $row->post_status,
			'cats'   => $cats[ $id ] ?? array(),
			'brands' => $brands[ $id ] ?? array(),
			'made_simple' => $taken,
			'split'       => $split,
		);
	}
	return $products;
}

/**
 * The products among $ids that can go into a variable product (as varconv_products() picks them), and the rest.
 *
 * @param int[] $ids
 * @return array{products:array,refused:int[]}
 */
function varconv_products_by_id( array $ids ): array {
	$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
	$products = array_values( array_filter( varconv_products( true ), static fn( $p ) => in_array( (int) $p['id'], $ids, true ) ) );
	return array(
		'products' => $products,
		'refused'  => array_values( array_diff( $ids, array_map( static fn( $p ) => (int) $p['id'], $products ) ) ),
	);
}

/** Why this product cannot be combined, as varconv_products() picks them, or '' when it can. */
function varconv_combine_problem( int $id ): string {
	$product = wc_get_product( $id );
	if ( $product && $product->get_meta( VARCONV_PARENT_META ) ) {
		return __( 'Already in a combined product.', 'variation-converter-for-woocommerce' );
	}
	if ( ! $product || ! $product->is_type( 'simple' ) || ! varconv_status_ok( $product->get_status() ) ) {
		return __( 'Not a published, private, pending or draft simple product.', 'variation-converter-for-woocommerce' );
	}
	if ( '' === trim( (string) $product->get_sku( 'edit' ) ) ) {
		return __( 'No SKU; Combine needs one ("Add to a combined product" does not).', 'variation-converter-for-woocommerce' );
	}
	if ( in_array( $product->get_catalog_visibility( 'edit' ), array( 'hidden', 'search' ), true ) ) {
		return __( 'Hidden from the shop: its Catalog visibility is "Hidden" or "Search results only".', 'variation-converter-for-woocommerce' );
	}
	return __( 'It cannot be combined.', 'variation-converter-for-woocommerce' );
}

/** Every brand's name (WooCommerce Brands); titles often start with one, which is not a shared product name. */
function varconv_brand_names(): array {
	if ( ! taxonomy_exists( 'product_brand' ) ) {
		return array();
	}
	$names = get_terms( array( 'taxonomy' => 'product_brand', 'hide_empty' => false, 'fields' => 'names' ) );
	return is_wp_error( $names ) ? array() : $names;
}

/** The scan, kept for 30 minutes; creating, undoing or dismissing clears it. */
function varconv_candidates( bool $fresh = false ): array {
	$cached = $fresh ? false : get_transient( VARCONV_SCAN_TRANSIENT );
	if ( is_array( $cached ) ) {
		return $cached;
	}
	/**
	 * Filters the simple products the scan groups, for example to leave out testers or display units.
	 *
	 * @param array $products Each with id, sku, name, title, price, stock, cats (term IDs) and brands (names).
	 */
	$all_products = varconv_products( true );
	$by_hand = static fn( $p ) => $p['made_simple'] || $p['split'];
	$picked_only = array_values( array_filter( $all_products, $by_hand ) );
	$products = (array) apply_filters( 'varconv_scan_products', array_values( array_filter( $all_products, static fn( $p ) => ! $by_hand( $p ) ) ) );
	/**
	 * Filters the brand names a product name can start with. A shared brand is not a shared product name, so
	 * "Acme Plug" and "Acme Wand" are not proposed as variants. Defaults to the WooCommerce Brands terms.
	 *
	 * @param string[] $names
	 */
	$brand_names = (array) apply_filters( 'varconv_brand_names', varconv_brand_names() );
	$dismissed = (array) get_option( VARCONV_DISMISSED_OPTION, array() );
	/**
	 * Filters the proposed groups, for example to add products to a group or to drop groups.
	 *
	 * @param array $collections Each with key, family, name, brand, attribute, sku, members (each with a label) and
	 *                           notes (kind => text).
	 * @param array $products    The products that were scanned.
	 */
	$all = varconv_scan( $products, array(), $brand_names );
	$skipped = array_values( array_filter( $all, static fn( $c ) => in_array( $c['key'], $dismissed, true ) ) );
	$collections = (array) apply_filters( 'varconv_collections', array_values( array_diff_key( $all, array_filter( $all, static fn( $c ) => in_array( $c['key'], $dismissed, true ) ) ) ), $products );
	$scan = array(
		'time'        => time(),
		'products'    => count( $products ),
		'collections' => $collections,
		// Groups the admin skipped ("not variants"), for the list's Skipped view.
		'skipped'     => $skipped,
		// Products in no group, which search also finds so they can be combined by hand, with those Make simple or a
		// split made, which the scan does not group.
		'loose'       => varconv_loose( array_merge( $products, $picked_only ), array_merge( $collections, $skipped ) ),
	);
	set_transient( VARCONV_SCAN_TRANSIENT, $scan, 30 * MINUTE_IN_SECONDS );
	return $scan;
}

/** A product's name for messages; a variation's parent's name, since a variation can hold the SKU. */
function varconv_product_name( int $id ): string {
	return (string) get_post_field( 'post_title', wp_get_post_parent_id( $id ) ?: $id, 'raw' );
}

/** Variable products made here, newest first, leaving out any Make simple removed (their simple products are in History). */
function varconv_created(): array {
	global $wpdb;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	return array_map( 'intval', $wpdb->get_col( $wpdb->prepare(
		"SELECT p.ID FROM {$wpdb->posts} p JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = %s
		WHERE p.post_type = 'product' AND NOT EXISTS ( SELECT 1 FROM {$wpdb->postmeta} t WHERE t.post_id = p.ID AND t.meta_key = %s )
		ORDER BY p.ID DESC",
		VARCONV_META,
		VARCONV_TAKEN_ALL_META
	) ) );
}

/**
 * Makes a variable product from simple products: one variation per member, in the order given, with the
 * member's SKU, prices, stock, weight and image, and the rest varconv_copy_to_variation() copies. The product takes the first member's descriptions, categories,
 * tags and other taxonomies, but no SKU of its own, and is dated just after its newest member so the shop order
 * barely moves. The members are then hidden from the catalog and search, and moved to the Trash (trash-originals.php).
 *
 * @param array<int,string> $members Simple product ID => variant label.
 * @param int[] $categories Product categories for the new product, each one of the members'; none takes the first
 *                          member's categories.
 * @param int $image The variable product's main image, an image in the media library; 0 takes the first member's.
 * @return int The new product's ID.
 * @throws RuntimeException When the collection cannot be made; nothing is left half made.
 */
function varconv_create( string $name, string $attribute_name, array $members, array $categories = array(), int $image = 0 ): int {
	$errors = varconv_validate( $name, $attribute_name, $members );
	return varconv_make( $name, array( $attribute_name ), array_map( static fn( $label ) => array( (string) $label ), $members ), $categories, $errors, $image );
}

/**
 * As varconv_create(), with two attributes: each member is one pair of labels (Strawberry, 4oz), and only the pairs
 * given become variations.
 *
 * @param array<int,array{0:string,1:string}> $members Simple product ID => array( group label, label ).
 * @param int[] $categories As for varconv_create().
 * @param int $image As for varconv_create().
 * @return int The new product's ID.
 * @throws RuntimeException When the product cannot be made; nothing is left half made.
 */
function varconv_create_grid( string $name, string $group_attribute, string $attribute_name, array $members, array $categories = array(), int $image = 0 ): int {
	$members = array_map( static fn( $pair ) => array( (string) ( $pair[0] ?? '' ), (string) ( $pair[1] ?? '' ) ), $members );
	$errors = varconv_validate_grid( $name, $group_attribute, $attribute_name, $members );
	return varconv_make( $name, array( $group_attribute, $attribute_name ), $members, $categories, $errors, $image );
}

/**
 * Gives a new variation the rest of what its simple product holds that a variation can hold: its description, GTIN
 * (UPC, EAN, ISBN), low stock threshold, virtual and downloadable settings and downloads, its tax class and
 * shipping class where they differ from the variable product's, and its public custom fields (meta keys that don't
 * start with an underscore, such as a barcode plugin's). A variation can't hold a name, short description,
 * categories, tags, gallery, attributes, upsells or reviews; those stay with the variable product, and the simple
 * product, or its copy (copies.php), keeps them all for Undo.
 *
 * @param WC_Product $simple The simple product.
 * @param WC_Product_Variation $variation The new, unsaved variation.
 * @param WC_Product_Variable $parent The variable product.
 */
function varconv_copy_to_variation( $simple, $variation, $parent ) {
	$variation->set_description( $simple->get_description( 'edit' ) );
	if ( method_exists( $simple, 'get_global_unique_id' ) ) {
		$variation->set_global_unique_id( $simple->get_global_unique_id( 'edit' ) );
	}
	$variation->set_low_stock_amount( $simple->get_low_stock_amount( 'edit' ) );
	$variation->set_virtual( $simple->get_virtual( 'edit' ) );
	$variation->set_downloadable( $simple->get_downloadable( 'edit' ) );
	$variation->set_downloads( $simple->get_downloads( 'edit' ) );
	$variation->set_download_limit( $simple->get_download_limit( 'edit' ) );
	$variation->set_download_expiry( $simple->get_download_expiry( 'edit' ) );
	// "parent" and 0 mean "same as the variable product", so a variation only records a class of its own.
	$tax_class = $simple->get_tax_class( 'edit' );
	$variation->set_tax_class( $tax_class === $parent->get_tax_class( 'edit' ) ? 'parent' : $tax_class );
	$shipping = (int) $simple->get_shipping_class_id( 'edit' );
	$variation->set_shipping_class_id( $shipping === (int) $parent->get_shipping_class_id( 'edit' ) ? 0 : $shipping );

	/**
	 * Filters the custom fields a simple product's variation takes, as meta key => value. By default every public
	 * custom field (a key that doesn't start with an underscore); add private keys or remove keys here.
	 *
	 * @param array<string,mixed> $meta The fields to copy.
	 * @param WC_Product $simple The simple product.
	 * @param WC_Product_Variation $variation The new variation.
	 */
	$meta = array();
	foreach ( $simple->get_meta_data() as $entry ) {
		$data = $entry->get_data();
		if ( '' !== (string) $data['key'] && '_' !== $data['key'][0] && ! array_key_exists( $data['key'], $meta ) ) {
			$meta[ $data['key'] ] = $data['value'];
		}
	}
	foreach ( (array) apply_filters( 'varconv_variation_meta', $meta, $simple, $variation ) as $key => $value ) {
		if ( is_string( $key ) && '' !== $key && 0 !== strpos( $key, '_varconv' ) ) {
			$variation->update_meta_data( $key, $value );
		}
	}
}

/**
 * Makes the variation of $parent for the simple product $simple, as Combine does: its SKU, prices, stock, sizes,
 * image and the fields varconv_copy_to_variation() copies, with its twin recorded for Undo. The caller lets the SKU
 * and GTIN repeat.
 *
 * @param array<string,string> $attributes Attribute key => value.
 * @throws RuntimeException When WooCommerce does not save it.
 */
function varconv_new_variation( WC_Product $simple, WC_Product_Variable $parent, array $attributes, string $status, int $menu_order ): WC_Product_Variation {
	$variation = new WC_Product_Variation();
	$variation->set_parent_id( $parent->get_id() );
	$variation->set_attributes( $attributes );
	$variation->set_status( $status );
	$variation->set_menu_order( $menu_order );
	$variation->set_sku( $simple->get_sku( 'edit' ) );
	$variation->set_regular_price( varconv_regular_price( $simple ) );
	$variation->set_sale_price( $simple->get_sale_price( 'edit' ) );
	$variation->set_date_on_sale_from( $simple->get_date_on_sale_from( 'edit' ) );
	$variation->set_date_on_sale_to( $simple->get_date_on_sale_to( 'edit' ) );
	$variation->set_manage_stock( $simple->get_manage_stock( 'edit' ) );
	$variation->set_stock_quantity( $simple->get_stock_quantity( 'edit' ) );
	$variation->set_stock_status( $simple->get_stock_status( 'edit' ) );
	$variation->set_backorders( $simple->get_backorders( 'edit' ) );
	$variation->set_weight( $simple->get_weight( 'edit' ) );
	$variation->set_length( $simple->get_length( 'edit' ) );
	$variation->set_width( $simple->get_width( 'edit' ) );
	$variation->set_height( $simple->get_height( 'edit' ) );
	$variation->set_image_id( $simple->get_image_id( 'edit' ) );
	varconv_copy_to_variation( $simple, $variation, $parent );
	$variation->update_meta_data( VARCONV_TWIN_META, (string) $simple->get_id() );
	if ( ! $variation->save() ) {
		/* translators: %d: product ID. */
		throw new RuntimeException( esc_html( sprintf( __( 'WooCommerce did not save the variation for product %d.', 'variation-converter-for-woocommerce' ), $simple->get_id() ) ) );
	}
	return $variation;
}

/**
 * Makes the variable product for varconv_create() and varconv_create_grid().
 *
 * @param string[] $attribute_names The variation attributes, in order.
 * @param array<int,string[]> $members Simple product ID => its label for each attribute, in the same order.
 * @param string[] $errors Problems already found with what was submitted.
 * @param int $image The main image the admin chose; 0 takes the first member's.
 * @throws RuntimeException When the product cannot be made; nothing is left half made.
 */
function varconv_make( string $name, array $attribute_names, array $members, array $categories, array $errors, int $image = 0 ): int {
	$name = trim( $name );
	$attribute_names = array_map( static fn( $n ) => trim( (string) $n ), $attribute_names );
	if ( count( array_unique( array_map( 'sanitize_title', $attribute_names ) ) ) < count( $attribute_names ) ) {
		$errors[] = __( 'The two attributes need different names.', 'variation-converter-for-woocommerce' );
	}
	$sources = array();
	foreach ( $members as $id => $labels ) {
		$simple = wc_get_product( (int) $id );
		if ( ! $simple || ! $simple->is_type( 'simple' ) || ! varconv_status_ok( $simple->get_status() ) ) {
			/* translators: %d: product ID. */
			$errors[] = sprintf( __( 'Product %d is not a simple product that can be combined.', 'variation-converter-for-woocommerce' ), $id );
		} elseif ( $simple->get_meta( VARCONV_PARENT_META ) ) {
			/* translators: %d: product ID. */
			$errors[] = sprintf( __( 'Product %d is already in a variable product.', 'variation-converter-for-woocommerce' ), $id );
		} else {
			$sources[] = array( $simple, array_map( static fn( $label ) => trim( (string) $label ), array_values( $labels ) ) );
		}
	}
	$categories = array_values( array_unique( array_filter( array_map( 'intval', $categories ) ) ) );
	$member_cats = array_merge( array(), ...array_map( static fn( $s ) => array_map( 'intval', $s[0]->get_category_ids( 'edit' ) ), $sources ) );
	if ( array_diff( $categories, $member_cats ) ) {
		$errors[] = __( 'A chosen category is not one of the selected products\' categories.', 'variation-converter-for-woocommerce' );
	}
	if ( $image < 0 || ( $image && ! wp_attachment_is_image( $image ) ) ) {
		$errors[] = __( 'The chosen main image is not an image in the media library.', 'variation-converter-for-woocommerce' );
	}
	if ( $errors ) {
		throw new RuntimeException( esc_html( implode( ' ', array_unique( $errors ) ) ) );
	}

	$first = $sources[0][0];
	$parent_id = 0;
	// The variations reuse the members' SKUs and GTINs, which WooCommerce otherwise refuses as duplicates.
	add_filter( 'wc_product_has_unique_sku', '__return_false', 99 );
	add_filter( 'wc_product_has_global_unique_id', '__return_false', 99 );
	try {
		$attributes = array();
		foreach ( $attribute_names as $i => $attribute_name ) {
			$attribute = new WC_Product_Attribute();
			$attribute->set_name( $attribute_name );
			// Each label once, in the order of the first member with it.
			$attribute->set_options( array_values( array_unique( array_map( static fn( $s ) => $s[1][ $i ], $sources ) ) ) );
			$attribute->set_position( $i );
			$attribute->set_visible( true );
			$attribute->set_variation( true );
			$attributes[] = $attribute;
		}

		$newest = max( array_map( static fn( $s ) => $s[0]->get_date_created() ? $s[0]->get_date_created()->getTimestamp() : 0, $sources ) );
		$parent = new WC_Product_Variable();
		$parent->set_name( $name );
		// As visible as its most visible member; a member less visible than that becomes a disabled variation, so
		// combining never puts a private or draft product on sale.
		$status = varconv_status_for( array_map( static fn( $s ) => $s[0]->get_status(), $sources ) );
		$parent->set_status( $status );
		$parent->set_description( $first->get_description( 'edit' ) );
		$parent->set_short_description( $first->get_short_description( 'edit' ) );
		$main = $image ?: (int) $first->get_image_id( 'edit' );
		$parent->set_image_id( $main );
		$parent->set_gallery_image_ids( varconv_gallery( array_map(
			static fn( $s ) => array_merge( array( $s[0]->get_image_id( 'edit' ) ), $s[0]->get_gallery_image_ids( 'edit' ) ),
			$sources
		), $main ) );
		$parent->set_tax_class( $first->get_tax_class( 'edit' ) );
		$parent->set_tax_status( $first->get_tax_status( 'edit' ) );
		$parent->set_shipping_class_id( $first->get_shipping_class_id( 'edit' ) );
		$parent->set_attributes( $attributes );
		// Set on the product, not only as terms after saving, so WooCommerce doesn't add the default category.
		$parent->set_category_ids( $categories ?: $first->get_category_ids( 'edit' ) );
		$parent->set_tag_ids( $first->get_tag_ids( 'edit' ) );
		if ( $newest ) {
			$parent->set_date_created( $newest + 1 );
		}
		$parent->update_meta_data( VARCONV_META, wp_json_encode( array_map( static fn( $s ) => $s[0]->get_id(), $sources ) ) );
		$parent->update_meta_data( VARCONV_TIME_META, time() );
		$parent_id = $parent->save();
		if ( ! $parent_id ) {
			throw new RuntimeException( esc_html__( 'WooCommerce did not save the variable product.', 'variation-converter-for-woocommerce' ) );
		}
		// Categories and tags were set on the product above.
		$skip = array( 'product_type', 'product_visibility', 'product_shipping_class', 'product_cat', 'product_tag' );
		foreach ( array_diff( get_object_taxonomies( 'product' ), $skip ) as $taxonomy ) {
			$terms = wp_get_object_terms( $first->get_id(), $taxonomy, array( 'fields' => 'ids' ) );
			if ( $terms && ! is_wp_error( $terms ) ) {
				wp_set_object_terms( $parent_id, $terms, $taxonomy );
			}
		}

		$keys = array_map( static fn( $a ) => sanitize_title( $a->get_name() ), $attributes );
		foreach ( $sources as $i => [ $simple, $labels ] ) {
			varconv_new_variation( $simple, $parent, array_combine( $keys, $labels ), $simple->get_status() === $status ? 'publish' : 'private', $i );
		}
		WC_Product_Variable::sync( $parent_id );
	} catch ( Throwable $e ) {
		remove_filter( 'wc_product_has_unique_sku', '__return_false', 99 );
		remove_filter( 'wc_product_has_global_unique_id', '__return_false', 99 );
		if ( $parent_id ) {
			varconv_delete( $parent_id );
		}
		/* translators: %s: the reason. */
		throw new RuntimeException( esc_html( sprintf( __( 'Not created: %s', 'variation-converter-for-woocommerce' ), $e->getMessage() ) ), 0, $e ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- $e is the previous exception, not output.
	}
	remove_filter( 'wc_product_has_unique_sku', '__return_false', 99 );
	remove_filter( 'wc_product_has_global_unique_id', '__return_false', 99 );

	foreach ( $sources as [ $simple ] ) {
		$simple->update_meta_data( VARCONV_HIDDEN_META, $simple->get_catalog_visibility( 'edit' ) );
		$simple->update_meta_data( VARCONV_PARENT_META, (string) $parent_id );
		$simple->set_catalog_visibility( 'hidden' );
		$simple->save();
	}
	// A product Make simple made is now in this product, so that Make simple can no longer be undone.
	varconv_forget_made_simple( array_map( static fn( $s ) => $s[0]->get_id(), $sources ) );
	varconv_reindex( array_merge( array( $parent_id ), array_map( static fn( $s ) => $s[0]->get_id(), $sources ) ) );
	wc_delete_product_transients( $parent_id );
	delete_transient( VARCONV_SCAN_TRANSIENT );
	varconv_trash_after_combine( $parent_id, array_map( static fn( $s ) => $s[0]->get_id(), $sources ) );
	return $parent_id;
}

/**
 * The variable product's gallery: every source's featured and gallery images, in source order, each once. The
 * variable product's own main image is left out: by default the first source's featured image.
 *
 * @param array<int, array<int, int|string>> $images Per source: its featured image ID, then its gallery image IDs.
 * @param int|null $main The variable product's main image; null for the first source's featured image.
 * @return int[]
 */
function varconv_gallery( array $images, ?int $main = null ): array {
	$ids = array_map( 'intval', array_merge( ...array_values( $images ) ) );
	$featured = $main ?? ( $images ? (int) ( reset( $images )[0] ?? 0 ) : 0 );
	return array_values( array_unique( array_filter( $ids, static fn( $id ) => $id > 0 && $id !== $featured ) ) );
}

/**
 * Undo: gives the members their catalog visibility back and deletes the variable product and its variations.
 *
 * @return int Members restored.
 */
function varconv_undo( int $parent_id ): int {
	if ( 'product' !== get_post_type( $parent_id ) || '' === (string) get_post_meta( $parent_id, VARCONV_META, true ) ) {
		/* translators: %d: product ID. */
		throw new RuntimeException( esc_html( sprintf( __( 'Product %d was not made by Variation Converter.', 'variation-converter-for-woocommerce' ), $parent_id ) ) );
	}
	// Originals in the Trash come back first, and those deleted for good are rebuilt from their copies. One deleted
	// before the plugin kept copies is refused: the variation is all there is of it, and deleting that would lose it.
	$originals = varconv_originals( $parent_id );
	if ( $originals['gone'] ) {
		throw new RuntimeException( esc_html( sprintf(
			/* translators: 1: product name, 2: number of products. */
			_n(
				'%1$s can no longer be undone: %2$d of its original simple products was deleted from the Trash, and Undo would delete the variation that is now its only copy. Make simple on a variation gives it a simple product again.',
				'%1$s can no longer be undone: %2$d of its original simple products were deleted from the Trash, and Undo would delete the variations that are now their only copy. Make simple on a variation gives it a simple product again.',
				count( $originals['gone'] ),
				'variation-converter-for-woocommerce'
			),
			get_post_field( 'post_title', $parent_id, 'raw' ),
			count( $originals['gone'] )
		) ) );
	}
	// A copy that can't be rebuilt stops here, before anything is deleted.
	foreach ( $originals['saved'] as $id ) {
		varconv_copy_restore( $id );
	}
	foreach ( $originals['trash'] as $id ) {
		varconv_untrash_original( $id );
	}
	$ids = varconv_members( $parent_id );
	// The variations sold while the simple products were hidden; give those their current prices and stock.
	$twins = array_flip( varconv_twins( $parent_id, $ids ) );
	foreach ( $ids as $id ) {
		$simple = wc_get_product( $id );
		$variation = isset( $twins[ $id ] ) ? wc_get_product( $twins[ $id ] ) : null;
		if ( $simple && $variation ) {
			varconv_copy_current( $variation, $simple );
		}
		if ( $simple ) {
			$simple->set_catalog_visibility( $simple->get_meta( VARCONV_HIDDEN_META ) ?: 'visible' );
			$simple->delete_meta_data( VARCONV_HIDDEN_META );
			$simple->delete_meta_data( VARCONV_PARENT_META );
			$simple->save();
		}
	}
	// Products made simple from its variations (Make simple) have left it already; they stay as ordinary products.
	$product = wc_get_product( $parent_id );
	varconv_forget_taken( $product ? $product->get_children() : array() );
	varconv_delete( $parent_id );
	varconv_reindex( $ids );
	delete_transient( VARCONV_SCAN_TRANSIENT );
	return count( $ids );
}

/**
 * The products one combine or split made or kept, given any of them: the variable product, its variations and the
 * simple products. A product a split made and Combine then took belongs to both, so both conversions' products are
 * included: its SKU is on the split's variation and on the new one. Empty for a product no conversion here touched.
 *
 * @return int[]
 */
function varconv_conversion_ids( int $id ): array {
	$post = get_post( $id );
	if ( ! $post ) {
		return array();
	}
	// Make simple: a simple product and the disabled variation it was made from share a SKU and GTIN.
	$pair = 'product_variation' === $post->post_type ? varconv_taken_simple( $id ) : (int) get_post_meta( $id, VARCONV_TAKEN_META, true );
	$pair = $pair ? array( $id, $pair ) : array();
	$parent = 'product_variation' === $post->post_type ? (int) $post->post_parent : $id;
	$variables = array_filter( array(
		(int) get_post_meta( $id, VARCONV_PARENT_META, true ) ?: ( '' !== (string) get_post_meta( $parent, VARCONV_META, true ) ? $parent : 0 ),
		(int) get_post_meta( $id, VARCONV_SPLIT_FROM_META, true ) ?: ( '' !== (string) get_post_meta( $parent, VARCONV_SPLIT_META, true ) ? $parent : 0 ),
	) );
	if ( ! $variables ) {
		return $pair;
	}
	$ids = $pair;
	$done = array();
	// Each conversion's products, then the other conversion of any of its simple products (one step is enough: a split
	// product can be in one combine, and a combine's members in one split each).
	for ( $step = 0; $step < 2 && $variables; ++$step ) {
		$next = array();
		foreach ( array_diff( array_unique( $variables ), $done ) as $variable ) {
			$done[] = $variable;
			$combined = '' !== (string) get_post_meta( $variable, VARCONV_META, true );
			$simples = array_map( 'intval', (array) json_decode( (string) get_post_meta( $variable, $combined ? VARCONV_META : VARCONV_SPLIT_META, true ), true ) );
			$children = get_posts(
				array(
					'post_type'   => 'product_variation',
					'post_parent' => $variable,
					'post_status' => 'any',
					'numberposts' => -1,
					'fields'      => 'ids',
				)
			);
			$ids = array_merge( $ids, array( $variable ), $simples, $children );
			foreach ( $simples as $simple ) {
				$next[] = (int) get_post_meta( $simple, $combined ? VARCONV_SPLIT_FROM_META : VARCONV_PARENT_META, true );
			}
		}
		$variables = array_filter( $next );
	}
	return array_values( array_unique( array_map( 'intval', $ids ) ) );
}

/**
 * Whether a SKU or GTIN WooCommerce found on another product is held only by products of the same conversion, as
 * every variation shares one with its hidden simple product. Then the product saves: editing a variation or its
 * original after combining (or splitting) would otherwise fail as a duplicate. Duplicates outside the conversion
 * are still refused. Filters wc_product_has_unique_sku and wc_product_has_global_unique_id.
 *
 * @param bool       $found      Whether WooCommerce found the value on another product.
 * @param int|string $product_id The product being saved.
 * @param string     $value      The SKU or GTIN.
 */
function varconv_twin_duplicate( $found, $product_id, $value, string $column ): bool {
	$own = $found ? varconv_conversion_ids( (int) $product_id ) : array();
	if ( ! $own ) {
		return (bool) $found;
	}
	global $wpdb;
	// The same lookup WooCommerce makes, listing the holders instead of stopping at the first. $column is sku or global_unique_id.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$holders = $wpdb->get_col( $wpdb->prepare(
		"SELECT p.ID FROM {$wpdb->posts} p JOIN {$wpdb->wc_product_meta_lookup} l ON l.product_id = p.ID
		WHERE p.post_type IN ( 'product', 'product_variation' ) AND p.post_status != 'trash' AND l.%i = %s AND l.product_id <> %d",
		'sku' === $column ? 'sku' : 'global_unique_id',
		wp_slash( (string) $value ),
		(int) $product_id
	) );
	return (bool) array_diff( array_map( 'intval', $holders ), $own );
}

/** varconv_twin_duplicate() for SKUs. */
function varconv_twin_sku( $found, $product_id, $sku ): bool {
	return varconv_twin_duplicate( $found, $product_id, (string) $sku, 'sku' );
}

/** varconv_twin_duplicate() for GTINs (UPC, EAN, ISBN). */
function varconv_twin_gtin( $found, $product_id, $gtin ): bool {
	return varconv_twin_duplicate( $found, $product_id, (string) $gtin, 'global_unique_id' );
}

/**
 * Each variation of a variable product with its simple product among $simple_ids: by the twin ID a combine or split
 * records, then by SKU for conversions made before it did. Products neither of those pairs are left out.
 *
 * @param int[] $simple_ids
 * @return array<int, int> Variation ID => simple product ID.
 */
function varconv_twins( int $parent_id, array $simple_ids ): array {
	$parent = wc_get_product( $parent_id );
	$variations = $parent instanceof WC_Product_Variable ? array_map( 'intval', $parent->get_children() ) : array();
	$simples = array_map( 'intval', $simple_ids );
	$pairs = array();
	foreach ( $variations as $v ) {
		$twin = (int) get_post_meta( $v, VARCONV_TWIN_META, true );
		if ( in_array( $twin, $simples, true ) ) {
			$pairs[ $v ] = $twin;
		}
	}
	foreach ( $simples as $id ) {
		$twin = (int) get_post_meta( $id, VARCONV_TWIN_META, true );
		if ( in_array( $twin, $variations, true ) && ! isset( $pairs[ $twin ] ) && ! in_array( $id, $pairs, true ) ) {
			$pairs[ $twin ] = $id;
		}
	}
	$sku = static fn( int $id ): string => strtoupper( trim( (string) get_post_meta( $id, '_sku', true ) ) );
	$by_sku = array();
	foreach ( array_diff( $simples, $pairs ) as $id ) {
		if ( '' !== $sku( $id ) ) {
			$by_sku[ $sku( $id ) ] ??= $id;
		}
	}
	foreach ( array_diff( $variations, array_keys( $pairs ) ) as $v ) {
		if ( '' !== $sku( $v ) && isset( $by_sku[ $sku( $v ) ] ) ) {
			$pairs[ $v ] = $by_sku[ $sku( $v ) ];
			unset( $by_sku[ $sku( $v ) ] );
		}
	}
	return $pairs;
}

/**
 * Copies what changes while a product is on sale, prices and stock, onto its twin, so an Undo after some sales
 * brings back current numbers. A variation that leaves its stock to the variable product passes on only its status.
 */
function varconv_copy_current( WC_Product $from, WC_Product $to ): void {
	$to->set_regular_price( varconv_regular_price( $from ) );
	$to->set_sale_price( $from->get_sale_price( 'edit' ) );
	$to->set_date_on_sale_from( $from->get_date_on_sale_from( 'edit' ) );
	$to->set_date_on_sale_to( $from->get_date_on_sale_to( 'edit' ) );
	if ( true === $from->get_manage_stock( 'edit' ) ) {
		$to->set_manage_stock( true );
		$to->set_stock_quantity( $from->get_stock_quantity( 'edit' ) );
		$to->set_backorders( $from->get_backorders( 'edit' ) );
	}
	$to->set_stock_status( $from->get_stock_status( 'edit' ) );
}

/**
 * The regular price to give a product made from $product: its regular price, or its active price when only that is
 * set, as on many imported products. Without the fallback such a variation has no price and can't be bought. '0' is a
 * price (WooCommerce sells it); '' is none.
 */
function varconv_regular_price( WC_Product $product ): string {
	$regular = (string) $product->get_regular_price( 'edit' );
	return '' !== $regular ? $regular : (string) $product->get_price( 'edit' );
}

function varconv_delete( int $parent_id ): void {
	$product = wc_get_product( $parent_id );
	foreach ( $product ? $product->get_children() : array() as $child ) {
		wp_delete_post( $child, true );
	}
	wp_delete_post( $parent_id, true );
	wc_delete_product_transients( $parent_id );
}

/**
 * Relevanssi indexes a variable product with its variations' SKUs only when the parent is indexed after them, and
 * drops hidden members only when they are indexed again; WooCommerce's saves above do neither reliably.
 */
function varconv_reindex( array $ids ): void {
	if ( ! function_exists( 'relevanssi_index_doc' ) ) {
		return;
	}
	$fields = function_exists( 'relevanssi_get_custom_fields' ) ? relevanssi_get_custom_fields() : '';
	foreach ( $ids as $id ) {
		relevanssi_index_doc( (int) $id, true, $fields, true );
	}
}

/** @return array<string,int[]> Collection key => product IDs the admin unchecked. */
function varconv_excluded(): array {
	return (array) get_option( VARCONV_EXCLUDED_OPTION, array() );
}

/**
 * Remembers that members of a collection are unchecked ($on) or checked again.
 *
 * @param int[] $product_ids
 */
function varconv_set_excluded( string $key, array $product_ids, bool $on ): void {
	$excluded = varconv_excluded();
	$product_ids = array_map( 'intval', $product_ids );
	$ids = array_diff( array_map( 'intval', $excluded[ $key ] ?? array() ), $product_ids );
	if ( $on ) {
		$ids = array_merge( $ids, $product_ids );
	}
	if ( $ids ) {
		$excluded[ $key ] = array_values( array_unique( $ids ) );
	} else {
		unset( $excluded[ $key ] );
	}
	update_option( VARCONV_EXCLUDED_OPTION, $excluded, false );
}

/**
 * The collections a bulk run creates: the scan's, with at least $min products, without those carrying any of the
 * notes $skip, and without unchecked members.
 */
function varconv_bulk_candidates( int $min = 2, array $skip = array() ): array {
	return varconv_without_excluded(
		varconv_without( varconv_min_size( varconv_candidates()['collections'], max( 2, $min ) ), $skip ),
		varconv_excluded()
	);
}

/**
 * One collection of a bulk run, as the scan proposed it. A collection that needs review by hand (a missing or
 * repeated label) is skipped.
 *
 * @return array{status:string,id:int,message:string} status: made, would (dry run), skip or failed.
 */
function varconv_convert( array $c, bool $dry = false ): array {
	$members = array();
	foreach ( $c['members'] as $m ) {
		$members[ (int) $m['id'] ] = (string) $m['label'];
	}
	$errors = varconv_validate( $c['name'], $c['attribute'], $members );
	if ( $errors ) {
		return array( 'status' => 'skip', 'id' => 0, 'message' => implode( ' ', $errors ) );
	}
	if ( $dry ) {
		return array( 'status' => 'would', 'id' => 0, 'message' => '' );
	}
	try {
		return array( 'status' => 'made', 'id' => varconv_create( $c['name'], $c['attribute'], $members ), 'message' => '' );
	} catch ( RuntimeException $e ) {
		return array( 'status' => 'failed', 'id' => 0, 'message' => varconv_message( $e ) );
	}
}

/**
 * Takes the lock that keeps bulk runs (command line or admin page) from running at once: two runs at once would each
 * make every collection, giving twin products. A run that dies without unlocking loses the lock after $seconds.
 */
function varconv_lock( int $seconds = 600 ): bool {
	global $wpdb;
	$until = (string) ( time() + $seconds );
	// INSERT IGNORE is atomic, unlike add_option(): of two runs starting together, only one inserts the row.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	if ( $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", VARCONV_LOCK_OPTION, $until ) ) ) {
		return true;
	}
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$held = (string) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", VARCONV_LOCK_OPTION ) );
	if ( (int) $held > time() ) {
		return false;
	}
	// The run holding it died: take the expired lock over, unless another run just did.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	return (bool) $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", $until, VARCONV_LOCK_OPTION, $held ) );
}

/** Keeps a held lock for another $seconds, for a long run. */
function varconv_lock_renew( int $seconds = 600 ): void {
	global $wpdb;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$wpdb->update( $wpdb->options, array( 'option_value' => (string) ( time() + $seconds ) ), array( 'option_name' => VARCONV_LOCK_OPTION ) );
}

function varconv_unlock(): void {
	global $wpdb;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$wpdb->delete( $wpdb->options, array( 'option_name' => VARCONV_LOCK_OPTION ) );
}

/**
 * An exception's message as plain text. Messages are HTML-escaped when thrown, for pages that print them; JSON
 * responses and the command line show text, where "&quot;" would appear as written.
 */
function varconv_message( Throwable $e ): string {
	return html_entity_decode( $e->getMessage(), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
}
