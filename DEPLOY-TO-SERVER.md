# Connect momentumauctions.co.za to the server

Takes the site from `http://localhost/mom` to `https://momentumauctions.co.za`, using the
same push-to-deploy setup as `gmf` (georgemusicalfestival.co.za). Once it is running, an
update to the live site is three commands:

```powershell
git add -A
git commit -m "what changed"
git push live main
```

Written 15 Oct 2026, against the code as it stands in `C:\xampp\htdocs\mom` today.

**Where each command runs**

| Marker | Where |
|---|---|
| **(PC)** | Windows PowerShell on this computer |
| **(SERVER)** | the SSH session on the VPS — open it with `ssh gmf` |
| **(HOSTAFRICA)** | `panel.hostafrica.com` in your browser |
| **(PANEL)** | the EagleKey VPS portal |

---

## 0. The facts this guide assumes

| Item | Value |
|---|---|
| Domain | `momentumauctions.co.za`, registered at HostAfrica |
| DNS | HostAfrica panel → Domains → DNS. Nameservers `dan1`–`dan3.host-ww.net` |
| Where the domain points **now** | `102.218.215.41` (HostAfrica shared hosting) |
| Where it must point **after** | `201.3.127.250` (the VPS shared IPv4) |
| VPS | `gmf`: Ubuntu 24.04, Apache + PHP 8.3 + MariaDB, SSH on port **41050** |
| Local folder | `C:\xampp\htdocs\mom` ← the live build. `momentumauctions/` and `momentum-auctions/` are older copies; do not deploy those |
| Live web folder | `/var/www/momentumauctions` |
| Git repo on server | `/var/repo/momentumauctions.git` |
| Database | `momentum_auction` (24 tables), user `momentum_auction` |
| Error log | `/var/log/apache2/momentumauctions_error.log` |

> **Verify the VPS details before you start.** The IP, SSH port and stack above come from
> the `gmf` deployment notes of 8 Oct 2026. If anything has moved since, `ssh gmf "hostname -I"`
> and the EagleKey portal are the source of truth, not this table.

**Do not touch** anything belonging to `gmf`, `stevenpickandwear`, `cellc` or `mlm` in
`/var/www`, `/var/repo` or `/etc/apache2/sites-*`.

---

## Checklist

| Part | Done |
|---|---|
| 1 — Git repo on the PC | ⬜ |
| 2 — Database, deploy repo and Apache site (SERVER) | ⬜ |
| 3 — Point the domain at the VPS (HOSTAFRICA) | ⬜ |
| 4 — Register the domain in the panel (PANEL) | ⬜ |
| 5 — HTTPS certificate (SERVER) | ⬜ |
| 6 — Database + secrets across (PC + SERVER) | ⬜ |
| 7 — First push (PC) | ⬜ |
| 8 — Checks, cron jobs, backups | ⬜ |

---

## What travels with a push, and what does not

| Pushed every time | Copied by hand, once |
|---|---|
| All PHP, CSS, JS, images | `config.php` (database + mail passwords) |
| **`vendor/`** — PHPMailer and Auth0 | `auth0_config.php` (Auth0 client secret) |
| `.htaccess` | `config/database.php` |
| | `uploads/` and the database itself |

`vendor/` **must** be pushed: the VPS has no Composer. `.gitignore` is already set up this
way and carries a note explaining it — if someone re-adds `/vendor/` to that file, the live
site dies with `vendor/autoload.php missing`.

---

## Part 1 — Git repo on the PC

`.gitignore` is already correct. Check it, then commit.

```powershell
cd C:\xampp\htdocs\mom
git init -b main
git add -A
git ls-files config.php auth0_config.php config/database.php
git ls-files vendor/autoload.php
```

- The **first** `git ls-files` must print **nothing**. Anything it prints is a password file
  about to be committed — fix `.gitignore`, then `git rm --cached <file>`.
- The **second** must print `vendor/autoload.php`.

```powershell
git commit -m "Momentum Auctions: first deploy"
git remote add live gmf:/var/repo/momentumauctions.git
```

