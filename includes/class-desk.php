<?php
namespace ShopDesk;

defined( 'ABSPATH' ) || exit;

/** The screen: lists, one order, a new order from a chat, settings. */
final class Desk {
	const PAGE     = 'shop-desk';
	const PER_PAGE = 25;

	public static function hooks(): void {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 60 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'admin_post_shop_desk', array( __CLASS__, 'act' ) );
		add_action( 'admin_post_shop_desk_label', array( __CLASS__, 'label' ) );
	}

	private static function right(): string {
		return (string) apply_filters( 'shop_desk_capability', 'manage_woocommerce' );
	}

	public static function menu(): void {
		if ( class_exists( 'WooCommerce' ) ) {
			add_submenu_page( 'woocommerce', 'Shop Desk', 'Shop Desk', self::right(), self::PAGE, array( __CLASS__, 'page' ) );
		}
	}

	public static function assets(): void {
		if ( self::PAGE !== self::asked( 'page' ) ) {
			return;
		}
		wp_enqueue_style( 'shop-desk', plugins_url( 'assets/desk.css', SHOP_DESK_FILE ), array(), SHOP_DESK_VERSION );
		wp_enqueue_script( 'shop-desk', plugins_url( 'assets/desk.js', SHOP_DESK_FILE ), array(), SHOP_DESK_VERSION, true );
		if ( 'new' === self::asked( 'view' ) ) {
			wp_enqueue_style( 'woocommerce_admin_styles' );
			wp_enqueue_script( 'wc-enhanced-select' );
		}
	}

	private static function asked( string $key ): string {
		return isset( $_GET[ $key ] ) && is_scalar( $_GET[ $key ] ) ? sanitize_text_field( wp_unslash( $_GET[ $key ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
	}

	private static function url( array $args = array() ): string {
		return add_query_arg( array( 'page' => self::PAGE ) + $args, admin_url( 'admin.php' ) );
	}

	private static function say( string $text, bool $good = true, array $keep = array() ): void {
		set_transient( 'shop_desk_say_' . get_current_user_id(), array( $text, $good, $keep ), 5 * MINUTE_IN_SECONDS );
	}

	/** Every button on the screen comes here. */
	public static function act(): void {
		if ( ! current_user_can( self::right() ) ) {
			wp_die( esc_html__( 'You cannot do this.', 'shop-desk' ), '', array( 'response' => 403 ) );
		}
		$do = isset( $_POST['do'] ) ? sanitize_key( wp_unslash( $_POST['do'] ) ) : '';
		$id = isset( $_POST['order'] ) ? absint( $_POST['order'] ) : 0;
		check_admin_referer( 'shop_desk_' . $do . '_' . $id );
		$input = wp_unslash( $_POST );
		$back  = self::url(
			$id ? array(
				'view'  => 'order',
				'order' => $id,
			) : array()
		);

		if ( 'settings' === $do ) {
			if ( ! current_user_can( 'manage_options' ) ) {
				wp_die( esc_html__( 'You cannot do this.', 'shop-desk' ), '', array( 'response' => 403 ) );
			}
			update_option( Settings::OPTION, Settings::sanitize( $input['set'] ?? array() ), false );
			self::say( __( 'Saved.', 'shop-desk' ) );
			$back = self::url( array( 'view' => 'settings' ) );
		} elseif ( 'read' === $do ) {
			self::say( __( 'Check the details below: they were found by simple rules.', 'shop-desk' ), true, ChatText::read( sanitize_textarea_field( (string) ( $input['chat'] ?? '' ) ) ) );
			$back = self::url( array( 'view' => 'new' ) );
		} elseif ( 'new' === $do ) {
			$made = ChatOrders::create( $input );
			if ( is_wp_error( $made ) ) {
				$keep = array( 'rest' => sanitize_textarea_field( (string) ( $input['note'] ?? '' ) ) );
				foreach ( array( 'name', 'phone', 'email', 'city', 'postcode', 'address', 'source', 'payment', 'shipping' ) as $key ) {
					$keep[ $key ] = sanitize_text_field( (string) ( $input[ $key ] ?? '' ) );
				}
				$keep['products'] = array_map( 'absint', (array) ( $input['products'] ?? array() ) );
				$keep['counts']   = array_map( 'absint', (array) ( $input['counts'] ?? array() ) );
				self::say( $made->get_error_message(), false, $keep );
				$back = self::url( array( 'view' => 'new' ) );
			} else {
				self::say( __( 'The order is made. Now you can make its parcel.', 'shop-desk' ) );
				$back = self::url(
					array(
						'view'  => 'order',
						'order' => $made,
					)
				);
			}
		} else {
			$order = wc_get_order( $id );
			if ( ! $order instanceof \WC_Order ) {
				wp_die( esc_html__( 'There is no such order.', 'shop-desk' ), '', array( 'response' => 404 ) );
			}
			$result = true;
			$text   = __( 'Done.', 'shop-desk' );
			if ( 'parcel' === $do ) {
				$result = Parcels::create( $id, $input );
				$text   = __( 'The parcel is made. Print the label.', 'shop-desk' );
			} elseif ( 'attach' === $do ) {
				$result = Parcels::attach( $order, sanitize_key( (string) ( $input['courier'] ?? '' ) ), (string) ( $input['number'] ?? '' ) );
			} elseif ( 'cancel' === $do ) {
				$result = Parcels::cancel( $order );
				$text   = __( 'The parcel is cancelled.', 'shop-desk' );
			} elseif ( 'forget' === $do ) {
				Parcels::forget( $order );
			} elseif ( 'track' === $do ) {
				Parcels::track( $order );
			}
			if ( is_wp_error( $result ) ) {
				$text = 'unclear' === $result->get_error_code()
					? __( 'The courier gave no clear answer. Look in the courier\'s site before you try again.', 'shop-desk' ) . ' ' . $result->get_error_message()
					: $result->get_error_message();
			}
			self::say( $text, ! is_wp_error( $result ), is_wp_error( $result ) && 'parcel' === $do ? array( 'parcel' => array_map( 'sanitize_text_field', array_filter( $input, 'is_string' ) ) ) : array() );
		}
		wp_safe_redirect( $back );
		exit;
	}

	public static function label(): void {
		$id = absint( self::asked( 'order' ) );
		if ( ! current_user_can( self::right() ) ) {
			wp_die( esc_html__( 'You cannot do this.', 'shop-desk' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'shop_desk_label_' . $id );
		$order = wc_get_order( $id );
		$pdf   = $order instanceof \WC_Order ? Parcels::label( $order ) : new \WP_Error( 'refused', __( 'There is no such order.', 'shop-desk' ) );
		if ( is_wp_error( $pdf ) ) {
			wp_die( esc_html( $pdf->get_error_message() ), '', array( 'back_link' => true ) );
		}
		nocache_headers();
		header( 'Content-Type: application/pdf' );
		header( 'Content-Disposition: inline; filename="parcel-' . $id . '.pdf"' );
		header( 'X-Content-Type-Options: nosniff' );
		echo $pdf; // phpcs:ignore WordPress.Security.EscapeOutput -- PDF bytes, checked to start with %PDF.
		exit;
	}

	private static function form( string $do, int $order = 0, string $ask = '' ): void {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"' . ( $ask ? ' data-ask="' . esc_attr( $ask ) . '"' : '' ) . '>';
		echo '<input type="hidden" name="action" value="shop_desk"><input type="hidden" name="do" value="' . esc_attr( $do ) . '"><input type="hidden" name="order" value="' . (int) $order . '">';
		wp_nonce_field( 'shop_desk_' . $do . '_' . $order );
	}

	private static function button( string $do, int $order, string $text, string $ask = '' ): void {
		self::form( $do, $order, $ask );
		echo '<button class="button">' . esc_html( $text ) . '</button></form>';
	}

	private static function input( string $label, string $name, $value, string $more = '' ): void {
		echo '<label' . $more . '>' . esc_html( $label ) . '<input type="text" name="' . esc_attr( $name ) . '" value="' . esc_attr( (string) $value ) . '" autocomplete="off"></label>'; // phpcs:ignore WordPress.Security.EscapeOutput -- $more is always a fixed attribute.
	}

	private static function select( string $label, string $name, array $options, string $value, string $id = '' ): void {
		echo '<label>' . esc_html( $label ) . '<select name="' . esc_attr( $name ) . '"' . ( $id ? ' id="' . esc_attr( $id ) . '"' : '' ) . '>';
		foreach ( $options as $key => $text ) {
			$ways = is_array( $text ) ? ' data-ways="' . esc_attr( implode( ' ', $text[1] ) ) . '"' : '';
			echo '<option value="' . esc_attr( $key ) . '"' . $ways . selected( $value, (string) $key, false ) . '>' . esc_html( is_array( $text ) ? $text[0] : $text ) . '</option>'; // phpcs:ignore WordPress.Security.EscapeOutput
		}
		echo '</select></label>';
	}

	public static function page(): void {
		$view = self::asked( 'view' );
		$said = get_transient( 'shop_desk_say_' . get_current_user_id() );
		$keep = array();
		echo '<div class="wrap shop-desk"><h1 class="wp-heading-inline">Shop Desk</h1> ';
		echo '<a class="page-title-action" href="' . esc_url( self::url( array( 'view' => 'new' ) ) ) . '">' . esc_html__( 'New order from a chat', 'shop-desk' ) . '</a>';
		if ( current_user_can( 'manage_options' ) ) {
			echo '<a class="page-title-action" href="' . esc_url( self::url( array( 'view' => 'settings' ) ) ) . '">' . esc_html__( 'Couriers', 'shop-desk' ) . '</a>';
		}
		echo '<hr class="wp-header-end">';
		if ( is_array( $said ) ) {
			delete_transient( 'shop_desk_say_' . get_current_user_id() );
			$keep = $said[2];
			echo '<div class="notice notice-' . ( $said[1] ? 'success' : 'error' ) . '"><p>' . esc_html( $said[0] ) . '</p></div>';
		}
		if ( 'order' === $view ) {
			self::order( absint( self::asked( 'order' ) ), $keep['parcel'] ?? array() );
		} elseif ( 'new' === $view ) {
			self::new_order( $keep );
		} elseif ( 'settings' === $view && current_user_can( 'manage_options' ) ) {
			self::settings();
		} else {
			self::orders();
		}
		echo '</div>';
	}

	/** Tab => array( label, query ). */
	private static function tabs(): array {
		$with = function ( array $states ) {
			return array(
				'meta_key'     => Parcels::STATE, // phpcs:ignore WordPress.DB.SlowDBQuery
				'meta_value'   => $states, // phpcs:ignore WordPress.DB.SlowDBQuery
				'meta_compare' => 'IN',
			);
		};
		return array(
			'ship'      => array(
				__( 'To ship', 'shop-desk' ),
				array(
					'status'       => array( 'wc-processing', 'wc-on-hold' ),
					'meta_key'     => Parcels::STATE, // phpcs:ignore WordPress.DB.SlowDBQuery
					'meta_compare' => 'NOT EXISTS',
				),
			),
			'attention' => array( __( 'Need attention', 'shop-desk' ), $with( Status::ATTENTION ) ),
			'road'      => array( __( 'With the courier', 'shop-desk' ), $with( Status::ON_ROAD ) ),
			'done'      => array( __( 'Received by customers', 'shop-desk' ), $with( array( Status::DELIVERED ) ) ),
			'back'      => array( __( 'Returned', 'shop-desk' ), $with( array( Status::RETURNED, Status::CANCELLED ) ) ),
			'all'       => array( __( 'All orders', 'shop-desk' ), array() ),
		);
	}

	private static function find( array $query, int $page, int $limit ) {
		return wc_get_orders(
			$query + array(
				'type'     => 'shop_order',
				'limit'    => $limit,
				'paged'    => $page,
				'paginate' => true,
				'orderby'  => 'date',
				'order'    => 'DESC',
			)
		);
	}

	private static function orders(): void {
		$tabs = self::tabs();
		$tab  = isset( $tabs[ self::asked( 'tab' ) ] ) ? self::asked( 'tab' ) : 'ship';
		$page = max( 1, absint( self::asked( 'paged' ) ) );
		echo '<nav class="nav-tab-wrapper">';
		foreach ( $tabs as $key => $info ) {
			$count = in_array( $key, array( 'ship', 'attention', 'road' ), true ) ? ' (' . (int) self::find( $info[1], 1, 1 )->total . ')' : '';
			echo '<a class="nav-tab' . ( $key === $tab ? ' nav-tab-active' : '' ) . '" href="' . esc_url( self::url( array( 'tab' => $key ) ) ) . '">' . esc_html( $info[0] . $count ) . '</a>';
		}
		echo '</nav>';
		$found = self::find( $tabs[ $tab ][1], $page, self::PER_PAGE );
		if ( ! $found->orders ) {
			echo '<div class="sd-card">' . esc_html__( 'Nothing here.', 'shop-desk' ) . '</div>';
			return;
		}
		echo '<table class="widefat striped sd-list"><thead><tr>';
		foreach ( array( __( 'Order', 'shop-desk' ), __( 'Customer', 'shop-desk' ), __( 'From', 'shop-desk' ), __( 'Total', 'shop-desk' ), __( 'Parcel', 'shop-desk' ) ) as $head ) {
			echo '<th>' . esc_html( $head ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( $found->orders as $order ) {
			$parcel = Parcels::of( $order );
			$link   = self::url(
				array(
					'view'  => 'order',
					'order' => $order->get_id(),
				)
			);
			$date   = $order->get_date_created();
			echo '<tr><td><a href="' . esc_url( $link ) . '"><strong>#' . esc_html( $order->get_order_number() ) . '</strong></a><br>' . esc_html( $date ? wc_format_datetime( $date, 'd.m.Y H:i' ) : '' ) . '</td>';
			echo '<td>' . esc_html( trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() ) ) . '<br>' . esc_html( $order->get_billing_phone() ) . '</td>';
			echo '<td>' . esc_html( ChatOrders::source( $order ) ) . '</td>';
			echo '<td>' . wp_kses_post( wc_price( Parcels::due( $order ), array( 'currency' => $order->get_currency() ) ) ) . '<br>' . esc_html( $order->get_payment_method_title() ) . '</td><td>';
			if ( $parcel ) {
				self::state( $parcel );
			} else {
				echo '<a class="button" href="' . esc_url( $link ) . '">' . esc_html__( 'Open', 'shop-desk' ) . '</a>';
			}
			echo '</td></tr>';
		}
		echo '</tbody></table>';
		if ( $found->max_num_pages > 1 ) {
			echo '<div class="tablenav"><div class="tablenav-pages">' . wp_kses_post(
				(string) paginate_links(
					array(
						'base'    => add_query_arg( 'paged', '%#%', self::url( array( 'tab' => $tab ) ) ),
						'format'  => '',
						'current' => $page,
						'total'   => $found->max_num_pages,
					)
				)
			) . '</div></div>';
		}
	}

	private static function state( array $parcel ): void {
		$courier = Parcels::couriers()[ $parcel['courier'] ] ?? null;
		echo '<span class="sd-state sd-' . esc_attr( $parcel['state'] ) . '">' . esc_html( Status::label( $parcel['state'] ) ) . '</span><br>';
		echo esc_html( trim( ( $courier ? $courier->name() : $parcel['courier'] ) . ' ' . $parcel['number'] ) );
		if ( '' !== $parcel['place'] ) {
			echo '<br>' . esc_html( $parcel['place'] );
		}
	}

	private static function order( int $id, array $keep ): void {
		$order = $id ? wc_get_order( $id ) : null;
		if ( ! $order instanceof \WC_Order ) {
			echo '<div class="sd-card">' . esc_html__( 'There is no such order.', 'shop-desk' ) . '</div>';
			return;
		}
		$parcel = Parcels::of( $order );
		echo '<p><a href="' . esc_url( self::url() ) . '">← ' . esc_html__( 'Back to the orders', 'shop-desk' ) . '</a></p>';
		echo '<div class="sd-card"><h2>#' . esc_html( $order->get_order_number() ) . ' · ' . esc_html( wc_get_order_status_name( $order->get_status() ) ) . '</h2><p>';
		echo esc_html( ChatOrders::source( $order ) . ' · ' . $order->get_payment_method_title() ) . ' · <strong>' . wp_kses_post( wc_price( Parcels::due( $order ), array( 'currency' => $order->get_currency() ) ) ) . '</strong></p><ul>';
		foreach ( $order->get_items() as $item ) {
			echo '<li>' . (int) $item->get_quantity() . ' × ' . esc_html( $item->get_name() ) . '</li>';
		}
		echo '</ul>';
		if ( '' !== $order->get_customer_note() ) {
			echo '<p>' . nl2br( esc_html( $order->get_customer_note() ) ) . '</p>';
		}
		echo '<a class="button" href="' . esc_url( $order->get_edit_order_url() ) . '">' . esc_html__( 'Open in WooCommerce', 'shop-desk' ) . '</a></div>';

		echo '<div class="sd-card"><h2>' . esc_html__( 'Parcel', 'shop-desk' ) . '</h2>';
		if ( $parcel ) {
			self::parcel( $order, $parcel );
		} else {
			self::parcel_form( $order, $keep );
		}
		echo '</div>';
		if ( ! $parcel || Status::UNCLEAR === $parcel['state'] ) {
			echo '<div class="sd-card"><h2>' . esc_html__( 'I already have a parcel number', 'shop-desk' ) . '</h2>';
			self::form( 'attach', $id );
			$names = array();
			foreach ( Parcels::couriers() as $courier ) {
				$names[ $courier->id() ] = $courier->name();
			}
			echo '<div class="sd-grid">';
			self::select( __( 'Courier', 'shop-desk' ), 'courier', $names, $parcel['courier'] ?? '' );
			self::input( __( 'Parcel number', 'shop-desk' ), 'number', '' );
			echo '</div><button class="button">' . esc_html__( 'Follow this parcel', 'shop-desk' ) . '</button></form></div>';
		}
	}

	private static function parcel( \WC_Order $order, array $parcel ): void {
		$id = $order->get_id();
		self::state( $parcel );
		if ( $parcel['cod'] > 0 ) {
			echo '<p>' . esc_html__( 'Cash on delivery', 'shop-desk' ) . ': ' . wp_kses_post( wc_price( $parcel['cod'], array( 'currency' => $order->get_currency() ) ) ) . '</p>';
		}
		if ( $parcel['checked'] ) {
			/* translators: %s: a length of time. */
			echo '<p>' . esc_html( sprintf( __( 'Checked %s ago.', 'shop-desk' ), human_time_diff( $parcel['checked'] ) ) ) . '</p>';
		}
		if ( '' !== $parcel['error'] ) {
			echo '<p class="sd-error">' . esc_html( $parcel['error'] ) . '</p>';
		}
		if ( Status::UNCLEAR === $parcel['state'] ) {
			/* translators: %s: reference. */
			echo '<p>' . esc_html( sprintf( __( 'Look in the courier\'s site for a parcel with reference %s. If it is there, write its number below. If it is not there, free the order.', 'shop-desk' ), $parcel['reference'] ) ) . '</p>';
			self::button( 'forget', $id, __( 'There is no parcel, free the order', 'shop-desk' ), __( 'Are you sure the courier has no such parcel?', 'shop-desk' ) );
			return;
		}
		echo '<div class="sd-line">';
		if ( ! in_array( $parcel['state'], Status::FINAL, true ) ) {
			echo '<a class="button button-primary" target="_blank" rel="noopener" href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=shop_desk_label&order=' . $id ), 'shop_desk_label_' . $id ) ) . '">' . esc_html__( 'Print the label', 'shop-desk' ) . '</a>';
			self::button( 'track', $id, __( 'Check now', 'shop-desk' ) );
		}
		if ( Status::CREATED === $parcel['state'] ) {
			self::button( 'cancel', $id, __( 'Cancel the parcel', 'shop-desk' ), __( 'Cancel this parcel with the courier?', 'shop-desk' ) );
		}
		self::button( 'forget', $id, __( 'Remove from the order', 'shop-desk' ), __( 'This does not cancel the parcel with the courier. Continue?', 'shop-desk' ) );
		echo '</div>';
	}

	private static function parcel_form( \WC_Order $order, array $keep ): void {
		$couriers = array();
		foreach ( Parcels::couriers() as $courier ) {
			if ( $courier->can_create() ) {
				$couriers[ $courier->id() ] = array( $courier->name(), $courier->ways() );
			}
		}
		if ( ! $couriers ) {
			echo '<p>' . esc_html__( 'No courier is set up for making parcels yet. Open "Couriers" at the top.', 'shop-desk' ) . '</p>';
			return;
		}
		$data = array_merge( Parcels::defaults( $order ), $keep );
		self::form( 'parcel', $order->get_id(), __( 'This makes a real parcel with the courier. Continue?', 'shop-desk' ) );
		echo '<div class="sd-grid">';
		self::select( __( 'Courier', 'shop-desk' ), 'courier', $couriers, (string) $data['courier'], 'sd-courier' );
		self::select(
			__( 'Deliver to', 'shop-desk' ),
			'way',
			array(
				'locker'  => __( 'Locker', 'shop-desk' ),
				'office'  => __( 'Office', 'shop-desk' ),
				'address' => __( 'Address', 'shop-desk' ),
			),
			(string) $data['way'],
			'sd-way'
		);
		self::input( __( 'Office or locker number', 'shop-desk' ), 'point', $data['point'], ' data-way="point"' );
		self::input( __( 'Town', 'shop-desk' ), 'city', $data['city'], ' data-way="address"' );
		self::input( __( 'Postcode', 'shop-desk' ), 'postcode', $data['postcode'], ' data-way="address"' );
		self::input( __( 'Address', 'shop-desk' ), 'address', $data['address'], ' data-way="address"' );
		self::input( __( 'Name', 'shop-desk' ), 'name', $data['name'] );
		self::input( __( 'Phone', 'shop-desk' ), 'phone', $data['phone'] );
		self::input( __( 'E-mail', 'shop-desk' ), 'email', $data['email'] );
		self::input( __( 'Weight, kg', 'shop-desk' ), 'weight', $data['weight'] );
		self::input( __( 'Cash on delivery, €', 'shop-desk' ), 'cod', $data['cod'] );
		self::select( __( 'Who pays the courier', 'shop-desk' ), 'payer', self::payers(), (string) $data['payer'] );
		echo '</div><button class="button button-primary">' . esc_html__( 'Make the parcel', 'shop-desk' ) . '</button></form>';
	}

	private static function payers(): array {
		return array(
			'sender'   => __( 'The shop', 'shop-desk' ),
			'receiver' => __( 'The customer', 'shop-desk' ),
		);
	}

	private static function new_order( array $keep ): void {
		$value = function ( string $key ) use ( $keep ) {
			return $keep[ $key ] ?? '';
		};
		echo '<div class="sd-card"><h2>' . esc_html__( '1. Paste the customer\'s message', 'shop-desk' ) . '</h2>';
		self::form( 'read' );
		echo '<textarea name="chat" rows="5" aria-label="' . esc_attr__( 'Message', 'shop-desk' ) . '"></textarea><p><button class="button">' . esc_html__( 'Fill in the details', 'shop-desk' ) . '</button></p></form></div>';

		echo '<div class="sd-card"><h2>' . esc_html__( '2. Check and make the order', 'shop-desk' ) . '</h2>';
		self::form( 'new' );
		echo '<input type="hidden" name="form" value="' . esc_attr( str_replace( '-', '', wp_generate_uuid4() ) ) . '">';
		for ( $i = 0; $i < 5; $i++ ) {
			$product = ! empty( $keep['products'][ $i ] ) ? wc_get_product( $keep['products'][ $i ] ) : null;
			echo '<div class="sd-product"><select class="wc-product-search" name="products[' . (int) $i . ']" data-action="woocommerce_json_search_products_and_variations" data-allow_clear="true" data-placeholder="' . esc_attr__( 'Find a product', 'shop-desk' ) . '" aria-label="' . esc_attr__( 'Product', 'shop-desk' ) . '"><option value=""></option>';
			if ( $product ) {
				echo '<option value="' . (int) $product->get_id() . '" selected>' . esc_html( wp_strip_all_tags( $product->get_formatted_name() ) ) . '</option>';
			}
			echo '</select><input type="number" min="1" name="counts[' . (int) $i . ']" value="' . (int) ( ! empty( $keep['counts'][ $i ] ) ? $keep['counts'][ $i ] : 1 ) . '" aria-label="' . esc_attr__( 'Quantity', 'shop-desk' ) . '"></div>';
		}
		echo '<div class="sd-grid">';
		self::select( __( 'From', 'shop-desk' ), 'source', ChatOrders::sources(), (string) $value( 'source' ) );
		self::input( __( 'Name', 'shop-desk' ), 'name', $value( 'name' ) );
		self::input( __( 'Phone', 'shop-desk' ), 'phone', $value( 'phone' ) );
		self::input( __( 'E-mail', 'shop-desk' ), 'email', $value( 'email' ) );
		self::input( __( 'Town', 'shop-desk' ), 'city', $value( 'city' ) );
		self::input( __( 'Postcode', 'shop-desk' ), 'postcode', $value( 'postcode' ) );
		self::input( __( 'Address, office or locker', 'shop-desk' ), 'address', $value( 'address' ) );
		self::select(
			__( 'Payment', 'shop-desk' ),
			'payment',
			array(
				'cod'  => __( 'Cash on delivery', 'shop-desk' ),
				'bank' => __( 'Bank transfer', 'shop-desk' ),
			),
			(string) $value( 'payment' )
		);
		self::input( __( 'Delivery price, before tax', 'shop-desk' ), 'shipping', $value( 'shipping' ) );
		echo '</div><label>' . esc_html__( 'Note', 'shop-desk' ) . '<textarea name="note" rows="3">' . esc_textarea( (string) $value( 'rest' ) ) . '</textarea></label>';
		echo '<p>' . esc_html__( 'If there is an e-mail, WooCommerce sends the customer its usual message about the order.', 'shop-desk' ) . '</p>';
		echo '<button class="button button-primary">' . esc_html__( 'Make the order', 'shop-desk' ) . '</button></form></div>';
	}

	private static function settings(): void {
		self::form( 'settings' );
		foreach ( Settings::fields() as $id => $fields ) {
			$courier = Parcels::couriers()[ $id ] ?? null;
			if ( ! $courier ) {
				continue;
			}
			echo '<div class="sd-card"><h2>' . esc_html( $courier->name() ) . '</h2><p>';
			if ( $courier->can_create() ) {
				esc_html_e( 'Ready for making and following parcels.', 'shop-desk' );
			} elseif ( $courier->can_track() ) {
				esc_html_e( 'Ready for following parcels only.', 'shop-desk' );
			} else {
				esc_html_e( 'Not set up.', 'shop-desk' );
			}
			echo '</p><div class="sd-grid">';
			foreach ( $fields as $field => $info ) {
				$name = 'set[' . $id . '][' . $field . ']';
				if ( ! $info[1] ) {
					self::input( $info[0], $name, Settings::get( $id, $field ) );
					continue;
				}
				$saved = '' !== Settings::get( $id, $field );
				echo '<div><label>' . esc_html( $info[0] ) . '<input type="password" autocomplete="new-password" name="' . esc_attr( $name ) . '" placeholder="' . esc_attr( $saved ? __( 'saved', 'shop-desk' ) : '' ) . '"></label>';
				if ( $saved ) {
					echo '<label class="sd-check"><input type="checkbox" name="set[' . esc_attr( $id ) . '][' . esc_attr( $field ) . '_clear]" value="1"> ' . esc_html__( 'Delete the saved one', 'shop-desk' ) . '</label>';
				}
				echo '</div>';
			}
			echo '</div></div>';
		}
		echo '<div class="sd-card"><div class="sd-grid">';
		self::select( __( 'Who pays the courier', 'shop-desk' ), 'set[payer]', self::payers(), Settings::payer() );
		echo '</div><button class="button button-primary">' . esc_html__( 'Save', 'shop-desk' ) . '</button></div></form>';
	}
}
