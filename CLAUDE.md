# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## What this is

A WordPress plugin (`mira-coupon.php` + `mira-coupon.js`) that replaces Gravity Forms' own "Coupons"
add-on. That add-on, used alongside "Multi-Currency for Gravity Forms" (IdeaWP), hung visitors'
browsers completely on submission via the live price-recalculation JS both add-ons hook into,
conflicting with this site's Stripe checkout. Both add-ons were disabled. This plugin re-implements just enough of the same
functionality to work around that conflict: it checks a coupon code typed into a form field against
a client-editable list, shows a confirmation message, and applies the discount only at the point
Stripe is actually charged — never to the on-page price or the stored entry total.

There is no build step, package manager, or test suite — it's two plain files loaded directly by
WordPress. Validate changes with `php -l mira-coupon.php` and by testing a real submission on a
Gravity Forms + Stripe form (see "Testing changes" below).

## Commands

- Lint/syntax-check PHP: `php -l mira-coupon.php`
- No JS build/lint tooling is configured; `mira-coupon.js` is a plain, unbundled IIFE enqueued as-is.
- No automated test suite exists. Test manually (see below).

## Architecture

**Single source of truth for codes**: `mira_coupon_get_codes()` reads a `CODE => percent_off` array
from the `mira_coupon_codes` option in `wp_options`. On first read (or if the option is ever deleted)
it seeds itself from `mira_coupon_get_default_codes()`. Every other function — the front-end script
localization, the Stripe discount hooks, the admin page — calls this one function, so there is no
other place codes are defined.

**Hard dependency on Gravity Forms**: `register_activation_hook` refuses to activate the plugin if
`GFForms` isn't present (shows an explanation and deactivates itself). An `admin_init` check also
shows a persistent admin notice if GF is deactivated later without this plugin being deactivated too.
Most of the rest of the file assumes GF is active and its functions (`rgar()`, `GFCommon::*`, GF
filter hooks) are available.

**Field discovery by CSS class, not field ID**: forms aren't hardcoded by ID. Instead,
`mira_coupon_find_field_id()` scans `$form['fields']` for whichever field has the custom CSS class
`mira-coupon` (set in the Gravity Forms field editor), and `mira_coupon_find_total_field_id()` finds
the field of type `total`. This is what lets the plugin work on any form without per-form
configuration — just add the CSS class to a text field.

**Why the discount is applied where it is (this is the crux of the whole plugin)**: the discount is
deliberately **not** applied via `gform_product_info`. GF uses that same filtered data to validate the
submitted price server-side, and since the browser never sees a discounted price (by design), the two
values mismatched and GF blocked the submission ("Submitted value does not match expected value").
That hook (`mira_coupon_log_product_info`) is kept in the file only for logging visibility and
explicitly does not modify the data — see the comment above it before touching this area.

Instead, the discount is applied only in the Stripe-specific filters, which run *after* GF's own
validation has already passed:
- `gform_stripe_charge_pre_create` — classic Stripe "Products and Services" feed (no Payment Element).
- `gform_stripe_payment_element_initial_payment_information` — same feed with Stripe's Payment
  Element enabled; GF's docs say this must run *alongside* the hook above, not instead of it.
- `gform_stripe_session_data` — Stripe Checkout (hosted redirect) collection method.

Exactly one of these three fires per submission depending on how the site's Stripe feed is
configured. All three share the same `mira_coupon_get_percent_off( $form, $entry )` lookup so the
"which code, what %" logic lives in one place. Two of the three hooks fire before a `$entry` object
exists, so they read the raw field value straight from `$_POST['input_' . $field_id]` instead.

**Net effect**: the on-page Total, the stored GF entry, and any GF notification/confirmation using
`{total}` all show the **full, undiscounted** price. Only the actual amount charged via Stripe is
reduced. Staff can see the coupon code in the entry and adjust invoices manually if needed. Two
custom merge tags — `{mira_discounted_total}` and `{mira_coupon_summary}` — are provided
(`gform_custom_merge_tags` / `gform_replace_merge_tags`) so notification templates can surface the
actual charged amount without the plugin needing to touch GF's own Total calculation.

**Admin UI**: lives as a submenu under Gravity Forms' own "Forms" menu (`add_submenu_page` on parent
slug `gf_edit_forms`, registered at `admin_menu` priority `999` so it sits at the bottom of GF's own
submenu items) rather than a top-level menu. Add/delete actions post to `admin-post.php` via
`admin_post_mira_coupon_add` / `admin_post_mira_coupon_delete`, each nonce-checked and gated on
`manage_options`, then redirect back to the page with a success/error query arg for the notice banner.
Codes are sanitized (`mira_coupon_sanitize_code`: uppercase, `[A-Z0-9]` only) and percentages clamped
to 0–100 before being written back to the option.

