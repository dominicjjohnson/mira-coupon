<?php
/**
 * Plugin Name: Mira Coupon
 * Description: Lightweight replacement for Gravity Forms' own "Coupons" add-on. That add-on, used alongside "Multi-Currency for Gravity Forms" (IdeaWP), caused a browser-hanging crash at submission on this site's Stripe checkout form - the live price-recalculation JS both add-ons hook into was conflicting with a conditionally-priced product field. Both add-ons have been disabled. This plugin instead checks a plain text field (CSS class "mira-coupon") against a client-editable list of codes (Forms &rarr; Mira Coupon) and shows a confirmation note. It deliberately does NOT touch Gravity Forms' on-page price/total calculation - the discount is applied only at the actual Stripe charge, after GF's own validation has passed, which is what avoids the crash. Requires Gravity Forms to be installed and active.
 * Version: 1.4.1
 * Author: Miramedia
 * Author URI: https://miramedia.co.uk
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // No direct access.
}

// Bump this on every change and it'll show up in the on-page success
// message too, so you can confirm the live site is actually running
// the version you just uploaded.
define( 'MIRA_COUPON_VERSION', '1.4.1' );

// Option name used to store the editable code list in the database.
define( 'MIRA_COUPON_OPTION', 'mira_coupon_codes' );

/**
 * Refuse to activate without Gravity Forms present and active. This
 * plugin only exists to hook into GF's own form validation and Stripe
 * feed filters - with no GF, there's nothing for it to do, and the
 * merge tags / hooks below would just throw notices. Deactivates
 * itself and shows an explanation instead of activating half-broken.
 */
register_activation_hook( __FILE__, 'mira_coupon_activate' );
function mira_coupon_activate() {
	if ( ! class_exists( 'GFForms' ) ) {
		deactivate_plugins( plugin_basename( __FILE__ ) );
		wp_die(
			'<p><strong>Mira Coupon</strong> requires <strong>Gravity Forms</strong> to be installed and active first.</p>' .
			'<p>Please install/activate Gravity Forms, then activate this plugin again.</p>' .
			'<p><a href="' . esc_url( admin_url( 'plugins.php' ) ) . '">&laquo; Back to Plugins</a></p>',
			'Plugin activation error',
			array( 'back_link' => true )
		);
	}
}

/**
 * Belt-and-braces: also bail out on every request if Gravity Forms
 * gets deactivated later without this plugin being deactivated too
 * (e.g. GF update/rollback). Shows an admin notice rather than fatal
 * errors from the GF-dependent hooks further down this file.
 */
add_action( 'admin_init', 'mira_coupon_check_dependency' );
function mira_coupon_check_dependency() {
	if ( ! class_exists( 'GFForms' ) && current_user_can( 'activate_plugins' ) ) {
		add_action( 'admin_notices', 'mira_coupon_missing_gf_notice' );
	}
}
function mira_coupon_missing_gf_notice() {
	echo '<div class="notice notice-error"><p><strong>Mira Coupon</strong> requires <strong>Gravity Forms</strong>, which is not currently active. Coupon codes will not work until Gravity Forms is reactivated.</p></div>';
}

/**
 * The original hardcoded list. Used only to seed the database option
 * the first time the plugin runs (or if the option is ever deleted),
 * so existing codes don't disappear when upgrading to the DB-backed
 * version of this plugin.
 */
function mira_coupon_get_default_codes() {
	return array(
		'RAYMONDVIP' => 100,
		'SPEAKER15'  => 15,
		'SPONSOR15'  => 15,
		'BIRTHDAY15' => 15,
	);
}

/**
 * Single source of truth for valid codes and their discount percentage.
 * Codes now live in the wp_options table (see the "Mira Coupon" admin
 * page) so the client can add/remove/change codes themselves, without
 * needing a developer to edit this file. Both the front-end JS and the
 * admin page pull from here, so they can never drift out of sync.
 */
function mira_coupon_get_codes() {
	$codes = get_option( MIRA_COUPON_OPTION, null );

	if ( ! is_array( $codes ) ) {
		$codes = mira_coupon_get_default_codes();
		update_option( MIRA_COUPON_OPTION, $codes );
	}

	return $codes;
}

/**
 * Sanitise a submitted coupon code: uppercase, letters/numbers only,
 * so codes stay consistent with how they're matched at submit time.
 */
