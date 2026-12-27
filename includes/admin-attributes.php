<?php
/**
 * Product edit screen > Attributes: under the text box of a variable product's own attribute that is used for
 * variations, its saved values as a list, each with how many variations use it and a Rename button
 * (rename-value.php, over the REST route in rest-products.php). The text box stays as WooCommerce draws it, for adding
 * and removing values.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Also runs when WooCommerce draws the attributes again after "Save attributes".
add_action( 'woocommerce_after_product_attribute_settings', 'varconv_attribute_values', 10, 1 );
function varconv_attribute_values( $attribute ): void {
	if ( ! $attribute instanceof WC_Product_Attribute || $attribute->is_taxonomy() || ! $attribute->get_variation() ) {
		return;
	}
	// phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce checked the request; this only picks the product to show.
	$product_id = wp_doing_ajax() && isset( $_POST['post_id'] ) ? absint( wp_unslash( $_POST['post_id'] ) ) : (int) get_the_ID();
	$product = $product_id ? wc_get_product( $product_id ) : null;
	if ( ! $product instanceof WC_Product_Variable || ! current_user_can( VARCONV_CAP ) || ! current_user_can( 'edit_post', $product_id ) ) {
		return;
	}
	$key = sanitize_title( $attribute->get_name() );
	$counts = varconv_value_counts( $product, $key );
	?>
	<tr class="show_if_variable">
		<td colspan="2">
			<div class="varconv-values" data-key="<?php echo esc_attr( $key ); ?>">
				<strong><?php esc_html_e( 'Rename a value', 'variation-converter-for-woocommerce' ); ?></strong>
				<p class="description"><?php esc_html_e( 'Changes the value here and on every variation that uses it, right away.', 'variation-converter-for-woocommerce' ); ?></p>
				<ul>
					<?php foreach ( array_map( 'strval', $attribute->get_options() ) as $value ) : ?>
						<li data-value="<?php echo esc_attr( $value ); ?>">
							<span class="varconv-value-name"><?php echo esc_html( $value ); ?></span>
							<span class="varconv-value-count">
								<?php
								$count = $counts[ $value ] ?? 0;
								/* translators: %s: number of variations. */
								echo esc_html( sprintf( _n( '%s variation', '%s variations', $count, 'variation-converter-for-woocommerce' ), number_format_i18n( $count ) ) );
								?>
							</span>
							<button type="button" class="button-link varconv-value-rename" aria-label="<?php /* translators: %s: attribute value. */ echo esc_attr( sprintf( __( 'Rename %s', 'variation-converter-for-woocommerce' ), $value ) ); ?>"><?php esc_html_e( 'Rename', 'variation-converter-for-woocommerce' ); ?></button>
						</li>
					<?php endforeach; ?>
				</ul>
				<p class="varconv-values-message" role="status"></p>
			</div>
		</td>
	</tr>
	<?php
}

add_action( 'admin_enqueue_scripts', 'varconv_attributes_assets' );
function varconv_attributes_assets( string $hook ): void {
	if ( ! in_array( $hook, array( 'post.php', 'post-new.php' ), true ) || 'product' !== get_post_type() || ! current_user_can( VARCONV_CAP ) ) {
		return;
	}
	$url = plugin_dir_url( VARCONV_FILE ) . 'assets/';
	wp_enqueue_style( 'varconv-attributes', $url . 'attributes.css', array(), VARCONV_VERSION );
	wp_enqueue_script( 'varconv-attributes', $url . 'attributes.js', array( 'jquery', 'wp-api-fetch' ), VARCONV_VERSION, true );
	wp_localize_script( 'varconv-attributes', 'varconvAttributes', array(
		'save'   => __( 'Save', 'variation-converter-for-woocommerce' ),
		'cancel' => __( 'Cancel', 'variation-converter-for-woocommerce' ),
		/* translators: %s: attribute value. */
		'label'  => __( 'New text for %s', 'variation-converter-for-woocommerce' ),
		/* translators: %s: attribute value. */
		'rename' => __( 'Rename %s', 'variation-converter-for-woocommerce' ),
		'failed' => __( 'The value was not renamed. Reload the page and try again.', 'variation-converter-for-woocommerce' ),
	) );
}
