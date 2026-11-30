=== Zibal Payment Gateway for LearnDash ===
Contributors: metishefa
Tags: learndash, zibal, payment gateway, courses, iran
Requires at least: 6.0
Tested up to: 7.1
Requires PHP: 7.4
Requires Plugins: sfwd-lms
Stable tag: 1.7.3
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Accept online payments for LearnDash courses and groups through the Zibal payment gateway, with server-side verification and automatic enrollment.

== Description ==

This plugin adds Zibal online payments to LearnDash LMS:

* A payment button shortcode for course and group pages.
* Redirect checkout to Zibal's hosted payment page.
* Server-side verification (`/v1/verify`) before any enrollment.
* Amount and order-ID integrity checks against the stored payment record.
* Automatic enrollment after a verified payment.
* A payment list in the admin (LearnDash LMS > Zibal Payments) with track IDs, reference numbers and statuses.
* Test mode using Zibal's documented test merchant, so the whole flow can be tried without real money.

Amounts are sent to Zibal in Rial. If your LearnDash prices are in Toman (the default), they are multiplied by 10 automatically.

The student must be logged in to pay. Pair this plugin with LearnDash registration so students have an account before checkout.

== Installation ==

1. Upload the `learndash-zibal-gateway` folder to `/wp-content/plugins/` or install the zip from Plugins > Add New > Upload Plugin.
2. Activate the plugin. LearnDash LMS must be installed and active.
3. Go to LearnDash LMS > Zibal Gateway, enable the gateway, and (for live payments) turn off test mode and enter your Zibal merchant ID.
4. Set the course price in the course settings (Buy Now access mode).
5. Put `[ld_zibal_button]` on the course page, or on a checkout page with `[ld_zibal_button course_id="123"]`.

Test the full flow in test mode before going live, ideally on a staging copy of the site.

== Frequently Asked Questions ==

= Does it support subscriptions / recurring payments? =

No. Version 1.0.0 supports one-time (Buy Now) payments only. Zibal has no recurring-billing API for this flow.

= Does it support LearnDash coupons? =

No. The price charged is the course/group price setting. Coupon support is planned for a later version.

= Does it appear in LearnDash LMS > Settings > Payments? =

Not by default. LearnDash does not publicly document its gateway base class, so native registration is an experimental, opt-in setting ("Native gateway (experimental)"). The shortcode checkout works with or without it.

= What happens if a student pays but the callback fails? =

The payment record stays Pending in LearnDash LMS > Zibal Payments, and the admin can run "Verify now with Zibal" from the payment record. Verification checks the amount and order ID before enrolling.

= Where are the payment records? =

LearnDash LMS > Zibal Payments. Records are kept when the plugin is deleted; delete them manually if you really want them gone.

== Changelog ==

= 1.4.1 =
* Fix: the 1.4.0 price-box placement only works on LearnDash's classic (LD30 infobar) course pages. This site uses LearnDash's Modern course pages, whose sidebar price box (.ld-enrollment__pricing) has no hook to inject into, so the checkout stayed below the content. The automatic checkout is now moved into that price box by a small frontend script when the page loads; on pages without the price box it stays below the content. The LD30 infobar hook is kept for classic pages. Guests in the price box see the variation choice plus a short "log in to buy" note — LearnDash's own login button follows, with no duplicate.
* Fix: corrected the 1.4.0 docblock — the infobar hook fires at the end of the not-enrolled infobox, not right after the price.

= 1.4.0 =
* Feature: the payment button now lives in LearnDash's course price box (the infobar), right after the course price and before the login/action button, instead of below the course content. It uses LearnDash's own infobar hooks (learndash-course-infobar-noaccess-price-after and the group equivalent). Pages without a price box, and pages whose content already has the shortcode, still get the button below the content — never twice.
* Change: the whole frontend is Persian now — prices show تومان / ریال, and every message the buyer sees (free course, already enrolled, login prompt, payment result notices) is in Persian. The admin screens stay in English.

= 1.3.1 =
* Change: the variation prices now live in a "Course Variations" box in the main course settings column, laid out as a variations table like a WooCommerce variable product, instead of a small box in the sidebar. No pricing or checkout logic changed.

= 1.3.0 =
* Feature: variable purchase options per course/group. The "Zibal Payment Options" box on the course edit screen sets two prices — with online support (با پشتیبانی آنلاین) and without support (بدون پشتیبانی). The buyer picks an option on the course page (radio choice with prices, also shown to guests before login), the price is re-resolved server-side from the stored values, and the chosen option is recorded on the order (order screen, orders list "Option" column, order notes, and the Zibal description). Leave both prices empty to keep the single LearnDash price; an option left empty falls back to it. The automatic button also appears when only the option prices are set. Manual Add Order can record an option too.

= 1.2.0 =
* Feature: the payment button now appears automatically at the bottom of Buy Now course and group pages, so setting a price is enough — no shortcode needed. Pages that already contain the shortcode never get a second button, enrolled students see nothing extra, and the automatic button can be turned off in settings ("Show button on course pages").
* Fix: the payment result notice now also works on group pages (the groups post type slug is "groups").

= 1.1.1 =
* Fix: the "Add Order" page registered under the wrong menu parent, so its menu item never appeared. It now sits under LearnDash LMS, next to Zibal Payments.

= 1.1.0 =
* Feature: order management for Zibal Payments, like WooCommerce orders. Each order screen shows customer info (name, email, mobile, profile link), course/group info with live enrollment state, payment details with the raw Zibal verify response, and an order notes history. The status is editable and stays in sync with enrollment: completing an order enrolls the student, moving a completed order to failed/cancelled removes access. Row actions (verify now, mark completed/cancelled), a status filter, and a manual Add Order screen for payments taken outside the gateway (e.g. bank transfer) are included.
* Fix: group detection now accepts the LearnDash groups post type "groups" in addition to "sfwd-groups", so group checkouts and manual group orders resolve correctly.

= 1.0.1 =
* Fix: the payment button was hidden from administrators because LearnDash grants admins access to all courses. Enrollment is now checked against real enrollment records, so the button shows correctly and post-payment enrollment is verified for real.

= 1.0.0 =
* Initial release: shortcode checkout, Zibal request/verify flow, automatic enrollment, payment records, test mode.

[executed on device: HQ-5WST-0254 (3ec25c5b-e342-40ed-8edf-40408b651f49)]