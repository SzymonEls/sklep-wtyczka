/**
 * "Anuluj przesyłkę" next to InPost's "no funds" alert on the order screen.
 *
 * The alert is found by its link to Manager Paczek. The InPost box is
 * re-rendered by AJAX after a shipment is created, so the button is added
 * again whenever the alert shows up.
 *
 * When the main shipment slot is empty but additional shipments exist, their
 * list is added to the InPost box too (InPost itself shows it only under a
 * main shipment).
 *
 * The button opens a dialog: confirm → "Anulowanie…" → done (page reloads)
 * or, when InPost refuses, an offer to release the shipment in the shop only.
 */
( function ( $ ) {
	'use strict';

	var cfg = window.sklepWtyczkaInpostCancel;
	if ( ! cfg ) {
		return;
	}
	var t = cfg.i18n;

	var css =
		'.swi-overlay{position:fixed;inset:0;background:rgba(0,0,0,.6);z-index:100100;display:flex;align-items:center;justify-content:center}' +
		'.swi-dialog{background:#fff;max-width:480px;width:calc(100% - 40px);padding:20px 24px;box-shadow:0 5px 15px rgba(0,0,0,.3);border-radius:4px}' +
		'.swi-dialog h2{margin:0 0 12px;font-size:1.3em}' +
		'.swi-dialog p{margin:0 0 12px}' +
		'.swi-dialog .swi-warn{background:#fcf9e8;border-left:4px solid #dba617;padding:8px 12px}' +
		'.swi-dialog .swi-err{background:#fcf0f1;border-left:4px solid #d63638;padding:8px 12px}' +
		'.swi-dialog .swi-actions{display:flex;flex-wrap:wrap;gap:8px;justify-content:flex-end;margin-top:16px}' +
		'.swi-dialog .swi-working{display:flex;align-items:center;gap:8px}' +
		'.swi-dialog .swi-working .spinner{float:none;margin:0;visibility:visible}';
	$( '<style>' ).text( css ).appendTo( 'head' );

	var $overlay = null;
	var busy = false;

	function close() {
		if ( busy || ! $overlay ) {
			return;
		}
		$overlay.remove();
		$overlay = null;
	}

	/**
	 * Shows the dialog with the given parts.
	 *
	 * @param {Object} opts title, body (array of jQuery/strings), actions (array of jQuery).
	 */
	function show( opts ) {
		if ( ! $overlay ) {
			$overlay = $( '<div class="swi-overlay" role="presentation"></div>' );
			$overlay.on( 'click', function ( event ) {
				if ( event.target === this ) {
					close();
				}
			} );
			$( 'body' ).append( $overlay );
		}
		var $dialog = $( '<div class="swi-dialog" role="dialog" aria-modal="true"></div>' );
		$dialog.append( $( '<h2></h2>' ).text( opts.title ) );
		( opts.body || [] ).forEach( function ( part ) {
			$dialog.append( typeof part === 'string' ? $( '<p></p>' ).text( part ) : part );
		} );
		if ( opts.actions && opts.actions.length ) {
			var $actions = $( '<div class="swi-actions"></div>' );
			opts.actions.forEach( function ( $a ) {
				$actions.append( $a );
			} );
			$dialog.append( $actions );
		}
		$overlay.empty().append( $dialog );
		$dialog.find( 'button' ).last().trigger( 'focus' );
	}

	function button( label, primary, onClick ) {
		return $( '<button type="button" class="button"></button>' )
			.toggleClass( 'button-primary', !! primary )
			.text( label )
			.on( 'click', onClick );
	}

	function closeButton() {
		return button( t.close, false, function () {
			close();
		} );
	}

	function working( text ) {
		show( {
			title: text,
			body: [ $( '<p class="swi-working"><span class="spinner"></span></p>' ).append( document.createTextNode( text ) ) ]
		} );
	}

	function confirmStep() {
		var body = [ t.confirmText.replace( '%s', cfg.inpostId ? cfg.inpostId : '' ).replace( '  ', ' ' ) ];
		if ( cfg.additional > 0 ) {
			body.push( $( '<p class="swi-warn"></p>' ).text( t.additionalText.replace( '%d', cfg.additional ) ) );
		}
		show( {
			title: t.confirmTitle,
			body: body,
			actions: [
				closeButton(),
				button( t.confirmButton, true, function () {
					send( false );
				} )
			]
		} );
	}

	function failedStep( data ) {
		var message = data && data.message ? data.message : t.error;

		if ( data && data.can_release ) {
			show( {
				title: t.failedTitle,
				body: [
					$( '<p class="swi-err"></p>' ).text( message ),
					t.releaseText,
					$( '<p></p>' ).append(
						$( '<a target="_blank" rel="noopener noreferrer"></a>' ).attr( 'href', cfg.managerUrl ).text( t.managerLink )
					)
				],
				actions: [
					closeButton(),
					button( t.releaseButton, true, function () {
						send( true );
					} )
				]
			} );
			return;
		}

		show( {
			title: t.errorTitle,
			body: [ $( '<p class="swi-err"></p>' ).text( message ) ],
			actions: [ closeButton() ]
		} );
	}

	function send( releaseOnly ) {
		busy = true;
		working( releaseOnly ? t.releasing : t.working );

		$.post( cfg.ajaxUrl, {
			action: cfg.action,
			nonce: cfg.nonce,
			order_id: cfg.orderId,
			release_only: releaseOnly ? 1 : 0
		} )
			.done( function ( response ) {
				busy = false;
				if ( response && response.success ) {
					busy = true;
					show( { title: t.doneTitle, body: [ t.doneText ] } );
					window.location.reload();
					return;
				}
				failedStep( response && response.data );
			} )
			.fail( function ( xhr ) {
				busy = false;
				failedStep( xhr && xhr.responseJSON && xhr.responseJSON.data );
			} );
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
			$wrap.append(
				$( '<button type="button" class="button"></button>' ).text( t.button ).on( 'click', function ( event ) {
					event.preventDefault();
					confirmStep();
				} )
			);
			$last.after( $wrap );
		} );
	}

	/**
	 * Additional shipments list for an order whose main shipment slot is
	 * empty (InPost shows the list only under a main shipment). Removed again
	 * when InPost renders its own list, e.g. after a new main shipment.
	 */
	function addAdditionalList() {
		if ( ! cfg.listHtml ) {
			return;
		}
		$( '#easypack_parcel_machines, #easypack_shipment_changed' ).find( '.inside' ).first().each( function () {
			var $inside = $( this );
			var $mine = $inside.find( '.sklep-wtyczka-additional' );
			var hasOwn = $inside.find( '.easypack_additional_packages_wrapper' ).not( '.sklep-wtyczka-additional' ).length > 0;

			if ( hasOwn ) {
				$mine.remove();
			} else if ( ! $mine.length ) {
				$inside.append( cfg.listHtml );
			}
		} );
	}

	// Same request as InPost's own "Get sticker for additional package" button.
	$( document ).on( 'click', '.sklep-wtyczka-additional-sticker', function ( event ) {
		event.preventDefault();
		var $button = $( this );
		var $error = $button.closest( '.sklep-wtyczka-additional' ).find( '.sklep-wtyczka-additional-error' );
		var inpostId = String( $button.data( 'id' ) );
		var orderId = String( $button.data( 'order-id' ) );

		if ( typeof window.easypack_nonce === 'undefined' ) {
			$error.text( t.labelError );
			return;
		}

		$button.prop( 'disabled', true );
		$error.text( '' );

		var request = new XMLHttpRequest();
		request.open( 'POST', cfg.ajaxUrl, true );
		request.setRequestHeader( 'Content-Type', 'application/x-www-form-urlencoded; charset=UTF-8' );
		request.responseType = 'blob';
		request.onload = function () {
			$button.prop( 'disabled', false );
			if ( request.status !== 200 || ! request.response || ! request.response.size ) {
				$error.text( t.labelError );
				return;
			}
			if ( request.getResponseHeader( 'content-type' ) === 'application/pdf' ) {
				var link = document.createElement( 'a' );
				link.href = window.URL.createObjectURL( new Blob( [ request.response ], { type: 'application/pdf' } ) );
				link.download = 'inpost_zamowenie_dp_do_' + orderId + '_' + inpostId + '.pdf';
				document.body.appendChild( link );
				link.click();
				document.body.removeChild( link );
				return;
			}
			var reader = new FileReader();
			reader.onload = function () {
				var text = t.labelError;
				try {
					var json = JSON.parse( reader.result );
					if ( json && json.details && json.details.key === 'ParcelLabelExpired' ) {
						text = t.labelExpired;
					} else if ( json && json.message ) {
						text = t.labelError + ' ' + json.message;
					}
				} catch ( e ) {}
				$error.text( text );
			};
			reader.readAsText( request.response );
		};
		request.onerror = function () {
			$button.prop( 'disabled', false );
			$error.text( t.labelError );
		};
		request.send(
			'action=easypack&easypack_action=easypack_create_additional_label' +
			'&security=' + encodeURIComponent( window.easypack_nonce ) +
			'&inpost_id=' + encodeURIComponent( inpostId )
		);
	} );

	$( document ).on( 'keydown', function ( event ) {
		if ( 'Escape' === event.key ) {
			close();
		}
	} );

	function update() {
		addButtons();
		addAdditionalList();
	}

	$( function () {
		update();
		if ( window.MutationObserver ) {
			new MutationObserver( update ).observe( document.body, { childList: true, subtree: true } );
		}
	} );
}( jQuery ) );
