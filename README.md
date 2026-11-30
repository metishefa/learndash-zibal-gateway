# Zibal Payment Gateway for LearnDash

Accept online payments for LearnDash courses and groups through the [Zibal](https://zibal.ir) payment gateway. Built for nadermodir.com (Persian, Toman prices, LearnDash 5.x).

## How it works

1. The payment button appears automatically in the course price box (LearnDash's Modern sidebar pricing section, right under the course price) — for guests the variation choice shows there and LearnDash's own login button follows it. On pages without that price box it stays below the course content; on classic LearnDash pages it renders through the infobar hook instead. To place it elsewhere, use the `[ld_zibal_button]` shortcode on any page, with `course_id` or `group_id` to pick the product. The student must be logged in to pay. All frontend text is Persian (prices in تومان, all buyer-facing messages in Persian).
2. **Variable pricing:** on the course/group edit screen, the "Course Variations" box sets two prices — با پشتیبانی آنلاین (with online support) and بدون پشتیبانی (without support). The buyer picks one on the course page; the price is re-resolved server-side from the stored values (never taken from the request) and the chosen option is recorded on the order. Leave both empty to charge the single LearnDash price instead; an option left empty falls back to the LearnDash price.
2. The plugin creates a pending payment record, calls Zibal `POST /v1/request`, and redirects the student to `https://gateway.zibal.ir/start/{trackId}`.
3. Zibal redirects back to `?ld_zibal_callback=1` with `success`, `trackId`, `orderId`, `status`.
4. The plugin calls `POST /v1/verify` **server-side** and only completes the payment when:
   - verify `result` is `100` (verified) or `201` (already verified), **and**
   - verify `status` is `1` (paid and verified), **and**
   - the returned `amount` equals the stored Rial amount, **and**
   - the returned `orderId` equals the stored order ID.
5. On success the student is enrolled automatically (`ld_update_course_access` / `ld_update_group_access`) and access is confirmed. On failure nothing is enrolled.

Completion is idempotent: a completed record is never enrolled twice, and a failed record is never re-processed from the callback.

## Amounts and currency

Zibal only speaks **Rial**. The plugin has a "LearnDash prices are in" setting:

- **Toman** (default): prices are multiplied by 10 before sending to Zibal.
- **Rial**: prices are sent as-is.

Zibal's minimum is 1,000 Rial. A course priced at 1,000,000 Toman is charged as 10,000,000 Rial.

## Setup

1. Install and activate (LearnDash LMS must be active).
2. Go to **LearnDash LMS > Zibal Gateway**:
   - Enable the gateway.
   - Leave **test mode on** while testing. In test mode the literal merchant `zibal` is used (Zibal's documented test account, same API host, no real money).
   - For live payments: turn test mode **off** and enter your real merchant ID from the Zibal panel.
   - Confirm the price currency (Toman by default).
3. Set the course price in the course settings (Buy Now access mode).
4. Add the button:
   - On the course page itself: `[ld_zibal_button]`
   - On any other page: `[ld_zibal_button course_id="123"]` or `[ld_zibal_button group_id="45"]`
   - Custom label: `[ld_zibal_button text="Buy now"]`
5. Optional: set a custom return URL (after success) and cancel URL (after cancel/failure). Defaults return to the course page with a result notice.

## Testing checklist (test mode first, staging first)

- [ ] Test mode on, gateway enabled, button shows the price on a course page.
- [ ] Logged-out visitor sees the login prompt instead of the payment form.
- [ ] A logged-in student clicks through, pays with a Zibal test card, lands back on the course page with the success notice, and has access to the course.
- [ ] The payment appears in **LearnDash LMS > Zibal Payments** as Completed, with track ID and reference number.
- [ ] Cancel at the gateway: lands back with the cancelled notice, no enrollment, record marked Cancelled.
- [ ] A student who already has access sees "already have access" instead of the button.
- [ ] Replaying the callback URL does not create a second enrollment.
- [ ] Then: test mode off + real merchant ID + a small real payment on staging, refunded in the Zibal panel.

## Admin tools

- **LearnDash LMS > Zibal Payments**: every checkout attempt, with status, amount, track ID, reference number. Filter by status; row actions offer Verify now, Mark as completed, and Mark as cancelled.
- **Order screen**: open any order to see customer info (name, email, mobile, profile link), course/group info with live enrollment state, payment details with the raw Zibal verify response, and the order notes history. The **status is editable** and stays in sync with enrollment: completing an order enrolls the student, moving a completed order to failed/cancelled removes the access it granted. Order actions (verify now, enroll, remove access) are in the side box. The financial facts of a gateway payment (buyer, course, amount, track ID) are intentionally locked, because they are the values verification matched.
- **Add Order** (under Zibal Payments): create an order manually, for payments taken outside the gateway such as a bank transfer. A completed manual order enrolls the student immediately.
- **Verify now with Zibal**: on a pending record, re-runs server-side verification (useful if the buyer closed the browser before the callback, or the callback failed).
- **Debug log**: enable it in settings while testing. Log file: `wp-content/uploads/ld-zibal-logs/debug.log` (protected from web access, merchant IDs masked). Turn it off when done.

## Replacing WooCommerce (migration checklist)

Disabling WooCommerce and the Zibal gateway for WooCommerce is safe only after every course sold through WooCommerce has a working Zibal checkout. In order:

1. For each course/group: set Access Mode to **Buy Now**, set the price, and place `[ld_zibal_button]` on the course page (or use `course_id`/`group_id` attributes on any page).
2. Test each course end-to-end in test mode, then once with a small real payment after test mode is off.
3. Record any open WooCommerce orders: WooCommerce order history stays in the database when the plugin is deactivated, but its admin screens go away. Export anything still needed first.
4. Deactivate WooCommerce, Gateway Zibal for WooCommerce, and any WooCommerce-only add-ons (e.g. the WooCommerce SMS add-on). Re-check the course pages and the shop-dependent theme areas afterwards.
5. Note: the LearnDash Dashboard (Wbcom) instructor earnings/commission features read WooCommerce orders; they will stop receiving new sales data. The LearnDash native Orders screen is not populated by this plugin (see Limitations).

## Hooks

- `ld_zibal_product_price` — filter the price charged: `($price, $product_id, $product_type)`.
- `ld_zibal_payer_mobile` — filter the mobile number sent to Zibal (surfaces the payer's saved cards): `($mobile, $user_id)`.
- `ld_zibal_payment_completed` — action after verification + enrollment: `($payment_id, $user_id, $product_id, $product_type, $verify_response)`.

## Limitations (v1.1.0, by design)

- **One-time payments only.** No subscriptions/recurring billing (Zibal has no recurring API for this flow).
- **No LearnDash coupons.** The course/group price setting is charged as-is.
- **Students must be logged in.** No guest checkout or inline registration; use LearnDash registration first.
- **No native LearnDash transaction entries.** Sales are recorded in Zibal Payments (order-style records with editable status, notes, and manual orders), not in LearnDash LMS > Orders. LearnDash documents the `learndash_transaction_create()` function signature but not the meta format its Orders screen reads, so writing guessed transaction records could corrupt the order list. Enrollment uses LearnDash's own access functions, so course access, reports, and progress all work normally.
- **Native gateway registration is experimental** (opt-in setting, off by default). LearnDash exposes the `learndash_payment_gateways` filter but does not publicly document its gateway base class, so the registration is heavily guarded and may simply not appear on some LearnDash versions. The shortcode checkout does not depend on it.

## Files

```
learndash-zibal-gateway.php              Bootstrap
includes/class-ld-zibal-settings.php     Settings page + option handling
includes/class-ld-zibal-api.php          Zibal API client (request / verify)
includes/class-ld-zibal-payments.php     Payment records (private post type) + order notes
includes/class-ld-zibal-orders.php       Order admin UI: edit screen, actions, Add Order
includes/class-ld-zibal-enrollment.php   LearnDash pricing / access / enrollment
includes/class-ld-zibal-checkout.php     Shortcode + checkout initiation
includes/class-ld-zibal-callback.php     Callback + verification + redirects
includes/class-ld-zibal-gateway.php      Experimental native registration (guarded)
includes/class-ld-zibal-native-gateway.php  Experimental gateway subclass
includes/class-ld-zibal-logger.php       Protected debug log
assets/css/frontend.css                  Button + notice styles
uninstall.php                            Removes the option only (records kept)
```

## References

- Zibal API docs: https://help.zibal.ir/IPG/API/ and the OpenAPI document linked from it
- Zibal plugins & sample code: https://help.zibal.ir/samples/
- LearnDash developer docs: https://developers.learndash.com/ (`learndash_payment_gateways` filter, since 4.5.0)

## Version 1.4.2: Closed-mode Zibal checkout (2026-11-22)

For courses sold through Zibal, set LearnDash **Access Mode = Closed** to keep lessons restricted until confirmed enrollment. `paynow` remains supported for compatibility but is not recommended for Zibal-managed courses. The plugin accepts both modes for the automatic and shortcode checkout, and also validates the mode again when a checkout is submitted.

- **Guest:** the Zibal panel displays prices/variations, with both **ورود** and **ثبت‌نام** buttons. The user must sign in before purchase; WordPress registration must be enabled for the built-in signup URL to work. If using DIGITS or another login/registration provider, customize those URLs as needed.
- **Logged-in but not enrolled:** the Zibal panel displays the price/variation chooser and **Buy Now** payment button. No guest login/signup buttons appear in the Zibal panel.
- **Enrolled:** checkout is not shown automatically. LearnDash retains normal course access rules.
- **Closed-mode Modern sidebar:** the script attempts to position the Zibal panel inside the LearnDash enrollment sidebar and hides only recognized, exact-match generic Closed status text. Templates may need theme-specific adjustment; do not disable LearnDash content/access checks.
- Zibal checkout rejects unpublished courses and unsupported access modes on the server, and accepts the documented minimum of **1,000 Rial** (inclusive).

Before enabling on production, test guest, logged-in non-enrolled, and enrolled views with a closed test course, including payment success, cancellation, and access to protected lessons. The WordPress/LearnDash theme may print additional Closed labels outside the standard Modern sidebar; check the rendered page. The local plugin directory is modified; production deployment is a separate step.

## Version 1.5.0 — LD Dashboard, student dashboard, IPPANEL

### Fatal error in manual orders
When WooCommerce is inactive, LD Dashboard  invokes `wc_get_orders()` inside its `learndash_update_course_access` earnings callback. Before Zibal-managed enrollment and unenrollment the compatibility guard removes only `Ld_Dashboard_Public::ld_dashboard_update_author_earning` if `wc_get_orders()` does not exist. Other LearnDash callbacks remain intact. This prevents the demonstrated crash but LD Dashboard WooCommerce-dependent earnings/commissions will **not** be updated for these Zibal orders. Update/configure LD Dashboard separately for non-WooCommerce reporting.

### Student dashboard
Logged-in `customer` and `subscriber` users without staff editing capabilities have the WordPress admin toolbar hidden and attempts to visit `/wp-admin/` redirect to the site homepage. Administrators, editors, instructors with editing privileges and other staff retain access. AJAX, admin-post and uploads remain usable. Existing default/new-user role is not changed.

### IPPANEL enrollment SMS
Open **LearnDash LMS → Zibal Gateway**. Enable **IPPANEL SMS after enrollment**, enter the IPPANEL **API key** (from Developers → Access Keys), an assigned **sender number**, and choose **Approved pattern** or **Ordinary text**. The API key field is blank on subsequent visits; blank preserves the saved key.

**Ordinary text:** customize the message textarea with `{name}`, `{course}`, `{site}`, `{course_url}` placeholders.

**Approved pattern:** enter the pattern code and JSON pattern parameters, e.g. `{"name":"{name}","course":"{course}"}`. These keys **must** exactly match the pattern variables you defined in IPPANEL. Pattern mode generally suits service/transactional notifications.

New successfully confirmed enrollments initiated by Zibal payment, completed manual order or order status change trigger at most one accepted SMS per user/product. Existing enrollments do not generate messages. A missing phone, disabled SMS or API failure does not block course enrollment or payment. A failed API send is logged without message content, API key or phone number.

Phone matching checks common Digits fields (`digits_phone_no`, `digits_phone`, `digits_countrycode`), billing/mobile and login fields; Iranian numbers normalized to E.164 `+98...`. Override via `ld_zibal_sms_recipient` filter. Only accepted provider requests are marked sent; delivery is not independently confirmed.

Reference: https://ippanelcom.github.io/Edge-Document/docs/send/ — `POST https://edge.ippanel.com/v1/api/send`.

**Staging tests:** complete a manual order with WooCommerce disabled, verify instructor-only dashboard access still works, sign in as Customer/Subscriber and attempt `/wp-admin/`, enroll a test account with Digits mobile number, confirm the correct IPPANEL approved pattern parameters and delivery, then repeat enrollment and verify no duplicate message. Do not enable notifications until credentials and pattern are ready.

## Version 1.6.0 — admin notifications and SMS archive

- **Admin enrollment alerts:** In LearnDash LMS → Zibal Gateway, configure IPPANEL Administrator enrollment SMS, enable it and enter one or more Iranian administrator phone numbers (comma/line separated). Each new successful enrollment can alert each listed number once. Pattern and ordinary-text templates are independently configurable.
- **SMS archive:** LearnDash LMS → SMS Reports lists notification attempts (student, admin, manual), date, recipient number, course, order, accepted/failed/skipped submission status, and provider reference (when supplied). Filter by phone, type and status. Reports are restricted to `manage_options` administrators. Accepted by IPPANEL does **not** mean confirmed delivered.
- **Order Notes:** For any recorded SMS attempt with an order ID, a system order note is added showing recipient type, SMS category, submission status, reference, and archive row ID. Actual SMS text/pattern variables are retained in the administrator-only archive.
- **Manual order SMS:** The Add Order form now contains an unchecked **Send order information to student** checkbox. If checked, and if **Enable manual order SMS** is enabled and configured in gateway settings, it uses the separate manual-order SMS template, whether the order is pending or completed. An order completion also triggers the normal enrollment notification (if configured) only for newly enrolled students.
- **Template variables:** `{name}`, `{course}`, `{site}`, `{course_url}`, and `{order_id}`. In pattern mode define matching JSON keys for the approved IPPANEL pattern.
- **Guest course sidebar:** On pages rendering the Modern `ld-enrollment` sales box and Zibal checkout, logged-out guests now see the plugin checkout in an `ld-tab-bar ld-zibal-tab-bar` container instead of default LearnDash sales/status markup. LearnDash content protection is not changed. This is a client-side, theme-dependent visual change and should be tested on actual course pages.
- **Security and privacy:** API keys remain outside archives. Notifications are disabled by default until the administrator enables them, with no messages submitted during plugin installation. Report records contain phone numbers and message text; restrict admin access and implement a data retention/deletion policy appropriate for your site.

The original v1.5.0 local files are preserved in the timestamped `learndash-zibal-gateway-backup-before-v1.6-...` folder. Test on staging with approved IPPANEL templates and a test recipient; verify the guest course sidebar, manual-order checkbox, admin notifications, archive, and order notes before updating the live plugin.

## Version 1.6.1 — Guest LearnDash sidebar styling fix

The prior guest sidebar replacement depended on frontend styles being queued from the shortcode/content callback. WordPress may print its `wp_head` styles before that callback runs, leaving guest Login/Signup links unstyled. Now frontend styles and JS are enqueued early from `wp_enqueue_scripts` on LearnDash course/group pages when Zibal is enabled. The version bump cache-busts the assets.

On guest course pages containing a Zibal checkout, frontend JS moves the actual checkout (prices and variations, login and signup) into `ld-enrollment` inside a `ld-tab-bar ld-zibal-tab-bar` wrapper and tags the container `ld-zibal-enrollment-replaced`. Scoped CSS hides every other *direct child of that sidebar* while preserving LearnDash lesson and content access. The replacement class is added only after a checkout exists, preventing an empty sidebar if the payment plugin is disabled or misconfigured. A short MutationObserver handles late-rendered LearnDash sidebars.

The guest links are displayed as two equally sized, styled buttons with spacing, right-to-left direction and responsive stacking on narrow screens. No changes to logged-in checkout, verification, order records, or SMS delivery. Test with a cleared WordPress/CDN cache on a guest course page, and verify signed-in / enrolled course access remains intact.

## Version 1.6.2 — Fix live 404 for guest checkout assets

**Confirmed on nadermodir.com (2026-11-22):** the course HTML included Zibal checkout v1.6.1 but the publicly requested `/wp-content/plugins/learndash-zibal-gateway/assets/css/frontend.css` and `/assets/js/frontend.js` both returned HTTP 404. The plugin's README was accessible. Thus the page had unstyled buttons and the old LearnDash enrollment sidebar was never replaced.

Version 1.6.2 embeds the trusted, bundled CSS/JavaScript directly from `includes/class-ld-zibal-checkout.php`, printed in the HTML `wp_head` and `wp_footer` respectively when Zibal is enabled and configured. It does not rely on any public static asset URL to position and style the checkout. Asset source files remain in the project for maintenance. On guest course pages, JavaScript moves the Zibal checkout (variations + Login + Signup) into `.ld-enrollment` and CSS hides the other sales-sidebar children after successful placement. LearnDash lesson access is unchanged.

**Deployment:** Upload the complete `learndash-zibal-gateway-v1.6.2.zip` on the live WordPress site's Plugins screen, replacing the installed plugin. Clear server/page/CDN cache and view `/courses/test/` while logged out. In the HTML source confirm both `id="ld-zibal-frontend-inline-css"` and `id="ld-zibal-frontend-inline-js"` exist. This is a local source/package change only until the new version is installed on the website. Existing IPPANEL and order settings are retained.

## Version 1.6.3 — human-readable SMS and WordPress order numbers

- Decode HTML entities such as `&#8211;` into their actual Unicode characters before sending IPPANEL plain-text or pattern messages, so `آموزش پیانو &#8211; ترم 1` becomes `آموزش پیانو – ترم 1`.
- The `{order_id}` SMS placeholder is the **WordPress payment post ID** (e.g. `42`) for all new notifications, including existing orders. This also applies to admin and manual-order notifications.
- New manually created orders store the numeric WordPress post ID as their order ID and post title. Order detail screens and WordPress order lists display post IDs for both existing and new orders.
- **Critical:** Existing Zibal gateway records retain their original `_ld_zibal_order_id` internally because it is compared with Zibal's verify response; changing it could invalidate verification. Only the human-facing order number changes for those records. Old manual order records retain their stored historical identifiers but display numeric IDs.
- Fix the **Enroll student** action on existing order screens so the correct payment post ID is passed into enrollment/SMS reporting.
- Tested SMS body/pattern interpolation with an HTML-encoded Persian course title and numeric post ID; this test mocks IPPANEL and sends no real messages.

## Version 1.6.4 — Searchable customer selector on Add Order

The **LearnDash LMS → Add Order** customer field now uses an AJAX-backed search input instead of preloading only the first 200 WordPress users. Type at least 2 characters to search by display name, username, or email. For numeric searches of at least 4 digits, common Digits/billing phone metadata fields are also searched. Choose a result to bind the actual WordPress user ID; typing text without selecting a result cannot submit the form. Results are limited to 20 per request, and the endpoint requires the same `edit_posts` capability as creating a manual order plus a WordPress AJAX nonce. Search requests are debounced, previous requests are cancelled, and keyboard navigation (up/down/Enter/Escape) is supported. The widget JavaScript is output inline on the Add Order admin screen to avoid the site's previously observed static-asset 404 problem. No changes to enrollment, Zibal verification, or IPPANEL messages.

## Version 1.7.3 — Jalali dates throughout the plugin

- Added an internal Gregorian-to-Jalali date formatter with Persian numerals; no extra library/plugin dependency.
- Order list dates, order detail dates, customer registration date, order notes, paid-at value (when parseable), and SMS report timestamps now display Jalali dates.
- Date/time display uses the WordPress site's configured timezone.

## Version 1.7.2 — Purchase option SMS variable

- Reverted the incorrect `{payment_method}` SMS placeholder change from v1.7.1.
- Added `{option}` placeholder for the course purchase option: `با پشتیبانی آنلاین` or `بدون پشتیبانی`.
- Supported in student enrollment, admin enrollment, and manual-order SMS, both approved-pattern parameters and ordinary-text messages.
- For multi-course manual orders, displays the distinct selected options, if any.

## Version 1.7.0 — Multiple courses and automatic pricing on Add Order

In **LearnDash LMS → Add Order**, one manual order may now contain 1–30 distinct published LearnDash courses/groups. Click **+ افزودن دوره** to add a row, choose the course/group and its available support/pricing option, or remove a row. Each option and price comes from the corresponding course's saved Zibal variations, falling back to the course's LearnDash base price where applicable. The displayed total is calculated automatically in the gateway's configured currency; the **server recomputes** all price amounts at submission, ignoring any client-side price changes. Duplicate courses, invalid pricing selections, unsupported access modes, missing prices, and unpublished courses are rejected.

The order is stored as one regular WordPress `ld_zibal_payment` post with the summed Rial amount; item data is stored in `_ld_zibal_items` (post ID/type, option, Rial price, enrollment ownership). The order details screen lists every item and its price. A Completed manual order enrolls the student in **all** selected courses; changing it to Failed/Cancelled removes only course access that this order itself granted. Previously existing student enrollment is preserved. Existing single-course Zibal online checkout, callbacks and gateway verification remain unchanged.

The optional manual-order SMS can use `{course}` to list all purchased course names; automatic enrollment SMS/administrator alerts still fire as each new course enrollment succeeds. Previous single-course manual orders retain legacy behavior, and no data migration is required.

**Staging verification:** Create a pending order with two differently priced courses, check the total and Order Details list, complete it, check both enrollments and SMS notes, then cancel and verify only newly granted access is removed. Verify that a single-course order and the normal online Zibal checkout still work. This release is only modified locally; deploy separately after staging tests.

[executed on device: HQ-5WST-0254 (3ec25c5b-e342-40ed-8edf-40408b651f49)]