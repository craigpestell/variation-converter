<?php
/**
 * Splitting a variable product into simple products, one per variation, and undoing it.
 *
 * Markers:
 *   _varconv_split              on the variable product: JSON list of the simple product IDs made from it
 *   _varconv_split_from         on each new simple product: the variable product it was made from
 *   _varconv_collection_hidden  on the variable product: its catalog visibility before it was hidden
 * The simple products reuse the variations' SKUs, so the variable product then goes to the Trash with copies kept for
 * Undo (variable-trash.php); when it can't, it stays hidden and each SKU exists twice.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const VARCONV_SPLIT_META = '_varconv_split';
const VARCONV_SPLIT_FROM_META = '_varconv_split_from';

/** A new simple product's name: the variable product's name and the variation's values ("Classic Tee Black"). */
function varconv_split_name( string $parent, array $values ): string {
	$values = array_filter( array_map( static fn( $v ) => trim( (string) $v ), $values ), 'strlen' );
	return trim( trim( $parent ) . ' ' . implode( ' ', $values ) );
}

/**
 * Checks a split the admin submitted: variation ID => new product name. Returns the problems, none when it can be
 * made.
 *
 * @param array<int,string> $names
 */
function varconv_split_validate( array $names ): array {
	$errors = array();
	if ( ! $names ) {
		$errors[] = __( 'Choose at least 1 variation.', 'variation-converter-for-woocommerce' );
	}
	foreach ( $names as $id => $name ) {
		if ( '' === trim( (string) $name ) ) {
			/* translators: %d: variation ID. */
			$errors[] = sprintf( __( 'Variation %d needs a product name.', 'variation-converter-for-woocommerce' ), $id );
		}
	}
	return $errors;
}

/**
 * Variable products (published, private, pending or draft) not already split, optionally matching a name or SKU: newest first, or by number of
 * variations when $orderby is "variations" ($order "asc" or "desc", the default).
 *
 * @return array{ids:int[],total:int}
 */
function varconv_variables( string $search, int $paged, int $per_page, string $orderby = '', string $order = '', string $view = '' ): array {
	$args = array(
		'post_type'      => 'product',
		'post_status'    => VARCONV_STATUSES,
		'posts_per_page' => $per_page,
		'paged'          => $paged,
		'fields'         => 'ids',
		'orderby'        => 'ID',
		'order'          => 'DESC',
		// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
		'tax_query'      => array( array( 'taxonomy' => 'product_type', 'field' => 'slug', 'terms' => 'variable' ) ),
		// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
		'meta_query'     => array( array( 'key' => VARCONV_SPLIT_META, 'compare' => 'NOT EXISTS' ) ),
	);
	// The Split tab's views: those that can be split, or those combined here (Undo in History instead).
	if ( 'ready' === $view || 'combined' === $view ) {
		$args['meta_query'][] = array( 'key' => VARCONV_META, 'compare' => 'combined' === $view ? 'EXISTS' : 'NOT EXISTS' );
	}
	if ( '' !== $search ) {
		// The product data store matches SKUs as well as titles.
		$args['post__in'] = array_merge( array( 0 ), array_map( 'intval', WC_Data_Store::load( 'product' )->search_products( $search, 'variable', false, true ) ) );
	}
	$by_count = static function ( array $clauses ) use ( $order ): array {
		global $wpdb;
		$direction = 'asc' === $order ? 'ASC' : 'DESC';
		$clauses['orderby'] = "(SELECT COUNT(*) FROM {$wpdb->posts} v WHERE v.post_parent = {$wpdb->posts}.ID AND v.post_type = 'product_variation' AND v.post_status IN ('publish', 'private')) {$direction}, {$wpdb->posts}.ID DESC";
		return $clauses;
	};
	if ( 'variations' === $orderby ) {
		add_filter( 'posts_clauses', $by_count );
	}
	$query = new WP_Query( $args );
	remove_filter( 'posts_clauses', $by_count );
	return array( 'ids' => array_map( 'intval', $query->posts ), 'total' => (int) $query->found_posts );
}

