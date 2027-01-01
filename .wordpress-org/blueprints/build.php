<?php
// Writes demo-store.php into the runPHP step of blueprint.json, and each demo-only plugin below into a writeFile step
// plus an activatePlugin step: php .wordpress-org/blueprints/build.php
$file      = __DIR__ . '/blueprint.json';
$blueprint = json_decode( file_get_contents( $file ), true );
$blueprint['steps'] = array_values( array_filter( $blueprint['steps'], function ( $step ) {
	return ! in_array( $step['step'], array( 'writeFile', 'activatePlugin' ), true );
} ) );
$plugins = array();
foreach ( array( 'demo-variant-rows.php', 'demo-find-plugin.php' ) as $name ) {
	$path      = '/wordpress/wp-content/plugins/' . $name;
	$plugins[] = array( 'step' => 'writeFile', 'path' => $path, 'data' => file_get_contents( __DIR__ . '/' . $name ) );
	$plugins[] = array( 'step' => 'activatePlugin', 'pluginPath' => $path );
}
// After WooCommerce is installed, before the demo products are made.
array_splice( $blueprint['steps'], count( $blueprint['steps'] ) - 1, 0, $plugins );
foreach ( $blueprint['steps'] as &$step ) {
	if ( 'runPHP' === $step['step'] ) {
		$step['code'] = file_get_contents( __DIR__ . '/demo-store.php' );
	}
}
unset( $step );
file_put_contents( $file, json_encode( $blueprint, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) . "\n" );
echo "blueprint.json updated.\n";
