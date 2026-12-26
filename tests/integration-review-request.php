<?php
/**
 * The one request for a review (includes/review-request.php) through the REST routes, against a real WordPress + WooCommerce:
 *   wp eval-file tests/integration-review-request.php
 * Makes its own test products and deletes them at the end. Run it on a test site, not a live store.
 */
if ( ! defined( 'ABSPATH' ) || ! function_exists( 'varconv_review_request' ) ) {
	fwrite( STDERR, "Run with wp eval-file on a site where WooCommerce and Variation Converter are active.\n" );
	exit( 1 );
}

function check( $actual, $expected, string $what ): void {
	if ( $actual !== $expected ) {
		throw new RuntimeException( $what . ': ' . wp_json_encode( array( 'expected' => $expected, 'actual' => $actual ) ) );
	}
}

$cleanup = array();
$tag = 'VCR' . wp_rand( 1000, 9999 );
$n = 0;
$post = static function ( string $path, array $body ): array {
	$request = new WP_REST_Request( 'POST', '/varconv/v1' . $path );
	$request->set_body_params( $body );
	$response = rest_do_request( $request );
	check( $response->get_status(), 200, $path . ' ' . wp_json_encode( $response->get_data() ) );
	return $response->get_data();
};
$simple = static function ( string $name ) use ( &$cleanup, $tag, &$n ): int {
	$s = new WC_Product_Simple();
	$s->set_name( $tag . ' ' . $name );
	$s->set_status( 'publish' );
	$s->set_sku( $tag . '-' . ( ++$n ) );
	$s->set_regular_price( '5' );
	return $cleanup[] = $s->save();
};
$combine = static function () use ( $simple, $post, &$cleanup, $tag, &$n ): array {
	$answer = $post( '/combine/create', array(
		'name'      => $tag . ' Mug ' . $n,
		'attribute' => 'Color',
		'members'   => array(
			array( 'id' => $simple( 'Mug Red' ), 'label' => 'Red', 'checked' => true ),
			array( 'id' => $simple( 'Mug Blue' ), 'label' => 'Blue', 'checked' => true ),
		),
	) );
	$cleanup[] = $answer['notice']['undo'];
	return $answer['notice'];
};
$job = static function ( array $change ): ?array {
	update_option( VARCONV_JOB_OPTION, array_merge( array(
		'kind' => 'create', 'keys' => array(), 'total' => 1, 'done' => 1, 'made' => 1, 'skip' => 0, 'failed' => 0, 'products' => 0,
		'errors' => array(), 'user' => 1, 'started' => time(), 'finished' => time(), 'stopped' => false,
	), $change ), false );
	return varconv_rest_job( false )['review'];
};
try {
	wp_set_current_user( 1 );
	delete_option( VARCONV_REVIEW_OPTION );
	check( varconv_review_count(), 0, 'nothing converted yet' );
	for ( $i = 1; $i < VARCONV_REVIEW_MIN; $i++ ) {
		$notice = $combine();
		check( isset( $notice['review'] ), false, "no request after conversion $i" );
	}
	$post( '/combine/undo', array( 'product' => $notice['undo'] ) );
	check( varconv_review_count(), VARCONV_REVIEW_MIN - 2, 'an undone conversion does not count' );
	check( isset( $combine()['review'] ), false, 'so the next one is still too early' );

	$notice = $combine();
	check( $notice['review']['url'], VARCONV_REVIEW_URL, 'the tenth that stands brings the request' );
	check( str_contains( $notice['review']['text'], (string) VARCONV_REVIEW_MIN ), true, 'with the count' );
	check( isset( $combine()['review'] ), true, 'it comes again while nobody has seen it' );
	$post( '/review/seen', array() );
	check( isset( $combine()['review'] ), false, 'and never once it was seen' );
	check( $job( array() ), null, 'nor after a bulk Create' );

	// Bulk jobs, as if the store had not been asked.
	delete_option( VARCONV_REVIEW_OPTION );
	check( $job( array( 'kind' => 'undo' ) ), null, 'not after Undo' );
	check( $job( array( 'failed' => 1 ) ), null, 'not when some failed' );
	check( $job( array( 'stopped' => true ) ), null, 'not when stopped' );
	check( $job( array( 'finished' => 0 ) ), null, 'not while running' );
	check( is_array( $job( array() ) ), true, 'after a bulk Create that went well' );

	// Make simple: only when it goes back to the plugin's page, and one product however many variations.
	delete_option( VARCONV_REVIEW_OPTION );
	$before = varconv_review_count();
	$ids = wc_get_product( $notice['undo'] )->get_children();
	$answer = $post( '/variation/' . $ids[0], array( 'name' => $tag . ' Red', 'back' => 'edit' ) );
	check( isset( $answer['notice']['review'] ), false, 'not when it returns to the product edit screen' );
	check( varconv_review_count(), $before, 'a combined product with a variation made simple counts once' );
	$answer = $post( '/variation/' . $ids[1], array( 'name' => $tag . ' Blue', 'back' => 'split' ) );
	check( isset( $answer['notice']['review'] ), true, 'but when it returns to the Split tab' );
	echo "Review request: all checks passed.\n";
} finally {
	delete_option( VARCONV_REVIEW_OPTION );
	delete_option( VARCONV_JOB_OPTION );
	foreach ( $cleanup as $id ) {
		$product = wc_get_product( $id );
		if ( $product ) {
			$product->delete( true );
		}
	}
	delete_transient( VARCONV_SCAN_TRANSIENT );
}
