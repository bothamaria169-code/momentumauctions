# Momentum Auctions — setup guide

Switch on the outside services once the site is live (see **Go live** in `README.md`). Each section ends with a test.
Keys go in **Admin** where there is a field for them, otherwise in `.env` (cPanel → **File Manager** → `public_html/.env`).

## 1. Email (10 min)

Mail goes out through the Stalwart mailbox `admin@momentumauctions.co.za`, relayed by SMTP2GO (see `EMAIL-SETUP.md`).

1. 🟧 **CPANEL** → **File Manager** → `.env` → **Edit**: `MAIL_ENABLED=1`, `MAIL_HOST=mail.momentumauctions.co.za`, `MAIL_PORT=465`, `MAIL_ENCRYPTION=ssl`, `MAIL_USERNAME=admin@momentumauctions.co.za`, `MAIL_PASSWORD=` the mailbox password → **Save Changes**.
2. 🟩 **ADMIN** → **Settings & reports** → **Email** → check the from-name says *Momentum Auctions*.
> Test: **Send test email** to your own Gmail. It should arrive within a minute, not in spam.

## 2. Google Search Console (10 min)

1. 🟦 **ACCOUNT** → search.google.com/search-console → **Add property** → *URL prefix* → `https://momentumauctions.co.za` → *HTML tag*.
2. Copy only the `content="…"` value.
3. 🟩 **ADMIN** → **Tracking** → **Google Search Console verification code** → paste → **Save**. Back in Google → **Verify**.
4. Search Console → **Sitemaps** → `sitemap.xml` → **Submit**.
> Test: the sitemap shows *Success* with the region pages (`/auctions-in/...`) and the lots in it.

## 3. Google Analytics 4 (10 min)

1. 🟦 **ACCOUNT** → analytics.google.com → **Admin** → **Create** → *Property* → *Web* stream for `momentumauctions.co.za`.
2. Copy the `G-…` measurement ID.
3. 🟩 **ADMIN** → **Tracking** → **Google Analytics 4 measurement ID** → paste → **Save**.
> Test: open the site in a private window. GA4 → **Reports** → **Realtime** shows you within a minute.

## 4. Continue with Google (15 min)

1. 🟦 **ACCOUNT** → console.cloud.google.com → **APIs & Services** → **Credentials** → **Create credentials** → *OAuth client ID* → *Web application*.
2. **Authorised redirect URIs** → `https://momentumauctions.co.za/google-login.php` → **Create**.
3. 🟩 **ADMIN** → **Tracking** → **Client ID** and **Client secret** → paste → **Save**.
> Test: log out, then **Login** → *Continue with Google*.

## 5. Meta: Facebook Page, Instagram and Pixel (20 min)

1. 🟦 **ACCOUNT** → Meta Events Manager → *Connect data* → *Web* → copy the Pixel ID.
2. 🟩 **ADMIN** → **Tracking** → **Meta (Facebook) Pixel ID** → paste → **Save**.
3. 🟩 **ADMIN** → **Marketing & website** → **Social media** → follow the steps on that page to connect the Momentum Auctions Facebook Page and Instagram account. When Facebook asks which Pages to allow, choose **Opt in to all**.
4. Press **Post lot of the day now** once.
> Test: the post appears on the Facebook Page and on Instagram.

## 6. TikTok (10 min)

1. 🟦 **ACCOUNT** → TikTok Ads Manager → **Assets** → **Events** → *Web events* → copy the Pixel ID.
2. 🟩 **ADMIN** → **Tracking** → **TikTok Pixel ID** → paste → **Save**.
3. 🟩 **ADMIN** → **Social media** → TikTok → follow the domain check on that page.
> Test: the TikTok Pixel Helper Chrome extension shows the pixel on a lot page.

## 7. AI writing: Groq (5 min)

Groq writes the social captions, vehicle descriptions and guide drafts.

1. 🟦 **ACCOUNT** → console.groq.com → **API Keys** → **Create API Key** → copy it.
2. 🟧 **CPANEL** → `.env` → `GROQ_API_KEY=` paste → **Save Changes**.
> Test: 🟩 **ADMIN** → **Guides & news** → write a draft. Drafts are never published until you press **Publish**.

## 8. ImageKit uploads (5 min)

The existing photos already load from ImageKit (`ik.imagekit.io/2f8m5mdk5`). The private key lets new uploads go there too.

1. 🟦 **ACCOUNT** → imagekit.io → **Developer options** → copy the *Private key*.
2. 🟧 **CPANEL** → `.env` → `IMAGEKIT_PRIVATE_KEY=` paste → **Save Changes**.
> Test: 🟩 **ADMIN** → **System check** → *ImageKit: Connected*.

## 9. Banking details (2 min)

Shown to a bidder only once the office approves their request.

1. 🟧 **CPANEL** → `.env` → `BANK_ACCOUNT_NUMBER=` → **Save Changes** (bank, branch code and account name are already filled in).
> Test: 🟩 **ADMIN** → **Company & banking** shows the full details.
