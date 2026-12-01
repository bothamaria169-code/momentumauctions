# Momentum Auctions ← BidCo Auctions: feature parity (improved prompt)

> **SWIFTDNA · SEODNA.** Make momentumauctions.co.za work exactly like BidCo Auctions:
> every system, page, rule and process. The words should sound like Momentum. Keep
> Momentum's own facts, data and search rankings.

---

## 1. Source and target

| | Source: BidCo Auctions | Target: Momentum Auctions |
|---|---|---|
| Folder | `C:\xampp\htdocs\bidcotrucks.co.za` (git `main`, latest commit `4d5dc5a`) | `C:\xampp\htdocs\mom` (this repo, PUBLIC on GitHub) |
| Live | bidcoauctions.co.za | momentumauctions.co.za (cPanel, `.cpanel.yml` deploy) |
| Size | ~650 PHP files, 39 tables, 57 admin pages, 74 includes | ~145 PHP files, legacy `auctions` / `auction_gallery` / `bids` / `users` |
| Stack | PHP 8.2, PDO, `config.php` + `.env`, no framework | PHP 8.3, `config.php` holds the only DB password |

The BidCo `main` branch is the source of truth. Ignore its `.claude/worktrees/*` copies.

## 2. Approach: rebuild on BidCo's code, then move Momentum's data across

Copying 650 files' worth of features one by one into Momentum's old code would take
months and still drift. Instead:

1. Copy BidCo's code into this repo, on this branch.
2. Rebrand it through `config.php` / `.env` constants and the copy. Don't fork the logic.
3. Migrate Momentum's existing data into BidCo's schema.
4. Keep every old Momentum URL working with 301s.

## 3. Copy across unchanged (the systems)

These are all BidCo systems, and the rules, numbers and workflows stay as BidCo has them:

- **Vehicles and stock:** `inventory.php`, `vehicle.php`, `make.php`, `for-sale.php`,
  `closing-soon.php`, `sold.php`, `price-guide.php`, the vehicle cards, gallery and lightbox.
  Admin: vehicles, vehicle-edit, photo-edit, descriptions, duplicates, import-csv, price-check.
- **Auctions and bidding:** auction events, timed lots that close 2 minutes apart,
  anti-sniping, the increments table, max bids, the reserve bar, lot-follow, the bid desk,
  assisted bidders, close-out, `live-auction.php`, AJAX bid/watch/state, and the rule that
  only verified bidders' bids count.
- **Pre-auction / Buy Now:** `pre-auction.php`, `buy-now-request.php`, `includes/buy-now.php`
  (30–50% commitment, viewing booking, office approve/suggest/decline, commitment letter,
  confirmation before invoice, Buyer's Code, gate pass and security gate check). Also the
  **pre-auction offer box on every vehicle listing**.
- **Bidders:** register, login, Google login, password reset, `account.php` (bids, watchlist,
  won, guide, calculators), `bidder-number.php` applications, registration deposit,
  viewing day bookings.
- **Money:** invoices (styled PDF via FPDF), invoice review, payments and proof-of-payment
  approval, refunds, bank requests, fees, in-house finance, finance quote and finance file.
- **Leads and office:** enquiries, buyer messages, leads, lead calls, WhatsApp leads,
  `today.php` desk, people, dealers, company, testimonials, careers and HR.
- **Marketing:** vehicle alerts, newsletter and campaigns, email templates and email log,
  announcements, referrals, social posting (Meta, TikTok, YouTube connects, reels, promos,
  AI captions), Meta audience, catalog feed, social photo, results card, weekly results,
  winners strip, Google Ads pack (`README-GOOGLE-ADS.md`), analytics.
- **Platform:** admin header/footer, system check, migrations, CSRF and security, mailer,
  ImageKit helper, cron scripts (`send_alerts`, `send_weekly_newsletter`, `social_autopost`,
  `fetch_news`).

## 4. Change to Momentum (identity and language DNA)

**Facts.** Every one comes from Momentum, never BidCo:

- `COMPANY_LEGAL_NAME` = Momentum Auctions (Pty) Ltd. Founded 2010 (CC → (Pty) Ltd in 2015).
- Head office in Centurion, auction warehouse in Randfontein. Take the phone numbers,
  WhatsApp, emails (`info@`, `admin@`, `finance@momentumauctions.co.za`), bank details and
  socials from the current Momentum site and `config.php`.
- Countries: South Africa plus SADC delivery. Free delivery for South African citizens.
- Logo `/logo.png`, Momentum colours. Swap BidCo's green for Momentum's palette in
  `assets/css/style.css` tokens only.

**Voice.** Rewrite BidCo's copy in Momentum's register:

- Formal and corporate. "Momentum Auctions (Pty) Ltd", "our specialist team of professional
  auctioneers and valuators".
- Values to come through: **excellence, honesty and integrity**, transparency, peace of mind.
- Stock story: vehicles released by financial institutions as **liquidated, insolvent or
  impounded**. Momentum doesn't buy or stock them.
- Pre-auction wording: "Pre-Auction Cash Deal", "commitment fee", "Buyer's Code (6-digit
  OTP via SMS)", "1 hr 30 min test drive and inspection", "fully reimbursed if not satisfied".
  Keep BidCo's mechanics (30–50%, approval flow, letters) and use Momentum's names for them.
