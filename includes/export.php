<?php
/**
 * Product exports: WooCommerce's CSV export and WP All Export.
 *
 * They query products themselves, hidden ones too, so a file that lists products with their variations had a combined
 * product's items twice, once as the hidden original and once as its variation, and by default gave every variation
 * the variable product's name. Here an original is left out while a variation stands for it, and in
 * WP All Export the variation gets its own full name. The same goes for the disabled variation Make simple leaves and the variable product a split
 * hides. Files without variations are left alone: there the original is the only row with that SKU.
 * Nothing is stored, so Undo needs no cleanup.
 *
 * Combine and Make simple now move what they replace to the Trash, which leaves it out of every export, so leaving
 * hidden ones out is for conversions made before that, for originals that stay hidden and for splits
 * (trash-originals.php, made-simple-trash.php). The names and the data of an
 * original come from the product, or from the plugin's copy (copies.php) once it is deleted for good.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * SQL conditions that list a conversion's items once: they leave out the hidden side of it while the other side is
 * there to be listed. None when turned off.
 *
 * @param string $posts  The posts table, or its alias, in the query.
 * @param string $source Which export: wp-all-export or woocommerce.
 * @param string $parent More SQL on a combined product (varconv_p) whose originals are left out.
 * @return string[]
 */
function varconv_export_once( string $posts, string $source, string $parent = '' ): array {
	/**
	 * Filters whether exports leave out the hidden side of a conversion, when its items are also listed.
	 *
	 * @param bool   $skip   True.
	 * @param string $source Which export: wp-all-export or woocommerce.
	 */
	if ( ! apply_filters( 'varconv_export_skip_originals', true, $source ) ) {
		return array();
	}
	global $wpdb;
	$live = "NOT IN ( 'trash', 'auto-draft' )";
	$not = array();
	// An original's variation has its ID as twin, or its SKU for combines made before twins were recorded.
	$not[] = "NOT EXISTS ( SELECT 1 FROM {$wpdb->postmeta} varconv_m"
		. " JOIN {$wpdb->posts} varconv_p ON varconv_p.ID = CAST( varconv_m.meta_value AS UNSIGNED ) AND varconv_p.post_type = 'product' AND varconv_p.post_status {$live}{$parent}"
		. " JOIN {$wpdb->posts} varconv_v ON varconv_v.post_parent = varconv_p.ID AND varconv_v.post_type = 'product_variation' AND varconv_v.post_status {$live}"
		. " JOIN {$wpdb->postmeta} varconv_t ON varconv_t.post_id = varconv_v.ID"
		. " LEFT JOIN {$wpdb->postmeta} varconv_s ON varconv_s.post_id = varconv_m.post_id AND varconv_s.meta_key = '_sku' AND varconv_s.meta_value <> ''"
		. " WHERE varconv_m.post_id = {$posts}.ID AND varconv_m.meta_key = '" . esc_sql( VARCONV_PARENT_META ) . "'"
		. " AND ( ( varconv_t.meta_key = '" . esc_sql( VARCONV_TWIN_META ) . "' AND CAST( varconv_t.meta_value AS UNSIGNED ) = varconv_m.post_id )"
		. " OR ( varconv_t.meta_key = '_sku' AND varconv_t.meta_value = varconv_s.meta_value ) ) )";
	// The disabled variation a simple product was made from (Make simple), and a split's variable product.
	$not[] = "{$posts}.ID NOT IN ( SELECT CAST( varconv_m.meta_value AS UNSIGNED ) FROM {$wpdb->postmeta} varconv_m"
		. " JOIN {$wpdb->posts} varconv_p ON varconv_p.ID = varconv_m.post_id AND varconv_p.post_type = 'product' AND varconv_p.post_status {$live}"
		. " WHERE varconv_m.meta_key IN ( '" . esc_sql( VARCONV_TAKEN_META ) . "', '" . esc_sql( VARCONV_SPLIT_FROM_META ) . "' ) AND varconv_m.meta_value <> '' )";
	// A split's variations.
	$not[] = "{$posts}.ID NOT IN ( SELECT CAST( varconv_t.meta_value AS UNSIGNED ) FROM {$wpdb->postmeta} varconv_m"
		. " JOIN {$wpdb->posts} varconv_p ON varconv_p.ID = varconv_m.post_id AND varconv_p.post_type = 'product' AND varconv_p.post_status {$live}"
		. " JOIN {$wpdb->postmeta} varconv_t ON varconv_t.post_id = varconv_m.post_id AND varconv_t.meta_key = '" . esc_sql( VARCONV_TWIN_META ) . "' AND varconv_t.meta_value <> ''"
		. " WHERE varconv_m.meta_key = '" . esc_sql( VARCONV_SPLIT_FROM_META ) . "' )";
	return $not;
}

