=== Ad Network ===
Contributors: bignall
Tags: ads, ad rotation, banners, affiliate, advertising
Requires at least: 6.4
Tested up to: 6.9
Requires PHP: 8.1
Stable tag: 0.27.3
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Run your own ads: group them into categories, rate them 1–5 stars, and show them at random anywhere with a shortcode or block.

== Description ==

* Ads in one or more sizes, each an image or HTML, grouped into categories (Hero, Header, Sidebar...).
* Rate each ad 1–5 stars: higher-rated ads are shown more often.
* Frequency caps: limit how often one visitor sees an ad ("3 times a day", "once an hour for each size"), counted in the visitor's browser with nothing stored on your server.
* Scheduling: run an ad between two dates, on certain days of the week, or during certain hours.
* Targeting: show an ad only on certain categories, tags, posts, pages or kinds of page, or never on them, and on phones, desktops or both.
* Turn ads off on any post or page, or keep only the ad spots you placed there.
* Members: people with the Advertiser role run their own ads from a simplified wp-admin, and every new ad and edit waits for your review.
* Show ads from another site's ad exchange in the spots you have no ad for, or a share of all spots.
* Credits for members, and running an ad exchange, come with the Ad Network Credits add-on.
* Place an ad spot anywhere with the Ad Spot block, the [adn_slot category="hero"] shortcode (works in Etch), a widget or a template tag.
* A spot shows ads of any size from its category, or only one size with the space reserved so the page doesn't move.
* Automatic header, footer, in-content and sidebar placements, with a separate size for phones.
* A sticky bar (top or bottom of the screen) and a popup (after a delay or a scroll), each with a close button and how long it stays closed.
* Random rotation that works with page caches; the same ad never shows twice on a page.
* Random posts in any post loop: turn on Random pick in a Query Loop block, or add adn_random = true to an Etch WP Query loop (or any WP_Query) and it shows a random pick of its posts, newer ones more likely.
* Share ads between your sites: connect another site to keep a copy of its ads up to date (every 15 minutes, from the categories you choose), import them once, or download an ads file. Each site you share with gets a key you can revoke.
* Content sources: other plugins can hand Ad Network a list (recent answers, recent posts...) to show a random pick from on each page view, weighted toward recent items.

== Changelog ==

= 0.27.3 =
* Edit Ad fits smaller windows: the Publish and Ad Categories boxes no longer cover part of the ad's code. When there's little room, the sizes sit in rows above the editor.

= 0.27.2 =
* The ad editor lists all your cloaked links, not only the first 500.
* Saving an ad no longer drops its cloaked link when that link isn't published any more. It's listed as "not published" so you can choose another.

= 0.27.1 =
* Works with Bignall Offer Links, the new name of Offer Link Cloaker (older versions keep working). Where cloaked links are switched on, ads keep the link they had and the ad editor lists your links again.
* Fixed: sites that show debug messages printed a notice on every page (since 0.26.1), which could stop redirects such as cloaked links from working.

= 0.27.0 =
* See HTML ads as you write them: Edit Ad shows a live preview under each HTML version, at its real size, cleaned as saving would clean it and with shortcodes filled in.

= 0.26.2 =
* HTML ads keep their layout when they're cleaned: inline `display` styles (for example `display:flex`) are no longer removed from members' HTML ads and from HTML ads imported from your other sites.

= 0.26.1 =
* Sharing keys, the ads feed and connected sites now use the WP Site Sync library, shared with other plugins. Nothing changes for you: existing keys and connected sites keep working.

= 0.26.0 =
* Show ads from an exchange with Ad Network alone: join under Ads → Settings → Exchange. In 0.25.0 this needed the Ad Network Credits add-on; now only the site running the exchange needs it. Sites that joined stay joined, and their settings come back from the add-on.
* "Any size" ad spots get exchange ads too (with Ad Network Credits 1.1.0 on the exchange site).

= 0.25.0 =
* Credits and the exchange have moved to the new Ad Network Credits add-on, to keep Ad Network simple for sites that only run their own ads. Install the add-on to keep using them.
* Nothing is deleted: balances, history, budgets, partner sites and their settings stay for the add-on, which picks them up when it's activated. Until then, a notice says so.
* Without the add-on, members' ads run free, and are included in the ads feed shared with other sites again.
* For developers: new hooks for add-ons (adn_servable_ads, adn_feed_ad_ids, adn_frontend_config), and the ad loader can take ads from a remote ad server for spots this site has nothing for.

