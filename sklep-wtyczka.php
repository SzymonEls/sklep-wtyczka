<?php
/**
 * Plugin Name:       Sklep – poprawki
 * Description:       Walidacja numeru telefonu (rejestracja, konto, checkout klasyczny i blokowy) oraz przycisk „Anuluj przesyłkę” InPost dla przesyłki nieutworzonej z braku środków, a także akcja „Aktualizuj status płatności PayU” (zamówienie i lista zamówień), a status „Zrealizowane” mówi, czy zamówienie wysłano, czy czeka na odbiór osobisty (lista zamówień, konto klienta i mail). Klient widzi też status przesyłki InPost na stronie zamówienia. Dodatkowy status zamówienia „Zwrot w trakcie” (po wyłączeniu wtyczki takie zamówienia wracają do „Zrealizowane”).
 * Version:           1.9.0
 * Requires at least: 6.4
 * Requires PHP:      7.4
 * Requires Plugins:  woocommerce
 * Text Domain:       sklep-wtyczka
 * WC requires at least: 8.0
 *
 * @package SklepWtyczka
 */

defined( 'ABSPATH' ) || exit;

define( 'SKLEP_WTYCZKA_VERSION', '1.9.0' );
define( 'SKLEP_WTYCZKA_DIR', plugin_dir_path( __FILE__ ) );
define( 'SKLEP_WTYCZKA_URL', plugin_dir_url( __FILE__ ) );

require_once SKLEP_WTYCZKA_DIR . 'includes/class-phone-validation.php';
require_once SKLEP_WTYCZKA_DIR . 'includes/class-inpost-cancel-shipment.php';
require_once SKLEP_WTYCZKA_DIR . 'includes/class-inpost-customer-status.php';
require_once SKLEP_WTYCZKA_DIR . 'includes/class-payu-status-refresh.php';
require_once SKLEP_WTYCZKA_DIR . 'includes/class-completed-status-labels.php';
require_once SKLEP_WTYCZKA_DIR . 'includes/class-return-status.php';

register_deactivation_hook( __FILE__, array( 'Sklep_Wtyczka_Return_Status', 'deactivate' ) );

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
		Sklep_Wtyczka_InPost_Cancel_Shipment::init();
		Sklep_Wtyczka_InPost_Customer_Status::init();
		Sklep_Wtyczka_PayU_Status_Refresh::init();
		Sklep_Wtyczka_Completed_Status_Labels::init();
		Sklep_Wtyczka_Return_Status::init();
	}
);
