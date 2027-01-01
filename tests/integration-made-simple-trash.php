<?php
/**
 * What Make simple leaves behind: the variation goes to the Trash with a copy kept, and everything that used the
 * disabled variation (Undo, old links, past orders, exports) still works, also once the Trash is emptied:
 *   wp eval-file tests/integration-made-simple-trash.php
 * Makes its own test products and deletes them at the end. Run it on a test site, not a live store.
 */
if ( ! defined( 'ABSPATH' ) || ! function_exists( 'varconv_trash_made_simple' ) ) {
	fwrite( STDERR, "Run with wp eval-file on a site where WooCommerce and Variation Converter are active.\n" );
	exit( 1 );
}

function check( $actual, $expected, string $what ): void {
	if ( $actual !== $expected ) {
		throw new RuntimeException( $what . ': ' . wp_json_encode( array( 'expected' => $expected, 'actual' => $actual ) ) );
	}
}

$cleanup = array();
$orders = array();
$tag = 'vcmst' . wp_rand( 1000, 9999 );
$cat = (int) wp_insert_term( 'VC MST ' . $tag, 'product_cat' )['term_id'];

/** A variable product with sizes S, M and L. @return array{0:int,1:array<string,int>} */
function vcmst_shirt( string $sku, int $cat, array &$cleanup ): array {
	$size = new WC_Product_Attribute();
	$size->set_name( 'Size' );
	$size->set_options( array( 'S', 'M', 'L' ) );
	$size->set_variation( true );
	$parent = new WC_Product_Variable();
	$parent->set_name( 'VC MST ' . $sku );
	$parent->set_status( 'publish' );
	$parent->set_attributes( array( $size ) );
	$parent->set_default_attributes( array( 'size' => 'M' ) );
	$parent->set_category_ids( array( $cat ) );
	$id = $cleanup[] = $parent->save();
	$variations = array();
	foreach ( array( 'S', 'M', 'L' ) as $i => $label ) {
		$v = new WC_Product_Variation();
		$v->set_parent_id( $id );
		$v->set_attributes( array( 'size' => $label ) );
		$v->set_sku( strtoupper( $sku ) . '-' . $label );
		$v->set_regular_price( (string) ( 20 + $i ) );
		$v->set_manage_stock( true );
		$v->set_stock_quantity( 5 );
		$v->update_meta_data( 'vc_note', 'caf\\é "' . $label . '"' );
		$v->set_status( 'publish' );
		$variations[ $label ] = $cleanup[] = $v->save();
	}
	WC_Product_Variable::sync( $id );
	return array( $id, $variations );
}

/** SKUs in WooCommerce's own CSV export of one category. @return string[] */
function vcmst_exported( int $cat ): array {
	require_once WC_ABSPATH . 'includes/export/class-wc-product-csv-exporter.php';
	$exporter = new class() extends WC_Product_CSV_Exporter {
		public function rows(): array {
			$this->prepare_data_to_export();
			return $this->row_data;
		}
	};
	$exporter->set_product_category_to_export( array( get_term( $cat )->slug ) );
	return array_values( array_filter( array_column( $exporter->rows(), 'sku' ) ) );
}

