<?php
/**
 * One request for a wordpress.org review, on the plugin's own page, for a store that has clearly put the plugin to
 * use: right after a conversion that worked, once enough of them stand. It comes with that conversion's answer. Once it
 * has been on screen the app says so, and the store is never asked again, whether it was answered, dismissed or
 * ignored. It is a plain link: nothing is offered for a review, no rating is suggested, and nothing leaves the site.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Conversions a store must have before it is asked. The first one or two are people trying the plugin out, and a
 * handful may still be; ten means they came back for a batch.
 */
const VARCONV_REVIEW_MIN = 10;
/** When someone saw the request. Its presence means never again. */
const VARCONV_REVIEW_OPTION = 'varconv_review_asked';
const VARCONV_REVIEW_URL = 'https://wordpress.org/support/plugin/variation-converter-for-woocommerce/reviews/#new-post';

/**
 * Conversions that stand, so undone ones don't count: variable products made, products split, and products that had
 * variations made simple (one each, however many variations).
 */
function varconv_review_count(): int {
	$parents = array_map( static fn( $id ) => (int) wp_get_post_parent_id( (int) get_post_meta( $id, VARCONV_TAKEN_META, true ) ), varconv_taken_list() );
	return count( array_unique( array_merge( varconv_created(), varconv_split_list(), array_filter( $parents ) ) ) );
}

/**
 * The request for the app to show with a conversion's result, or null when it is too early or was seen before.
 *
 * @return array{text:string,url:string}|null
 */
function varconv_review_request(): ?array {
	if ( false !== get_option( VARCONV_REVIEW_OPTION ) ) {
		return null;
	}
	$count = varconv_review_count();
	if ( $count < VARCONV_REVIEW_MIN ) {
		return null;
	}
	return array(
		'text' => sprintf(
			/* translators: %s: number of products. */
			_n( 'You have converted %s product with Variation Converter. Would you leave a review on WordPress.org? It helps other store owners decide whether the plugin is right for them.', 'You have converted %s products with Variation Converter. Would you leave a review on WordPress.org? It helps other store owners decide whether the plugin is right for them.', $count, 'variation-converter-for-woocommerce' ),
			number_format_i18n( $count )
		),
		'url'  => VARCONV_REVIEW_URL,
	);
}

/** The app reports the request was on screen, or closed: it is not sent again, to anyone. */
function varconv_review_seen(): array {
	add_option( VARCONV_REVIEW_OPTION, time(), '', false );
	return array( 'done' => true );
}

/** A finished conversion's notice, with the review request when it is time for it. */
function varconv_review_with( array $notice ): array {
	$review = varconv_review_request();
	return $review ? array_merge( $notice, array( 'review' => $review ) ) : $notice;
}