/*
 * WooCommerce's own CSV export (Products > Export). Products picked by hand are exported as picked, and an export
 * without variations is left alone.
 */
add_filter( 'woocommerce_product_export_product_query_args', 'varconv_export_woo_args' );
function varconv_export_woo_args( $args ) {
	if ( is_array( $args ) && empty( $args['include'] ) && in_array( 'variation', (array) ( $args['type'] ?? array() ), true ) ) {
		$args['varconv_export_once'] = array_filter( (array) ( $args['category'] ?? array() ) ) ?: true;
	}
	return $args;
}

add_filter( 'posts_where', 'varconv_export_woo_where', 10, 2 );
function varconv_export_woo_where( $where, $query ) {
	global $wpdb;
	$once = $query instanceof WP_Query ? $query->get( 'varconv_export_once' ) : '';
	if ( ! $once ) {
		return $where;
	}
	$parent = '';
	if ( is_array( $once ) ) {
		// One category: WooCommerce adds the variations of the variable products in it, so only their originals go.
		$ids = array( 0 );
		foreach ( $once as $slug ) {
			$term = get_term_by( 'slug', (string) $slug, 'product_cat' );
			if ( $term ) {
				$ids = array_merge( $ids, array( $term->term_taxonomy_id ), wp_list_pluck( get_terms( array( 'taxonomy' => 'product_cat', 'child_of' => $term->term_id, 'hide_empty' => false ) ), 'term_taxonomy_id' ) );
			}
		}
		$parent = " AND varconv_p.ID IN ( SELECT object_id FROM {$wpdb->term_relationships} WHERE term_taxonomy_id IN ( " . implode( ',', array_map( 'intval', $ids ) ) . ' ) )';
	}
	$not = varconv_export_once( $wpdb->posts, 'woocommerce', $parent );
	return $not ? $where . ' AND ' . implode( ' AND ', $not ) : $where;
}

/*
 * A JOIN, not a condition added to WHERE: WP All Export's WHERE has an OR at its top level and can end in a GROUP BY.
 * It counts, previews and pages through a file with the same query, so those all agree.
 */
add_filter( 'posts_join', 'varconv_export_join', 20, 2 );
function varconv_export_join( $join, $query ) {
	// WP All Export adds this filter just before each of its queries and removes it right after.
	if ( ! has_filter( 'posts_join', 'wp_all_export_posts_join' ) || ! $query instanceof WP_Query
		|| array_diff( array( 'product', 'product_variation' ), (array) $query->get( 'post_type' ) ) ) {
		return $join;
	}
	// 3 is "Only export parent products", whose query still names both post types.
	if ( is_callable( array( 'XmlExportEngine', 'getProductVariationMode' ) ) && 3 === (int) XmlExportEngine::getProductVariationMode() ) {
		return $join;
	}
	global $wpdb;
	$not = varconv_export_once( 'varconv_e', 'wp-all-export' );
	if ( varconv_export_as_simple() ) {
		$not[] = "varconv_e.ID NOT IN ( SELECT varconv_v.post_parent FROM {$wpdb->posts} varconv_v WHERE varconv_v.post_type = 'product_variation' AND varconv_v.post_status NOT IN ( 'trash', 'auto-draft' ) )";
		$query->set( 'varconv_export', true ); // For varconv_export_row().
	}
	return $not ? $join . " INNER JOIN {$wpdb->posts} varconv_e ON varconv_e.ID = {$wpdb->posts}.ID AND " . implode( ' AND ', $not ) . ' ' : $join;
}

