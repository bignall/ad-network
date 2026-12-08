# Moving credits and the exchange into an add-on (plan)

Status: built, 2026-12-07 (Ad Network 0.25.0 and Ad Network Credits 1.0.0). Decisions: the add-on
is called **Ad Network Credits** (slug `ad-network-credits`), members and review stay in Ad
Network, the add-on has its own settings page, and members' ads run free without it.

**Update, 0.26.0 / add-on 1.1.0:** showing ads from an exchange (the partner side: joining, leaving,
the share of spots) moved back into Ad Network, so partner sites need no add-on. The add-on only
runs exchanges.

Where the build differs from the first draft, this file has been updated: there is one remote ad
server in the loader (`remote`), not a list, and no `adn_settings_tabs` hook, because the add-on
has its own page.

## Why

Credits (0.21.0 to 0.23.0) and the exchange (0.24.0) added about 2,900 lines to Ad Network: a new
admin page, two Settings tabs, two database tables, an hourly job and part of the ad loader. Most
sites only want to run their own ads and never need any of it. Moving it into an add-on keeps Ad
Network simpler. Sites that want members trading credits install both plugins.

## What stays in Ad Network

- **Members and the review queue (0.20.0).** The Advertiser role and approving members' ads are
  useful without credits, for example for guest advertisers or a team. The add-on builds on them.
- **Tracking and stats.** The add-on needs them, but they are core features.
- **Sharing and connected sites (0.11.0 to 0.12.0).** These are separate from the exchange and
  stay.

## Part 1: taking it out of Ad Network (0.25.0)

### Files that move to the add-on

| File | Lines | What it is |
| --- | --- | --- |
| `src/Credits/Credits.php` | 156 | The credits name, admin bar and dashboard widget |
| `src/Credits/Ledger.php`, `LedgerTable.php` | 314 | The ledger table, balances and history |
| `src/Credits/Earning.php` | 371 | Earning from activity and from ads on members' posts; the hourly job |
| `src/Credits/Allowance.php` | 146 | The allowance |
| `src/Credits/Spending.php` | 454 | Prices, budgets, pausing and emails |
| `src/Exchange/Hub.php`, `Partner.php`, `Sites.php`, `SitesTable.php` | 694 | The exchange |
| `src/Admin/CreditsPage.php` | 728 | Ads → Credits |
| `tests/Unit/LedgerTest.php`, `EarningTest.php`, `SpendingTest.php`, `ExchangeTest.php` | | Their tests |

### Changes to the files that stay

| File | Change |
| --- | --- |
| `src/App.php` | Remove the five `Credits\…::init()` / `Exchange\Hub::init()` calls and `Admin\CreditsPage::init()`. |
| `src/Bootstrap.php` | Stop registering the `adn_ledger` and `adn_exchange_sites` tables and the `adn_credits_hourly` cron. **Don't drop the tables**: the add-on takes them over. |
| `src/Settings.php` | Remove the 20 keys `credit_name` … `exchange_leave` from the defaults and from `sanitize()`, including the call to `Partner::join`. Before the keys are dropped, copy them once into a separate option (`adn_credits_carryover`) so the add-on can pick them up later (see "Keeping existing data"). |
| `src/Admin/SettingsPage.php` | Remove the Credits and Exchange tabs (`creditsTab`, `exchangeTab`, about 190 lines). |
| `src/Rest.php` | Replace `Credits\Spending::affordable( $ads )` with the new `adn_servable_ads` filter. |
| `src/Sharing/Feed.php` | Replace the "not members' ads" line with the new `adn_feed_ad_ids` filter. |
| `src/Serving/Frontend.php` | Replace the `Exchange\Partner::config()` lines with the new `adn_frontend_config` filter. |
| `assets/frontend.js` | Turn the exchange code into a general **remote source**: one extra ad server in `adnConfig.remote` (`url`, `params` sent with each request, `mix`), with the same mix and fallback rules as now. The name "exchange" goes from the loader, and so does the `data-adn-exchange` attribute (it becomes `data-adn-remote`). Reporting views and clicks to the server that served the ad is already general and stays. |
| `assets/admin.css` | Move the credits styles (about 27 rules) to the add-on. |
| `README.md`, `readme.txt` | Move the "Credits" and "The exchange" sections into the add-on's README. In the roadmap, mark 4.2 to 4.5 as "moved to Ad Network Credits (0.25.0)", and move phase 5 (buying credits) to the add-on's roadmap. |

### New hooks Ad Network offers

All of these get listed in the README's Hooks table.

| Hook | Type | Used for |
| --- | --- | --- |
| `adn_servable_ads` | filter `( $ads, $context )` | Leaving out members' ads that can't pay, in `Rest::serve` after targeting |
| `adn_feed_ad_ids` | filter `( $ids )` | Keeping members' ads out of the sharing feed |
| `adn_frontend_config` | filter `( $config )` | Adding `remote` (the exchange) to `adnConfig` |
| `adn_ready` | action | Already there (WP Foundation): the add-on starts after Ad Network |
| `adn_event_recorded` | action | Already there: charging for views and clicks, and partners' shares |

The add-on also calls these Ad Network classes directly, so they become a **public API**. Each
gets an `@api` tag, and changing them later means a major version bump:

- **The exchange hub uses:** `Ads::servable()`, `Ads::isThirdParty()`, `Serving\Selector`,
  `Serving\Renderer::render()`, `Rest::underCaps()`, `Rest::NAMESPACE`, `Caps`, `Sizes`,
  `Schedule`, `Targeting`, `Tracking\Events::recordServe()` / `table()` / `VIEW` / `CLICK`, and
  `Tracking\Tokens::issue()`.
- **Everything else uses:** `Members` (`isMember`, `userIds`, `ROLE`, `extraRoles`), `Features`,
  `Settings::get()` and `Admin\SettingsPage::url()`.

