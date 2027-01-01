<?php
/**
 * The plugin's own copies of combined products' originals. Before an original goes to the Trash (trash-originals.php)
 * its whole record is copied here and read back to check it, so Undo and Make simple can rebuild it after the Trash
 * is emptied. An original that is deleted without having been through that, by hand or from the Trash of a combine
 * made before copies existed, is copied as it is deleted.
 *
 * A copy is one row of the plugin's own table: the product's post row, every meta row (other plugins' too), its terms
 * and the media attached to it, as JSON. A variation that was made simple is copied the same way
 * (made-simple-trash.php), as are a product that was split or emptied and its variations (variable-trash.php). It is a table, not meta on the variation, because WordPress loads all of a
 * variation's meta whenever a shopper sees it. Reviews aren't in it: they move to the variable product and move back.
 * What another plugin keeps about the product in tables of its own is not in it either.
 *
 * A rebuilt product has its old ID, so orders, reviews and other products' links find it again. Should something else
 * have that ID by then, it gets a new one. A copy is dropped once its product exists again. Deleting the combined
 * product itself keeps the copies: `wp varconv restore-original` brings those products back.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Set once the table exists, so a store that has never needed a copy has no table and makes no queries to one. Its
// value is the table's version: 2 added kind and slug.
const VARCONV_COPIES_OPTION = 'varconv_copies';
const VARCONV_COPIES_VERSION = '2';

function varconv_copies_table(): string {
	global $wpdb;
	return $wpdb->prefix . 'varconv_copies';
}

function varconv_copies_install(): void {
	global $wpdb;
	require_once ABSPATH . 'wp-admin/includes/upgrade.php';
	$table = varconv_copies_table();
	dbDelta(
		"CREATE TABLE {$table} (
  product_id bigint(20) unsigned NOT NULL,
  parent_id bigint(20) unsigned NOT NULL DEFAULT 0,
  sku varchar(191) NOT NULL DEFAULT '',
  name text NOT NULL,
  kind varchar(20) NOT NULL DEFAULT '',
  slug varchar(200) NOT NULL DEFAULT '',
  saved datetime NOT NULL,
  data longtext NOT NULL,
  PRIMARY KEY  (product_id),
  KEY parent_id (parent_id),
  KEY kind_slug (kind,slug(100))
) {$wpdb->get_charset_collate()};"
	);
	update_option( VARCONV_COPIES_OPTION, VARCONV_COPIES_VERSION, true );
}

// Deleting a site of a network deletes its copies with its products.
add_filter( 'wpmu_drop_tables', 'varconv_copies_drop_table' );
function varconv_copies_drop_table( $tables ) {
	$tables[] = varconv_copies_table();
	return $tables;
}

/**
 * Everything WordPress stores about a product, straight from the database. One in the Trash is described as it was
 * before, with its own status and slug.
 *
 * @return array{post:array,meta:array,terms:array,media:int[]}|null Null when there is no such product.
 */
function varconv_copy_read( int $id ): ?array {
	global $wpdb;
	// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the stored rows, not what filters or a cache make of them.
	$post = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->posts} WHERE ID = %d AND post_type IN ( 'product', 'product_variation' )", $id ), ARRAY_A );
	if ( ! $post ) {
		return null;
	}
	$meta = $wpdb->get_results( $wpdb->prepare( "SELECT meta_key, meta_value FROM {$wpdb->postmeta} WHERE post_id = %d ORDER BY meta_id", $id ), ARRAY_N );
	$terms = $wpdb->get_results( $wpdb->prepare(
		"SELECT tt.term_taxonomy_id, tt.taxonomy, tr.term_order FROM {$wpdb->term_relationships} tr
		JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id WHERE tr.object_id = %d",
		$id
	), ARRAY_N );
	$media = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_parent = %d AND post_type = 'attachment'", $id ) );
	// phpcs:enable
	// WordPress's own columns only: one another plugin added may be gone by the time the row is put back.
	$post = array_intersect_key( $post, get_class_vars( 'WP_Post' ) );
	if ( 'trash' === $post['post_status'] ) {
		$was = array_column( $meta, 1, 0 );
		$status = (string) ( $was['_wp_trash_meta_status'] ?? '' );
		$post['post_status'] = varconv_status_ok( $status ) ? $status : 'draft';
		$post['post_name'] = (string) ( $was['_wp_desired_post_slug'] ?? '' ) ?: (string) preg_replace( '/__trashed(-\d+)?$/', '', $post['post_name'] );
		$trash = array( '_wp_trash_meta_status', '_wp_trash_meta_time', '_wp_trash_meta_comments_status', '_wp_desired_post_slug' );
		$meta = array_values( array_filter( $meta, static fn( $m ) => ! in_array( $m[0], $trash, true ) ) );
	}
	return array(
		'post'  => $post,
		'meta'  => $meta,
		'terms' => $terms,
		'media' => array_map( 'intval', $media ),
	);
}

