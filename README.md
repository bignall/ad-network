# Ad Network

A WordPress plugin for running your own ads: image and HTML ads grouped into categories, rated
1–5 stars, and shown at random in ad spots you place with a shortcode, a block or a widget.
Higher-rated ads come up more often. Built on [WP Foundation](https://github.com/bignall/wp-foundation).

## Roadmap

| Phase | Scope | Status |
| --- | --- | --- |
| 1 | Sizes, placements, ads (image/HTML), cache-safe JS rotation, event logging | Done (0.1.0) |
| 2 | Daily rollups, pruning, stats pages, CSV export | Done (0.2.0), off by default since 0.4.0 |
| — | To-do Hub integration | Done (0.3.0), off by default since 0.4.0 |
| 2.5 | Ad categories, 1–5 star ratings, Ad Spot block, custom sizes and placements, simplified first release | Done (0.4.0) |
| 2.6 | Content sources: random, recency-weighted lists from other plugins | Done (0.5.0) |
| 2.7 | Random posts in any post loop (`adn_random`) | Done (0.6.0) |
| 2.8 | Named content sources made in the settings, per-loop settings | Done (0.7.0) |
| 2.9 | Built-in looks, content sources in the Ad Spot block, developer guide | Done (0.8.0) |
| 2.10 | Random pick on the Query Loop block | Done (0.9.0) |
| 2.11 | Ads mixed into content source lists | Done (0.10.0) |
| 2.12 | Sharing ads between sites: keys, ads feed, file export, import | Done (0.11.0) |
| 2.13 | Connected sites: a synced copy of another site's ads, by category | Done (0.12.0) |
| 2.14 | Ads in several sizes, each an image or HTML; several versions of one size | Done (0.13.0, 0.13.1) |
| 3.1 | Frequency caps per visitor: for the whole ad, each size or each version | Done (0.14.0) |
| 3.2 | Scheduling: start and end, days of the week, hours of the day | Done (0.15.0) |
| 3.3 | Per-post opt-out: all ads, only placed spots, or none | Done (0.16.0) |
| 3.4 | Sticky bar and popup placements | Done (0.17.0) |
| 3.5 | Targeting: categories and tags, posts and pages, kinds of page, phones or desktops | Done (0.18.0) |
| 3.6 | Tabbed ad editor: sizes listed by size and version, state on each tab | Done (0.19.0) |
| 4.1 | Member accounts (Advertiser role) and a review queue for new ads and edits | Done (0.20.0) |
| 4.2 | Credit ledger: balances, history, giving and taking by hand | Done (0.21.0) |
| 4.3 | Earning credits: activity, ads on members' posts, an allowance, gifts to everyone | Done (0.22.0) |
| 4.4 | Spending credits on ads: prices per view and click, budgets, pausing, emails | Done (0.23.0) |
| 4.5 | The exchange: members' websites show members' ads and earn a share | **Done (0.24.0)** |
| 5 | Buying credits and placements | Planned |
| 6 | Native Etch element (once Etch offers an API for plugins), A/B comparison | Planned |

## How it works

- **Ads.** A post type (**Ads**). An ad has one or more **sizes**, each an image (with alt text)
  or HTML, and one link, star rating and set of categories for all of them. **+ Add a size** in the
  editor adds another, and a size can be added more than once for versions of it (three 250×250
  images, say), which take turns. Publish to run it; switch to Draft to pause it.
- **The ad editor.** Under the ad's name are five tabs (WP Foundation's `Admin\Tabs`): **Sizes**,
  **Link & rating**, **Frequency**, **Schedule** and **Targeting**. Each tab's label shows a short
  state (the number of sizes and versions, the star rating, the number of caps, "on" or "ended"),
  a red mark flags something to fix (a size missing its image or HTML, a dead cloaked link, an
  ended schedule, targeting that needs choosing), and a dot marks unsaved changes. Saving comes
  back to the same tab, and leaving with unsaved changes asks first. The Sizes tab lists every
  size and version on the left, grouped by size with a thumbnail, and edits the chosen one on the
  right; **+ Another version of this size** adds a version of the same size. Without JavaScript,
  every section shows one after another.