/** Whether the file being exported should read as if every variation were a simple product. */
function varconv_export_as_simple(): bool {
	/**
	 * Filters whether a WP All Export file reads as if every variation were still a simple product: no rows for the
	 * variable products, and each variation with its original's texts, categories, gallery and custom fields. Off by
	 * default, since a file made to import the products again needs the variable products' rows.
	 *
	 * @param bool $simple    False.
	 * @param int  $export_id The export's ID in WP All Export; 0 before it is first saved.
	 */
	return (bool) apply_filters( 'varconv_export_as_simple', false, class_exists( 'XmlExportEngine', false ) ? (int) XmlExportEngine::$exportID : 0 );
}

/**
 * A combined product's variation under its full name, where the file would have only the variable product's name.
 * Any other value stays: WP All Export's "default variation product title", or one a PHP function on the column made.
 */
add_filter( 'pmxe_post_title', 'varconv_export_title' );
function varconv_export_title( $title ) {
	$id = (int) get_the_ID(); // The filter isn't given the product; WP All Export runs it in the loop.
	$parent_id = $id && 'product_variation' === get_post_type( $id ) ? (int) wp_get_post_parent_id( $id ) : 0;
	if ( ! $parent_id ) {
		return $title;
	}
	$simple = (bool) varconv_export_row();
	$stored = array( get_post_field( 'post_title', $parent_id, 'raw' ) );
	if ( $simple ) {
		$stored[] = get_post_field( 'post_title', $id, 'raw' );
	} elseif ( '' === (string) get_post_meta( $parent_id, VARCONV_META, true ) ) {
		return $title;
	}
	if ( ! in_array( $title, $stored, true ) ) {
		return $title;
	}
	/**
	 * Filters whether WP All Export files give a combined product's variations their full names.
	 *
	 * @param bool $full True.
	 * @param int  $id   The variation.
	 */
	if ( ! apply_filters( 'varconv_export_full_titles', true, $id ) ) {
		return $title;
	}
	// The original's name, so the file reads as it did before the combine; when it was deleted without a copy, the
	// variable product's name and the options.
	$original = varconv_export_original( $id );
	if ( $original ) {
		return (string) get_post_field( 'post_title', $original, 'raw' );
	}
	$name = varconv_original_name( $id );
	if ( '' !== $name ) {
		return $name;
	}
	$parent = wc_get_product( $parent_id );
	$variation = wc_get_product( $id );
	if ( ! $parent instanceof WC_Product_Variable || ! $variation instanceof WC_Product_Variation ) {
		return $title;
	}
	$values = varconv_variation_values( $parent, $variation );
	$options = varconv_split_name( '', $values );
	// An option can hold the whole name already ("7 oz Shave Cream" of "Shave Cream"); don't repeat it.
	return false !== stripos( varconv_plain( $options ), varconv_plain( $stored[0] ) ) ? $options : varconv_split_name( $stored[0], $values );
}

/** The simple product a variation was combined from, while it exists, or 0. */
function varconv_export_original( int $variation_id ): int {
	$id = (int) get_post_meta( $variation_id, VARCONV_TWIN_META, true );
	if ( $id ) {
		return 'product' === get_post_type( $id ) ? $id : 0;
	}
	// Combined before twins were recorded: matched by SKU.
	static $twins = array();
	$parent_id = (int) wp_get_post_parent_id( $variation_id );
	$twins[ $parent_id ] ??= varconv_twins( $parent_id, varconv_members( $parent_id ) );
	return $twins[ $parent_id ][ $variation_id ] ?? 0;
}

