<?php
/**
 * WP All Export files after a combine, against a real WordPress + WooCommerce with the plugin active:
 *   wp eval-file tests/integration-export.php
 * Makes its own test products and deletes them at the end. Run it on a test site, not a live store.
 * Copies the shape of WP All Export 1.4.8's query and title code, so it runs without that plugin.
 */
if ( ! defined( 'ABSPATH' ) || ! function_exists( 'varconv_export_join' ) ) {
	fwrite( STDERR, "Run with wp eval-file on a site where WooCommerce and Variation Converter are active.\n" );
	exit( 1 );
}

function check( $actual, $expected, string $what ): void {
	if ( $actual !== $expected ) {
		throw new RuntimeException( $what . ': ' . wp_json_encode( array( 'expected' => $expected, 'actual' => $actual ) ) );
	}
}

/** WP All Export's WHERE for products with their variations: an OR at the top level. */
function export_where( $where ) {
	global $wpdb;
	return $where . " AND {$wpdb->posts}.post_type = 'product' OR ( {$wpdb->posts}.post_type = 'product_variation' AND {$wpdb->posts}.post_status <> 'trash'"
		. " AND {$wpdb->posts}.post_parent IN ( SELECT DISTINCT {$wpdb->posts}.ID FROM {$wpdb->posts} WHERE 1=1 ) )";
}

/** Which of these products a file lists, with their titles; the query is run in pages of 5, as an export is. */
function exported( array $ids, array $types = array( 'product', 'product_variation' ) ): array {
	$out = array();
	$seen = 0;
	$offset = 0;
	do {
		add_filter( 'posts_join', 'wp_all_export_posts_join', 10, 1 );
		add_filter( 'posts_where', 'export_where', 10, 1 );
		$query = new WP_Query( array( 'post_type' => $types, 'post_status' => 'any', 'orderby' => 'ID', 'order' => 'ASC', 'offset' => $offset, 'posts_per_page' => 5 ) );
		remove_filter( 'posts_where', 'export_where' );
		remove_filter( 'posts_join', 'wp_all_export_posts_join' );
		while ( $query->have_posts() ) {
			$query->the_post();
			++$seen;
			$post = get_post( get_the_ID() );
			// "Product variations use the parent product title", WP All Export's default.
			$title = $post->post_parent ? get_post_field( 'post_title', $post->post_parent, 'raw' ) : $post->post_title;
			if ( in_array( $post->ID, $ids, true ) ) {
				$out[ $post->ID ] = apply_filters( 'pmxe_post_title', $title );
			}
		}
		$offset += 5;
	} while ( $offset < $query->found_posts );
	check( $seen, $query->found_posts, 'the count matches the rows' );
	wp_reset_postdata();
	return $out;
}

function wp_all_export_posts_join( $join ) {
	return $join;
}

$tag = 'VCE' . wp_rand( 1000, 9999 );
$names = array();
$parent_id = 0;
try {
	// Combines from before originals went to the Trash, and stores that turn that off, keep them hidden.
	add_filter( 'varconv_trash_after_combine', '__return_empty_array' );
	foreach ( array( 'Red', 'Blue', 'Green' ) as $i => $label ) {
		$p = new WC_Product_Simple();
		$p->set_name( $label . ' VC Export Mug' );
		$p->set_status( 'publish' );
		$p->set_sku( $tag . '-' . $i );
		$p->set_regular_price( '12' );
		$names[ $p->save() ] = $label . ' VC Export Mug';
	}
	$keys = array_keys( $names );
	check( exported( $keys ), $names, 'all listed before a combine' );

	// Green stays a product of its own.
	$parent_id = varconv_create( 'VC Export Mug', 'Color', array( $keys[0] => 'Red', $keys[1] => 'Blue' ) );
	[ $red, $blue ] = array_map( 'intval', wc_get_product( $parent_id )->get_children() );
	$all = array_merge( $keys, array( $parent_id, $red, $blue ) );
	$combined = array( $keys[2] => 'Green VC Export Mug', $parent_id => 'VC Export Mug', $red => 'Red VC Export Mug', $blue => 'Blue VC Export Mug' );
	check( exported( $all ), $combined, 'each item once, under its full name' );
	check( array_keys( exported( $keys, array( 'product' ) ) ), $keys, 'a query for products only is left alone' );
	check( count( get_posts( array( 'post_type' => array( 'product', 'product_variation' ), 'post__in' => $all, 'numberposts' => -1, 'suppress_filters' => false ) ) ), 6, 'other queries are left alone' );

	add_filter( 'varconv_export_skip_originals', '__return_false' );
	add_filter( 'varconv_export_full_titles', '__return_false' );
	check( exported( $all ), $names + array( $parent_id => 'VC Export Mug', $red => 'VC Export Mug', $blue => 'VC Export Mug' ), 'filters turn both off' );
	remove_filter( 'varconv_export_skip_originals', '__return_false' );
	remove_filter( 'varconv_export_full_titles', '__return_false' );

	// A combine from before twins were recorded: matched by SKU, named by options.
	delete_post_meta( $red, VARCONV_TWIN_META );
	check( exported( $all ), array_replace( $combined, array( $red => 'VC Export Mug Red' ) ), 'no twin recorded' );
	update_post_meta( $red, VARCONV_TWIN_META, $keys[0] );

	// A title that isn't just the variable product's name stays.
	$GLOBALS['post'] = get_post( $red );
	check( apply_filters( 'pmxe_post_title', 'VC Export Mug - Red' ), 'VC Export Mug - Red', 'other titles stay' );
	wp_reset_postdata();

	// Without its variation, the original is the only row for that SKU.
	wp_delete_post( $blue, true );
	check( array_keys( exported( $keys ) ), array( $keys[1], $keys[2] ), 'listed when its variation is gone' );

	varconv_undo( $parent_id );
	$parent_id = 0;
	check( exported( $keys ), $names, 'Undo lists them again' );
	echo "Export integration tests passed.\n";
} finally {
	if ( $parent_id ) {
		varconv_delete( $parent_id );
	}
	foreach ( array_keys( $names ) as $id ) {
		wp_delete_post( $id, true );
	}
}
