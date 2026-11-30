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
