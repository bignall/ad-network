# Ad Network Bridge: add-on spec (draft)

Status: draft, 2026-12-07; updated 2026-12-10 (Pulse Question templates first). The Pulse Question part is built in ~/ad-network-bridge (0.1.0, not released yet). Waiting on the PickShelf name being confirmed on wordpress.org before
any code goes in under that name.

## Purpose

A free add-on that turns content from other plugins into Ad Network ads. The first two
integrations are PickShelf items and Pulse Question questions. Because it is one plugin,
integrations for other plugins can be added later through updates to it, without submitting a
new plugin to wordpress.org each time.

## Requirements and structure

- **Ad Network is required.** The Bridge does nothing without it, and it reuses Ad Network's
  own code wherever it can: ad storage (`adn_ad`, `_adn_sizes`), sizes (`Sizes::all()`),
  categories, review, sharing and the exchange, content sources and link cloaking.
- **Each integration switches on by itself** when its plugin is active: PickShelf
  (`pickshelf_item`) and Pulse Question (`pulse_question`). If neither is active, the Bridge shows
  a notice saying which plugins it works with.
- **Integrations share one core** that does the work: finding candidate images, matching them
  to sizes, resizing and cropping them, creating and syncing ads, and the edit-screen tab. Each
  integration only says:
  - which post type it covers
  - where that post's images come from
  - where its ad links by default, and what other link choices there are
  - what goes into its HTML template placeholders (phase 2)
- Other plugins can add their own integration with a filter (for example
  `adn_bridge_integrations`), the same way they register content sources.

## The "Ads" tab on the edit screen

Each covered post type gets an **Ads** tab (or meta box) on its edit screen. It shows:

- The ad for this item, if there is one, with a link to edit it in Ad Network, its status
  (published, draft, waiting for review) and its versions (one per size).
- The item's candidate images, each with a tick box and marked with the ad size it matches or
  could be cropped to, or "no size fits". Only ticked images are used. Images that fit are
  ticked by default; images that don't fit can't be ticked.
- A **Make ad** button (or **Remake ad** once there is one).
- A **Keep ad in step with images** checkbox (see Syncing). When it hasn't been set for this
  item, it uses the site-wide default.
- An **Update ad now** button, for syncing once without turning on automatic syncing.
- Phase 2: an HTML template choice and a preview.

## One item, one ad

Each item gets **one** Ad Network ad, with one version for each image that fits a size. This
fits how Ad Network already stores ads: one ad, many versions in `_adn_sizes`, each with its
own `id` and `image_id`. That way an item's ad has one link, one rating, one set of categories
and one budget, and spots of any size can find a version that fits.

The ad keeps a reference to its source, for example `_adn_bridge_source = pickshelf_item:123`,
and the item keeps a reference to its ad, so either one can be found from the other.

## Making an ad (phase 1: images)

When **Make ad** is clicked:

1. Gather the item's images: its featured image ("Item photo") and the images attached to it.
   Images in the description are **not** used. Each image is counted once, by attachment ID.
   Only the ones ticked on the Ads tab go on.
2. Match each image to the site's **turned-on** ad sizes (`Sizes::all()` filtered to the ones
   enabled):
   - **Exact match:** the image is exactly the right width and height. It is used as it is.
   - **Resize or crop:** the image is larger, and the same shape or close to it. A resized or
     cropped copy is made. *How this works is still to be decided; see open questions.*
   - **No fit:** the image is too small, or too far from any size's shape. It is shown on the
     tab as not used.
3. Create an `adn_ad` with one image version for each match. Each version uses the image's alt
   text, or the item's title if the image has none.
