<?php
/**
 * The variable product a split or Make simple empties goes to the Trash with copies kept, and Undo, old links, past
 * orders, reviews and exports still work, also once the Trash is emptied:
 *   wp eval-file tests/integration-variable-trash.php
 * Makes its own test products and deletes them at the end. Run it on a test site, not a live store.
 */
if ( ! defined( 'ABSPATH' ) || ! function_exists( 'varconv_trash_variable' ) ) {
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
$tag = 'vcvt' . wp_rand( 1000, 9999 );
$cat = (int) wp_insert_term( 'VC VT ' . $tag, 'product_cat' )['term_id'];

/** A variable product with sizes S, M and L and one review. @return array{0:int,1:array<string,int>,2:int} */
function vcvt_shirt( string $sku, int $cat, array &$cleanup ): array {
	$size = new WC_Product_Attribute();
	$size->set_name( 'Size' );
	$size->set_options( array( 'S', 'M', 'L' ) );
	$size->set_variation( true );
	$parent = new WC_Product_Variable();
	$parent->set_name( 'VC VT ' . $sku );
	$parent->set_status( 'publish' );
	$parent->set_sku( strtoupper( $sku ) );
	$parent->set_attributes( array( $size ) );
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
		$v->set_menu_order( $i );
		$v->set_status( 'publish' );
		$variations[ $label ] = $cleanup[] = $v->save();
	}
	WC_Product_Variable::sync( $id );
	$review = wp_insert_comment( array( 'comment_post_ID' => $id, 'comment_type' => 'review', 'comment_content' => 'Great ' . $sku, 'comment_approved' => 1, 'comment_author' => 'Ann' ) );
	update_comment_meta( $review, 'rating', 5 );
	return array( $id, $variations, (int) $review );
}

function vcvt_review_on( int $review ): int {
	clean_comment_cache( $review );
	$comment = get_comment( $review );
	return $comment && '1' === $comment->comment_approved ? (int) $comment->comment_post_ID : 0;
}

function vcvt_trash_row( int $id ): string {
	return html_entity_decode( wp_strip_all_tags( varconv_history_products_html( $id, 'split', array( 'hidden' => array(), 'trash' => array(), 'saved' => array(), 'gone' => array() ) ) ) );
}