/** What a copy is of: a variation, a product that was split or emptied (variable-trash.php), or '' for an original. */
function varconv_copy_kind( array $copy ): string {
	if ( 'product_variation' === $copy['post']['post_type'] ) {
		return 'variation';
	}
	$meta = array_column( $copy['meta'], 1, 0 );
	if ( '' !== (string) ( $meta[ VARCONV_SPLIT_META ] ?? '' ) ) {
		return 'split';
	}
	return '' !== (string) ( $meta[ VARCONV_TAKEN_ALL_META ] ?? '' ) ? 'emptied' : '';
}

/**
 * Saves a copy of an original, replacing an older one, and reads it back.
 *
 * @throws RuntimeException When the copy is not stored exactly; the product must then be left where it is.
 */
function varconv_copy_save( int $id, int $parent_id ): void {
	global $wpdb;
	$product = varconv_copy_read( $id );
	// json_encode, not wp_json_encode(), which repairs text it can't encode: a copy that differs is no copy. Its output
	// is plain ASCII, so the table's character set can't change it.
	$data = $product ? json_encode( $product ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- as above.
	$stored = null;
	if ( $data ) {
		if ( VARCONV_COPIES_VERSION !== get_option( VARCONV_COPIES_OPTION ) ) {
			varconv_copies_install();
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->replace( varconv_copies_table(), array(
			'product_id' => $id,
			'parent_id'  => $parent_id,
			'sku'        => mb_substr( (string) get_post_meta( $id, '_sku', true ), 0, 191 ),
			'name'       => $product['post']['post_title'],
			'kind'       => varconv_copy_kind( $product ),
			'slug'       => $product['post']['post_name'],
			'saved'      => current_time( 'mysql', true ),
			'data'       => $data,
		) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$stored = $wpdb->get_var( $wpdb->prepare( 'SELECT data FROM %i WHERE product_id = %d', varconv_copies_table(), $id ) );
	}
	if ( ! $data || $stored !== $data ) {
		// Check for the table again next time: a database restored from a partial backup can have lost it.
		delete_option( VARCONV_COPIES_OPTION );
		/* translators: %d: product ID. */
		throw new RuntimeException( esc_html( sprintf( __( 'A copy of product %d could not be saved, so it was not moved to the Trash.', 'variation-converter-for-woocommerce' ), $id ) ) );
	}
}

/**
 * The copies there are of these products, without their data.
 *
 * @param int[] $ids
 * @return array<int,array{parent:int,sku:string,name:string,saved:string}> By product ID, in the order given.
 */
function varconv_copies( array $ids ): array {
	global $wpdb;
	$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
	if ( ! $ids || ! get_option( VARCONV_COPIES_OPTION ) ) {
		return array();
	}
	$found = array();
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	foreach ( $wpdb->get_results( $wpdb->prepare(
		'SELECT product_id, parent_id, sku, name, saved FROM %i WHERE product_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- placeholders only.
		array_merge( array( varconv_copies_table() ), $ids )
	) ) as $row ) {
		$found[ (int) $row->product_id ] = array( 'parent' => (int) $row->parent_id, 'sku' => (string) $row->sku, 'name' => (string) $row->name, 'saved' => (string) $row->saved );
	}
	return array_intersect_key( array_replace( array_flip( $ids ), $found ), $found );
}

/** A copy's data, as varconv_copy_read() describes it, or null when there is none. */
function varconv_copy_data( int $id ): ?array {
	global $wpdb;
	if ( ! $id || ! get_option( VARCONV_COPIES_OPTION ) ) {
		return null;
	}
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$data = json_decode( (string) $wpdb->get_var( $wpdb->prepare( 'SELECT data FROM %i WHERE product_id = %d', varconv_copies_table(), $id ) ), true );
	return is_array( $data ) && ! empty( $data['post'] ) ? $data : null;
}

function varconv_copy_delete( int $id ): void {
	global $wpdb;
	if ( get_option( VARCONV_COPIES_OPTION ) ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->delete( varconv_copies_table(), array( 'product_id' => $id ) );
	}
}

/** The original a combined product's variation was made from when that is deleted but has a copy, or 0. */
function varconv_copied_original( int $variation_id ): int {
	$id = (int) get_post_meta( $variation_id, VARCONV_TWIN_META, true );
	return $id && 'product' !== get_post_type( $id ) && varconv_copies( array( $id ) ) ? $id : 0;
}

/** The name of the original a variation was made from: the product's own, or its copy's. Empty when neither exists. */
function varconv_original_name( int $variation_id ): string {
	$id = (int) get_post_meta( $variation_id, VARCONV_TWIN_META, true );
	if ( $id && 'product' === get_post_type( $id ) ) {
		return (string) get_post_field( 'post_title', $id, 'raw' );
	}
	return (string) ( varconv_copies( array( $id ) )[ $id ]['name'] ?? '' );
}

/** Puts $new in place of $old wherever this post or comment meta key names it. */
function varconv_meta_swap( string $type, string $key, int $old, int $new ): void {
	global $wpdb;
	$table = 'post' === $type ? $wpdb->postmeta : $wpdb->commentmeta;
	// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$holders = $wpdb->get_col( $wpdb->prepare( 'SELECT %i FROM %i WHERE meta_key = %s AND meta_value = %s', $type . '_id', $table, $key, (string) $old ) );
	// phpcs:enable
	foreach ( array_unique( array_map( 'intval', $holders ) ) as $holder ) {
		update_metadata( $type, $holder, $key, (string) $new, (string) $old );
	}
}

/** The same for every record that names a product or variation by ID, when a rebuilt one got a new ID. */
function varconv_swap_id( int $old, int $new ): void {
	foreach ( array( VARCONV_TWIN_META, VARCONV_TAKEN_META, VARCONV_TAKEN_WAS_META, VARCONV_SPLIT_FROM_META ) as $key ) {
		varconv_meta_swap( 'post', $key, $old, $new );
	}
	varconv_meta_swap( 'comment', VARCONV_REVIEW_FROM_META, $old, $new );
}

/** Removes the rows varconv_copy_restore() put in, and nothing else: no hooks, as the product never was complete. */
function varconv_rows_delete( int $id ): void {
	global $wpdb;
	// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$wpdb->delete( $wpdb->term_relationships, array( 'object_id' => $id ) );
	$wpdb->delete( $wpdb->postmeta, array( 'post_id' => $id ) );
	$wpdb->delete( $wpdb->posts, array( 'ID' => $id ) );
	$wpdb->delete( $wpdb->wc_product_meta_lookup, array( 'product_id' => $id ) );
	// phpcs:enable
	clean_post_cache( $id );
}

/**
 * Rebuilds a deleted original from its copy, as it was: hidden, in its combined product, with its reviews back. The
 * caller (Undo, Make simple) then shows it again. Also rebuilds a variation that was made simple, still disabled, for
 * Undo of that (made-simple-trash.php), and a split or emptied product and its variations (variable-trash.php).
 *
 * @param int $parent_id For a variation: the variable product to put it in, when that has a new ID.
 * @return int Its ID: the old one, unless something else has that now.
 * @throws RuntimeException When it can't be rebuilt; nothing is left half made, and the copy is kept.
 */
function varconv_copy_restore( int $old_id, int $parent_id = 0 ): int {
	global $wpdb;
	$copy = varconv_copy_data( $old_id );
	/* translators: %d: product ID. */
	$failed = sprintf( __( 'Product %d could not be rebuilt from its copy.', 'variation-converter-for-woocommerce' ), $old_id );
	if ( ! $copy ) {
		throw new RuntimeException( esc_html( $failed ) );
	}
	$post = $copy['post'];
	if ( $parent_id ) {
		$post['post_parent'] = $parent_id;
	}
	$slug = (string) $post['post_name'];
	$post['post_name'] = wp_unique_post_slug( $slug, $old_id, $post['post_status'], $post['post_type'], (int) $post['post_parent'] );
	// The rows go back as they were: wp_insert_post() would clean and date them anew, and let other plugins act on a
	// product that is not complete yet. They see it when the caller saves it.
	// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.SlowDBQuery
	if ( $wpdb->get_var( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE ID = %d", $old_id ) ) ) {
		unset( $post['ID'] );
	}
	$ok = (bool) $wpdb->insert( $wpdb->posts, $post );
	$id = $ok ? (int) ( $post['ID'] ?? $wpdb->insert_id ) : 0;
	foreach ( $ok ? $copy['meta'] : array() as [ $key, $value ] ) {
		$ok = $ok && $wpdb->insert( $wpdb->postmeta, array( 'post_id' => $id, 'meta_key' => $key, 'meta_value' => $value ) );
	}
	$by_taxonomy = array();
	foreach ( $ok ? $copy['terms'] : array() as [ $term, $taxonomy, $order ] ) {
		// A category or tag deleted since stays deleted.
		if ( $wpdb->get_var( $wpdb->prepare( "SELECT term_taxonomy_id FROM {$wpdb->term_taxonomy} WHERE term_taxonomy_id = %d AND taxonomy = %s", $term, $taxonomy ) ) ) {
			$ok = $ok && $wpdb->insert( $wpdb->term_relationships, array( 'object_id' => $id, 'term_taxonomy_id' => $term, 'term_order' => $order ) );
			$by_taxonomy[ $taxonomy ][] = (int) $term;
		}
	}
	if ( ! $ok ) {
		if ( $id ) {
			varconv_rows_delete( $id );
		}
		throw new RuntimeException( esc_html( $failed ) );
	}
	foreach ( $copy['media'] as $media ) {
		// Deleting the product left its media attached to nothing; media attached elsewhere since stays there.
		if ( $wpdb->update( $wpdb->posts, array( 'post_parent' => $id ), array( 'ID' => $media, 'post_parent' => 0, 'post_type' => 'attachment' ) ) ) {
			clean_post_cache( $media );
		}
	}
	// Something may have asked for its meta while it was deleted, and "none" was cached.
	wp_cache_delete( $id, 'post_meta' );
	$parent_id = (int) get_post_meta( $id, VARCONV_PARENT_META, true );
	if ( $id !== $old_id ) {
		// The records that name it by ID, and for an original the combine's and a split's lists.
		varconv_swap_id( $old_id, $id );
		foreach ( array( VARCONV_META => $parent_id, VARCONV_SPLIT_META => (int) get_post_meta( $id, VARCONV_SPLIT_FROM_META, true ) ) as $key => $holder ) {
			$list = $holder ? json_decode( (string) get_post_meta( $holder, $key, true ), true ) : null;
			if ( is_array( $list ) ) {
				update_post_meta( $holder, $key, wp_json_encode( array_map( static fn( $v ) => (int) $v === $old_id ? $id : (int) $v, $list ) ) );
			}
		}
	}
	// phpcs:enable
	clean_post_cache( $id );
	clean_object_term_cache( $id, $post['post_type'] );
	foreach ( array_filter( $by_taxonomy, 'taxonomy_exists', ARRAY_FILTER_USE_KEY ) as $taxonomy => $terms ) {
		wp_update_term_count( $terms, $taxonomy );
	}
	// WooCommerce's lookup table, which its price, stock and SKU queries read. Before WooCommerce 10.8, adding no sales
	// is the public call that writes the product's row again.
	$store = WC_Data_Store::load( 'product' );
	if ( $store->has_callable( 'refresh_product_lookup_table' ) ) {
		$store->refresh_product_lookup_table( $id );
	} else {
		$store->update_product_sales( $id, 0, 'increase' );
	}
	wc_delete_product_transients( $id );
	if ( ! $parent_id ) {
		// Not an original: a variation, or a variable product.
		varconv_copy_delete( $old_id );
		return $id;
	}
	varconv_original_back( $id, $slug );
	/**
	 * Fires after a deleted original was rebuilt from the plugin's copy, still hidden, before Undo or Make simple shows
	 * it again: for data a site keeps about its products outside WordPress's own tables.
	 *
	 * @param int $id        The product.
	 * @param int $old_id    The ID it had; the same, unless that was taken.
	 * @param int $parent_id The combined product.
	 */
	do_action( 'varconv_original_restored', $id, $old_id, $parent_id );
	return $id;
}

/**
 * Brings back an original whose combined product was deleted by hand, which leaves nothing to undo: rebuilt from its
 * copy, or from the Trash, and shown again with the visibility it had.
 *
 * @throws RuntimeException When it is still in a combined product, or there is nothing to bring it back from.
 */
function varconv_restore_original( int $id ): int {
	$copy = varconv_copy_data( $id );
	if ( $copy && '' !== varconv_copy_kind( $copy ) ) {
		/* translators: %d: product ID. */
		throw new RuntimeException( esc_html( sprintf( __( 'Product %d is not an original of a combined product.', 'variation-converter-for-woocommerce' ), $id ) ) );
	}
	$parent_id = (int) ( varconv_copies( array( $id ) )[ $id ]['parent'] ?? get_post_meta( $id, VARCONV_PARENT_META, true ) );
	if ( $parent_id && 'product' === get_post_type( $parent_id ) ) {
		/* translators: 1: product ID, 2: variable product ID. */
		throw new RuntimeException( esc_html( sprintf( __( 'Product %1$d is in combined product %2$d. Undo that, or use Make simple on its variation.', 'variation-converter-for-woocommerce' ), $id, $parent_id ) ) );
	}
	if ( 'trash' === get_post_status( $id ) && $parent_id ) {
		varconv_untrash_original( $id );
	} elseif ( 'product' !== get_post_type( $id ) ) {
		$id = varconv_copy_restore( $id );
	}
	$simple = wc_get_product( $id );
	if ( ! $simple || ! $simple->get_meta( VARCONV_PARENT_META ) ) {
		/* translators: %d: product ID. */
		throw new RuntimeException( esc_html( sprintf( __( 'Product %d is not an original of a combined product.', 'variation-converter-for-woocommerce' ), $id ) ) );
	}
	$simple->set_catalog_visibility( $simple->get_meta( VARCONV_HIDDEN_META ) ?: 'visible' );
	$simple->delete_meta_data( VARCONV_HIDDEN_META );
	$simple->delete_meta_data( VARCONV_PARENT_META );
	$simple->save();
	varconv_reindex( array( $id ) );
	delete_transient( VARCONV_SCAN_TRANSIENT );
	return $id;
}

// An original deleted for good, from the Trash or straight away: copied first unless it was, and its reviews and old
// address kept with its variation.
add_action( 'before_delete_post', 'varconv_original_deleting' );
function varconv_original_deleting( $post_id ): void {
	$id = (int) $post_id;
	$parent_id = 'product' === get_post_type( $id ) ? (int) get_post_meta( $id, VARCONV_PARENT_META, true ) : 0;
	if ( ! $parent_id || '' === (string) get_post_meta( $parent_id, VARCONV_META, true ) || varconv_copies( array( $id ) ) ) {
		return;
	}
	try {
		varconv_copy_save( $id, $parent_id );
	} catch ( RuntimeException $e ) {
		// The merchant's delete goes ahead; History then says this combine can't be undone.
		wc_get_logger()->warning( varconv_message( $e ), array( 'source' => 'variation-converter' ) );
	}
	wp_untrash_post_comments( $id );
	varconv_hand_over( $id, $parent_id );
	varconv_review_counts( $parent_id );
}
