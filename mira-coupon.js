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

/**
 * Currency lock enforcer.
 *
 * Some forms' on-page price was being rewritten from the correct
 * currency to the wrong one by something client-side that isn't this
 * site's Multi-Currency plugin (confirmed via testing: it happens with
 * WPBakery active on a stock theme, AND separately with the site's own
 * "pink" theme active with WPBakery off - two unrelated causes, same
 * symptom). Rather than chase down vendor/theme JS we don't control,
 * this watches any form listed in MiraCouponData.currencyByForm and
 * snaps the displayed currency SYMBOL back to the one it should be,
 * every time something changes it.
 *
 * Deliberately symbol-only: it never touches the number GF calculates,
 * so genuine price changes (selecting products/quantities) still work
 * normally - only a wrong symbol gets corrected. Has no effect on the
 * actual amount charged via Stripe, which this bug never affected.
 */
( function () {
	'use strict';

	if ( typeof MiraCouponData === 'undefined' || ! MiraCouponData.currencyByForm || ! MiraCouponData.currencySymbols ) {
		return;
	}

	var currencyByForm = MiraCouponData.currencyByForm;
	var symbols = MiraCouponData.currencySymbols;

	function escapeRegExp( str ) {
		return str.replace( /[.*+?^${}()|[\]\\]/g, '\\$&' );
	}

	// Build a single regex matching ANY of our known currency symbols,
	// so "wrong symbol -> desired symbol" works regardless of which
	// wrong symbol got put there.
	var allSymbols = [];
	for ( var code in symbols ) {
		if ( Object.prototype.hasOwnProperty.call( symbols, code ) ) {
			allSymbols.push( symbols[ code ] );
		}
	}
	var symbolPattern = new RegExp( '[' + allSymbols.map( escapeRegExp ).join( '' ) + ']', 'g' );

	function correctWrapper( wrapper, desiredSymbol ) {
		// Plain text nodes (spans, labels, etc.)
		var walker = document.createTreeWalker( wrapper, NodeFilter.SHOW_TEXT, null, false );
		var node;
		while ( ( node = walker.nextNode() ) ) {
			var original = node.nodeValue;
			var corrected = original.replace( symbolPattern, desiredSymbol );
			if ( corrected !== original ) {
				node.nodeValue = corrected;
			}
		}

		// Some GF price/total fields render their displayed value as a
		// readonly <input>, not a text node - confirmed on this form via
		// wrapper.innerText coming back with no symbol/number at all
		// even though one is clearly visible on screen. .value is a
		// property/attribute, not text content, so the TreeWalker above
		// never sees it - has to be corrected separately.
		var fields = wrapper.querySelectorAll( 'input, textarea' );
		for ( var i = 0; i < fields.length; i++ ) {
			var field = fields[ i ];
			var val = field.value;
			if ( typeof val === 'string' && val ) {
				var correctedVal = val.replace( symbolPattern, desiredSymbol );
				if ( correctedVal !== val ) {
					field.value = correctedVal;
				}
			}
		}
	}

	/**
	 * Re-asserts the correct symbol on a short, continuous timer rather
	 * than relying on a single MutationObserver attached once. Real-world
	 * testing showed a MutationObserver watching the wrapper element
	 * directly can go silent: Gravity Forms 2.9+ has its own visibility-
	 * driven re-render lifecycle (gform_pre_post_render /
	 * triggerPostRenderEvents, seen in this exact page's markup), and
	 * WPBakery/the theme can replace the #gform_wrapper_{id} element
	 * wholesale rather than editing its text in place - either of which
	 * leaves an observer attached to the old, now-detached node with
	 * nothing left to watch. Polling re-queries the wrapper by ID fresh
	 * every tick, so it keeps working no matter HOW a rewrite happens
	 * (in-place text edit, full node replace, delayed AJAX re-render, a
	 * rewriter with its own repeating timer, etc.) without needing to
	 * know its internals. 300ms is imperceptible to visitors and cheap
	 * enough for a small subtree scan on just the locked form(s).
	 */
	function lockForm( formId, desiredSymbol ) {
		setInterval( function () {
			var wrapper = document.getElementById( 'gform_wrapper_' + formId );
			if ( wrapper ) {
				correctWrapper( wrapper, desiredSymbol );
			}
		}, 300 );
	}

	function init() {
		for ( var formId in currencyByForm ) {
			if ( ! Object.prototype.hasOwnProperty.call( currencyByForm, formId ) ) {
				continue;
			}
			var desiredSymbol = symbols[ currencyByForm[ formId ] ];
			if ( desiredSymbol ) {
				lockForm( formId, desiredSymbol );
			}
		}
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
} )();
