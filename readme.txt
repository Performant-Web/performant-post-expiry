=== Performant Post Expiry ===
Tags: post expiration, unpublish, expire, schedule, woocommerce
Requires at least: 6.8
Tested up to: 7.2
Requires PHP: 8.0
Stable tag: 0.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Set a date on a post, page or product and it goes back to draft or private on that date. Never deletes, and undo is one click.

== Description ==

Performant Post Expiry is in development and not yet released.

Tools → Post Expiry has a Waiting tab: what is set to expire, what is overdue, Run overdue now and Cancel.

== Frequently Asked Questions ==

= Hooks =

Filter `perfexpiry_post_types` changes the post types offered (the default is posts, pages and products); the result is always limited to public types, never attachments.

= Something isn't working. What do I send? =

Open Tools → Post Expiry, then Copy diagnostics at the foot of the Waiting tab, and paste it into your support message. It holds versions, scheduled-task state and recent history, with no titles. Nothing is sent from your site.

= Privacy =

The plugin stores the user ID of the person who sets an expiry date, with the post and in a history of the last 200 expiries. Tools → Export Personal Data and Erase Personal Data include it: erasing removes the user ID and keeps the expiry dates. It sends nothing off the site.

== Changelog ==

= 0.1.0 =
* Privacy: personal-data exporter and eraser for the stored setter user ID, and suggested privacy-policy text.
* Copy diagnostics on the Waiting tab and in Site Health → Info.
* In development.
* Declares compatibility with WooCommerce's custom order tables (HPOS) and cart/checkout blocks.
