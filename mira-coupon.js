/**
 * Mira Coupon - front-end check.
 *
 * Deliberately does NOT touch Gravity Forms' price/total calculation
 * or fire any AJAX. It only watches the text field(s) with CSS class
 * "mira-coupon" and shows/hides a static confirmation message.
 *
 * To wire up a form: give the replacement coupon text field the
 * Custom CSS Class "mira-coupon" in the Gravity Forms field editor.
 * No other setup needed - this script finds it automatically.
 */
( function () {
	'use strict';

	if ( typeof MiraCouponData === 'undefined' || ! MiraCouponData.codes ) {
		return;
	}

	// Normalise codes to upper-case for a case-insensitive match.
	var codes = {};
	for ( var key in MiraCouponData.codes ) {
		if ( Object.prototype.hasOwnProperty.call( MiraCouponData.codes, key ) ) {
			codes[ key.toUpperCase() ] = MiraCouponData.codes[ key ];
		}
	}

	function createMessageEl( input ) {
		var msg = document.createElement( 'div' );
		msg.className = 'mira-coupon-message';
		msg.style.marginTop = '6px';
		msg.style.fontSize = '0.9em';
		input.parentNode.insertBefore( msg, input.nextSibling );
		return msg;
	}

	function checkValue( input, msgEl ) {
		var raw = ( input.value || '' ).trim().toUpperCase();

		if ( ! raw ) {
			msgEl.textContent = '';
			return;
		}

		if ( Object.prototype.hasOwnProperty.call( codes, raw ) ) {
			msgEl.style.color = '#2a7a2a';
			msgEl.textContent = 'Coupon applied to price in the next stage';

			if ( MiraCouponData.version ) {
				// Version tag is white-on-white by design: it's there so
				// we can confirm (via right-click > Inspect, or selecting
				// the text) that a deploy actually landed, without
				// showing a stray version number to visitors.
				var versionEl = document.createElement( 'span' );
				versionEl.textContent = ' (v' + MiraCouponData.version + ')';
				versionEl.style.color = '#fff';
				versionEl.setAttribute( 'aria-hidden', 'true' );
				msgEl.appendChild( versionEl );
			}
		} else {
			msgEl.style.color = '#a33';
			msgEl.textContent = 'Invalid Coupon';
		}
	}

	function init() {
		var wrappers = document.querySelectorAll( '.mira-coupon input[type="text"], .mira-coupon input[type="text"] input' );
		// GF wraps the input inside a div/li with the custom class, so
		// also handle the case where the class is on a container.
		var inputs = document.querySelectorAll( '.mira-coupon input[type="text"]' );

		if ( ! inputs.length ) {
			return;
		}

		inputs.forEach( function ( input ) {
			var msgEl = createMessageEl( input );
			input.addEventListener( 'blur', function () {
				checkValue( input, msgEl );
			} );
			input.addEventListener( 'change', function () {
				checkValue( input, msgEl );
			} );
		} );
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
} )();
