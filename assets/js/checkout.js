/**
 * Paynet, classic checkout and "Pay for order": method choice (ТЗ этап 7б).
 * Marks the chosen method (saved cards are shown only under "Cards, Apple Pay, Google Pay") and keeps the choice
 * when WooCommerce re-renders the payment section (update_checkout).
 */
( function () {
	var chosen = '';

	function mark() {
		document.querySelectorAll( '.paynet-wc-method' ).forEach( function ( li ) {
			var input = li.querySelector( 'input[name="paynet_wc_method"]' );
			li.classList.toggle( 'is-selected', !! ( input && input.checked ) );
		} );
	}

	function restore() {
		if ( chosen ) {
			var input = document.querySelector( 'input[name="paynet_wc_method"][value="' + chosen + '"]' );
			if ( input ) {
				input.checked = true;
			}
		}
		mark();
	}

	document.addEventListener( 'change', function ( event ) {
		if ( event.target && 'paynet_wc_method' === event.target.name ) {
			chosen = event.target.value;
			mark();
		}
	} );

	if ( window.jQuery ) {
		window.jQuery( document.body ).on( 'updated_checkout payment_method_selected', restore );
	}
	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', restore );
	} else {
		restore();
	}
} )();
