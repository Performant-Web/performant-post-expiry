=== Performant Post Expiry ===
Contributors: performantweb
Tags: post expiration, unpublish, expire, schedule, woocommerce
Requires at least: 6.8
Tested up to: 7.2
Requires PHP: 8.0
Stable tag: 0.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Set a date on a post, page or product and it goes back to draft or private on that date. Never deletes, and undo is one click.

== Description ==

Performant Post Expiry takes a post, page or product offline on a date you choose. On that date it changes the status to draft or private and nothing else. It never deletes or trashes anything, and it never changes the content, slug, dates, prices or stock.

You set an expiry in the editor, in the Publish box (classic editor) or the document settings (block editor). On the posts list you can also set the date, time and action from Quick Edit, and set or clear the date on many items at once from Bulk Edit. Special pages are set in the editor. Each item then shows in Tools → Post Expiry:

* Waiting: what is set to expire, what is overdue, with Run overdue now and Cancel.
* History: every expiry the plugin ran, with Undo to put back the status it had before, as long as nobody changed the status since.

You can also get one email when items expire or are refused: tick "Email me when an item expires or is refused" under Tools → Post Expiry and choose the address. It is off until you turn it on, and it sends one email per batch of up to 20 items, never one per item.

The plugin works without WooCommerce. Products are offered only when WooCommerce is active. When WooCommerce is active, its shop, cart, checkout and my-account pages are protected: you must confirm before setting an expiry on them.

Expiries run when WordPress's scheduled tasks run, which needs a visit to the site. The plugin also checks for overdue items on every visit, so a late cron does not leave an expired item live for long. See the FAQ for exact times.

== Frequently Asked Questions ==

= Why did an item expire late? =

WordPress runs its scheduled tasks when someone visits the site. On a quiet site an expiry can be late. The Waiting tab says so:

"Items expire at their time when WordPress's scheduled tasks run, which needs a visit to the site. On a quiet site that can be late; we also check on every visit. For exact times, set up a real cron job."

If WordPress's scheduled tasks are turned off with `DISABLE_WP_CRON`, the Waiting tab says:

"WordPress's scheduled tasks are turned off on this site. Items expire on the next visit after their time, or set up a real cron job"

With `DISABLE_WP_CRON` set, items expire on the first visit after their time. For exact times, set up a real cron job. The WordPress developer documentation on cron, with the steps, is at https://developer.wordpress.org/plugins/cron/

= My page cache still shows the expired page. =

Status changes go through WordPress's own post functions, so cache plugins that listen to WordPress's post hooks clear their cache for the expired item, as they do when you edit it by hand. The plugin does not clear page caches or CDNs itself. If your cache does not clear, ask your cache plugin or host to purge the page. Developers can hook the `perfexpiry_expired` action to purge the cache themselves.

= What do the messages mean? =

These are the messages you may see when you set or change an expiry, word for word:

* "Choose a time in the future." The expiry time is in the past. Pick a later date and time.
* "The expiry must be after the publish date." The item is scheduled to publish after the expiry you chose. Move the expiry to after the publish date.
* "This is your front page. Visitors to your home page will see your latest posts or an error after this date." Setting an expiry on the front page asks you to confirm it first. Tick "Yes, take my front page off on this date" to set it.
* "This is now your front page; confirm in the editor" The item is the front page, so the expiry is not saved until you confirm it in the editor.
* "The status changed since (now Published)." You tried to undo an expiry, but someone changed the status after it ran. Nothing was changed. The label in brackets is the status the item has now.

= Can I set expiry dates on many posts at once? =

Yes. On the posts list, select the items, choose Bulk actions → Edit → Apply, then set "Post Expiry" to "Set a date" or "Clear the date", enter the date and time, and choose Draft or Private under "Then". Update to apply it to all the selected items.

Items that cannot take the change are left alone, and the list says why, for example:

"Skipped 1: 1 is the front page (set it in the editor)."

Set those items in the editor.

= Why can't I set a date on my front page from Quick Edit? =

The front page, the posts page and WooCommerce's shop, cart, checkout and my-account pages need a confirmation before an expiry is set on them. Quick Edit turns its fields off for these pages and shows this message in the row:

"This page needs a confirmation. Set its date in the editor."

Open the item in the editor to set its date there.

= After I pressed Update on an expired post, it came back. What now? =

In the classic editor, the form saves the status it was loaded with, so pressing Update on an expired post publishes it again. The plugin shows this notice in the editor the next time you open that post:

"This post expired on <date> and was published again when it was updated. To take it off again, set a new date."

Set a new date to take it off again. The plugin does not revert the save or block it. In the block editor, Update sends only what changed, so the post keeps its expired status.

= Can I stop the plugin from expiring certain post types or items? =

Yes. The filter `perfexpiry_post_types` changes the post types offered. Its result is always limited to public types, never attachments.

Developers can also use the `perfexpiry_can_expire` filter, which receives `$allow` (true or false) and `$post`. Return false to refuse one expiry. The refusal is recorded in History as "Blocked by a site filter (perfexpiry_can_expire)".

= Can it email me when something expires? =

Yes, if you turn it on. Tick "Email me when an item expires or is refused" under Tools → Post Expiry, in the Email box. It is off by default. The address you choose goes in "Send it to"; if you leave it empty, the email goes to the site's admin email.

The plugin sends one email per batch of up to 20 items, listing what expired and what was refused, with a link to History. It never sends one email per item.

If you enter an address that is not valid, the field shows "Enter a valid email address."

If a send fails, History shows the row as "Mail failed". The plugin does not retry it. The email uses WordPress's own mail function, so an SMTP plugin your site already uses delivers it.

= Hooks =

For developers:

* `perfexpiry_post_types` filters the post types offered for expiry.
* `perfexpiry_can_expire( $allow, $post )` returns true or false to allow or refuse one expiry.
* `perfexpiry_expired( $post_id, $from, $to )` runs after an item is expired. `$from` is the status before and `$to` is the status now.

= Something isn't working. What do I send? =

Open Tools → Post Expiry, then Copy diagnostics at the foot of the Waiting tab, and paste it into your support message. It holds versions, scheduled-task state and recent history, with no titles. Nothing is sent from your site.

= Privacy =

The plugin stores the user ID of the person who sets an expiry date, with the post and in a history of the last 200 expiries. Tools → Export Personal Data and Erase Personal Data include it: erasing removes the user ID and keeps the expiry dates.

If you turn on the expiry email, the address you set is stored on your site. Tools → Export Personal Data and Erase Personal Data include it; erasing removes it and turns the email off.

It sends nothing to its makers.

== External services ==

This plugin makes no outside requests.

If you turn on the expiry email, your site sends it with WordPress's own mail function to the address you set. Nothing is sent to us or to any other service.

== Changelog ==

= 0.1.0 =
* Privacy: personal-data exporter and eraser for the stored setter user ID and the expiry email address (erasing the address turns the email off), and suggested privacy-policy text.
* Copy diagnostics on the Waiting tab and in Site Health → Info.
* Fix: an invalid address in the expiry email's "Send it to" field now shows its error beside that field, as the FAQ says.
* In development.
* Declares compatibility with WooCommerce's custom order tables (HPOS) and cart/checkout blocks.
