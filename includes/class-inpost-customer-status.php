<?php
/**
 * InPost PL (inpost-for-woocommerce): shipment status for the customer on
 * the My Account order page, right under "Zamówienie nr … jest obecnie …".
 *
 * Shows what the order already has saved, never asks the InPost API: the
 * status InPost keeps in `_shipx_shipment_object` (updated by its webhook or
 * by refreshing in admin) and the tracking number with a link to InPost's
 * tracking page. Nothing is shown until the shipment has a tracking number,
 * so an unpaid or unsent shipment stays hidden.
 *
 * Written against InPost PL 2.0.2.
 *
 * @package SklepWtyczka
 */

defined( 'ABSPATH' ) || exit;

/**
 * InPost status on the customer's order page.
 */
class Sklep_Wtyczka_InPost_Customer_Status {

	const TRACKING_URL = 'https://inpost.pl/sledzenie-przesylek?number=';

	/**
	 * Hooks.
	 */
	public static function init() {
		// Before the order details table (WooCommerce prints it at priority 10).
		add_action( 'woocommerce_view_order', array( __CLASS__, 'output' ), 5 );
	}

	/**
	 * Prints the InPost status of the order.
	 *
	 * @param int $order_id Order.
	 */
	public static function output( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order ) {
			return;
		}

		try {
			$shipment = $order->get_meta( '_shipx_shipment_object' );
			$internal = ( is_object( $shipment ) && method_exists( $shipment, 'getInternalData' ) ) ? $shipment->getInternalData() : null;

			$tracking = (string) $order->get_meta( '_easypack_parcel_tracking' );
			if ( '' === $tracking && is_object( $internal ) && method_exists( $internal, 'getTrackingNumber' ) ) {
				$tracking = (string) $internal->getTrackingNumber();
			}
			if ( '' === $tracking ) {
				return;
			}

			$title = '';
			$since = 0;
			if ( is_object( $internal ) ) {
				$title = method_exists( $internal, 'getStatusTitle' ) ? (string) $internal->getStatusTitle() : '';
				$since = method_exists( $internal, 'getStatusChangedTimestamp' ) ? (int) $internal->getStatusChangedTimestamp() : 0;
			}
		} catch ( \Throwable $e ) {
			return;
		}

		echo '<p class="sklep-wtyczka-inpost-status">';
		if ( '' !== $title ) {
			echo esc_html__( 'Status przesyłki InPost:', 'sklep-wtyczka' ) . ' <mark class="order-status">' . esc_html( $title ) . '</mark>';
			if ( $since > 0 ) {
				echo ' (' . esc_html( wp_date( get_option( 'date_format' ) . ', ' . get_option( 'time_format' ), $since ) ) . ')';
			}
			echo '.<br>';
		}
		printf(
			/* translators: %s: tracking number with a link. */
			esc_html__( 'Numer przesyłki: %s', 'sklep-wtyczka' ),
			'<a href="' . esc_url( self::TRACKING_URL . rawurlencode( $tracking ) ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( $tracking ) . '</a>'
		);
		echo '</p>';
	}
}
