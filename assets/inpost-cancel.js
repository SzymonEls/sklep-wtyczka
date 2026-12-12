/**
 * "Anuluj przesyłkę" next to InPost's "no funds" alert on the order screen.
 *
 * The alert is found by its link to Manager Paczek. The InPost box is
 * re-rendered by AJAX after a shipment is created, so the button is added
 * again whenever the alert shows up.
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

	$( document ).on( 'keydown', function ( event ) {
		if ( 'Escape' === event.key ) {
			close();
		}
	} );

	$( function () {
		addButtons();
		if ( window.MutationObserver ) {
			new MutationObserver( addButtons ).observe( document.body, { childList: true, subtree: true } );
		}
	} );
}( jQuery ) );
