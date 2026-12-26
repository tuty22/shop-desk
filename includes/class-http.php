<?php
namespace ShopDesk;

defined( 'ABSPATH' ) || exit;

/** JSON requests to the couriers. */
final class Http {
	/**
	 * @return array|string|\WP_Error Decoded JSON, or the raw body when $raw is true.
	 *
	 * Error codes: "refused" means the courier answered no, so nothing was created.
	 * "unclear" means the request may have worked: never repeat it without a check.
	 */
	public static function send( string $method, string $url, array $headers = array(), $body = null, bool $raw = false ) {
		$args = array(
			'method'      => $method,
			'timeout'     => 25,
			'redirection' => 0,
			'headers'     => $headers + array( 'Accept' => $raw ? 'application/pdf' : 'application/json' ),
		);
		if ( null !== $body ) {
			$args['headers']['Content-Type'] = 'application/json; charset=utf-8';
			$args['body']                    = wp_json_encode( $body );
		}
		$answer = wp_remote_request( $url, $args );
		if ( is_wp_error( $answer ) ) {
			return new \WP_Error( 'unclear', $answer->get_error_message() );
		}
		$code = (int) wp_remote_retrieve_response_code( $answer );
		$text = (string) wp_remote_retrieve_body( $answer );
		$json = json_decode( $text, true );
		if ( $code >= 200 && $code < 300 ) {
			if ( $raw ) {
				return $text;
			}
			return is_array( $json ) ? $json : new \WP_Error( 'unclear', __( 'The courier gave an answer that is not readable.', 'shop-desk' ) );
		}
		$type = $code >= 400 && $code < 500 && 408 !== $code ? 'refused' : 'unclear';
		return new \WP_Error( $type, self::reason( $json, $code ), array( 'http' => $code ) );
	}

	/** A short reason from the courier's own error text. */
	public static function reason( $json, int $code ): string {
		$found = array();
		if ( is_array( $json ) ) {
			foreach ( array( $json['message'] ?? '', $json['error']['message'] ?? '', $json['code'] ?? '' ) as $value ) {
				if ( is_scalar( $value ) && '' !== (string) $value ) {
					$found[] = (string) $value;
				}
			}
			if ( isset( $json['errors'] ) && is_array( $json['errors'] ) ) {
				array_walk_recursive(
					$json['errors'],
					function ( $value ) use ( &$found ) {
						$found[] = (string) $value;
					}
				);
			}
		}
		return sanitize_text_field( mb_substr( implode( ' · ', array_unique( $found ) ), 0, 300 ) . ' (HTTP ' . $code . ')' );
	}
}
