<?php
/**
 * Renames one value of a variable product's own (custom) attribute: the value in the product's list, every variation
 * that has it, and the default form value change together. WooCommerce alone changes only the list, and leaves the
 * variations on a value that is gone until each is given the new one by hand. The data stays as WooCommerce stores it.
 *
 * Works on any variable product. Global (pa_) attributes are left to WooCommerce: variations point at the term's slug,
 * so renaming the term under Products > Attributes already reaches every variation. Past orders keep the text they were
 * placed with. Links to the old variant URL are sent to the new one (redirect.php).
 *
 * Marker:
 *   _varconv_renamed  on the variable product: JSON {attribute key: {slug of an old value: its value now}}
 *
 * Hook: action varconv_value_renamed( $product_id, $key, $from, $to ) once everything is saved.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const VARCONV_RENAMED_META = '_varconv_renamed';

/**
 * Why $from cannot be renamed to $to, or '' when it can. A change of case alone is allowed.
 *
 * @param string[] $options The attribute's values.
 * @param string[] $used    The values the variations have, which can include ones no longer in the list.
 */
function varconv_rename_problem( string $from, string $to, array $options, array $used ): string {
	if ( ! in_array( $from, $options, true ) ) {
		/* translators: %s: attribute value. */
		return sprintf( __( '"%s" is not one of the saved values. Save the attributes and try again.', 'variation-converter-for-woocommerce' ), $from );
	}
	if ( '' === $to ) {
		return __( 'Type the new value.', 'variation-converter-for-woocommerce' );
	}
	if ( false !== strpos( $to, '|' ) ) {
		return __( 'A value cannot contain "|", which separates the values.', 'variation-converter-for-woocommerce' );
	}
	$lower = static fn( string $s ): string => function_exists( 'mb_strtolower' ) ? mb_strtolower( $s, 'UTF-8' ) : strtolower( $s );
	foreach ( array_merge( $options, $used ) as $other ) {
		if ( $other !== $from && $lower( $other ) === $lower( $to ) ) {
			/* translators: %s: attribute value. */
			return sprintf( __( '"%s" is already a value of this attribute.', 'variation-converter-for-woocommerce' ), $other );
		}
	}
	return '';
}

/**
 * The old values of an attribute after one more rename, so links with any earlier value lead to the current one.
 *
 * @param array<string,string> $old  Slug of an old value => its value now.
 * @param callable             $slug Makes the slug of a value.
 * @return array<string,string>
 */
function varconv_renamed_add( array $old, string $from, string $to, callable $slug ): array {
	foreach ( $old as $was => $now ) {
		if ( $now === $from ) {
			$old[ $was ] = $to;
		}
	}
	$old[ $slug( $from ) ] = $to;
	// A value in use again is not an old one.
	unset( $old[ $slug( $to ) ], $old[''] );
	return $old;
}

/** @return array<string,array<string,string>> The old values _varconv_renamed holds, by attribute key. */
function varconv_renamed( int $product_id ): array {
	$saved = json_decode( (string) get_post_meta( $product_id, VARCONV_RENAMED_META, true ), true );
	return is_array( $saved ) ? array_filter( $saved, 'is_array' ) : array();
}

/**
 * The attribute_* values in a request that were renamed since, with the value each has now. A value the product has
 * again is left alone, as is one whose new value was removed.
 *
 * @param array<string,mixed> $query The request's query values.
 * @return array<string,string> Only the changed ones, under the request's own keys.
 */
function varconv_renamed_query( int $product_id, array $query ): array {
	$renamed = varconv_renamed( $product_id );
	$product = $renamed ? wc_get_product( $product_id ) : null;
	if ( ! $product instanceof WC_Product_Variable ) {
		return array();
	}
	$attributes = $product->get_attributes( 'edit' );
	$changed = array();
	foreach ( $query as $name => $value ) {
		$chosen = varconv_query_attributes( array( $name => $value ) );
		$key = substr( (string) key( $chosen ), strlen( 'attribute_' ) );
		$attribute = $attributes[ $key ] ?? null;
		if ( ! $chosen || ! $attribute instanceof WC_Product_Attribute || $attribute->is_taxonomy() ) {
			continue;
		}
		$slug = (string) reset( $chosen );
		$now = (string) ( $renamed[ $key ][ $slug ] ?? '' );
		$options = array_map( 'strval', $attribute->get_options() );
		if ( '' !== $now && in_array( $now, $options, true ) && ! in_array( $slug, array_map( 'sanitize_title', $options ), true ) ) {
			$changed[ $name ] = $now;
		}
	}
	return $changed;
}

/**
 * How many variations have each value of an attribute, enabled or not.
 *
 * @return array<string,int>
 */
function varconv_value_counts( WC_Product_Variable $product, string $key ): array {
	$counts = array();
	foreach ( $product->get_children() as $id ) {
		$value = (string) get_post_meta( (int) $id, 'attribute_' . $key, true );
		if ( '' !== $value ) {
			$counts[ $value ] = ( $counts[ $value ] ?? 0 ) + 1;
		}
	}
	return $counts;
}