function mira_coupon_sanitize_code( $code ) {
	$code = strtoupper( trim( (string) $code ) );
	return preg_replace( '/[^A-Z0-9]/', '', $code );
}

/**
 * Enqueue the front-end script on any page that might contain a
 * Gravity Forms form. Kept narrow (only loads when a gform is
 * actually on the page) rather than site-wide.
 */
add_action( 'wp_enqueue_scripts', 'mira_coupon_enqueue_script' );
function mira_coupon_enqueue_script() {
	if ( ! class_exists( 'GFForms' ) ) {
		return;
	}

	// Cache-bust automatically: version the script by its actual
	// last-modified time on disk, so every deploy gets a new ?ver=
	// value with no manual step required (this is exactly the class
	// of bug that started the whole caching investigation - a stray
	// hardcoded version string on a JS file left Cloudflare and
	// browsers serving a year-old cached copy after edits).
	$mira_coupon_js_path = plugin_dir_path( __FILE__ ) . 'mira-coupon.js';
	$mira_coupon_asset_ver = file_exists( $mira_coupon_js_path )
		? (string) filemtime( $mira_coupon_js_path )
		: MIRA_COUPON_VERSION;

	wp_register_script(
		'mira-coupon',
		plugins_url( 'mira-coupon.js', __FILE__ ),
		array(),
		$mira_coupon_asset_ver,
		true
	);

	// Pass the codes to JS as an object of CODE => percentage, plus the
	// plugin version so the success message can show it - lets you
	// confirm at a glance that the live site is running the code you
	// just deployed, not a stale cached copy.
	wp_localize_script( 'mira-coupon', 'MiraCouponData', array(
		'codes'   => mira_coupon_get_codes(),
		'version' => MIRA_COUPON_VERSION,
	) );

	wp_enqueue_script( 'mira-coupon' );
}

/**
 * Find the field ID of the field with CSS class "mira-coupon" on a
 * given form. Works whether $field is an object (GF_Field) or an
 * array, since both show up depending on GF version/context.
 */
function mira_coupon_find_field_id( $form ) {
	if ( empty( $form['fields'] ) ) {
		return null;
	}

	foreach ( $form['fields'] as $field ) {
		$css_class = is_object( $field ) ? ( $field->cssClass ?? '' ) : ( $field['cssClass'] ?? '' );
		if ( strpos( (string) $css_class, 'mira-coupon' ) !== false ) {
			return is_object( $field ) ? $field->id : $field['id'];
		}
	}

	return null;
}

/**
 * Given a form and an entry/lead array, work out whether a valid
 * mira-coupon code was submitted and return its discount percentage
 * (0-100), or null if no valid code was found. Shared by every hook
 * below so the "which code, what %" logic only lives in one place.
 */
function mira_coupon_get_percent_off( $form, $entry ) {
	$coupon_field_id = mira_coupon_find_field_id( $form );
	if ( ! $coupon_field_id ) {
		mira_coupon_log( 'No field with CSS class "mira-coupon" found on form ' . rgar( $form, 'id' ) );
		return null;
	}

	$entered_code = isset( $entry[ $coupon_field_id ] ) ? trim( strtoupper( $entry[ $coupon_field_id ] ) ) : '';
	mira_coupon_log( 'Coupon field id ' . $coupon_field_id . ' raw value: "' . $entered_code . '"' );

	if ( ! $entered_code ) {
		return null;
	}

	$codes = array_change_key_case( mira_coupon_get_codes(), CASE_UPPER );
	if ( ! isset( $codes[ $entered_code ] ) ) {
		mira_coupon_log( 'Code "' . $entered_code . '" not in known list.' );
		return null;
	}

	mira_coupon_log( 'Matched code "' . $entered_code . '" -> ' . $codes[ $entered_code ] . '% off' );
	return $codes[ $entered_code ];
}

/**
 * Debug logging - writes to the PHP error log AND, if Gravity Forms'
 * own logging add-on is active with logging enabled for this plugin,
 * to GF's log viewer too, so we can see exactly what fired during a
 * real test submission without needing server SSH access.
 */
function mira_coupon_log( $message ) {
	if ( function_exists( 'gf_logging' ) && class_exists( 'GFLogging' ) ) {
		GFLogging::include_logger();
		gf_logging()->log_debug( 'mira-coupon: ' . $message, 'mira-coupon' );
	}
	error_log( 'MIRA-COUPON: ' . $message );
}

