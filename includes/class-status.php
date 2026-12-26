<?php
namespace ShopDesk;

defined( 'ABSPATH' ) || exit;

/** One set of parcel states for all couriers. */
final class Status {
	const CREATED   = 'created';
	const MOVING    = 'moving';
	const WAITING   = 'waiting';
	const DELIVERED = 'delivered';
	const REFUSED   = 'refused';
	const EXPIRED   = 'expired';
	const RETURNING = 'returning';
	const RETURNED  = 'returned';
	const LOST      = 'lost';
	const CANCELLED = 'cancelled';
	const UNCLEAR   = 'unclear'; // We asked for a parcel and do not know whether it was made.

	const ATTENTION = array( self::REFUSED, self::EXPIRED, self::RETURNING, self::LOST, self::UNCLEAR );
	const ON_ROAD   = array( self::CREATED, self::MOVING, self::WAITING );
	const FINAL     = array( self::DELIVERED, self::RETURNED, self::CANCELLED, self::LOST );

	public static function label( string $state ): string {
		$labels = array(
			self::CREATED   => __( 'Label made, not handed over', 'shop-desk' ),
			self::MOVING    => __( 'On the way', 'shop-desk' ),
			self::WAITING   => __( 'Waiting for the customer', 'shop-desk' ),
			self::DELIVERED => __( 'Delivered', 'shop-desk' ),
			self::REFUSED   => __( 'Refused', 'shop-desk' ),
			self::EXPIRED   => __( 'Pickup time is over', 'shop-desk' ),
			self::RETURNING => __( 'Coming back to you', 'shop-desk' ),
			self::RETURNED  => __( 'Returned to you', 'shop-desk' ),
			self::LOST      => __( 'Lost by the courier', 'shop-desk' ),
			self::CANCELLED => __( 'Cancelled', 'shop-desk' ),
			self::UNCLEAR   => __( 'Unclear: check with the courier', 'shop-desk' ),
		);
		return $labels[ $state ] ?? $state;
	}
}
