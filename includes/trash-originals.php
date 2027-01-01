<?php
/**
 * Trash originals: once a combine has made its variations, the simple products they came from go to the Trash, so each
 * SKU is in the store once (varconv_trash_after_combine()). Combines made before the plugin did this keep their hidden
 * originals until the merchant chooses Trash originals in History. Nothing is deleted for good here: WordPress empties
 * the Trash itself after EMPTY_TRASH_DAYS (30 by default), or the merchant empties it. Where the Trash is turned off,
 * originals stay hidden.
 *
 * Before an original goes to the Trash:
 *   - a copy of it is saved and checked (copies.php); without one it stays where it is;
 *   - its reviews move to the variable product, so they show there and count toward its rating (each keeps the
 *     original's ID in _varconv_review_from, so they can move back);
 *   - its slug is kept in _varconv_old_slug on its variation and on the variable product, so its old page keeps sending
 *     shoppers and search engines (301) to the variation's URL even once it is deleted for good (redirect.php).
 * Past orders keep their line items (name, SKU, price) whatever happens to the product.
 *
 * While an original is in the Trash, Undo of the combine and Make simple of its variation restore it from the Trash
 * first, with its reviews. Restoring it from the Trash by hand also takes its reviews back. Once it has been deleted
 * for good, they rebuild it from the copy. Only an original deleted before the plugin kept copies can't come back, and
 * its combine can't be undone, since Undo would delete the variation that is now all there is of it.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const VARCONV_OLD_SLUG_META = '_varconv_old_slug';
const VARCONV_REVIEW_FROM_META = '_varconv_review_from';
const VARCONV_REVIEW_BEFORE_META = '_varconv_review_before';

/**
 * The original simple products of a combined variable product, by state: still hidden, in the Trash, deleted for
 * good with a copy kept here (saved), or deleted without one (gone).
 *
 * @return array{hidden:int[],trash:int[],saved:int[],gone:int[]}
 */
function varconv_originals( int $parent_id ): array {
	$out = array( 'hidden' => array(), 'trash' => array(), 'saved' => array(), 'gone' => array() );
	$listed = (array) json_decode( (string) get_post_meta( $parent_id, VARCONV_META, true ), true );
	$ids = array_values( array_unique( array_merge( array_map( 'intval', $listed ), varconv_members( $parent_id ) ) ) );
	foreach ( $ids as $id ) {
		$status = get_post_status( $id );
		if ( false === $status || 'product' !== get_post_type( $id ) ) {
			$out['gone'][] = $id;
		} elseif ( 'trash' === $status ) {
			$out['trash'][] = $id;
		} elseif ( (int) get_post_meta( $id, VARCONV_PARENT_META, true ) === $parent_id ) {
			$out['hidden'][] = $id;
		}
	}
	if ( $out['gone'] ) {
		$out['saved'] = array_keys( varconv_copies( $out['gone'] ) );
		$out['gone'] = array_values( array_diff( $out['gone'], $out['saved'] ) );
	}
	return $out;
}

/**
 * Moves a combined product's hidden originals to the Trash, after saving a copy of each, moving their reviews to the
 * variable product and keeping their slugs for the redirect.
 *
 * @param int[]|null $only Only these of them; null for all.
 * @return int Originals moved to the Trash.
 * @throws RuntimeException When there is nothing to move, or an original could not be copied; the others are moved.
 */