= 0.24.0 =
* The exchange: run one under Ads → Settings → Exchange. Members add their own websites under Ads → Credits and get a key; their sites join with it and show members' ads, earning a share (70% by default) of what the advertisers pay.
* Members choose which of their ads also show on partner sites. They pay the same prices there, from the same budgets.
* Partner sites show exchange ads in spots they have no ad for, or in a share of spots you set. The exchange serves the ads and counts every view and click itself.
* Partner sites' earnings are added to their member's history every hour.

= 0.23.0 =
* Spending: members' ads pay credits per 1,000 views and per click, at prices you set under Ads → Settings → Credits. Charges are added to their history every hour. Ads by editors and administrators stay free.
* Budgets: members set a daily and a total budget for each ad under Ads → Credits.
* Pausing: a member's ad stops being shown the moment they're out of credits or it has spent its budget, and starts again by itself when that changes. The Ads list shows why. With prices set and tracking off, members' ads wait.
* Emails: a warning when a member's balance falls below the level you set, and a note when their ads pause for lack of credits.
* Members' ads are no longer included in the ads feed shared with other sites.

= 0.22.0 =
* Earning: members earn credits for becoming a member, a daily visit, approved comments (Pulse Question answers included) and published posts, each with its own amount, and a daily limit. Credits for a comment or post are taken back if it's removed.
* Ads on members' posts: with tracking on, members earn an amount per 1,000 views and per click of ads shown on posts they wrote, counted every hour.
* Allowance: give every member an amount every day, week, month, year or number of days.
* Give to everyone: on Ads → Credits, give every member the same amount at once.
* Credit settings moved to their own tab, Ads → Settings → Credits.

= 0.21.0 =
* Credits: members now have a credit balance, kept in a ledger where every change is recorded with its date, amount, note and the balance after it.
* Ads → Credits: give or take credits with a note, see every member's balance, and read the full history or one member's. A balance never goes below zero unless you choose to allow it.
* Members see their balance in the admin bar, in a box at the top of their Dashboard, and on Ads → Credits with their history.
* Rename credits under Ads → Settings → Members (points, coins...); every screen uses your name.
* For developers: Ledger::record() and Ledger::balance(), the adn_ledger_kinds filter and the adn_ledger_recorded action.

= 0.20.0 =
* Members: a new Advertiser role, plus any roles you tick under Ads → Settings → Members, can run their own ads. They get a simplified wp-admin: only their own ads and uploads, and no star rating or cloaked links.
* Review queue: a member's new ad waits as Pending until a reviewer approves it or requests changes with a note. The Ads menu shows how many are waiting, and emails go out both ways.
* Edits to a running ad are made on a copy, so the ad keeps running as it is until the changes are approved.
* Ads have their own capabilities now. Editors and administrators manage every ad as before; Authors and Contributors no longer manage ads unless their role is ticked under Members.

= 0.19.0 =
* A new ad editor: five tabs under the ad's name (Sizes, Link & rating, Frequency, Schedule, Targeting), so the page stays short however many sizes an ad has.
* Each tab shows its state at a glance (how many sizes, the star rating, how many caps, whether a schedule or targeting is on), a red mark when something needs fixing, and a dot for unsaved changes. Saving comes back to the tab you were on, and leaving with unsaved changes asks first.
* The Sizes tab lists every size and version on the left, grouped by size with a thumbnail, and edits the one you pick on the right. "+ Another version of this size" adds a version in one click.

= 0.18.0 =
* Targeting: under Targeting in the ad editor, choose phones and desktops, desktops only or phones only, and two lists: "Only show on" and "Never show on". Each can have kinds of page (home page, blog page, archives, search results, single posts or pages), categories and tags, and specific posts and pages.
* A category covers its child categories. "Never show on" wins over "Only show on". It's checked at serve time, so it works behind page caches.
* Targeting goes along when ads are shared, imported or synced (categories and tags by slug; specific posts stay behind). An ad whose targeting can't be matched on the other site waits as "Targeting needs choosing". The Ads list shows "Targeted".

