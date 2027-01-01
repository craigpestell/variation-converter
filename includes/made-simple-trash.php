<?php
/**
 * What Make simple (take-out.php) leaves behind: the disabled variation. Like a combine's originals, it goes to the
 * Trash once a copy of it is saved (copies.php), so each SKU is in the store once. WordPress has no screen for
 * variations in the Trash, and deletes them after EMPTY_TRASH_DAYS; the copy is what Undo, and the old variant URL's
 * redirect, use from then on.
 *
 * It stays disabled in its variable product, as before, when the Trash is turned off, when the copy can't be saved, or
 * when it was made simple before the plugin did this.
 *
 * Past orders keep the variation's ID. Once it is not for sale, their line's product is the simple product, so a refund
 * puts the stock back where the shop sells it.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Moves variations just made simple to the Trash, after saving a copy of each. Make simple is already done, so nothing
 * here can fail it: one that can't be moved stays disabled.
 *
 * @param int[] $ids
 */
function varconv_trash_made_simple( int $parent_id, array $ids ): void {
	/**
	 * Filters which variations go to the Trash right after Make simple; the rest stay disabled in the variable product.
	 *
	 * @param int[] $ids       The variations.
	 * @param int   $parent_id The variable product.
	 */
	$ids = (array) apply_filters( 'varconv_trash_made_simple', $ids, $parent_id );
	foreach ( EMPTY_TRASH_DAYS ? array_map( 'intval', $ids ) : array() as $id ) {
		try {
			varconv_copy_save( $id, $parent_id );
			wp_trash_post( $id );
		} catch ( Throwable $e ) {
			wc_get_logger()->warning( varconv_message( $e ), array( 'source' => 'variation-converter' ) );
		}
	}
	wc_delete_product_transients( $parent_id );
}

/**
 * The variations of a variable product that were made simple and have a copy: in the Trash, or deleted from it.
 *
 * @return int[]
 */
function varconv_trashed_made_simple( int $parent_id ): array {
	global $wpdb;
	if ( ! get_option( VARCONV_COPIES_OPTION ) ) {
		return array();
	}
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	return array_map( 'intval', $wpdb->get_col( $wpdb->prepare(
		"SELECT DISTINCT c.product_id FROM %i c JOIN {$wpdb->postmeta} m ON m.meta_key IN ( %s, %s ) AND m.meta_value = CAST( c.product_id AS CHAR )
		WHERE c.parent_id = %d ORDER BY c.product_id",
		varconv_copies_table(),
		VARCONV_TAKEN_META,
		VARCONV_TAKEN_WAS_META,
		$parent_id
	) ) );
}

/** The variable product a variation is or was in, also once either is deleted but has a copy; 0 when that is gone. */
function varconv_variation_parent( int $variation_id ): int {
	$parent_id = (int) wp_get_post_parent_id( $variation_id ) ?: (int) ( varconv_copies( array( $variation_id ) )[ $variation_id ]['parent'] ?? 0 );
	return 'product' === get_post_type( $parent_id ) || varconv_copies( array( $parent_id ) ) ? $parent_id : 0;
}

/**
 * Puts a variation made simple back in its variable product, still disabled: from the Trash, or rebuilt from its copy.
 * One that never left is returned as it is.
 *
 * @return int Its ID: the old one, unless it had to be rebuilt and something else has that now.
 * @throws RuntimeException When it can't be rebuilt.
 */
