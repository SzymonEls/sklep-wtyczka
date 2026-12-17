<?php
/**
 * PayU (woo-payu-payment-gateway): "Aktualizuj status płatności PayU" as an
 * order action and a bulk action on the order list.
 *
 * The status normally reaches the shop when PayU calls the notification URL
 * (WC_Payu_Gateways::gateway_ipn). This plugin does not touch that path. The
 * button asks the PayU API for the order (OpenPayU_Order::retrieve) and, when
 * the shop missed a notification, applies the status the way gateway_ipn
 * would, with PayU's own helpers and the same `_payu_order_status` meta. So a
 * notification that arrives later sees the status as already handled, as it
 * would after a repeated notification.
 *
 * Deliberately narrower than gateway_ipn:
 * - it only reads from PayU: no OpenPayU_Order::statusUpdate (accepting a
 *   payment) and no OpenPayU_Order::cancel, so it never moves money;
 * - CANCELED changes the order only while it still waits for payment;
 * - every check leaves a note with what PayU said and what was done.
 *
 * Written against PayU 2.12.3.
 *
 * @package SklepWtyczka
 */

defined( 'ABSPATH' ) || exit;

/**
 * Order action, bulk action and the status check behind them.
 */
class Sklep_Wtyczka_PayU_Status_Refresh {

	const ACTION = 'sklep_wtyczka_payu_refresh_status';

	/**
	 * Query arg carrying the bulk result to the notice.
	 */
	const RESULT_ARG = 'sklep_payu_refreshed';

	/**
	 * Most orders checked in one bulk action, so the request does not time out.
	 */
	const BULK_LIMIT = 50;

	/**
	 * Hooks.
	 */
	public static function init() {
		add_filter( 'woocommerce_order_actions', array( __CLASS__, 'add_order_action' ), 10, 2 );
		add_action( 'woocommerce_order_action_' . self::ACTION, array( __CLASS__, 'handle_order_action' ) );

		foreach ( array( 'edit-shop_order', 'woocommerce_page_wc-orders' ) as $screen ) {
			add_filter( 'bulk_actions-' . $screen, array( __CLASS__, 'add_bulk_action' ) );
			add_filter( 'handle_bulk_actions-' . $screen, array( __CLASS__, 'handle_bulk_action' ), 10, 3 );
		}
		add_action( 'admin_notices', array( __CLASS__, 'bulk_notice' ) );
		add_filter( 'woocommerce_gateway_title', array( __CLASS__, 'order_screen_gateway_title' ), 10, 2 );
	}

	/**
	 * "Płatność przez: Płatność online" on the order screen reads as
	 * "Płatność przez: PayU – Płatność online".
	 *
	 * Only while the order screen is displayed (GET): when the order is saved,
	 * WooCommerce stores the gateway title in the order (payment_method_title,
	 * shown in e-mails and My Account), and that must stay PayU's own.
	 *
	 * @param string $title      Gateway title.
	 * @param string $gateway_id Gateway ID.
	 * @return string
	 */
	public static function order_screen_gateway_title( $title, $gateway_id = '' ) {
		if ( ! is_admin() || wp_doing_ajax() || ! isset( $_SERVER['REQUEST_METHOD'] ) || 'GET' !== $_SERVER['REQUEST_METHOD'] ) {
			return $title;
		}
		if ( ! class_exists( '\Payu\PaymentGateway\Gateways\WC_Payu_Gateways' ) || ! method_exists( '\Payu\PaymentGateway\Gateways\WC_Payu_Gateways', 'gateways_list' ) ) {
			return $title;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || ! in_array( $screen->id, array( 'shop_order', 'woocommerce_page_wc-orders' ), true ) ) {
			return $title;
		}
		$gateways = \Payu\PaymentGateway\Gateways\WC_Payu_Gateways::gateways_list();
		if ( ! is_string( $title ) || ! isset( $gateways[ $gateway_id ] ) || false !== stripos( $title, 'payu' ) ) {
			return $title;
		}
		return 'PayU – ' . $title;
	}

