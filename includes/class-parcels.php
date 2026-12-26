<?php
namespace ShopDesk;

defined( 'ABSPATH' ) || exit;

/** The parcel of an order: made once, then followed until it is delivered or back. */
final class Parcels {
	const HOOK  = 'shop_desk_track';
	const META  = '_shop_desk_parcel';
	const STATE = '_shop_desk_state'; // Copy of the state, for the lists.
	const TRIES = '_shop_desk_tries';
	const BATCH = 25;

	public static function hooks(): void {
		add_action( self::HOOK, array( __CLASS__, 'track_all' ) );
		add_action(
			'admin_init',
			function () {
				if ( ! wp_next_scheduled( self::HOOK ) ) {
					wp_schedule_event( time() + 300, 'hourly', self::HOOK );
				}
			}
		);
	}

	/** @return Courier[] By id. */
	public static function couriers(): array {
		$all = array();
		foreach ( (array) apply_filters( 'shop_desk_couriers', array( new Boxnow(), new Speedy(), new Pigeon(), new Sameday() ) ) as $courier ) {
			if ( $courier instanceof Courier ) {
				$all[ $courier->id() ] = $courier;
			}
		}
		return $all;
	}

	/** @return array Empty when the order has no parcel. */
	public static function of( \WC_Order $order ): array {
		$parcel = $order->get_meta( self::META );
		return is_array( $parcel ) ? $parcel : array();
	}

	private static function save( \WC_Order $order, array $parcel ): void {
		$order->update_meta_data( self::META, $parcel );
		$order->update_meta_data( self::STATE, $parcel['state'] );
		$order->save();
	}

	private static function drop( \WC_Order $order ): void {
		$order->delete_meta_data( self::META );
		$order->delete_meta_data( self::STATE );
		$order->save();
	}

	/** Only one request can hold a name: the database refuses the second row. */
	public static function claim( string $name ): bool {
		global $wpdb;
		$done = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", 'shop_desk_busy_' . $name, (string) time() ) ); // phpcs:ignore WordPress.DB
		return 1 === (int) $done;
	}

	public static function release( string $name ): void {
		global $wpdb;
		$wpdb->delete( $wpdb->options, array( 'option_name' => 'shop_desk_busy_' . $name ) ); // phpcs:ignore WordPress.DB
	}