/** Variable products split here, newest first: hidden, in the Trash, or deleted with a copy kept. */
function varconv_split_list(): array {
	global $wpdb;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$ids = array_map( 'intval', $wpdb->get_col( $wpdb->prepare(
		"SELECT p.ID FROM {$wpdb->posts} p JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = %s
		WHERE p.post_type = 'product' ORDER BY p.ID DESC",
		VARCONV_SPLIT_META
	) ) );
	// And those deleted from the Trash since, which Undo rebuilds.
	$ids = array_merge( $ids, varconv_saved_variables( 'split' ) );
	rsort( $ids );
	return $ids;
}

/**
 * Everything combined, split or made simple here, newest first, optionally matching a name or SKU. A conversion made before
 * conversion times were kept is dated by its product's last change.
 *
 * @return array<int,array{id:int,kind:string,time:int}> kind: combined, split or taken (a variation made simple).
 */
function varconv_history( string $search = '' ): array {
	$rows = array();
	foreach ( array( 'combined' => varconv_created(), 'split' => varconv_split_list(), 'taken' => varconv_taken_list() ) as $kind => $ids ) {
		$copies = varconv_copies( array_filter( $ids, static fn( $id ) => ! get_post( $id ) ) );
		foreach ( $ids as $id ) {
			$copy = $copies[ $id ] ?? null;
			$hay = $copy ? $copy['name'] . ' ' . $copy['sku'] : get_post_field( 'post_title', $id, 'raw' ) . ' ' . get_post_meta( $id, '_sku', true );
			if ( '' !== $search && false === stripos( $hay, $search ) ) {
				continue;
			}
			$time = $copy ? (int) strtotime( $copy['saved'] . ' UTC' ) : (int) get_post_meta( $id, VARCONV_TIME_META, true );
			$rows[] = array(
				'id'   => $id,
				'kind' => $kind,
				'time' => $time ?: (int) get_post_modified_time( 'U', true, $id ),
			);
		}
	}
	usort( $rows, static fn( $a, $b ) => array( $b['time'], $b['id'] ) <=> array( $a['time'], $a['id'] ) );
	return $rows;
}

/**
 * History's rows for one view (All, Combined, Split or Made simple) and search: what its list shows, on every page.
 *
 * @return array<int,array{id:int,kind:string,time:int}>
 */
function varconv_history_view( string $search = '', string $view = '' ): array {
	$rows = varconv_history( $search );
	return in_array( $view, array( 'combined', 'split', 'taken' ), true ) ? array_values( array_filter( $rows, static fn( $r ) => $view === $r['kind'] ) ) : $rows;
}

/**
 * Undoes several conversions from History, newest first, each as its own Undo would. One that fails is reported and
 * the rest carry on. $stop, checked before each, ends the run early when it returns true.
 *
 * @param int[] $ids Variable products combined or split here.
 * @return array{undone:int,ran:int,errors:string[]}
 */
function varconv_undo_many( array $ids, ?callable $stop = null ): array {
	$ids = array_unique( array_map( 'intval', $ids ) );
	$kinds = array_column( varconv_history(), 'kind', 'id' );
	$out = array( 'undone' => 0, 'ran' => 0, 'errors' => array() );
	foreach ( array_diff( $ids, array_keys( $kinds ) ) as $id ) {
		/* translators: %d: product ID. */
		$out['errors'][] = sprintf( __( 'Product %d is not in History.', 'variation-converter-for-woocommerce' ), $id );
		++$out['ran'];
	}
	foreach ( array_intersect_key( $kinds, array_flip( $ids ) ) as $id => $kind ) {
		if ( $stop && $stop() ) {
			break;
		}
		++$out['ran'];
		try {
			if ( 'combined' === $kind ) {
				varconv_undo( $id );
			} elseif ( 'taken' === $kind ) {
				varconv_take_out_undo( $id );
			} else {
				varconv_split_undo( $id );
			}
			++$out['undone'];
		} catch ( RuntimeException $e ) {
			$out['errors'][] = varconv_message( $e );
		}
		varconv_lock_renew();
	}
	return $out;
}