= 0.17.0 =
* New placements: a sticky bar pinned to the bottom or top of the screen, and a popup that opens after a delay or once the visitor scrolls part way down. Both are off until you turn them on in Ads → Settings → Placements.
* Both have a close button, and a "stays closed for" setting: this page, the rest of the visit, a day or a week.
* The popup's ad is only fetched when it opens; neither shows when there's no ad for it.

= 0.16.0 =
* An Ads box on post and page edit screens: Show ads, Only ad spots placed on this page (no automatic placements), or No ads.
* "No ads" also leaves ads out of content source lists on that page; the lists themselves still show.

= 0.15.0 =
* Scheduling: under Schedule in the ad editor, give an ad a start and end date and time, the days of the week it runs, and the hours it runs each day (hours can run past midnight). All optional, in the site's time zone.
* Ads start and stop on time even with page caching.
* The Ads list shows "Starts …", "Scheduled" or "Ended"; Todo Hub flags ads whose schedule has ended. Schedules go along when ads are shared, imported or synced.

= 0.14.0 =
* Frequency caps: under Frequency caps in the ad editor, add rules like "at most 3 times per day for the whole ad" or "at most 1 time per hour for each size". Each counts for the whole ad, each size or each version, over the last hour, day, week or month.
* A view counts when half the ad is on screen for a second. Counts are kept in the visitor's browser, so nothing is stored on your server and caps work with page caching.
* Caps go along when ads are shared, imported or synced from a connected site.

= 0.13.1 =
* An ad can use the same size more than once, for different versions of it (three 250×250 images, say). A spot of that size shows one of them at random; the ad still shows at most once on a page.
* Each version keeps its own id, ready for counting views per version later.

= 0.13.0 =
* An ad can now have several sizes, each an image or HTML, sharing one link, rating and categories. Spots of any of its sizes can show it; "any size" spots show one of its sizes at random. It still shows at most once on a page.
* Existing ads become one-size ads automatically.
* The Ads list shows each ad's sizes. Sharing, import and connected sites carry every size (older sites get the first).

= 0.12.0 =
* Connected sites (Ads → Share & import): keep a copy of another site's ads, synced every 15 minutes and with Sync now. Take all its categories or only some; its ads take turns with yours in the categories with the same names, by rating.
* Synced ads are marked "From {site}" in the Ads list. Pausing one sticks; disconnecting a site removes its ads.
* Fixed: importing again could switch published ads to drafts.

= 0.11.2 =
* Ads → Share & import has a new look, matching Ads → Settings: a Share tab and an Import tab.
* Browsers and password managers can no longer fill in the import's site address or key.

= 0.11.1 =
* Fixed: importing an ads file could do nothing when the browser filled in the hidden site address (for example with a saved username).
* A file bigger than the site accepts now says so, with the upload limit shown under the file field.

= 0.11.0 =
* Ads → Share & import. Share this site's ads with another site: make a key for each site (revoke it any time), or download an ads file with the images included.
* Import ads from an ads file, or straight from another site with its address and key. Images are copied into the media library, missing categories and sizes are added, and importing again updates the ads instead of adding copies.

= 0.10.0 =
* Mix ads into content source lists: an ad after every N items, from an ad category and size you choose. Set it for each source under Ads → Settings → Content sources; a shortcode (ads_every, ads_category, ads_size) or the Ad Spot block can use its own settings or turn the ads off. Works with Pulse Question's lists too.
* The same ad is no longer repeated on a page when spots are filled in more than one go.

= 0.9.0 =
* Random pick for the block editor's Query Loop block: turn on "Show a random pick" in the block settings and choose a content source. The loop shows a random pick of the posts it finds, newer ones more likely, in your own design. No arguments to type.

= 0.8.0 =
* Built-in looks for content source lists: links, cards with image, or title and excerpt. Choose one per spot with [adn_slot source="home-posts" look="cards"] or in the Ad Spot block. They use your theme's fonts and colours.
* The Ad Spot block can show a content source: choose Show → A content source, then the source, how many and the look.
* Extra shortcode attributes go to the source, e.g. [adn_slot source="adn/posts" category="12"].
* New developer guide (docs/content-sources.md) with a complete example source.