> No `ssh gmf` shortcut yet? Create the key and the `gmf` host entry first — section 3 of
> `C:\xampp\htdocs\gmf\gmf-deployment-guide.md` covers it, and it applies unchanged here.

---

## Part 2 — Database, deploy repo and Apache site (SERVER)

```bash
ssh gmf
```

### 2a. Database

Use the password already in the `// Live server` branch of `config.php` — then the config
needs no edit later.

```bash
mysql -e "CREATE DATABASE momentum_auction CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
mysql -e "CREATE USER 'momentum_auction'@'localhost' IDENTIFIED BY 'THE_LIVE_PASSWORD';"
mysql -e "GRANT ALL PRIVILEGES ON momentum_auction.* TO 'momentum_auction'@'localhost'; FLUSH PRIVILEGES;"
history -c
```

`history -c` clears the password out of the shell history.

### 2b. Push-to-deploy repo

```bash
mkdir -p /var/www/momentumauctions /var/repo
git init --bare -b main /var/repo/momentumauctions.git

cat > /var/repo/momentumauctions.git/hooks/post-receive <<'EOF'
#!/bin/bash
TARGET=/var/www/momentumauctions
GIT_DIR=/var/repo/momentumauctions.git
BRANCH=main
while read oldrev newrev ref; do
  if [ "$ref" = "refs/heads/$BRANCH" ]; then
    git --work-tree="$TARGET" --git-dir="$GIT_DIR" checkout -f "$BRANCH"
    mkdir -p "$TARGET/uploads" "$TARGET/config"
    chown -R www-data:www-data "$TARGET"
    echo ">>> Deployed $BRANCH to $TARGET at $(date)"
  fi
done
EOF

chmod +x /var/repo/momentumauctions.git/hooks/post-receive
echo '<h1>momentumauctions.co.za: server ready</h1>' > /var/www/momentumauctions/index.html
```

The placeholder page makes the HTTPS step in Part 5 simple. Part 7 deletes it.

### 2c. Apache site

```bash
cat > /etc/apache2/sites-available/momentumauctions.conf <<'EOF'
<VirtualHost *:80>
    ServerName momentumauctions.co.za
    ServerAlias www.momentumauctions.co.za
    DocumentRoot /var/www/momentumauctions

    <Directory /var/www/momentumauctions>
        Options -Indexes +FollowSymLinks
        AllowOverride All
        Require all granted
    </Directory>

    ErrorLog ${APACHE_LOG_DIR}/momentumauctions_error.log
    CustomLog ${APACHE_LOG_DIR}/momentumauctions_access.log combined
</VirtualHost>
EOF

a2ensite momentumauctions.conf
apache2ctl configtest && systemctl reload apache2
curl -s -H "Host: momentumauctions.co.za" http://127.0.0.1/
```

`AllowOverride All` is not optional — the site's `.htaccess` carries the HTTPS redirect, the
canonical-host rule, the `/sitemap.xml` route, the pretty article and region URLs, and the
rules that keep `config.php` out of the browser. Without it, all of that silently stops working.

`configtest` must say `Syntax OK`; if it does not, the reload never runs and the other sites
stay up. The `curl` must print `momentumauctions.co.za: server ready`.

---

## Part 3 — Point the domain at the VPS (HOSTAFRICA)

HostAfrica panel → **Domains** → **DNS Management** → **Domains DNS** → `momentumauctions.co.za`.

**Screenshot the full record list first.** That is your undo button.

The zone currently has six A records, all on `102.218.215.41`. Change **two** of them:

| Name | Type | Action |
|---|---|---|
| `@` | A | `102.218.215.41` → **`201.3.127.250`**, TTL `300` |
| `www` | A | `102.218.215.41` → **`201.3.127.250`**, TTL `300` |

**Leave every other record exactly as it is** — `mail`, `smtp`, `pop`, `ftp`, the `MX`, and
any `TXT`, `_dmarc`, `_domainkey` or `cpanel`/`webmail`/`autodiscover` entries. Those are what
keep `admin@`, `info@` and `finance@momentumauctions.co.za` working, and the website's own
outgoing mail depends on them too.

