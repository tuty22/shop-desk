<?php
namespace ShopDesk;

defined( 'ABSPATH' ) || exit;

/** Turns an agreement in a chat into a normal WooCommerce order. */
final class ChatOrders {
	const SOURCE = '_shop_desk_source';

	public static function sources(): array {
		return array(
			'facebook'  => 'Facebook',
			'instagram' => 'Instagram',
			'phone'     => __( 'Phone', 'shop-desk' ),
			'other'     => __( 'Other', 'shop-desk' ),
		);
	}

	/** Where the order came from, for the lists. */
	public static function source( \WC_Order $order ): string {
		$own = (string) $order->get_meta( self::SOURCE );
		if ( isset( self::sources()[ $own ] ) ) {
			return self::sources()[ $own ];
		}
		$from = strtolower( $order->get_meta( '_wc_order_attribution_utm_source' ) . ' ' . $order->get_meta( '_wc_order_attribution_referrer' ) );
		if ( preg_match( '/instagram|\big\b/', $from ) ) {
			return __( 'Website, from Instagram', 'shop-desk' );
		}
		if ( preg_match( '/facebook|\bfb\b/', $from ) ) {
			return __( 'Website, from Facebook', 'shop-desk' );
		}
		return __( 'Website', 'shop-desk' );
	}

	/** @return int|\WP_Error The new order's ID. */
	public static function create( array $input ) {
		$no     = function ( string $why ) {
			return new \WP_Error( 'refused', $why );
		};
		$text   = function ( string $key ) use ( $input ) {
			return sanitize_text_field( (string) ( $input[ $key ] ?? '' ) );
		};
		$source = $text( 'source' );
		$phone  = Courier::phone( $text( 'phone' ) );
		$name   = $text( 'name' );
		$form   = sanitize_key( $text( 'form' ) );
		$price  = str_replace( ',', '.', $text( 'shipping' ) );
		if ( ! isset( self::sources()[ $source ] ) || strlen( $form ) < 16 ) {
			return $no( __( 'Choose where the order came from.', 'shop-desk' ) );
		}
		if ( mb_strlen( $name ) < 3 || '' === $phone ) {
			return $no( __( 'Check the customer\'s name and phone.', 'shop-desk' ) );
		}
		if ( '' !== $text( 'email' ) && ! is_email( $text( 'email' ) ) ) {
			return $no( __( 'The e-mail is not correct.', 'shop-desk' ) );
		}
		if ( '' !== $price && ( ! is_numeric( $price ) || $price < 0 ) ) {
			return $no( __( 'The delivery price is not correct.', 'shop-desk' ) );
		}
		$lines = array();
		foreach ( (array) ( $input['products'] ?? array() ) as $i => $id ) {
			if ( ! absint( $id ) ) {
				continue;
			}
			$product = wc_get_product( absint( $id ) );
			$count   = absint( $input['counts'][ $i ] ?? 0 );
			if ( ! $product || $count < 1 || $product->is_type( array( 'variable', 'grouped', 'external' ) ) || ! $product->is_purchasable() ) {
				return $no( __( 'One of the products cannot be ordered. For a product with options, choose the exact option.', 'shop-desk' ) );
			}
			$key           = $product->get_id();
			$lines[ $key ] = array( $product, $count + ( $lines[ $key ][1] ?? 0 ) );
		}
		if ( ! $lines ) {
			return $no( __( 'Choose at least one product.', 'shop-desk' ) );
		}
		foreach ( $lines as $line ) {
			if ( ! $line[0]->is_in_stock() || ! $line[0]->has_enough_stock( $line[1] ) ) {
				/* translators: %s: product name. */
				return $no( sprintf( __( 'Not enough in stock: %s', 'shop-desk' ), $line[0]->get_name() ) );
			}
		}
		// A second click on the button sends the same form again.
		if ( ! Parcels::claim( 'form_' . $form ) ) {
			return $no( __( 'This order was already made. Look at the list.', 'shop-desk' ) );
		}

		$order = wc_create_order( array( 'created_via' => 'shop-desk' ) );
		if ( is_wp_error( $order ) ) {
			Parcels::release( 'form_' . $form );
			return $order;
		}
		$words   = preg_split( '/\s+/u', $name, 2 );
		$address = array(
			'first_name' => $words[0],
			'last_name'  => $words[1] ?? '',
			'phone'      => $phone,
			'city'       => $text( 'city' ),
			'postcode'   => $text( 'postcode' ),
			'address_1'  => $text( 'address' ),
			'country'    => 'BG',
		);
		$order->set_address( $address, 'shipping' );
		$order->set_address( $address + array( 'email' => sanitize_email( $text( 'email' ) ) ), 'billing' );
		foreach ( $lines as $line ) {
			$order->add_product( $line[0], $line[1] );
		}
		if ( '' !== $price && $price > 0 ) {
			$item = new \WC_Order_Item_Shipping();
			$item->set_method_title( __( 'Delivery', 'shop-desk' ) );
			$item->set_total( $price );
			$order->add_item( $item );
		}
		$cash = 'bank' !== $text( 'payment' );
		$order->set_payment_method( $cash ? 'cod' : 'bacs' );
		$order->set_payment_method_title( $cash ? __( 'Cash on delivery', 'shop-desk' ) : __( 'Bank transfer', 'shop-desk' ) );
		$order->update_meta_data( self::SOURCE, $source );
		$order->set_customer_note( sanitize_textarea_field( (string) ( $input['note'] ?? '' ) ) );
		$order->calculate_totals();
		$order->set_status( $cash ? 'processing' : 'on-hold' ); // Reduces the stock and sends WooCommerce's usual e-mails.
		$order->save();
		return $order->get_id();
	}
}
