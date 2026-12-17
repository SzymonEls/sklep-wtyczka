<?php
/**
 * Order status "Zwrot w trakcie" (wc-zwrot-w-trakcie).
 *
 * - shows like WooCommerce's own statuses: in the order's status list, as a
 *   view above the order list, in the bulk action "Zmień status na…", and to
 *   the customer in My Account;
 * - counts as paid, so reports keep the sale until it is refunded and the
 *   customer is not asked to pay;
 * - sends no e-mail;
 * - when this plugin is deactivated, its orders go back to "Zrealizowane"
 *   with a note, without the "Zrealizowane" e-mail or other status-change
 *   hooks, because WooCommerce would not list them under an unknown status.
 *
 * @package SklepWtyczka
 */

defined( 'ABSPATH' ) || exit;

/**
 * "Zwrot w trakcie" status.
 */
class Sklep_Wtyczka_Return_Status {

	/**
	 * Status slug, without wc-. With wc- it must fit 20 characters.
	 */
	const STATUS = 'zwrot-w-trakcie';

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'init', array( __CLASS__, 'register' ) );
		add_filter( 'wc_order_statuses', array( __CLASS__, 'add_to_statuses' ) );
		add_filter( 'woocommerce_order_is_paid_statuses', array( __CLASS__, 'add_status' ) );

		foreach ( array( 'edit-shop_order', 'woocommerce_page_wc-orders' ) as $screen ) {
			add_filter( 'bulk_actions-' . $screen, array( __CLASS__, 'add_bulk_action' ), 20 );
		}
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'admin_color' ), 20 );
	}

	/**
	 * Name of the status.
	 *
	 * @return string
	 */
	public static function label() {
		return __( 'Zwrot w trakcie', 'sklep-wtyczka' );
	}

	/**
	 * Registers the status with WordPress (needed for orders stored as posts).
	 */
	public static function register() {
		register_post_status(
			'wc-' . self::STATUS,
			array(
				'label'                     => self::label(),
				'public'                    => false,
				'exclude_from_search'       => false,
				'show_in_admin_all_list'    => true,
				'show_in_admin_status_list' => true,
				/* translators: %s: number of orders. */
				'label_count'               => _n_noop( 'Zwrot w trakcie <span class="count">(%s)</span>', 'Zwrot w trakcie <span class="count">(%s)</span>', 'sklep-wtyczka' ),
			)
		);
	}

	/**
	 * Adds the status to WooCommerce's list, right after "Zrealizowane".
	 *
	 * @param array $statuses Statuses keyed wc-…
	 * @return array
	 */
	public static function add_to_statuses( $statuses ) {
		if ( ! is_array( $statuses ) ) {
			return $statuses;
		}
		$result = array();
		foreach ( $statuses as $key => $name ) {
			$result[ $key ] = $name;
			if ( 'wc-completed' === $key ) {
				$result[ 'wc-' . self::STATUS ] = self::label();
			}
		}
		if ( ! isset( $result[ 'wc-' . self::STATUS ] ) ) {
			$result[ 'wc-' . self::STATUS ] = self::label();
		}
		return $result;
	}

	/**
	 * Adds the status to a list of statuses (paid statuses).
	 *
	 * @param array $statuses Statuses without wc-.
	 * @return array
	 */
	public static function add_status( $statuses ) {
		if ( is_array( $statuses ) && ! in_array( self::STATUS, $statuses, true ) ) {
			$statuses[] = self::STATUS;
		}
		return $statuses;
	}

	/**
	 * "Zmień status na zwrot w trakcie" on the order list. WooCommerce handles
	 * any mark_<status> action of a registered status itself.
	 *
	 * @param array $actions Bulk actions.
	 * @return array
	 */
	public static function add_bulk_action( $actions ) {
		if ( is_array( $actions ) ) {
			$actions[ 'mark_' . self::STATUS ] = __( 'Zmień status na zwrot w trakcie', 'sklep-wtyczka' );
		}
		return $actions;
	}

	/**
	 * Badge color on the order list.
	 */
	public static function admin_color() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || ! in_array( $screen->id, array( 'edit-shop_order', 'woocommerce_page_wc-orders' ), true ) || ! wp_style_is( 'woocommerce_admin_styles', 'enqueued' ) ) {
			return;
		}
		wp_add_inline_style(
			'woocommerce_admin_styles',
			'mark.order-status.status-' . self::STATUS . '{background:#e5d5f2;color:#4b2a72}'
		);
	}

	/**
	 * On plugin deactivation: orders with this status go back to
	 * "Zrealizowane". Saved through the data store, not $order->save(), so the
	 * status change fires no e-mail and no woocommerce_order_status_* hooks.
	 */
	public static function deactivate() {
		if ( ! function_exists( 'wc_get_orders' ) ) {
			return;
		}

		do {
			$ids = wc_get_orders(
				array(
					'status' => array( 'wc-' . self::STATUS ),
					'limit'  => 100,
					'return' => 'ids',
					'type'   => 'shop_order',
				)
			);
			$moved = 0;
			foreach ( (array) $ids as $id ) {
				$order = wc_get_order( $id );
				if ( ! $order instanceof WC_Order ) {
					continue;
				}
				try {
					$order->set_status( 'completed' );
					$order->get_data_store()->update( $order );
					$order->add_order_note( __( 'Wtyczka „Sklep – poprawki” została wyłączona: status „Zwrot w trakcie” zmieniony na „Zrealizowane” (bez maila do klienta).', 'sklep-wtyczka' ) );
					++$moved;
				} catch ( \Throwable $e ) {
					continue;
				}
			}
		} while ( $moved > 0 );
	}
}