Scroll past the `NS` rows and confirm an `MX` record is present before you save. **Do not add
an AAAA (IPv6) record** — it would bypass the panel's proxy.

Check from the PC. TTL was 3600, so give it up to an hour:

```powershell
nslookup momentumauctions.co.za 8.8.8.8
nslookup -type=mx momentumauctions.co.za 8.8.8.8
```

- The first must return `201.3.127.250`.
- The second must **still** return the HostAfrica mail host. If it does not, stop and undo.

### Tidy up SPF (recommended)

Edit the `TXT` record starting `v=spf1` and remove `+a`:

```
v=spf1 +mx +include:spf.host-ww.net +include:spf.antispamcloud.com ip4:169.255.59.142 ~all
```

`+a` means "whatever host the website runs on may send mail as this domain". After the move
that is `201.3.127.250` — an IP shared with other EagleKey customers. `+mx` and
`include:spf.host-ww.net` already cover legitimate sending.

---

## Part 4 — Register the domain in the panel (PANEL)

Only once Part 3 resolves.

1. EagleKey portal → **vps-6619** → **Network** → **Add domain**.
2. Add `momentumauctions.co.za`, then `www.momentumauctions.co.za`.
3. **HTTP on, HTTPS on, Proxy protocol ON** — the same as the other sites on this box.
4. Wait for **Status: active**.

> Proxy protocol **must** be on. Apache on this VPS expects it from every outside visitor;
> with it off, visitors get a bare **400 Bad Request**.

Test: `http://momentumauctions.co.za` shows *"momentumauctions.co.za: server ready"*.

---

## Part 5 — HTTPS certificate (SERVER)

Do this while only the placeholder is live.

```bash
certbot --apache -d momentumauctions.co.za -d www.momentumauctions.co.za --redirect -m YOUR_EMAIL --agree-tos -n
```

It must end with `Successfully deployed certificate`, and it renews itself.

A timeout or "unauthorized" here means Part 3 has not fully propagated or Part 4 is not active
yet. Wait, then run it again.

---

## Part 6 — Database and secrets across (PC + SERVER)

### 6a. Export the local database (PC)

```powershell
C:\xampp\mysql\bin\mysqldump.exe -u root --single-transaction --routines --default-character-set=utf8mb4 --result-file="$HOME\Desktop\momentum_auction.sql" momentum_auction
```

Use `--result-file`, **not** `>`. PowerShell's `>` writes UTF-16 and the import fails.

Local test bidders and bids come across with it — clean them out in the live admin after launch.

### 6b. Copy the dump and the secret files (PC)

```powershell
cd C:\xampp\htdocs\mom
ssh gmf "mkdir -p /var/www/momentumauctions/config"
scp "$HOME\Desktop\momentum_auction.sql" gmf:/root/
scp config.php auth0_config.php gmf:/var/www/momentumauctions/
scp config\database.php gmf:/var/www/momentumauctions/config/
```

### 6c. Import (SERVER)

```bash
mysql momentum_auction < /root/momentum_auction.sql
mysql -e "SELECT COUNT(*) AS tables FROM information_schema.tables WHERE table_schema='momentum_auction';"
rm /root/momentum_auction.sql
```

Expect `24`.

### 6d. Switch the server copies to live values (SERVER)

```bash
nano /var/www/momentumauctions/auth0_config.php
```

| Setting | Live value |
|---|---|
| `AUTH0_CALLBACK_URL` | `https://momentumauctions.co.za/auth0_callback.php` |
| `AUTH0_LOGOUT_REDIRECT` | `https://momentumauctions.co.za/login.php` |
| `'secure' => false` | `'secure' => true` |

These are the **only** two hard-coded `localhost` URLs left anywhere in the codebase — the
rest of the site derives its URLs at runtime, and `seo.php` strips the local `/mom/` prefix
by itself, so nothing else needs editing for the move.

```bash
nano /var/www/momentumauctions/config.php
```