/**
 * A variation's attribute values as shown to shoppers ("Black", "Large"); an empty value is one set to "Any".
 *
 * @return string[]
 */
function varconv_variation_values( WC_Product_Variable $parent, WC_Product_Variation $variation ): array {
	$attributes = $parent->get_attributes( 'edit' );
	$values = array();
	foreach ( $variation->get_attributes( 'edit' ) as $key => $value ) {
		$value = (string) $value;
		$attribute = $attributes[ $key ] ?? null;
		if ( '' !== $value && $attribute && $attribute->is_taxonomy() ) {
			$term = get_term_by( 'slug', $value, $attribute->get_name() );
			$value = $term && ! is_wp_error( $term ) ? $term->name : $value;
		} elseif ( '' !== $value && $attribute ) {
			// Custom attributes keep the option as written; the variation may hold its slug.
			foreach ( $attribute->get_options() as $option ) {
				if ( sanitize_title( $option ) === sanitize_title( $value ) ) {
					$value = $option;
					break;
				}
			}
		}
		$values[] = $value;
	}
	return $values;
}

/**
 * Why a variation cannot be made into a simple product, or '' when it can.
 *
 * @param string[] $values The variation's attribute values; '' is one set to "Any".
 * @param int      $taken  The simple product already made from it, if any.
 */
function varconv_split_problem( array $values, int $taken ): string {
	if ( $taken ) {
		return __( 'Already a simple product. Undo it in History to put it back.', 'variation-converter-for-woocommerce' );
	}
	if ( in_array( '', $values, true ) ) {
		return __( 'Set to "Any" for an attribute, so it is not one product; give it a value first.', 'variation-converter-for-woocommerce' );
	}
	return '';
}

/**
 * One row per variation for the review card. For a variation Combine made, member is the simple product it was made
 * from, whose name it shows; taken is the simple product already made from the variation, if any.
 *
 * @return array<int,array{id:int,name:string,sku:string,price:string,stock:string,image:int,problem:string,enabled:bool,taken:int,member:int}>
 */
function varconv_split_rows( WC_Product_Variable $parent ): array {
	$rows = array();
	$members = '' !== (string) $parent->get_meta( VARCONV_META ) ? varconv_twins( $parent->get_id(), varconv_members( $parent->get_id() ) ) : array();
	foreach ( $parent->get_children() as $child ) {
		$variation = wc_get_product( $child );
		if ( ! $variation instanceof WC_Product_Variation ) {
			continue;
		}
		$values = varconv_variation_values( $parent, $variation );
		$member = (int) ( $members[ $variation->get_id() ] ?? 0 );
		$taken = varconv_taken_simple( $variation->get_id() );
		$rows[] = array(
			'id'      => $variation->get_id(),
			'name'    => varconv_original_name( $variation->get_id() ) ?: ( $member ? (string) get_post_field( 'post_title', $member, 'raw' ) : varconv_split_name( $parent->get_name( 'edit' ), $values ) ),
			'sku'     => $variation->get_sku( 'edit' ),
			'price'   => varconv_regular_price( $variation ),
			'stock'   => $variation->get_stock_status( 'edit' ),
			'image'   => (int) ( $variation->get_image_id( 'edit' ) ?: $parent->get_image_id( 'edit' ) ),
			'problem' => varconv_split_problem( $member ? array() : $values, $taken ),
			'enabled' => 'publish' === $variation->get_status( 'edit' ),
			'taken'   => $taken,
			'member'  => $member,
		);
	}
	return $rows;
}

/**
 * The taxonomies' terms a simple product made from a variation of this variable product takes: categories, tags,
 * brands and the like, not its type, visibility or shipping class.
 *
 * @return array<string,int[]> Taxonomy => term IDs.
 */