- **Which size shows.** A spot of a size can show any ad that has that size, in one of its versions
  of that size at random. An "any size" spot (category only) shows one of all the ad's versions at
  random. An ad appears at most once on a page, whatever its size. Sizes are stored as a list in
  `_adn_sizes`, each entry with an `id` that stays put when others are added or removed (so views
  can later be counted per version); ads from before 0.13.0 are
  converted on upgrade (their old single-size meta is left in place, so an older version still
  finds their first size).
- **Categories.** **Ads → Categories** groups ads, e.g. "Hero", "Header", "Sidebar". An ad can be
  in several categories. An ad spot shows only the ads in its category.
- **Rating.** Each ad has 1–5 stars. Ads are picked at random, weighted by stars: a 5-star ad comes
  up five times as often as a 1-star ad in the same spot. New ads start at 3 stars.
- **Frequency caps.** Under **Frequency caps** in the ad editor, limit how often one visitor sees
  an ad: up to 10 rules, each "at most N times per hour / day / week / month", counted for the
  whole ad, for each of its sizes, or for each version. Periods are rolling ("per day" is the last
  24 hours) and every rule must allow it. A view is half the ad on screen for a second. The loader
  remembers views of capped ads in the visitor's browser (localStorage `adnSeen`: ad ID, time, size
  and version id, kept only as long as the ad's longest period) and sends them to `/serve` as ages
  in seconds; the server leaves out versions and ads that are used up. Nothing about visitors is
  stored on the server and it works behind page caches; clearing browser data resets the counts.
  Rules are stored in `_adn_caps` (see `src/Caps.php`) and travel with shared and synced ads.
- **Schedule.** Under **Schedule** in the ad editor, a published ad can be given a start and end
  date and time, the days of the week it runs, and the hours it runs each day (a later "from" than
  "to" runs past midnight and belongs to the day it starts). Everything is optional and in the
  site's time zone. It's checked each time ads are picked, so ads start and stop on time behind
  page caches. The Ads list shows "Starts …", "Scheduled" or "Ended", and Todo Hub flags a
  published ad whose schedule has ended. Stored in `_adn_schedule` (see `src/Schedule.php`); it
  travels with shared and synced ads.
- **Targeting.** Under **Targeting** in the ad editor, an ad can be limited to **phones and
  desktops**, **desktops only** or **phones only** (the same 768px line the placements use), and
  given two lists. **Only show on** shows it only on pages that match something in the list;
  **Never show on** leaves it out of pages that match anything, and wins over the first. Each list
  can have kinds of page (home page, blog page, archives, search results, single posts, pages or
  any public post type), categories, tags and other public taxonomies (a category covers its
  child categories and their archives), and specific posts and pages found with a search. The
  page's own details are put in the page with the loader and checked at `/serve`, so it works
  behind page caches. Stored in `_adn_targeting` (see `src/Targeting.php`). Shared and synced ads
  keep their kinds of page and match categories and tags by slug; specific posts are left behind,
  and an ad whose "Only show on" was only posts, or whose terms don't exist on the other site,
  is marked **Targeting needs choosing** and isn't shown until someone picks again (Todo Hub
  flags it too). The Ads list shows "Targeted".
- **Ads on one post or page.** Each post, page and public custom post type has an **Ads** box on
  its edit screen: **Show ads** (the default), **Only ad spots placed on this page** (no automatic
  header, footer, in-content, theme hook or between-posts placements; Ad Spot blocks, shortcodes
  and widgets stay) or **No ads** (no ad spots at all, and none mixed into content source lists,
  which still show). It applies when that post is the page being viewed, and `/serve` also
  refuses ads for a "No ads" page. Stored in `_adn_ads` (see `src/PostAds.php`).
- **Sizes.** Standard IAB units (leaderboard 728×90, medium rectangle 300×250, half page 300×600,
  ...), plus **custom sizes** the admin adds under **Ads → Settings → Sizes** (name, width,
  height and type). The admin chooses which sizes the site uses; a new custom size starts on. Use a
  custom size's key in shortcodes, e.g. `[adn_slot size="hero-banner"]`. Developers can also use
  the `adn_sizes` filter.
