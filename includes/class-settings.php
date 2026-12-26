<?php
namespace ShopDesk;

defined( 'ABSPATH' ) || exit;

/** Courier accounts. Every value can also live in wp-config.php as SHOP_DESK_<COURIER>_<FIELD>. */
final class Settings {
	const OPTION = 'shop_desk_settings';

	/** Courier => field => array( label, is it a secret ). */
	public static function fields(): array {
		return array(
			'boxnow'  => array(
				'client_id'     => array( 'Client ID', false ),
				'client_secret' => array( 'Client Secret', true ),
				'origin'        => array( __( 'Warehouse or locker you send from (ID)', 'shop-desk' ), false ),
				'phone'         => array( __( 'Your phone', 'shop-desk' ), false ),
				'email'         => array( __( 'Your e-mail', 'shop-desk' ), false ),
			),
			'speedy'  => array(
				'user'     => array( __( 'API user', 'shop-desk' ), false ),
				'password' => array( __( 'API password', 'shop-desk' ), true ),
				'service'  => array( __( 'Service ID from your contract', 'shop-desk' ), false ),
				'office'   => array( __( 'Office you send from (ID, optional)', 'shop-desk' ), false ),
			),
			'pigeon'  => array(
				'key'    => array( 'API Key', false ),
				'secret' => array( 'API Secret', true ),
				'office' => array( __( 'Office you send from (ID)', 'shop-desk' ), false ),
			),
			'sameday' => array(
				'user'     => array( __( 'API user', 'shop-desk' ), false ),
				'password' => array( __( 'API password', 'shop-desk' ), true ),
			),
		);
	}

	public static function get( string $courier, string $field ): string {
		$constant = 'SHOP_DESK_' . strtoupper( $courier . '_' . $field );
		if ( defined( $constant ) ) {
			return trim( (string) constant( $constant ) );
		}
		$saved = get_option( self::OPTION, array() );
		return trim( (string) ( is_array( $saved ) ? ( $saved[ $courier ][ $field ] ?? '' ) : '' ) );
	}

	/** Who pays the courier when the shop has not decided otherwise for a parcel. */
	public static function payer(): string {
		$saved = get_option( self::OPTION, array() );
		return 'receiver' === ( $saved['payer'] ?? '' ) ? 'receiver' : 'sender';
	}

	/** An empty secret means "keep the saved one": secrets are never sent back to the browser. */
	public static function sanitize( $input ): array {
		$old   = get_option( self::OPTION, array() );
		$old   = is_array( $old ) ? $old : array();
		$input = is_array( $input ) ? $input : array();
		$out   = array( 'payer' => 'receiver' === ( $input['payer'] ?? '' ) ? 'receiver' : 'sender' );
		foreach ( self::fields() as $courier => $fields ) {
			foreach ( $fields as $field => $info ) {
				$value = trim( (string) ( $input[ $courier ][ $field ] ?? '' ) );
				if ( $info[1] ) {
					$value = (string) preg_replace( '/[\x00-\x1F\x7F]/', '', $value ); // A password may contain < or %.
					if ( '' === $value && empty( $input[ $courier ][ $field . '_clear' ] ) ) {
						$value = (string) ( $old[ $courier ][ $field ] ?? '' );
					}
				} else {
					$value = sanitize_text_field( $value );
				}
				$out[ $courier ][ $field ] = $value;
			}
		}
		foreach ( array( 'boxnow', 'sameday' ) as $courier ) {
			delete_transient( 'shop_desk_token_' . $courier );
		}
		return $out;
	}
}
