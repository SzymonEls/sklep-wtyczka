<?php
/**
 * Name of the "Zrealizowane" (completed) status that says what happened to
 * the order:
 * - order list in admin (and its preview): "Zrealizowane (wysłane)" or
 *   "Zrealizowane (gotowe)" for local pickup;
 * - customer (My Account order list, order view, order tracking): "Wysłane"
 *   or "Gotowe do odbioru".
 *
 * Only the displayed name changes: the status itself stays `completed`, so
 * e-mails, reports, filters and other plugins work as before. WooCommerce
 * gets a status name with no order to go by (wc_get_order_status_name), so
 * the new name is given only while one order's status is being printed.
 * Orders with no shipping (e.g. virtual) keep "Zrealizowane".
 *
 * @package SklepWtyczka
 */

defined( 'ABSPATH' ) || exit;

/**
 * Completed status names by shipping method.
 */
class Sklep_Wtyczka_Completed_Status_Labels {

	/**
	 * Order whose status is being printed, or null.
	 *
	 * @var WC_Order|null
	 */
	private static $order = null;

	/**
	 * Who reads the name: admin or customer.
	 *
	 * @var string
	 */
	private static $audience = 'admin';

	/**
	 * Hooks.
	 */
	public static function init() {
		add_filter( 'wc_order_statuses', array( __CLASS__, 'filter_statuses' ), 999 );

		// Admin order list: around WooCommerce's own column output (priority 10).
		foreach ( array( 'manage_shop_order_posts_custom_column', 'manage_woocommerce_page_wc-orders_custom_column' ) as $hook ) {
			add_action( $hook, array( __CLASS__, 'before_admin_column' ), 9, 2 );
			add_action( $hook, array( __CLASS__, 'end' ), 11, 0 );
		}
		add_filter( 'woocommerce_admin_order_preview_get_order_details', array( __CLASS__, 'preview_details' ), 10, 2 );

		// Customer: My Account order list.
		add_action( 'woocommerce_my_account_my_orders_column_order-status', array( __CLASS__, 'my_orders_column' ) );
		// Customer: order view and order tracking.
		add_action( 'woocommerce_before_template_part', array( __CLASS__, 'before_template' ), 10, 4 );
		add_action( 'woocommerce_after_template_part', array( __CLASS__, 'after_template' ), 10, 1 );
	}

	/**
	 * Name of the completed status for this order, or '' to keep WooCommerce's.
	 *
	 * @param WC_Order $order    Order.
	 * @param string   $audience admin or customer.
	 * @return string
	 */
	public static function label( $order, $audience ) {
		if ( ! $order instanceof WC_Order || ! $order->has_status( 'completed' ) || ! $order->get_shipping_methods() ) {
			return '';
		}

		$pickup = false;
		/**
		 * Shipping method IDs that mean the customer picks the order up.
		 *
		 * @param string[] $methods Method IDs.
		 */
		$pickup_methods = (array) apply_filters( 'sklep_wtyczka_pickup_shipping_methods', array( 'local_pickup', 'pickup_location' ) );
		foreach ( $pickup_methods as $method ) {
			if ( $order->has_shipping_method( $method ) ) {
				$pickup = true;
				break;
			}
		}

		if ( 'customer' === $audience ) {
			return $pickup ? __( 'Gotowe do odbioru', 'sklep-wtyczka' ) : __( 'Wysłane', 'sklep-wtyczka' );
		}
		return $pickup ? __( 'Zrealizowane (gotowe)', 'sklep-wtyczka' ) : __( 'Zrealizowane (wysłane)', 'sklep-wtyczka' );
	}

	/**
	 * Gives the completed status this order's name while it is being printed.
	 *
	 * @param array $statuses Status names keyed wc-…
	 * @return array
	 */
	public static function filter_statuses( $statuses ) {
		if ( null === self::$order || ! is_array( $statuses ) || ! isset( $statuses['wc-completed'] ) ) {
			return $statuses;
		}
		$label = self::label( self::$order, self::$audience );
		if ( '' !== $label ) {
			$statuses['wc-completed'] = $label;
		}
		return $statuses;
	}

	/**
	 * Clears the order being printed.
	 */
	public static function end() {
		self::$order = null;
	}

	/**
	 * Before WooCommerce prints the status column of one order in the list.
	 *
	 * @param string       $column Column ID.
	 * @param int|WC_Order $order  Post ID (legacy list) or order (HPOS list).
	 */
	public static function before_admin_column( $column, $order ) {
		self::$order = null;
		if ( 'order_status' !== $column ) {
			return;
		}
		$order = $order instanceof WC_Order ? $order : wc_get_order( $order );
		if ( $order instanceof WC_Order ) {
			self::$order    = $order;
			self::$audience = 'admin';
		}
	}

	/**
	 * Status name in the order preview (eye icon) on the list.
	 *
	 * @param array    $details Preview data.
	 * @param WC_Order $order   Order.
	 * @return array
	 */
	public static function preview_details( $details, $order ) {
		$label = self::label( $order, 'admin' );
		if ( '' !== $label && is_array( $details ) ) {
			$details['status_name'] = $label;
		}
		return $details;
	}

	/**
	 * Status cell of My Account's order list, as WooCommerce prints it.
	 *
	 * @param WC_Order $order Order.
	 */
	public static function my_orders_column( $order ) {
		if ( ! $order instanceof WC_Order ) {
			return;
		}
		$label = self::label( $order, 'customer' );
		echo esc_html( '' !== $label ? $label : wc_get_order_status_name( $order->get_status() ) );
	}

	/**
	 * Before the order view or tracking template, which print the status.
	 *
	 * @param string $template_name Template.
	 * @param string $template_path Template path.
	 * @param string $located       File.
	 * @param array  $args          Template args.
	 */
	public static function before_template( $template_name, $template_path, $located, $args ) {
		if ( is_admin() && ! wp_doing_ajax() ) {
			return;
		}
		if ( ! in_array( $template_name, array( 'myaccount/view-order.php', 'order/tracking.php' ), true ) ) {
			return;
		}
		if ( is_array( $args ) && isset( $args['order'] ) && $args['order'] instanceof WC_Order ) {
			self::$order    = $args['order'];
			self::$audience = 'customer';
		}
	}

	/**
	 * After the order view or tracking template.
	 *
	 * @param string $template_name Template.
	 */
	public static function after_template( $template_name ) {
		if ( in_array( $template_name, array( 'myaccount/view-order.php', 'order/tracking.php' ), true ) ) {
			self::end();
		}
	}
}