function varconv_split_terms( int $parent_id ): array {
	$terms = array();
	$skip = array( 'product_type', 'product_visibility', 'product_shipping_class' );
	foreach ( array_diff( get_object_taxonomies( 'product' ), $skip ) as $taxonomy ) {
		$ids = wp_get_object_terms( $parent_id, $taxonomy, array( 'fields' => 'ids' ) );
		if ( $ids && ! is_wp_error( $ids ) ) {
			$terms[ $taxonomy ] = $ids;
		}
	}
	return $terms;
}

/**
 * A new, unsaved simple product made from one variation, with the variable product's status, the variation's SKU,
 * prices, stock, weight, size and image, and the variable product's descriptions, categories, tags and other
 * attributes; fields a variation leaves to its parent (weight, tax class, shipping class, image) come from the
 * variable product. Save it with WooCommerce's duplicate SKU check off, then set $terms on it.
 *
 * @param array<string,int[]> $terms From varconv_split_terms().
 */
function varconv_simple_from_variation( WC_Product_Variable $parent, WC_Product_Variation $variation, string $name, int $menu_order, array $terms ): WC_Product_Simple {
	$attributes = array_values( array_filter( $parent->get_attributes( 'edit' ), static fn( $a ) => ! $a->get_variation() ) );
	$inherit = static fn( string $field ) => '' !== (string) $variation->{"get_$field"}( 'edit' ) ? $variation->{"get_$field"}( 'edit' ) : $parent->{"get_$field"}( 'edit' );
	$simple = new WC_Product_Simple();
	$simple->set_name( $name );
	// The variable product's status, so splitting a private or draft product publishes nothing.
	$simple->set_status( $parent->get_status() );
	$simple->set_menu_order( $menu_order );
	$simple->set_sku( $variation->get_sku( 'edit' ) );
	if ( method_exists( $variation, 'get_global_unique_id' ) ) {
		$simple->set_global_unique_id( $variation->get_global_unique_id( 'edit' ) );
	}
	$simple->set_low_stock_amount( $variation->get_low_stock_amount( 'edit' ) );
	$simple->set_download_limit( $variation->get_download_limit( 'edit' ) );
	$simple->set_download_expiry( $variation->get_download_expiry( 'edit' ) );
	// The variation's public custom fields (a barcode plugin's, for example), as Combine gives them.
	foreach ( $variation->get_meta_data() as $entry ) {
		$data = $entry->get_data();
		if ( '' !== (string) $data['key'] && '_' !== $data['key'][0] ) {
			$simple->update_meta_data( $data['key'], $data['value'] );
		}
	}
	$simple->set_regular_price( varconv_regular_price( $variation ) );
	$simple->set_sale_price( $variation->get_sale_price( 'edit' ) );
	$simple->set_date_on_sale_from( $variation->get_date_on_sale_from( 'edit' ) );
	$simple->set_date_on_sale_to( $variation->get_date_on_sale_to( 'edit' ) );
	// A variation can share its parent's stock count; copying that count to every new product would multiply it.
	if ( true === $variation->get_manage_stock( 'edit' ) ) {
		$simple->set_manage_stock( true );
		$simple->set_stock_quantity( $variation->get_stock_quantity( 'edit' ) );
		$simple->set_backorders( $variation->get_backorders( 'edit' ) );
	}
	$simple->set_stock_status( $variation->get_stock_status( 'edit' ) );
	$simple->set_virtual( $variation->get_virtual( 'edit' ) );
	$simple->set_downloadable( $variation->get_downloadable( 'edit' ) );
	$simple->set_downloads( $variation->get_downloads( 'edit' ) );
	$simple->set_weight( $inherit( 'weight' ) );
	$simple->set_length( $inherit( 'length' ) );
	$simple->set_width( $inherit( 'width' ) );
	$simple->set_height( $inherit( 'height' ) );
	$simple->set_image_id( $variation->get_image_id( 'edit' ) ?: $parent->get_image_id( 'edit' ) );
	$simple->set_gallery_image_ids( $parent->get_gallery_image_ids( 'edit' ) );
	$simple->set_description( '' !== $variation->get_description( 'edit' ) ? $variation->get_description( 'edit' ) : $parent->get_description( 'edit' ) );
	$simple->set_short_description( $parent->get_short_description( 'edit' ) );
	$simple->set_purchase_note( $parent->get_purchase_note( 'edit' ) );
	$simple->set_reviews_allowed( $parent->get_reviews_allowed( 'edit' ) );
	$simple->set_tax_status( $parent->get_tax_status( 'edit' ) );
	$simple->set_tax_class( 'parent' === $variation->get_tax_class( 'edit' ) ? $parent->get_tax_class( 'edit' ) : $variation->get_tax_class( 'edit' ) );
	$simple->set_shipping_class_id( $variation->get_shipping_class_id( 'edit' ) ?: $parent->get_shipping_class_id( 'edit' ) );
	$simple->set_attributes( $attributes );
	// Set on the product, not only as terms after saving: WooCommerce would otherwise give it the default
	// category, and its cached copy of the product would keep that until the next request.
	$simple->set_category_ids( $terms['product_cat'] ?? array() );
	$simple->set_tag_ids( $terms['product_tag'] ?? array() );
	if ( $parent->get_date_created( 'edit' ) ) {
		$simple->set_date_created( $parent->get_date_created( 'edit' )->getTimestamp() );
	}
	return $simple;
}

