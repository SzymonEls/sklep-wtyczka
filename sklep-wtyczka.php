<?php
/**
 * Plugin Name:       Sklep – poprawki
 * Description:       Walidacja numeru telefonu (rejestracja, konto, checkout klasyczny i blokowy) oraz poprawka kolumny „Inpost status” na liście zamówień przy nieudanej pierwszej przesyłce.
 * Version:           1.0.0
 * Requires at least: 6.4
 * Requires PHP:      7.4
 * Requires Plugins:  woocommerce
 * Text Domain:       sklep-wtyczka
 * WC requires at least: 8.0
 *
 * @package SklepWtyczka
 */

defined( 'ABSPATH' ) || exit;

define( 'SKLEP_WTYCZKA_DIR', plugin_dir_path( __FILE__ ) );

require_once SKLEP_WTYCZKA_DIR . 'includes/class-phone-validation.php';
require_once SKLEP_WTYCZKA_DIR . 'includes/class-inpost-orders-list.php';

add_action(
	'before_woocommerce_init',
	static function () {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', __FILE__, true );
		}
	}
);

add_action(
	'plugins_loaded',
	static function () {
		if ( ! class_exists( 'WooCommerce' ) ) {
			return;
		}
		Sklep_Wtyczka_Phone_Validation::init();
		Sklep_Wtyczka_InPost_Orders_List::init();
	}
);
