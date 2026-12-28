<?php
/**
 * XML sitemaps leave out the hidden originals of combined products: their pages only redirect to a variation
 * (redirect.php), and search engines report redirecting addresses in a sitemap as a problem. An original is left out
 * only while its combined product is published, which is when it redirects, so Undo, or unpublishing the combined
 * product, lists it again with nothing to restore. Covers WordPress's own sitemap, Yoast SEO and Rank Math, in the
 * queries that list products and the ones that count them for the number of sitemap pages.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The WHERE clause that leaves out originals whose combined product is published; empty when turned off. A clause
 * rather than a list of IDs, since a large store can have thousands of originals.
 *
 * @param string $products The posts table, or its alias, in the query the clause is added to.
 */
function varconv_sitemap_where( string $products ): string {
	global $wpdb;
	/**
	 * Filters whether sitemaps leave out the hidden originals of combined products. Return false when
	 * varconv_redirect_url keeps the old pages showing.
	 *
	 * @param bool $skip True, unless varconv_redirect_url is turned off with __return_empty_string.
	 */
	if ( ! apply_filters( 'varconv_sitemap_skip_originals', false === has_filter( 'varconv_redirect_url', '__return_empty_string' ) ) ) {
		return '';
	}
	return " AND NOT EXISTS ( SELECT 1 FROM {$wpdb->postmeta} varconv_m JOIN {$wpdb->posts} varconv_p ON varconv_p.ID = CAST( varconv_m.meta_value AS UNSIGNED )"
		. " WHERE varconv_m.post_id = {$products}.ID AND varconv_m.meta_key = '" . esc_sql( VARCONV_PARENT_META ) . "'"
		. " AND varconv_p.post_type = 'product' AND varconv_p.post_status = 'publish' )";
}

// WordPress's own sitemap: marks its product queries, then adds the clause to the marked ones.
add_filter( 'wp_sitemaps_posts_query_args', 'varconv_sitemap_query_args', 10, 2 );
function varconv_sitemap_query_args( $args, $post_type ) {
	if ( 'product' === $post_type && is_array( $args ) ) {
		$args['varconv_sitemap'] = true;
	}
	return $args;
}

add_filter( 'posts_where', 'varconv_sitemap_posts_where', 10, 2 );
function varconv_sitemap_posts_where( $where, $query ) {
	global $wpdb;
	return $query instanceof WP_Query && $query->get( 'varconv_sitemap' ) ? $where . varconv_sitemap_where( $wpdb->posts ) : $where;
}

// Yoast SEO, whose queries name the posts table in full.
add_filter( 'wpseo_posts_where', 'varconv_sitemap_yoast_where', 10, 2 );
add_filter( 'wpseo_typecount_where', 'varconv_sitemap_yoast_where', 10, 2 );
function varconv_sitemap_yoast_where( $where, $post_type ) {
	global $wpdb;
	return 'product' === $post_type ? $where . varconv_sitemap_where( $wpdb->posts ) : $where;
}

// Rank Math, whose queries call the posts table p.
add_filter( 'rank_math/sitemap/get_posts/where', 'varconv_sitemap_rank_math_where', 10, 2 );
add_filter( 'rank_math/sitemap/post_count/where', 'varconv_sitemap_rank_math_where', 10, 2 );
function varconv_sitemap_rank_math_where( $where, $post_types ) {
	return array( 'product' ) === (array) $post_types ? $where . varconv_sitemap_where( 'p' ) : $where;
}