4. Set the ad's link (see Links), title (the item's title) and rating (Ad Network's default).
5. Set the ad's categories (see Ad categories).
6. Making the ad happens **once**. Later changes to the item don't change the ad, unless
   syncing is on or the user clicks **Update ad now** or **Remake ad**.

If nothing fits, no ad is made and the tab says why.

A bulk action on the item list screen, **Make ads**, runs the same steps for the items selected,
skipping items that already have an ad.

## Syncing when images change

The ad only changes when the user has asked for it, in one of three ways:

- **Site-wide setting:** "Keep ads in step with their item's images" (off by default).
- **Per item:** the checkbox on the item's Ads tab, which overrides the site-wide setting.
- **By hand:** the **Update ad now** button.

When syncing runs, on the item's save if it is on, or when the button is clicked:

- An image that was **removed** from the item: delete the ad version that uses it, and any
  resized copy that only that version used.
- A **new** image that fits a size: add a version for it. New images are ticked by default, so
  this happens unless the user unticks it.
- An image the user **unticked**: delete its version, as if it had been removed.
- An image that is still there: leave its version alone, so its view and click counts carry
  on.
- If no versions would be left: make the ad a draft (paused) instead of deleting it, and say so
  on the tab.

Versions the user added to the ad by hand in Ad Network, ones not made from an item image, are
never touched by syncing.

## Ad categories

A new ad is put in these Ad Network categories (`adn_category`):

- **The integration's own category:** "Picks" for PickShelf items. It is created the first time
  it is needed.
- **The item's categories:** an Ad Network category with the same name for each of the item's
  categories (`pickshelf_category`). Each one is created if it doesn't exist yet.

On the Ads tab the user can untick any of these and add other Ad Network categories, including
ones that are only for ads. These choices belong to the ad. Syncing images doesn't change them.

## Deleting an item

An item's ad links back to the item, so the ad can't outlive it:

- **Item moved to the trash:** its ad is moved to the trash too, so that restoring the item can
  restore the ad.
- **Item deleted permanently** (or the trash emptied): its ad is deleted permanently, along with
  any resized copies of images made only for it.

## Links

**PickShelf items**

- **Default:** link to the item's page on the site.
- **Option:** when the item has exactly **one** store link (`_pickshelf_links`), link straight to
  it, through Ad Network's link cloaking where that is turned on. If the item has more than one
  store link, or none, it falls back to the item page.
- This is a **site-wide setting** that each item's Ads tab can override.

**Pulse Question questions**

- Link to the question's page (the rolling ad links to whichever question is today's).
- Question ads are HTML ads built from templates (see below), not image ads.
- *Later:* answering the question right inside the ad (see Future).

## Settings

The Bridge has its **own settings page**, with tabs, so there is room for more settings as
integrations are added. It appears in Ad Network's Ads menu (Ads → Bridge). Tabs to start with:
General, PickShelf and Pulse Question, each integration's tab shown only when its plugin is
active.

- Which integrations are on (each one is only offered when its plugin is active).
- Keep ads in step with images (default off).
- For PickShelf: link to a single store directly (default off).
- The status of new ads: published or draft (default draft, so the user checks each ad first).
- Resize and crop rules (once they are decided).

## Members and review

When a member with the Advertiser role makes an ad from an item, it goes through Ad Network's
usual review, and its credits, budgets and exchange opt-in work the same as any member's ad.
Ads made by editors and administrators are free, as in Ad Network today.

## Sharing to other sites

There is nothing new to build for sharing. Bridge ads are ordinary Ad Network ads, so they
travel through the existing site-to-site sharing and the members exchange. Note that the ad's
link must be a full URL, which it already is, because the item page and the store link both
point back to the source site.

## HTML ads from templates (Pulse Question first)

Decided 2026-12-10: the Pulse Question integration and HTML templates come **first**, before
PickShelf (which still waits on its name). Questions now have a featured image and short text
(Pulse Question 0.11.0+), so templates can use them.

**Templates**

- A template is HTML with `{tokens}`. There is one default template per ad format (banner,
  rectangle, vertical); each one adapts to the sizes in its format, and the user can edit them on
  the Bridge's settings page (Pulse Question tab), with a live preview at each size.
