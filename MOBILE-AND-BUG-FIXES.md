# Test report — bugs, security and mobile UX

Testing done against `http://localhost/mom` on 15 Oct 2026, with XAMPP running and the live
`momentum_auction` database (24 tables, 302 active auctions). Every page was fetched, the
Apache error log was read after each pass, and the site was driven in a real browser at
375×812 (iPhone-class) and 1280×800.

**Result: 24 pages, all HTTP 200, zero PHP warnings or errors.** Six genuine defects found and
fixed. Nothing outstanding that blocks going live.

---

## 1. Fatal error — OTP verification page was dead

**`verify_otp.php` — critical, fixed**

The page called `seo_head()` without requiring `seo.php`, so it died instantly:

```
PHP Fatal error: Uncaught Error: Call to undefined function seo_head()
in C:\xampp\htdocs\mom\verify_otp.php:4
```

A visitor registering an account got a white page with a PHP error where the OTP box should
be. Registration could not be completed by anyone.

It was the only page on the site doing this — every other page that calls `seo_head()`
requires `seo.php` first. Added the missing line; the page now renders (13 KB).

> **Worth knowing:** this would have looked identical on the live server *except* the error
> text would be hidden, giving a blank white page and no clue why.

---

## 2. Phone number

**`contact.php` — done**

Removed `+27 63 595 4944`. `+27 71 965 2014` stays and is now a tappable `tel:` link, so a
phone visitor dials by touching it instead of copying digits by hand.

It appeared in exactly one live file. Two copies remain inside `_seo_backup_20260821/`, which
is a backup folder and is now excluded from deployment.

> The footer separately shows a landline, **+27 10 516 0683**, on every page, and `seo.php`
> publishes that same number to Google as the business phone number in the structured data.
> You did not mention it, so I left it alone — say the word if it should change too.

---

## 3. Secrets were reachable over the web

**`.htaccess` and four new per-directory files — fixed**

`config.php` was correctly blocked. Nothing else was:

| Path | Was | Now | Holds |
|---|---|---|---|
| `/auth0_config.php` | **200** | 403 | Auth0 client secret |
| `/config/database.php` | 200 | 403 | database credentials |
| `/classes/Auth.php` | 200 | 403 | authentication logic |
| `/includes/vehicle-card.php` | 200 | 403 | include-only partial |

These return `200` rather than leaking text because PHP executes them instead of printing
them — but that is a thin margin. Any misconfiguration that stops PHP running (a bad deploy,
a module that fails to load after an update) serves the file as plain text, and the Auth0
secret goes public. They are include-only files that no browser ever needs to fetch.

Also added, in `uploads/`:

- **No PHP execution and no directory listing.** The site accepts vehicle photos. Without this,
  a file called `photo.php` uploaded through that form runs as code on your server. This is the
  single most common way a PHP site gets taken over.
- **`uploads/proof_of_payment/` and `uploads/proofs/` denied outright.** They hold customers'
  bank documents. `serve_pop.php` already guards them properly — it checks the session and
  refuses anyone who is not an admin or the document's owner — but the files were also sitting
  at a guessable public URL that bypassed that check entirely.

---

## 4. Mobile: the page zoomed itself whenever you typed

**`assets/css/main.css` — fixed**

Every form control on the site rendered at **15px**. Safari on iPhone zooms the whole page in
when it focuses a control under **16px**, and it does not zoom back out. The practical effect:
tap the search box, the contact form or a bid amount, and the layout lurches sideways
mid-task — on the search, the contact form, the bid form, login and registration.

16px is the browser's threshold, not a design preference. All controls are now 16px below
768px, with a 44px minimum height. Desktop is untouched (verified: still 15px at 1280px wide).

---

## 5. Mobile: the WhatsApp button sat on top of the form

**`footer-style.css` — fixed**

The floating WhatsApp bubble is `position: fixed` at `bottom: 40px; right: 40px`, 60×60. On a
375px screen that puts it well inside the content, and it was physically covering:

- the **Search** input on the homepage,
- the **Search** input on the auctions page,
- the thumbnail strip on a vehicle page.

Confirmed by hit-testing the point at the centre of the button — the element underneath was
the search `<input>`, so those taps were going to WhatsApp instead of the field.

On phones it now sits at 16px from each edge at 52×52 — clear of the content and still well
above the 44px minimum tap size. Desktop keeps the original 60px at 40px.

---

## 6. Live bidding polled forever, even with the screen off

**`auction.php` and `live_ticker.php` — fixed**

The vehicle page ran:

```js
setInterval(async () => { fetch('api/get_auction_updates.php?...') }, 3000);
```

with no visibility check. That is **1,200 requests an hour per open tab**, continuing while
the tab is in the background and while the phone is in a pocket with the screen off. On mobile
data it quietly drains a visitor's bundle and battery; on the shared VPS, fifty people with an
auction page open is around 1,000 database queries a minute.

