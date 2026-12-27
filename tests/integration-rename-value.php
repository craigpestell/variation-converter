<?php
/**
 * Rename a value against a real WordPress + WooCommerce with the plugin active:
 *   wp eval-file tests/integration-rename-value.php
 * Makes its own test products and deletes them at the end. Run it on a test site, not a live store.
 */
if ( ! defined( 'ABSPATH' ) || ! function_exists( 'varconv_rename_value' ) ) {
	fwrite( STDERR, "Run with wp eval-file on a site where WooCommerce and Variation Converter are active.\n" );
	exit( 1 );
}

function check( $actual, $expected, string $what ): void {
	if ( $actual !== $expected ) {
		throw new RuntimeException( $what . ': ' . wp_json_encode( array( 'expected' => $expected, 'actual' => $actual ) ) );
	}
}

function throws( callable $fn, string $needle, string $what ): void {
	try {
		$fn();
	} catch ( RuntimeException $e ) {
		check( str_contains( html_entity_decode( $e->getMessage(), ENT_QUOTES ), $needle ), true, $what . ' (' . $e->getMessage() . ')' );
		return;
	}
	throw new RuntimeException( $what . ': no exception' );
}

/** The product's values, the variations' values and the default, as a fresh request reads them. */
function state( int $parent_id, string $key ): array {
	wp_cache_flush();
	$p = wc_get_product( $parent_id );
	return array(
		'options'    => array_values( $p->get_attributes()[ $key ]->get_options() ),
		'variations' => array_map( static fn( $id ) => wc_get_product( $id )->get_attributes()[ $key ], array_values( $p->get_children() ) ),
		'default'    => $p->get_default_attributes()[ $key ] ?? '',
	);
}

