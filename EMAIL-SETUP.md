# Email for momentumauctions.co.za — Mail-in-a-Box

How to run your own mail server for the auction site. Written 15 Oct 2026.

---

## Read this first

You asked for Mail-in-a-Box **on this system**. It cannot go on the `gmf` VPS, and the reason
is not a setting anyone can change — it is five hard requirements the box fails:

| Mail-in-a-Box requires | `gmf` has | Fixable? |
|---|---|---|
| **Ubuntu 22.04 exactly** — the installer refuses any other release | Ubuntu **24.04** | Only by wiping the server, which deletes GMF and Steven Picknwear |
| **Its own public IPv4** | NAT: private `192.168.205.53`, sharing `201.3.127.250` with other EagleKey customers | No |
| **Ports 25, 465, 587, 993 open to the internet.** Port 25 is how other mail servers deliver to you | The panel forwards only web traffic (80/443, split by hostname) and SSH. A shared IP cannot forward port 25 to one customer, and MX records cannot name a different port | No |
| **Reverse DNS (PTR)** matching the mail hostname | `201.3.127.250` has no PTR, and nobody can set one for a shared IP. Gmail rejects mail from IPs without one | No |
| **The whole machine.** It installs nginx on 80/443 and manages the box itself | Apache already serves three live sites there | No — installing it takes them all offline |

So there are two honest routes, and **Route A changes nothing about your current setup**:

| | Route A — extend the mail server already running | Route B — real Mail-in-a-Box |
|---|---|---|
| Cost | R0 | A second VPS, roughly R100–200/month |
| Where | the `gmf` box, already built and tested | its own new VPS |
| Status | Stalwart + Roundcube **already running** there, piloted on stevenpickandwear.co.za since 9 Oct | nothing bought yet |
| Phone mail apps | needs two extra service ports from EagleKey | works normally |
| Setup time | about an hour | half a day |

**Recommendation: Route A first.** The machinery exists and is tested; adding a second domain
to it is a short job. Move to Route B when you want phone mail apps and full control.

**Nothing is urgent either way.** The site's mail works today through HostAfrica, and
`DEPLOY-TO-SERVER.md` deliberately leaves every mail DNS record untouched.

---

## How the site sends mail today

Every email the site sends — OTP codes, bidder verification, auction-won notices, banking
details, payment reminders, contact and careers forms — goes through one file, `mailer.php`,
over authenticated SMTP. It is configured by five constants in `config.php`:

```php
define('MAIL_HOST',       'mail.momentumauctions.co.za');
define('MAIL_PORT',       465);
define('MAIL_ENCRYPTION', 'ssl');
define('MAIL_USERNAME',   'admin@momentumauctions.co.za');
define('MAIL_PASSWORD',   '...');
```

That is the whole integration. **Changing mail provider means editing those five lines on the
server and nothing else** — no code changes, either route.

`EMAIL_ENABLED` (currently `true`) silently skips all sending when set to `false`, which is
useful while testing.

---

# Route A — add momentumauctions to the mail server already running

The `gmf` box runs Stalwart with Roundcube webmail. Because it cannot use port 25 or send
directly to Gmail, two free services fill the gaps:

```
RECEIVING  sender ─► Cloudflare Email Routing (MX) ─► Worker ─► HTTPS ─► gmf ─► mailbox
SENDING    site / webmail ─► Stalwart on gmf ─► SMTP2GO (587) ─► recipient
```

This is already working for `stevenpickandwear.co.za`. Adding a second domain is mostly DNS.

> **The catch, stated plainly:** receiving depends on Cloudflare Email Routing, so
> `momentumauctions.co.za` has to move its DNS to Cloudflare (free). The nameservers change
> from `dan1`–`dan3.host-ww.net` to Cloudflare's. Every existing record must be copied across
> first, including the website A records — get Part 3 of `DEPLOY-TO-SERVER.md` done and
> verified before starting this.