/**
 * IMPORTANT: gform_product_info is deliberately NOT used to apply
 * the discount. It turns out Gravity Forms also uses this same
 * filtered data to validate the submitted price against what it
 * expects server-side - and since we never touch the on-page price
 * (by design, to avoid the original crash), the browser still
 * submits the full undiscounted price. Discounting the "expected"
 * value here made GF think the submission had been tampered with
 * ("Submitted value does not match expected value") and blocked it
 * outright. So this hook is left in place for logging/diagnostic
 * visibility only - it does NOT modify $product_info.
 *
 * The discount is applied purely at the Stripe-specific hooks below,
 * which run AFTER GF's own validation has already passed. This means
 * the stored entry/Total/notifications will show the full,
 * undiscounted price - only the actual Stripe charge is discounted.
 * Staff processing entries manually can still see the coupon code in
 * the entry data and adjust any invoice accordingly.
 */
add_filter( 'gform_product_info', 'mira_coupon_log_product_info', 10, 3 );
function mira_coupon_log_product_info( $product_info, $form, $lead ) {
	mira_coupon_log( 'gform_product_info fired for form ' . rgar( $form, 'id' ) . ' (not modifying - see comment above)' );
	mira_coupon_get_percent_off( $form, $lead ); // logs the match/no-match, result unused here.
	return $product_info;
}

/**
 * Stripe: classic "Products and Services" feed, WITHOUT Stripe's
 * Payment Element enabled. This directly overrides the amount Stripe
 * is told to charge, independent of whatever gform_product_info did
 * or didn't manage to influence upstream - so this is the definitive
 * fix for the charge amount specifically, for this Stripe mode.
 */
add_filter( 'gform_stripe_charge_pre_create', 'mira_coupon_stripe_charge_pre_create', 10, 5 );
function mira_coupon_stripe_charge_pre_create( $charge_meta, $feed, $submission_data, $form, $entry ) {
	mira_coupon_log( 'gform_stripe_charge_pre_create fired for form ' . rgar( $form, 'id' ) . '. charge_meta amount before: ' . rgar( $charge_meta, 'amount' ) );

	$percent_off = mira_coupon_get_percent_off( $form, $entry );
	if ( $percent_off === null ) {
		return $charge_meta;
	}

	$multiplier = ( 100 - $percent_off ) / 100;

	if ( isset( $charge_meta['amount'] ) ) {
		$charge_meta['amount'] = $charge_meta['amount'] * $multiplier;
	}

	mira_coupon_log( 'charge_meta amount after: ' . rgar( $charge_meta, 'amount' ) );

	return $charge_meta;
}

/**
 * Stripe: Products and Services feed WITH "Use Stripe's Payment
 * Element" enabled. GF's docs say this needs to be used ALONGSIDE
 * gform_stripe_charge_pre_create above, not instead of it.
 */
add_filter( 'gform_stripe_payment_element_initial_payment_information', 'mira_coupon_stripe_payment_element', 10, 4 );
function mira_coupon_stripe_payment_element( $payment_information, $feed, $submission_data, $form ) {
	mira_coupon_log( 'gform_stripe_payment_element_initial_payment_information fired for form ' . rgar( $form, 'id' ) . '. amount before: ' . rgar( $payment_information, 'amount' ) );

	// No $entry object available yet at this point in this hook, so
	// read the coupon field straight from $_POST for this one case.
	$coupon_field_id = mira_coupon_find_field_id( $form );
	$raw_entry       = array();
	if ( $coupon_field_id && isset( $_POST[ 'input_' . $coupon_field_id ] ) ) {
		$raw_entry[ $coupon_field_id ] = sanitize_text_field( wp_unslash( $_POST[ 'input_' . $coupon_field_id ] ) );
	}

	$percent_off = mira_coupon_get_percent_off( $form, $raw_entry );
	if ( $percent_off === null ) {
		return $payment_information;
	}

	$multiplier = ( 100 - $percent_off ) / 100;

	if ( isset( $payment_information['amount'] ) ) {
		$payment_information['amount'] = $payment_information['amount'] * $multiplier;
	}

	mira_coupon_log( 'payment_information amount after: ' . rgar( $payment_information, 'amount' ) );

	return $payment_information;
}

/**
 * Stripe Checkout (hosted redirect page). Only relevant if your
 * Stripe feed is using the Checkout collection method - the two
 * hooks above do not fire at all in that mode.
 */