/**
 * Makes a simple product, with the variable product's status, from each chosen variation of a variable product, with the variation's SKU,
 * prices, stock, weight, size and image. Each takes the variable product's descriptions, categories, tags and other
 * attributes; fields a variation leaves to its parent (weight, tax class, shipping class, image) come from the
 * variable product. The variable product then goes to the Trash, or is hidden when it can't (variable-trash.php).
 *
 * @param array<int,string> $names Variation ID => new product name.
 * @return int[] The new products' IDs.
 * @throws RuntimeException When the split cannot be made; nothing is left half made.
 */
function varconv_split_product( int $parent_id, array $names ): array {
	$parent = wc_get_product( $parent_id );
	if ( ! $parent instanceof WC_Product_Variable || ! varconv_status_ok( $parent->get_status() ) ) {
		/* translators: %d: product ID. */
		throw new RuntimeException( esc_html( sprintf( __( 'Product %d is not a variable product that can be split.', 'variation-converter-for-woocommerce' ), $parent_id ) ) );
	}
	if ( '' !== (string) $parent->get_meta( VARCONV_META ) ) {
		/* translators: %d: product ID. */
		throw new RuntimeException( esc_html( sprintf( __( 'Product %d was combined by Variation Converter; Undo it instead.', 'variation-converter-for-woocommerce' ), $parent_id ) ) );
	}
	if ( '' !== (string) $parent->get_meta( VARCONV_SPLIT_META ) ) {
		/* translators: %d: product ID. */
		throw new RuntimeException( esc_html( sprintf( __( 'Product %d is already split.', 'variation-converter-for-woocommerce' ), $parent_id ) ) );
	}
	$names = array_map( static fn( $n ) => trim( (string) $n ), $names );
	$errors = varconv_split_validate( $names );
	$children = array_map( 'intval', $parent->get_children() );
	$sources = array();
	foreach ( $names as $id => $name ) {
		$variation = wc_get_product( (int) $id );
		if ( varconv_taken_simple( (int) $id ) ) {
			/* translators: %d: variation ID. */
			$errors[] = sprintf( __( 'Variation %d is already a simple product; Undo that in History first.', 'variation-converter-for-woocommerce' ), $id );
		} elseif ( ! $variation instanceof WC_Product_Variation || ! in_array( (int) $id, $children, true ) ) {
			/* translators: 1: product ID, 2: variable product ID. */
			$errors[] = sprintf( __( 'Product %1$d is not a variation of product %2$d.', 'variation-converter-for-woocommerce' ), $id, $parent_id );
		} elseif ( in_array( '', varconv_variation_values( $parent, $variation ), true ) ) {
			/* translators: %d: variation ID. */
			$errors[] = sprintf( __( 'Variation %d is set to "Any" for an attribute; give it a value first.', 'variation-converter-for-woocommerce' ), $id );
		} else {
			$sources[] = array( $variation, $name );
		}
	}
	if ( $errors ) {
		throw new RuntimeException( esc_html( implode( ' ', array_unique( $errors ) ) ) );
	}

	$terms = varconv_split_terms( $parent_id );
	$created = array();
	// The simple products reuse the variations' SKUs and GTINs, which WooCommerce otherwise refuses as duplicates.
	add_filter( 'wc_product_has_unique_sku', '__return_false', 99 );
	add_filter( 'wc_product_has_global_unique_id', '__return_false', 99 );
	try {
		foreach ( $sources as $i => [ $variation, $name ] ) {
			$simple = varconv_simple_from_variation( $parent, $variation, $name, $parent->get_menu_order( 'edit' ) + $i, $terms );
			$simple->update_meta_data( VARCONV_SPLIT_FROM_META, (string) $parent_id );
			$simple->update_meta_data( VARCONV_TWIN_META, (string) $variation->get_id() );
			$id = $simple->save();
			if ( ! $id ) {
				/* translators: %d: variation ID. */
				throw new RuntimeException( esc_html( sprintf( __( 'WooCommerce did not save the simple product for variation %d.', 'variation-converter-for-woocommerce' ), $variation->get_id() ) ) );
			}
			$created[] = $id;
			foreach ( $terms as $taxonomy => $ids ) {
				wp_set_object_terms( $id, $ids, $taxonomy );
			}
		}
	} catch ( Throwable $e ) {
		remove_filter( 'wc_product_has_unique_sku', '__return_false', 99 );
		remove_filter( 'wc_product_has_global_unique_id', '__return_false', 99 );
		foreach ( $created as $id ) {
			wp_delete_post( $id, true );
		}
		/* translators: %s: the reason. */
		throw new RuntimeException( esc_html( sprintf( __( 'Not split: %s', 'variation-converter-for-woocommerce' ), $e->getMessage() ) ), 0, $e ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- $e is the previous exception, not output.
	}
	remove_filter( 'wc_product_has_unique_sku', '__return_false', 99 );
	remove_filter( 'wc_product_has_global_unique_id', '__return_false', 99 );

	$parent->update_meta_data( VARCONV_HIDDEN_META, $parent->get_catalog_visibility( 'edit' ) );
	$parent->update_meta_data( VARCONV_SPLIT_META, wp_json_encode( $created ) );
	$parent->update_meta_data( VARCONV_TIME_META, time() );
	$parent->set_catalog_visibility( 'hidden' );
	$parent->save();
	varconv_trash_after_split( $parent_id );
	varconv_reindex( array_merge( $created, array( $parent_id ) ) );
	wc_delete_product_transients( $parent_id );
	delete_transient( VARCONV_SCAN_TRANSIENT );
	return $created;
}

/**
 * The variable products that now hold products this split made, by ID => name: Combine or Add to a combined product
 * took them, and a variation there still stands for them (also after Make simple, or once deleted from the Trash).
 * While there are any, the split cannot be undone: Undo would delete those products and sell their SKUs twice.
 *
 * @return array<int,string>
 */
function varconv_split_taken_by( int $parent_id ): array {
	$ids = array_values( array_filter( array_map( 'intval', (array) json_decode( varconv_kept_meta( $parent_id, VARCONV_SPLIT_META ), true ) ) ) );
	if ( ! $ids ) {
		return array();
	}
	global $wpdb;
	$holders = array();
	foreach ( $ids as $id ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$holders = array_merge( $holders, array_map( 'intval', $wpdb->get_col( $wpdb->prepare(
			"SELECT v.post_parent FROM {$wpdb->posts} v JOIN {$wpdb->postmeta} m ON m.post_id = v.ID AND m.meta_key = %s AND m.meta_value = %s
			WHERE v.post_type = 'product_variation' AND v.post_parent <> %d",
			VARCONV_TWIN_META,
			(string) $id,
			$parent_id
		) ) ) );
	}
	foreach ( $ids as $id ) {
		$holders[] = (int) get_post_meta( $id, VARCONV_PARENT_META, true );
	}
	$out = array();
	foreach ( array_unique( array_filter( $holders ) ) as $holder ) {
		if ( 'product' === get_post_type( $holder ) ) {
			$out[ $holder ] = (string) get_post_field( 'post_title', $holder, 'raw' );
		}
	}
	return $out;
}

/** Why this split cannot be undone now, or '' when it can. */
function varconv_split_undo_problem( int $parent_id ): string {
	$by = varconv_split_taken_by( $parent_id );
	if ( ! $by ) {
		return '';
	}
	return sprintf(
		/* translators: 1: product ID, 2: names of the variable products. */
		_n( 'Product %1$d can\'t be undone yet: some of its simple products are now in %2$s. Undo that in History first.', 'Product %1$d can\'t be undone yet: some of its simple products are now in %2$s. Undo those in History first.', count( $by ), 'variation-converter-for-woocommerce' ),
		$parent_id,
		implode( ', ', $by )
	);
}

/**
 * Undo a split: deletes the simple products made from the variable product and gives it its catalog visibility back.
 * Refused while any of them is in another variable product (varconv_split_taken_by()).
 *
 * @return int Simple products deleted.
 */
function varconv_split_undo( int $parent_id ): int {
	if ( '' === varconv_kept_meta( $parent_id, VARCONV_SPLIT_META ) ) {
		/* translators: %d: product ID. */
		throw new RuntimeException( esc_html( sprintf( __( 'Product %d was not split by Variation Converter.', 'variation-converter-for-woocommerce' ), $parent_id ) ) );
	}
	$problem = varconv_split_undo_problem( $parent_id );
	if ( '' !== $problem ) {
		throw new RuntimeException( esc_html( $problem ) );
	}
	// Back first, with its variations and reviews; if that fails nothing is deleted.
	$parent_id = varconv_variable_back( $parent_id );
	global $wpdb;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$ids = array_map( 'intval', $wpdb->get_col( $wpdb->prepare(
		"SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value = %s",
		VARCONV_SPLIT_FROM_META,
		(string) $parent_id
	) ) );
	// The simple products sold while the variable product was hidden; give its variations their current prices and stock.
	foreach ( varconv_twins( $parent_id, $ids ) as $variation_id => $simple_id ) {
		$variation = wc_get_product( $variation_id );
		$simple = wc_get_product( $simple_id );
		if ( $variation && $simple ) {
			varconv_copy_current( $simple, $variation );
			$variation->save();
		}
	}
	WC_Product_Variable::sync( $parent_id );
	foreach ( $ids as $id ) {
		wp_delete_post( $id, true );
		wc_delete_product_transients( $id );
	}
	$parent = wc_get_product( $parent_id );
	$parent->set_catalog_visibility( $parent->get_meta( VARCONV_HIDDEN_META ) ?: 'visible' );
	$parent->delete_meta_data( VARCONV_HIDDEN_META );
	$parent->delete_meta_data( VARCONV_SPLIT_META );
	$parent->delete_meta_data( VARCONV_TIME_META );
	$parent->save();
	varconv_reindex( array( $parent_id ) );
	wc_delete_product_transients( $parent_id );
	delete_transient( VARCONV_SCAN_TRANSIENT );
	return count( $ids );
}
