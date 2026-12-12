<?php
/**
 * Phone number validation.
 *
 * A valid number is either 9 digits (Polish number without the country code)
 * or a number with a country code: "+48" / "0048" followed by 9 digits, or any
 * other "+CC…" / "00CC…" number of 8 to 15 digits in all (E.164).
 * Spaces, dashes, dots and parentheses between digits are allowed, but the
 * number must contain digits: "-" alone, as WooCommerce lets through, fails.
 *
 * @package SklepWtyczka
 */

defined( 'ABSPATH' ) || exit;

/**
 * Checks phone numbers on registration, account forms and both checkouts.
 */
class Sklep_Wtyczka_Phone_Validation {

	/**
	 * Hooks the checks in.
	 */
	public static function init() {
		// Block checkout (Store API).
		add_action( 'woocommerce_store_api_checkout_update_order_from_request', array( __CLASS__, 'validate_store_api' ), 10, 2 );

		// Classic checkout.
		add_action( 'woocommerce_after_checkout_validation', array( __CLASS__, 'validate_classic_checkout' ), 10, 2 );

		// Registration: WooCommerce "My account" form and the WordPress one.
		add_action( 'woocommerce_register_post', array( __CLASS__, 'validate_wc_registration' ), 10, 3 );
		add_filter( 'registration_errors', array( __CLASS__, 'validate_wp_registration' ), 10, 3 );

		// "My account" → addresses.
		add_action( 'woocommerce_after_save_address_validation', array( __CLASS__, 'validate_edit_address' ), 10, 4 );
	}

	/**
	 * Tells whether a phone number is valid.
	 *
	 * @param string $phone Phone number as typed.
	 * @return bool
	 */
	public static function is_valid( $phone ) {
		$phone = trim( (string) $phone );
		if ( '' === $phone ) {
			return false;
		}

		// Only digits, an optional leading "+" and separators between digits.
		if ( ! preg_match( '/^\+?[0-9]+(?:[ \-.\/]?\(?[0-9]+\)?)*$/', $phone ) ) {
			return false;
		}

		$compact = preg_replace( '/[^0-9+]/', '', $phone );
		if ( 0 === strpos( $compact, '00' ) ) {
			$compact = '+' . substr( $compact, 2 );
		}

		// Polish number without the country code.
		if ( preg_match( '/^[0-9]{9}$/', $compact ) ) {
			return true;
		}

		// Polish number with the country code: exactly 9 digits after it.
		if ( 0 === strpos( $compact, '+48' ) ) {
			return (bool) preg_match( '/^\+48[0-9]{9}$/', $compact );
		}

		// Other countries: E.164, country code cannot start with 0.
		return (bool) apply_filters(
			'sklep_wtyczka_phone_is_valid_foreign',
			(bool) preg_match( '/^\+[1-9][0-9]{7,14}$/', $compact ),
			$compact
		);
	}

	/**
	 * Error message.
	 *
	 * @param string $label Which phone ("billing" or "shipping").
	 * @return string
	 */
	public static function message( $label = 'billing' ) {
		$text = 'shipping' === $label
			? __( 'Numer telefonu w adresie dostawy jest nieprawidłowy. Podaj 9 cyfr albo numer z kierunkowym kraju, np. +48 600 100 200.', 'sklep-wtyczka' )
			: __( 'Numer telefonu jest nieprawidłowy. Podaj 9 cyfr albo numer z kierunkowym kraju, np. +48 600 100 200.', 'sklep-wtyczka' );

		return apply_filters( 'sklep_wtyczka_phone_error_message', $text, $label );
	}

	/**
	 * Block checkout.
	 *
	 * @param WC_Order        $order   Order being placed.
	 * @param WP_REST_Request $request Store API request.
	 * @throws \Automattic\WooCommerce\StoreApi\Exceptions\RouteException When a phone is invalid.
	 */
	public static function validate_store_api( $order, $request ) {
		$billing  = (array) $request['billing_address'];
		$shipping = (array) $request['shipping_address'];

		$billing_phone  = isset( $billing['phone'] ) ? (string) $billing['phone'] : $order->get_billing_phone();
		$shipping_phone = isset( $shipping['phone'] ) ? (string) $shipping['phone'] : $order->get_shipping_phone();

		$error = null;
		if ( self::should_check( $billing_phone, 'billing' ) && ! self::is_valid( $billing_phone ) ) {
			$error = array( 'billing', self::message( 'billing' ) );
		} elseif ( $order->needs_shipping_address() && self::should_check( $shipping_phone, 'shipping' ) && ! self::is_valid( $shipping_phone ) ) {
			$error = array( 'shipping', self::message( 'shipping' ) );
		}

		if ( $error ) {
			throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException(
				'sklep_wtyczka_invalid_phone',
				esc_html( $error[1] ),
				400,
				array(
					'location' => $error[0] . '_address',
					'field'    => 'phone',
				)
			);
		}
	}

