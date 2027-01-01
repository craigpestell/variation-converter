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

/** Which of these products WooCommerce's CSV export lists. */
function woo_exported( array $ids, array $picked = array(), array $categories = array() ): array {
	require_once WC_ABSPATH . 'includes/export/class-wc-product-csv-exporter.php';
	$exporter = new class() extends WC_Product_CSV_Exporter {
		public function rows(): array {
			return $this->row_data;
		}
	};
	$exporter->set_limit( 500 );
	$exporter->set_product_category_to_export( $categories );
	$exporter->set_product_ids_to_export( $picked );
	$exporter->prepare_data_to_export();
	$out = array_map( 'intval', array_column( $exporter->rows(), 'id' ) );
	return sorted_ids( array_values( array_intersect( $out, $ids ) ) );
}

function sorted_ids( array $ids ): array {
	sort( $ids );
	return $ids;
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
				apply_filters( 'varconv_test_row', $post->ID );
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

	// WooCommerce's own CSV export.
	check( woo_exported( $all ), array( $keys[2], $parent_id, $red, $blue ), 'WooCommerce CSV: each item once' );
	check( woo_exported( $all, array( $keys[0] ) ), array( $keys[0] ), 'WooCommerce CSV: an original picked by hand stays' );
	add_filter( 'varconv_export_skip_originals', '__return_false' );
	check( woo_exported( $all ), array( $keys[0], $keys[1], $keys[2], $parent_id, $red, $blue ), 'WooCommerce CSV without the fix: each twice' );
	remove_filter( 'varconv_export_skip_originals', '__return_false' );
	$shelf = wp_insert_term( $tag . ' shelf', 'product_cat' );
	wp_set_object_terms( $keys[0], array( $shelf['term_id'] ), 'product_cat' );
	$slug = get_term( $shelf['term_id'] )->slug;
	check( woo_exported( $all, array(), array( $slug ) ), array( $keys[0] ), 'WooCommerce CSV: one category, without the variable product' );
	wp_set_object_terms( $parent_id, array( $shelf['term_id'] ), 'product_cat' );
	check( woo_exported( $all, array(), array( $slug ) ), array( $parent_id, $red, $blue ), 'WooCommerce CSV: one category, with it' );
	wp_delete_term( $shelf['term_id'], 'product_cat' );

	// A combine from before twins were recorded: matched by SKU.
	delete_post_meta( $red, VARCONV_TWIN_META );
	check( exported( $all ), $combined, 'no twin recorded' );
	update_post_meta( $red, VARCONV_TWIN_META, $keys[0] );

	// A title that isn't just the variable product's name stays.
	$GLOBALS['post'] = get_post( $red );
	check( apply_filters( 'pmxe_post_title', 'VC Export Mug - Red' ), 'VC Export Mug - Red', 'other titles stay' );
	wp_reset_postdata();

	// As if everything were simple: no variable product, and the original's own data on the variation's row.
	$cat = wp_insert_term( $tag . ' Red things', 'product_cat' )['term_id'];
	wp_set_object_terms( $keys[0], array( $cat ), 'product_cat' );
	wp_update_post( array( 'ID' => $keys[0], 'post_content' => 'All about red', 'post_excerpt' => 'Red, briefly' ) );
	update_post_meta( $keys[0], '_vc_private', 'red only' );
	update_post_meta( $keys[0], '_sale_price', '1' );
	delete_post_meta( $red, '_sale_price' );
	add_filter( 'varconv_export_as_simple', '__return_true' );
	$simple = $combined;
	unset( $simple[ $parent_id ] );
	check( exported( $all ), $simple, 'as simple: no row for the variable product' );
	$read = array();
	add_filter( 'varconv_test_row', function ( $id ) use ( &$read, $red, $parent_id ) {
		if ( $id === $red ) {
			$read = array(
				apply_filters( 'pmxe_post_content', get_post_field( 'post_content', $parent_id, 'raw' ), $id ),
				apply_filters( 'pmxe_post_excerpt', get_post_field( 'post_excerpt', $parent_id, 'raw' ), $id ),
				apply_filters( 'pmxe_post_excerpt', 'CHANGED BY A FUNCTION', $id ),
				apply_filters( 'pmxe_post_parent', $parent_id, $id ),
				wp_list_pluck( get_the_terms( $parent_id, 'product_cat' ), 'term_id' ),
				get_post_meta( $id, '_vc_private' ),
				get_post_meta( $id, '_vc_private', true ),
				get_post_meta( $id, '_sale_price', true ),
				get_post_meta( $id, '_sku', true ),
				apply_filters( 'wp_all_export_csv_rows', array( array( 'Type' => 'variable' ) ), array( 'cc_label' => array( 'product_type' ), 'cc_name' => array( 'Type' ) ) ),
			);
		}
		return $id;
	} );
	exported( $all );
	check( $read, array( 'All about red', 'Red, briefly', 'CHANGED BY A FUNCTION', 0, array( $cat ), array( 'red only' ), 'red only', '', $tag . '-0', array( array( 'Type' => 'simple' ) ) ), 'as simple: the original\'s data' );
	// The same once the original is deleted for good, from its copy.
	$expected = $read;
	$read = array();
	$kept = varconv_copy_read( $keys[0] );
	varconv_copy_save( $keys[0], $parent_id );
	wp_delete_post( $keys[0], true );
	exported( $all );
	check( $read, $expected, 'as simple: from the copy' );
	varconv_copy_restore( $keys[0] );
	// The modified date is when WooCommerce last wrote it, which a rebuild does.
	$same = static fn( $copy ) => array_diff_key( $copy['post'], array( 'post_modified' => 1, 'post_modified_gmt' => 1 ) );
	check( $same( varconv_copy_read( $keys[0] ) ), $same( $kept ), 'and it can still be rebuilt' );
	check( get_post_meta( $red, '_vc_private', true ), '', 'nothing changes outside the rows' );
	remove_filter( 'varconv_export_as_simple', '__return_true' );
	wp_delete_term( $cat, 'product_cat' );

	// Make simple leaves a disabled variation with the same SKU: only the simple product is listed.
	[ $taken ] = varconv_take_out( $parent_id, array( $blue => 'Blue VC Export Mug' ) );
	check( array_keys( exported( array_merge( $all, array( $taken ) ) ) ), sorted_ids( array( $keys[2], $parent_id, $red, $taken ) ), 'a made simple variation is not listed again' );
	varconv_take_out_undo( $taken );

	// The original deleted for good: its name from the copy. Without one, the variable product's name and the option.
	varconv_trash_originals( $parent_id );
	wp_delete_post( $keys[0], true );
	check( exported( array( $red ) ), array( $red => 'Red VC Export Mug' ), 'original deleted, with a copy' );
	varconv_copy_delete( $keys[0] );
	check( exported( array( $red ) ), array( $red => 'VC Export Mug Red' ), 'original deleted' );
	wp_update_post( array( 'ID' => $parent_id, 'post_title' => 'Red' ) );
	check( exported( array( $red ) ), array( $red => 'Red' ), 'a name the option holds is not repeated' );
	varconv_delete( $parent_id );
	$parent_id = 0;

	// A split: the simple products, not the hidden variable product and its variations.
	$apron = new WC_Product_Variable();
	$apron->set_name( 'VC Export Apron' );
	$attribute = new WC_Product_Attribute();
	$attribute->set_name( 'Color' );
	$attribute->set_options( array( 'Red', 'Blue' ) );
	$attribute->set_variation( true );
	$apron->set_attributes( array( $attribute ) );
	$parent_id = $apron->save();
	$names[ $parent_id ] = '';
	$split = array();
	foreach ( array( 'Red', 'Blue' ) as $label ) {
		$v = new WC_Product_Variation();
		$v->set_parent_id( $parent_id );
		$v->set_attributes( array( 'color' => $label ) );
		$v->set_sku( $tag . '-A' . $label );
		$v->set_regular_price( '5' );
		$split[ $v->save() ] = 'VC Export Apron ' . $label;
	}
	WC_Product_Variable::sync( $parent_id );
	// Kept hidden, as splits were before they went to the Trash.
	add_filter( 'varconv_trash_after_split', '__return_false' );
	$made = varconv_split_product( $parent_id, $split );
	remove_filter( 'varconv_trash_after_split', '__return_false' );
	$names += array_fill_keys( $made, '' );
	check( array_keys( exported( array_merge( array( $parent_id ), array_keys( $split ), $made ) ) ), $made, 'a split product once' );
	varconv_split_undo( $parent_id );
	echo "Export integration tests passed.\n";
} finally {
	if ( $parent_id ) {
		varconv_delete( $parent_id );
	}
	foreach ( array_keys( $names ) as $id ) {
		wp_delete_post( $id, true );
	}
}
