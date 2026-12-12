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
 * ShipX refuses to cancel an `offer_selected` shipment
 * (shipment_status_incorrect). Then a second button frees the slot without
 * canceling, and the order note says to delete the shipment in Manager
 * Paczek by hand.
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

		$inpost_id       = '';
		$has_main        = false;
		$packages        = array();
		$additional_html = '';
		try {
			$shipment = EasyPack()->get_shipment_service()->get_shipment_by_order_id( $order_id );
			if ( is_object( $shipment ) && is_object( $shipment->getInternalData() ) ) {
				$has_main  = true;
				$inpost_id = (string) $shipment->getInternalData()->getInpostId();
			}
			$packages = EasyPack_Helper()->get_saved_additional_packages( $order_id );
			$packages = is_array( $packages ) ? $packages : array();
			// InPost lists additional shipments only under a main one; with the slot empty, this plugin does.
			if ( ! $has_main && $packages ) {
				$additional_html = self::additional_packages_html( $order_id, $packages );
			}
		} catch ( \Throwable $e ) {
			$inpost_id = '';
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
				'ajaxUrl'    => admin_url( 'admin-ajax.php' ),
				'action'     => self::AJAX_ACTION,
				'nonce'      => wp_create_nonce( self::NONCE ),
				'orderId'    => $order_id,
				'inpostId'   => $inpost_id,
				'additional' => count( $packages ),
				'listHtml'   => $additional_html,
				'managerUrl' => 'https://manager.paczkomaty.pl/',
				'i18n'       => array(
					'button'          => __( 'Anuluj przesyłkę', 'sklep-wtyczka' ),
					'confirmTitle'    => __( 'Anulować przesyłkę InPost?', 'sklep-wtyczka' ),
					/* translators: %s: ShipX shipment ID. */
					'confirmText'     => __( 'Przesyłka %s zostanie anulowana w InPost i usunięta z zamówienia. Jej dane zostaną zapisane w notatce. Następna utworzona przesyłka będzie główną przesyłką zamówienia.', 'sklep-wtyczka' ),
					/* translators: %d: number of additional shipments. */
					'additionalText'  => __( 'Uwaga: to zamówienie ma już dodatkowe przesyłki (%d). Zostaną w zamówieniu i nadal będą widoczne w tej ramce, ale na liście zamówień będzie „Jeszcze nie utworzono”, a zamówienie zniknie z ekranu Przesyłki – aż do utworzenia nowej głównej przesyłki.', 'sklep-wtyczka' ),
					'confirmButton'   => __( 'Anuluj przesyłkę', 'sklep-wtyczka' ),
					'close'           => __( 'Zamknij', 'sklep-wtyczka' ),
					'working'         => __( 'Anulowanie…', 'sklep-wtyczka' ),
					'releasing'       => __( 'Zwalnianie…', 'sklep-wtyczka' ),
					'doneTitle'       => __( 'Gotowe', 'sklep-wtyczka' ),
					'doneText'        => __( 'Przesyłka została usunięta z zamówienia. Odświeżam stronę…', 'sklep-wtyczka' ),
					'failedTitle'     => __( 'InPost nie anulował przesyłki', 'sklep-wtyczka' ),
					'errorTitle'      => __( 'Nie udało się', 'sklep-wtyczka' ),
					'error'           => __( 'Nie udało się anulować przesyłki.', 'sklep-wtyczka' ),
					'releaseText'     => __( 'Możesz zwolnić przesyłkę tylko w sklepie: zniknie z zamówienia, a jej dane zostaną zapisane w notatce. W InPost nadal będzie istnieć jako nieopłacona, więc anuluj ją potem ręcznie w Managerze Paczek, żeby nikt jej nie opłacił przez pomyłkę.', 'sklep-wtyczka' ),
					'releaseButton'   => __( 'Zwolnij w sklepie', 'sklep-wtyczka' ),
					'managerLink'     => __( 'Otwórz Manager Paczek', 'sklep-wtyczka' ),
					'labelError'      => __( 'Nie udało się pobrać etykiety.', 'sklep-wtyczka' ),
					'labelExpired'    => __( 'Etykieta wygasła', 'sklep-wtyczka' ),
				),
			)
		);
	}

	/**
	 * List of additional shipments in the same markup InPost uses under a
	 * main shipment (shipping/views/services/html-service-view-additional-package.php).
	 * The label button gets its own class: InPost binds its handler on page
	 * load only, so inpost-cancel.js handles the click with InPost's action.
	 *
	 * @param int   $order_id Order.
	 * @param array $packages Additional packages.
	 * @return string
	 */
	private static function additional_packages_html( $order_id, array $packages ) {
		$service_srv  = EasyPack()->get_shipment_service();
		$tracking_url = EasyPack_Helper()->get_tracking_url();

		// phpcs:disable WordPress.WP.I18n.TextDomainMismatch -- InPost's own strings, so the list reads the same as theirs.
		$html = '<div class="easypack_additional_packages_wrapper sklep-wtyczka-additional" style="display:block;margin-top:15px">';
		foreach ( $packages as $package ) {
			if ( ! is_array( $package ) || ! $package ) {
				continue;
			}
			$html .= '<div class="easypack_additional_package_data_heading">' . esc_html__( 'Additional package:', 'inpost-for-woocommerce' ) . '</div>';
			foreach ( $package as $service => $data ) {
				$data  = is_array( $data ) ? $data : array();
				$html .= '<div class="easypack_additional_package_data">';
				$html .= '<span class="easypack_additional_package_data_title">' . esc_html__( 'Service:', 'inpost-for-woocommerce' ) . '</span> ';
				$html .= '<span class="easypack_additional_package_data_item">' . esc_html( $service_srv->get_customer_service_name_by_id( $service ) ) . '</span> ';
				if ( isset( $data['ref_number'] ) && '' !== (string) $data['ref_number'] ) {
					$html .= '<span class="easypack_additional_package_data_title">' . esc_html__( 'Reference number:', 'inpost-for-woocommerce' ) . '</span> ';
					$html .= '<span class="easypack_additional_package_data_item">' . esc_html( $data['ref_number'] ) . '</span> ';
				}
				if ( ! empty( $data['tracking'] ) ) {
					$html .= '<span class="easypack_additional_package_data_title">' . esc_html__( 'Tracking number:', 'inpost-for-woocommerce' ) . '</span> ';
					$html .= '<span class="easypack_additional_package_data_item">' . sprintf(
						'<a target="_blank" href="%s">%s</a>',
						esc_url( $tracking_url . $data['tracking'] ),
						esc_html( $data['tracking'] )
					) . '</span> ';
				}
				if ( ! empty( $data['inpost_id'] ) ) {
					$html .= sprintf(
						'<span class="easypack_additional_package_data_title"><button type="button" class="secondary sklep-wtyczka-additional-sticker" data-id="%s" data-order-id="%s">%s</button></span>',
						esc_attr( $data['inpost_id'] ),
						esc_attr( $order_id ),
						esc_html__( 'Get sticker for additional package', 'inpost-for-woocommerce' )
					);
				}
				$html .= '</div>';
			}
		}
		$html .= '<p class="sklep-wtyczka-additional-error" style="color:#d63638"></p>';
		$html .= '</div>';
		// phpcs:enable WordPress.WP.I18n.TextDomainMismatch

		return $html;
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

		$order_id     = isset( $_POST['order_id'] ) ? absint( $_POST['order_id'] ) : 0;
		// Second step, after InPost refused to cancel: free the slot and leave the shipment in InPost.
		$release_only = ! empty( $_POST['release_only'] );
		$order        = $order_id ? wc_get_order( $order_id ) : null;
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
		$api = self::api_shipment( $inpost_id );
		if ( is_wp_error( $api ) ) {
			wp_send_json_error( array( 'message' => $api->get_error_message() ) );
		}
		$status = (string) $api['status'];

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

			if ( $release_only ) {
				self::clear_slot( $order, $shipment, $status, false, $api );
				wp_send_json_success();
			}

			// InPost's client treats the empty 204 answer to DELETE as an error, so the outcome
			// is read back from the API instead of from this call.
			$cancel_error = '';
			try {
				EasyPack_API()->customer_parcel_cancel( $inpost_id );
			} catch ( \Throwable $e ) {
				$cancel_error = $e->getMessage();
			}

			$after = self::api_shipment( $inpost_id );
			if ( is_wp_error( $after ) || 'canceled' !== $after['status'] ) {
				$message = __( 'InPost nie anulował przesyłki.', 'sklep-wtyczka' );
				if ( '' !== $cancel_error ) {
					$message .= ' ' . $cancel_error;
				} elseif ( is_wp_error( $after ) ) {
					$message .= ' ' . $after->get_error_message();
				}
				wp_send_json_error(
					array(
						'message'     => wp_strip_all_tags( $message ),
						'can_release' => true,
					)
				);
			}
		}

		self::clear_slot( $order, $shipment, 'canceled', true, $api );

		wp_send_json_success();
	}

	/**
	 * Shipment as the ShipX API has it now.
	 *
	 * @param string $inpost_id ShipX shipment ID.
	 * @return array|WP_Error Always has a 'status'.
	 */
	private static function api_shipment( $inpost_id ) {
		try {
			$response = EasyPack_API()->customer_parcel_get_by_id( $inpost_id );
		} catch ( \Throwable $e ) {
			return new WP_Error( 'inpost_api', wp_strip_all_tags( $e->getMessage() ) );
		}
		if ( ! is_array( $response ) || empty( $response['status'] ) ) {
			return new WP_Error( 'inpost_api', __( 'API InPost nie zwróciło statusu przesyłki.', 'sklep-wtyczka' ) );
		}
		return $response;
	}

	/**
	 * What is known about a shipment, as label => value, for the order note.
	 *
	 * Saved data first, then what the API returned (InPost saves the tracking
	 * number only if the API gives it within 3 seconds of creation).
	 *
	 * @param object $shipment ShipX_Shipment_Model.
	 * @param string $status   Current ShipX status.
	 * @param array  $api      Shipment from the API.
	 * @return array
	 */
	private static function shipment_details( $shipment, $status, array $api = array() ) {
		$get = static function ( $callback ) {
			try {
				$value = $callback();
			} catch ( \Throwable $e ) {
				return '';
			}
			return is_scalar( $value ) ? trim( (string) $value ) : '';
		};

		$internal = $shipment->getInternalData();
		$service  = $get(
			static function () use ( $shipment ) {
				return $shipment->getService();
			}
		);
		$name     = $get(
			static function () use ( $service ) {
				return EasyPack()->get_shipment_service()->get_customer_service_name_by_id( $service );
			}
		);
		$created  = $get(
			static function () use ( $internal ) {
				return $internal->getCreatedAt();
			}
		);
		$created  = is_numeric( $created ) && (int) $created > 0 ? wp_date( 'Y-m-d H:i', (int) $created ) : $created;
		if ( '' === $created && ! empty( $api['created_at'] ) && false !== strtotime( $api['created_at'] ) ) {
			$created = wp_date( 'Y-m-d H:i', strtotime( $api['created_at'] ) );
		}

		$tracking = $get(
			static function () use ( $internal ) {
				return $internal->getTrackingNumber();
			}
		);
		if ( '' === $tracking ) {
			$tracking = (string) ( $api['tracking_number'] ?? ( $api['parcels'][0]['tracking_number'] ?? '' ) );
		}

		$template = $get(
			static function () use ( $shipment ) {
				$parcels = $shipment->getParcels();
				return is_array( $parcels ) && isset( $parcels[0] ) ? $parcels[0]->getTemplate() : '';
			}
		);
		if ( '' === $template ) {
			$template = (string) ( $api['parcels'][0]['template'] ?? '' );
		}
		// small/medium/large → A/B/C, as InPost shows them.
		try {
			$sizes = EasyPack()->get_package_sizes_display();
		} catch ( \Throwable $e ) {
			$sizes = array();
		}
		if ( is_array( $sizes ) && isset( $sizes[ $template ] ) ) {
			$template = $sizes[ $template ];
		}

		$reference = $get(
			static function () use ( $shipment ) {
				return $shipment->getReference();
			}
		);
		if ( '' === $reference ) {
			$reference = (string) ( $api['reference'] ?? '' );
		}

		$details = array(
			__( 'ID przesyłki InPost', 'sklep-wtyczka' ) => (string) $internal->getInpostId(),
			__( 'Status', 'sklep-wtyczka' )             => $status,
			__( 'Usługa', 'sklep-wtyczka' )             => '' !== $name ? $name : $service,
			__( 'Numer przesyłki', 'sklep-wtyczka' )    => $tracking,
			__( 'Numer referencyjny', 'sklep-wtyczka' ) => $reference,
			__( 'Paczkomat', 'sklep-wtyczka' )          => $get(
				static function () use ( $shipment ) {
					return $shipment->getCustomAttributes()->getTargetPoint();
				}
			),
			__( 'Sposób nadania', 'sklep-wtyczka' )     => $get(
				static function () use ( $shipment ) {
					return $shipment->getCustomAttributes()->getSendingMethod();
				}
			),
			__( 'Gabaryt', 'sklep-wtyczka' )            => $template,
			__( 'Utworzona', 'sklep-wtyczka' )          => $created,
		);

		return array_filter(
			$details,
			static function ( $value ) {
				return '' !== (string) $value;
			}
		);
	}

	/**
	 * Records the shipment in the order (meta and note) and clears its slot.
	 *
	 * @param WC_Order $order    Order.
	 * @param object   $shipment ShipX_Shipment_Model.
	 * @param string   $status   Current ShipX status.
	 * @param bool     $canceled Whether the shipment was canceled in InPost.
	 * @param array    $api      Shipment from the API, before canceling.
	 */
	private static function clear_slot( WC_Order $order, $shipment, $status, $canceled, array $api = array() ) {
		$details = self::shipment_details( $shipment, $status, $api );

		$history   = $order->get_meta( self::HISTORY_META_KEY );
		$history   = is_array( $history ) ? $history : array();
		$history[] = array(
			'inpost_id'   => (string) $shipment->getInternalData()->getInpostId(),
			'status'      => $status,
			'canceled'    => (bool) $canceled,
			'released_at' => time(),
			'user_id'     => get_current_user_id(),
			'details'     => $details,
			'create_args' => $order->get_meta( '_easypack_parcel_create_args' ),
			'api'         => $api,
		);
		$order->update_meta_data( self::HISTORY_META_KEY, $history );

		$note = $canceled
			? __( 'Przesyłka InPost anulowana w InPost i usunięta z zamówienia. Następna utworzona przesyłka będzie główną.', 'sklep-wtyczka' )
			: __( 'Przesyłka InPost usunięta tylko z zamówienia: InPost nie pozwolił jej anulować. Nadal jest w Managerze Paczek jako nieopłacona – anuluj/usuń ją tam ręcznie, żeby nikt jej nie opłacił przez pomyłkę.', 'sklep-wtyczka' );
		$note .= "\n";
		foreach ( $details as $label => $value ) {
			$note .= "\n" . $label . ': ' . $value;
		}
		$order->add_order_note( $note, false, true );

		foreach ( self::SHIPMENT_META_KEYS as $key ) {
			$order->delete_meta_data( $key );
		}
		$order->save();

		// With HPOS, InPost falls back to post meta when the order has no value.
		foreach ( self::SHIPMENT_META_KEYS as $key ) {
			delete_post_meta( $order->get_id(), $key );
		}
	}
}