### A1. Move DNS to Cloudflare

1. Sign up at dash.cloudflare.com → **Add a site** → `momentumauctions.co.za` → **Free**.
2. Cloudflare scans the existing zone. **Check every record against your HostAfrica
   screenshot** — it misses some. The A records (`@`, `www`, `mail`, `smtp`, `pop`, `ftp`),
   the MX, and all TXT records must be present.
3. Set `@` and `www` to **DNS only (grey cloud)**. The orange cloud proxies traffic and
   conflicts with the VPS panel's own proxy.
4. HostAfrica panel → **Domains** → `momentumauctions.co.za` → **Nameservers** → enter the two
   Cloudflare nameservers.
5. Wait for Cloudflare to show **Active** (usually under an hour, up to 24).

Before going further, confirm nothing broke:

```powershell
nslookup momentumauctions.co.za 8.8.8.8
nslookup -type=mx momentumauctions.co.za 8.8.8.8
```

Send yourself a test mail at `info@momentumauctions.co.za` and make sure it still arrives.

### A2. Add the domain on the server (SERVER)

```bash
ssh gmf
bash /root/mailbox.sh list
```

Then add the domain and its mailboxes (the helper scripts are already there from the pilot):

```bash
bash /root/mailbox.sh add admin@momentumauctions.co.za
bash /root/mailbox.sh add info@momentumauctions.co.za
bash /root/mailbox.sh add finance@momentumauctions.co.za
```

Keep each password it prints — you need them in A5. They are also recorded in
`/root/mail-secrets.txt`, readable only by root.

### A3. SMTP2GO — authorise the new domain (SMTP2GO + CLOUDFLARE)

1. app.smtp2go.com → **Sending → Verified Senders → Sender Domains → Add domain** →
   `momentumauctions.co.za`.
2. It shows about three **CNAME** records. Add each in Cloudflare → DNS, exactly as given,
   **DNS only (grey)**.
3. Back in SMTP2GO, click **Verify**.
4. Make sure **open and click tracking is off** for this domain. Tracking rewrites the message
   body and breaks the DKIM signature.

The existing relay login already on the server works for the new domain — no change needed.

### A4. SPF, DKIM, DMARC (CLOUDFLARE)

Get this domain's exact values from the server:

```bash
bash /root/mail-setup/jmap.sh dkim momentumauctions.co.za
```

Add as **TXT** records in Cloudflare:

| Name | Content |
|---|---|
| `@` | `v=spf1 include:spf.smtp2go.com include:_spf.mx.cloudflare.net ~all` |
| `v1-rsa-<date>._domainkey` | the RSA value the command prints |
| `v1-ed25519-<date>._domainkey` | the ed25519 value the command prints |
| `_dmarc` | `v=DMARC1; p=none; rua=mailto:info@momentumauctions.co.za` |

**Only one SPF record is allowed.** Turning on Email Routing in A5 makes Cloudflare offer to
add its own — if it does, **edit** the existing record to the combined line above rather than
ending up with two. Two SPF records is the same as none.

Start DMARC at `p=none`. Raise it to `p=quarantine` after two clean weeks.

### A5. Receiving — Email Routing and the Worker (CLOUDFLARE)

1. **Email → Email Routing → Enable.** Accept the MX records it adds; then fix SPF per A4.
2. **Destination addresses → Add** your Gmail and confirm it. That is the fallback if the VPS
   is ever down.
3. **Email Workers → Create** → name it `mail-gateway-momentum`.
4. Paste the whole of `C:\xampp\htdocs\mail-in-a-box\cloudflare-email-worker.js` → **Deploy**.
5. Worker → **Settings → Variables and Secrets**:

   | Type | Name | Value |
   |---|---|---|
   | Text | `GATEWAY_URL` | `https://mail.stevenpickandwear.co.za/_gateway/inbound` |
   | **Secret** | `GATEWAY_TOKEN` | the inbound gateway token from `/root/mail-secrets.txt` |
   | Text | `FALLBACK_TO` | your verified Gmail |

   Deploy again.

   > The gateway hostname stays `mail.stevenpickandwear.co.za` — it is one server handling
   > both domains, and the certificate is valid for that name. Senders never see it. If you
   > want branded webmail at `mail.momentumauctions.co.za`, that is an extra A record, a panel
   > entry and a certbot run — do it after this is working, not during.