/*
 * Files as if every variation were a simple product (varconv_export_as_simple). WP All Export reads a variation's
 * fields from the variation or its variable product; while one of its rows is written, these give the original's.
 * Prices, stock, SKU, sizes and main image stay the variation's own, since those are what the shop sells by.
 */

/**
 * The variation whose row is being written in such a file: its ID, its variable product's and its original's (0 when
 * that is gone), and then the original's copy, if there is one. Null for any other row, and outside these files.
 *
 * @param array|false|null $set Internal: the row to record, or null for none.
 * @return array{id:int,parent:int,original:int,copy:?array}|null
 */
function varconv_export_row( $set = false ): ?array {
	static $row = null;
	if ( false !== $set ) {
		$row = $set;
	}
	return $row;
}

add_action( 'the_post', 'varconv_export_start_row', 10, 2 );
function varconv_export_start_row( $post, $query = null ) {
	if ( $query instanceof WP_Query && $query->get( 'varconv_export' ) ) {
		varconv_export_row( null );
		if ( 'product_variation' === $post->post_type && $post->post_parent ) {
			$original = varconv_export_original( (int) $post->ID );
			varconv_export_row( array(
				'id'       => (int) $post->ID,
				'parent'   => (int) $post->post_parent,
				'original' => $original,
				'copy'     => $original ? null : varconv_copy_data( varconv_copied_original( (int) $post->ID ) ),
			) );
		}
	}
}

add_action( 'loop_end', 'varconv_export_end_rows' );
function varconv_export_end_rows( $query ) {
	if ( $query instanceof WP_Query && $query->get( 'varconv_export' ) ) {
		varconv_export_row( null );
	}
}

foreach ( array( 'post_content', 'post_excerpt', 'post_slug', 'menu_order' ) as $varconv_field ) {
	add_filter( 'pmxe_' . $varconv_field, 'varconv_export_field', 10, 2 );
}
unset( $varconv_field );
/** A post field from the original. A value a PHP function on the column changed stays. */
function varconv_export_field( $value, $id = 0 ) {
	$row = varconv_export_row();
	if ( ! $row || (int) $id !== $row['id'] ) {
		return $value;
	}
	$field = 'post_slug' === substr( current_filter(), 5 ) ? 'post_name' : substr( current_filter(), 5 );
	$plain = static fn( $text ) => varconv_plain( (string) $text );
	$stored = array( $plain( get_post_field( $field, $row['parent'], 'raw' ) ), $plain( get_post_field( $field, $row['id'], 'raw' ) ) );
	if ( ! in_array( $plain( $value ), $stored, true ) ) {
		return $value;
	}
	if ( $row['original'] ) {
		return get_post_field( $field, $row['original'], 'raw' );
	}
	if ( $row['copy'] ) {
		return $row['copy']['post'][ $field ];
	}
	// Combine copies the original's description to the variation, where it outlives the original.
	$description = 'post_content' === $field ? (string) get_post_meta( $row['id'], '_variation_description', true ) : '';
	return '' !== $description ? $description : $value;
}

add_filter( 'pmxe_post_parent', 'varconv_export_no_parent', 10, 2 );
add_filter( 'pmxe_post_parent_slug', 'varconv_export_no_parent', 10, 2 );
function varconv_export_no_parent( $value, $id = 0 ) {
	$row = varconv_export_row();
	return $row && (int) $id === $row['id'] ? 0 : $value;
}

add_filter( 'get_post_time', 'varconv_export_date', 10, 3 );
function varconv_export_date( $time, $format, $gmt ) {
	$row = varconv_export_row();
	if ( ! $row || 'U' !== $format ) {
		return $time;
	}
	if ( $row['copy'] ) {
		return strtotime( $row['copy']['post']['post_date_gmt'] . ' UTC' ) ?: $time;
	}
	return $row['original'] ? get_post_timestamp( $row['original'] ) ?: $time : $time;
}