Live bidding genuinely needs a 3-second cadence, so the interval stays — it now skips while
`document.hidden`, and fires once immediately when the visitor comes back, so the bid shown is
current the moment they look. The site-wide ticker (25s) got the same guard.

---

## 7. CSS changes could not reach returning visitors

**`footer.php` — fixed**

`.htaccess` tells browsers to cache CSS for a month. `main.css` is linked with a
`?v=<filemtime>` cache-buster so edits land immediately; `footer-style.css` was linked plain.
Any footer restyle would have been invisible to anyone who had visited before, for up to a
month, with no way to tell from the server that anything was wrong.

I hit this myself: the WhatsApp fix tested as "not applied" until I bypassed the cache. Now
cache-busted the same way as `main.css`.

---

## What was checked and found healthy

| Area | Result |
|---|---|
| All 24 public pages | HTTP 200, no PHP warnings or errors |
| Horizontal scroll at 375px | None on any page — the ticker is clipped on purpose |
| Mobile navigation | Hamburger opens, all links reachable, dropdowns work, Login/Register sized well |
| Tap targets under 24px | 43 on the auctions page before, **0** after |
| Viewport meta | Present and correct on every public page — emitted centrally by `seo.php` |
| Console errors | None on any page tested |
| Broken assets | None — every CSS, JS and image request returned 200 |
| Bad input handling | `region.php?r=bogus` → 404, `news-post.php?slug=test` → 404, `auction.php?id=99999` → redirect. All correct |
| Missing URLs | Genuine 404 status, not a soft 404 |
| `serve_pop.php` | Correctly checks session and ownership before streaming a bank document |
| Hard-coded `localhost` | Only in `auth0_config.php`, which is edited on the server by design. `seo.php` strips the local `/mom/` prefix by itself |
| Duplicate element IDs | None |
| Pretty URLs | `/auctions-in/gauteng`, `/guides/...`, `/topic/...`, `/sitemap.xml`, `/feed.xml` all route correctly |

---

## Not bugs, though they look like it

- **`regions.php` returns a blank page.** It is a data file — it defines the `$REGIONS` array
  for `region.php` and the sitemap. Returning nothing is correct.
- **"BIDS PLACED: 0" and "ACTIVE BIDDERS: 0"** on the auctions page. The counters work; the
  local database has no bid rows. Worth re-checking once live data exists.
- **`search-filter.php` fatals if fetched directly.** It is an include that expects variables
  from its parent page. No visitor reaches it by a link, and it is not in the sitemap. Harmless,
  but it is the one file that would show a PHP error to a crawler that guessed the URL.

---

## Still outstanding — needs your input, not mine

Unchanged from the August build, and all deliberate no-ops until filled in:

| Setting | File | Effect while empty |
|---|---|---|
| `SEO_GA4_ID` | `seo.php` | No Google Analytics |
| `SEO_GOOGLE_ADS_ID` | `seo.php` | No Ads conversion tracking |
| `SEO_GSC_TOKEN` | `seo.php` | Search Console not verified |
| `GROQ_API_KEY` | `config.php` | The article generator does nothing |
| `PEXELS_API_KEY` | `config.php` | No stock images on generated articles |

`MOM_CRON_KEY` has already been changed off its default — nothing to do there.

---

## Files changed

| File | Change |
|---|---|
| `verify_otp.php` | added the missing `require seo.php` |
| `contact.php` | removed the old number; `tel:` link on the remaining one |
| `.htaccess` | deny `auth0_config.php`, `composer.json` |
| `config/.htaccess`, `classes/.htaccess`, `includes/.htaccess` | new — `Require all denied` |
| `uploads/.htaccess` | new — no PHP execution, no listing |
| `uploads/proof_of_payment/.htaccess`, `uploads/proofs/.htaccess` | new — denied |
| `assets/css/main.css` | mobile block: 16px controls, 44px targets, scrollable tables |
| `footer-style.css` | WhatsApp button repositioned on phones; honours reduce-motion |
| `footer.php` | cache-bust `footer-style.css` |
| `auction.php` | live-bid polling pauses when the tab is hidden |
| `live_ticker.php` | ticker refresh pauses when the tab is hidden |
| `.gitignore` | `vendor/` now deploys; local-only folders excluded |

All PHP files pass `php -l`. Re-crawled after every change: 24 pages, all 200, log clean.

---

## Test it again yourself

```bash
cd C:\xampp\htdocs\mom && for p in "" auctions.php "auction.php?id=316" contact.php verify_otp.php faq.php; do echo -n "/$p -> "; curl -s -o /dev/null -w "%{http_code}\n" "http://localhost/mom/$p"; done
```

On a phone once it is live, the three that matter most: **tap the search box** (the page must
not zoom), **open a vehicle page** (the WhatsApp bubble must not cover the thumbnails), and
**register an account** (the OTP page must appear).
