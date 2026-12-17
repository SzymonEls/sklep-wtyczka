<?php
/**
 * Name of the "Zrealizowane" (completed) status that says what happened to
 * the order:
 * - order list in admin (and its preview): "Zrealizowane (wysłane)" or
 *   "Zrealizowane (gotowe)" for local pickup;
 * - customer (My Account order list, order view, order tracking): "Wysłane"
 *   or "Gotowe do odbioru", in the same badge the theme prints;
 * - the "Zrealizowane" e-mail: subject, heading and first sentence;
 * - order list colors: completed green, processing blue.
 *
 * Only the displayed name changes: the status itself stays `completed`, so
 * reports, filters and other plugins work as before. WooCommerce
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
	 * Templates of the "Zrealizowane" e-mail (HTML and plain text).
	 */
	const EMAIL_TEMPLATES = array( 'emails/customer-completed-order.php', 'emails/plain/customer-completed-order.php' );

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
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'admin_colors' ), 20 );

		// Customer: My Account order list. Wraps whatever prints the status
		// cell (the theme's badge, or WooCommerce's name if nothing else does).
		add_action( 'woocommerce_my_account_my_orders_column_order-status', array( __CLASS__, 'before_my_orders_cell' ), -1000 );
		add_action( 'woocommerce_my_account_my_orders_column_order-status', array( __CLASS__, 'after_my_orders_cell' ), 1000 );
		// Customer: order view and order tracking.
		add_action( 'woocommerce_before_template_part', array( __CLASS__, 'before_template' ), 10, 4 );
		add_action( 'woocommerce_after_template_part', array( __CLASS__, 'after_template' ), 10, 1 );

		// Customer: "Zrealizowane" e-mail.
		add_filter( 'woocommerce_email_subject_customer_completed_order', array( __CLASS__, 'email_subject' ), 20, 3 );
		add_filter( 'woocommerce_email_heading_customer_completed_order', array( __CLASS__, 'email_heading' ), 20, 3 );
	}

	/**
	 * How the order reaches the customer: pickup, shipped, or '' with no shipping.
	 *
	 * @param WC_Order $order Order.
	 * @return string
	 */
	public static function kind( $order ) {
		if ( ! $order instanceof WC_Order || ! $order->get_shipping_methods() ) {
			return '';
		}
		/**
		 * Shipping method IDs that mean the customer picks the order up.
		 *
		 * @param string[] $methods Method IDs.
		 */
		$pickup_methods = (array) apply_filters( 'sklep_wtyczka_pickup_shipping_methods', array( 'local_pickup', 'pickup_location' ) );
		foreach ( $pickup_methods as $method ) {
			if ( $order->has_shipping_method( $method ) ) {
				return 'pickup';
			}
		}
		return 'shipped';
	}

	/**
	 * Name of the completed status for this order, or '' to keep WooCommerce's.
	 *
	 * @param WC_Order $order    Order.
	 * @param string   $audience admin or customer.
	 * @return string
	 */
	public static function label( $order, $audience ) {
		if ( ! $order instanceof WC_Order || ! $order->has_status( 'completed' ) ) {
			return '';
		}
		$kind = self::kind( $order );
		if ( '' === $kind ) {
			return '';
		}
		if ( 'customer' === $audience ) {
			return 'pickup' === $kind ? __( 'Gotowe do odbioru', 'sklep-wtyczka' ) : __( 'Wysłane', 'sklep-wtyczka' );
		}
		return 'pickup' === $kind ? __( 'Zrealizowane (gotowe)', 'sklep-wtyczka' ) : __( 'Zrealizowane (wysłane)', 'sklep-wtyczka' );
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
	 * Order list in admin: "Zrealizowane" green, "W trakcie realizacji" blue
	 * (WooCommerce has them the other way round).
	 */
	public static function admin_colors() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || ! in_array( $screen->id, array( 'edit-shop_order', 'woocommerce_page_wc-orders' ), true ) || ! wp_style_is( 'woocommerce_admin_styles', 'enqueued' ) ) {
			return;
		}
		wp_add_inline_style(
			'woocommerce_admin_styles',
			'mark.order-status.status-completed{background:#c6e1c6;color:#2c4700}'
			. 'mark.order-status.status-processing{background:#c8d7e1;color:#003d66}'
		);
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
	 * Start of the status cell in My Account's order list.
	 *
	 * @param WC_Order $order Order.
	 */
	public static function before_my_orders_cell( $order ) {
		self::$order    = $order instanceof WC_Order ? $order : null;
		self::$audience = 'customer';
		ob_start();
	}

	/**
	 * End of the status cell: whatever printed it (a theme badge) got the new
	 * name through wc_order_statuses. Some print the name their own way, so
	 * the old name left in the cell is swapped too. If nothing printed the
	 * cell, prints the name as WooCommerce would.
	 *
	 * @param WC_Order $order Order.
	 */
	public static function after_my_orders_cell( $order ) {
		$html = (string) ob_get_clean();
		self::end();

		if ( ! $order instanceof WC_Order ) {
			echo $html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Other plugins' output, as they printed it.
			return;
		}
		$label = self::label( $order, 'customer' );
		if ( '' === trim( $html ) ) {
			echo esc_html( '' !== $label ? $label : wc_get_order_status_name( $order->get_status() ) );
			return;
		}
		if ( '' !== $label ) {
			$original = wc_get_order_status_name( 'completed' );
			if ( '' !== $original && false !== strpos( $html, esc_html( $original ) ) ) {
				$html = str_replace( esc_html( $original ), esc_html( $label ), $html );
			}
		}
		echo $html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Other plugins' output, as they printed it.
	}

	/**
	 * Before a template: the order view and tracking print the status; the
	 * "Zrealizowane" e-mail gets its first sentence swapped.
	 *
	 * @param string $template_name Template.
	 * @param string $template_path Template path.
	 * @param string $located       File.
	 * @param array  $args          Template args.
	 */
	public static function before_template( $template_name, $template_path, $located, $args ) {
		if ( in_array( $template_name, self::EMAIL_TEMPLATES, true ) ) {
			self::$email_order = null;
			if ( is_array( $args ) && isset( $args['order'] ) && '' !== self::kind( $args['order'] ) ) {
				self::$email_order = $args['order'];
				add_filter( 'gettext_woocommerce', array( __CLASS__, 'email_text' ), 10, 2 );
			}
			return;
		}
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
	 * After a template.
	 *
	 * @param string $template_name Template.
	 */
	public static function after_template( $template_name ) {
		if ( in_array( $template_name, self::EMAIL_TEMPLATES, true ) ) {
			self::$email_order = null;
			remove_filter( 'gettext_woocommerce', array( __CLASS__, 'email_text' ), 10 );
			return;
		}
		if ( in_array( $template_name, array( 'myaccount/view-order.php', 'order/tracking.php' ), true ) ) {
			self::end();
		}
	}

	/**
	 * Order the "Zrealizowane" e-mail being rendered is about, or null.
	 *
	 * @var WC_Order|null
	 */
	private static $email_order = null;

	/**
	 * Subject of the "Zrealizowane" e-mail.
	 *
	 * @param string   $subject Subject.
	 * @param mixed    $order   Order.
	 * @param WC_Email $email   E-mail.
	 * @return string
	 */
	public static function email_subject( $subject, $order, $email = null ) {
		$kind = self::kind( $order );
		if ( '' === $kind || ! is_object( $email ) || ! method_exists( $email, 'format_string' ) ) {
			return $subject;
		}
		return $email->format_string(
			'pickup' === $kind
				? __( 'Twoje zamówienie nr {order_number} jest gotowe do odbioru', 'sklep-wtyczka' )
				: __( 'Twoje zamówienie nr {order_number} zostało wysłane', 'sklep-wtyczka' )
		);
	}

	/**
	 * Heading of the "Zrealizowane" e-mail.
	 *
	 * @param string   $heading Heading.
	 * @param mixed    $order   Order.
	 * @param WC_Email $email   E-mail.
	 * @return string
	 */
	public static function email_heading( $heading, $order, $email = null ) {
		$kind = self::kind( $order );
		if ( '' === $kind ) {
			return $heading;
		}
		return 'pickup' === $kind ? __( 'Zamówienie gotowe do odbioru', 'sklep-wtyczka' ) : __( 'Zamówienie wysłane', 'sklep-wtyczka' );
	}

	/**
	 * The sentence in the "Zrealizowane" e-mail.
	 *
	 * @param string $translation Translation.
	 * @param string $text        Original text.
	 * @return string
	 */
	public static function email_text( $translation, $text ) {
		if ( 'We have finished processing your order.' !== $text || null === self::$email_order ) {
			return $translation;
		}
		return 'pickup' === self::kind( self::$email_order )
			? __( 'Twoje zamówienie jest gotowe do odbioru.', 'sklep-wtyczka' )
			: __( 'Twoje zamówienie zostało wysłane.', 'sklep-wtyczka' );
	}
}