try {
	[ $parent_id, $v ] = vcmst_shirt( $tag . 'a', $cat, $cleanup );
	$m = $v['M'];
	$order = wc_create_order();
	$orders[] = $order;
	$order->add_product( wc_get_product( $m ), 1 );
	$order->calculate_totals();
	$order->save();

	// Make simple: in the Trash, copied, and out of the variable product.
	$simple_id = $cleanup[] = varconv_take_out( $parent_id, array( $m => '' ) )[0];
	$sku = wc_get_product( $simple_id )->get_sku();
	check( get_post_status( $m ), 'trash', 'the variation is in the Trash' );
	check( varconv_trashed_made_simple( $parent_id ), array( $m ), 'with a copy' );
	check( array_map( 'intval', wc_get_product( $parent_id )->get_children() ), array( $v['S'], $v['L'] ), 'out of the variable product' );
	check( array_count_values( vcmst_exported( $cat ) )[ $sku ] ?? 0, 1, 'a one-category export lists its SKU once' );
	check( wc_get_product_id_by_sku( $sku ), $simple_id, 'the SKU finds the simple product' );

	foreach ( array( 'in the Trash', 'deleted' ) as $state ) {
		if ( 'deleted' === $state ) {
			wp_delete_post( $m, true );
			wp_cache_flush();
			check( get_post( $m ), null, 'the variation is deleted' );
		}
		check( varconv_made_simple_url( $parent_id, array( 'attribute_size' => 'm' ) ), (string) get_permalink( $simple_id ), "old variant URL redirects ($state)" );
		$items = wc_get_order( $order->get_id() )->get_items();
		$item = reset( $items );
		check( $item->get_product()->get_id(), $simple_id, "a past order's product is the simple product ($state)" );
		$_GET['order_again'] = '1';
		check( array( $item->get_product_id(), $item->get_variation_id() ), array( $simple_id, 0 ), "Order again adds the simple product ($state)" );
		unset( $_GET['order_again'] );
		check( varconv_add_to_cart_id( $m ), $simple_id, "an old add-to-cart link adds it ($state)" );
		check( str_contains( varconv_history_products_html( $simple_id, 'taken', array() ), 'Undo puts it back' ), true, "History says so ($state)" );
		try {
			varconv_take_out( $parent_id, array( $m => '' ) );
			check( false, true, "twice refused ($state)" );
		} catch ( RuntimeException $e ) {
			check( str_contains( $e->getMessage(), 'already a simple product' ), true, "twice refused ($state)" );
		}
	}

	// A value renamed while the variation is gone; then Undo from the copy.
	varconv_rename_value( $parent_id, 'size', 'L', 'Large' );
	$simple = wc_get_product( $simple_id );
	$simple->set_regular_price( '33' );
	$simple->set_stock_quantity( 2 );
	$simple->save();
	check( varconv_take_out_undo( $simple_id ), $m, 'Undo rebuilds the variation with its old ID' );
	$back = wc_get_product( $m );
	check( array( $back->get_status(), $back->get_sku(), $back->get_regular_price(), (int) $back->get_stock_quantity() ), array( 'publish', $sku, '33', 2 ), 'for sale with the current numbers' );
	check( $back->get_attributes(), array( 'size' => 'M' ), 'its option' );
	check( $back->get_meta( 'vc_note' ), 'caf\\é "M"', 'its other data' );
	check( varconv_trashed_made_simple( $parent_id ), array(), 'copy dropped' );
	check( varconv_copies( array( $m ) ), array(), 'from the table' );
	check( wc_get_product( $parent_id )->get_default_attributes(), array( 'size' => 'M' ), 'default back' );
	check( count( wc_get_product( $parent_id )->get_visible_children() ), 3, 'three for sale' );
	check( (float) $GLOBALS['wpdb']->get_var( $GLOBALS['wpdb']->prepare( "SELECT min_price FROM {$GLOBALS['wpdb']->wc_product_meta_lookup} WHERE product_id = %d", $m ) ), 33.0, 'lookup row back' );
	$items = wc_get_order( $order->get_id() )->get_items();
	check( reset( $items )->get_product()->get_id(), $m, 'the past order has its variation again' );

	// Renamed itself while gone: comes back under the new value.
	$simple_id = $cleanup[] = varconv_take_out( $parent_id, array( $v['L'] => '' ) )[0];
	wp_delete_post( $v['L'], true );
	varconv_rename_value( $parent_id, 'size', 'Large', 'XL' );
	varconv_rename_value( $parent_id, 'size', 'XL', 'xl' );
	check( varconv_made_simple_url( $parent_id, array( 'attribute_size' => 'XL' ) ), (string) get_permalink( $simple_id ), 'redirect knows the new value' );
	varconv_take_out_undo( $simple_id );
	check( wc_get_product( $v['L'] )->get_attributes(), array( 'size' => 'xl' ), 'back with the new value' );

	// The ID was taken meanwhile.
	$simple_id = $cleanup[] = varconv_take_out( $parent_id, array( $m => '' ) )[0];
	wp_delete_post( $m, true );
	$cleanup[] = wp_insert_post( array( 'import_id' => $m, 'post_title' => 'In the way ' . $tag, 'post_status' => 'draft' ) );
	check( get_post_type( $m ), 'post', 'something else has the ID' );
	$new = $cleanup[] = varconv_take_out_undo( $simple_id );
	check( $new !== $m && 'publish' === get_post_status( $new ), true, 'rebuilt under a new ID' );
	check( wc_get_product( $new )->get_sku(), $sku, 'same SKU' );

	// The variable product in the Trash and back: what was made simple stays away.
	$simple_id = $cleanup[] = varconv_take_out( $parent_id, array( $v['S'] => '' ) )[0];
	wp_trash_post( $parent_id );
	wp_untrash_post( $parent_id );
	check( get_post_status( $v['S'] ), 'trash', 'stays in the Trash when its variable product is restored' );
	check( count( wc_get_product( $parent_id )->get_visible_children() ), 2, 'the others are back' );

	// The simple product deleted for good: the variation is back, disabled.
	wp_delete_post( $v['S'], true );
	wp_delete_post( $simple_id, true );
	check( get_post_status( $v['S'] ), 'private', 'deleting the simple product brings the variation back disabled' );

	// All made simple in two goes, then the variable product's Trash emptied.
	$first = $cleanup[] = varconv_take_out( $parent_id, array( $new => '' ) )[0];
	wp_delete_post( $new, true );
	$slug = get_post_field( 'post_name', $parent_id );
	$last = $cleanup[] = varconv_take_out( $parent_id, array( $v['L'] => '' ) )[0];
	check( get_post_status( $parent_id ), 'trash', 'nothing left for sale' );
	check( varconv_removed_url( $slug, array( 'attribute_size' => 'M' ) ), (string) get_permalink( $first ), 'its old URL still finds the first one' );
	wp_delete_post( $parent_id, true );
	check( count( varconv_copies( array( $parent_id, $new, $v['L'] ) ) ), 3, 'copies of it all are kept' );
	check( varconv_take_out_undo( $last ), $v['L'], 'so Undo still works' );
	wp_delete_post( $parent_id, true );
	check( varconv_copies( array( $parent_id, $new, $v['L'] ) ), array(), 'copies go with a variable product that was for sale' );
	check( array( get_post_meta( $first, VARCONV_TAKEN_META, true ), get_post_status( $first ) ), array( '', 'publish' ), 'the simple product stays as an ordinary one' );

	// From before: still disabled in the variable product. Deleting it by hand copies it first.
	[ $parent_id, $v ] = vcmst_shirt( $tag . 'b', $cat, $cleanup );
	add_filter( 'varconv_trash_made_simple', '__return_empty_array' );
	$simple_id = $cleanup[] = varconv_take_out( $parent_id, array( $v['M'] => '' ) )[0];
	remove_filter( 'varconv_trash_made_simple', '__return_empty_array' );
	check( get_post_status( $v['M'] ), 'private', 'disabled, as before' );
	wp_delete_post( $v['M'], true );
	check( varconv_take_out_undo( $simple_id ), $v['M'], 'Undo still works' );

	// Made simple, then combined with another product: the first variation's old URL leads to its new one.
	$simple_id = $cleanup[] = varconv_take_out( $parent_id, array( $v['M'] => '' ) )[0];
	$other = new WC_Product_Simple();
	$other->set_name( 'VC MST other' );
	$other->set_regular_price( '5' );
	$other->set_status( 'publish' );
	$other_id = $cleanup[] = $other->save();
	$combined = $cleanup[] = varconv_create( 'VC MST both ' . $tag, 'Kind', array( $simple_id => 'One', $other_id => 'Two' ) );
	wp_delete_post( $v['M'], true );
	wp_cache_flush();
	check( str_contains( varconv_made_simple_url( $parent_id, array( 'attribute_size' => 'M' ) ), 'attribute_kind=One' ), true, 'old variant URL goes to the new variation' );
	check( (int) wp_get_post_parent_id( varconv_sold_as( $v['M'] ) ), $combined, 'sold as the new variation' );

	echo "Made simple trash integration tests passed.\n";
} finally {
	unset( $_GET['order_again'] );
	foreach ( $orders as $o ) {
		$o->delete( true );
	}
	foreach ( array_reverse( $cleanup ) as $id ) {
		if ( get_post( $id ) ) {
			wp_delete_post( $id, true );
		}
	}
	wp_delete_term( $cat, 'product_cat' );
}
