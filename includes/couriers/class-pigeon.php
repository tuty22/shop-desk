<?php
namespace ShopDesk;

defined( 'ABSPATH' ) || exit;

final class Pigeon extends Courier {
	const API = 'https://api.pigeonexpress.com/v1/';

	public function id(): string {
		return 'pigeon'; }
	public function name(): string {
		return 'Pigeon Express'; }
	public function ways(): array {
		return array( 'locker', 'office' ); }
	public function can_track(): bool {
		return $this->filled( array( 'key', 'secret' ) ); }
	public function can_create(): bool {
		return $this->filled( array( 'key', 'secret', 'office' ) ); }

	private function call( string $method, string $path, $body = null ) {
		return Http::send(
			$method,
			self::API . $path,
			array(
				'X-API-Key'    => $this->setting( 'key' ),
				'X-API-Secret' => $this->setting( 'secret' ),
			),
			$body
		);
	}

	public function create( array $parcel ) {
		$body = array(
			'pickup_type'        => 'office',
			'pickup_office_id'   => (int) $this->setting( 'office' ),
			'delivery_type'      => $parcel['way'],
			'delivery_office_id' => (int) $parcel['point'],
			'receiver_name'      => $parcel['name'],
			'receiver_phone'     => ltrim( $parcel['phone'], '+' ),
			'service_type'       => 'standard',
			'service_codes'      => $parcel['cod'] > 0 ? array( 'cod_amount' => round( $parcel['cod'], 2 ) ) : (object) array(),
			'who_pays'           => $parcel['payer'],
			'packages'           => array(
				array(
					'weight'      => $parcel['weight'],
					'width'       => 20,
					'length'      => 20,
					'height'      => 10,
					'description' => $parcel['contents'],
				),
			),
			'inventory_items'    => array(
				array(
					'description' => $parcel['contents'],
					'quantity'    => 1,
				),
			),
			'note'               => $parcel['reference'],
		);
		if ( '' !== $parcel['email'] ) {
			$body['receiver_email'] = $parcel['email'];
		}
		$answer = $this->call( 'POST', 'shipments', $body );
		if ( is_wp_error( $answer ) ) {
			return $answer;
		}
		$made = self::made( $answer['data']['reference_number'] ?? '' );
		// The label comes only once, with this answer.
		$pdf = base64_decode( (string) ( $answer['data']['label_pdf'] ?? '' ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
		if ( is_array( $made ) && $pdf && 0 === strpos( $pdf, '%PDF' ) ) {
			$made['pdf'] = $pdf;
		}
		return $made;
	}

	public function cancel( string $number ) {
		$answer = $this->call( 'POST', 'shipments/' . rawurlencode( $number ) . '/cancel', (object) array() );
		return is_wp_error( $answer ) ? $answer : true;
	}

	public function track( string $number ) {
		$answer = $this->call( 'GET', 'shipments/' . rawurlencode( $number ) . '/track' );
		if ( is_wp_error( $answer ) ) {
			return $answer;
		}
		return self::read( (array) ( $answer['data'] ?? $answer ) );
	}

	public static function read( array $data ): array {
		$events = $data['tracking'] ?? $data['history'] ?? array();
		$events = is_array( $events ) ? $events : array();
		if ( ! $events && ! empty( $data['status_code'] ) ) {
			$events = array( $data );
		}
		$state = Status::CREATED;
		$at    = '';
		$place = '';
		foreach ( $events as $event ) {
			if ( ! is_array( $event ) ) {
				continue;
			}
			$state  = self::state( (string) ( $event['status_code'] ?? $event['code'] ?? '' ), $state );
			$at     = (string) ( $event['created_at'] ?? $event['date'] ?? $at );
			$office = $event['office'] ?? '';
			$office = is_array( $office ) ? ( $office['name'] ?? '' ) : $office;
			$place  = '' !== (string) $office ? (string) $office : $place;
		}
		return compact( 'state', 'at', 'place' );
	}

	private static function state( string $code, string $current ): string {
		if ( '' === $code ) {
			return $current;
		}
		$rules = array(
			Status::RETURNED  => '/^(shipment_)?returned(_to_sender)?$|delivered_to_sender/',
			Status::RETURNING => '/return/',
			Status::REFUSED   => '/refus|redirection_rejected/',
			Status::EXPIRED   => '/expired|abandoned/',
			Status::LOST      => '/lost/',
			Status::CANCELLED => '/cancel|annulled/',
			Status::WAITING   => '/delivered_to_(office|locker)|left_in_locker|ready_for_pickup/',
			Status::DELIVERED => '/^(shipment_)?delivered(_to_(recipient|address))?$|picked_up_by_recipient|^completed$/',
			Status::CREATED   => '/created|registered|^pending/',
		);
		foreach ( $rules as $state => $rule ) {
			if ( preg_match( $rule, strtolower( $code ) ) ) {
				return $state;
			}
		}
		return Status::MOVING;
	}
}