	/** What the form shows first. The person can change it. */
	public static function defaults( \WC_Order $order ): array {
		$weight = 0.0;
		foreach ( $order->get_items() as $item ) {
			$product = $item->get_product();
			$weight += $product ? (float) wc_get_weight( (float) $product->get_weight(), 'kg' ) * $item->get_quantity() : 0;
		}
		$name = trim( $order->get_shipping_first_name() . ' ' . $order->get_shipping_last_name() );
		$ship = '' !== trim( $order->get_shipping_address_1() ) ? 'shipping' : 'billing';
		$read = function ( string $field ) use ( $order, $ship ) {
			return trim( (string) $order->{"get_{$ship}_{$field}"}() );
		};
		$data = array(
			'courier'  => '',
			'way'      => '',
			'point'    => '',
			'name'     => '' !== $name ? $name : trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() ),
			'phone'    => (string) ( $order->get_shipping_phone() ? $order->get_shipping_phone() : $order->get_billing_phone() ),
			'email'    => (string) $order->get_billing_email(),
			'city'     => $read( 'city' ),
			'postcode' => $read( 'postcode' ),
			'address'  => trim( $read( 'address_1' ) . ' ' . $read( 'address_2' ) ),
			'weight'   => $weight > 0 ? round( $weight, 2 ) : 1,
			'cod'      => 'cod' === $order->get_payment_method() ? self::due( $order ) : 0.0,
			'payer'    => Settings::payer(),
		);
		$locker = trim( (string) $order->get_meta( '_boxnow_locker_id' ) ); // Written by the courier's own checkout plugin.
		if ( '' !== $locker ) {
			$data = array_merge(
				$data,
				array(
					'courier' => 'boxnow',
					'way'     => 'locker',
					'point'   => $locker,
				)
			);
		}
		return (array) apply_filters( 'shop_desk_parcel_defaults', $data, $order );
	}

	/** The order's total without what was already given back. */
	public static function due( \WC_Order $order ): float {
		return max( 0.0, round( (float) $order->get_total() - (float) $order->get_total_refunded(), 2 ) );
	}

	/** @return array|\WP_Error The checked parcel, ready for the courier. */
	public static function check( \WC_Order $order, array $input ) {
		$text = function ( string $key, int $length = 100 ) use ( $input ) {
			return mb_substr( sanitize_text_field( (string) ( $input[ $key ] ?? '' ) ), 0, $length );
		};
		$number  = function ( string $key ) use ( $text ) {
			$value = str_replace( ',', '.', $text( $key ) );
			return is_numeric( $value ) ? (float) $value : -1.0;
		};
		$no      = function ( string $why ) {
			return new \WP_Error( 'refused', $why );
		};
		$courier = self::couriers()[ $text( 'courier' ) ] ?? null;
		if ( ! $courier || ! $courier->can_create() ) {
			return $no( __( 'Choose a courier that is set up.', 'shop-desk' ) );
		}
		$parcel = array(
			'courier'  => $courier->id(),
			'way'      => $text( 'way' ),
			'point'    => $text( 'point', 20 ),
			'name'     => $text( 'name' ),
			'phone'    => Courier::phone( $text( 'phone' ) ),
			'email'    => sanitize_email( $text( 'email' ) ),
			'city'     => $text( 'city' ),
			'postcode' => $text( 'postcode', 10 ),
			'address'  => $text( 'address', 200 ),
			'weight'   => $number( 'weight' ),
			'cod'      => round( $number( 'cod' ), 2 ),
			'value'    => self::due( $order ),
			'payer'    => 'receiver' === $text( 'payer' ) ? 'receiver' : 'sender',
			/* translators: %s: order number. */
			'contents' => sprintf( __( 'Order %s', 'shop-desk' ), $order->get_order_number() ),
		);
		if ( in_array( $order->get_status(), array( 'cancelled', 'refunded', 'failed', 'trash' ), true ) ) {
			return $no( __( 'This order is cancelled, refunded or failed.', 'shop-desk' ) );
		}
		if ( ! in_array( $parcel['way'], $courier->ways(), true ) ) {
			/* translators: %s: courier. */
			return $no( sprintf( __( '%s does not deliver this way here.', 'shop-desk' ), $courier->name() ) );
		}
		if ( 'address' === $parcel['way'] ? mb_strlen( $parcel['address'] ) < 5 || '' === $parcel['city'] : ! preg_match( '/^\d+$/', $parcel['point'] ) ) {
			return $no( 'address' === $parcel['way'] ? __( 'Fill in the town and the address.', 'shop-desk' ) : __( 'Fill in the number of the office or locker.', 'shop-desk' ) );
		}
		if ( mb_strlen( $parcel['name'] ) < 3 || '' === $parcel['phone'] ) {
			return $no( __( 'Check the customer\'s name and phone.', 'shop-desk' ) );
		}
		if ( $parcel['weight'] <= 0 || $parcel['weight'] > 50 ) {
			return $no( __( 'The weight must be between 0 and 50 kg.', 'shop-desk' ) );
		}
		if ( $parcel['cod'] < 0 || $parcel['cod'] > $parcel['value'] ) {
			return $no( __( 'The cash on delivery cannot be more than the order.', 'shop-desk' ) );
		}
		if ( 'EUR' !== $order->get_currency() ) {
			return $no( __( 'The couriers work in euro, but this order is in another currency.', 'shop-desk' ) );
		}
		return $parcel;
	}

	/** Makes one real parcel. @return true|\WP_Error */
	public static function create( int $order_id, array $input ) {
		$busy = new \WP_Error( 'refused', __( 'This order already has a parcel, or one is being made right now.', 'shop-desk' ) );
		if ( ! self::claim( 'order_' . $order_id ) ) {
			return $busy;
		}
		$order = wc_get_order( $order_id ); // Read after the claim, so a parcel made a second ago is seen.
		if ( ! $order instanceof \WC_Order || self::of( $order ) ) {
			self::release( 'order_' . $order_id );
			return $busy;
		}
		$parcel = self::check( $order, $input );
		if ( is_wp_error( $parcel ) ) {
			self::release( 'order_' . $order_id );
			return $parcel;
		}
		// The same reference until the parcel is cancelled: the courier can then notice a repeated request.
		$tries               = (int) $order->get_meta( self::TRIES );
		$parcel['reference'] = $order->get_order_number() . ( $tries ? '-' . ( $tries + 1 ) : '' );
		$record              = array(
			'courier'   => $parcel['courier'],
			'number'    => '',
			'reference' => $parcel['reference'],
			'state'     => Status::UNCLEAR,
			'cod'       => $parcel['cod'],
			'at'        => '',
			'place'     => '',
			'made'      => time(),
			'checked'   => 0,
			'error'     => '',
		);
		// Saved before the request: if the server stops half-way, nobody makes a second parcel by accident.
		self::save( $order, $record );
		$courier = self::couriers()[ $parcel['courier'] ];
		$answer  = $courier->create( $parcel );

		if ( is_wp_error( $answer ) ) {
			if ( 'refused' === $answer->get_error_code() ) {
				self::drop( $order );
			} else {
				$record['error'] = $answer->get_error_message();
				self::save( $order, $record );
			}
			self::release( 'order_' . $order_id );
			return $answer;
		}
		$record['number'] = $answer['number'];
		$record['state']  = Status::CREATED;
		self::save( $order, $record );
		if ( ! empty( $answer['pdf'] ) ) {
			update_option( 'shop_desk_label_' . $order_id, base64_encode( $answer['pdf'] ), false ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
		}
		/* translators: 1: courier, 2: parcel number. */
		$order->add_order_note( sprintf( __( 'Parcel made: %1$s %2$s', 'shop-desk' ), $courier->name(), $answer['number'] ), 0, true );
		self::release( 'order_' . $order_id );
		return true;
	}

	/** Follows a parcel that was made somewhere else. @return true|\WP_Error */
	public static function attach( \WC_Order $order, string $courier_id, string $number ) {
		$number = (string) preg_replace( '/[^A-Za-z0-9-]/', '', $number );
		if ( ! isset( self::couriers()[ $courier_id ] ) || strlen( $number ) < 5 ) {
			return new \WP_Error( 'refused', __( 'Choose the courier and write the parcel number.', 'shop-desk' ) );
		}
		$old = self::of( $order );
		if ( $old && Status::UNCLEAR !== $old['state'] ) {
			return new \WP_Error( 'refused', __( 'This order already has a parcel, or one is being made right now.', 'shop-desk' ) );
		}
		self::save(
			$order,
			array(
				'courier'   => $courier_id,
				'number'    => $number,
				'reference' => '',
				'state'     => Status::CREATED,
				'cod'       => (float) ( $old['cod'] ?? ( 'cod' === $order->get_payment_method() ? self::due( $order ) : 0 ) ),
				'at'        => '',
				'place'     => '',
				'made'      => time(),
				'checked'   => 0,
				'error'     => '',
			)
		);
		self::release( 'order_' . $order->get_id() );
		self::track( $order );
		return true;
	}

	/** Cancels with the courier first; only then the order is free for a new parcel. @return true|\WP_Error */
	public static function cancel( \WC_Order $order ) {
		$parcel  = self::of( $order );
		$courier = self::couriers()[ $parcel['courier'] ?? '' ] ?? null;
		if ( ! $courier || empty( $parcel['number'] ) || Status::CREATED !== $parcel['state'] ) {
			return new \WP_Error( 'refused', __( 'Only a parcel that is not handed over can be cancelled.', 'shop-desk' ) );
		}
		$answer = $courier->cancel( $parcel['number'] );
		if ( is_wp_error( $answer ) ) {
			return $answer;
		}
		self::free( $order, $courier->name() . ' ' . $parcel['number'] );
		return true;
	}

	/** Stops following a parcel. Nothing is sent to the courier. */
	public static function forget( \WC_Order $order ): void {
		$parcel = self::of( $order );
		self::free( $order, trim( ( $parcel['courier'] ?? '' ) . ' ' . ( $parcel['number'] ?? '' ) ) );
	}

	private static function free( \WC_Order $order, string $what ): void {
		$order->update_meta_data( self::TRIES, (int) $order->get_meta( self::TRIES ) + 1 );
		self::drop( $order );
		delete_option( 'shop_desk_label_' . $order->get_id() );
		self::release( 'order_' . $order->get_id() );
		/* translators: %s: courier and parcel number. */
		$order->add_order_note( sprintf( __( 'Parcel removed from the order: %s', 'shop-desk' ), $what ), 0, true );
	}

	/** @return string|\WP_Error PDF bytes. */
	public static function label( \WC_Order $order ) {
		$parcel  = self::of( $order );
		$courier = self::couriers()[ $parcel['courier'] ?? '' ] ?? null;
		if ( ! $courier || empty( $parcel['number'] ) ) {
			return new \WP_Error( 'refused', __( 'This order has no parcel.', 'shop-desk' ) );
		}
		$saved = base64_decode( (string) get_option( 'shop_desk_label_' . $order->get_id(), '' ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
		return $saved ? $saved : $courier->label( $parcel['number'] );
	}

	/** Asks the courier where the parcel is. The order's own status is never changed. */
	public static function track( \WC_Order $order ): void {
		$parcel  = self::of( $order );
		$courier = self::couriers()[ $parcel['courier'] ?? '' ] ?? null;
		if ( ! $courier || empty( $parcel['number'] ) || ! $courier->can_track() ) {
			return;
		}
		$answer            = $courier->track( $parcel['number'] );
		$parcel['checked'] = time();
		if ( is_wp_error( $answer ) ) {
			$parcel['error'] = $answer->get_error_message(); // The last known state stays.
			self::save( $order, $parcel );
			return;
		}
		$before          = $parcel['state'];
		$parcel['error'] = '';
		$parcel['state'] = $answer['state'];
		$parcel['at']    = sanitize_text_field( $answer['at'] );
		$parcel['place'] = sanitize_text_field( $answer['place'] );
		self::save( $order, $parcel );
		if ( $before !== $parcel['state'] ) {
			$order->add_order_note( $courier->name() . ' ' . $parcel['number'] . ': ' . Status::label( $parcel['state'] ) );
			if ( in_array( $parcel['state'], Status::FINAL, true ) ) {
				delete_option( 'shop_desk_label_' . $order->get_id() );
			}
			do_action( 'shop_desk_parcel_changed', $order, $parcel, $before );
		}
	}

	/** Every hour: the parcels that were not checked for the longest time. */
	public static function track_all(): void {
		$orders = self::find( array( Status::CREATED, Status::MOVING, Status::WAITING, Status::REFUSED, Status::EXPIRED, Status::RETURNING ), 400 );
		usort(
			$orders,
			function ( $a, $b ) {
				return ( self::of( $a )['checked'] ?? 0 ) <=> ( self::of( $b )['checked'] ?? 0 );
			}
		);
		$end = time() + 45;
		foreach ( array_slice( $orders, 0, self::BATCH ) as $order ) {
			if ( time() > $end ) {
				break;
			}
			self::track( $order );
		}
		update_option( 'shop_desk_last_run', time(), false );
	}

	/** @return \WC_Order[] */
	private static function find( array $states, int $limit ): array {
		return wc_get_orders(
			array(
				'type'         => 'shop_order',
				'limit'        => $limit,
				'meta_key'     => self::STATE, // phpcs:ignore WordPress.DB.SlowDBQuery
				'meta_value'   => $states, // phpcs:ignore WordPress.DB.SlowDBQuery
				'meta_compare' => 'IN',
			)
		);
	}
}