add_filter( 'gform_stripe_session_data', 'mira_coupon_stripe_session_data', 10, 4 );
function mira_coupon_stripe_session_data( $session_data, $feed, $submission_data, $form ) {
	mira_coupon_log( 'gform_stripe_session_data fired for form ' . rgar( $form, 'id' ) );

	$coupon_field_id = mira_coupon_find_field_id( $form );
	$raw_entry       = array();
	if ( $coupon_field_id && isset( $_POST[ 'input_' . $coupon_field_id ] ) ) {
		$raw_entry[ $coupon_field_id ] = sanitize_text_field( wp_unslash( $_POST[ 'input_' . $coupon_field_id ] ) );
	}

	$percent_off = mira_coupon_get_percent_off( $form, $raw_entry );
	if ( $percent_off === null ) {
		return $session_data;
	}

	$multiplier = ( 100 - $percent_off ) / 100;

	if ( ! empty( $session_data['line_items'] ) ) {
		foreach ( $session_data['line_items'] as &$line_item ) {
			if ( isset( $line_item['price_data']['unit_amount'] ) ) {
				$line_item['price_data']['unit_amount'] = (int) round( $line_item['price_data']['unit_amount'] * $multiplier );
			}
		}
		unset( $line_item );
	}

	mira_coupon_log( 'session_data line_items after discount: ' . wp_json_encode( rgar( $session_data, 'line_items' ) ) );

	return $session_data;
}

/**
 * Find the "Total" field on a form, so we can read the full
 * (undiscounted) order total straight from the entry.
 */
function mira_coupon_find_total_field_id( $form ) {
	if ( empty( $form['fields'] ) ) {
		return null;
	}

	foreach ( $form['fields'] as $field ) {
		$type = is_object( $field ) ? $field->type : ( $field['type'] ?? '' );
		if ( $type === 'total' ) {
			return is_object( $field ) ? $field->id : $field['id'];
		}
	}

	return null;
}

/**
 * Work out the discounted total for an entry, formatted as money in
 * the entry's own currency (e.g. "£590.75"). Falls back to the full
 * (undiscounted) total, correctly formatted, if no coupon was used -
 * so this is always safe to drop into a template.
 */
function mira_coupon_get_discounted_total_formatted( $form, $entry ) {
	$total_field_id = mira_coupon_find_total_field_id( $form );
	if ( ! $total_field_id || ! isset( $entry[ $total_field_id ] ) ) {
		return null;
	}

	$currency_code = rgar( $entry, 'currency' );
	$raw_total     = GFCommon::to_number( $entry[ $total_field_id ], $currency_code );
	if ( $raw_total === null ) {
		return null;
	}

	$percent_off = mira_coupon_get_percent_off( $form, $entry );
	$multiplier  = $percent_off === null ? 1 : ( 100 - $percent_off ) / 100;

	return GFCommon::to_money( $raw_total * $multiplier, $currency_code );
}

/**
 * Short human-readable summary of whether a coupon was used, for
 * dropping into invoice/notification emails, e.g. "SPEAKER15 (15% off)"
 * or "No coupon applied".
 */
function mira_coupon_get_coupon_summary( $form, $entry ) {
	$coupon_field_id = mira_coupon_find_field_id( $form );
	$code            = ( $coupon_field_id && isset( $entry[ $coupon_field_id ] ) ) ? trim( $entry[ $coupon_field_id ] ) : '';
	$percent_off     = mira_coupon_get_percent_off( $form, $entry );

	if ( ! $code || $percent_off === null ) {
		return 'No coupon applied';
	}

	return strtoupper( $code ) . ' (' . $percent_off . '% off)';
}

/**
 * Two custom merge tags for use in Gravity Forms notification and
 * confirmation templates (e.g. the invoice email that currently shows
 * "Total Paid: {total}"):
 *
 *   {mira_discounted_total} - the actual amount charged, after any
 *                              coupon, formatted as money (e.g. "£590.75")
 *   {mira_coupon_summary}   - e.g. "SPEAKER15 (15% off)" or
 *                              "No coupon applied"
 *
 * Both are safe to use even when no coupon was entered - they just
 * show the full price / "No coupon applied". Add them via the merge
 * tag picker (the little chevron next to the field) in the
 * notification editor, or type them directly into the message body.
 */
