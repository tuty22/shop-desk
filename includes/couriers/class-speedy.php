<?php
namespace ShopDesk;

defined( 'ABSPATH' ) || exit;

final class Speedy extends Courier {
	const API      = 'https://api.speedy.bg/v1/';
	const BULGARIA = 100;

	public function id(): string {
		return 'speedy'; }
	public function name(): string {
		return 'Speedy'; }
	public function ways(): array {
		return array( 'office', 'address' ); }
	public function can_track(): bool {
		return $this->filled( array( 'user', 'password' ) ); }
	public function can_create(): bool {
		return $this->filled( array( 'user', 'password', 'service' ) ); }

	private function call( string $path, array $body, bool $raw = false ) {
		$answer = Http::send(
			'POST',
			self::API . $path,
			array(),
			$body + array(
				'userName' => $this->setting( 'user' ),
				'password' => $this->setting( 'password' ),
				'language' => 'BG',
			),
			$raw
		);
		// Speedy reports most mistakes with HTTP 200 and an "error" object.
		if ( is_array( $answer ) && ! empty( $answer['error'] ) ) {
			return new \WP_Error( 'refused', Http::reason( $answer, 200 ) );
		}
		return $answer;
	}

	public function create( array $parcel ) {
		$recipient = array(
			'phone1'        => array( 'number' => $parcel['phone'] ),
			'clientName'    => $parcel['name'],
			'privatePerson' => true,
		);
		if ( '' !== $parcel['email'] ) {
			$recipient['email'] = $parcel['email'];
		}
		if ( 'office' === $parcel['way'] ) {
			$recipient['pickupOfficeId'] = (int) $parcel['point'];
		} else {
			$site = $this->site( $parcel['city'], $parcel['postcode'] );
			if ( is_wp_error( $site ) ) {
				return $site;
			}
			$recipient['address'] = array(
				'countryId'   => self::BULGARIA,
				'siteId'      => $site,
				'addressNote' => mb_substr( $parcel['address'], 0, 200 ),
			);
		}
		$body = array(
			'recipient' => $recipient,
			'service'   => array(
				'serviceId'            => (int) $this->setting( 'service' ),
				'autoAdjustPickupDate' => true,
			),
			'content'   => array(
				'parcelsCount' => 1,
				'totalWeight'  => $parcel['weight'],
				'contents'     => mb_substr( $parcel['contents'], 0, 100 ),
				'package'      => 'BOX',
			),
			'payment'   => array( 'courierServicePayer' => 'receiver' === $parcel['payer'] ? 'RECIPIENT' : 'SENDER' ),
			'ref1'      => $parcel['reference'],
		);
		if ( $parcel['cod'] > 0 ) {
			$body['service']['additionalServices']['cod'] = array(
				'amount'         => round( $parcel['cod'], 2 ),
				'processingType' => 'CASH',
			);
		}
		if ( '' !== $this->setting( 'office' ) ) {
			$body['sender'] = array( 'dropoffOfficeId' => (int) $this->setting( 'office' ) );
		}
		$answer = $this->call( 'shipment/', $body );
		return is_wp_error( $answer ) ? $answer : self::made( $answer['id'] ?? '' );
	}

	/** @return int|\WP_Error The town's ID. Two towns with one name need the postcode. */
	public function site( string $city, string $postcode ) {
		$name  = trim( (string) preg_replace( '/^\s*(гр|с|град|село)[.\s]+/iu', '', $city ) );
		$query = array(
			'countryId' => self::BULGARIA,
			'name'      => $name,
		);
		$answer = $this->call( 'location/site/', $query );
		if ( is_wp_error( $answer ) ) {
			return new \WP_Error( 'refused', $answer->get_error_message() );
		}
		$match = array();
		foreach ( (array) ( $answer['sites'] ?? array() ) as $site ) {
			$same_name = mb_strtolower( (string) ( $site['name'] ?? '' ) ) === mb_strtolower( $name ) || mb_strtolower( (string) ( $site['nameEn'] ?? '' ) ) === mb_strtolower( $name );
			if ( $same_name ) {
				$match[] = $site;
			}
		}
		if ( count( $match ) > 1 ) {
			$match = array_values(
				array_filter(
					$match,
					function ( $site ) use ( $postcode ) {
						return '' !== $postcode && (string) ( $site['postCode'] ?? '' ) === $postcode;
					}
				)
			);
		}
		return 1 === count( $match ) ? (int) $match[0]['id'] : new \WP_Error( 'refused', __( 'Speedy cannot tell which town this is. Check the town and the postcode.', 'shop-desk' ) );
	}