try {
	// A split of S and M; L is left out of it.
	[ $shirt, $v, $review ] = vcvt_shirt( $tag . 'a', $cat, $cleanup );
	$slug = get_post_field( 'post_name', $shirt );
	$order = $orders[] = wc_create_order();
	$order->add_product( wc_get_product( $v['M'] ), 1 );
	$order->save();
	[ $s, $m ] = varconv_split_product( $shirt, array( $v['S'] => 'Shirt S', $v['M'] => 'Shirt M' ) );
	array_push( $cleanup, $s, $m );
	check( get_post_status( $shirt ), 'trash', 'the variable product is in the Trash' );
	check( get_post_status( $v['L'] ), 'trash', 'with every variation' );
	check( count( varconv_copies( array( $shirt, $v['S'], $v['M'], $v['L'] ) ) ), 4, 'all copied' );
	check( vcvt_review_on( $review ), $s, 'its review is on the first simple product' );
	check( (int) wc_get_product( $s )->get_review_count(), 1, 'and counted there' );
	check( wc_get_product_id_by_sku( strtoupper( $tag ) . 'A-M' ), $m, 'a SKU finds the simple product' );

	foreach ( array( 'in the Trash', 'deleted' ) as $state ) {
		if ( 'deleted' === $state ) {
			wp_delete_post( $shirt, true );
			wp_cache_flush();
			check( array( get_post( $shirt ), get_post( $v['M'] ) ), array( null, null ), 'deleted with its variations' );
			check( vcvt_review_on( $review ), $s, 'the review stays' );
			$undo_text = 'Undo rebuilds it';
		}
		check( varconv_removed_url( $slug, array() ), (string) get_permalink( $s ), "old URL goes to the first simple product ($state)" );
		check( varconv_removed_url( $slug, array( 'attribute_size' => 'M' ) ), (string) get_permalink( $m ), "old variant URL goes to its own ($state)" );
		$items = wc_get_order( $order->get_id() )->get_items();
		check( reset( $items )->get_product()->get_id(), $m, "a past order's product is the simple product ($state)" );
		$rows = array_column( varconv_history(), null, 'id' );
		check( $rows[ $shirt ]['kind'] ?? '', 'split', "listed in History ($state)" );
		check( abs( $rows[ $shirt ]['time'] - time() ) < 120, true, "with its time ($state)" );
		check( array_column( varconv_history( $tag . 'a' ), 'id' ) === array() ? false : in_array( $shirt, array_column( varconv_history( 'VT ' . $tag . 'a' ), 'id' ), true ), true, "found by name ($state)" );
		check( str_contains( vcvt_trash_row( $shirt ), $undo_text ?? 'is in the Trash' ), true, "and says where it is ($state)" );
		check( varconv_rest_product( $shirt )['name'], 'VC VT ' . $tag . 'a', "under its name ($state)" );
		check( varconv_rest_product( $shirt )['editUrl'], '', "without a dead link ($state)" );
	}

	// Undo from the copies.
	$simple = wc_get_product( $m );
	$simple->set_regular_price( '44' );
	$simple->set_stock_quantity( 1 );
	$simple->save();
	check( varconv_split_undo( $shirt ), 2, 'Undo deletes the two simple products' );
	wp_cache_flush();
	$back = wc_get_product( $shirt );
	check( array( $back->get_type(), $back->get_status(), $back->get_catalog_visibility(), $back->get_slug(), $back->get_sku() ), array( 'variable', 'publish', 'visible', $slug, strtoupper( $tag ) . 'A' ), 'the variable product is rebuilt' );
	check( array_map( 'intval', $back->get_children() ), array_values( $v ), 'with its variations, under their old IDs' );
	check( array( wc_get_product( $v['M'] )->get_regular_price(), (int) wc_get_product( $v['M'] )->get_stock_quantity() ), array( '44', 1 ), 'and the current price and stock' );
	check( wc_get_product( $v['L'] )->get_regular_price(), '22', 'the one left out as it was' );
	check( $back->get_category_ids(), array( $cat ), 'categories back' );
	check( $back->get_meta( VARCONV_SPLIT_META ), '', 'no longer split' );
	check( vcvt_review_on( $review ), $shirt, 'its review is back' );
	check( (int) $back->get_review_count(), 1, 'and counted' );
	check( varconv_copies( array_merge( array( $shirt ), array_values( $v ) ) ), array(), 'copies dropped' );

	// A rebuild that fails half way leaves everything as it was, and works the next time.
	$made = varconv_split_product( $shirt, array( $v['S'] => 'Shirt S', $v['M'] => 'Shirt M' ) );
	$cleanup = array_merge( $cleanup, $made );
	wp_delete_post( $shirt, true );
	$break = static fn( $sql ) => 0 === strpos( $sql, 'INSERT INTO' ) && str_contains( $sql, $GLOBALS['wpdb']->postmeta ) && str_contains( $sql, '-M\'' ) ? 'INSERT INTO vcvt_no_table VALUES (1)' : $sql;
	$GLOBALS['wpdb']->suppress_errors( true );
	add_filter( 'query', $break );
	try {
		varconv_split_undo( $shirt );
		check( 'no exception', 'exception', 'a failed rebuild is reported' );
	} catch ( RuntimeException $e ) {
		check( str_contains( $e->getMessage(), 'could not be rebuilt' ), true, 'a failed rebuild is reported' );
	}
	remove_filter( 'query', $break );
	$GLOBALS['wpdb']->suppress_errors( false );
	check( array( get_post( $shirt ), get_post( $v['S'] ), get_post( $v['M'] ) ), array( null, null, null ), 'nothing half rebuilt' );
	check( count( varconv_copies( array_merge( array( $shirt ), array_values( $v ) ) ) ), 4, 'copies kept' );
	check( array( get_post_status( $made[0] ), get_post_status( $made[1] ) ), array( 'publish', 'publish' ), 'simple products kept' );

	// Something else took the IDs of the product and a variation.
	foreach ( array( $shirt, $v['M'] ) as $taken ) {
		$cleanup[] = wp_insert_post( array( 'import_id' => $taken, 'post_title' => 'In the way ' . $tag, 'post_status' => 'draft' ) );
		check( get_post_type( $taken ), 'post', 'something else has the ID' );
	}
	varconv_split_undo( $shirt );
	$new = wc_get_product_id_by_sku( strtoupper( $tag ) . 'A' );
	$cleanup[] = $new;
	check( $new !== $shirt && $new > 0, true, 'rebuilt under a new ID' );
	$children = array_map( 'intval', wc_get_product( $new )->get_children() );
	$cleanup = array_merge( $cleanup, $children );
	check( count( $children ), 3, 'with its variations' );
	check( array( get_post( $made[0] ), get_post( $made[1] ) ), array( null, null ), 'simple products deleted' );
	check( vcvt_review_on( $review ), $new, 'review on the new ID' );
	check( get_post_type( $shirt ), 'post', 'the other post is untouched' );

	// Split, its simple products combined, both undone: the review was moved twice and comes back twice.
	[ $shirt, $v, $review ] = vcvt_shirt( $tag . 'b', $cat, $cleanup );
	$made = varconv_split_product( $shirt, array( $v['S'] => 'Tee S', $v['M'] => 'Tee M' ) );
	$cleanup = array_merge( $cleanup, $made );
	$combined = $cleanup[] = varconv_create( 'VC VT again ' . $tag, 'Fit', array( $made[0] => 'Slim', $made[1] => 'Wide' ) );
	check( vcvt_review_on( $review ), $combined, 'review moved again' );
	wp_delete_post( $shirt, true );
	foreach ( $made as $id ) {
		wp_delete_post( $id, true );
	}
	wp_cache_flush();
	check( str_contains( varconv_removed_url( get_post_field( 'post_name', $shirt ) ?: sanitize_title( 'VC VT ' . $tag . 'b' ), array( 'attribute_size' => 'M' ) ), 'attribute_fit=Wide' ), true, 'old variant URL goes to the newest variation' );
	check( array_keys( varconv_split_taken_by( $shirt ) ), array( $combined ), 'the split waits for the combine' );
	varconv_undo( $combined );
	check( vcvt_review_on( $review ), $made[0], 'review back on the simple product' );
	varconv_split_undo( $shirt );
	check( vcvt_review_on( $review ), $shirt, 'then on the variable product' );
	check( get_comment_meta( $review, VARCONV_REVIEW_FROM_META, true ) . get_comment_meta( $review, VARCONV_REVIEW_BEFORE_META, true ), '', 'with no markers left' );

	// Every variation made simple, in two goes, and the Trash emptied: Undo of one still brings the product back.
	$first = $cleanup[] = varconv_take_out( $shirt, array( $v['S'] => '' ) )[0];
	$rest = varconv_take_out( $shirt, array( $v['M'] => '', $v['L'] => '' ) );
	$cleanup = array_merge( $cleanup, $rest );
	wp_delete_post( $shirt, true );
	wp_cache_flush();
	check( in_array( $rest[0], array_column( varconv_history(), 'id' ), true ), true, 'still in History' );
	check( str_contains( varconv_history_products_html( $rest[0], 'taken', array() ), 'Undo rebuilds it' ), true, 'which says so' );
	check( varconv_take_out_undo( $rest[0] ), $v['M'], 'Undo of one' );
	wp_cache_flush();
	check( array( get_post_status( $shirt ), get_post_status( $v['M'] ), get_post( $v['S'] ), get_post( $v['L'] ) ), array( 'publish', 'publish', null, null ), 'brings back the product and that variation only' );
	check( vcvt_review_on( $review ), $shirt, 'and the review' );
	varconv_take_out_undo( $first );
	varconv_take_out_undo( $rest[1] );
	check( count( wc_get_product( $shirt )->get_visible_children() ), 3, 'then the others' );

	// Restored from the Trash by hand: a hidden split again. Trash originals moves it back.
	$made = varconv_split_product( $shirt, array_fill_keys( array_values( $v ), 'X' ) );
	$cleanup = array_merge( $cleanup, $made );
	wp_untrash_post( $shirt );
	check( array( get_post_status( $shirt ), wc_get_product( $shirt )->get_catalog_visibility() ), array( 'publish', 'hidden' ), 'restored by hand: hidden' );
	check( varconv_copies( array_merge( array( $shirt ), array_values( $v ) ) ), array(), 'no copies needed' );
	check( vcvt_review_on( $review ), $shirt, 'has its review' );
	check( varconv_split_hidden( $shirt ), true, 'History offers Trash originals' );
	check( varconv_trash_originals_many( array( $shirt ) ), array( 'done' => 1, 'products' => 1, 'skipped' => 0, 'ran' => 1, 'errors' => array() ), 'which moves it' );
	check( get_post_status( $shirt ), 'trash', 'to the Trash' );
	varconv_split_undo( $shirt );
	check( count( wc_get_product( $shirt )->get_visible_children() ), 3, 'Undo from the Trash' );

	// From before, hidden, and deleted by hand without the Trash.
	add_filter( 'varconv_trash_after_split', '__return_false' );
	$made = varconv_split_product( $shirt, array_fill_keys( array_values( $v ), 'X' ) );
	$cleanup = array_merge( $cleanup, $made );
	remove_filter( 'varconv_trash_after_split', '__return_false' );
	check( get_post_status( $shirt ), 'publish', 'kept hidden by the filter' );
	wp_delete_post( $shirt, true );
	wp_cache_flush();
	check( vcvt_review_on( $review ), $made[0], 'review kept' );
	varconv_split_undo( $shirt );
	check( count( wc_get_product( $shirt )->get_visible_children() ), 3, 'Undo still works' );

	// In a grouped product: stays hidden.
	$group = new WC_Product_Grouped();
	$group->set_name( 'VC VT group' );
	$group->set_children( array( $shirt ) );
	$cleanup[] = $group->save();
	$cleanup = array_merge( $cleanup, varconv_split_product( $shirt, array_fill_keys( array_values( $v ), 'X' ) ) );
	check( varconv_split_hidden( $shirt ), true, 'one in a grouped product stays hidden' );
	varconv_split_undo( $shirt );

	echo "Variable product trash integration tests passed.\n";
} finally {
	$GLOBALS['wpdb']->suppress_errors( false );
	foreach ( $orders as $o ) {
		$o->delete( true );
	}
	foreach ( array_reverse( array_unique( $cleanup ) ) as $id ) {
		if ( get_post( $id ) ) {
			wp_delete_post( $id, true );
		}
	}
	foreach ( $cleanup as $id ) {
		varconv_copy_delete( $id );
	}
	wp_delete_term( $cat, 'product_cat' );
}