add_filter( 'gform_custom_merge_tags', 'mira_coupon_custom_merge_tags', 10, 4 );
function mira_coupon_custom_merge_tags( $merge_tags, $form_id, $fields, $element_id ) {
	$merge_tags[] = array(
		'label' => 'Mira Coupon: Discounted Total',
		'tag'   => '{mira_discounted_total}',
	);
	$merge_tags[] = array(
		'label' => 'Mira Coupon: Summary',
		'tag'   => '{mira_coupon_summary}',
	);
	return $merge_tags;
}

add_filter( 'gform_replace_merge_tags', 'mira_coupon_replace_merge_tags', 10, 7 );
function mira_coupon_replace_merge_tags( $text, $form, $entry, $url_encode, $esc_html, $nl2br, $format ) {
	if ( strpos( $text, '{mira_discounted_total}' ) !== false ) {
		$discounted = mira_coupon_get_discounted_total_formatted( $form, $entry );
		$text       = str_replace( '{mira_discounted_total}', $discounted !== null ? $discounted : '', $text );
	}

	if ( strpos( $text, '{mira_coupon_summary}' ) !== false ) {
		$text = str_replace( '{mira_coupon_summary}', mira_coupon_get_coupon_summary( $form, $entry ), $text );
	}

	return $text;
}

/**
 * Admin page listing the current codes, with a form to add a new one
 * and a delete button on each row - so whoever manages entries day-to-
 * day can add/remove codes themselves without needing a developer to
 * edit the plugin file.
 *
 * Lives as a submenu under Gravity Forms' own "Forms" menu (rather
 * than a top-level menu item) since it only makes sense in the
 * context of GF forms, and is added on a very late priority so it
 * sits at the bottom, below GF's own submenu items (Forms, entries,
 * Import/Export, Add-Ons, Settings, etc).
 */
add_action( 'admin_menu', 'mira_coupon_admin_menu', 999 );
function mira_coupon_admin_menu() {
	add_submenu_page(
		'gf_edit_forms',
		'Mira Coupon Codes',
		'Mira Coupon',
		'manage_options',
		'mira-coupon',
		'mira_coupon_admin_page'
	);
}

/**
 * Handles the "Add coupon" form submission from the admin page.
 * Registered on admin_post so it runs before any page output, which
 * lets it redirect back with a success/error message afterwards.
 */
add_action( 'admin_post_mira_coupon_add', 'mira_coupon_handle_add' );
function mira_coupon_handle_add() {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'You do not have permission to do this.' ) );
	}
	check_admin_referer( 'mira_coupon_add' );

	$code    = mira_coupon_sanitize_code( $_POST['mira_coupon_code'] ?? '' );
	$percent = isset( $_POST['mira_coupon_percent'] ) ? absint( $_POST['mira_coupon_percent'] ) : -1;
	$percent = max( 0, min( 100, $percent ) );

	$redirect_args = array( 'page' => 'mira-coupon' );

	if ( ! $code ) {
		$redirect_args['mira_coupon_error'] = 'empty_code';
	} else {
		$codes         = mira_coupon_get_codes();
		$codes[ $code ] = $percent;
		update_option( MIRA_COUPON_OPTION, $codes );
		$redirect_args['mira_coupon_added'] = $code;
	}

	wp_safe_redirect( add_query_arg( $redirect_args, admin_url( 'admin.php' ) ) );
	exit;
}

/**
 * Handles the "Delete" button next to each code on the admin page.
 */
add_action( 'admin_post_mira_coupon_delete', 'mira_coupon_handle_delete' );
function mira_coupon_handle_delete() {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'You do not have permission to do this.' ) );
	}
	check_admin_referer( 'mira_coupon_delete' );

	$code  = mira_coupon_sanitize_code( $_POST['mira_coupon_code'] ?? '' );
	$codes = mira_coupon_get_codes();

	if ( $code && isset( $codes[ $code ] ) ) {
		unset( $codes[ $code ] );
		update_option( MIRA_COUPON_OPTION, $codes );
	}

	wp_safe_redirect( add_query_arg( array(
		'page'                 => 'mira-coupon',
		'mira_coupon_deleted'  => $code,
	), admin_url( 'admin.php' ) ) );
	exit;
}