| Setting | Check |
|---|---|
| `$pass` under `// Live server` | matches the password from Part 2a |
| `MAIL_*` | leave as is — it already sends through `admin@momentumauctions.co.za` at HostAfrica |
| `GROQ_API_KEY`, `PEXELS_API_KEY` | still empty. The article generator is a deliberate no-op until these are set |
| `SEO_GA4_ID`, `SEO_GOOGLE_ADS_ID`, `SEO_GSC_TOKEN` (in `seo.php`) | still empty — analytics and Ads conversion tracking stay off until filled |

`MOM_CRON_KEY` has already been changed off its default. Leave it alone.

Then lock the files down:

```bash
chown -R www-data:www-data /var/www/momentumauctions
chmod 640 /var/www/momentumauctions/config.php \
          /var/www/momentumauctions/auth0_config.php \
          /var/www/momentumauctions/config/database.php
```

### 6e. Tell Auth0 about the live address (browser)

manage.auth0.com → **Applications** → the Momentum app → **Settings**. **Add** these and keep
the `localhost` ones so local testing still works:

| Field | Add |
|---|---|
| Allowed Callback URLs | `https://momentumauctions.co.za/auth0_callback.php` |
| Allowed Logout URLs | `https://momentumauctions.co.za/login.php` |
| Allowed Web Origins | `https://momentumauctions.co.za` |

**Save Changes.**

---

## Part 7 — First push (PC)

```powershell
cd C:\xampp\htdocs\mom
git push live main
ssh gmf "rm -f /var/www/momentumauctions/index.html"
```

The push must end with `>>> Deployed main to /var/www/momentumauctions`. The second command
removes the placeholder — without it Apache keeps serving "server ready" instead of `index.php`.

Then, from the server:

```bash
for p in / /auctions.php /sitemap.xml /contact.php /config.php /auth0_config.php /config/database.php; do
  printf "%-26s " $p
  curl -sk -o /dev/null -w "%{http_code}\n" --resolve momentumauctions.co.za:443:127.0.0.1 https://momentumauctions.co.za$p
done
```

Expect `200` for the first four and **`403`** for the last three. A `200` on any of those three
means `.htaccess` is not being read — go back and check `AllowOverride All` in Part 2c.

---

## Part 8 — Checks, cron jobs, backups

### 8a. Launch checks

Test on a phone **on mobile data**, not only on Wi-Fi.

- [ ] `https://momentumauctions.co.za` loads the auction site
- [ ] `www.` and plain `http://` both redirect to `https://momentumauctions.co.za`
- [ ] Auction listings show photos and live countdown timers
- [ ] Register a test bidder → the OTP email **arrives** (check spam)
- [ ] The OTP page itself works — `verify_otp.php` (this was broken until 15 Oct; see below)
- [ ] Log in to the admin, upload a vehicle photo, confirm it appears on the auction page
- [ ] Place a test bid; the bid history updates
- [ ] Contact form sends and lands in `info@momentumauctions.co.za`
- [ ] `/config.php`, `/auth0_config.php`, `/config/database.php` all return **403**
- [ ] `/sitemap.xml` and `/feed.xml` return XML
- [ ] A pretty URL works: `/auctions-in/gauteng`
- [ ] `georgemusicalfestival.co.za` and `stevenpickandwear.co.za` still load
- [ ] Email to `info@momentumauctions.co.za` still arrives at HostAfrica

### 8b. Cron jobs (SERVER, optional)

The news feed and article writer were written for cPanel cron. Here:

```bash
cat > /etc/cron.d/momentumauctions <<'EOF'
# Momentum Auctions: news feed twice a day, AI article every second day
0 5,17 * * * www-data /usr/bin/php /var/www/momentumauctions/cron_fetch_rss.php >/dev/null 2>&1
0 6 */2 * * www-data /usr/bin/php /var/www/momentumauctions/cron_generate_article.php >/dev/null 2>&1
EOF
```

The article job does nothing until `GROQ_API_KEY` is set.

### 8c. Nightly database backup (SERVER, recommended)