function varconv_made_simple_back( int $variation_id ): int {
	if ( 'product_variation' !== get_post_type( $variation_id ) ) {
		$variation_id = varconv_copy_restore( $variation_id, varconv_variation_parent( $variation_id ) );
	} elseif ( 'trash' === get_post_status( $variation_id ) ) {
		varconv_untrash_original( $variation_id );
	} else {
		return $variation_id;
	}
	varconv_copy_delete( $variation_id );
	// Values renamed while it was away (rename-value.php), also in the default it keeps for Undo.
	$parent_id = (int) wp_get_post_parent_id( $variation_id );
	$variation = wc_get_product( $variation_id );
	$values = $variation ? $variation->get_variation_attributes() : array();
	foreach ( array_diff_assoc( varconv_values_now( $parent_id, $values ), $values ) as $key => $value ) {
		update_post_meta( $variation_id, $key, wp_slash( $value ) );
	}
	$kept = json_decode( (string) get_post_meta( $variation_id, VARCONV_TAKEN_DEFAULT_META, true ), true );
	if ( is_array( $kept ) ) {
		$now = array();
		foreach ( $kept as $key => $value ) {
			$now[ $key ] = varconv_values_now( $parent_id, array( 'attribute_' . $key => $value ) )[ 'attribute_' . $key ];
		}
		update_post_meta( $variation_id, VARCONV_TAKEN_DEFAULT_META, wp_slash( (string) wp_json_encode( $now ) ) );
	}
	clean_post_cache( $variation_id );
	wc_delete_product_transients( $parent_id );
	return $variation_id;
}

/**
 * Option values (attribute_* name => value) as the variable product writes them now: renamed since, or only in case.
 *
 * @param array<string,string> $values
 * @return array<string,string>
 */
function varconv_values_now( int $parent_id, array $values ): array {
	$values = array_map( 'strval', array_merge( $values, varconv_renamed_query( $parent_id, $values ) ) );
	$parent = wc_get_product( $parent_id );
	$attributes = $parent ? $parent->get_attributes( 'edit' ) : array();
	foreach ( $values as $name => $value ) {
		$attribute = $attributes[ substr( $name, strlen( 'attribute_' ) ) ] ?? null;
		$options = $attribute instanceof WC_Product_Attribute && ! $attribute->is_taxonomy() ? array_map( 'strval', $attribute->get_options() ) : array();
		if ( '' !== $value && $options && ! in_array( $value, $options, true ) ) {
			$same = array_filter( $options, static fn( $o ) => sanitize_title( $o ) === sanitize_title( $value ) );
			$values[ $name ] = $same ? (string) reset( $same ) : $value;
		}
	}
	return $values;
}

/**
 * A variation's option values under attribute_* names, with any renamed since, also once it is deleted.
 *
 * @return array<string,string>|null Null when nothing is known of it.
 */
function varconv_variation_options( int $variation_id ): ?array {
	$variation = 'product_variation' === get_post_type( $variation_id ) ? wc_get_product( $variation_id ) : null;
	if ( $variation instanceof WC_Product_Variation ) {
		$values = $variation->get_variation_attributes();
	} else {
		$copy = varconv_copy_data( $variation_id );
		if ( ! $copy ) {
			return null;
		}
		$values = array_filter( array_column( $copy['meta'], 1, 0 ), static fn( $key ) => 0 === strpos( (string) $key, 'attribute_' ), ARRAY_FILTER_USE_KEY );
	}
	return varconv_values_now( varconv_variation_parent( $variation_id ), $values );
}

/**
 * What the shop sells now in place of a variation made simple or split: the simple product, or its new variation once
 * that was combined again. 0 when the variation itself is for sale, or nothing took its place.
 */
function varconv_sold_as( int $variation_id ): int {
	return $variation_id && 'publish' !== get_post_status( $variation_id ) ? varconv_replacement( $variation_id ) : 0;
}