- Keep the meaning of every BidCo sentence, and its numbers and rules. Change the wording only.

**Don't copy:** the BidCo/AHG partner-stock importer, BidCo's original-site importer,
BidCo's Meta/TikTok/YouTube tokens, `deploy/` (it holds BidCo's `.env`, DB dumps and admin
login), `DB_ADMIN*.txt`, `storage/`, `uploads/` and `googled0ae….html`. **This repo is public:**
no secrets, dumps or `.env` get committed.

## 5. Keep Momentum's existing work

- **Data:** migrate `auctions` → `vehicles`, `auction_gallery` → `vehicle_images` (the ImageKit
  `pva/...` URLs), `users` (keep their password hashes), `bids`, `testimonials`. Do it as one
  idempotent `scripts/migrate_momentum.php` that runs on a copy of `momentum_auction` first.
- **SEO:** the 16 region pages (`/auctions-in/<region>`), the news/article engine, `seo.php`
  schema, sitemap, robots and the canonical-to-production rule. Merge them into BidCo's pages
  rather than replacing them (SEODNA).
- **URLs:** 301 `auction.php?id=` → `vehicle.php?id=`, `auctions.php` → `inventory.php`,
  `preauction.php` → `pre-auction.php`, `upcoming-auctions.php`, `sold_auctions.php`,
  `user_dashboard.php` → `account.php`, `admin_dashboard.php` → `/admin/`, and so on.
- **Mail:** Momentum's Stalwart/SMTP2GO settings in `config.php` (`MAIL_HOST` etc.).
- **Deploy:** `.cpanel.yml`. Never overwrite the live `config.php`.

## 6. Done means

1. Every public page and every admin page in BidCo exists on Momentum and loads locally
   with no PHP warnings (`scripts/selftest.php` and Admin → System check both pass).
2. `grep -ri "bidco\|wolmaranspoort\|012 516"` over the repo finds nothing except this file
   and the migration notes.
3. Momentum's lots, photos, users and bids show up in the new pages. A test bidder can register,
   apply for a bidder number, bid, make a pre-auction offer from a listing, and the office can
   approve it, invoice it and mark it paid.
4. Every old URL in Google's index returns 301 → 200.
5. The README follows the SWIFTDNA format (🟦 ACCOUNT / 🟩 ADMIN / 🟧 CPANEL, with a test
   step per section) and lists the keys Zama still has to paste in.
6. Committed on a branch and **not** pushed to `main` until Zama has clicked through it locally.

## 7. Order of work

1. Copy the code, then config and brand constants (site loads as Momentum, empty DB).
2. Schema plus the data migration script, run on a local copy.
3. Copy rewrite into Momentum's voice, page by page (public first, then emails, then admin).
4. Merge in the SEO pages, redirects, sitemap.
5. Marketing integrations, with the keys left blank and flagged.
6. Test pass, README, commit on the branch.
