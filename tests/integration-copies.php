<?php
/**
 * The plugin's copies of originals, against a real WordPress + WooCommerce with the plugin active:
 *   wp eval-file tests/integration-copies.php
 * Combine moves originals to the Trash with a copy of each; Undo and Make simple rebuild them once they are deleted
 * for good; the rest of the store (orders, SKU lookups, grouped products) treats the variation as the product.
 * Makes its own test products and deletes them at the end. Run it on a test site, not a live store.
 */
if ( ! defined( 'ABSPATH' ) || ! function_exists( 'varconv_copy_save' ) ) {
	fwrite( STDERR, "Run with wp eval-file on a site where WooCommerce and Variation Converter are active.\n" );
	exit( 1 );
}

function check( $actual, $expected, string $what ): void {
	if ( $actual !== $expected ) {
		throw new RuntimeException( $what . ': ' . wp_json_encode( array( 'expected' => $expected, 'actual' => $actual ) ) );
	}
}

/** A product's stored rows, without what saving it again changes anyway. */
function stored( int $id ): array {
	$row = varconv_copy_read( $id );
	unset( $row['post']['post_modified'], $row['post']['post_modified_gmt'] );
	$skip = array( '_edit_lock', '_wc_review_count', '_wc_average_rating', '_wc_rating_count' );
	$row['meta'] = array_values( array_filter( $row['meta'], static fn( $m ) => ! in_array( $m[0], $skip, true ) ) );
	// SQLite (the harness) writes a count WooCommerce added to as 0.0.
	$row['meta'] = array_map( static fn( $m ) => 'total_sales' === $m[0] ? array( $m[0], (string) (float) $m[1] ) : $m, $row['meta'] );
	sort( $row['meta'] );
	sort( $row['terms'] );
	return $row;
}

