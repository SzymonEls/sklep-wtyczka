<?php
/**
 * InPost PL (inpost-for-woocommerce): "Anuluj przesyłkę" button for a first
 * shipment that was not created because of missing funds.
 *
 * InPost keeps the first shipment of an order in a few order meta fields
 * (`_shipx_shipment_object`, `_easypack_status`, …). When the shipment ends
 * up as `offer_selected` (no funds in Manager Paczek) the slot stays taken
 * and the only way on is an "additional" shipment. The button cancels the
 * shipment in the ShipX API and clears those fields, so InPost treats the
 * order as one without a shipment and the next one becomes the main one.
 *
 * Written against InPost PL 2.0.2.
 *
 * @package SklepWtyczka
 */

defined( 'ABSPATH' ) || exit;

/**
 * Cancel button and its AJAX handler.
 */
class Sklep_Wtyczka_InPost_Cancel_Shipment {

	const AJAX_ACTION = 'sklep_wtyczka_inpost_cancel';
	const NONCE       = 'sklep_wtyczka_inpost_cancel';

	/**
	 * Order meta of the first shipment. Locker choice and additional packages stay.
	 */
	const SHIPMENT_META_KEYS = array(
		'_shipx_shipment_object',
		'_easypack_status',
		'_easypack_parcel_tracking',
		'_easypack_parcel_create_args',
		'_easypack_return_tracking',
		'_easypack_dispatched',
		'easypack_webhook_status',
		'inpost_pl_tracking_number_sent',
	);

	/**
	 * Where canceled shipments are recorded.
	 */
	const HISTORY_META_KEY = '_sklep_wtyczka_inpost_canceled';

