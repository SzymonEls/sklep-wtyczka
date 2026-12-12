<?php
/**
 * InPost PL (inpost-for-woocommerce): the "Inpost status" column on the
 * orders list shows the first shipment that was actually created.
 *
 * InPost keeps the first shipment in the `_shipx_shipment_object` meta and
 * every later one ("dodatkowa przesyłka") in `_easypack_additional_packages`,
 * oldest first, as `[ [ service => [ inpost_id, status, apistatus,
 * ref_number, args, tracking ] ], … ]`. The column only ever looks at the
 * first shipment, so when that one failed (no funds: status
 * `offer_selected`) it keeps saying "nie utworzono", even after an
 * additional shipment went through.
 *
 * Here the column output is buffered and, when the first shipment has no
 * tracking number, replaced with the first additional shipment that has one.
 * Written against InPost PL 2.0.2.
 *
 * @package SklepWtyczka
 */

defined( 'ABSPATH' ) || exit;

/**
 * Orders list column fix.
 */
class Sklep_Wtyczka_InPost_Orders_List {

	const COLUMN = 'easypack_shipping_statuses';

	/**
	 * ShipX statuses of a shipment that is not (yet) paid for and created.
	 */
	const NOT_CREATED_STATUSES = array( '', 'created', 'offers_prepared', 'offer_selected' );

	/**
	 * How often a shipment without a tracking number is asked about in the API.
	 */
	const REFRESH_INTERVAL = 10 * MINUTE_IN_SECONDS;

	/**
	 * Whether output of the current cell is being buffered.
	 *
	 * @var bool
	 */
	private static $buffering = false;

	/**
	 * Hooks in around InPost's column callback (priority 11).
	 */
	public static function init() {
		if ( ! is_admin() ) {
			return;
		}
		foreach ( array( 'manage_shop_order_posts_custom_column', 'manage_woocommerce_page_wc-orders_custom_column' ) as $hook ) {
			add_action( $hook, array( __CLASS__, 'start' ), 10, 2 );
			add_action( $hook, array( __CLASS__, 'finish' ), 12, 2 );
		}
	}

	/**
	 * Whether InPost PL is active.
	 *
	 * @return bool
	 */
	private static function inpost_available() {
		return function_exists( 'EasyPack_Helper' ) && function_exists( 'EasyPack_API' ) && function_exists( 'EasyPack' );
	}

	/**
	 * Starts buffering the InPost cell.
	 *
	 * @param string       $column Column.
	 * @param int|WC_Order $order  Post ID (legacy screen) or order (HPOS).
	 */
	public static function start( $column, $order ) {
		if ( self::COLUMN !== $column || self::$buffering || ! self::inpost_available() ) {
			return;
		}
		self::$buffering = true;
		ob_start();
	}

	/**
	 * Prints the InPost cell, replaced when a later shipment is the one to show.
	 *
	 * @param string       $column Column.
	 * @param int|WC_Order $order  Post ID (legacy screen) or order (HPOS).
	 */
	public static function finish( $column, $order ) {
		if ( self::COLUMN !== $column || ! self::$buffering ) {
			return;
		}
		self::$buffering = false;
		$original        = ob_get_clean();

		$replacement = null;
		try {
			$replacement = self::render( $order );
		} catch ( \Throwable $e ) {
			$replacement = null;
		}

		echo null !== $replacement ? $replacement : $original; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in render(), the original comes from InPost.
	}