function varconv_trash_originals( int $parent_id, ?array $only = null ): int {
	if ( varconv_split_hidden( $parent_id ) ) {
		// A split's original is the variable product itself.
		varconv_trash_variable( $parent_id );
		return 1;
	}
	$parent = wc_get_product( $parent_id );
	if ( ! $parent instanceof WC_Product_Variable || '' === (string) $parent->get_meta( VARCONV_META ) ) {
		/* translators: %d: product ID. */
		throw new RuntimeException( esc_html( sprintf( __( 'Product %d is not a variable product combined by Variation Converter.', 'variation-converter-for-woocommerce' ), $parent_id ) ) );
	}
	if ( ! EMPTY_TRASH_DAYS ) {
		throw new RuntimeException( esc_html__( 'The Trash is turned off on this site (EMPTY_TRASH_DAYS is 0), so the originals would be deleted for good. They were left hidden.', 'variation-converter-for-woocommerce' ) );
	}
	$hidden = varconv_originals( $parent_id )['hidden'];
	$hidden = null === $only ? $hidden : array_values( array_intersect( $hidden, $only ) );
	if ( ! $hidden ) {
		/* translators: %s: product name. */
		throw new RuntimeException( esc_html( sprintf( __( '%s has no hidden originals left.', 'variation-converter-for-woocommerce' ), $parent->get_name( 'edit' ) ) ) );
	}
	$moved = array();
	$errors = array();
	foreach ( $hidden as $id ) {
		try {
			varconv_copy_save( $id, $parent_id );
		} catch ( RuntimeException $e ) {
			$errors[] = varconv_message( $e );
			continue;
		}
		varconv_hand_over( $id, $parent_id );
		if ( wp_trash_post( $id ) ) {
			$moved[] = $id;
		}
	}
	varconv_review_counts( $parent_id );
	wc_delete_product_transients( $parent_id );
	delete_transient( VARCONV_SCAN_TRANSIENT );
	/**
	 * Fires after a combined product's hidden originals were moved to the Trash.
	 *
	 * @param int   $parent_id The variable product.
	 * @param int[] $ids       The originals.
	 */
	do_action( 'varconv_originals_trashed', $parent_id, $moved );
	if ( $errors ) {
		throw new RuntimeException( esc_html( implode( ' ', $errors ) ) );
	}
	return count( $moved );
}

/**
 * Hands an original's old address and reviews to its variation and variable product, before it goes. The variation
 * also gets the original's ID if it was made before the plugin recorded that, as it can't be matched by SKU later.
 */
function varconv_hand_over( int $id, int $parent_id ): void {
	$slug = (string) get_post_meta( $id, '_wp_desired_post_slug', true ) ?: (string) get_post_field( 'post_name', $id, 'raw' );
	$variation_id = (int) array_search( $id, varconv_twins( $parent_id, array( $id ) ), true );
	if ( $variation_id ) {
		update_post_meta( $variation_id, VARCONV_TWIN_META, (string) $id );
		// A product Make simple once made: the old variant URL it stands for (redirect.php) now leads to this variation.
		// So does one a split made.
		$was = (string) get_post_meta( $id, VARCONV_TAKEN_WAS_META, true );
		if ( '' === $was && '' !== (string) get_post_meta( $id, VARCONV_SPLIT_FROM_META, true ) ) {
			$was = (string) get_post_meta( $id, VARCONV_TWIN_META, true );
		}
		if ( '' !== $was ) {
			update_post_meta( $variation_id, VARCONV_TAKEN_WAS_META, $was );
		}
	}
	if ( '' !== $slug ) {
		if ( ! in_array( $slug, get_post_meta( $parent_id, VARCONV_OLD_SLUG_META ), true ) ) {
			add_post_meta( $parent_id, VARCONV_OLD_SLUG_META, $slug );
		}
		if ( $variation_id ) {
			update_post_meta( $variation_id, VARCONV_OLD_SLUG_META, $slug );
		}
	}
	varconv_move_reviews( $id, $parent_id );
}

/**
 * Moves the products a combine just took to the Trash. The combine is already done, so nothing here can fail it: an
 * original that can't be moved stays hidden, and History offers Trash originals for it.
 *
 * @param int[] $ids The simple products just combined.
 */
