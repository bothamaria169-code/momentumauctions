# Momentum Auctions — vehicle, truck & equipment auctions

momentumauctions.co.za: weekly timed online auctions of vehicles released by financial institutions, with Pre-Auction Cash Deals, in-house finance, invoices, payments and marketing, all run from one admin.

**Stack:** plain PHP 8.2+ and MySQL/MariaDB (no framework), PHPMailer and FPDF bundled in `includes/`, cPanel Git deploy.

The system is **BidCo Auctions' system** (bidcotrucks.co.za, `origin/main` of 30 Nov 2026), rebuilt as Momentum: same pages, rules and workflows, in Momentum's name, facts, colours and voice. Momentum's own lots, photos, users, testimonials, guides and region pages were carried across.

| Area | Where |
|---|---|
| Home, stock, vehicle page (bidding + pre-auction offer box) | `index.php`, `inventory.php`, `vehicle.php` |
| Auctions, closing soon, live & online, sold, price guide | `auctions.php`, `auction.php`, `closing-soon.php`, `live-auction.php`, `sold.php`, `price-guide.php` |
| Pre-Auction Cash Deals (30–50% commitment, letters, Buyer's Code, gate pass) | `pre-auction.php`, `buy-now-request.php`, `includes/buy-now.php`, `gate.php` |
| In-house finance (quote, file, invoice) | `in-house-finance.php`, `finance-quote.php`, `finance-file.php`, `includes/finance*.php` |
| Bidders: register, bidder number, account, alerts | `register.php`, `bidder-number.php`, `account.php`, `alerts.php` |
| Invoices (page + PDF), payments, refunds | `invoice.php`, `includes/invoices.php`, `includes/invoice-pdf.php`, `admin/payments.php`, `admin/refunds.php` |
| Marketing: newsletter, social posts, promos, referrals, tracking | `admin/newsletter.php`, `admin/social.php`, `admin/social-promos.php`, `refer.php`, `admin/marketing.php` |
| Guides & news, area pages, make pages | `guides.php`, `guide.php`, `news.php`, `for-sale.php`, `make.php` |
| Region pages (kept from the old site) | `region.php` + `includes/regions.php` → `/auctions-in/<region>` |
| Admin (60 pages: Today, vehicles, auctions, bid desk, client file, invoices…) | `admin/` (menu in `includes/admin-header.php`) |
| Company facts (name, phones, addresses, VAT, reg. no.) | `config.php` |
| Passwords and keys | `.env` (never committed, see `.env.example`) |
| Old Momentum data → this system | `scripts/migrate_momentum.php` |
| Old Momentum addresses → new pages (301) | `.htaccess` (and `router.php` locally) |

## Run it locally (10 min)

1. Start **MySQL** in the XAMPP control panel.
2. Copy `.env.example` to `.env` (the defaults suit XAMPP: database `momentum_v2`, user `root`, no password).
3. Create the database and a staff login:
   ```powershell
   C:\xampp\php\php.exe scripts\install.php --admin-email=you@momentumauctions.co.za
   ```
   It prints a generated password. Pass `--admin-password=…` to choose one.
4. Bring the old site's data across (reads `momentum_auction`, changes nothing there):
   ```powershell
   C:\xampp\php\php.exe scripts\migrate_momentum.php --from=momentum_auction --relist-at="2026-12-10 10:00"
   ```
   `--relist-at` puts the unsold lots into a new weekly auction. Leave it out to keep their old times.
5. Run the site: `C:\xampp\php\php.exe -S localhost:8291 router.php`, then open http://localhost:8291.
6. **Test:** `C:\xampp\php\php.exe scripts\selftest.php http://localhost:8291 --admin=you@… --password=…` should end with **92 checks passed**.

## Go live — the cut-over (45 min)

This replaces the old site's code **and database layout**, so it is done once, on purpose. The old database is never changed: it is the way back.

### 🟧 CPANEL 1. A new database (5 min)
1. **MySQL® Databases** → *Create New Database* → `momentumauctions_v2` → **Create Database**.
2. *Add User To Database*: user `momentumauctions_momentum_user`, database `momentumauctions_v2` → **Add** → tick **ALL PRIVILEGES** → **Make Changes**.
3. **phpMyAdmin** → click `momentumauctions_v2` → **Import** → choose `database/schema.sql` from the repo → **Import**.
> Test: the database now shows about 40 tables.

### 🟧 CPANEL 2. The `.env` file (5 min)
1. **File Manager** → `public_html` → **Settings** → tick *Show Hidden Files* → **Save**.
2. **+ File** → name it `.env` → **Create New File** → right-click → **Edit**.
3. Paste `.env.example` from the repo and fill in: `DB_HOST=localhost`, `DB_NAME=momentumauctions_v2`, `DB_USER=momentumauctions_momentum_user`, `DB_PASS=` (the database password, the same one the old `config.php` uses), `APP_DEBUG=0`, `MAIL_ENABLED=1`, `MAIL_PASSWORD=` (the admin@ mailbox password) and `BANK_ACCOUNT_NUMBER=`. → **Save Changes**.
> The new `config.php` replaces the old one on deploy and holds no passwords. Everything secret is in `.env`.

### 🟧 CPANEL 3. Deploy (5 min)
1. **Git™ Version Control** → *Manage* → **Pull or Deploy** → **Update from Remote** → **Deploy HEAD Commit**.
> Test: https://momentumauctions.co.za/admin/system.php asks you to log in (it does not show a PHP error).

### 🟧 CPANEL 4. Move the data across (5 min)
1. **Terminal** (or SSH):
   ```bash
   cd ~/public_html && php scripts/migrate_momentum.php --from=momentumauctions_database --pretend
   php scripts/migrate_momentum.php --from=momentumauctions_database --relist-at="YYYY-MM-DD 10:00"
   php scripts/install.php --admin-email=admin@momentumauctions.co.za --admin-password='choose-one'
   ```
2. The first line only counts. The second copies lots, photos (ImageKit links), users (their passwords still work), bids, testimonials, guides and open requests.
> Test: the home page shows the lots and their photos.

### 🟩 ADMIN 5. Check and set up (15 min)
1. Log in → **Settings & reports → System check** → everything green except the keys you have not added yet. Press **Run database update** if it offers.
2. **Company & banking**, **Fees & terms** (buyer's premium, admin fee, VAT), **Email** → **Send test email**.
3. **Announcements** and **Home page figures**: check the wording.
> Test: register a test bidder in a private window, bid on a lot, and see the bid on **Bid desk**.

### 🟧 CPANEL 6. Cron jobs (5 min)
**Cron Jobs** → add each line:

| When | Command |
|---|---|
| Daily 07:00 | `cd /home/momentumauctions/public_html && /usr/local/bin/php scripts/send_alerts.php >> storage/logs/alerts.log 2>&1` |
| Every 5 minutes | `cd /home/momentumauctions/public_html && /usr/local/bin/php scripts/social_autopost.php --schedule >> storage/logs/social.log 2>&1` |
| Monday 08:00 | `cd /home/momentumauctions/public_html && /usr/local/bin/php scripts/send_weekly_newsletter.php >> storage/logs/newsletter.log 2>&1` |
| Every 6 hours | `cd /home/momentumauctions/public_html && /usr/local/bin/php scripts/fetch_news.php >> storage/logs/news.log 2>&1` |

**Delete** the old site's cron lines (`cron_generate_article.php`, `cron_fetch_rss.php`): those files are gone.
> Lots settle on the next page view after they close, so no cron is needed for closing.

### Way back
Restore the previous commit in cPanel Git and put the old `config.php` back. The old database was never touched.

## Every URL you'll paste

| Where | Field | Paste exactly |
|---|---|---|
| Google Search Console | Sitemap | `https://momentumauctions.co.za/sitemap.xml` |
| Google Cloud → OAuth client | Authorised redirect URI | `https://momentumauctions.co.za/google-login.php` |
| Meta app → Facebook Login | Valid OAuth redirect URI | `https://momentumauctions.co.za/admin/social-connect.php` |
| Instagram, Facebook, TikTok bios | Website | `https://momentumauctions.co.za/closing-soon.php` |

## Old addresses that keep working

`auction.php?id=N` → the same lot's new page (ids carried over) · `/auctions-in/<region>` (unchanged) · `/guides/<slug>` (unchanged) · `preauction.php` → `pre-auction.php` · `upcoming-auctions.php` → `auctions.php` · `sold_auctions.php` → `sold.php` · `financing.php` → `in-house-finance.php` · `user_dashboard.php` → `account.php` · old admin pages → `/admin/`. Old form endpoints (`process_*.php`, `api.php`…) answer **410 Gone**, and old files the copy-deploy leaves behind are blocked.

## Still needed from Zama

- **Live keys in `.env`:** `MAIL_PASSWORD`, `BANK_ACCOUNT_NUMBER`, `GOOGLE_CLIENT_ID/SECRET`, `IMAGEKIT_PRIVATE_KEY`, `GROQ_API_KEY`. Analytics, Search Console, Meta and TikTok go in **Admin → Tracking** and **Social media**.
- **Fees:** confirm the buyer's premium and admin fee (both 0 until set). Registration deposits are BidCo's R10 500 / R20 000 (`BIDDER_DEPOSIT*` in `.env`); the old Momentum site charged R10 000.
- **Terms:** `terms.php` is BidCo's draft in Momentum's name. Have it reviewed.
- **Photos of the premises:** the hero images are generic truck photos. Real photos of the Randfontein warehouse and Centurion office would be better.

## Troubleshooting

- **"The website can't connect to its database":** the message names the wrong value. Fix it in `.env`.
- **Blank page:** set `APP_DEBUG=1` in `.env` for a minute, reload, read the error, set it back to `0`.
- **Photos missing:** they load from ImageKit (`ik.imagekit.io/2f8m5mdk5/pva/...`). Check `IMAGEKIT_URL_ENDPOINT`.
- **Emails not arriving:** **Admin → Email** shows the real reason from the mail server.
