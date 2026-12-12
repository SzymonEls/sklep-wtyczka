/**
 * "Anuluj przesyłkę" next to InPost's "no funds" alert on the order screen.
 *
 * The alert is found by its link to Manager Paczek. The InPost box is
 * re-rendered by AJAX after a shipment is created, so the button is added
 * again whenever the alert shows up.
 */
( function ( $ ) {
	'use strict';

	var cfg = window.sklepWtyczkaInpostCancel;
	if ( ! cfg ) {
		return;
	}

	function addButtons() {
		$( 'p.easypack_error a[href*="manager.paczkomaty.pl"]' ).each( function () {
			var $alert = $( this ).closest( 'p.easypack_error' );
			if ( $alert.data( 'sklepWtyczkaDone' ) ) {
				return;
			}
			$alert.data( 'sklepWtyczkaDone', true );

			// Put the button below the whole alert (it is two paragraphs).
			var $last = $alert.nextUntil( ':not(p.easypack_error)' ).last();
			if ( ! $last.length ) {
				$last = $alert;
			}

			var $wrap = $( '<p class="sklep-wtyczka-inpost-cancel"></p>' );
			var $button = $( '<button type="button" class="button"></button>' ).text( cfg.i18n.button );
			var $message = $( '<span style="display:block;margin-top:6px;color:#b32d2e"></span>' );
			$wrap.append( $button, $message );
			$last.after( $wrap );
		} );
	}

	$( document ).on( 'click', '.sklep-wtyczka-inpost-cancel button', function ( event ) {
		event.preventDefault();
		var $button = $( this );
		var $message = $button.siblings( 'span' );

		if ( ! window.confirm( cfg.i18n.confirm ) ) {
			return;
		}

		$button.prop( 'disabled', true ).text( cfg.i18n.working );
		$message.text( '' );

		$.post( cfg.ajaxUrl, {
			action: cfg.action,
			nonce: cfg.nonce,
			order_id: cfg.orderId
		} )
			.done( function ( response ) {
				if ( response && response.success ) {
					window.location.reload();
					return;
				}
				var text = response && response.data && response.data.message ? response.data.message : cfg.i18n.error;
				$message.text( text );
				$button.prop( 'disabled', false ).text( cfg.i18n.button );
			} )
			.fail( function ( xhr ) {
				var json = xhr && xhr.responseJSON;
				var text = json && json.data && json.data.message ? json.data.message : cfg.i18n.error;
				$message.text( text );
				$button.prop( 'disabled', false ).text( cfg.i18n.button );
			} );
	} );

	$( function () {
		addButtons();
		if ( window.MutationObserver ) {
			new MutationObserver( addButtons ).observe( document.body, { childList: true, subtree: true } );
		}
	} );
}( jQuery ) );