**Settings page.** WP Foundation ties a Settings page to one option, and the add-on keeps its own,
so it has its own page: **Ads → Credits Settings** (named after what credits are called), with
the tabs Credits (name, earning, spending, allowance, uninstall) and Exchange.

### What changes for a site with only Ad Network 0.25.0

- Members can still submit ads, and their ads still go through review.
- Members' ads run **free**, as they did before 0.23.0, because nothing charges for them.
- Members' ads are shared in the feed again.
- The Credits page, the Exchange tab, the admin bar balance and the dashboard widget are gone.
- Old credits data stays in the database. If credits data exists and the add-on isn't active, an
  admin notice says: "Credits and the exchange have moved to the Ad Network Credits add-on.
  Install it to keep using them. Nothing has been deleted."

### Keeping existing data

The add-on keeps every name Ad Network 0.21.0 to 0.24.0 used, so nothing needs converting:

- **Tables:** `{prefix}adn_ledger` and `{prefix}adn_exchange_sites`.
- **Options:** `adn_allowance_next` and `adn_exchange_partner`.
- **User meta:** `_adn_credits`, `_adn_owed`, the earning markers, and so on.
- **Ad meta:** `_adn_exchange`, `_adn_budget_*`, `_adn_owed*` and `_adn_spent*`.
- **Cron hooks:** `adn_credits_hourly` and `adn_credits_notify`.
- **REST routes:** `/adn/v1/exchange/join` and `/adn/v1/exchange/serve`. Partner sites that joined
  under 0.24.0 keep working without joining again.

**Settings** are the one thing that moves. The add-on reads them from its own option,
`adn_credits_settings`. When it's activated, it fills that option from `adn_credits_carryover`,
or straight from `adn_settings` if Ad Network hasn't been upgraded yet. This works whichever
plugin is installed or upgraded first.

## Part 2: the add-on, Ad Network Credits (1.0.0)

### Basics

- **Code:** a new repo, `bignall/ad-network-credits`. It's set up like Ad Network:
  - PHP 8.1, WP Foundation prefixed with Strauss (`AdNetworkCredits\Vendor\…`), namespace
    `AdNetworkCredits`, text domain `ad-network-credits`.
  - PHPUnit with Brain Monkey for tests.
  - The same tag-to-release GitHub workflow.
- **Requires Ad Network 0.25.0 or later.** It declares `Requires Plugins: ad-network`, and also
  checks for itself when it loads. If Ad Network is missing or too old, it shows a notice and does
  nothing else.
- **Tracking.** Spending and the exchange need Ad Network's tracking. Until tracking is on, the
  add-on's pages say so ("Waiting for tracking"), as Ad Network does now.

### Structure

```
ad-network-credits.php     header, version, Bootstrap
src/
  Bootstrap.php            WP Foundation plugin: tables, hourly cron, activation (settings carry-over)
  App.php                  checks Ad Network, then runs init()
  Settings.php             option adn_credits_settings: the 20 keys moved from adn_settings
  Credits/                 Credits, Ledger, LedgerTable, Earning, Allowance, Spending (moved as they are)
  Exchange/                Hub, Partner, Sites, SitesTable (moved as they are)
  Admin/CreditsPage.php    Ads → Credits (moved)
  Admin/SettingsPage.php   Ads → Credits Settings: tabs Credits, Exchange
  Hooks.php                connects to Ad Network: adn_servable_ads, adn_feed_ad_ids,
                           adn_frontend_config (remote), adn_event_recorded
  Tasks/SetupTask.php      settings carry-over on activation; cleanup on uninstall (opt-in)
assets/admin.css           the credits styles
tests/Unit/                LedgerTest, EarningTest, SpendingTest, ExchangeTest (+ a carry-over test)
```

Most of the moved code only needs a new namespace, with `Settings::get` pointed at the add-on's
own option. The hourly job (`Earning::hourly`: allowance, ads on members' posts, billing, and
paying partner sites) moves over unchanged.

### Releases

1. **1.0.0: the same features, moved.** The add-on behaves exactly as 0.24.0 did. It is released
   together with Ad Network 0.25.0.
2. **1.1.0: the two exchange questions from the pulsequestion.com test**, if you want them:
   - showing a member's own ads on their own partner site (no charge, no share);
   - letting "any size" spots take exchange ads.
3. **Later:** buying credits and placements (old roadmap phase 5).

## Order of work

1. **Ad Network 0.25.0, branch `feature/credits-addon-hooks`:**
   - Add the hooks.
   - Make the loader's remote source general.
   - Add the settings carry-over and the "moved" notice.
   - Remove the credits and exchange code, tabs and styles.
   - Update the README and roadmap.
   - Tests pass without the moved tests.
2. **Ad Network Credits 1.0.0, new repo:**
   - Move the code over and add the connections to Ad Network.
   - Move the tests and add a carry-over test.
   - Add a README with the Credits and Exchange docs.
3. **Test on the dev site:**
   1. With 0.24.0 installed, create balances, history, budgets, a partner site and settings.
   2. Upgrade to 0.25.0 alone. Check:
      - ads still serve, with members' ads free;
      - the notice shows;
      - no data is lost.
   3. Add the add-on. Check that balances, history, settings and budgets are back, and that
      charging and partner payouts still run hourly.
   4. Install in the other order (add-on first while still on 0.24.0, then upgrade Ad Network).
      Check the same things.
   5. Check that a partner site still on Ad Network 0.24.0 keeps getting ads from a hub running
      0.25.0 with the add-on.
4. **Release both together:** each through its own PR, after your "Merge and release". Then
   update rosinabignall.com and pulsequestion.com: install the add-on on both, then upgrade Ad
   Network.
