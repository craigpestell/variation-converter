<?php
/**
 * Two combines for tests/browser-product-groups.mjs, on the harness demo catalog
 * (harness/wp-harness eval tests/seed-product-groups.php): Classic Crew Tee as a combine is made now, its originals in
 * the Trash, and Organic V-Neck Tee as one from before originals went to the Trash, its originals still hidden.
 */
defined( 'ABSPATH' ) || exit;

foreach ( varconv_candidates( true )['collections'] as $group ) {
	$keep = false !== strpos( $group['name'], 'V-Neck' );
	if ( ! $keep && false === strpos( $group['name'], 'Classic Crew' ) ) {
		continue;
	}
	if ( $keep ) {
		add_filter( 'varconv_trash_after_combine', '__return_empty_array' );
	}
	varconv_convert( $group );
	remove_filter( 'varconv_trash_after_combine', '__return_empty_array' );
}
echo "Product groups seeded.\n";
