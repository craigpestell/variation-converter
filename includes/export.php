<?php
/**
 * WP All Export: it queries products itself, so a file that lists products with their variations had a combined
 * product's items twice, once as the hidden original and once as its variation, and by default gave every variation
 * the variable product's name. Here an original is left out while a variation stands for it, and the variation gets
 * its own full name. Files without variations are left alone: there the original is the only row with that SKU.
 * Nothing is stored, so Undo needs no cleanup.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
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
	/**
	 * Filters whether WP All Export files leave out the hidden originals of combined products.
	 *
	 * @param bool $skip True.
	 */
	if ( ! apply_filters( 'varconv_export_skip_originals', true ) ) {
		return $join;
	}
	global $wpdb;
	// An original's variation is the one with its ID as twin, or its SKU for combines made before twins were recorded.
	return $join . " INNER JOIN {$wpdb->posts} varconv_e ON varconv_e.ID = {$wpdb->posts}.ID AND NOT EXISTS ( SELECT 1 FROM {$wpdb->postmeta} varconv_m"
		. " JOIN {$wpdb->posts} varconv_p ON varconv_p.ID = CAST( varconv_m.meta_value AS UNSIGNED ) AND varconv_p.post_type = 'product' AND varconv_p.post_status NOT IN ( 'trash', 'auto-draft' )"
		. " JOIN {$wpdb->posts} varconv_v ON varconv_v.post_parent = varconv_p.ID AND varconv_v.post_type = 'product_variation' AND varconv_v.post_status NOT IN ( 'trash', 'auto-draft' )"
		. " JOIN {$wpdb->postmeta} varconv_t ON varconv_t.post_id = varconv_v.ID"
		. " LEFT JOIN {$wpdb->postmeta} varconv_s ON varconv_s.post_id = varconv_m.post_id AND varconv_s.meta_key = '_sku' AND varconv_s.meta_value <> ''"
		. " WHERE varconv_m.post_id = varconv_e.ID AND varconv_m.meta_key = '" . esc_sql( VARCONV_PARENT_META ) . "'"
		. " AND ( ( varconv_t.meta_key = '" . esc_sql( VARCONV_TWIN_META ) . "' AND CAST( varconv_t.meta_value AS UNSIGNED ) = varconv_m.post_id )"
		. " OR ( varconv_t.meta_key = '_sku' AND varconv_t.meta_value = varconv_s.meta_value ) ) ) ";
}

/**
 * A combined product's variation under its full name, where the file would have only the variable product's name.
 * Any other value stays: WP All Export's "default variation product title", or one a PHP function on the column made.
 */
add_filter( 'pmxe_post_title', 'varconv_export_title' );
function varconv_export_title( $title ) {
	$id = (int) get_the_ID(); // The filter isn't given the product; WP All Export runs it in the loop.
	$parent_id = $id && 'product_variation' === get_post_type( $id ) ? (int) wp_get_post_parent_id( $id ) : 0;
	if ( ! $parent_id || '' === (string) get_post_meta( $parent_id, VARCONV_META, true ) || get_post_field( 'post_title', $parent_id, 'raw' ) !== $title ) {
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
	// The original's name, so the file reads as it did before the combine; without an original, name and options.
	$original = (int) get_post_meta( $id, VARCONV_TWIN_META, true );
	if ( $original && 'product' === get_post_type( $original ) ) {
		return (string) get_post_field( 'post_title', $original, 'raw' );
	}
	$parent = wc_get_product( $parent_id );
	$variation = wc_get_product( $id );
	return $parent instanceof WC_Product_Variable && $variation instanceof WC_Product_Variation
		? varconv_split_name( $title, varconv_variation_values( $parent, $variation ) )
		: $title;
}