- Tokens are filled in when the ad is **built**, not when it is served, so the stored HTML is
  complete and travels unchanged through sharing and the exchange. Ad Network's own `{{url}}`
  (the tracked click link) is left in place for it to fill when serving.
- Values are escaped as they go in. Templates use inline styles and a scoped `<style>` only where
  Ad Network allows it, so they survive `wp_kses_post` for members.
- Pulse Question tokens: `{question}`, `{short}` (short text), `{image}` (URL, empty if none),
  `{answers}` (count, as "3 answers"), `{category}`, `{site}`, `{date}`, `{link}`. A block such as
  `{if image}…{/if}` lets one template work with or without an image.

**Which ads are made (both, decided 2026-12-10)**

- **One ad per question,** made automatically when the question goes live (at the daily
  publish time), linking to the question page. A bulk **Make ads** action on the question list
  covers past questions.
- **A rolling "Today's question" ad:** one ad whose versions are rebuilt each day for the new
  question. It keeps its id, so its views and clicks carry on from day to day.
- A site-wide setting turns each of these on or off.

**Source line**

- Every template ends with a small line in a light font saying where the ad comes from, since a
  shared ad can show on other sites.
- Its wording is a setting on the Bridge's settings page, with a `{site}` token for the source
  site's name or domain (for Pulse Question, "PulseQuestion.com"). Default:
  "From {site} · answer it there". Each integration can have its own wording.
- Where there isn't room for the whole line (ads under 300px wide and the smaller banners) only
  `{site}` is shown. The 320×50 banner has no room at all, so it carries it as the link's title
  (shown on hover).
- The line is written into the HTML when the ad is built, so it travels with the ad unchanged.

**Keeping ads up to date (decided 2026-12-10)**

- When a question is edited, or a template is changed, the ads made from it are **rebuilt in
  place**: each version keeps its `id`, so its view and click counts carry on.
- Versions added by hand in Ad Network are never touched.

PickShelf HTML ads use the same templates later: `{title}`, `{excerpt}`, `{image}`, `{store}`.
PickShelf items have no price, so there is no price token.

## Future

- **Answering in the ad (Pulse Question):** the ad shows the question with its answer form and
  posts the answer without leaving the page. This needs Pulse Question's answer endpoint to
  work from an ad spot, and on partner sites across domains, so it is its own project.
- More integrations through the same filter.

## Open questions

1. **Resize and crop** (to talk through): how close in shape does an image need to be? Should the
   crop be centred, or should the user choose a focal point? Should the user approve each crop
   before it's used? Can an image be enlarged, or only shrunk? Should the resized copies be
   stored as new media library items or as extra image sizes on the original attachment?

## Decided

- 2026-12-10: Templates and the Pulse Question integration live in the Bridge and come before
  PickShelf. Both kinds of question ad (one per question, plus a rolling today's-question ad).
  Ads are rebuilt in place when a question or template changes. Every ad carries a small source
  line whose wording is a setting.

- 2026-12-07: Question ads wait for phase 2. Until then they are made by hand only.
  (Superseded 2026-12-10: question ads and templates come first.)
- 2026-12-07: Ad categories are "Picks" plus the item's categories, and the user can change
  them on the tab.
- 2026-12-07: Deleting an item deletes its ad. Moving the item to the trash moves the ad there
  too.
- 2026-12-07: The Bridge has its own settings page with tabs.
- 2026-12-07: Moving an item to the trash moves its ad there too. Deleting the item permanently
  deletes the ad.
- 2026-12-07: Images used are the featured image and attached images, not images in the
  description. The user ticks which ones are used.
- 2026-12-07: The working name is "Ad Network Bridge" / `ad-network-bridge`. It will probably
  change before release, since "ad-network" is likely taken on wordpress.org, so keep the slug
  and text domain easy to rename.
