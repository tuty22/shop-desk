<?php
namespace ShopDesk;

defined( 'ABSPATH' ) || exit;

/** Finds the customer's details in a pasted chat. Simple rules, no outside service. */
final class ChatText {
	/** @return array name, phone, email, rest */
	public static function read( string $text ): array {
		$found = array(
			'name'  => '',
			'phone' => '',
			'email' => '',
			'rest'  => '',
		);
		if ( preg_match( '/[\w.+-]+@[\w-]+(\.[\w-]+)+/u', $text, $m ) ) {
			$found['email'] = $m[0];
			$text           = str_replace( $m[0], ' ', $text );
		}
		if ( preg_match_all( '/(?<![\d+])(?:\+|00)?\d(?:[ \-\/.()]{0,2}\d){8,13}(?!\d)/u', $text, $all ) ) {
			foreach ( $all[0] as $try ) {
				$phone = Courier::phone( $try );
				if ( '' !== $phone ) {
					$found['phone'] = $phone;
					$text           = str_replace( $try, "\n", $text );
					break;
				}
			}
		}
		$lines = array_values( array_filter( array_map( 'trim', preg_split( '/\R/u', $text ) ) ) );
		foreach ( $lines as $i => $line ) {
			$plain = trim( (string) preg_replace( '/^(име и фамилия|име|получател|name|тел(ефон)?|phone)\s*[:\-]?\s*/iu', '', $line ), " \t,.;:-" );
			// Two or three words, each with a capital letter.
			if ( '' === $found['name'] && preg_match( '/^\p{Lu}[\p{L}\-]+(?:\s+\p{Lu}[\p{L}\-]+){1,2}$/u', $plain ) && ! preg_match( '/^(гр|ул|ж\.?к|бул|офис|автомат|box|speedy|спиди|здравейте|добър)/iu', $plain ) ) {
				$found['name'] = $plain;
				unset( $lines[ $i ] );
			} elseif ( '' === $plain ) {
				unset( $lines[ $i ] );
			}
		}
		$found['rest'] = implode( "\n", $lines );
		return $found;
	}
}