- **Ad spots.** A spot asks for a category, a size, or both:
  - **Category only:** any ad in the category, whatever its size. No space is reserved, so the
    page shifts a little when the ad loads. That's the admin's choice.
  - **Category and size:** only ads of that size in the category, with the space reserved.
  - **Size only:** any ad of that size.
  - Phones (below 768px) can use a different size, or hide the spot.
  - **Unknown category** (misspelled, or deleted since): the spot shows any ad (of its size, if
    it has one). Turn this off in **Ads → Settings → General** to leave such spots empty.
- **Settings.** **Ads → Settings** is a tabbed page (WP Foundation's settings page): General,
  Placements, Sizes, Placing ads and Members, plus Tracking and To-do list when those features
  are on.
- **Placements.** Header (after `<body>`), footer, in-content (after paragraph *N*) and sidebar
  are built in. Each has a category (or all ads), a desktop size and a phone size ("Any size"
  needs a category), set in **Ads → Settings → Placements**.
- **Custom placements.** Named, reusable spots, also under **Ads → Settings → Placements**. Set
  the category and sizes once; every spot that uses the placement follows. Each has a *Where*:
  - **Only where I place it:** `[adn_slot placement="homepage-hero"]`, the Ad Spot block's
    Placement choice, the Ad Slot widget or `adn_slot( 'homepage-hero' )`.
  - **Before / after post content**, or **after paragraph N**, on the post types chosen under
    "In-content ads on".
  - **Between posts** on blog, archive and search pages, after every *N* posts. Works with classic
    themes' loop and block themes' Query Loop.
  - **At a theme hook:** any action hook by name, with a priority. Hooks that run after
    `wp_footer` priority 19 are too late for the ad loader.

  Every custom placement can also be placed by hand with its shortcode. Developers can add
  placements with the `adn_placements` filter.
- **Page caches.** Spots are printed empty, so the cached HTML is the same for everyone.
  `assets/frontend.js` asks `POST /wp-json/adn/v1/serve` which ad goes in each spot. There is one
  request per page and the same ad never appears twice on a page.
- **Third-party code.** Scripts and iframes (e.g. AdSense) are stripped unless the admin allows
  them *and* the person saving the ad has `unfiltered_html`.

## Members and review

Members are people with an account on this site who run their own ads.

- **Who's a member.** Anyone with the **Advertiser** role (added by the plugin), plus any roles
  ticked under **Ads → Settings → Members**. Editors and administrators are **reviewers**: they see
  and edit every ad, as before. Authors and Contributors no longer manage ads unless their role is
  ticked.
- **A simplified wp-admin.** Advertisers see only Dashboard, Media, Ads and Profile. The Ads list
  shows only their own ads, the Media Library only their own uploads. The ad editor leaves out the
  star rating and cloaked links (the site decides those); the Link tab takes a plain address.
- **New ads.** A member's button reads **Submit for Review**: the ad waits as Pending. The Ads menu
  shows how many are waiting, and reviewers get an email (to the address under **Ads → Settings →
  Members**, or the site's admin email).
- **Reviewing.** On a pending ad, the **Review** box has a note, **Approve** (it runs) and **Request
  changes** (it goes back to the member as a draft, with the note, and they get an email).
  Resubmitting clears the note.
- **Edits to a running ad.** A member can't change a running ad directly. Opening it (or **Make
  changes** in the list) gives them a copy to edit; the running ad keeps running as it is. When a
  reviewer clicks **Approve changes** on the copy, its content moves to the running ad and the copy
  goes away. The running ad's screen links to the copy while it waits.
- **Capabilities.** Ads have their own capabilities (`edit_adn_ads`, `publish_adn_ads`, ...),
  given at run time from what a user's roles already allow, so nothing is written to roles.

### Credits

Members hold credits (0.21.0), earn them (0.22.0) and spend them on their ads (0.23.0).

- **The ledger.** Every change is a row in its own table (`{prefix}adn_ledger`): who, how much,
  the balance after it, what kind of change, a note, who made it and when. Rows are never edited
  or deleted, so the history always adds up. The latest balance is also kept in user meta
  (`_adn_credits`) for showing it cheaply.
- **Never below zero.** Taking more than a member has is refused. On **Ads → Credits** an
  administrator can tick **Allow taking the balance below zero** to do it anyway; a negative
  balance can then only go up. Credits don't expire.
- **Ads → Credits** (administrators): give or take credits with a note the member sees, give
  every member the same amount, every member's balance with a total, and the full history or one
  member's. Automatic entries show "Automatic" as who made them.
- **What members see.** Their balance in the admin bar (on the site too), a **Your credits** box
  at the top of their Dashboard, and **Ads → Credits** with their balance and history.
- **The name.** "Credits" unless renamed under **Ads → Settings → Credits** ("points", "coins"...),
  with a word for one of them. Every screen uses the name.
- **Earning from activity** (amounts under **Ads → Settings → Credits**; 0 turns one off). Only
  members earn; editors and administrators don't.
  - **Becoming a member:** once, when someone gets the Advertiser role or a ticked role.
  - **Daily visit:** the first time a member is on the site or in wp-admin each day (site time).
  - **Approved comment:** Pulse Question answers included. Taken back if the comment is
    unapproved, marked spam, trashed or deleted.
  - **Published post:** the first time a member's post is published. Taken back if it's trashed.
  - **Daily limit:** the most visits, comments and posts together can earn one member in a day.
  - Taking back never takes a balance below zero.
- **Earning from ads on their posts** (needs tracking). An amount per 1,000 views and per click of
  ads on posts a member wrote, added up every hour (`adn_credits_hourly`) into one entry per
  member, with fractions of a credit carried over. Views by the post's author, and of the author's
  own ads, don't count. Counting starts when the setting is first used, not from old views.
- **Allowance.** Every member gets an amount every day, week, month, year or number of days, at
  the start of each period (midnight; the first day of the week; the 1st; 1 January). The first
  payment is at the start of the next period after the allowance is set or changed; a missed one
  is paid once. The settings show the next payment.
- **Give to everyone.** On **Ads → Credits**, give every member the same amount with one note.
- **Spending.** Members' ads pay a site-wide price per 1,000 views and per click (**Ads → Settings →
  Credits**). Ads by editors and administrators are free; with both prices at 0 members' ads are
  free too.
  - **Counting:** each view or click adds its price, in thousandths of a credit, to what the ad and
    the member owe (single SQL updates, so busy pages lose none).
  - **Billing:** every hour, each ad's whole credits owed become one ledger entry ("“Spring sale”:
    1,240 views, 3 clicks"), fractions carried over. A charge never takes a balance below zero;
    what can't be paid is let go.
  - **Pausing:** an ad isn't served while its member has nothing left (balance less what's owed),
    while it has spent its daily budget (until midnight) or its total budget, or, with prices set,
    while tracking is off ("Waiting for tracking"). It's checked every time ads are picked, so
    pausing and starting again are immediate. The Ads list shows why an ad is paused.
  - **Budgets:** members set a daily and a total budget per ad under **Ads → Credits → Ads and
    budgets** (administrators can for any member). Budgets aren't reviewed and apply at once.
  - **Emails:** once when a member's balance falls below the warning level, and once when their
    ads pause for lack of credits; each can come again after the balance goes back up.
  - **Sharing:** members' ads are left out of the ads feed shared with other sites.