/** The simple product made from a variation by Make simple or a split, or the variation that one became since, or 0. */
function varconv_replacement( int $variation_id ): int {
	$id = varconv_taken_simple( $variation_id ) ?: varconv_taken_was( $variation_id );
	if ( $id ) {
		return $id;
	}
	global $wpdb;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$simple = (int) $wpdb->get_var( $wpdb->prepare(
		"SELECT p.ID FROM {$wpdb->posts} p JOIN {$wpdb->postmeta} t ON t.post_id = p.ID AND t.meta_key = %s AND t.meta_value = %s
		JOIN {$wpdb->postmeta} f ON f.post_id = p.ID AND f.meta_key = %s
		WHERE p.post_type = 'product' AND p.post_status <> 'trash' ORDER BY p.ID DESC LIMIT 1",
		VARCONV_TWIN_META,
		(string) $variation_id,
		VARCONV_SPLIT_FROM_META
	) );
	// Combined since, and its original kept hidden: the variation there is what is for sale.
	return $simple && '' !== (string) get_post_meta( $simple, VARCONV_PARENT_META, true ) ? ( varconv_variation_for( $simple ) ?: $simple ) : $simple;
}

/** The variation an order line was for, 0 for none. Read from the line itself: WooCommerce gives 0 once it is deleted. */
function varconv_line_variation( $item ): int {
	return $item instanceof WC_Order_Item_Product && $item->get_id() ? (int) wc_get_order_item_meta( $item->get_id(), '_variation_id' ) : 0;
}

// WooCommerce brings back every variation with a variable product restored from the Trash. Those made simple go back.
add_action( 'untrashed_post', 'varconv_made_simple_retrash', 20 );
function varconv_made_simple_retrash( $post_id ): void {
	if ( 'product' !== get_post_type( (int) $post_id ) ) {
		return;
	}
	foreach ( varconv_trashed_made_simple( (int) $post_id ) as $id ) {
		if ( 'private' === get_post_status( $id ) ) {
			wp_trash_post( $id );
		}
	}
	wc_delete_product_transients( (int) $post_id );
}

/*
 * Deleted for good. Priority 5: before WooCommerce deletes a variable product's variations with it.
 *   - A variable product that was split or emptied: a copy is kept, so Undo still works (variable-trash.php).
 *   - Any other variable product: there is nothing left to undo, so its simple products become ordinary ones and the
 *     copies go.
 *   - A disabled variation (from before they went to the Trash): copied first, so Undo still works.
 *   - The simple product: its variation comes back disabled, or it would be in no screen at all.
 */
add_action( 'before_delete_post', 'varconv_made_simple_deleting', 5 );
function varconv_made_simple_deleting( $post_id ): void {
	static $parents = array();
	global $wpdb;
	$id = (int) $post_id;
	$type = get_post_type( $id );
	if ( 'product_variation' === $type ) {
		$parent_id = (int) wp_get_post_parent_id( $id );
		if ( isset( $parents[ $parent_id ] ) || ! varconv_sold_as( $id ) || varconv_copies( array( $id ) ) ) {
			return;
		}
		try {
			varconv_copy_save( $id, $parent_id );
		} catch ( RuntimeException $e ) {
			wc_get_logger()->warning( varconv_message( $e ), array( 'source' => 'variation-converter' ) );
		}
		return;
	}
	if ( 'product' !== $type ) {
		return;
	}
	$variation_id = (int) get_post_meta( $id, VARCONV_TAKEN_META, true );
	if ( $variation_id ) {
		$parent_id = varconv_variation_parent( $variation_id );
		if ( $parent_id && 'product' === get_post_type( $parent_id ) && ( 'trash' === get_post_status( $variation_id ) || varconv_copies( array( $variation_id ) ) ) ) {
			try {
				varconv_made_simple_back( $variation_id );
			} catch ( RuntimeException $e ) {
				wc_get_logger()->warning( varconv_message( $e ), array( 'source' => 'variation-converter' ) );
			}
		}
		return;
	}
	$parents[ $id ] = true;
	if ( varconv_variable_deleting( $id ) ) {
		return;
	}
	$saved = varconv_trashed_made_simple( $id );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$children = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_parent = %d AND post_type = 'product_variation'", $id ) ) );
	varconv_forget_taken( array_unique( array_merge( $children, $saved ) ) );
	array_map( 'varconv_copy_delete', $saved );
}