**Front end (`mira-coupon.js`)**: deliberately does nothing beyond a text match — no AJAX, no touching
GF's price calculation. `wp_localize_script` passes the current codes (as `MiraCouponData.codes`) and
`MIRA_COUPON_VERSION` into the page. The script watches `blur`/`change` on `.mira-coupon input[type="text"]`
and shows a static "valid"/"invalid" message next to the field. The script's own `?ver=` cache-buster
is the file's on-disk `filemtime()`, not a hardcoded string — a stale-Cloudflare-cache bug is why this
pattern exists, so don't replace it with a fixed version string.

**Logging**: `mira_coupon_log()` writes to PHP's `error_log` always, and additionally to Gravity
Forms' own log viewer (Forms → Settings → Logging) when GF's logging add-on is active. Useful for
diagnosing why a code didn't match during a real submission without server access.

**Currency lock (per form)**: a second, unrelated feature bolted onto this plugin because it already
had the right admin-UI/options-table scaffolding. The site only ever takes payment in USD or GBP.
On some pages the on-page price was being rewritten to the wrong currency symbol by client-side JS
that is **not** Multi-Currency for Gravity Forms — that plugin's own geo-detection was confirmed
correctly set to a static, form-based currency (curl vs. browser testing showed the server always
renders the right price). The actual cause turned out to be two separate, unrelated bugs with the
same symptom: WPBakery's own front-end JS rewrites it on a stock theme with WPBakery active, and
this site's "pink" theme rewrites it independently even with WPBakery switched off. Rather than
patch two pieces of vendor/theme code, `mira_coupon_get_currency_overrides()` reads a
`form_id => 'usd'|'gbp'` map from the `mira_coupon_currency_by_form` option (admin UI: Forms → Mira
Coupon → "Currency lock (per form)", listing every active GF form with a Default/$/£ dropdown, saved
as one batch via `admin_post_mira_coupon_save_currency`). This map, plus the `usd`/`gbp` → symbol
lookup from `mira_coupon_currency_symbols()`, is localized into `MiraCouponData.currencyByForm` /
`currencySymbols` alongside the coupon codes.

The enforcement itself lives entirely in `mira-coupon.js`, in a second, independent IIFE. It
deliberately uses a **300ms polling interval** re-querying `#gform_wrapper_{id}` by ID fresh on every
tick, rather than a single `MutationObserver` attached once — that was the first implementation, and
it went silent in real testing: Gravity Forms 2.9+ has its own visibility-driven re-render lifecycle
(`gform_pre_post_render` / `triggerPostRenderEvents`, confirmed present in this site's rendered
markup), and WPBakery/the theme can replace the `#gform_wrapper_{id}` element wholesale rather than
editing its text in place — either of which leaves an observer watching a detached node with nothing
left to fire on. Polling for the current wrapper element every tick and walking its text nodes with a
`TreeWalker`, regex-replacing any of our known currency symbols with the desired one, works regardless
of *how* a rewrite happens (in-place text edit, full node replace, delayed AJAX re-render, a rewriter
with its own repeating timer) without needing to know its internals. It also separately corrects
`value` on any `<input>`/`<textarea>` inside the wrapper — confirmed necessary on at least one form
where the displayed price/total is a readonly `<input>`, not a text node at all (`wrapper.innerText`
came back with no symbol or number even though one was clearly visible on screen), so the
`TreeWalker` pass alone silently did nothing. This is **symbol-only** — it
never touches the numeric value, so GF's own legitimate price recalculation (selecting
products/quantities) keeps working normally, and it has no effect on the actual amount charged via
Stripe (which this bug never affected — only the on-page display was ever wrong).

## Testing changes

There's no automated test suite. To verify a change:
1. `php -l mira-coupon.php` to catch syntax errors.
2. On a real WordPress + Gravity Forms + Stripe environment, add the `mira-coupon` CSS class to a text
   field on a test form, submit with a known-valid and a known-invalid code, and confirm:
   - the front-end message matches (valid/invalid), including the plugin version tag;
   - the on-page Total and stored entry Total are unaffected;
   - the actual Stripe charge amount reflects the discount, for whichever feed mode (classic /
     Payment Element / Checkout) the form uses;
   - any notification using `{mira_discounted_total}` / `{mira_coupon_summary}` renders correctly.
3. If touching the admin page, confirm add/delete round-trip correctly and that the plugin still
   refuses to activate with Gravity Forms deactivated.
4. If touching the currency lock: set a form to $ or £ on the admin page, load that form on a real
   (non-preview) page where the wrong-symbol bug reproduces, and confirm the price snaps to and stays
   at the locked symbol - including after changing a product/quantity selection, to confirm the
   numeric value still updates normally and isn't frozen by the lock.