/**
 * Renames a value of a variable product's custom attribute everywhere the product uses it.
 *
 * @param string $key  The attribute's key, sanitize_title() of its name.
 * @param string $from The value as saved.
 * @param string $to   The new text.
 * @return array{value:string,variations:int} The value as saved, and how many variations changed.
 * @throws RuntimeException When it cannot be done; nothing is left half renamed.
 */
function varconv_rename_value( int $product_id, string $key, string $from, string $to ): array {
	$product = wc_get_product( $product_id );
	$attribute = $product instanceof WC_Product_Variable ? ( $product->get_attributes( 'edit' )[ $key ] ?? null ) : null;
	if ( ! $attribute instanceof WC_Product_Attribute || $attribute->is_taxonomy() || ! $attribute->get_variation() ) {
		throw new RuntimeException( esc_html__( 'This product has no such attribute of its own that is used for variations. Save the attributes and try again.', 'variation-converter-for-woocommerce' ) );
	}
	$to = trim( sanitize_text_field( $to ) );
	$options = array_map( 'strval', $attribute->get_options() );
	$problem = varconv_rename_problem( $from, $to, $options, array_map( 'strval', array_keys( varconv_value_counts( $product, $key ) ) ) );
	if ( '' !== $problem ) {
		throw new RuntimeException( esc_html( $problem ) );
	}
	if ( $from === $to ) {
		return array( 'value' => $to, 'variations' => 0 );
	}
	$renamed = varconv_renamed( $product_id );
	$count = 0;
	try {
		$count = varconv_replace_value( $product_id, $key, $from, $to );
		$new = $renamed;
		$new[ $key ] = varconv_renamed_add( $renamed[ $key ] ?? array(), $from, $to, 'sanitize_title' );
		update_post_meta( $product_id, VARCONV_RENAMED_META, wp_slash( (string) wp_json_encode( $new ) ) );
	} catch ( Throwable $e ) {
		try {
			// No variation had the new value before, so putting it back touches only what was changed.
			varconv_replace_value( $product_id, $key, $to, $from );
		} catch ( Throwable $ignored ) {
			// The first failure is the one to report.
			unset( $ignored );
		}
		/* translators: %s: the reason. */
		throw new RuntimeException( esc_html( sprintf( __( 'Not renamed: %s', 'variation-converter-for-woocommerce' ), $e->getMessage() ) ), 0, $e ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- $e is the previous exception, not output.
	}
	WC_Product_Variable::sync( $product_id );
	wc_delete_product_transients( $product_id );
	varconv_reindex( array( $product_id ) );
	/**
	 * Fires when a value of a variable product's own attribute has been renamed.
	 *
	 * @param int    $product_id The variable product.
	 * @param string $key        The attribute's key.
	 * @param string $from       The old value.
	 * @param string $to         The new value.
	 */
	do_action( 'varconv_value_renamed', $product_id, $key, $from, $to );
	return array( 'value' => $to, 'variations' => $count );
}

/**
 * Puts $to in place of $from in the product's list and defaults, on its variations, and in the defaults Make simple
 * keeps on a variation for its Undo.
 *
 * @return int Variations changed.
 */
function varconv_replace_value( int $product_id, string $key, string $from, string $to ): int {
	$product = wc_get_product( $product_id );
	$attributes = $product->get_attributes( 'edit' );
	// A copy: WooCommerce does not notice a change made inside the attribute it already holds.
	$attribute = clone $attributes[ $key ];
	$attribute->set_options( array_map( static fn( $o ) => (string) $o === $from ? $to : $o, $attribute->get_options() ) );
	$attributes[ $key ] = $attribute;
	$product->set_attributes( $attributes );
	$defaults = $product->get_default_attributes( 'edit' );
	if ( (string) ( $defaults[ $key ] ?? '' ) === $from ) {
		$defaults[ $key ] = $to;
		$product->set_default_attributes( $defaults );
	}
	$product->save();
	$count = 0;
	foreach ( $product->get_children() as $id ) {
		$variation = wc_get_product( $id );
		if ( ! $variation instanceof WC_Product_Variation ) {
			continue;
		}
		$changed = false;
		$values = $variation->get_attributes( 'edit' );
		if ( (string) ( $values[ $key ] ?? '' ) === $from ) {
			$values[ $key ] = $to;
			$variation->set_attributes( $values );
			$changed = true;
			++$count;
		}
		$kept = json_decode( (string) $variation->get_meta( VARCONV_TAKEN_DEFAULT_META ), true );
		if ( is_array( $kept ) && (string) ( $kept[ $key ] ?? '' ) === $from ) {
			$kept[ $key ] = $to;
			$variation->update_meta_data( VARCONV_TAKEN_DEFAULT_META, (string) wp_json_encode( $kept ) );
			$changed = true;
		}
		if ( $changed ) {
			$variation->save();
		}
	}
	return $count;
}