	/**
	 * ShipX statuses of a shipment that is not paid for, which may be canceled.
	 */
	const CANCELABLE_STATUSES = array( 'created', 'offers_prepared', 'offer_selected' );

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
		add_action( 'wp_ajax_' . self::AJAX_ACTION, array( __CLASS__, 'ajax_cancel' ) );
	}

	/**
	 * Whether InPost PL is active.
	 *
	 * @return bool
	 */
	private static function inpost_available() {
		return function_exists( 'EasyPack' ) && function_exists( 'EasyPack_API' ) && function_exists( 'EasyPack_Helper' );
	}

	/**
	 * Order being edited on the current screen, or 0.
	 *
	 * @return int
	 */
	private static function current_order_id() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen ) {
			return 0;
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Screen detection only.
		if ( 'shop_order' === $screen->id && isset( $_GET['post'] ) ) {
			return absint( $_GET['post'] );
		}
		if ( 'woocommerce_page_wc-orders' === $screen->id && isset( $_GET['action'], $_GET['id'] ) && 'edit' === $_GET['action'] ) {
			return absint( $_GET['id'] );
		}
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		return 0;
	}

	/**
	 * Loads the button script on the order edit screen.
	 */
	public static function enqueue() {
		if ( ! self::inpost_available() || ! current_user_can( 'edit_shop_orders' ) ) {
			return;
		}
		$order_id = self::current_order_id();
		if ( ! $order_id ) {
			return;
		}

		wp_enqueue_script(
			'sklep-wtyczka-inpost-cancel',
			SKLEP_WTYCZKA_URL . 'assets/inpost-cancel.js',
			array( 'jquery' ),
			SKLEP_WTYCZKA_VERSION,
			true
		);
		wp_localize_script(
			'sklep-wtyczka-inpost-cancel',
			'sklepWtyczkaInpostCancel',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'action'  => self::AJAX_ACTION,
				'nonce'   => wp_create_nonce( self::NONCE ),
				'orderId' => $order_id,
				'i18n'    => array(
					'button'  => __( 'Anuluj przesyłkę', 'sklep-wtyczka' ),
					'confirm' => __( 'Anulować tę przesyłkę w InPost i zwolnić miejsce na nową? Następna utworzona przesyłka będzie główną przesyłką zamówienia.', 'sklep-wtyczka' ),
					'working' => __( 'Anulowanie…', 'sklep-wtyczka' ),
					'error'   => __( 'Nie udało się anulować przesyłki.', 'sklep-wtyczka' ),
				),
			)
		);
	}

	/**
	 * AJAX: cancels the first shipment and clears its slot.
	 */
	public static function ajax_cancel() {
		check_ajax_referer( self::NONCE, 'nonce' );

		if ( ! current_user_can( 'edit_shop_orders' ) ) {
			wp_send_json_error( array( 'message' => __( 'Brak uprawnień.', 'sklep-wtyczka' ) ), 403 );
		}
		if ( ! self::inpost_available() ) {
			wp_send_json_error( array( 'message' => __( 'Wtyczka InPost PL nie jest aktywna.', 'sklep-wtyczka' ) ) );
		}

		$order_id = isset( $_POST['order_id'] ) ? absint( $_POST['order_id'] ) : 0;
		$order    = $order_id ? wc_get_order( $order_id ) : null;
		if ( ! $order ) {
			wp_send_json_error( array( 'message' => __( 'Nie znaleziono zamówienia.', 'sklep-wtyczka' ) ) );
		}

		$shipment = EasyPack()->get_shipment_service()->get_shipment_by_order_id( $order_id );
		if ( ! is_object( $shipment ) || ! method_exists( $shipment, 'getInternalData' ) || ! is_object( $shipment->getInternalData() ) ) {
			wp_send_json_error( array( 'message' => __( 'To zamówienie nie ma przesyłki InPost.', 'sklep-wtyczka' ) ) );
		}
		$inpost_id = (string) $shipment->getInternalData()->getInpostId();
		if ( '' === $inpost_id ) {
			wp_send_json_error( array( 'message' => __( 'Przesyłka nie ma identyfikatora InPost.', 'sklep-wtyczka' ) ) );
		}

		// What the shipment is now, not what was saved: it may have been paid for in Manager Paczek meanwhile.
		$status = self::api_status( $inpost_id );
		if ( is_wp_error( $status ) ) {
			wp_send_json_error( array( 'message' => $status->get_error_message() ) );
		}

		if ( 'canceled' !== $status ) {
			if ( ! in_array( $status, self::CANCELABLE_STATUSES, true ) ) {
				wp_send_json_error(
					array(
						'message' => sprintf(
							/* translators: %s: ShipX status. */
							__( 'Tej przesyłki nie można anulować: ma status „%s” (np. została już opłacona). Odśwież stronę.', 'sklep-wtyczka' ),
							$status
						),
					)
				);
			}

			// InPost's client treats the empty 204 answer to DELETE as an error, so the outcome
			// is read back from the API instead of from this call.
			$cancel_error = '';
			try {
				EasyPack_API()->customer_parcel_cancel( $inpost_id );
			} catch ( \Throwable $e ) {
				$cancel_error = $e->getMessage();
			}

			$status = self::api_status( $inpost_id );
			if ( 'canceled' !== $status ) {
				$message = __( 'InPost nie anulował przesyłki.', 'sklep-wtyczka' );
				if ( '' !== $cancel_error ) {
					$message .= ' ' . $cancel_error;
				} elseif ( is_wp_error( $status ) ) {
					$message .= ' ' . $status->get_error_message();
				}
				wp_send_json_error( array( 'message' => wp_strip_all_tags( $message ) ) );
			}
		}

		self::clear_slot( $order, $inpost_id, (string) $shipment->getInternalData()->getStatus() );

		wp_send_json_success();
	}

	/**
	 * Current ShipX status of a shipment.
	 *
	 * @param string $inpost_id ShipX shipment ID.
	 * @return string|WP_Error
	 */
	private static function api_status( $inpost_id ) {
		try {
			$response = EasyPack_API()->customer_parcel_get_by_id( $inpost_id );
		} catch ( \Throwable $e ) {
			return new WP_Error( 'inpost_api', wp_strip_all_tags( $e->getMessage() ) );
		}
		if ( ! is_array( $response ) || empty( $response['status'] ) ) {
			return new WP_Error( 'inpost_api', __( 'API InPost nie zwróciło statusu przesyłki.', 'sklep-wtyczka' ) );
		}
		return (string) $response['status'];
	}

	/**
	 * Records the canceled shipment and removes it from the order.
	 *
	 * @param WC_Order $order        Order.
	 * @param string   $inpost_id    ShipX shipment ID.
	 * @param string   $saved_status Status InPost had saved.
	 */
	private static function clear_slot( WC_Order $order, $inpost_id, $saved_status ) {
		$history = $order->get_meta( self::HISTORY_META_KEY );
		$history = is_array( $history ) ? $history : array();

		$history[] = array(
			'inpost_id'   => $inpost_id,
			'status'      => $saved_status,
			'canceled_at' => time(),
			'user_id'     => get_current_user_id(),
		);
		$order->update_meta_data( self::HISTORY_META_KEY, $history );

		foreach ( self::SHIPMENT_META_KEYS as $key ) {
			$order->delete_meta_data( $key );
		}

		$order->add_order_note(
			sprintf(
				/* translators: %s: ShipX shipment ID. */
				__( 'Przesyłka InPost %s (nieopłacona) została anulowana, miejsce na przesyłkę zwolnione.', 'sklep-wtyczka' ),
				$inpost_id
			),
			false,
			true
		);
		$order->save();

		// With HPOS, InPost falls back to post meta when the order has no value.
		foreach ( self::SHIPMENT_META_KEYS as $key ) {
			delete_post_meta( $order->get_id(), $key );
		}
	}
}
