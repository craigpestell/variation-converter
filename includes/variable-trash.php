<?php
/**
 * The variable product a conversion empties: one that was split (split.php), or whose last variation for sale was made
 * simple (take-out.php). Its simple products replace it, so it goes to the Trash with its variations, and each SKU is
 * in the store once. A copy of it and of every variation is saved first (copies.php), so Undo can rebuild them all once
 * the Trash is emptied.
 *
 * Meanwhile:
 *   - its reviews are on the first of its simple products, where its old URL leads (redirect.php), and come back on Undo;
 *   - an order line for one of its variations resolves to that variation's simple product (varconv_sold_as());
 *   - History reads what it needs about it from the copy once it is deleted.
 *
 * A split product stays hidden instead when the Trash is turned off, when a copy can't be saved, when a grouped
 * product, a bundle or a menu lists it, or when it was split before the plugin did this. History offers Trash originals
 * for those.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** A product's meta value, from its copy when it is deleted (even if something else has its ID by now). */
function varconv_kept_meta( int $id, string $key ): string {
	if ( in_array( get_post_type( $id ), array( 'product', 'product_variation' ), true ) ) {
		return (string) get_post_meta( $id, $key, true );
	}
	$copy = varconv_copy_data( $id );
	return $copy ? (string) ( array_column( $copy['meta'], 1, 0 )[ $key ] ?? '' ) : '';
}

/** A product's name, from its copy when it is deleted. */
function varconv_kept_name( int $id ): string {
	return in_array( get_post_type( $id ), array( 'product', 'product_variation' ), true ) ? (string) get_post_field( 'post_title', $id, 'raw' ) : (string) ( varconv_copies( array( $id ) )[ $id ]['name'] ?? '' );
}

/** Whether a product was split and is still hidden in the store, not in the Trash. */
function varconv_split_hidden( int $id ): bool {
	return 'product' === get_post_type( $id ) && 'trash' !== get_post_status( $id ) && '' !== (string) get_post_meta( $id, VARCONV_SPLIT_META, true );
}

/** Split or emptied products deleted for good, newest first, that Undo can rebuild. @return int[] */
function varconv_saved_variables( string $kind, string $slug = '' ): array {
	global $wpdb;
	if ( VARCONV_COPIES_VERSION !== get_option( VARCONV_COPIES_OPTION ) ) {
		return array();
	}
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	return array_map( 'intval', $wpdb->get_col( $wpdb->prepare(
		"SELECT c.product_id FROM %i c LEFT JOIN {$wpdb->posts} p ON p.ID = c.product_id AND p.post_type = 'product'
		WHERE p.ID IS NULL AND c.kind = %s AND ( %s = '' OR c.slug = %s ) ORDER BY c.product_id DESC",
		varconv_copies_table(),
		$kind,
		$slug,
		$slug
	) ) );
}

/** Every variation a variable product has or had: on sale, disabled, in the Trash, or deleted with a copy kept. @return int[] */
function varconv_all_variations( int $parent_id ): array {
	global $wpdb;
	// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$ids = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_parent = %d AND post_type = 'product_variation' ORDER BY menu_order, ID", $parent_id ) );
	if ( VARCONV_COPIES_VERSION === get_option( VARCONV_COPIES_OPTION ) ) {
		$ids = array_merge( $ids, $wpdb->get_col( $wpdb->prepare( "SELECT product_id FROM %i WHERE parent_id = %d AND kind = 'variation' ORDER BY product_id", varconv_copies_table(), $parent_id ) ) );
	}
	// phpcs:enable
	return array_values( array_unique( array_merge( array_map( 'intval', $ids ), varconv_trashed_made_simple( $parent_id ) ) ) );
}

/** The first simple product that replaced a split or emptied product and is still a product of its own, or 0. */
function varconv_variable_heir( int $id ): int {
	$simples = (array) json_decode( varconv_kept_meta( $id, VARCONV_SPLIT_META ), true );
	if ( ! array_filter( $simples ) ) {
		$saved = json_decode( varconv_kept_meta( $id, VARCONV_TAKEN_ALL_META ), true );
		$simples = array_map( 'varconv_taken_simple', array_map( 'intval', (array) ( $saved['variations'] ?? array() ) ) );
	}
	foreach ( array_filter( array_map( 'intval', $simples ) ) as $simple ) {
		if ( 'product' === get_post_type( $simple ) && 'trash' !== get_post_status( $simple ) && '' === (string) get_post_meta( $simple, VARCONV_PARENT_META, true ) ) {
			return $simple;
		}
	}
	return 0;
}

/**
 * Saves a copy of a split or emptied product and of each of its variations.
 *
 * @throws RuntimeException When one can't be saved; no copy made here is then left.
 */
function varconv_copy_variable( int $id ): void {
	$made = array();
	try {
		foreach ( array_diff( varconv_all_variations( $id ), varconv_trashed_made_simple( $id ) ) as $variation_id ) {
			varconv_copy_save( $variation_id, $id );
			$made[] = $variation_id;
		}
		varconv_copy_save( $id, 0 );
	} catch ( RuntimeException $e ) {
		array_map( 'varconv_copy_delete', $made );
		throw $e;
	}
}

/**
 * Moves a split or emptied product to the Trash with its variations, after saving the copies.
 *
 * @throws RuntimeException When it can't be copied or moved; it is then left as it was.
 */
