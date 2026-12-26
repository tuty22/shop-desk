<?php
namespace ShopDesk;

defined( 'ABSPATH' ) || exit;

/** Tracking only for now. */
final class Sameday extends Courier {
	const API = 'https://api.sameday.bg/api/';

	public function id(): string {
		return 'sameday'; }
	public function name(): string {
		return 'Sameday'; }
	public function can_track(): bool {
		return $this->filled( array( 'user', 'password' ) ); }

	public function track( string $number ) {
		$token = get_transient( 'shop_desk_token_sameday' );
		if ( ! $token ) {
			$answer = Http::send(
				'POST',
				self::API . 'authenticate',
				array(
					'X-Auth-Username' => $this->setting( 'user' ),
					'X-Auth-Password' => $this->setting( 'password' ),
				)
			);
			if ( is_wp_error( $answer ) || empty( $answer['token'] ) ) {
				return new \WP_Error( 'refused', __( 'Sameday did not accept the user or the password.', 'shop-desk' ) );
			}
			$token = (string) $answer['token'];
			set_transient( 'shop_desk_token_sameday', $token, 50 * MINUTE_IN_SECONDS );
		}
		$answer = Http::send( 'GET', self::API . 'client/awb/' . rawurlencode( $number ) . '/status', array( 'X-AUTH-TOKEN' => $token ) );
		if ( is_wp_error( $answer ) ) {
			if ( 401 === ( $answer->get_error_data()['http'] ?? 0 ) ) {
				delete_transient( 'shop_desk_token_sameday' );
			}
			return $answer;
		}
		$events = $answer['expeditionHistory'] ?? $answer['awbHistory'] ?? array();
		return $events && is_array( $events ) ? self::read( $events ) : new \WP_Error( 'refused', __( 'The courier does not know this number.', 'shop-desk' ) );
	}

	public static function read( array $events ): array {
		$events = array_filter( $events, 'is_array' );
		usort(
			$events,
			function ( $a, $b ) {
				return strtotime( (string) ( $a['statusDate'] ?? '' ) ) <=> strtotime( (string) ( $b['statusDate'] ?? '' ) );
			}
		);
		$state = Status::CREATED;
		$at    = '';
		$place = '';
		foreach ( $events as $event ) {
			// The short name, not the description: "will be delivered soon" is not "delivered".
			$text = mb_strtolower( trim( (string) ( $event['status'] ?? '' ) ) );
			$id   = (int) ( $event['statusId'] ?? 0 );
			$back = in_array( $state, array( Status::RETURNING, Status::RETURNED ), true );
			if ( 16 === $id || false !== mb_strpos( $text, 'върната на подател' ) ) {
				$state = Status::RETURNED;
			} elseif ( in_array( $id, array( 35, 81, 93 ), true ) || false !== mb_strpos( $text, 'връщане' ) ) {
				$state = Status::RETURNING;
			} elseif ( ! $back ) {
				if ( preg_match( '/^доставена|изплатен наложен/u', $text ) ) {
					$state = Status::DELIVERED;
				} elseif ( 79 === $id || false !== mb_strpos( $text, 'срокът за съхранение' ) ) {
					$state = Status::EXPIRED;
				} elseif ( 78 === $id || false !== mb_strpos( $text, 'заредена в ooh' ) ) {
					$state = Status::WAITING;
				} elseif ( false !== mb_strpos( $text, 'анулиран' ) ) {
					$state = Status::CANCELLED;
				} elseif ( 1 !== $id && ! preg_match( '/създадена|без взимане/u', $text ) && in_array( $state, array( Status::CREATED, Status::MOVING ), true ) ) {
					$state = Status::MOVING;
				}
			}
			$at    = (string) ( $event['statusDate'] ?? $at );
			$place = (string) ( $event['transitLocation'] ?? '' ) ?: $place;
		}
		return compact( 'state', 'at', 'place' );
	}
}