	public function cancel( string $number ) {
		$answer = $this->call(
			'shipment/cancel',
			array(
				'shipmentId' => $number,
				'comment'    => 'Cancelled by the shop',
			)
		);
		return is_wp_error( $answer ) ? $answer : true;
	}

	public function label( string $number ) {
		return self::pdf(
			$this->call(
				'print/',
				array(
					'paperSize' => 'A6',
					'parcels'   => array( array( 'parcel' => array( 'id' => $number ) ) ),
				),
				true
			)
		);
	}

	public function track( string $number ) {
		$answer = $this->call( 'track/', array( 'parcels' => array( array( 'id' => $number ) ) ) );
		if ( is_wp_error( $answer ) ) {
			return $answer;
		}
		$parcel = $answer['parcels'][0] ?? null;
		if ( ! is_array( $parcel ) || ! empty( $parcel['error'] ) ) {
			return new \WP_Error( 'refused', __( 'The courier does not know this number.', 'shop-desk' ) );
		}
		return self::read( (array) ( $parcel['operations'] ?? array() ) );
	}

	/** Speedy sends a list of events. Their order matters: on the way back a parcel passes the same depots. */
	public static function read( array $operations ): array {
		$state = Status::CREATED;
		$at    = '';
		$place = '';
		foreach ( $operations as $event ) {
			if ( ! is_array( $event ) ) {
				continue;
			}
			$text = mb_strtolower( (string) ( $event['description'] ?? '' ) );
			$text = strtr( $text, array( 'a' => 'а', 'c' => 'с', 'e' => 'е', 'o' => 'о', 'p' => 'р', 'x' => 'х' ) ); // Latin letters inside Cyrillic words.
			$code = (int) ( $event['operationCode'] ?? 0 );
			$next = '';
			if ( preg_match( '/отказ от (преглед|тест)|връщане в офис|получена информация/u', $text ) ) {
				$next = '';
			} elseif ( 124 === $code || preg_match( '/обратно на подател|върнат[аи]? (към|на) подател/u', $text ) ) {
				$next = Status::RETURNED;
			} elseif ( 111 === $code || preg_match( '/връщане|връща се/u', $text ) ) {
				$next = Status::RETURNING;
			} elseif ( in_array( $state, array( Status::RETURNING, Status::RETURNED ), true ) ) {
				$next = '';
			} elseif ( -14 === $code || preg_match( '/доставена|доставка на клиент/u', $text ) ) {
				$next = Status::DELIVERED;
			} elseif ( preg_match( '/отказ/u', $text ) ) {
				$next = Status::REFUSED;
			} elseif ( in_array( $code, array( 134, 1134 ), true ) || preg_match( '/очаква получаване|на клиент в офис|за получаване от офис|в автомат|непотърсен/u', $text ) ) {
				$next = Status::WAITING;
			} elseif ( in_array( $state, array( Status::CREATED, Status::MOVING ), true ) ) {
				$next = Status::MOVING;
			}
			$state = '' !== $next ? $next : $state;
			$at    = (string) ( $event['dateTime'] ?? $at );
			$where = $event['place'] ?? '';
			$where = is_array( $where ) ? ( $where['name'] ?? '' ) : $where;
			$place = '' !== (string) $where ? (string) $where : $place;
		}
		return compact( 'state', 'at', 'place' );
	}
}