function varconv_trash_variable( int $id ): void {
	if ( ! EMPTY_TRASH_DAYS ) {
		throw new RuntimeException( esc_html__( 'The Trash is turned off on this site (EMPTY_TRASH_DAYS is 0), so the product would be deleted for good. It was left as it is.', 'variation-converter-for-woocommerce' ) );
	}
	varconv_copy_variable( $id );
	$heir = varconv_variable_heir( $id );
	if ( $heir ) {
		varconv_move_reviews( $id, $heir );
		varconv_review_counts( $heir );
	}
	wp_trash_post( $id );
	wc_delete_product_transients( $id );
}

/** Moves a product just split to the Trash. The split is done, so nothing here can fail it: it stays hidden instead. */
function varconv_trash_after_split( int $id ): void {
	/**
	 * Filters whether a variable product goes to the Trash right after it is split. Return false to keep it hidden.
	 *
	 * @param bool $trash True, unless a grouped product, a Product Bundles bundle or a navigation menu lists it.
	 * @param int  $id    The variable product.
	 */
	if ( ! EMPTY_TRASH_DAYS || ! apply_filters( 'varconv_trash_after_split', ! varconv_sold_inside( array( $id ) ), $id ) ) {
		return;
	}
	try {
		varconv_trash_variable( $id );
	} catch ( Throwable $e ) {
		wc_get_logger()->warning( varconv_message( $e ), array( 'source' => 'variation-converter' ) );
	}
}

/**
 * Brings back a split or emptied product with its variations: from the Trash, or rebuilt from the copies. One that
 * never left is returned as it is. Variations made simple stay away.
 *
 * @return int Its ID: the old one, unless it had to be rebuilt and something else has that now.
 * @throws RuntimeException When it can't be rebuilt; what was rebuilt is removed again and the copies are kept.
 */
function varconv_variable_back( int $id ): int {
	if ( 'product' === get_post_type( $id ) ) {
		varconv_untrash_original( $id );
		return $id;
	}
	global $wpdb;
	$away = varconv_trashed_made_simple( $id );
	$variations = array_diff( varconv_all_variations( $id ), $away );
	$table = varconv_copies_table();
	// All or nothing: the copies are dropped only once everything is back.
	$rows = array();
	// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	foreach ( array_merge( array( $id ), $variations ) as $copied ) {
		$rows[ $copied ] = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE product_id = %d', $table, $copied ), ARRAY_A );
	}
	$done = array();
	try {
		$new = varconv_copy_restore( $id );
		$done[ $id ] = $new;
		foreach ( $variations as $variation_id ) {
			$done[ $variation_id ] = varconv_copy_restore( $variation_id, $new );
		}
	} catch ( RuntimeException $e ) {
		foreach ( array_reverse( $done, true ) as $old => $made ) {
			varconv_rows_delete( $made );
			$wpdb->replace( $table, $rows[ $old ] );
			if ( $made !== $old ) {
				varconv_swap_id( $made, $old );
			}
		}
		throw $e;
	}
	if ( $new !== $id ) {
		$wpdb->update( $table, array( 'parent_id' => $new ), array( 'parent_id' => $id ) );
	}
	// phpcs:enable
	varconv_reviews_back( $id, $new );
	WC_Product_Variable::sync( $new );
	wc_delete_product_transients( $new );
	return $new;
}

// Back from the Trash, by Undo or by hand: the copies are no longer needed, and its reviews are its own again. Before
// varconv_made_simple_retrash().
add_action( 'untrashed_post', 'varconv_variable_untrashed', 15 );
function varconv_variable_untrashed( $post_id ): void {
	$id = (int) $post_id;
	if ( 'product' !== get_post_type( $id ) || ! varconv_copies( array( $id ) ) || '' !== (string) get_post_meta( $id, VARCONV_PARENT_META, true ) ) {
		return;
	}
	foreach ( array_diff( varconv_all_variations( $id ), varconv_trashed_made_simple( $id ) ) as $variation_id ) {
		varconv_copy_delete( $variation_id );
	}
	varconv_copy_delete( $id );
	varconv_reviews_back( $id, $id );
}

/**
 * A split or emptied product is being deleted for good: copies it first unless that was done, and keeps its reviews.
 * Returns whether a copy is kept, so Undo still works.
 */
function varconv_variable_deleting( int $id ): bool {
	if ( '' === (string) get_post_meta( $id, VARCONV_SPLIT_META, true ) && ! varconv_taken_all( $id ) ) {
		return false;
	}
	if ( varconv_copies( array( $id ) ) ) {
		return true;
	}
	try {
		varconv_copy_variable( $id );
	} catch ( RuntimeException $e ) {
		// The merchant's delete goes ahead; there is then nothing to undo.
		wc_get_logger()->warning( varconv_message( $e ), array( 'source' => 'variation-converter' ) );
		return false;
	}
	wp_untrash_post_comments( $id );
	$heir = varconv_variable_heir( $id );
	if ( $heir ) {
		varconv_move_reviews( $id, $heir );
		varconv_review_counts( $heir );
	}
	return true;
}

// Older versions of WooCommerce leave a deleted product's trashed variations behind. Their IDs must be free for Undo.
add_action( 'deleted_post', 'varconv_variable_deleted', 99 );
function varconv_variable_deleted( $post_id ): void {
	$id = (int) $post_id;
	if ( ! varconv_copies( array( $id ) ) ) {
		return;
	}
	global $wpdb;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$left = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_parent = %d AND post_type = 'product_variation'", $id ) ) );
	foreach ( array_keys( varconv_copies( $left ) ) as $variation_id ) {
		wp_delete_post( $variation_id, true );
	}
}