	/**
	 * Whether PayU is active in a version with what this class uses.
	 *
	 * @return bool
	 */
	private static function payu_available() {
		return class_exists( '\Payu\PaymentGateway\WC_Payu' )
			&& class_exists( '\Payu\PaymentGateway\Gateways\WC_Payu_Gateways' )
			&& class_exists( 'OpenPayU_Order' )
			&& class_exists( 'OpenPayuOrderStatus' )
			&& method_exists( '\Payu\PaymentGateway\WC_Payu', 'payu_status_available_in_wc_order' )
			&& method_exists( '\Payu\PaymentGateway\WC_Payu', 'payu_status_add_to_wc_order' )
			&& method_exists( '\Payu\PaymentGateway\Gateways\WC_Payu_Gateways', 'gateways_list' );
	}

	/**
	 * Whether the order was paid with a PayU gateway.
	 *
	 * @param mixed $order Order.
	 * @return bool
	 */
	private static function is_payu_order( $order ) {
		if ( ! $order instanceof WC_Order ) {
			return false;
		}
		$gateways = \Payu\PaymentGateway\Gateways\WC_Payu_Gateways::gateways_list();
		return isset( $gateways[ $order->get_payment_method() ] );
	}

	/**
	 * Adds the action to the order screen's "Akcje zamówienia" box.
	 *
	 * @param array         $actions Actions.
	 * @param WC_Order|null $order   Order (WooCommerce passes it since 8.x).
	 * @return array
	 */
	public static function add_order_action( $actions, $order = null ) {
		if ( ! $order instanceof WC_Order ) {
			global $theorder;
			$order = $theorder;
		}
		if ( ! is_array( $actions ) || ! self::payu_available() || ! self::is_payu_order( $order ) ) {
			return $actions;
		}
		$actions[ self::ACTION ] = __( 'Aktualizuj status płatności PayU', 'sklep-wtyczka' );
		return $actions;
	}

	/**
	 * Runs the order action. The result goes to the order notes.
	 *
	 * @param WC_Order $order Order.
	 */
	public static function handle_order_action( $order ) {
		if ( ! $order instanceof WC_Order || ! current_user_can( 'edit_shop_order', $order->get_id() ) ) {
			return;
		}
		self::refresh( $order->get_id() );
	}

	/**
	 * Adds the bulk action on the order list.
	 *
	 * @param array $actions Bulk actions.
	 * @return array
	 */
	public static function add_bulk_action( $actions ) {
		if ( ! is_array( $actions ) || ! self::payu_available() ) {
			return $actions;
		}
		$actions[ self::ACTION ] = __( 'Aktualizuj status płatności PayU', 'sklep-wtyczka' );
		return $actions;
	}

	/**
	 * Runs the bulk action and carries the counts to the notice.
	 *
	 * @param string $redirect Redirect URL.
	 * @param string $action   Chosen action.
	 * @param array  $ids      Order IDs.
	 * @return string
	 */
	public static function handle_bulk_action( $redirect, $action, $ids ) {
		if ( self::ACTION !== $action ) {
			return $redirect;
		}

		$counts = array(
			'changed'   => 0,
			'unchanged' => 0,
			'skipped'   => 0,
			'error'     => 0,
		);
		$ids    = array_map( 'absint', (array) $ids );

		if ( self::payu_available() ) {
			foreach ( array_slice( $ids, 0, self::BULK_LIMIT ) as $order_id ) {
				if ( ! current_user_can( 'edit_shop_order', $order_id ) ) {
					++$counts['skipped'];
					continue;
				}
				$result = self::refresh( $order_id );
				++$counts[ $result ];
			}
			$counts['skipped'] += max( 0, count( $ids ) - self::BULK_LIMIT );
		} else {
			$counts['skipped'] = count( $ids );
		}

		$redirect = remove_query_arg( self::RESULT_ARG, $redirect );
		return add_query_arg( self::RESULT_ARG, implode( '-', array_values( $counts ) ), $redirect );
	}

