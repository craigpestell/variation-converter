<?php
/**
 * Plugin Name: Demo store: link to Variation Converter
 * Description: Live Preview only (added by the blueprint, not part of Variation Converter). Keeps a Variation Converter link in the admin bar, on the store and in wp-admin, and keeps the "1" bubble on its menu item, so visitors who leave the page can find it again.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Right after the site name, which sits at priority 30.
add_action(
	'admin_bar_menu',
	function ( $bar ) {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$bar->add_node(
			array(
				'id'    => 'demo-varconv',
				'title' => 'Variation Converter',
				'href'  => admin_url( 'edit.php?post_type=product&page=varconv' ),
			)
		);
	},
	31
);

// WordPress hides added admin bar links on phones, so show this one there, and drop a few icons to make room for it.
add_action( 'wp_head', 'demo_find_plugin_css' );
add_action( 'admin_head', 'demo_find_plugin_css' );
function demo_find_plugin_css() {
	if ( is_admin_bar_showing() ) {
		echo '<style>#wpadminbar #wp-admin-bar-demo-varconv>.ab-item{background:#2271b1;color:#fff;font-weight:600}#wpadminbar #wp-admin-bar-demo-varconv>.ab-item:hover,#wpadminbar #wp-admin-bar-demo-varconv>.ab-item:focus{background:#135e96;color:#fff}@media (max-width:782px){#wpadminbar #wp-admin-bar-demo-varconv{display:block}#wpadminbar #wp-admin-bar-demo-varconv>.ab-item{padding:0 10px;font-size:14px}#wpadminbar li#wp-admin-bar-site-editor,#wpadminbar li#wp-admin-bar-customize,#wpadminbar li#wp-admin-bar-comments,#wpadminbar li#wp-admin-bar-new-content{display:none}}</style>';
	}
}

// Opening the plugin's page clears its bubble, and the preview starts on that page. Here the bubble stays.
add_filter(
	'option_varconv_install',
	function ( $install ) {
		if ( is_array( $install ) ) {
			$install['badge'] = true;
		}
		return $install;
	}
);
