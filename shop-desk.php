<?php
/**
 * Plugin Name:       Shop Desk
 * Description:       One screen for a small WooCommerce shop: website orders, orders taken in Facebook and Instagram chats, and parcels with Bulgarian couriers.
 * Version:           0.1.0
 * Requires at least: 6.5
 * Requires PHP:      7.4
 * Requires Plugins:  woocommerce
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       shop-desk
 * Domain Path:       /languages
 */

defined( 'ABSPATH' ) || exit;

define( 'SHOP_DESK_VERSION', '0.1.0' );
define( 'SHOP_DESK_FILE', __FILE__ );

foreach ( array( 'settings', 'http', 'status', 'courier', 'couriers/boxnow', 'couriers/speedy', 'couriers/pigeon', 'couriers/sameday', 'parcels', 'chat-text', 'chat-orders', 'desk' ) as $shop_desk_part ) {
	require_once __DIR__ . '/includes/' . dirname( $shop_desk_part ) . '/class-' . basename( $shop_desk_part ) . '.php';
}

add_action(
	'before_woocommerce_init',
	function () {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', SHOP_DESK_FILE, true );
		}
	}
);
add_action(
	'init',
	function () {
		load_plugin_textdomain( 'shop-desk', false, dirname( plugin_basename( SHOP_DESK_FILE ) ) . '/languages' );
	}
);
register_deactivation_hook(
	__FILE__,
	function () {
		wp_clear_scheduled_hook( ShopDesk\Parcels::HOOK );
	}
);

ShopDesk\Parcels::hooks();
ShopDesk\Desk::hooks();