$tag = 'VCN' . wp_rand( 1000, 9999 );
$ids = array();
$parent_id = 0;
try {
	// Two attributes, so one value is on more than one variation.
	$members = array();
	foreach ( array( array( 'Sea Salt', '4oz' ), array( 'Sea Salt', '8oz' ), array( 'Cedar', '4oz' ) ) as $i => $pair ) {
		$p = new WC_Product_Simple();
		$p->set_name( 'VC Rename Candle ' . implode( ' ', $pair ) );
		$p->set_status( 'publish' );
		$p->set_sku( $tag . '-' . $i );
		$p->set_regular_price( (string) ( 18 + $i ) );
		$p->set_manage_stock( true );
		$p->set_stock_quantity( 5 + $i );
		$ids[] = $id = $p->save();
		$members[ $id ] = $pair;
	}
	$parent_id = varconv_create_grid( 'VC Rename Candle', 'Scent', 'Size', $members );
	$parent = wc_get_product( $parent_id );
	$parent->set_default_attributes( array( 'scent' => 'Sea Salt', 'size' => '8oz' ) );
	$parent->save();

	$done = varconv_rename_value( $parent_id, 'scent', 'Sea Salt', '  Salt & "Sea" \'Crème\'  ' );
	$new = 'Salt & "Sea" \'Crème\'';
	check( $done, array( 'value' => $new, 'variations' => 2 ), 'both Sea Salt variations' );
	check( state( $parent_id, 'scent' ), array( 'options' => array( $new, 'Cedar' ), 'variations' => array( $new, $new, 'Cedar' ), 'default' => $new ), 'list, variations and default' );
	check( state( $parent_id, 'size' ), array( 'options' => array( '4oz', '8oz' ), 'variations' => array( '4oz', '8oz', '4oz' ), 'default' => '8oz' ), 'the other attribute is untouched' );
	$parent = wc_get_product( $parent_id );
	$children = $parent->get_children();
	$second = wc_get_product( $children[1] );
	check( array( $second->get_sku( 'edit' ), $second->get_regular_price( 'edit' ), $second->get_stock_quantity( 'edit' ) ), array( $tag . '-1', '19', 6 ), 'SKU, price and stock stay' );
	$store = WC_Data_Store::load( 'product' );
	check( $store->find_matching_product_variation( $parent, array( 'attribute_scent' => $new, 'attribute_size' => '8oz' ) ), $children[1], 'the shop finds the variation by the new value' );
	check( str_contains( varconv_combined_url( $ids[1] ), rawurlencode( $new ) ), true, 'the original\'s old page goes to the new variant URL' );

	// Old variant URLs, through further renames and back.
	check( varconv_renamed_query( $parent_id, array( 'attribute_scent' => 'Sea Salt', 'attribute_size' => '4oz', 'utm_source' => 'x' ) ), array( 'attribute_scent' => $new ), 'old URL value' );
	check( varconv_renamed_query( $parent_id, array( 'attribute_scent' => $new ) ), array(), 'the new URL stays put' );
	varconv_rename_value( $parent_id, 'scent', $new, 'Ocean' );
	check( varconv_renamed_query( $parent_id, array( 'attribute_scent' => 'Sea Salt' ) ), array( 'attribute_scent' => 'Ocean' ), 'the first value leads to the latest' );
	varconv_rename_value( $parent_id, 'scent', 'Ocean', 'Sea Salt' );
	check( varconv_renamed_query( $parent_id, array( 'attribute_scent' => 'Sea Salt' ) ), array(), 'a value in use again is not redirected' );
	varconv_rename_value( $parent_id, 'scent', 'Sea Salt', 'sea salt' );
	check( state( $parent_id, 'scent' )['options'], array( 'sea salt', 'Cedar' ), 'a change of case' );
	varconv_rename_value( $parent_id, 'scent', 'sea salt', 'Sea Salt' );

	// Refused, with nothing changed.
	$before = state( $parent_id, 'scent' );
	throws( static fn() => varconv_rename_value( $parent_id, 'scent', 'Sea Salt', 'cedar' ), 'already a value', 'another value\'s name' );
	throws( static fn() => varconv_rename_value( $parent_id, 'scent', 'Pine', 'Oak' ), 'not one of the saved values', 'a value it does not have' );
	throws( static fn() => varconv_rename_value( $parent_id, 'color', 'Red', 'Blue' ), 'no such attribute', 'an attribute it does not have' );
	throws( static fn() => varconv_rename_value( $ids[0], 'scent', 'Sea Salt', 'Oak' ), 'no such attribute', 'a simple product' );
	$fail = static function ( $v ) use ( $children ) {
		if ( $v instanceof WC_Product_Variation && $v->get_id() === $children[1] && 'Oak' === ( $v->get_attributes( 'edit' )['scent'] ?? '' ) ) {
			throw new Exception( 'test failure' );
		}
	};
	add_action( 'woocommerce_before_product_object_save', $fail );
	throws( static fn() => varconv_rename_value( $parent_id, 'scent', 'Sea Salt', 'Oak' ), 'test failure', 'a save that fails half way' );
	remove_action( 'woocommerce_before_product_object_save', $fail );
	check( state( $parent_id, 'scent' ), $before, 'nothing changed by the refused ones' );

	// A variation made simple: disabled, its default kept for Undo. A rename reaches both.
	$parent = wc_get_product( $parent_id );
	$parent->set_default_attributes( array( 'scent' => 'Cedar', 'size' => '4oz' ) );
	$parent->save();
	varconv_rename_value( $parent_id, 'scent', 'Cedar', 'Cèdre' );
	$made = varconv_take_out( $parent_id, array( $children[2] => '' ) );
	varconv_rename_value( $parent_id, 'scent', 'Cèdre', 'Cedarwood' );
	check( varconv_made_simple_url( $parent_id, array( 'attribute_scent' => 'Cedarwood', 'attribute_size' => '4oz' ) ), (string) get_permalink( $made[0] ), 'its new variant URL goes to the simple product' );
	check( varconv_renamed_query( $parent_id, array( 'attribute_scent' => 'Cedar' ) ), array( 'attribute_scent' => 'Cedarwood' ), 'and its old one to the new' );
	varconv_take_out_undo( $made[0] );
	check( state( $parent_id, 'scent' )['default'], 'Cedarwood', 'Undo of Make simple brings the default back with its new value' );

	varconv_undo( $parent_id );
	$parent_id = 0;
	wp_cache_flush();
	check( wc_get_product( $ids[0] )->get_catalog_visibility(), 'visible', 'Undo of the combine still works' );
	echo "Rename a value integration tests passed.\n";
} finally {
	if ( $parent_id ) {
		varconv_delete( $parent_id );
	}
	foreach ( $ids as $id ) {
		wp_delete_post( $id, true );
	}
}