global $wpdb;
$tag = 'VCC' . wp_rand( 1000, 9999 );
$cleanup = array();
$parents = array();
$term = wp_insert_term( $tag . ' Mugs', 'product_cat' )['term_id'];
$tag_term = wp_insert_term( $tag . ' gift', 'product_tag' )['term_id'];
try {
	$make = static function ( string $name, array $labels ) use ( $tag, $term, $tag_term, &$cleanup ): array {
		$ids = array();
		foreach ( $labels as $i => $label ) {
			$p = new WC_Product_Simple();
			$p->set_name( "$name $label" );
			$p->set_status( 'publish' );
			$p->set_sku( $tag . '-' . sanitize_title( $name ) . '-' . $i );
			$p->set_regular_price( '18' );
			$p->set_manage_stock( true );
			$p->set_stock_quantity( 10 );
			$p->set_description( "All about $label <b>\\ “é” 😀</b>" );
			$p->set_short_description( "Short $label" );
			$p->set_category_ids( array( $term ) );
			$p->set_tag_ids( array( $tag_term ) );
			$id = $p->save();
			// What other plugins keep: private, repeated, and serialized with a backslash and a private property's null byte.
			add_post_meta( $id, '_erp_ref', 'A1' );
			add_post_meta( $id, '_erp_ref', 'B2' );
			$object = new ArrayObject( array( 'path' => 'C:\\x', 'n' => 1.5 ) );
			add_post_meta( $id, '_plugin_blob', wp_slash( array( 'o' => $object, 's' => "a\0b" ) ) );
			$ids[ $id ] = $label;
			$cleanup[] = $id;
		}
		return $ids;
	};
	$count = static fn() => (int) get_term( $term )->count;

	// 1. Combine: originals in the Trash, each with a copy, and the SKU found once, on the variation.
	$ids = $make( 'VC Copy Mug', array( 'Red', 'Blue', 'Green' ) );
	[ $red, $blue, $green ] = array_keys( $ids );
	$before = array_map( 'stored', array_combine( array_keys( $ids ), array_keys( $ids ) ) );
	$media = $cleanup[] = wp_insert_attachment( array( 'post_title' => 'Photo', 'post_mime_type' => 'image/png', 'post_status' => 'inherit' ), false, $red );
	$review = (int) wp_insert_comment( array( 'comment_post_ID' => $red, 'comment_author' => 'T', 'comment_content' => 'Nice', 'comment_type' => 'review', 'comment_approved' => 1 ) );
	update_comment_meta( $review, 'rating', 4 );
	$order = wc_create_order();
	$order->add_product( wc_get_product( $red ), 2 );
	$order->save();
	$line = static fn() => array_values( wc_get_order( $order->get_id() )->get_items() )[0]->get_product();
	$url = wp_parse_url( get_permalink( $red ), PHP_URL_PATH );

	$parent_id = $parents[] = varconv_create( 'VC Copy Mug', 'Color', $ids );
	$twins = array_flip( varconv_twins( $parent_id, array_keys( $ids ) ) );
	check( varconv_originals( $parent_id ), array( 'hidden' => array(), 'trash' => array_keys( $ids ), 'saved' => array(), 'gone' => array() ), 'all in the Trash' );
	check( array_keys( varconv_copies( array_keys( $ids ) ) ), array_keys( $ids ), 'a copy of each' );
	check( wc_get_product_id_by_sku( $tag . '-vc-copy-mug-0' ), $twins[ $red ], 'the SKU finds the variation' );
	check( $line()->get_id(), $twins[ $red ], 'an old order line is the variation' );
	check( apply_filters( 'woocommerce_add_to_cart_product_id', $red ), $twins[ $red ], 'an old Add to cart link adds the variation' );
	check( apply_filters( 'woocommerce_add_to_cart_product_id', $parent_id ), $parent_id, 'other links are left alone' );

	// 2. Deleted for good, all three; some sales and a price change on the variation; then Undo.
	foreach ( array_keys( $ids ) as $id ) {
		wp_delete_post( $id, true );
	}
	check( varconv_originals( $parent_id )['saved'], array_keys( $ids ), 'only copies are left' );
	check( varconv_original_name( $twins[ $red ] ), 'VC Copy Mug Red', 'the original\'s name is still known' );
	check( $line()->get_id(), $twins[ $red ], 'the old order line still has a product' );
	$order->set_customer_id( 1 );
	$order->set_status( 'completed' );
	$order->save();
	wp_set_current_user( 1 );
	WC()->frontend_includes();
	wc_load_cart();
	$_GET['order_again'] = (string) $order->get_id();
	$again = new ReflectionMethod( 'WC_Cart_Session', 'populate_cart_from_order' );
	$again->setAccessible( true );
	$cart = array_values( $again->invoke( new WC_Cart_Session( WC()->cart ), $order->get_id(), array() ) ?? array() );
	unset( $_GET['order_again'] );
	check( array_intersect_key( $cart[0] ?? array(), array_flip( array( 'product_id', 'variation_id', 'variation', 'quantity' ) ) ), array( 'product_id' => $parent_id, 'variation_id' => $twins[ $red ], 'variation' => array( 'attribute_color' => 'Red' ), 'quantity' => 2 ), 'Order again puts the variation in the cart' );
	check( array_values( wc_get_order( $order->get_id() )->get_items() )[0]->get_variation_id(), 0, 'the order itself is not changed' );
	$html = varconv_history_products_html( $parent_id, 'combined', varconv_originals( $parent_id ) );
	check( str_contains( $html, '3 deleted from the Trash. Undo rebuilds them' ) && str_contains( $html, $tag . '-vc-copy-mug-0' ), true, 'History says Undo still works' );
	check( $count(), 1, 'only the combined product in the category' );
	$v = wc_get_product( $twins[ $red ] );
	$v->set_stock_quantity( 7 );
	$v->set_regular_price( '19' );
	$v->save();
	check( varconv_undo( $parent_id ), 3, 'Undo rebuilds all three' );
	array_pop( $parents );
	check( stored( $blue ), $before[ $blue ], 'every stored row is as it was' );
	check( stored( $green ), $before[ $green ], 'and for the next' );
	$p = wc_get_product( $red );
	check( array( $p->get_id(), $p->get_stock_quantity(), $p->get_regular_price(), $p->get_catalog_visibility() ), array( $red, 7, '19', 'visible' ), 'old ID, current stock and price' );
	check( $p->get_description(), $before[ $red ]['post']['post_content'], 'description' );
	check( get_post_meta( $red, '_plugin_blob', true )['s'], "a\0b", 'other plugins\' data unserializes' );
	check( (int) get_comment( $review )->comment_post_ID, $red, 'review back' );
	check( (int) $p->get_review_count(), 1, 'and counted' );
	check( (int) get_post( $media )->post_parent, $red, 'media attached again' );
	check( wp_parse_url( get_permalink( $red ), PHP_URL_PATH ), $url, 'same address' );
	check( $line()->get_id(), $red, 'the old order line finds it again' );
	check( wc_get_product_id_by_sku( $tag . '-vc-copy-mug-0' ), $red, 'the SKU lookup finds it' );
	check( array_map( 'floatval', $wpdb->get_row( $wpdb->prepare( "SELECT min_price, stock_quantity FROM {$wpdb->wc_product_meta_lookup} WHERE product_id = %d", $blue ), ARRAY_A ) ), array( 'min_price' => 18.0, 'stock_quantity' => 10.0 ), 'lookup row written' );
	check( $count(), 3, 'category count' );
	check( varconv_copies( array_keys( $ids ) ), array(), 'copies dropped' );

	// 3. Its ID was taken meanwhile, its slug too, and its tag deleted: a new ID, and everything that names it follows.
	$parent_id = $parents[] = varconv_create( 'VC Copy Mug', 'Color', $ids );
	wp_delete_post( $red, true );
	$wpdb->insert( $wpdb->posts, array( 'ID' => $red, 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Taken', 'post_name' => 'taken', 'post_content' => '', 'post_excerpt' => '', 'to_ping' => '', 'pinged' => '', 'post_content_filtered' => '' ) );
	wp_delete_term( $tag_term, 'product_tag' );
	check( varconv_undo( $parent_id ), 3, 'Undo with a taken ID' );
	array_pop( $parents );
	check( get_post_type( $red ), 'page', 'what has the ID now is untouched' );
	$new = $cleanup[] = wc_get_product_id_by_sku( $tag . '-vc-copy-mug-0' );
	check( $new !== $red && 7 === wc_get_product( $new )->get_stock_quantity(), true, 'rebuilt under a new ID with its stock' );
	check( (int) get_comment( $review )->comment_post_ID, $new, 'its review found it' );
	check( wp_get_object_terms( $new, 'product_tag' ), array(), 'a deleted tag stays deleted' );

	// 4. Make simple rebuilds one, with its own name and categories, and its Undo puts it back in the Trash.
	$ids = array( $blue => 'Blue', $green => 'Green' );
	$parent_id = $parents[] = varconv_create( 'VC Copy Mug', 'Color', $ids );
	$twins = array_flip( varconv_twins( $parent_id, array_keys( $ids ) ) );
	wp_delete_post( $blue, true );
	$rows = array_column( varconv_split_rows( wc_get_product( $parent_id ) ), 'name', 'id' );
	check( $rows[ $twins[ $blue ] ], 'VC Copy Mug Blue', 'its name is suggested' );
	check( varconv_take_out_categories( wc_get_product( $twins[ $blue ] ) ), array( $term ), 'and its categories' );
	check( varconv_take_out( $parent_id, array( $twins[ $blue ] => '' ) ), array( $blue ), 'Make simple rebuilds it' );
	check( array( get_post_status( $blue ), get_the_title( $blue ) ), array( 'publish', 'VC Copy Mug Blue' ), 'for sale under its name' );
	check( get_post_meta( $blue, '_erp_ref' ), array( 'A1', 'B2' ), 'with other plugins\' data' );
	varconv_take_out_undo( $blue );
	check( get_post_status( $blue ), 'trash', 'Undo of Make simple: in the Trash with the other one' );

	// 5. The combined product is deleted by hand: nothing to undo, but the originals can be brought back.
	wp_delete_post( $blue, true );
	varconv_delete( $parent_id );
	array_pop( $parents );
	check( varconv_restore_original( $blue ), $blue, 'restored from its copy' );
	check( varconv_restore_original( $green ), $green, 'restored from the Trash' );
	check( array( wc_get_product( $blue )->get_catalog_visibility(), get_post_meta( $blue, VARCONV_PARENT_META, true ) ), array( 'visible', '' ), 'an ordinary product again' );

	// 6. A combine from before copies existed: nothing moves by itself, and deleting by hand saves a copy first.
	add_filter( 'varconv_trash_after_combine', '__return_empty_array' );
	$parent_id = $parents[] = varconv_create( 'VC Copy Mug', 'Color', $ids );
	remove_filter( 'varconv_trash_after_combine', '__return_empty_array' );
	$more = $make( 'VC Copy Cup', array( 'Pink' ) );
	varconv_add_to( $parent_id, array( array_key_first( $more ) => array( 'Pink' ) ) );
	check( varconv_originals( $parent_id )['hidden'], array( $blue, $green ), 'adding a product leaves earlier originals hidden' );
	check( varconv_originals( $parent_id )['trash'], array_keys( $more ), 'and moves only the one added' );
	$slug = get_post_field( 'post_name', $blue );
	wp_delete_post( $blue, true );
	check( varconv_originals( $parent_id )['saved'], array( $blue ), 'copied as it was deleted' );
	check( '' !== varconv_trashed_original_url( $slug ), true, 'its old address still redirects' );
	check( varconv_undo( $parent_id ), 3, 'and Undo works' );
	array_pop( $parents );
	check( get_post_field( 'post_name', $blue ), $slug, 'with its address' );

	// 7. A product a grouped product sells stays, hidden.
	$group = new WC_Product_Grouped();
	$group->set_name( 'VC Copy Set' );
	$group->set_children( array( $green ) );
	$cleanup[] = $group->save();
	$parent_id = $parents[] = varconv_create( 'VC Copy Mug', 'Color', $ids );
	check( varconv_originals( $parent_id ), array( 'hidden' => array( $green ), 'trash' => array( $blue ), 'saved' => array(), 'gone' => array() ), 'the grouped one stays hidden' );
	varconv_undo( $parent_id );
	array_pop( $parents );

	// 8. A copy that can't be stored: the combine stands and the original stays hidden.
	$broken = static fn( $query ) => str_starts_with( ltrim( $query ), 'REPLACE INTO `' . varconv_copies_table() ) ? 'SELECT 1' : $query;
	add_filter( 'query', $broken );
	wp_delete_post( array_pop( $cleanup ), true );
	$parent_id = $parents[] = varconv_create( 'VC Copy Mug', 'Color', $ids );
	remove_filter( 'query', $broken );
	check( varconv_originals( $parent_id )['hidden'], array( $blue, $green ), 'nothing is trashed without a copy' );
	check( varconv_trash_originals( $parent_id ), 2, 'and it works once it can be' );

	echo "Copies integration tests passed.\n";
} finally {
	foreach ( $parents as $p ) {
		varconv_delete( $p );
	}
	foreach ( $cleanup as $id ) {
		wp_delete_post( $id, true );
		varconv_copy_delete( $id );
	}
	if ( isset( $order ) ) {
		$order->delete( true );
	}
	if ( isset( $red ) ) {
		wp_delete_post( $red, true );
	}
	wp_delete_term( $term, 'product_cat' );
	wp_delete_term( $tag_term, 'product_tag' );
}
