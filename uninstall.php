<?php
defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

// Parcel numbers stay in the orders: they are part of the shop's records.
foreach ( array( 'shop_desk_settings', 'shop_desk_last_run' ) as $shop_desk_option ) {
	delete_option( $shop_desk_option );
}
foreach ( array( 'boxnow', 'sameday' ) as $shop_desk_courier ) {
	delete_transient( 'shop_desk_token_' . $shop_desk_courier );
}