= 0.7.1 =
* Clearer "Pick from" when making a content source: first the kind of content (Posts, Pages, Questions...), then whether to show the items themselves or their comments.

= 0.7.0 =
* Make your own content sources under Ads → Settings → Content sources, without code: a name, posts or comments of any post type, optionally only some categories, tags or other terms, and whether "newest" means published, last updated or a date in a custom field. Each has its own pool, half-life and order.
* Use a source by name in a post loop: adn_random = home-posts in an Etch WP Query loop (or any WP_Query). adn_random = true still uses the Random posts source.
* A loop can change the settings for itself with adn_pool, adn_half_life and adn_order (random or newest).
* Show a source as a list with [adn_slot source="home-posts" count="3"].
* For developers: adn_register_source() takes 'type' => 'posts', so a plugin's own source can be used in a loop by name too.

= 0.6.0 =
* Random posts for post loops: add the argument adn_random = true to an Etch WP Query loop, or any WP_Query, and it shows a random pick of the posts it would find, with newer ones more likely. The loop's own filters (post type, category...) still apply. Set how many of the newest to pick from, the half-life and the order under Ads → Settings → Content sources → Random posts.
* [adn_slot source="adn/posts" count="3"] shows the same pick as a simple list of links.

= 0.5.2 =
* Content sources show the items they pick in random order, so the newest aren't always on top. Newer items are still more likely to be picked. To go back to newest first, choose it under Ads → Settings → Content sources.

= 0.5.1 =
* New adn_source_pick() for developers: the items a content source picks, without markup, to feed a loop of your own (for example Pulse Question's "random" query for Etch loops).

= 0.5.0 =
* Content sources: a plugin can register a list of its own items (for example Pulse Question's recent answers and past questions), and Ad Network shows a random pick from it on each page view, with newer items more likely. Nothing is saved as an ad.
* New Content sources tab under Ads → Settings (shown when a plugin has registered a source): pick from the newest N items or from all of them, and set how strongly newer items are favoured.
* Show a source with [adn_slot source="..." count="6"] or adn_source_spot(). The list is in the page for search engines and visitors without JavaScript, and is picked again in the browser when the page came from a cache.

= 0.4.1 =
* Support box on Ads → Settings, with optional free registration shared with the other RB Creative Solutions plugins.

= 0.4.0 =
* Ad categories (Ads → Categories). Ad spots, placements and the widget can show only the ads in one category.
* Star ratings (1–5) replace weights: a 5-star ad comes up five times as often as a 1-star ad.
* "Any size" spots show every ad in a category whatever its size (the page shifts when the ad loads).
* New Ad Spot block for the block editor.
* A spot whose category doesn't exist shows any ad (of its size) instead of nothing. Turn this off under Ads → Settings → General.
* Custom sizes (name, width, height) under Ads → Settings → Sizes.
* Custom placements: named spots set up once and placed by shortcode, block or widget, or added automatically before or after post content, after a paragraph, between posts on blog and archive pages, or on any theme hook.
* Ads → Settings is now a tabbed page: General, Placements, Sizes and Placing ads.
* Simpler first release: tracking and stats, To-do Hub tasks and Affiliate Link Cloaker links are switched off. Developers can turn them on with the ADN_FEATURES constant.
* Updated to WP Foundation 0.1.10.

= 0.3.1 =
* The plugin's author is now RB Creative Solutions.

= 0.3.0 =
* Works with To-do Hub: adds "Fix ad <title>" for published ads that won't show or whose cloaked link is gone or no longer pays (high priority when the offer no longer pays), and "Add ads for N empty ad slots" when a placement that's on has no ad of its size. Tasks are marked done when fixed. Checked on save, when settings change, and daily. Turn off under Ads → Settings → To-do list.

= 0.2.0 =
* Stats page (Ads → Stats): served, viewed, clicks and CTR for any date range, per ad, per placement and per page, with daily charts and CSV export.
* Daily totals are rolled up every hour, so detailed events can be pruned after a set number of days (90 by default) without losing history.
* Shows clicks recorded by Affiliate Link Cloaker for each ad (needs Link Cloaker 0.4.0).
* "Stats" link on each ad in the Ads list.

= 0.1.0 =
* First version: sizes, placements, ads, rotation and tracking.