/** The terms of the row's original, as get_the_terms() gives them: the product's, or its copy's that still exist. */
function varconv_export_original_terms( array $row, string $taxonomy ) {
	if ( $row['original'] ) {
		return get_the_terms( $row['original'], $taxonomy );
	}
	$terms = array();
	foreach ( $row['copy']['terms'] as [ $term_taxonomy_id, $of ] ) {
		$term = $of === $taxonomy ? get_term_by( 'term_taxonomy_id', (int) $term_taxonomy_id ) : null;
		if ( $term instanceof WP_Term ) {
			$terms[] = $term;
		}
	}
	return $terms ? $terms : false;
}

add_filter( 'get_the_terms', 'varconv_export_terms', 10, 3 );
function varconv_export_terms( $terms, $post_id, $taxonomy ) {
	$row = varconv_export_row();
	// The original is hidden only because it was combined, so visibility stays the variable product's.
	if ( ! $row || ! ( $row['original'] || $row['copy'] ) || 'product_visibility' === $taxonomy || ! in_array( (int) $post_id, array( $row['id'], $row['parent'] ), true ) ) {
		return $terms;
	}
	// A shipping class of the variation's own wins.
	return 'product_shipping_class' === $taxonomy && $terms && (int) $post_id === $row['id'] ? $terms : varconv_export_original_terms( $row, $taxonomy );
}

add_filter( 'pmxe_woo_attribute', 'varconv_export_attribute', 10, 3 );
function varconv_export_attribute( $value, $id = 0, $taxonomy = '' ) {
	$row = varconv_export_row();
	if ( ! $row || ! ( $row['original'] || $row['copy'] ) || '' !== (string) $value || (int) $id !== $row['id'] ) {
		return $value;
	}
	$terms = varconv_export_original_terms( $row, (string) $taxonomy );
	return is_array( $terms ) && $terms ? reset( $terms )->slug : $value;
}

/** Custom fields and the gallery the variation doesn't have, from the original. */
add_filter( 'get_post_metadata', 'varconv_export_meta', 10, 3 );
function varconv_export_meta( $check, $object_id, $key ) {
	$row = varconv_export_row();
	// Never an old price or stock: what the variation lacks of these, it doesn't have.
	$own = array( '_sku', '_global_unique_id', '_price', '_regular_price', '_sale_price', '_sale_price_dates_from', '_sale_price_dates_to', '_stock', '_stock_status', '_manage_stock', '_backorders', '_low_stock_amount', '_variation_description', 'total_sales' );
	if ( null !== $check || ! $row || ! ( $row['original'] || $row['copy'] ) || (int) $object_id !== $row['id'] || ! is_string( $key ) || '' === $key
		|| in_array( $key, $own, true ) || 0 === strpos( $key, '_varconv' ) || 0 === strpos( $key, 'attribute_' ) ) {
		return $check;
	}
	$meta = update_meta_cache( 'post', array( $row['id'] ) )[ $row['id'] ] ?? array();
	// "parent" is how a variation says it has its variable product's tax class.
	if ( isset( $meta[ $key ] ) && ! ( '_tax_class' === $key && array( 'parent' ) === $meta[ $key ] ) ) {
		return $check;
	}
	$values = $row['original']
		? get_post_meta( $row['original'], $key )
		: array_map( static fn( $m ) => maybe_unserialize( $m[1] ), array_values( array_filter( $row['copy']['meta'], static fn( $m ) => $key === $m[0] ) ) );
	return $values ? $values : $check;
}

/** WP All Export calls every variation "variable" in the Product Type column. */
add_filter( 'wp_all_export_csv_rows', 'varconv_export_type', 10, 2 );
function varconv_export_type( $articles, $options = array() ) {
	if ( varconv_export_row() && is_array( $articles ) && $articles ) {
		$last = array_key_last( $articles );
		foreach ( (array) ( $options['cc_label'] ?? array() ) as $i => $label ) {
			$name = $options['cc_name'][ $i ] ?? '';
			if ( 'product_type' === $label && 'variable' === ( $articles[ $last ][ $name ] ?? '' ) ) {
				$articles[ $last ][ $name ] = 'simple';
			}
		}
	}
	return $articles;
}