```bash
mkdir -p /root/backups
cat > /etc/cron.daily/momentum-db-backup <<'EOF'
#!/bin/bash
mysqldump --single-transaction momentum_auction | gzip > /root/backups/momentum_auction_$(date +%F).sql.gz
find /root/backups -name 'momentum_auction_*.sql.gz' -mtime +14 -delete
EOF
chmod +x /etc/cron.daily/momentum-db-backup
/etc/cron.daily/momentum-db-backup && ls -lh /root/backups
```

---

## Every update after this

```powershell
cd C:\xampp\htdocs\mom
git add -A
git commit -m "Describe the change"
git push live main
```

Refresh with **Ctrl+F5**. Undo a bad deploy with `git revert HEAD` then push again.

**A push never touches** the live database, the three secret files on the server, or `uploads/`.
Auctions, users and settings are changed in the **live admin** — local changes to those do not
travel.

---

## Changes made to the code on 15 Oct 2026

These are already in the files you are about to push.

| Change | Why |
|---|---|
| `contact.php` — removed `+27 63 595 4944`, kept `+27 71 965 2014` as a tappable `tel:` link | As requested |
| `verify_otp.php` — added the missing `require seo.php` | It was throwing a **fatal error**: the whole OTP step of registration was dead |
| `.gitignore` — `vendor/` and `composer.lock` no longer ignored | The VPS has no Composer; without them the live site cannot boot |
| `.gitignore` — excluded `PythonScripts/`, `_deleted_backup/`, `_seo_backup_*/`, `_sql/`, old site copies, `test_*` | Keeps megabytes of local-only material off the server |
| `.htaccess` — deny `auth0_config.php` and `composer.json` | `config.php` was protected; the Auth0 secret was not |
| `config/`, `classes/`, `includes/` — added `Require all denied` | Include-only directories, never meant to be fetched |
| `uploads/.htaccess` — no PHP execution, no directory listing | A PHP file uploaded as a "photo" would otherwise run |
| `uploads/proof_of_payment/`, `uploads/proofs/` — denied | Bank documents. They are served through `serve_pop.php`, which checks who is asking |
| `assets/css/main.css` — mobile block | See `MOBILE-AND-BUG-FIXES.md` |
| `footer-style.css` — WhatsApp button repositioned on phones | It was sitting on top of the search box |
| `footer.php` — cache-bust `footer-style.css` | `.htaccess` caches CSS for a month; edits never reached returning visitors |

---

## Troubleshooting

| Problem | Fix |
|---|---|
| `git push` asks for a password | The SSH key is not in use. `ssh gmf "echo OK"` must work without one. |
| Push works, no `>>> Deployed` line | (SERVER) `chmod +x /var/repo/momentumauctions.git/hooks/post-receive` |
| `src refspec main does not match any` | Nothing committed yet — do the `git commit` in Part 1. |
| Shows GMF or Steven Picknwear | (SERVER) `apache2ctl -S` must list `momentumauctions.co.za`; if not, `a2ensite momentumauctions.conf && systemctl reload apache2` |
| Still shows "server ready" | Run the `rm -f .../index.html` from Part 7. |
| **400 Bad Request** | Proxy protocol is off for this domain in the panel (Part 4). |
| "Database connection failed" | `$pass` under `// Live server` does not match Part 2a. |
| `Class not found` / `vendor/autoload.php` missing | `vendor/` got ignored again. Check `.gitignore`, `git add -A`, commit, push. |
| Pretty URLs 404, `config.php` downloads | `AllowOverride All` missing in Part 2c — `.htaccess` is being ignored. |
| "Callback URL mismatch" after login | Parts 6d and 6e. |
| OTP / verification emails never arrive | (SERVER) `tail -30 /var/log/apache2/momentumauctions_error.log` shows the SMTP reason. Confirm the `admin@momentumauctions.co.za` mailbox exists at HostAfrica and its password matches `MAIL_PASSWORD`. |
| Blank white page | `ssh gmf "tail -30 /var/log/apache2/momentumauctions_error.log"` |

---

## Next: email

Website and email are separate moves. Part 3 deliberately leaves every mail record alone, so
HostAfrica email keeps working from day one and nothing is urgent.

When you want mail on your own server, see **`EMAIL-SETUP.md`** in this folder.