6. **Routing rules → Catch-all address → Edit** → Action **Send to a Worker** →
   `mail-gateway-momentum` → **Enabled** → Save.

### A6. Point the website at it (SERVER)

```bash
nano /var/www/momentumauctions/config.php
```

```php
define('MAIL_HOST',       'mail.stevenpickandwear.co.za');
define('MAIL_PORT',       465);
define('MAIL_ENCRYPTION', 'ssl');
define('MAIL_USERNAME',   'admin@momentumauctions.co.za');
define('MAIL_PASSWORD',   'THE_PASSWORD_FROM_A2');
```

Leave `MAIL_FROM_EMAIL`, `MAIL_REPLY_TO` and `MAIL_REPLY_TO_FINANCE` as they are.

### A7. Move the old mail across

Add both accounts in Thunderbird over **IMAP** — the HostAfrica one and the new one — then
drag the folders from old to new. Do it in one sitting, after A5 is live, so nothing lands in
the old mailbox afterwards.

### A8. Tests

| # | Do this | Expect |
|---|---|---|
| 1 | From Gmail, send to `info@momentumauctions.co.za` | Arrives in webmail within a minute |
| 2 | Reply from webmail | Lands in Gmail's **Inbox**, not spam |
| 3 | Gmail → **⋮ → Show original** | `SPF: PASS`, `DKIM: PASS`, `DMARC: PASS` |
| 4 | Send to `nobody@momentumauctions.co.za` | A real bounce, not silence |
| 5 | mail-tester.com — send it a message from webmail | **9/10 or better** |
| 6 | Register a test bidder on the live site | The OTP email arrives |
| 7 | Submit the contact form | It reaches `info@` |

Tests 6 and 7 are the ones that matter — they are the site's own mail path.

---

# Route B — Mail-in-a-Box on its own VPS

The real thing, if you want it. One box then serves momentumauctions, stevenpickandwear and
any future domain.

### B1. What to buy — get all five confirmed **in writing before paying**

1. **Its own dedicated public IPv4** — not NAT, not shared.
2. **Port 25 open inbound and outbound.** Most providers block it for new accounts until asked.
3. **You can set reverse DNS (PTR)** for that IP yourself.
4. **Ubuntu 22.04** available as an OS image. Not 24.04.
5. **A full KVM virtual machine** (not a container), **1–2 GB RAM**, 25 GB+ disk.

**Try HostAfrica first** — you already have an account, they bill in rand, and their panel
documents PTR (**Manage → Manage Reverse DNS → Add PTR**). Port 25 is not documented, so ask.

> Hi, I want to run my own mail server (Mail-in-a-Box) on a VPS with you. Before I order,
> please confirm for your 1–2 GB KVM/Cloud plan:
> 1. Is it a full KVM virtual machine, not a container?
> 2. Does it come with its own dedicated public IPv4, not shared or NAT?
> 3. Is TCP port 25 open inbound and outbound? If blocked by default, what do you need from me to unblock it?
> 4. Can I set reverse DNS (PTR) for the IPv4 to `box.momentumauctions.co.za`?
> 5. Is Ubuntu 22.04 available as an OS image?

If they say no to port 25: Hetzner, Contabo, OVHcloud and Netcup all allow PTR. Hetzner opens
port 25 on request after your first paid invoice.

When you get the IP, check it at **mxtoolbox.com/blacklists.aspx**. If it is listed, ask for a
different one before you build anything on it.

### B2. Names and DNS mode