function varconv_trash_after_combine( int $parent_id, array $ids ): void {
	/**
	 * Filters which originals go to the Trash right after a combine; the rest stay hidden. Return an empty array to
	 * keep them all. Products listed in a grouped product, a Product Bundles bundle or a navigation menu are left
	 * out already, since those would lose them.
	 *
	 * @param int[] $ids       The simple products.
	 * @param int   $parent_id The combined product.
	 */
	$ids = array_map( 'intval', (array) apply_filters( 'varconv_trash_after_combine', array_values( array_diff( $ids, varconv_sold_inside( $ids ) ) ), $parent_id ) );
	if ( ! $ids || ! EMPTY_TRASH_DAYS ) {
		return;
	}
	try {
		varconv_trash_originals( $parent_id, $ids );
	} catch ( Throwable $e ) {
		wc_get_logger()->warning( varconv_message( $e ), array( 'source' => 'variation-converter' ) );
	}
}

/**
 * Those of these products that a grouped product, a bundle (the Product Bundles extension) or a navigation menu lists
 * by ID. All of them keep working with a hidden product, but drop one in the Trash.
 *
 * @param int[] $ids
 * @return int[]
 */
function varconv_sold_inside( array $ids ): array {
	global $wpdb;
	$listed = array();
	// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	foreach ( $wpdb->get_col( "SELECT m.meta_value FROM {$wpdb->postmeta} m JOIN {$wpdb->posts} p ON p.ID = m.post_id WHERE m.meta_key = '_children' AND p.post_type = 'product' AND p.post_status <> 'trash'" ) as $children ) {
		$listed = array_merge( $listed, array_map( 'intval', array_filter( (array) maybe_unserialize( $children ), 'is_scalar' ) ) );
	}
	$bundles = $wpdb->prefix . 'woocommerce_bundled_items';
	if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $bundles ) ) ) ) {
		$listed = array_merge( $listed, array_map( 'intval', $wpdb->get_col( $wpdb->prepare( 'SELECT product_id FROM %i', $bundles ) ) ) );
	}
	$listed = array_merge( $listed, array_map( 'intval', $wpdb->get_col(
		"SELECT o.meta_value FROM {$wpdb->postmeta} o JOIN {$wpdb->postmeta} t ON t.post_id = o.post_id AND t.meta_key = '_menu_item_object' AND t.meta_value = 'product'
		WHERE o.meta_key = '_menu_item_object_id'"
	) ) );
	// phpcs:enable
	return array_values( array_intersect( array_map( 'intval', $ids ), $listed ) );
}

/**
 * Trash originals for several History rows. Rows with nothing to move (a Made simple, or a conversion
 * whose originals are already in the Trash) are skipped and counted, so "select all" and then this action does every combine
 * it can. A combine that fails is reported and the rest carry on. $stop, checked before each, ends the run early
 * when it returns true.
 *
 * @param int[] $ids Products listed in History.
 * @return array{done:int,products:int,skipped:int,ran:int,errors:string[]}
 */
function varconv_trash_originals_many( array $ids, ?callable $stop = null ): array {
	$out = array( 'done' => 0, 'products' => 0, 'skipped' => 0, 'ran' => 0, 'errors' => array() );
	$combined = varconv_created();
	foreach ( array_unique( array_map( 'intval', $ids ) ) as $id ) {
		if ( $stop && $stop() ) {
			break;
		}
		++$out['ran'];
		if ( ! varconv_split_hidden( $id ) && ( ! in_array( $id, $combined, true ) || ! varconv_originals( $id )['hidden'] ) ) {
			++$out['skipped'];
			continue;
		}
		try {
			$out['products'] += varconv_trash_originals( $id );
			++$out['done'];
		} catch ( RuntimeException $e ) {
			$out['errors'][] = varconv_message( $e );
		}
		varconv_lock_renew();
	}
	return $out;
}

/**
 * Restores an original from the Trash with the status it had (the untrashed_post hook below brings its reviews back
 * and drops its kept slug). It shares its SKU and GTIN with its variation, which WooCommerce would otherwise clear on
 * restore.
 */
