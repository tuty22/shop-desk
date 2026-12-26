<?php
namespace ShopDesk;

defined( 'ABSPATH' ) || exit;

/** What every courier must be able to do. Add your own with the "shop_desk_couriers" filter. */
abstract class Courier {
	abstract public function id(): string;
	abstract public function name(): string;

	/**
	 * Reads the parcel's history.
	 *
	 * @return array|\WP_Error array( 'state' => Status::*, 'at' => ISO time or '', 'place' => string )
	 */
	abstract public function track( string $number );

	/** Can parcels be tracked with the current settings? */
	abstract public function can_track(): bool;

	/** Can parcels be created with the current settings? */
	public function can_create(): bool {
		return false;
	}

	/** Ways to deliver: any of "locker", "office", "address". */
	public function ways(): array {
		return array();
	}

	/**
	 * Creates a real parcel. An "unclear" error must never be retried automatically.
	 *
	 * @param array $parcel Keys: reference, name, phone, email, way, point, city, postcode, address, weight, cod, value, payer, contents.
	 * @return array|\WP_Error array( 'number' => string )
	 */
	public function create( array $parcel ) {
		return new \WP_Error( 'refused', __( 'This courier can only be tracked for now.', 'shop-desk' ) );
	}

	/** @return true|\WP_Error */
	public function cancel( string $number ) {
		return new \WP_Error( 'refused', __( 'Cancel this parcel in the courier\'s own site.', 'shop-desk' ) );
	}

	/** @return string|\WP_Error PDF bytes. */
	public function label( string $number ) {
		return new \WP_Error( 'refused', __( 'Print this label from the courier\'s own site.', 'shop-desk' ) );
	}

	protected function setting( string $field ): string {
		return Settings::get( $this->id(), $field );
	}

	/** @param string[] $fields */
	protected function filled( array $fields ): bool {
		foreach ( $fields as $field ) {
			if ( '' === $this->setting( $field ) ) {
				return false;
			}
		}
		return true;
	}

	/** Bulgarian numbers become +359…, other international numbers stay, anything else is an empty string. */
	public static function phone( string $phone ): string {
		$plus   = 0 === strpos( trim( $phone ), '+' );
		$digits = (string) preg_replace( '/\D+/', '', $phone );
		if ( 0 === strpos( $digits, '00' ) ) {
			$digits = substr( $digits, 2 );
			$plus   = true;
		}
		if ( ! $plus && preg_match( '/^0[2-9]\d{7,8}$/', $digits ) ) {
			return '+359' . substr( $digits, 1 );
		}
		if ( ! $plus && preg_match( '/^(8[7-9]|98)\d{7}$/', $digits ) ) {
			return '+359' . $digits;
		}
		if ( preg_match( '/^3590?([2-9]\d{7,8})$/', $digits, $m ) ) {
			return '+359' . $m[1];
		}
		return $plus && 0 !== strpos( $digits, '359' ) && strlen( $digits ) >= 9 && strlen( $digits ) <= 15 ? '+' . $digits : '';
	}

	/** An "unclear" answer is unusable for a number we cannot read either. */
	protected static function made( $number ) {
		$number = is_scalar( $number ) ? trim( (string) $number ) : '';
		return '' !== $number ? array( 'number' => $number ) : new \WP_Error( 'unclear', __( 'The courier did not return a parcel number.', 'shop-desk' ) );
	}

	protected static function pdf( $answer ) {
		if ( is_wp_error( $answer ) ) {
			return $answer;
		}
		return 0 === strpos( $answer, '%PDF' ) ? $answer : new \WP_Error( 'refused', __( 'The courier did not return a PDF label.', 'shop-desk' ) );
	}
}
