<?php
/**
 * Sitemaps after a combine, against a real WordPress + WooCommerce with the plugin active:
 *   wp eval-file tests/integration-sitemap.php
 * Makes its own test products and deletes them at the end. Run it on a test site, not a live store.
 * Also checks Yoast SEO's and Rank Math's own sitemap classes when one of them is active.
 */
if ( ! defined( 'ABSPATH' ) || ! function_exists( 'varconv_sitemap_where' ) ) {
	fwrite( STDERR, "Run with wp eval-file on a site where WooCommerce and Variation Converter are active.\n" );
	exit( 1 );
}

function check( $actual, $expected, string $what ): void {
	if ( $actual !== $expected ) {
		throw new RuntimeException( $what . ': ' . wp_json_encode( array( 'expected' => $expected, 'actual' => $actual ) ) );
	}
}

/** Which of these products each sitemap lists, by sitemap. */
function listed( array $ids ): array {
	global $wpdb;
	$urls = array();
	foreach ( $ids as $id ) {
		$urls[ $id ] = (string) get_permalink( $id );
	}
	$pick = static fn( array $locs ) => array_keys( array_intersect( $urls, $locs ) );

	$core = new WP_Sitemaps_Posts();
	$locs = array();
	for ( $page = 1; $page <= $core->get_max_num_pages( 'product' ); $page++ ) {
		$locs = array_merge( $locs, array_column( $core->get_url_list( $page, 'product' ), 'loc' ) );
	}
	$out = array( 'wordpress' => $pick( $locs ) );

	// The shape of the other plugins' queries, so their aliases are checked without them.
	$list = implode( ',', array_map( 'intval', $ids ) );
	// phpcs:disable WordPress.DB
	$out['yoast query'] = array_map( 'intval', $wpdb->get_col( "SELECT {$wpdb->posts}.ID FROM {$wpdb->posts} WHERE {$wpdb->posts}.ID IN ({$list}) " . apply_filters( 'wpseo_posts_where', false, 'product' ) . " ORDER BY {$wpdb->posts}.ID" ) );
	$out['rank math query'] = array_map( 'intval', $wpdb->get_col( "SELECT DISTINCT p.ID FROM {$wpdb->posts} as p WHERE p.ID IN ({$list}) " . apply_filters( 'rank_math/sitemap/get_posts/where', '', 'product' ) . ' ORDER BY p.ID' ) );
	// phpcs:enable

	foreach ( array( 'WPSEO_Post_Type_Sitemap_Provider', 'RankMath\Sitemap\Providers\Post_Type' ) as $class ) {
		if ( class_exists( $class ) ) {
			$out[ $class ] = $pick( array_column( ( new $class() )->get_sitemap_links( 'product', 1000, 1 ), 'loc' ) );
		}
	}
	return $out;
}

function check_listed( array $ids, array $expected, string $what ): void {
	foreach ( listed( $ids ) as $sitemap => $found ) {
		check( $found, $expected, "$what ($sitemap)" );
	}
}

$tag = 'VCM' . wp_rand( 1000, 9999 );
$ids = array();
$parent_id = 0;
try {
	// Combines from before originals went to the Trash, and stores that turn that off, keep them hidden.
	add_filter( 'varconv_trash_after_combine', '__return_empty_array' );
	foreach ( array( 'Red', 'Blue', 'Green' ) as $i => $label ) {
		$p = new WC_Product_Simple();
		$p->set_name( 'VC Sitemap Mug ' . $label );
		$p->set_status( 'publish' );
		$p->set_sku( $tag . '-' . $i );
		$p->set_regular_price( '12' );
		$ids[ $p->save() ] = $label;
	}
	$keys = array_keys( $ids );
	check_listed( $keys, $keys, 'all listed before a combine' );

	// Green stays a product of its own.
	$parent_id = varconv_create( 'VC Sitemap Mug', 'Color', array_slice( $ids, 0, 2, true ) );
	$all = array_merge( $keys, array( $parent_id ) );
	check_listed( $all, array( $keys[2], $parent_id ), 'originals left out, the others listed' );

	add_filter( 'varconv_sitemap_skip_originals', '__return_false' );
	check( varconv_sitemap_where( 'p' ), '', 'filter turns it off' );
	remove_filter( 'varconv_sitemap_skip_originals', '__return_false' );
	add_filter( 'varconv_redirect_url', '__return_empty_string' );
	check( varconv_sitemap_where( 'p' ), '', 'off with the redirects' );
	remove_filter( 'varconv_redirect_url', '__return_empty_string' );

	wp_update_post( array( 'ID' => $parent_id, 'post_status' => 'draft' ) );
	check_listed( $keys, $keys, 'listed while the combined product is a draft' );
	wp_update_post( array( 'ID' => $parent_id, 'post_status' => 'publish' ) );
	check_listed( $keys, array( $keys[2] ), 'left out again once published' );

	varconv_undo( $parent_id );
	$parent_id = 0;
	check_listed( $keys, $keys, 'Undo lists them again' );
	echo "Sitemap integration tests passed.\n";
} finally {
	if ( $parent_id ) {
		varconv_delete( $parent_id );
	}
	foreach ( array_keys( $ids ) as $id ) {
		wp_delete_post( $id, true );
	}
}