- **For developers.** Add an entry from your own code:

  ```php
  use AdNetwork\Credits\Ledger;

  $id = Ledger::record( $user_id, 25, 'my_bonus', 'Welcome bonus' ); // WP_Error if refused.
  $balance = Ledger::balance( $user_id );
  ```

  Name your kind with the `adn_ledger_kinds` filter, and react to new entries with the
  `adn_ledger_recorded` action.

## The exchange

A site can run an exchange (0.24.0): members' own websites show members' ads and earn a share of
what the advertisers pay. The site that runs it is the **hub**; members' websites are **partners**.

- **On the hub:** **Ads → Settings → Exchange → Run an exchange on this site**, and the share
  partners earn (70% by default). It needs tracking: the hub counts every view and click itself.
- **Adding a website:** a member adds it under **Ads → Credits → Your sites in the exchange** and
  gets a key, shown once (only a hash is kept). Administrators can add and remove members' sites
  from the member's page there.
- **Joining:** on the partner site (Ad Network 0.24.0 or later), **Ads → Settings → Exchange**:
  the hub's address and the key. Saving sends the key to the hub once
  (`POST /wp-json/adn/v1/exchange/join`, key in `X-ADN-Key`); the hub checks it and that the
  partner's address matches the one the key was made for.
- **Which ads:** members' ads marked **Also show** under Ads → Credits → Ads and budgets. They pay
  the same prices on partner sites, from the same budgets, and pause the same way. Not shown on
  partners: a site owner's own ads (on their own site), HTML ads with third-party code, and ads
  limited by "Only show on" targeting (that's about the hub's pages; phones-or-desktops still
  applies). Ads by editors and administrators aren't in the exchange.