	/**
	 * Notice after the bulk action.
	 */
	public static function bulk_notice() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display only.
		if ( empty( $_GET[ self::RESULT_ARG ] ) || ! current_user_can( 'edit_shop_orders' ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display only.
		$parts = array_map( 'absint', explode( '-', sanitize_text_field( wp_unslash( $_GET[ self::RESULT_ARG ] ) ) ) );
		$parts = array_pad( $parts, 4, 0 );

		$lines = array(
			/* translators: %d: number of orders. */
			sprintf( __( 'Zmieniono status: %d', 'sklep-wtyczka' ), $parts[0] ),
			/* translators: %d: number of orders. */
			sprintf( __( 'Bez zmian: %d', 'sklep-wtyczka' ), $parts[1] ),
		);
		if ( $parts[2] ) {
			/* translators: 1: number of orders, 2: bulk limit. */
			$lines[] = sprintf( __( 'Pominięte (nie PayU, brak uprawnień albo ponad limit %2$d naraz): %1$d', 'sklep-wtyczka' ), $parts[2], self::BULK_LIMIT );
		}
		if ( $parts[3] ) {
			/* translators: %d: number of orders. */
			$lines[] = sprintf( __( 'Błędy (szczegóły w notatkach zamówień): %d', 'sklep-wtyczka' ), $parts[3] );
		}

		printf(
			'<div class="notice notice-%s is-dismissible"><p><strong>%s</strong> %s</p></div>',
			$parts[3] ? 'warning' : 'success',
			esc_html__( 'Status płatności PayU:', 'sklep-wtyczka' ),
			esc_html( implode( ' · ', $lines ) )
		);
	}

	/**
	 * Asks PayU for the order's payment and applies a status the shop missed.
	 *
	 * @param int $order_id Order.
	 * @return string changed, unchanged, skipped or error.
	 */
	public static function refresh( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! self::is_payu_order( $order ) ) {
			return 'skipped';
		}

		$transaction_id = (string) $order->get_transaction_id();
		if ( '' === $transaction_id ) {
			$order->add_order_note( __( '[PayU] Sprawdzenie statusu: zamówienie nie ma identyfikatora płatności PayU (płatność nie została utworzona).', 'sklep-wtyczka' ) );
			return 'unchanged';
		}

		try {
			$gateways = WC()->payment_gateways()->payment_gateways();
			$gateway  = isset( $gateways[ $order->get_payment_method() ] ) ? $gateways[ $order->get_payment_method() ] : null;
			if ( ! $gateway instanceof \Payu\PaymentGateway\Gateways\WC_Payu_Gateways || ! method_exists( $gateway, 'init_OpenPayU' ) ) {
				throw new \RuntimeException( __( 'nie znaleziono bramki PayU tego zamówienia', 'sklep-wtyczka' ) );
			}
			$gateway->init_OpenPayU( $order->get_currency() );

			$response = OpenPayU_Order::retrieve( $transaction_id )->getResponse();
			$payu     = ( is_object( $response ) && ! empty( $response->orders ) && is_array( $response->orders ) ) ? $response->orders[0] : null;
			if ( ! is_object( $payu ) || empty( $payu->status ) ) {
				throw new \RuntimeException( __( 'PayU nie zwróciło statusu', 'sklep-wtyczka' ) );
			}
			$status = (string) $payu->status;
		} catch ( \Throwable $e ) {
			$order->add_order_note(
				/* translators: 1: PayU order ID, 2: error. */
				sprintf( __( '[PayU] Sprawdzenie statusu płatności %1$s nie powiodło się: %2$s', 'sklep-wtyczka' ), $transaction_id, $e->getMessage() )
			);
			return 'error';
		}

		// Fresh copy: a notification may have changed the order while PayU answered.
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order ) {
			return 'error';
		}

		try {
			list( $changed, $what ) = self::apply( $order, $status, $transaction_id );
		} catch ( \Throwable $e ) {
			$changed = null;
			/* translators: %s: error. */
			$what = sprintf( __( 'błąd przy zmianie zamówienia: %s', 'sklep-wtyczka' ), $e->getMessage() );
		}

		$order->add_order_note(
			/* translators: 1: PayU order ID, 2: PayU status, 3: what was done. */
			sprintf( __( '[PayU] Ręczne sprawdzenie statusu płatności %1$s: %2$s. %3$s', 'sklep-wtyczka' ), $transaction_id, $status, $what )
		);