function varconv_untrash_original( int $id ): void {
	if ( 'trash' !== get_post_status( $id ) ) {
		return;
	}
	// Priority 98, so callers that already allow duplicates at 99 (Make simple) keep theirs.
	add_filter( 'wc_product_has_unique_sku', '__return_false', 98 );
	add_filter( 'wc_product_has_global_unique_id', '__return_false', 98 );
	wp_untrash_post( $id );
	remove_filter( 'wc_product_has_unique_sku', '__return_false', 98 );
	remove_filter( 'wc_product_has_global_unique_id', '__return_false', 98 );
}

// An original back from the Trash, by Undo, Make simple or by hand, gets the status it had (WordPress 5.6+ would
// make it a draft), so it is not a draft after a later Undo or Make simple.
add_filter( 'wp_untrash_post_status', 'varconv_original_untrash_status', 10, 3 );
function varconv_original_untrash_status( $status, $post_id, $previous ) {
	if ( 'product' === get_post_type( (int) $post_id ) && '' !== (string) get_post_meta( (int) $post_id, VARCONV_PARENT_META, true ) && varconv_status_ok( (string) $previous ) ) {
		return $previous;
	}
	return $status;
}

// An original back from the Trash, by Undo, Make simple or by hand: its reviews and its page are its own again.
add_action( 'untrashed_post', 'varconv_original_untrashed' );
function varconv_original_untrashed( $post_id ): void {
	$id = (int) $post_id;
	if ( 'product' === get_post_type( $id ) && '' !== (string) get_post_meta( $id, VARCONV_PARENT_META, true ) ) {
		varconv_original_back( $id, (string) get_post_meta( $id, '_wp_desired_post_slug', true ) ?: (string) get_post_field( 'post_name', $id, 'raw' ) );
	}
}

/**
 * An original exists again, from the Trash or from its copy: gives it its reviews and its old address ($slug) back,
 * and drops the copy.
 */
function varconv_original_back( int $id, string $slug ): void {
	varconv_copy_delete( $id );
	$parent_id = (int) get_post_meta( $id, VARCONV_PARENT_META, true );
	varconv_reviews_back( $id, $id );
	if ( '' !== $slug ) {
		delete_post_meta( $parent_id, VARCONV_OLD_SLUG_META, $slug );
		foreach ( varconv_twins( $parent_id, array( $id ) ) as $variation_id => $simple_id ) {
			delete_post_meta( $variation_id, VARCONV_OLD_SLUG_META );
			delete_post_meta( $variation_id, VARCONV_TAKEN_WAS_META );
		}
	}
	varconv_review_counts( $id );
	varconv_review_counts( $parent_id );
}

/**
 * The variation that stands for an original by its old ID, whatever state the original is in, or 0. Only one whose
 * combined product still exists.
 */
function varconv_variation_for( int $original_id ): int {
	global $wpdb;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	return $original_id ? (int) $wpdb->get_var( $wpdb->prepare(
		"SELECT v.ID FROM {$wpdb->postmeta} m JOIN {$wpdb->posts} v ON v.ID = m.post_id AND v.post_type = 'product_variation' AND v.post_status <> 'trash'
		JOIN {$wpdb->postmeta} c ON c.post_id = v.post_parent AND c.meta_key = %s
		WHERE m.meta_key = %s AND m.meta_value = %s ORDER BY v.ID DESC LIMIT 1",
		VARCONV_META,
		VARCONV_TWIN_META,
		(string) $original_id
	) ) : 0;
}

