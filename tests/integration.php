<?php
/**
 * Runs inside an EMPTY test site with WooCommerce. No request leaves the site: every courier answer is a fake.
 * See CONTRIBUTING.md. Never run it on a real shop: it makes orders and products.
 */
defined( 'ABSPATH' ) || exit;
use ShopDesk\{ChatOrders, Parcels, Settings, Status};

$sd_checks = 0;
$same      = function ( $want, $got, $what ) use ( &$sd_checks ) {
	++$sd_checks;
	if ( $want !== $got ) {
		throw new Exception( "FAIL $what: want " . wp_json_encode( $want ) . ' got ' . wp_json_encode( is_wp_error( $got ) ? $got->get_error_message() : $got ) );
	}
};
$queue  = array();
$sent   = array();
$answer = function ( $body, $code = 200 ) {
	return array(
		'headers'  => array(),
		'body'     => is_string( $body ) ? $body : wp_json_encode( $body ),
		'response' => array( 'code' => $code, 'message' => '' ),
		'cookies'  => array(),
		'filename' => null,
	);
};
add_filter(
	'pre_http_request',
	function ( $no, $args, $url ) use ( &$queue, &$sent ) {
		$sent[] = array( $url, json_decode( (string) ( is_string( $args['body'] ?? '' ) ? $args['body'] : '' ), true ) );
		return $queue ? array_shift( $queue ) : new WP_Error( 'test', 'no fake answer for ' . $url );
	},
	1,
	3
);
$old_settings = get_option( Settings::OPTION );
update_option( 'woocommerce_currency', 'EUR' );
update_option(
	Settings::OPTION,
	array(
		'boxnow' => array( 'client_id' => 'id', 'client_secret' => 'secret', 'origin' => '2', 'phone' => '0880000001', 'email' => 'shop@example.com' ),
		'speedy' => array( 'user' => 'u', 'password' => 'p', 'service' => '505', 'office' => '' ),
		'pigeon' => array( 'key' => 'k', 'secret' => 's', 'office' => '9' ),
	)
);
delete_transient( 'shop_desk_token_boxnow' );

$product = new WC_Product_Simple();
$product->set_name( 'Test mug' );
$product->set_regular_price( '10' );
$product->set_manage_stock( true );
$product->set_stock_quantity( 5 );
$product->save();
$form = function ( $more = array() ) use ( $product ) {
	return $more + array(
		'form'     => str_replace( '-', '', wp_generate_uuid4() ),
		'source'   => 'instagram',
		'name'     => 'Мария Примерова',
		'phone'    => '0880 000 001',
		'products' => array( $product->get_id() ),
		'counts'   => array( 2 ),
		'shipping' => '3,50',
		'payment'  => 'cod',
	);
};

// A chat order.
$input = $form();
$id    = ChatOrders::create( $input );
$same( true, is_int( $id ), 'chat order is made' );
$order = wc_get_order( $id );
$same( 23.5, (float) $order->get_total(), 'total' );
$same( 'processing', $order->get_status(), 'status' );
$same( 3, wc_get_product( $product->get_id() )->get_stock_quantity(), 'stock went down' );
$same( 'Instagram', ChatOrders::source( $order ), 'source' );
$same( true, is_wp_error( ChatOrders::create( $input ) ), 'same form twice' );
$same( true, is_wp_error( ChatOrders::create( $form( array( 'counts' => array( 9 ) ) ) ) ), 'not enough stock' );
$same( true, is_wp_error( ChatOrders::create( $form( array( 'products' => array() ) ) ) ), 'no product' );
$same( 3, wc_get_product( $product->get_id() )->get_stock_quantity(), 'stock did not change' );

// A BOX NOW parcel.
$box  = array( 'courier' => 'boxnow', 'way' => 'locker', 'point' => '77', 'name' => 'Мария Примерова', 'phone' => '0880000001', 'email' => '', 'weight' => '0,5', 'cod' => '23.50' );
$sent = array();
$same( true, is_wp_error( Parcels::create( $id, array( 'cod' => '99' ) + $box ) ), 'too much cash' );
$same( true, is_wp_error( Parcels::create( $id, array( 'point' => '' ) + $box ) ), 'no locker' );
$same( array(), $sent, 'nothing was sent for a wrong form' );
$queue = array( $answer( array( 'access_token' => 't', 'expires_in' => 3600 ) ), $answer( array( 'message' => 'bad locker' ), 400 ) );
$fail  = Parcels::create( $id, $box );
$same( 'refused', $fail->get_error_code(), 'a clear no' );
$same( array(), Parcels::of( wc_get_order( $id ) ), 'the order is free after a clear no' );
$queue = array( $answer( array( 'id' => '1', 'parcels' => array( array( 'id' => '900001' ) ) ) ) );
$same( true, Parcels::create( $id, $box ), 'parcel is made' );
$body = end( $sent )[1];
$same( array( 'cod', '23.50', '77', '+359880000001' ), array( $body['paymentMode'], $body['amountToBeCollected'], $body['destination']['locationId'], $body['destination']['contactNumber'] ), 'what BOX NOW got' );
$sent = array();
$same( true, is_wp_error( Parcels::create( $id, $box ) ), 'no second parcel' );
$same( array(), $sent, 'no second request' );