	/**
	 * Cell HTML showing the first created additional shipment, or null to keep
	 * InPost's own output.
	 *
	 * @param int|WC_Order $order Post ID or order.
	 * @return string|null
	 */
	private static function render( $order ) {
		$order = $order instanceof WC_Order ? $order : wc_get_order( absint( $order ) );
		if ( ! $order ) {
			return null;
		}
		$order_id = $order->get_id();
		$helper   = EasyPack_Helper();

		// No shipment yet, or the first one has a tracking number: InPost shows it right.
		if ( empty( $helper->get_woo_order_meta( $order_id, '_easypack_status' ) ) ) {
			return null;
		}
		if ( '' !== (string) $helper->get_tracking_number_from_meta( $order_id ) ) {
			return null;
		}

		$packages = $helper->get_saved_additional_packages( $order_id );
		if ( ! is_array( $packages ) || empty( $packages ) ) {
			return null;
		}

		$packages = self::refresh_packages( $order, $packages );
		$found    = self::first_created( $packages );
		if ( null === $found ) {
			return null;
		}

		list( $position, $service, $data ) = $found;

		$tracking     = (string) $data['tracking'];
		$tracking_url = $helper->get_tracking_url();
		$title        = apply_filters(
			'sklep_wtyczka_inpost_service_title',
			ucfirst( str_replace( '_', ' ', (string) $service ) ),
			$service,
			$order
		);
		$status       = isset( $data['status'] ) ? (string) $data['status'] : '';

		$html  = '<div class="inpost-status-inside-td">';
		$html .= esc_html( $title ) . ' ';
		$html .= sprintf(
			'<a target="_blank" href="%s">%s</a>',
			esc_url( $tracking_url . rawurlencode( $tracking ) ),
			esc_html( $tracking )
		);
		if ( '' !== $status ) {
			$html .= '<br>' . esc_html( $status );
		}
		$html .= '<br><small style="color:#646970">' . esc_html(
			sprintf(
				/* translators: %d: number of the additional shipment, counted from 1. */
				__( 'Pierwsza przesyłka nie została utworzona – pokazano dodatkową nr %d.', 'sklep-wtyczka' ),
				$position
			)
		) . '</small>';

		$others = count( $packages ) - 1;
		if ( $others > 0 ) {
			$html .= '<br><small>' . esc_html(
				sprintf(
					/* translators: %d: number of other additional shipments. */
					_n( 'Inne dodatkowe przesyłki: %d', 'Inne dodatkowe przesyłki: %d', $others, 'sklep-wtyczka' ),
					$others
				)
			) . '</small>';
		}
		$html .= '</div>';

		return apply_filters( 'sklep_wtyczka_inpost_orders_list_html', $html, $order, $data, $service );
	}

	/**
	 * First additional shipment with a tracking number.
	 *
	 * @param array $packages Additional packages.
	 * @return array|null [ position from 1, service, data ].
	 */
	private static function first_created( array $packages ) {
		$position = 0;
		foreach ( $packages as $package ) {
			if ( ! is_array( $package ) ) {
				continue;
			}
			foreach ( $package as $service => $data ) {
				++$position;
				if ( is_array( $data ) && ! empty( $data['tracking'] ) ) {
					return array( $position, $service, $data );
				}
			}
		}
		return null;
	}

	/**
	 * Asks the API about additional shipments saved without a tracking number
	 * (InPost waits only 3 seconds for it) and stores what it learns, so the
	 * question is asked at most once per REFRESH_INTERVAL and never again once
	 * the number is there.
	 *
	 * Stops at the first shipment that has a tracking number: later ones do
	 * not change what is shown.
	 *
	 * @param WC_Order $order    Order.
	 * @param array    $packages Additional packages.
	 * @return array Packages, updated.
	 */
	private static function refresh_packages( WC_Order $order, array $packages ) {
		$changed        = false;
		$status_service = null;

		foreach ( $packages as $index => $package ) {
			if ( ! is_array( $package ) ) {
				continue;
			}
			foreach ( $package as $service => $data ) {
				if ( ! is_array( $data ) ) {
					continue;
				}
				if ( ! empty( $data['tracking'] ) ) {
					break 2;
				}
				if ( empty( $data['inpost_id'] ) ) {
					continue;
				}

				$transient = 'sklep_wtyczka_inpost_' . md5( (string) $data['inpost_id'] );
				if ( get_transient( $transient ) ) {
					continue;
				}
				set_transient( $transient, 1, self::REFRESH_INTERVAL );

				try {
					$response = EasyPack_API()->customer_parcel_get_by_id( $data['inpost_id'] );
				} catch ( \Throwable $e ) {
					continue;
				}
				if ( ! is_array( $response ) ) {
					continue;
				}

				if ( ! empty( $response['status'] ) && $response['status'] !== ( $data['apistatus'] ?? '' ) ) {
					if ( null === $status_service ) {
						$status_service = EasyPack()->get_shipment_status_service();
					}
					$description = $status_service->getStatusDescription( $response['status'] );

					$packages[ $index ][ $service ]['apistatus'] = sanitize_text_field( $response['status'] );
					if ( $description ) {
						$packages[ $index ][ $service ]['status'] = $description;
					}
					$changed = true;
				}

				$tracking = $response['parcels'][0]['tracking_number'] ?? ( $response['tracking_number'] ?? '' );
				if ( ! empty( $tracking ) ) {
					$packages[ $index ][ $service ]['tracking'] = sanitize_text_field( $tracking );
					$changed                                    = true;
					break 2;
				}
			}
		}

		if ( $changed ) {
			$order->update_meta_data( '_easypack_additional_packages', $packages );
			$order->save();
		}

		return $packages;
	}
}