		if ( null === $changed ) {
			return 'error';
		}
		return $changed ? 'changed' : 'unchanged';
	}

	/**
	 * Applies the PayU status like WC_Payu_Gateways::gateway_ipn, without
	 * calling the PayU API.
	 *
	 * @param WC_Order $order          Order.
	 * @param string   $status         PayU status.
	 * @param string   $transaction_id PayU order ID.
	 * @return array{0: bool, 1: string} Whether the order changed, and what was done.
	 */
	private static function apply( WC_Order $order, $status, $transaction_id ) {
		$wc_payu  = 'Payu\PaymentGateway\WC_Payu';
		$settings = get_option( 'payu_settings_option_name', array() );
		$settings = is_array( $settings ) ? $settings : array();

		if ( $wc_payu::payu_status_available_in_wc_order( OpenPayuOrderStatus::STATUS_COMPLETED, $order ) ) {
			return array( false, __( 'Płatność była już wcześniej zapisana jako opłacona – bez zmian.', 'sklep-wtyczka' ) );
		}

		$before = $order->get_status();

		switch ( $status ) {
			case OpenPayuOrderStatus::STATUS_COMPLETED:
				if ( ! $order->payment_complete( $transaction_id ) ) {
					return array( null, __( 'Nie udało się oznaczyć zamówienia jako opłacone.', 'sklep-wtyczka' ) );
				}
				$wc_payu::payu_status_add_to_wc_order( $status . '|' . $transaction_id, $order );
				break;

			case OpenPayuOrderStatus::STATUS_CANCELED:
				$waiting = array_filter(
					array(
						'pending',
						'on-hold',
						'payu-waiting',
						isset( $settings['global_default_on_hold_status'] ) ? (string) $settings['global_default_on_hold_status'] : '',
					)
				);
				if ( ! $order->has_status( $waiting ) ) {
					/* translators: %s: order status. */
					return array( false, sprintf( __( 'Zamówienie ma status „%s”, a nie oczekuje na płatność – bez zmian.', 'sklep-wtyczka' ), wc_get_order_status_name( $before ) ) );
				}
				if ( ! isset( $settings['global_repayment'] ) ) {
					$new = isset( $settings['global_after_canceled_payment_status'] ) ? $settings['global_after_canceled_payment_status'] : 'failed';
					$new = apply_filters( 'woocommerce_payu_status_cancelled', $new, $order );
				} else {
					$new = 'failed';
				}
				if ( ! $order->update_status( $new, __( 'Payment has been cancelled.', 'woo-payu-payment-gateway' ) ) ) { // phpcs:ignore WordPress.WP.I18n.TextDomainMismatch -- Same note as PayU's.
					return array( null, __( 'Nie udało się zmienić statusu zamówienia.', 'sklep-wtyczka' ) );
				}
				$wc_payu::payu_status_add_to_wc_order( $status . '|' . $transaction_id, $order );
				break;

			case OpenPayuOrderStatus::STATUS_WAITING_FOR_CONFIRMATION:
				if ( $order->has_status( 'cancelled' ) ) {
					return array( false, __( 'Zamówienie jest anulowane, a płatność czeka w PayU na odbiór – odrzuć ją w panelu PayU.', 'sklep-wtyczka' ) );
				}
				// Recorded so PayU's own "Receive payment" / "Discard payment" buttons can show.
				$wc_payu::payu_status_add_to_wc_order( $status . '|' . $transaction_id, $order );
				if ( isset( $settings['global_repayment'] ) ) {
					return array( false, __( 'Płatność czeka w PayU na odbiór. Przy włączonej ponownej płatności PayU odbiera ją automatycznie po powiadomieniu; ten przycisk nie odbiera płatności – zrób to w panelu PayU.', 'sklep-wtyczka' ) );
				}
				if ( ! $order->has_status( 'payu-waiting' ) ) {
					$order->update_status( 'payu-waiting', __( 'Payment has been put on hold - merchant must approve this payment manually.', 'woo-payu-payment-gateway' ) ); // phpcs:ignore WordPress.WP.I18n.TextDomainMismatch -- Same note as PayU's.
				}
				break;

			default:
				// NEW, PENDING and anything else: nothing to apply yet.
				return array( false, __( 'Płatność nie jest jeszcze rozstrzygnięta – bez zmian.', 'sklep-wtyczka' ) );
		}

		$after = wc_get_order( $order->get_id() );
		$after = $after instanceof WC_Order ? $after->get_status() : $before;
		if ( $after === $before ) {
			return array( false, __( 'Status zamówienia bez zmian.', 'sklep-wtyczka' ) );
		}
		return array(
			true,
			/* translators: 1: old order status, 2: new order status. */
			sprintf( __( 'Status zamówienia: %1$s → %2$s.', 'sklep-wtyczka' ), wc_get_order_status_name( $before ), wc_get_order_status_name( $after ) ),
		);
	}
}
