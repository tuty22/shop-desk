<?php
namespace ShopDesk;

defined( 'ABSPATH' ) || exit;

final class Boxnow extends Courier {
	const API = 'https://api-production.boxnow.bg/api/v1/';

	public function id(): string {
		return 'boxnow'; }
	public function name(): string {
		return 'BOX NOW'; }
	public function ways(): array {
		return array( 'locker' ); }
	public function can_track(): bool {
		return true; } // Tracking is public.
	public function can_create(): bool {
		return $this->filled( array( 'client_id', 'client_secret', 'origin', 'phone', 'email' ) ); }

	private function headers() {
		$token = get_transient( 'shop_desk_token_boxnow' );
		if ( ! $token ) {
			$answer = Http::send(
				'POST',
				self::API . 'auth-sessions',
				array(),
				array(
					'grant_type'    => 'client_credentials',
					'client_id'     => $this->setting( 'client_id' ),
					'client_secret' => $this->setting( 'client_secret' ),
				)
			);
			// No parcel was asked for yet, so a failed sign-in is always a plain "no".
			if ( is_wp_error( $answer ) || empty( $answer['access_token'] ) ) {
				return new \WP_Error( 'refused', __( 'BOX NOW did not accept the keys.', 'shop-desk' ) . ( is_wp_error( $answer ) ? ' ' . $answer->get_error_message() : '' ) );
			}
			$token = (string) $answer['access_token'];
			set_transient( 'shop_desk_token_boxnow', $token, max( 60, (int) ( $answer['expires_in'] ?? 3600 ) - 120 ) );
		}
		return array( 'Authorization' => 'Bearer ' . $token );
	}

	private function call( string $method, string $path, $body = null, bool $raw = false ) {
		$headers = $this->headers();
		if ( is_wp_error( $headers ) ) {
			return $headers;
		}
		$answer = Http::send( $method, self::API . $path, $headers, $body, $raw );
		if ( is_wp_error( $answer ) && 401 === ( $answer->get_error_data()['http'] ?? 0 ) ) {
			delete_transient( 'shop_desk_token_boxnow' );
		}
		return $answer;
	}

	public function create( array $parcel ) {
		$money  = function ( $sum ) {
			return number_format( (float) $sum, 2, '.', '' );
		};
		$answer = $this->call(
			'POST',
			'delivery-requests',
			array(
				'orderNumber'         => $parcel['reference'],
				'invoiceValue'        => $money( $parcel['value'] ),
				'paymentMode'         => $parcel['cod'] > 0 ? 'cod' : 'prepaid',
				'amountToBeCollected' => $money( $parcel['cod'] ),
				'allowReturn'         => true,
				'origin'              => array(
					'contactNumber' => self::phone( $this->setting( 'phone' ) ),
					'contactEmail'  => $this->setting( 'email' ),
					'locationId'    => $this->setting( 'origin' ),
				),
				'destination'         => array(
					'contactNumber' => $parcel['phone'],
					'contactEmail'  => $parcel['email'],
					'contactName'   => $parcel['name'],
					'locationId'    => $parcel['point'],
				),
				'items'               => array(
					array(
						'value'           => $money( $parcel['value'] ),
						'weight'          => $parcel['weight'],
						'compartmentSize' => 1,
					),
				),
			)
		);
		return is_wp_error( $answer ) ? $answer : self::made( $answer['parcels'][0]['id'] ?? '' );
	}

	public function cancel( string $number ) {
		$answer = $this->call( 'POST', 'parcels/' . rawurlencode( $number ) . ':cancel', null, true );
		return is_wp_error( $answer ) ? $answer : true;
	}

	public function label( string $number ) {
		return self::pdf( $this->call( 'GET', 'parcels/' . rawurlencode( $number ) . '/label.pdf', null, true ) );
	}

	public function track( string $number ) {
		$answer = Http::send( 'POST', self::API . 'parcels:track', array(), array( 'parcelId' => $number ) );
		if ( is_wp_error( $answer ) ) {
			return $answer;
		}
		$parcel = $answer['data'][0] ?? null;
		return is_array( $parcel ) && ! empty( $parcel['state'] ) ? self::read( $parcel ) : new \WP_Error( 'refused', __( 'The courier does not know this number.', 'shop-desk' ) );
	}

	public static function read( array $parcel ): array {
		$map    = array(
			'new'                   => Status::CREATED,
			'wait-for-load'         => Status::CREATED,
			'accepted-to-locker'    => Status::MOVING,
			'in-depot'              => Status::MOVING,
			'in-transit'            => Status::MOVING,
			'in-delivery'           => Status::MOVING,
			'final-destination'     => Status::WAITING,
			'in-final-destination'  => Status::WAITING,
			'delivered'             => Status::DELIVERED,
			'expired'               => Status::EXPIRED,
			'expired-return'        => Status::RETURNING,
			'accepted-for-return'   => Status::RETURNING,
			'returned'              => Status::RETURNED,
			'returned-to-sender'    => Status::RETURNED,
			'canceled'              => Status::CANCELLED,
			'cancelled'             => Status::CANCELLED,
			'lost'                  => Status::LOST,
			'missing'               => Status::LOST,
		);
		$events = is_array( $parcel['events'] ?? null ) ? array_values( array_filter( $parcel['events'], 'is_array' ) ) : array();
		$state  = $map[ (string) $parcel['state'] ] ?? Status::MOVING;
		$back   = false;
		foreach ( $events as $event ) {
			$type = (string) ( $event['type'] ?? '' );
			if ( 'expired' === $type ) {
				$back = true;
			} elseif ( $back && 'delivered' === $type ) {
				$state = Status::RETURNED; // After the pickup time is over, "delivered" means the sender took it back.
			}
		}
		if ( $back && in_array( $state, array( Status::MOVING, Status::WAITING ), true ) ) {
			$state = Status::RETURNING;
		}
		$last = $events ? end( $events ) : array();
		return array(
			'state' => $state,
			'at'    => (string) ( $last['createTime'] ?? '' ),
			'place' => (string) ( $last['locationDisplayName'] ?? '' ),
		);
	}
}