// An order from before the combine: its line's product is the variation sold now, so a refund puts the stock back where
// the shop sells it, and the line still has a product once the original is deleted. The order itself isn't changed.
add_filter( 'woocommerce_order_item_product', 'varconv_order_item_product', 10, 2 );
function varconv_order_item_product( $product, $item ) {
	// A variation made simple since (made-simple-trash.php). Once it is deleted, WooCommerce gives the variable product.
	if ( ! $product || $product->is_type( array( 'variable', 'variation' ) ) ) {
		$sold = varconv_sold_as( varconv_line_variation( $item ) );
		if ( $sold ) {
			return wc_get_product( $sold ) ?: $product;
		}
	}
	if ( $product && ( ! $product->is_type( 'simple' ) || ! $product->get_meta( VARCONV_PARENT_META ) ) ) {
		return $product;
	}
	// The stored ID: WooCommerce reads it as 0 once the product is deleted.
	$id = $product ? $product->get_id() : ( $item instanceof WC_Order_Item_Product && ! $item->get_variation_id() ? (int) wc_get_order_item_meta( $item->get_id(), '_product_id' ) : 0 );
	$variation_id = varconv_variation_for( $id );
	return $variation_id ? ( wc_get_product( $variation_id ) ?: $product ) : $product;
}

/*
 * Order again on such an order. WooCommerce puts the line's product and variation IDs in the cart as they are, so for
 * that request the line gives the combined product's and the variation's.
 */
add_filter( 'woocommerce_order_item_get_product_id', 'varconv_order_again_id', 10, 2 );
add_filter( 'woocommerce_order_item_get_variation_id', 'varconv_order_again_id', 10, 2 );
function varconv_order_again_id( $value, $item ) {
	static $busy = false;
	if ( $busy || ! isset( $_GET['order_again'] ) || ! $item instanceof WC_Order_Item_Product ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only says which request this is; WooCommerce checks its nonce.
		return $value;
	}
	$busy = true;
	$line = varconv_line_variation( $item );
	$sold = varconv_sold_as( $line );
	$variation_id = $line ? ( 'product_variation' === get_post_type( $sold ) ? $sold : 0 ) : varconv_variation_for( (int) wc_get_order_item_meta( $item->get_id(), '_product_id' ) );
	$busy = false;
	if ( $sold && ! $variation_id ) {
		// Made simple: the simple product, no variation.
		return 'woocommerce_order_item_get_variation_id' === current_filter() ? 0 : $sold;
	}
	if ( ! $variation_id ) {
		return $value;
	}
	return 'woocommerce_order_item_get_variation_id' === current_filter() ? $variation_id : (int) wp_get_post_parent_id( $variation_id );
}

// The old line has no options on it; the cart shows the variation's.
add_filter( 'woocommerce_add_order_again_cart_item', 'varconv_order_again_options' );
function varconv_order_again_options( $cart_item ) {
	$product = $cart_item['data'] ?? null;
	if ( $product instanceof WC_Product_Variation && empty( $cart_item['variation'] ) && '' !== (string) $product->get_meta( VARCONV_TWIN_META ) ) {
		$cart_item['variation'] = $product->get_variation_attributes();
	}
	return $cart_item;
}

// An old "Add to cart" link (?add-to-cart=ID) adds the variation sold now.
add_filter( 'woocommerce_add_to_cart_product_id', 'varconv_add_to_cart_id' );
function varconv_add_to_cart_id( $product_id ) {
	$id = (int) $product_id;
	if ( $id && 'product' === get_post_type( $id ) && '' === (string) get_post_meta( $id, VARCONV_PARENT_META, true ) ) {
		return $product_id;
	}
	return varconv_variation_for( $id ) ?: ( varconv_sold_as( $id ) ?: $product_id );
}

/**
 * Gives a product ($to) back the reviews that were moved off it, wherever they are now. $from is the ID it had then.
 */