| Item | Value |
|---|---|
| Box hostname | `box.momentumauctions.co.za` |
| PTR (in the new provider's panel) | `NEW_IP` → `box.momentumauctions.co.za` |
| DNS mode | **External DNS** — leave DNS where it is and paste in the records the box asks for |

External DNS is the right choice here: it keeps the websites on the `gmf` VPS and changes
nothing else.

### B3. Install

First add this record where the domain's DNS lives:

| Name | Type | Value |
|---|---|---|
| `box` | A | `NEW_IP` |

Then, as root on the **new** VPS:

```bash
apt update && apt upgrade -y
hostnamectl set-hostname box.momentumauctions.co.za
curl -s https://mailinabox.email/setup.sh | sudo -E bash
```

When it asks:
- **Email address:** `admin@momentumauctions.co.za`
- **Hostname:** `box.momentumauctions.co.za`
- **Country:** South Africa

It finishes by giving you `https://box.momentumauctions.co.za/admin`.

### B4. DNS records

Admin panel → **System → External DNS**. It lists every record each domain needs — MX, SPF,
DKIM, DMARC, `autoconfig`, `autodiscover`, `mta-sts`, SRV. Copy them into the domain's DNS.

**Do not copy its A/AAAA records for `@` and `www`.** Those stay on `201.3.127.250`, because
the website lives on the other box. The **Status Checks** page will warn about this — that
warning is expected and harmless.

### B5. Mailboxes and cutover

1. Admin → **Mail → Users** → create `admin@`, `info@`, `finance@momentumauctions.co.za`.
2. Copy the old mail across with Thunderbird (IMAP to IMAP), as in A7.
3. Replace the MX and SPF records with the box's own.
4. Point the site at it — same five constants as A6, with `MAIL_HOST` set to
   `box.momentumauctions.co.za`.
5. Run the A8 tests. Aim for 9/10 or better at mail-tester.com.

### B6. Keeping it healthy

- **Backups:** nightly to `/home/user-data/backup`. In admin → **System → Backup Status**, add
  an off-site target (S3 or rsync) — otherwise a dead VPS takes your mail with it.
- **Updates:** re-run the setup command when a new release ships.
- **Status Checks** should be green apart from the expected A-record warnings.

---

## Mailboxes the site expects

Whichever route you take, these three must exist or parts of the site go quiet:

| Mailbox | Used for |
|---|---|
| `admin@momentumauctions.co.za` | the SMTP login every outgoing message authenticates with |
| `info@momentumauctions.co.za` | `Reply-To` on general mail; contact and careers forms |
| `finance@momentumauctions.co.za` | `Reply-To` on banking details, payment reminders, winner/collection notices |

---

## Troubleshooting

| Problem | Fix |
|---|---|
| Site sends nothing at all | Check `EMAIL_ENABLED` is `true` in the **server's** `config.php` |
| OTP / verification mail never arrives | `tail -30 /var/log/apache2/momentumauctions_error.log` — `mailer.php` logs the SMTP reason verbatim |
| Mail lands in spam | mail-tester.com will name the cause. Usually SPF (two records, or `+a` left in) or unverified SMTP2GO domain |
| Cloudflare log says "forwarded to fallback" | The Worker cannot reach the gateway — check `GATEWAY_URL` and `GATEWAY_TOKEN` |
| Cloudflare log says "rejected" | That mailbox does not exist on the server — create it or add an alias |
| Sent mail queues or bounces on "authentication" | Relay login wrong: `bash /root/set-relay.sh` |
| Webmail: "Connection to storage server failed" | `systemctl restart stalwart` |
| **400 Bad Request** on a `mail.` hostname | Proxy protocol is off for it in the VPS panel |

**Never** let the site fall back to PHP `mail()` on the `gmf` box. Its IP is shared and has no
PTR; Gmail and Outlook will reject or spam everything. `mailer.php` uses authenticated SMTP
only, which is correct — leave it that way.
