# SPEC: Performant Post Expiry

<!-- This file moves to a public repo. Facts about other plugins only: nothing about the companies behind them, and nothing about our plans. -->

| Field | Value |
| --- | --- |
| Slug | `performant-post-expiry` (free on WordPress.org: yes, the plugin URL redirected to search, checked 2026-12-25; recheck before submission) |
| Status | draft |
| Category | site-health-performance |
| Last updated | 2026-12-30 |
| Minimum versions | WordPress 6.8, PHP 8.0 (factory `research/PRODUCTION_PROFILE.md`). No store plugin is needed: a store's products are supported when one is active (its floor is in that file) |
| Research | factory `research/performant-post-expiry.md` (figures of 2026-12-25) |
| Taste and defaults | factory [`design-guidance.md`](https://github.com/Performant-Web/factory/blob/main/design-guidance.md) |
| Prefix | `perfexpiry_` (options, hooks, cron event, post meta `_perfexpiry_*`); REST `performant-post-expiry/v1`; namespace `Performant\PostExpiry`; script handle `perfexpiry-editor` |

## 1. One-liner

Set a date on a post, page or product and it goes back to draft or private on that date. Never deletes, and undo is one click.

## 2. The problem and who has it

A site has things that must come off on a date: a closed promotion, an expired notice, a discontinued product, an event page. WordPress schedules publishing but not unpublishing, so someone has to remember, and the tools that do it are reported to fail silently, so the page stays up after the date.

| User | Job they hire it for | How they'll judge it |
| --- | --- | --- |
| Editor or author of a post or page | Take it off the site on a date without remembering | It is draft or private on the date, every time, and a list shows what is waiting |
| Shop owner or manager | Take a product off the shop on a date without touching stock or orders | The product is hidden on the date; orders, stock and prices are unchanged |
| Site owner who sees something went off by mistake | Put it back | One press restores the previous status, or says why it can't |

## 3. Evidence: the pains we fix

| # | Pain (their words) | Source links | Our answer |
| --- | --- | --- | --- |
| P1 | It silently does not run: "Stopped working", "Hasn't worked properly in ages", "I've lost 3 clients because of this", "Simply does not work. Too bad." (1–2★ review titles of the leading plugin; a mix of years) | https://wordpress.org/support/plugin/post-expirator/reviews/ (read 2026-12-25 via the research file) | A cheap check on every request runs overdue items even when WP-Cron is late; the screen shows what is overdue and why (F3, F4) |
| P2 | "Doesn't work with pages and plugins" | same | Posts, pages and products by default; any public post type can be ticked (F1, F7) |
| P3 | "Doesn't work with newer versions of WP/PHP" | same | Tested on the floors and newest versions in CI; nightly run on the newest WordPress (§12) |
| P4 | WordPress schedules publishing but has no unpublish date | Research file; checked against WordPress 7.2 core source (§15, 1) | A date field and an action, draft or private (F1) |
| P5 | A product moved to draft returns a 404 and drops out of search | Research file | Private offered as the gentle option for products, with the difference stated next to the choice (F1) |
| P6 | A page linked from the home page expires and leaves a hole; the home page itself expires | Research file | The front page, posts page and shop pages need an explicit confirmation, kept with the date (F2) |
| P7 | A mistake is slow to put right | Research file | The previous status is kept; Undo restores it (F6) |

## 4. Competitors and our angle

Public facts from WordPress.org (API and plugin pages, read 2026-12-25 for the research file).

| Plugin | Active installs | Last updated | Rating | Does well | Falls short |
| --- | --- | --- | --- | --- | --- |
| [PublishPress Future](https://wordpress.org/plugins/post-expirator/) | 100,000+ | 2026-12-10 | 90/100 (173 ratings) | A date in the post sidebar to expire or unpublish; workflows with sample flows and email notices | 15 of 173 ratings are 1–2★, mostly "does not run" (P1–P3); its page lists conditions, scheduled runs, post queries, custom fields and extra workflow steps as paid |
| [WP Scheduled Posts](https://wordpress.org/plugins/wp-scheduled-posts/) | 10,000+ | 2026-12-22 | 92/100 (203 ratings) | A wider scheduling suite | Not the same job; whether its free version unpublishes was not read |
| [Auto Post Expiry Manager](https://wordpress.org/plugins/auto-post-expiry-manager/) | 100+ | 2026-12-21 | no ratings | Post expiry | Small; features not read |

**Our angle in one sentence:** the one job, done reliably: a date, draft or private, a list of what is waiting, a guard on the pages that hold the site up, and an undo, with no workflow builder to learn.

**Parity with the closest competitor's free version** (PublishPress Future, page summary read 2026-12-25 for the research file; its plugin was not installed, §15, 2):

| Their free version | Ours (v0.1 / later / not doing) | Where |
| --- | --- | --- |
| Expiry date in the post editor sidebar | v0.1 (block editor panel and classic meta box) | F1 |
| Unpublish (to draft) on the date | v0.1 | F1, F3 |
| Expire to private | v0.1 | F1, F3 |
| Other expiry actions on its page (for example trash or delete) | not doing: this plugin never deletes or trashes (§6, 1) | §7 |
| Works on chosen post types | v0.1 (posts, pages, products by default; any public type) | F7 |
| Visual workflows and sample workflows | not doing (design-guidance 5: one job) | §7 |
| Email notices on expiry | v0.3: free, opt-in and off by default, one email per batch run (F12) | §7, F12 |
| Quick edit and bulk edit of the date | later; its free version has them (readme read 2026-12-26, §15, 2) | §7 |
| Quick edit of the date (**v0.2**) | v0.2 | F10 |
| Bulk edit of the date (**v0.2**) | v0.2 | F11 |

## 5. Search keywords

| Field | Value |
| --- | --- |
| Head keyword phrase (in the name) | post expiry |
| Tags (up to 5) | post expiration, unpublish, expire, schedule, woocommerce |
| Other phrases for the readme | unpublish on a date; expire posts; schedule unpublish; expire products; post expirator |

How these were chosen: the words the research file found people type ("post expiration", "unpublish") and the leading plugin's slug. Search volumes were not measured (§15, 6).

## 6. Must never

1. Delete or trash anything, or change any field of an item other than its status (and our own `_perfexpiry_*` meta). Stock, orders, prices, content, slug and dates are untouched.
2. Change the front page, the posts page, or WooCommerce's shop, cart, checkout or my-account page without a confirmation the owner gave when setting the date, stored with it.
3. Change an item's status without first storing its previous status.
4. Expire one item twice, however often cron and requests run, and however many run at once.
5. Expire more than 20 items in one request.
6. Add a query or any of our front-end code to a request when nothing is due (the due check reads one autoloaded option).
7. Undo over a status someone changed after the expiry.
8. Act on an item that is not published at the due time.
9. Send data anywhere or make an outside request.

## 7. Scope

| Capability | In v0.1 |
| --- | --- |
| Expiry date and time on posts, pages and WooCommerce products, in site time | yes |
| Action per item: draft or private (default draft; private for products) | yes |
| Confirmation for the front page, posts page and WooCommerce shop pages | yes |
| Block editor panel and classic editor meta box | yes |
| Waiting list (item, type, action, date, overdue flag, cancel) | yes |
| History of the last 200 expiries with Undo | yes |
| Overdue items run on the next request, at most 20 per request, plus a single WP-Cron event | yes |
| "Run overdue now" on the list screen | yes |
| A note on the screen about WP-Cron needing visits, with the real-cron setup steps | yes |
| Post types to offer the field on (any public type) | yes |
| Times stored in UTC, shown in the site zone | yes |

**In v0.2** (written from the **later** rows of §4; v0.2 issues do not wait for a v0.1 release):

| Capability | In v0.2 |
| --- | --- |
| **v0.2** Quick edit of the expiry date, time and action on the post list | yes |
| **v0.2** Bulk edit: set one date and action on the ticked items, or clear their dates | yes |

**In v0.3** (free and opt-in; written from the Email row of §4, decided 2026-12-30, issue #126):

| Capability | In v0.3 |
| --- | --- |
| **v0.3** Email notices on expiry: free, opt-in and off by default; one email per batch run, to one address, listing what expired and what was refused (F12) | yes |

**Not doing (v1), and why:** deleting or trashing (§6, 1); changing categories, tags or stickiness; redirects on expiry (a Redirects plugin does that); emails to the author; repeating or re-publishing on a date; a column on post lists; workflows; a dashboard widget or any notice outside our screens (design-guidance 6).

## 8. User flows and acceptance criteria

1. **F1. Set a date.** Edit a post, page or product → Expiry panel → tick "Unpublish on a date" → date and time → Draft or Private → save.
   - [ ] Given a published post, when the editor sets 3 Jan 2027 09:00 site time and Draft and saves, then `_perfexpiry_at` holds the matching UTC timestamp, `_perfexpiry_action` is `draft`, and the panel shows "Goes to draft on 3 Jan 2027, 09:00 (UTC+1)".
   - [ ] Given a time in the past, when saving, then the date is refused with "Choose a time in the future." and no expiry is stored; the post itself saves.
   - [ ] Given a scheduled (future) post, when the expiry is not after its publish date, then it is refused: "The expiry must be after the publish date."
   - [ ] Given a product, then the action defaults to Private and the choice shows "Draft: the product page returns 'not found' and search engines drop it. Private: hidden from the shop, kept for logged-in staff."
   - [ ] Given a post type not ticked in F7, then no panel or meta box is shown and the REST field refuses writes.
   - [ ] Given a user without `edit_post` for the item, then the meta cannot be written through REST or the form.
   - [ ] Given a time that does not exist in the site zone (clocks go forward), then it is refused with the nearest valid time named; a time that occurs twice (clocks go back) uses the first and shows the UTC offset.
   - [ ] Given the site zone is a UTC offset ("UTC+5:30") rather than a city, then times convert with that offset.
   - [ ] Given the box is unticked and saved, then both meta keys are removed and the item leaves the waiting list.

2. **F2. The pages that hold the site up.**
   - [ ] Given the page set as the front page, when an expiry is set, then the panel shows "This is your front page. Visitors to your home page will see your latest posts or an error after this date." and a required tick box "Yes, take my front page off on this date"; without the tick the expiry is refused.
   - [ ] The same for the posts page and, with WooCommerce active, the shop, cart, checkout and my-account pages, each with its own wording.
   - [ ] Given the tick, then `_perfexpiry_confirmed` stores the role confirmed (`front`, `posts`, `shop`, …).
   - [ ] Given an item that became the front page (or another such page) after its expiry was set, without a matching confirmation, when it is due, then it is not changed, its history row is `refused` with "This is now your front page; confirm in the editor", and it stays on the waiting list marked "Needs confirmation".

3. **F3. Expire.** At the date, the item moves to its action's status.
   - [ ] Given a published post due now, when the runner runs, then its status becomes `draft` via `wp_update_post`, `_perfexpiry_prev_status` is `publish`, `_perfexpiry_at` is removed, and a history row records id, title, from, to, due time, run time and how it ran (cron, request or button).
   - [ ] Given action Private, then the status becomes `private`.
   - [ ] Given a product, then stock, prices, orders and every field other than status are unchanged.
   - [ ] Given an item no longer published at the due time (draft, pending, trashed), then nothing is changed, the expiry is removed, and the history row is `skipped` with "Not published at the due time".
   - [ ] Given an item open in the editor by a user (an edit lock younger than WordPress's lock window), then it is left for the next run and the list shows "Waiting: being edited by <display name>"; the history gets no row until it runs.
   - [ ] Given two runners at the same moment (cron and a request), then one takes the lock and the other does nothing.
   - [ ] Given 45 items overdue, when one request runs, then exactly 20 expire, `perfexpiry_next_due` stays in the past, and the next request (or the cron event) takes the next 20.
   - [ ] Given an item is expired, then the action `perfexpiry_expired( $post_id, $from, $to )` fires after WordPress's own status hooks.

4. **F4. Late cron.**
   - [ ] Given WP-Cron did not run (no visits, or `DISABLE_WP_CRON` without a real cron), when the first front or admin request arrives after the due time, then the request reads the autoloaded `perfexpiry_next_due`, sees it is past, and expires up to 20 items after the response is sent (`fastcgi_finish_request` when available, else at `shutdown`).
   - [ ] Given nothing is due, then the request runs no query of ours and loads none of our code beyond the check (§10).
   - [ ] Given an item ran late, then its history row shows the due time and the actual time.
   - [ ] Given `DISABLE_WP_CRON` is set, then the list screen says "WordPress's scheduled tasks are turned off on this site. Items expire on the next visit after their time, or set up a real cron job" with a Learn more link.

5. **F5. Waiting list and cancel.** Tools → Post Expiry → Waiting.
   - [ ] Given items with expiries, then the list shows title (linked to edit), type, action, date in site time, and Cancel; sorted by date, 50 per page.
   - [ ] Given an item past its time, then it is marked "Overdue: runs on the next visit" and "Run overdue now" is shown.
   - [ ] Given "Run overdue now", then up to 20 overdue items expire and the screen reports the count and what is left.
   - [ ] Given Cancel, then the expiry meta is removed and the item stays as it is.
   - [ ] Given no items, then the screen says "Nothing is waiting. Set a date from the editor of a post, page or product."
   - [ ] Given a user without `edit_others_posts`, then the screen is not offered; a REST call without it, or without a nonce, gets 403. A per-item action also checks `edit_post`.

6. **F6. History and undo.** Tools → Post Expiry → History.
   - [ ] Given an expired item whose status is still the one we set, when the owner presses Undo and confirms, then the status returns to `_perfexpiry_prev_status` via `wp_update_post`, the row becomes `undone`, and the item is not re-expired (its date stays removed).
   - [ ] Given the status was changed since, then Undo is refused: "The status changed since (now Published)." and nothing is written.
   - [ ] Given a deleted item, then its row shows the saved title and Undo is not offered.
   - [ ] Given 200 rows, when another is added, then the oldest is dropped.
   - [ ] Given a skipped, refused or undone row, then Undo is not offered.

7. **F7. Post types.** A section on the Waiting tab: "Offer the expiry on".
   - [ ] Given a fresh install, then Posts, Pages and (with WooCommerce) Products are ticked.
   - [ ] Given any public post type, then it can be ticked; attachments are never offered.
   - [ ] Given a type is unticked, then items of that type that already have an expiry stay on the waiting list and still run (unticking hides the field; it does not cancel); the section says so.

8. **F8. Time zone change.**
   - [ ] Given the site's zone changes after a date was set, then the stored UTC time is unchanged and the list and editor show it in the new zone.

9. **F9. Deactivate and uninstall.**
   - [ ] Given deactivation, then the cron event is removed and all meta and options are kept; nothing runs while inactive.
   - [ ] Given reactivation with overdue items, then they are marked overdue on the list and run on the next request, as for a late cron.
   - [ ] Given uninstall with "Keep expiry dates and history when the plugin is deleted" unticked, then all `_perfexpiry_*` meta, options and the event are removed; ticked, they stay. Statuses already changed stay changed.

10. **F10. Quick edit the date (v0.2).** Posts list → Quick Edit on a row → "Unpublish on a date", date and time, Draft or Private → Update.
   - [ ] Given a published post in a ticked type, when the editor opens Quick Edit, then the row shows the stored date in site time (or an unticked box when none), with the same wording as F1 for Draft and Private (product default Private).
   - [ ] Given a date, an action and Update, then the meta is stored exactly as in F1 (same Validator, same `NextDue` update), and the row's other fields are saved by WordPress as it always does.
   - [ ] Given a time in the past, or a time that does not exist in the site zone, then the expiry is refused with the F1 message, nothing is stored, and the rest of the quick edit saves.
   - [ ] Given the item is the front page, posts page or a WooCommerce shop page, then Quick Edit does not set a date; the field says "This page needs a confirmation. Set its date in the editor." (the tick of F2 is given only in the editor).
   - [ ] Given a type not ticked in F7, a user without `edit_post` for the item, or a missing or bad nonce, then no field is shown and nothing is written.
   - [ ] Given the box is unticked and saved, then both meta keys are removed and the item leaves the waiting list.
   - [ ] Given a status other than published (draft, pending, private, scheduled), then the field is not shown. A scheduled post gets its date in the editor, where the after-publish check is shown.

11. **F11. Bulk edit the date (v0.2).** Posts list → tick items → Bulk actions: Edit → Apply → "Post Expiry": "No change" (default), "Set a date" or "Clear the date" → Update.
   - [ ] Given "No change", then no expiry meta of any item is touched.
   - [ ] Given "Set a date", a future time and an action, then every ticked published item that passes the F1 checks gets the date and action, and the screen reports "Expiry set on 7 items. Skipped 2: 1 is the front page (set it in the editor), 1 is not published."
   - [ ] Given a past time or a time that does not exist in the site zone, then nothing is set on any item and the refusal text of F1 is shown; the rest of the bulk edit saves.
   - [ ] Given an item the user cannot `edit_post`, an item of a type not ticked in F7, or a front, posts or shop page, then that item is skipped and counted with its reason; a skip never stops the others.
   - [ ] Given "Clear the date", then both meta keys are removed from every ticked item that has them, and the report names the count.
   - [ ] Given a product among the ticked items and no action chosen, then its action is Private and the others' Draft; the choice shows the F1 wording.
   - [ ] Given one bulk edit over any number of items, then the date is stored in one pass and `perfexpiry_next_due` is recomputed once (§10).
   - [ ] Given a missing or bad nonce, or a user without `edit_others_posts` for a ticked item, then nothing is written for it.

12. **F12. Email on expiry (v0.3).** Tools → Post Expiry → Waiting tab → "Email me when an item expires or is refused" (unticked by default), with the address (default: the site admin email) → Save.
   - [ ] Given a fresh install, then the box is unticked and no email is ever sent.
   - [ ] Given the box ticked, when a batch expires items or refuses some (F2), then one email is sent with `wp_mail()` after the batch, outside the lock: what expired (title, from, to), what was refused and why, and a link to the History tab.
   - [ ] Given 45 items due, then the three batches send at most three emails (20, 20, 5), never one per item.
   - [ ] Given a batch that expired nothing and refused nothing, then no email is sent.
   - [ ] Given `wp_mail()` returns false, then History records one row with the result "mail failed", the batch's expiries stand, and nothing is retried in a loop.
   - [ ] Given an address that is not a valid email, then the field says "Enter a valid email address." and nothing is saved.
   - [ ] Given the email is sent, then it goes only to the stored address: not to the post's author, and no outside service is called (§6, 9; §13).
   - [ ] Given a user without `manage_options`, or a missing or bad nonce, then the box is not shown and nothing is written.
   - [ ] Given uninstall, then the two email options are removed with the others (§14, F9).

## 9. Design

**Components** (thin plugin, fat core: C1 bootstrap, C2 settings, C3 admin UI kit, C4 REST base and C12 lifecycle come from the core and are not listed):

| # | Component | Job | Depends on |
| --- | --- | --- | --- |
| 1 | `Time\SiteTime` | Site-time input ↔ UTC timestamp; detects a skipped or repeated hour | `wp_timezone()` |
| 2 | `Expiry\MetaFields` | Registers the meta keys for the chosen post types (`show_in_rest`, edit context only, `auth_callback` = `edit_post`) | PostTypes |
| 3 | `Expiry\Validator` | Future date, after publish date, allowed action, post type allowed, confirmation for special pages | SiteTime, SpecialPages |
| 4 | `Expiry\SpecialPages` | Says whether an id is the front, posts, shop, cart, checkout or my-account page | WordPress options, WooCommerce if active |
| 5 | `Expiry\PostTypes` | The ticked post types, defaults, public types offered | C2 |
| 6 | `Schedule\NextDue` | Keeps `perfexpiry_next_due` equal to the earliest `_perfexpiry_at` (one `MIN` query on save, cancel and after a batch) and the single cron event in step | WordPress cron |
| 7 | `Run\RequestCheck` | On `init`, compares the option with `time()`; if due, queues the batch for after the response | NextDue, BatchRunner |
| 8 | `Run\Lock` | Atomic lock (`INSERT IGNORE` of `perfexpiry_lock`, owned only when one row is written; stale after 60 seconds) so one runner at a time | none |
| 9 | `Run\BatchRunner` | Takes up to 20 due ids under the lock and expires each | Lock, Expirer, NextDue |
| 10 | `Run\Expirer` | One item: re-read, check published, edit lock and special page, store previous status, `wp_update_post`, remove the date, fire the action, write history | SpecialPages, History |
| 11 | `Log\History` | The last 200 rows in a non-autoloaded option | none |
| 12 | `Undo\Restorer` | Checks the current status and restores the previous one | History |
| 13 | `Editor\BlockPanel` | Block editor document panel (`@wordpress/components`) reading and writing the meta | MetaFields |
| 14 | `Editor\ClassicMetaBox` | The same field for the classic editor and post types without the block editor, with a nonce | Validator |
| 15 | `Admin\ExpiryScreen` (with `Admin\WaitingTable`, the Waiting list as a native table, `Admin\HistoryTable`, the History tab with Undo, and `Admin\SettingsSection`, the post types and keep-data boxes below the Waiting list for `manage_options`) | Tools → Post Expiry: Waiting and History tabs, run now, cron note, post types, keep data | C3, Rest |
| 16 | `Rest\Routes` (with `Rest\WaitingQuery`, the Waiting list query: one page of ids and one count, posts and meta primed in bulk) | List, cancel, run now, undo, settings | C4, all services |
| 17 | `Lifecycle\Uninstaller` | Registers meta keys, options and the event with C12 | C12 |
| 18 | `Privacy\Handlers` | Personal-data exporter and eraser (id `performant-post-expiry`) for the setter's user id, and the suggested privacy-policy text (§13) | History, MetaFields |
| 19 | `Admin\QuickEdit` (**v0.2**) | The field in the post list's Quick Edit and the small script that fills it from the row's hidden data; saves through the Validator on `save_post` | Validator, SpecialPages, NextDue |
| 20 | `Admin\BulkEdit` (with `Admin\BulkEditReport`, the report notice) (**v0.2**) | The "Post Expiry" choice in Bulk Edit; applies it per item through the Validator, counts and reports skips, one `NextDue` recompute | Validator, SpecialPages, NextDue |
| 21 | `Notify\ExpiryMail` (**v0.3**; its box sits in `Admin\SettingsSection`) | After a batch that has something to report, builds the one email (expired, refused and why, History link) and sends it with `wp_mail()`; a failed send is a History row | BatchRunner, History, SettingsSection |

**Data.**

| Setting / stored data | Where stored | Default | Removed on uninstall? |
| --- | --- | --- | --- |
| `_perfexpiry_at` | post meta, UTC Unix timestamp | none | yes, unless "keep" |
| `_perfexpiry_action` | post meta, `draft` or `private` | `draft` (`private` for products) | yes, unless "keep" |
| `_perfexpiry_confirmed` | post meta, the special-page role confirmed | none | yes, unless "keep" |
| `_perfexpiry_set_by` | post meta, the user id of whoever set the expiry; not in REST | none | yes, unless "keep" |
| `_perfexpiry_prev_status` | post meta, set when expired, kept for undo | none | yes, unless "keep" |
| `_perfexpiry_refused` | post meta, the special-page role a run refused; leaves the item out of the next due time; removed when the expiry is saved again | none | yes, unless "keep" |
| `perfexpiry_next_due` | option, **autoloaded**, an integer (0 = nothing waiting) | 0 | yes |
| `perfexpiry_history` | option, not autoloaded, at most 200 rows: post id, title, from, to, due, ran, how, set-by user id, result, reason | empty | yes, unless "keep" |
| `perfexpiry_post_types` | option, **autoloaded** (a few bytes; written on activation, so reading it is never a query) | `post`, `page`, `product` | yes, unless "keep" |
| `perfexpiry_keep_data` | option | off | yes |
| `perfexpiry_notify` | option, not autoloaded, `on` or `off` (F12) | `off` | yes |
| `perfexpiry_notify_address` | option, not autoloaded, the address for the expiry email (F12); personal data (§13) | none; the site admin email is used until one is saved | yes |
| `perfexpiry_lock` | option, not autoloaded, short-lived | none | yes |
| `perfexpiry_run` | one single WP-Cron event at the next due time | when an expiry is saved | yes |

The waiting list reads `_perfexpiry_at` with a meta query, paginated. The autoloaded values are one integer and the short list of ticked post types (the post list's Quick and Bulk Edit read it, and §10 allows that screen no query), so neither the per-request check nor the post list costs a query.

**How a run stays safe.** The runner takes the lock, selects up to 20 ids with `_perfexpiry_at <= now`, and for each re-reads the post. It removes `_perfexpiry_at` before calling `wp_update_post`, so a crash after the write cannot expire it again, and a crash before leaves it due. A lock older than 60 seconds is treated as stale. After the batch it recomputes `perfexpiry_next_due` and, when items remain due, schedules the cron event for now.

**Caches.** Status changes go through `wp_update_post`, so WordPress's own hooks (`transition_post_status`, `clean_post_cache`, `save_post`) run and the cache plugins that listen to them purge as they do for a hand edit. We do not purge page caches or CDNs ourselves; `perfexpiry_expired` lets a site do it. The readme says this.

**Hooks and REST.** Action `perfexpiry_expired( $post_id, $from, $to )`; filter `perfexpiry_post_types` (types offered); filter `perfexpiry_can_expire( $allow, $post )` (a developer may block one). Routes under `performant-post-expiry/v1`, each with the REST nonce: `GET /waiting` and `GET /history` (`edit_others_posts`), `POST /items/<id>/cancel` and `POST /history/<row>/undo` (`edit_others_posts` and `edit_post` for the item), `POST /run` (`edit_others_posts`), `POST /settings` (`manage_options`). The date itself is written as post meta through the core posts routes.

**Headless (DECISIONS row 133):** yes. Expiry changes post status, so a frontend that reads posts or products over REST, GraphQL or the Store API stops seeing them like any unpublished item. The due check runs on any request to WordPress, including API requests. Nothing it decides prints HTML.

**Admin UI.** One submenu, Tools → Post Expiry, with Waiting and History tabs. Native list tables and WordPress components. The cron note sits above the Waiting list: "Items expire at their time when WordPress's scheduled tasks run, which needs a visit to the site. On a quiet site that can be late; we also check on every visit. For exact times, set up a real cron job." with a Learn more link. A REST error shows its text and a retry. Component 15 also holds `Admin\Diagnostics` (CORE C8): a closed "Copy diagnostics" block at the foot of the Waiting tab and the same fields, without history rows, in Site Health → Info. It makes no outside request and leaves out titles, user ids and the URL path.

**Component → flows map** (approved with the spec):

| Component (path) | Flows (§8) | Roles |
| --- | --- | --- |
| `src/Time/*` | F1, F8 | author, editor |
| `src/Expiry/MetaFields*`, `src/Expiry/Validator*`, `src/Editor/*` | F1, F2 | author, editor, contributor (refused on others' posts), shop_manager |
| `src/Expiry/SpecialPages*` | F2, F3 | administrator, shop_manager |
| `src/Expiry/PostTypes*` | F1, F7 | administrator |
| `src/Schedule/*`, `src/Run/*` | F3, F4, F5 | administrator (the run itself has no user); a logged-out visitor's request triggers it |
| `src/Log/*`, `src/Undo/*` | F6 | editor, administrator, shop_manager |
| `src/Admin/*`, `src/Rest/*` | F5, F6, F7 | editor, administrator, shop_manager, author (refused) |
| `src/Lifecycle/*` | F9 | administrator |
| `src/Admin/QuickEdit*`, `src/Admin/BulkEdit*` (**v0.2**) | F10, F11 | editor, administrator, shop_manager, author (own posts only) |

## 10. Performance budget

| Context | Budget | How measured |
| --- | --- | --- |
| Front-end page and other admin pages with nothing due (active vs inactive) | +0 queries, 0 bytes of our code (PR gate); time recorded, judged nightly | QUALITY.md §5 |
| The request that finds items due (the product doing its job) | at most 20 items, stopping early at 5 seconds of our time (starting point, §15, 4); work after the response where the server allows | a test with 45 due items |
| Saving a post with an expiry | at most 3 queries of ours beyond core's save (the `MIN` and the cron event) | a test on save |
| Our Waiting screen | at most 8 queries (9 on multisite, which reads the network's plugin and theme options) and 300 ms with 10,000 waiting items, Copy diagnostics included (starting point) | PHPUnit and the nightly large fixture |
| The editor | 0 extra queries (meta is loaded with the post); script only on edit screens of ticked types | a test on the edit screen |
| **v0.2** Post list screens of ticked types | the row's hidden date comes from the meta the list already primes: 0 extra queries; our script only on `edit.php` of a ticked type, none elsewhere | a test on the list screen |
| **v0.2** Bulk edit of 100 items | at most 3 queries of ours beyond core's per-item save, plus one `MIN` and one cron update for the whole batch | a test with 100 items |
| **v0.3** Email on expiry (F12) | 0 queries of ours while the box is off; with it on, one option read per batch and at most one `wp_mail()` per batch run, none for a batch with nothing to report | a test with 45 due items and the box on |

## 11. Compatibility

- Versions: `research/PRODUCTION_PROFILE.md` floors and matrix; WooCommerce not required.
- Runs alongside: the conflict set, a page cache plugin (purge on status change, §9 Caches), SEO plugins (a drafted page leaves their sitemaps by their own rules), page builders (Elementor and others store content in meta; we change only status, so their pages expire like any other; checked in e2e with one builder, §15, 5), duplicate-post plugins (a copy may carry `_perfexpiry_*`; the copy's own date then applies, and the edge case is tested).
- Multisite: per site; each site has its own options, meta and event; no network screen. Network activation works per site.
- Block editor and classic editor: both. Quick edit and bulk edit: the date, time and action (v0.2, F10 and F11). Shortcodes and widgets: not used.
- WooCommerce products: HPOS and block checkout are unaffected (we change product post status only); declare HPOS compatible. Variations are not offered (their parent is).
- A nightly job runs the suite against the newest WordPress and WooCommerce.

## 12. Tests that prove it

| Pain # / flow # | Test (type, file) | Passes when |
| --- | --- | --- |
| P4, F1 | PHPUnit `set-expiry` | date and action stored in UTC; past, before-publish and disallowed types refused |
| P5, F1 | Playwright `product-expiry` | product defaults to Private with the wording; after expiry, stock, price and orders unchanged |
| P6, F2 | PHPUnit + Playwright `special-pages` | refused without the tick; refused at run time when the page became special |
| P1, F3, F4 | PHPUnit `late-run` | with WP-Cron off, the first request after the time expires the item, after the response |
| P2, F7 | PHPUnit `post-types` | pages, products and a custom public type expire; unticked types keep running |
| P3 | CI nightly `wordpress-latest` | set, expire and undo pass on the newest WordPress and WooCommerce |
| P7, F6 | PHPUnit + Playwright `undo` | restore, refuse after a change, once only |
| Must never 1 | PHPUnit `status-only` | only `post_status` and our meta differ before and after |
| Must never 3 | PHPUnit `prev-status-first` | previous status is stored before `wp_update_post` |
| Must never 4, F3 | PHPUnit `expire-once` | a second and a concurrent run change nothing |
| Must never 5, F3 | PHPUnit `batch-cap` | 45 due → 20, 20, 5 over three requests |
| Must never 6, F4 | PHPUnit `zero-queries` | +0 queries and no extra files loaded on a front page with nothing due |
| Must never 8 | PHPUnit `only-published` | a draft or trashed item is skipped |
| Must never 9 | PHPUnit `no-outside-calls` | no HTTP request |
| F3 | PHPUnit `edit-lock` | a locked item waits and runs after the lock lapses |
| F5 | Playwright `waiting-list` | list, overdue, run now, cancel, empty, no permission |
| F1, F8 | PHPUnit `time-zones` | a skipped hour, a repeated hour, a zone change, a half-hour offset |
| F9 | PHPUnit `uninstall` | removed or kept per box; deactivation removes only the event |
| **v0.2** F10 | PHPUnit `quick-edit` | date and action stored as in F1; past, special-page, unticked-type, no-capability and bad-nonce refused; unticking removes the meta |
| **v0.2** F10 | Playwright `quick-edit` | the row shows the stored date; saving a new one updates the Waiting list; the field is absent on a draft |
| **v0.2** F11 | PHPUnit `bulk-edit` | set, clear and no-change; skips for special pages, drafts, no capability and unticked types are counted; a past time sets nothing; `next_due` recomputed once |
| **v0.2** F11 | Playwright `bulk-edit` | tick three posts and a page, set a date, read the report, see them on the Waiting list; clear them |
| **v0.2** F10, F11, §10 | PHPUnit `list-screen-budget` | +0 queries on the post list and the budget for 100 items hold |
| **v0.3** F12 | PHPUnit `expiry-mail` | off by default; one mail per batch; 45 due → at most three; nothing sent when nothing expired or was refused; a failed `wp_mail()` is one History row and is not retried; an invalid address is refused |
| **v0.3** F12 | Playwright `expiry-mail` | tick the box, save, let an item expire; the mail is caught by a `pre_wp_mail` filter in the test and the Waiting list shows the item as done |
| **v0.3** F12, Must never 9 | PHPUnit `expiry-mail-no-outside` | the mail goes only through `wp_mail()` to the stored address; no HTTP request is made |

Edge cases to test: an item set to expire one minute ahead and saved twice; the expiry removed while a batch is running; 10,000 waiting items; a post with password protection; a sticky post; a product variation's parent; a page that is a parent of other pages (children stay as they are); a site whose zone is UTC; multisite with two sites due at once; WooCommerce deactivated with products waiting (they still run; the shop-page guard falls back to the stored confirmation).

## 13. Privacy, security and outside connections

- **External requests:** none. Never telemetry. Readme "External services": "This plugin makes no outside requests." The v0.3 expiry email (F12) is sent by the site's own `wp_mail()` to the address the site owner sets, off by default; nothing is sent to us or to any outside service.
- **Personal data stored:** the user id of whoever set each expiry, kept in the history (at most 200 rows). The display name is read when shown, never stored. WordPress's privacy tools export it ("Post expiry history": the user's history rows by id ascending, 50 a page, with saved title, due, ran and result; then "Expiry set on" for the posts whose `_perfexpiry_set_by` is the user) and erase it (`set_by` becomes 0, shown as "Unknown user", and `_perfexpiry_set_by` is removed; the expiries stay and still run, since they belong to the content). Suggested policy text: "Performant Post Expiry stores the user ID of the person who sets an expiry date, with the post and in a history of the last 200 expiries. It sends nothing to its makers. If the site owner turns on the expiry email, it goes only to the address they set." (§15, 3, provisional).
- **Email address (v0.3, F12):** the address the site owner sets for the expiry email, stored as an option, not per user; off by default; exported and erased with the privacy tools (§15, 9); removed on uninstall (§14). To be listed in the factory legal inventory (`legal/README.md`) and on any legal page that lists what the plugin stores, before the v0.3 release (§15, 10).
- **Capability, nonce, escaping:** meta writes need `edit_post` for the item; screens and lists need `edit_others_posts`; settings need `manage_options`. Every write needs a nonce. Inputs are ids, a timestamp and an action from a fixed list. Titles in the history are escaped on output.

## 14. Install, upgrade, deactivate, uninstall

**Install** writes the default post types and `perfexpiry_next_due` = 0. **Upgrade:** no released version exists; later versions migrate by a stored version number (C12). **Deactivate** removes the cron event and keeps everything else; nothing expires while inactive. **Reactivate** recomputes the next due time; overdue items run on the next request and show as overdue first. **Uninstall** removes all `_perfexpiry_*` meta, options and the event unless "keep" is ticked; statuses already changed are not changed back.

## 15. Open questions

1. Answered (WordPress 7.2 core, read 2026-12-26, issue #62). Core has no unpublish or expiry date. Keyword search (`expir`, `expire`, `unpublish`, case-insensitive) of `wp-includes/` and `wp-admin/` `.php` and `.js` files: `wp-includes/post.php` and `wp-includes/cron.php` have no match at all. In the block editor's bundle (`wp-includes/js/dist/editor.js`) the only "unpublish" is the confirm shown when a post is moved to draft (`UNPUBLISHED_POST_STATUSES`, "Are you sure you want to unpublish this post?"); its "expir" matches are lock and connection-status code. The other matches are unrelated (HTTP cookies, caches, Recovery Mode, SimplePie, options).
2. Answered (PublishPress Future free readme, `https://plugins.svn.wordpress.org/post-expirator/trunk/readme.txt`, read 2026-12-26; Stable tag 4.13.0, requires WordPress 6.8). **Quick Edit and Bulk Edit:** the readme's screenshot 2 says "You can modify action dates using the "Quick Edit" and "Bulk Edit" modes", and its FAQ "Can I schedule changes to a lot of posts at once?" says action dates "can be set through Quick Edit and Bulk Edit on the posts list". Neither is labelled Pro. **Expiry actions in the free version:** "Draft", "Private", "Trash", "Published" and "Delete the post" (Description, "Options for Future Actions on Posts"). **Pro only:** moving a post to a custom status, more workflow steps and conditions, and the action log.
3. Answered provisionally (planner, 2026-12-26; Mike reviews at the release gate): the stored setter user id gets a personal-data exporter and eraser, and suggested policy text (`Privacy\Handlers`, §9 component 18, §13). The alternative was a policy line only, as core treats `post_author`.
4. The budgets in §10 (5 seconds per request, 8 queries, 300 ms) are starting points. The developer measures before release.
5. Answered (planner, 2026-12-26, issue #63). The e2e check uses Elementor: design-guidance 10 names it first and it is the most installed builder on wordpress.org's listing. `tests/e2e/page-builder.spec.ts` installs it with WP-CLI, expires an Elementor page and checks its `_elementor_data` is byte-identical; it skips if `downloads.wordpress.org` is unreachable.
6. Search volumes for §5: measured after release.
7. Answered (measured on WordPress 7.2, 2026-12-26). **Classic editor:** the form posts the status it loaded with, so Update on an expired post republishes it (`tests/phpunit/EditorUpdateTest.php`). The next load of that post's editor shows a warning in the editor: "This post expired on <date> and was published again when it was updated. To take it off again, set a new date." It shows when the post is published, still has its previous status stored and its latest history row is `expired`. Nothing is reverted and the save is not blocked. **Block editor:** Update sends only what changed, so the post stays at its action's status (`tests/e2e/editor-update.spec.ts`); the same notice is wired in for any case where it does not. A post with the editor open is not expired while its edit lock is fresh; the e2e spec clears the lock to simulate a tab left alone.
8. Answered (Mike, 2026-12-30, issue #126; the lead's decision the same day): email on expiry is free, opt-in and off by default, one email per batch run to one address, sent with `wp_mail()`. It is built in v0.3 as F12. Not sent to the post's author; no outside service. Both the policy text (§13) and the Must never 9 wording stay as written.
9. Answered provisionally (planner, 2026-12-30, issue #129; Mike reviews at the release gate): the expiry email address is exported and erased with WordPress's privacy tools when it matches the request; erasing removes it and turns the email off. The alternative was policy text only.
10. Answered (Mike, 2026-12-31, issue #137): `perfexpiry_notify_address` **must be listed** in the factory legal inventory (`legal/README.md`) for performant-post-expiry and on any legal page that lists what the plugin stores, before the v0.3 release. Not yet done: the entry is added in the factory repo, outside this plugin's runs. No change to the plugin itself. The alternative was no inventory entry, reading it as site configuration rather than data about a person.

## 16. Sources

- Plugin figures, ratings and 1–2★ review titles: `api.wordpress.org` plugin information and https://wordpress.org/support/plugin/post-expirator/reviews/ (read 2026-12-25, via the research file).
- Closest competitor's free and paid parts: https://wordpress.org/plugins/post-expirator/ (read 2026-12-25, via the research file).
- WP-Cron runs on page visits: https://developer.wordpress.org/plugins/cron/ (to quote on the screen's Learn more page).
- `wp_timezone()`: https://developer.wordpress.org/reference/functions/wp_timezone/