// Following it.
$queue = array( $answer( array( 'data' => array( array( 'state' => 'final-destination', 'events' => array( array( 'type' => 'final-destination', 'createTime' => '2026-01-01T10:00:00Z', 'locationDisplayName' => 'Locker 77' ) ) ) ) ) ) );
Parcels::track_all();
$parcel = Parcels::of( wc_get_order( $id ) );
$same( array( Status::WAITING, 'Locker 77' ), array( $parcel['state'], $parcel['place'] ), 'tracked' );
$queue = array( $answer( 'oops', 500 ) );
Parcels::track( wc_get_order( $id ) );
$same( Status::WAITING, Parcels::of( wc_get_order( $id ) )['state'], 'an error keeps the last state' );
$same( true, is_wp_error( Parcels::cancel( wc_get_order( $id ) ) ), 'a parcel on the road cannot be cancelled' );

// No clear answer: the order stays closed until a person decides.
$id2   = ChatOrders::create( $form( array( 'counts' => array( 1 ), 'source' => 'facebook' ) ) );
$speed = array( 'courier' => 'speedy', 'way' => 'address', 'city' => 'гр. Пловдив', 'postcode' => '4000', 'address' => 'ул. Примерна 5', 'cod' => '0' ) + $box;
$towns = array( 'sites' => array( array( 'id' => 11, 'name' => 'ПЛОВДИВ', 'postCode' => '4000' ), array( 'id' => 12, 'name' => 'ПЛОВДИВЦИ', 'postCode' => '4999' ) ) );
$queue = array( $answer( $towns ), new WP_Error( 'http', 'timeout' ) );
$same( 'unclear', Parcels::create( $id2, $speed )->get_error_code(), 'timeout is unclear' );
$same( 11, end( $sent )[1]['recipient']['address']['siteId'], 'the right town' );
$same( false, isset( end( $sent )[1]['service']['additionalServices'] ), 'no cash on delivery' );
$sent = array();
$same( true, is_wp_error( Parcels::create( $id2, $speed ) ), 'unclear is not repeated' );
$same( array(), $sent, 'nothing sent again' );
Parcels::forget( wc_get_order( $id2 ) );
$queue = array( $answer( $towns ), $answer( array( 'error' => array( 'message' => 'wrong service' ) ) ) );
$same( 'refused', Parcels::create( $id2, $speed )->get_error_code(), 'Speedy error with HTTP 200' );
$queue = array( $answer( $towns ), $answer( array( 'id' => '61000000001' ) ) );
$same( true, Parcels::create( $id2, $speed ), 'Speedy parcel' );
$queue = array( $answer( array() ) );
$same( true, Parcels::cancel( wc_get_order( $id2 ) ), 'cancelled' );
$same( array(), Parcels::of( wc_get_order( $id2 ) ), 'free after cancel' );

// Pigeon gives the label only once.
$pdf   = '%PDF-1.4 test';
$queue = array( $answer( array( 'data' => array( 'reference_number' => 'PX12345', 'label_pdf' => base64_encode( $pdf ) ) ) ) );
$same( true, Parcels::create( $id2, array( 'courier' => 'pigeon', 'cod' => '5' ) + $box ), 'Pigeon parcel' );
$same( 5, (int) end( $sent )[1]['service_codes']['cod_amount'], 'Pigeon cash' );
$same( $pdf, Parcels::label( wc_get_order( $id2 ) ), 'saved label' );

// A finished or cancelled order gets no parcel.
$id3 = ChatOrders::create( $form( array( 'counts' => array( 1 ), 'payment' => 'bank' ) ) );
$same( 'on-hold', wc_get_order( $id3 )->get_status(), 'bank transfer waits' );
wc_get_order( $id3 )->update_status( 'cancelled' );
$same( true, is_wp_error( Parcels::create( $id3, $box ) ), 'cancelled order' );

// The lists.
$find = function ( $tab ) {
	$tabs = new ReflectionMethod( 'ShopDesk\Desk', 'tabs' );
	$tabs->setAccessible( true );
	return array_map( function ( $o ) { return $o->get_id(); }, wc_get_orders( $tabs->invoke( null )[ $tab ][1] + array( 'limit' => 50, 'type' => 'shop_order' ) ) );
};
$id4 = ChatOrders::create( $form( array( 'counts' => array( 1 ) ) ) );
$same( true, in_array( $id4, $find( 'ship' ), true ) && ! in_array( $id, $find( 'ship' ), true ), 'list: to ship' );
$same( true, in_array( $id, $find( 'road' ), true ) && ! in_array( $id4, $find( 'road' ), true ), 'list: with the courier' );

// Secrets: empty keeps, the box deletes.
$kept = Settings::sanitize( array( 'boxnow' => array( 'client_id' => 'new', 'client_secret' => '' ) ) );
$same( array( 'new', 'secret' ), array( $kept['boxnow']['client_id'], $kept['boxnow']['client_secret'] ), 'secret is kept' );
$same( '', Settings::sanitize( array( 'boxnow' => array( 'client_secret_clear' => 1 ) ) )['boxnow']['client_secret'], 'secret is deleted' );
$same( array(), $queue, 'every fake answer was used' );

update_option( Settings::OPTION, $old_settings ? $old_settings : array() );
echo 'OK: ' . (int) $sd_checks . ' checks, ' . ( Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled() ? 'new' : 'old' ) . " order tables\n";