	/**
	 * Classic checkout.
	 *
	 * @param array    $data   Posted checkout data.
	 * @param WP_Error $errors Errors.
	 */
	public static function validate_classic_checkout( $data, $errors ) {
		foreach ( array( 'billing', 'shipping' ) as $type ) {
			$key = $type . '_phone';
			if ( ! array_key_exists( $key, $data ) ) {
				continue;
			}
			if ( 'shipping' === $type && empty( $data['ship_to_different_address'] ) ) {
				continue;
			}
			if ( self::should_check( $data[ $key ], $type ) && ! self::is_valid( $data[ $key ] ) ) {
				$errors->add( $key . '_validation', self::message( $type ), array( 'id' => $key ) );
			}
		}
	}

	/**
	 * WooCommerce registration ("My account").
	 *
	 * @param string   $username Username.
	 * @param string   $email    E-mail.
	 * @param WP_Error $errors   Errors.
	 */
	public static function validate_wc_registration( $username, $email, $errors ) {
		$phone = self::posted_phone();
		if ( null !== $phone && ! self::is_valid( $phone ) ) {
			$errors->add( 'billing_phone_error', self::message( 'billing' ) );
		}
	}

	/**
	 * WordPress registration (wp-login.php?action=register).
	 *
	 * @param WP_Error $errors Errors.
	 * @param string   $login  Username.
	 * @param string   $email  E-mail.
	 * @return WP_Error
	 */
	public static function validate_wp_registration( $errors, $login, $email ) {
		// WooCommerce registration runs this filter too; it is already checked there.
		if ( did_action( 'woocommerce_register_post' ) ) {
			return $errors;
		}
		$phone = self::posted_phone();
		if ( null !== $phone && ! self::is_valid( $phone ) ) {
			$errors->add( 'billing_phone_error', self::message( 'billing' ) );
		}
		return $errors;
	}

	/**
	 * "My account" → edit address.
	 *
	 * @param int         $user_id      User.
	 * @param string      $address_type billing or shipping.
	 * @param array       $address      Address fields.
	 * @param WC_Customer $customer     Customer.
	 */
	public static function validate_edit_address( $user_id, $address_type, $address = array(), $customer = null ) {
		$key = $address_type . '_phone';
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce verified the nonce before this hook.
		if ( ! isset( $_POST[ $key ] ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$phone = wc_clean( wp_unslash( $_POST[ $key ] ) );
		if ( self::should_check( $phone, $address_type ) && ! self::is_valid( $phone ) ) {
			wc_add_notice( self::message( $address_type ), 'error', array( 'id' => $key ) );
		}
	}

	/**
	 * Phone sent with a registration form, or null when the form has none.
	 *
	 * @return string|null
	 */
	private static function posted_phone() {
		foreach ( array( 'billing_phone', 'phone', 'user_phone' ) as $key ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Read-only check, the form handler verifies the nonce.
			if ( isset( $_POST[ $key ] ) ) {
				// phpcs:ignore WordPress.Security.NonceVerification.Missing
				return wc_clean( wp_unslash( $_POST[ $key ] ) );
			}
		}
		return null;
	}

	/**
	 * Whether a phone value has to be checked.
	 *
	 * An empty value is checked only when the field is required, so an optional
	 * field may stay blank (WooCommerce itself reports a required empty field;
	 * "-" and other junk is never let through).
	 *
	 * @param string $phone Value.
	 * @param string $type  billing or shipping.
	 * @return bool
	 */
	private static function should_check( $phone, $type ) {
		if ( '' !== trim( (string) $phone ) ) {
			return true;
		}
		if ( 'shipping' === $type ) {
			return false;
		}
		return 'required' === get_option( 'woocommerce_checkout_phone_field', 'optional' );
	}
}