function varconv_reviews_back( int $from, int $to ): void {
	global $wpdb;
	// Not get_comments(): without a post ID, WooCommerce leaves product reviews out of it.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$ids = $wpdb->get_col( $wpdb->prepare(
		"SELECT DISTINCT c.comment_ID FROM {$wpdb->comments} c JOIN {$wpdb->commentmeta} m ON m.comment_id = c.comment_ID
		WHERE m.meta_key = %s AND m.meta_value IN ( %s, %s )",
		VARCONV_REVIEW_FROM_META,
		(string) $from,
		(string) $to
	) );
	$held = array( $to );
	foreach ( $ids as $comment_id ) {
		$comment_id = (int) $comment_id;
		$held[] = (int) get_comment( $comment_id )->comment_post_ID;
		varconv_comment_to( $comment_id, $to );
		// Moved twice (a split's simple product that was then combined): the earlier move is still to be undone.
		$before = (string) get_comment_meta( $comment_id, VARCONV_REVIEW_BEFORE_META, true );
		delete_comment_meta( $comment_id, VARCONV_REVIEW_BEFORE_META );
		if ( '' !== $before ) {
			update_comment_meta( $comment_id, VARCONV_REVIEW_FROM_META, $before );
		} else {
			delete_comment_meta( $comment_id, VARCONV_REVIEW_FROM_META );
		}
	}
	array_map( 'varconv_review_counts', array_unique( $held ) );
}

/** Moves every review (and any other comment) on product $from to product $to, noting where each came from. */
function varconv_move_reviews( int $from, int $to ): void {
	$ids = get_comments(
		array(
			'post_id' => $from,
			'status'  => 'all',
			'type'    => 'all',
			'fields'  => 'ids',
		)
	);
	foreach ( $ids as $comment_id ) {
		if ( varconv_comment_to( (int) $comment_id, $to ) ) {
			$before = (string) get_comment_meta( (int) $comment_id, VARCONV_REVIEW_FROM_META, true );
			if ( '' !== $before && (string) $from !== $before ) {
				update_comment_meta( (int) $comment_id, VARCONV_REVIEW_BEFORE_META, $before );
			}
			update_comment_meta( (int) $comment_id, VARCONV_REVIEW_FROM_META, (string) $from );
		}
	}
	varconv_review_counts( $from );
}

function varconv_comment_to( int $comment_id, int $post_id ): bool {
	return 1 === wp_update_comment(
		array(
			'comment_ID'      => $comment_id,
			'comment_post_ID' => $post_id,
		)
	);
}

/** A product's comment count, average rating and review count, after reviews moved. */
function varconv_review_counts( int $id ): void {
	wp_update_comment_count_now( $id );
	if ( class_exists( 'WC_Comments' ) && 'product' === get_post_type( $id ) ) {
		WC_Comments::clear_transients( $id );
	}
}

/**
 * Where the old URL of an original moved to the Trash (or deleted from it) goes: its variation's URL, or the variable
 * product's when the variation is not enabled or is gone. Empty when $slug names no such product, or its variable
 * product is not published.
 */
function varconv_trashed_original_url( string $slug ): string {
	global $wpdb;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$rows = $wpdb->get_results( $wpdb->prepare(
		"SELECT p.ID, p.post_type, p.post_parent FROM {$wpdb->postmeta} m JOIN {$wpdb->posts} p ON p.ID = m.post_id
		WHERE m.meta_key = %s AND m.meta_value = %s AND p.post_type IN ( 'product', 'product_variation' )
		ORDER BY p.post_type = 'product_variation' DESC, p.ID DESC",
		VARCONV_OLD_SLUG_META,
		sanitize_title( $slug )
	) );
	foreach ( $rows as $row ) {
		$variation = 'product_variation' === $row->post_type;
		$parent_id = $variation ? (int) $row->post_parent : (int) $row->ID;
		if ( 'publish' !== get_post_status( $parent_id ) ) {
			continue;
		}
		$url = $variation ? varconv_variant_url( (int) $row->ID ) : '';
		/** This filter is documented in includes/redirect.php */
		return (string) apply_filters(
			'varconv_redirect_url',
			'' !== $url ? $url : (string) get_permalink( $parent_id ),
			$variation ? (int) get_post_meta( (int) $row->ID, VARCONV_TWIN_META, true ) : 0,
			$parent_id
		);
	}
	return '';
}