- **Showing:** the partner's loader asks the hub (`POST /wp-json/adn/v1/exchange/serve`, by size
  only) for spots the partner has no ad for, and, with **Exchange ads in N% of spots**, for that
  share of spots first; a spot either side leaves empty asks the other. The hub only answers
  browsers on the partner's own address (their `Origin`), records each serve as placement `x:{site}`,
  and the ad reports its view and click to the hub. Partners count and store nothing.
- **Paying:** each view or click of an exchange ad charges the advertiser as usual and adds the
  partner's share (in thousandths of a credit, rounded down) to what its site is owed. Every hour
  each site's whole credits become one entry in its member's history ("My blog: 1,240 views, 3
  clicks"), fractions carried over. Removing a site pays what it's owed first.

## Placing ads

**Block editor:** add the **Ad Spot** block (Widgets) and choose a placement, or a category, a
size and the phone size, in the block settings. The editor shows a labelled placeholder; the ad appears on the
site.

**Shortcode** (posts, Etch, widgets, any builder that renders shortcodes):

```
[adn_slot category="hero"]                          any ad in "hero", any size
[adn_slot category="hero" size="leaderboard"]       "hero" ads that are 728×90
[adn_slot category="hero" size="leaderboard" mobile="mobile_banner"]
[adn_slot size="medium_rectangle"]                  any 300×250 ad
[adn_slot size="half_page" mobile="none"]           hidden on phones
[adn_slot placement="sidebar"]                      use a placement's settings
[adn_slot placement="homepage-hero"]                a custom placement
[adn_slot size="hero-banner"]                       a custom size
```

**Theme templates:**

```php
<?php adn_slot( array( 'category' => 'hero' ) ); ?>
<?php adn_slot( 'sidebar' ); ?>
```

There's also an **Ad Slot** widget with the same choices, including the placement. Spots added to the page after load can
be filled with `window.adnLoad()`.

**Sticky bar and popup:** two built-in placements in **Ads → Settings → Placements**, off until
turned on, each with a category and desktop and phone sizes like the others.

- **Sticky bar:** pinned to the bottom or top of the screen (below the admin bar). The page gets
  padding so the bar doesn't cover it.
- **Popup:** in the middle of the screen over a dimmed page. It opens after N seconds or once the
  visitor scrolls N% down; a page too short to scroll counts as scrolled. Its ad is only asked for
  when it opens, and never repeats an ad already on the page.
- **Closing:** both have a close button; the popup also closes with Escape or a click on the dimmed
  page. Each has **Once closed, stays closed for**: this page only, the rest of the visit
  (sessionStorage), a day or a week (localStorage `adnClosed`). A closed one isn't asked for again
  until then.
- **When there's no ad:** neither shows if there's no ad for it (on phones, that includes a phone
  size of "Hide on phones").
- **Where they show:** they're automatic placements, so a post set to "Only ad spots placed on this
  page" or "No ads" doesn't get them.

**Etch:** use the shortcode in a Shortcode/Code element. Etch also passes the Ad Spot block
through to the front end when a page has one, but shows it only as a placeholder in its own
editor. A native Etch element will follow once Etch offers plugins a way to add one.

## Content sources

### Make your own (no code)

**Ads → Settings → Content sources → Your content sources**: add a row with

- **Name**, e.g. *Home posts* (its key, `home-posts`, is shown after saving).
- **Pick from:** a post type (Posts, Pages, Questions...), then *the items themselves* or
  *their comments*.
- **Only in** (posts): a taxonomy and term slugs, comma-separated (e.g. Categories: `news, tips`).
- **Newest by** (posts): published date, last updated, or a date in a custom field
  (`2026-12-04`, `20261204` or a Unix time; posts without it use their published date).

Save, and the source gets its own pool, half-life and order under **How each source picks**.
Then:

```
adn_random = home-posts                          in an Etch WP Query loop (or any WP_Query)
[adn_slot source="home-posts" count="3" look="cards"]   a list in one of the built-in looks
```

**Looks** (`look=`, or *Look* in the Ad Spot block): `links` (default), `cards` (featured image,
title and date in a grid) or `excerpts` (title, date and excerpt). They inherit the theme's fonts
and colours; the markup uses `adn-posts`, `adn-post`, `adn-post__title`, `adn-post__image`,
`adn-post__date` and `adn-post__excerpt` classes for further styling. Comment sources have one
look. In the **Ad Spot** block choose *Show → A content source*, then the source, how many and
the look.

In a loop, the loop's own filters and `posts_per_page` still apply on top of the source's.
`adn_random = true` uses the built-in **Random posts** source; a name that isn't a source
falls back to it too. A loop can change the settings for itself:

| Argument | Value |
| --- | --- |
| `adn_pool` | how many of the newest to pick from (`0` = all) |
| `adn_half_life` | days for the chance to halve (`0` = all equal) |
| `adn_order` | `random` or `newest` |

### Ads in the lists

Each source can mix in ads: under **How each source picks**, set *Mix in ads: one after every N
items, from [category] in [size]* (0 = no ads). The ad goes into the list as an item of its own
(`<li class="adn-list-ad">`), never after the last item, and is filled in the browser like any
other spot, so cached pages still rotate ads, and an ad already on the page isn't repeated. It
works on any source's list, including Pulse Question's: Ad Network adds it to the first `<ul>`
or `<ol>` of the list's HTML.

A spot can set its own: `[adn_slot source="home-posts" ads_every="4" ads_category="in-list"
ads_size="medium_rectangle"]`, or `ads_every="0"` for none. In the **Ad Spot** block, *Ads in the
list* offers *As set for the source*, *No ads in this list* or *Choose here*. Loops (Etch, Query
Loop) don't get list ads.

### From a plugin (code)

The full guide, with a complete example plugin, is in
[docs/content-sources.md](docs/content-sources.md).


A content source is a list another plugin builds on each page view, such as Pulse Question's
recent answers and past questions. Ad Network picks items from it at random, weighted toward
recent ones, and shows them in a spot. Nothing is stored as an ad, and no ad label or tracking is
added.

```php
add_action( 'adn_register_sources', function () {
	adn_register_source( 'acme/recent-posts', array(
		'label'    => 'Recent posts (Acme)',
		'items'    => fn ( int $pool, array $args ): array => ..., // Newest first: list of array( 'id' => 12, 'time' => 1765000000 ). $pool 0 = all.
		'render'   => fn ( array $ids, array $args ): string => ..., // The whole list for the picked IDs, in the order given.
		'args'     => fn ( array $raw ): array => ...,               // Optional: clean the args a page passes.
		'type'     => 'posts',                                        // Optional: the IDs are posts, so adn_random = acme/recent-posts works in a loop.
		'defaults' => array( 'pool' => 50, 'half_life' => 7, 'order' => 'random' ), // Optional. order: random or newest.
	) );
} );

echo adn_source_spot( 'acme/recent-posts', 6, $args );  // '' when ads are off
```

or `[adn_slot source="acme/recent-posts" count="6"]`. To build the markup yourself, for example in
a page builder's loop, get just the picked IDs (in the order to show them) with
`adn_source_pick( 'acme/recent-posts', 6, $args )` (0.5.1+). That pick happens on the server
only, so a cached page keeps it.

- **Settings:** Ads → Settings → Content sources has, per source, "pick from the newest N items"
  (or all of them) and a half-life in days: an item that many days old is half as likely to be
  picked as a new one. 0 gives every item the same chance.
- **Order:** the picked items are shown in random order (default), or newest first, set per
  source under Content sources.
- **Picking:** weighted sampling without repeats (Efraimidis–Spirakis), then a fair shuffle.
- **Caches:** the server puts its pick in the page (good for search engines and visitors without
  JavaScript). If the page is more than a minute old when it loads (it came from a cache), the
  browser asks `/wp-json/adn/v1/serve` for a fresh pick; if that fails, the first pick stays.

### Random posts in a loop

**Block editor:** select a **Query Loop** block and, in its settings, open **Random pick (Ad
Network)**, turn on **Show a random pick** and choose a content source. The loop keeps its own
design, filters and number of posts; the page links go, since a random pick has no pages. The
editor preview still shows the newest posts. Loops set to use the page's own query (archives,
search) aren't randomised.