function mira_coupon_admin_page() {
	$codes = mira_coupon_get_codes();
	ksort( $codes );
	?>
	<div class="wrap">
		<h1>Mira Coupon Codes <small style="font-weight:normal;color:#666;">v<?php echo esc_html( MIRA_COUPON_VERSION ); ?></small></h1>

		<?php if ( ! empty( $_GET['mira_coupon_added'] ) ) : ?>
			<div class="notice notice-success is-dismissible"><p>Coupon "<?php echo esc_html( sanitize_text_field( wp_unslash( $_GET['mira_coupon_added'] ) ) ); ?>" saved.</p></div>
		<?php elseif ( ! empty( $_GET['mira_coupon_error'] ) ) : ?>
			<div class="notice notice-error is-dismissible"><p>Please enter a coupon code (letters/numbers only).</p></div>
		<?php elseif ( ! empty( $_GET['mira_coupon_deleted'] ) ) : ?>
			<div class="notice notice-success is-dismissible"><p>Coupon "<?php echo esc_html( sanitize_text_field( wp_unslash( $_GET['mira_coupon_deleted'] ) ) ); ?>" deleted.</p></div>
		<?php endif; ?>

		<p>This plugin replaces Gravity Forms' own "Coupons" add-on, which - used alongside "Multi-Currency for Gravity Forms" (IdeaWP) - was hanging visitors' browsers completely on submission via the live price-recalculation JS both add-ons hook into. Both add-ons have been disabled; this plugin does the same job (checking a code and confirming it to the visitor) without touching the on-page price, which avoids the conflict. See <code>mira-coupon.php</code> for the full technical write-up.</p>
		<p>These are the currently valid discount codes. Add, or delete codes below - changes take effect immediately, site-wide.</p>
		<p><strong>Note:</strong> entering a valid code on a form shows a confirmation message to the visitor, but does not change the Total shown on the page or the stored entry total - that still shows the full price by design. The discount is applied automatically to the actual amount charged via Stripe.</p>
		<p><strong>Invoice / notification emails:</strong> to show the coupon and discounted price in an email, add these merge tags to the notification template (Forms &rarr; Notifications &rarr; edit &rarr; message body): <code>{mira_coupon_summary}</code> (e.g. "SPEAKER15 (15% off)" or "No coupon applied") and <code>{mira_discounted_total}</code> (the actual amount charged, e.g. "&pound;590.75"). Both work correctly even with no coupon applied.</p>

		<table class="widefat striped" style="max-width: 500px;">
			<thead>
				<tr>
					<th>Code</th>
					<th>Discount</th>
					<th></th>
				</tr>
			</thead>
			<tbody>
				<?php if ( empty( $codes ) ) : ?>
					<tr><td colspan="3"><em>No coupon codes yet.</em></td></tr>
				<?php endif; ?>
				<?php foreach ( $codes as $code => $percent ) : ?>
					<tr>
						<td><code><?php echo esc_html( $code ); ?></code></td>
						<td><?php echo esc_html( $percent ); ?>% off</td>
						<td>
							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin:0;" onsubmit="return confirm('Delete coupon &quot;<?php echo esc_js( $code ); ?>&quot;?');">
								<?php wp_nonce_field( 'mira_coupon_delete' ); ?>
								<input type="hidden" name="action" value="mira_coupon_delete" />
								<input type="hidden" name="mira_coupon_code" value="<?php echo esc_attr( $code ); ?>" />
								<button type="submit" class="button button-small">Delete</button>
							</form>
						</td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>

		<h2>Add a coupon</h2>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<?php wp_nonce_field( 'mira_coupon_add' ); ?>
			<input type="hidden" name="action" value="mira_coupon_add" />
			<table class="form-table" style="max-width: 500px;">
				<tbody>
					<tr>
						<th scope="row"><label for="mira_coupon_code">Code</label></th>
						<td><input type="text" id="mira_coupon_code" name="mira_coupon_code" class="regular-text" style="text-transform:uppercase;" required maxlength="50" placeholder="e.g. SUMMER20" /></td>
					</tr>
					<tr>
						<th scope="row"><label for="mira_coupon_percent">Discount %</label></th>
						<td><input type="number" id="mira_coupon_percent" name="mira_coupon_percent" min="0" max="100" step="1" required value="15" /></td>
					</tr>
				</tbody>
			</table>
			<?php submit_button( 'Add Coupon' ); ?>
		</form>
		<p style="color:#666;">Adding a code that already exists will overwrite its discount percentage.</p>

		<hr />
		<p style="color:#666;">Mira Coupon plugin, built by <a href="https://miramedia.co.uk" target="_blank" rel="noopener noreferrer">Miramedia</a>.</p>
	</div>
	<?php
}