**Etch and code:**

Add `adn_random` to any post query and it returns a random pick of the posts it would have
found, newer ones more likely:

```php
new WP_Query( array( 'posts_per_page' => 3, 'adn_random' => true ) );
```

In an **Etch** WP Query loop, add the argument `adn_random` with the value `true`. The loop's
other arguments still decide which posts can come up (post type, category, tag, author...), and
`posts_per_page` how many. Settings are under **Ads → Settings → Content sources → Random posts**
(defaults: the newest 30, half-life 30 days, random order). The pick is made when the page is built,
so a cached page keeps its pick until the cache refreshes. `[adn_slot source="adn/posts" count="3"]`
shows the same kind of pick as a plain list of links (`post_type` and `category` args allowed).

## Sharing ads between sites

**Ads → Share & import** (administrators), built on WP Foundation's settings page: a **Share** tab and an **Import** tab. Connected sites are saved in its option, `adn_share`.

- **Share.** Make a key for each site you share with (it's shown once; only a hash is kept) and
  give that site your address and the key. **Revoke** stops one site without touching the others;
  the table shows when each key was last used. **Download ads file** saves every ready, published
  ad, with its image files inside, as JSON.
- **Import.** From an ads file, or from another site's address and key. Image files are copied
  into the media library (reused if already copied), missing categories are made by slug, and a
  size this site doesn't have is matched by width and height or added as a custom size, then
  turned on. New ads are published, or saved as drafts to look over first. Each imported ad
  remembers where it came from (`_adn_import_uid`), so importing again updates it instead of adding
  a copy; edits made here to an imported ad are overwritten by the next import.
- **HTML ads with scripts** come in as written only if this site allows third-party ad code and
  you can post unfiltered HTML. Otherwise their code is cleaned, and the import says so.
- **Links.** Clicks go where they go on the sharing site (cloaked links included). Tracking data
  isn't shared.

### Connected sites

**Ads → Share & import → Connected sites** keeps a copy of another site's ads, up to date. Enter
its address and the key it made for this site, and save: its ads are copied straight away, and
its categories are listed so you can take **all of them** or **only some**.

- **Syncing.** Every 15 minutes (WP-Cron, `adn_sync_connections`), when a connection is saved, and
  with **Sync now** / **Sync all now**. New ads are added and published, changed ones updated, and
  ones the other site removed (or that are no longer in a chosen category) deleted. Ads that
  haven't changed are skipped (`_adn_import_hash`). Images are copied once and deleted when no
  synced ad uses them.
- **Mixing.** Synced ads are ordinary ads here, in the categories with the same slugs (made if
  missing), so they take turns with this site's ads by rating. The Ads list marks them
  **From {site}**, and their edit screen says where they come from.
- **Local changes.** Pausing a synced ad (Draft) sticks. Edits made here last until the other site
  changes the ad. Disconnecting a site deletes its ads here.
- **Errors.** If a site can't be reached or refuses the key, its ads stay as they were and the tab
  shows the error with the time of the last good sync.
- **Loops.** A site's feed leaves out the ads it syncs from others (`_adn_connection`), and an
  import skips ads that came from the importing site, so two sites can connect both ways.
- **Scripts.** HTML ads keep scripts only if this site allows third-party ad code and whoever saved
  the connection can post unfiltered HTML.

Status (last sync, the other site's categories) is kept in the `adn_share_status` option.

The feed is `GET /wp-json/adn/v1/feed` (or `/?rest_route=/adn/v1/feed`) with the key in an
`X-ADN-Key` header or `Authorization: Bearer <key>`; without a valid key it answers 401. The
format:

```json
{
  "format": "ad-network/ads", "version": 1,
  "site": { "name": "Example", "url": "https://example.com/" }, "generated": "2026-12-05T10:00:00+00:00",
  "categories": [ { "slug": "hero", "name": "Hero" } ],
  "ads": [ {
    "uid": "example.com:42", "title": "Spring sale", "type": "image",
    "size": { "key": "medium_rectangle", "label": "Medium Rectangle", "width": 300, "height": 250, "format": "rectangle" },
    "image": { "url": "https://example.com/wp-content/uploads/sale.png", "alt": "", "name": "sale.png" },
    "url": "https://shop.example/sale", "rating": 4, "categories": [ "hero" ],
    "third_party": false, "modified": "2026-12-01T09:00:00+00:00"
  } ]
}
```

Since 0.13.0 each ad also has `sizes`, a list of `{ id, size, type, third_party, image | html }`, one
per version (`id` keeps a synced copy's version ids from one sync to the next); the ad's own `size`, `type`, `image`/`html` and `third_party` repeat its first size, so
sites on 0.11 and 0.12 import that one. HTML sizes carry `html` in place of `image`; the ads file adds `image.data` (base64, images up to 5 MB).
Requests to another site go through `wp_safe_remote_get`, which refuses private network addresses;
on a `local` or `development` site (or with the `adn_share_allow_local` filter) they're allowed, so
two local test sites can share.

## Optional features (off in 0.4.0)

The first release is deliberately simple. Tracking and stats, the To-do Hub integration and
Affiliate Link Cloaker links are built, but switched off. A developer can turn them on in
`wp-config.php`:

```php
define( 'ADN_FEATURES', 'tracking,stats,todo,link_cloaker' );
```

or with the `adn_features` filter in a must-use plugin. `stats` needs `tracking`. Turning
`tracking` on later needs the plugin to be deactivated and activated again, so its tables are
created.

### Tracking and stats (`tracking`, `stats`)

- The server logs a *serve* when it hands out an ad, together with a signed token. The browser
  reports a *view* (half the ad on screen for one second) and a *click* with that token. Each
  served ad counts at most one view and one click. Bots and editors are left out by default, and
  IPs are never stored.
- **Ads → Stats** shows served, viewed, clicks and CTR for a date range, per ad, per placement and
  per page, with a daily chart and CSV export. Each ad has a **Stats** link and a Performance box.
- An hourly cron job rolls raw events up into the `adn_daily` table. Raw events are deleted after
  **Keep detailed events for** (90 days by default, minimum 7). Daily totals are kept forever.

### To-do Hub (`todo`)

With [To-do Hub](https://github.com/bignall/todo-hub) active, Ad Network adds **Fix ad "title"**
tasks for published ads that won't show, and **Add ads for N empty ad slots** when a placement
has no ad of its size. They're marked done when fixed. Checked on save, when settings change, and
daily.

### Affiliate Link Cloaker (`link_cloaker`)

With [Offer Link Cloaker](https://github.com/bignall/offer-link-cloaker) active, ads can pick one
of its links. Clicks go through the cloaked URL with the sub-ID `adn-{ad ID}`, so the cloaker's
click log shows which ad sent each click. HTML ads can use `{{url}}` for that link, or
`[alc_link]` shortcodes.

## Development

```bash
composer install     # also prefixes WP Foundation into vendor-prefixed/ with Strauss
composer test
bin/build-zip.sh     # installable zip in dist/
```

Pushing a tag such as `v0.4.0` that matches the `Version:` header builds the zip and publishes a
GitHub release with it attached. Notes come from `release-notes/<tag>.md`.

## Hooks

| Hook | Type | Purpose |
| --- | --- | --- |
| `adn_register_sources` | action | Register content sources with `adn_register_source()` |
| `adn_features` | filter | Turn on optional features (must-use plugin) |
| `adn_sizes` | filter | Add or change sizes |
| `adn_placements` | filter | Add placements |
| `adn_show_ads` | filter | Turn ads off for a request |
| `adn_should_track` | filter | Skip tracking for a request (tracking feature) |
| `adn_ad_html` | filter | Change an ad's markup before it is served (`$html, $ad_id, $size, $version`) |
| `adn_share_allow_local` | filter | Allow importing from addresses on private networks (on for local/development sites) |
| `adn_event_recorded` | action | A new view or click was recorded (`$ad_id, $event, $serve_id`) |
| `adn_ledger_kinds` | filter | Labels of credit ledger entry kinds (`kind => label`) |
| `adn_ledger_recorded` | action | A credit ledger entry was saved (`$row`: id, user_id, amount, balance, kind, ref_id, note, by_user, created_at) |
