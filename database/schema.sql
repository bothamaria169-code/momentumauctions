-- ============================================================
-- Momentum Trucks — database schema
-- MariaDB 10.4+ / MySQL 8+. Run via: php scripts/install.php
-- ============================================================

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS users (
    id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    first_name      VARCHAR(80)  NOT NULL,
    last_name       VARCHAR(80)  NOT NULL,
    email           VARCHAR(190) NOT NULL,
    phone           VARCHAR(40)  NULL,
    company         VARCHAR(150) NULL,
    password_hash   VARCHAR(255) NOT NULL,
    google_id       VARCHAR(64)  NULL COMMENT 'Google account id (sub) for Continue with Google',
    role            ENUM('bidder','admin') NOT NULL DEFAULT 'bidder',
    status          ENUM('active','suspended') NOT NULL DEFAULT 'active',
    bidder_number   VARCHAR(20)  NULL,
    alt_phone       VARCHAR(40)  NULL,
    id_number       VARCHAR(30)  NULL COMMENT 'SA ID or passport, captured for FICA on bidder registration',
    address         VARCHAR(255) NULL,
    country         CHAR(2)      NOT NULL DEFAULT 'ZA' COMMENT 'ISO code; outside ZA the id_number is a passport',
    bidder_status   ENUM('pending','approved','declined') NOT NULL DEFAULT 'approved',
    is_demo         TINYINT(1)   NOT NULL DEFAULT 0 COMMENT 'Office-controlled account: in public it looks like any other bidder',
    bid_mode        ENUM('self','assisted') NOT NULL DEFAULT 'self' COMMENT 'assisted = the office places this bidder''s bids for them',
    whatsapp_alerts TINYINT(1)   NOT NULL DEFAULT 0 COMMENT 'WhatsApp updates when a vehicle they bid on or watch gets a bid',
    bank            VARCHAR(60)  NULL COMMENT 'Which bank they are with',
    old_bidder_number VARCHAR(20) NULL COMMENT 'the number before the 00004532 sequence, for old payment references',
    referral_code   VARCHAR(12)  NULL COMMENT 'their personal Bring a buyer link',
    referred_by     INT UNSIGNED NULL COMMENT 'who brought them',
    referral_rewarded_at DATETIME NULL COMMENT 'when the referrer was rewarded for this buyer',
    assist_reason   VARCHAR(190) NULL COMMENT 'Why we bid for them, e.g. bids by phone, no internet access',
    approved_at     DATETIME     NULL,
    deposit_paid_at DATETIME     NULL COMMENT 'Registration deposit received and approved: their bids count at the hammer',
    last_login_at   DATETIME     NULL,
    created_at      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_users_email (email),
    UNIQUE KEY uq_users_bidder_number (bidder_number),
    UNIQUE KEY uq_users_google_id (google_id),
    UNIQUE KEY uq_users_referral_code (referral_code),
    KEY idx_users_referred_by (referred_by)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS auction_events (
    id                    INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    title                 VARCHAR(190) NOT NULL,
    slug                  VARCHAR(190) NOT NULL,
    description           TEXT         NULL,
    location              VARCHAR(190) NOT NULL DEFAULT 'Online · Randfontein warehouse viewing',
    starts_at             DATETIME     NOT NULL,
    ends_at               DATETIME     NOT NULL COMMENT 'When lot 1 closes (later lots close lot_interval_seconds apart)',
    lot_interval_seconds  INT UNSIGNED NOT NULL DEFAULT 120,
    is_published          TINYINT(1)   NOT NULL DEFAULT 1,
    is_featured           TINYINT(1)   NOT NULL DEFAULT 0 COMMENT 'Pinned to the top of the auctions page',
    autopilot_done_at     DATETIME     NULL COMMENT 'When the autopilot handled this auction closing',
    created_at            DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_events_slug (slug)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS vehicles (
    id                 INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    source_id          VARCHAR(40)   NULL COMMENT 'Listing id on the site it was imported from, e.g. ahg-1051',
    partner            VARCHAR(80)   NULL COMMENT 'Auction partner the lot was sourced from',
    slug               VARCHAR(190)  NOT NULL,
    stock_code         VARCHAR(30)   NULL,
    vin               VARCHAR(17)   NULL COMMENT 'Private: shown only to the office and verified buyers (vin-policy.php)',
    category           ENUM('car','bakkie','truck','trailer','plant') NOT NULL DEFAULT 'car',
    body_type          VARCHAR(80)   NULL,
    colour             VARCHAR(40)   NULL,
    make               VARCHAR(80)   NOT NULL,
    model              VARCHAR(150)  NOT NULL,
    year               SMALLINT UNSIGNED NULL,
    mileage            INT UNSIGNED  NULL,
    fuel_type          VARCHAR(30)   NULL,
    transmission       VARCHAR(30)   NULL,
    vehicle_condition  VARCHAR(30)   NULL,
    dekra_grade        VARCHAR(40)   NULL COMMENT 'e.g. DEKRA Grade A',
    dekra_url          VARCHAR(255)  NULL COMMENT 'Link to the inspection report, if there is one',
    description        TEXT          NULL,
    highlights         TEXT          NULL COMMENT 'JSON list of [label, value] pairs',
    location           VARCHAR(120)  NOT NULL DEFAULT 'Randfontein',
    price              DECIMAL(12,2) NULL COMMENT 'Listed price on the original site; used as Buy Now',
    buy_now_enabled    TINYINT(1)    NOT NULL DEFAULT 1,
    starting_bid       DECIMAL(12,2) NOT NULL DEFAULT 0,
    reserve_price      DECIMAL(12,2) NULL,
    market_value       DECIMAL(12,2) NULL COMMENT 'What it is worth: the opening bid starts 50-60% below this',
    price_checked_at   DATETIME      NULL COMMENT 'When an admin checked the prices; new stock waits as a draft until then',
    dealer_id          INT UNSIGNED  NULL COMMENT 'The dealership the vehicle came from (Admin → Dealer stock)',
    dealer_ref         VARCHAR(80)   NULL COMMENT 'The dealer''s own stock number, so a re-import updates instead of duplicating',
    current_bid        DECIMAL(12,2) NULL,
    bid_count          INT UNSIGNED  NOT NULL DEFAULT 0,
    high_bidder_id     INT UNSIGNED  NULL,
    auction_event_id   INT UNSIGNED  NULL,
    no_reserve         TINYINT(1)    NOT NULL DEFAULT 0 COMMENT 'Sells to the highest bid, shown as No reserve',
    relist_after_event_id INT UNSIGNED NULL COMMENT 'Auction autopilot: on Buy Now until this auction closes, then relisted in the next one',
    lot_number         INT UNSIGNED  NULL,
    auction_starts_at  DATETIME      NULL,
    auction_ends_at    DATETIME      NULL,
    status             ENUM('draft','coming_soon','active','ended','sold','withdrawn') NOT NULL DEFAULT 'active',
    sold_price         DECIMAL(12,2) NULL,
    sold_via           ENUM('auction','pre_auction','finance') NULL COMMENT 'Sold on auction, before the auction, or on finance',
    sold_at            DATETIME      NULL,
    featured           TINYINT(1)    NOT NULL DEFAULT 0,
    views              INT UNSIGNED  NOT NULL DEFAULT 0,
    source_created_at  DATETIME      NULL,
    created_at         DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at         DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_vehicles_slug (slug),
    UNIQUE KEY uq_vehicles_source (source_id),
    KEY idx_vehicles_status_ends (status, auction_ends_at),
    KEY idx_vehicles_category (category),
    KEY idx_vehicles_partner (partner),
    KEY idx_vehicles_make (make),
    KEY idx_vehicles_event (auction_event_id, lot_number),
    KEY idx_vehicles_relist (relist_after_event_id),
    CONSTRAINT fk_vehicles_event  FOREIGN KEY (auction_event_id) REFERENCES auction_events(id) ON DELETE SET NULL,
    CONSTRAINT fk_vehicles_bidder FOREIGN KEY (high_bidder_id)   REFERENCES users(id)          ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS vehicle_images (
    id           INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    vehicle_id   INT UNSIGNED NOT NULL,
    path         VARCHAR(255) NOT NULL,
    thumb_path   VARCHAR(255) NULL,
    source_url   VARCHAR(500) NULL,
    fingerprint  CHAR(16)     NULL COMMENT 'Difference hash of the picture, to spot the same photo on two vehicles',
    sort_order   INT          NOT NULL DEFAULT 0,
    created_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_images_vehicle (vehicle_id, sort_order),
    UNIQUE KEY uq_images_source (vehicle_id, source_url),
    CONSTRAINT fk_images_vehicle FOREIGN KEY (vehicle_id) REFERENCES vehicles(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS bids (
    id           INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    vehicle_id   INT UNSIGNED  NOT NULL,
    user_id      INT UNSIGNED  NOT NULL,
    amount       DECIMAL(12,2) NOT NULL,
    ip_address   VARCHAR(45)   NULL,
    channel      ENUM('online','phone','floor','office') NOT NULL DEFAULT 'online' COMMENT 'How the bid reached us',
    placed_by    INT UNSIGNED  NULL COMMENT 'The staff member who entered it, when the bidder did not place it themselves',
    created_at   DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_bids_vehicle_amount (vehicle_id, amount),
    KEY idx_bids_user (user_id),
    KEY idx_bids_created (created_at),
    CONSTRAINT fk_bids_vehicle FOREIGN KEY (vehicle_id) REFERENCES vehicles(id) ON DELETE CASCADE,
    CONSTRAINT fk_bids_user    FOREIGN KEY (user_id)    REFERENCES users(id)    ON DELETE CASCADE,
    CONSTRAINT fk_bids_staff   FOREIGN KEY (placed_by)  REFERENCES users(id)    ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS watchlist (
    user_id      INT UNSIGNED NOT NULL,
    vehicle_id   INT UNSIGNED NOT NULL,
    created_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (user_id, vehicle_id),
    KEY idx_watch_vehicle (vehicle_id),
    CONSTRAINT fk_watch_user    FOREIGN KEY (user_id)    REFERENCES users(id)    ON DELETE CASCADE,
    CONSTRAINT fk_watch_vehicle FOREIGN KEY (vehicle_id) REFERENCES vehicles(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS enquiries (
    id           INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    type         ENUM('contact','sell','finance','buy_now','offer','bidder') NOT NULL,
    vehicle_id   INT UNSIGNED NULL,
    user_id      INT UNSIGNED NULL,
    name         VARCHAR(150) NOT NULL,
    email        VARCHAR(190) NULL,
    phone        VARCHAR(40)  NULL,
    alt_phone    VARCHAR(40)  NULL,
    location     VARCHAR(150) NULL,
    subject      VARCHAR(150) NULL,
    message      TEXT         NULL,
    details      TEXT         NULL COMMENT 'JSON: make, model, year, mileage, price, offer amount',
    status       ENUM('new','in_progress','closed') NOT NULL DEFAULT 'new',
    created_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_enquiries_type_status (type, status),
    CONSTRAINT fk_enquiries_vehicle FOREIGN KEY (vehicle_id) REFERENCES vehicles(id) ON DELETE SET NULL,
    CONSTRAINT fk_enquiries_user    FOREIGN KEY (user_id)    REFERENCES users(id)    ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS enquiry_files (
    id             INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    enquiry_id     INT UNSIGNED NOT NULL,
    path           VARCHAR(255) NOT NULL,
    original_name  VARCHAR(190) NULL,
    CONSTRAINT fk_enquiry_files FOREIGN KEY (enquiry_id) REFERENCES enquiries(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS testimonials (
    id           INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id      INT UNSIGNED NULL,
    vehicle_id   INT UNSIGNED NULL,
    name         VARCHAR(120)  NOT NULL,
    location     VARCHAR(120)  NULL,
    bought       VARCHAR(150)  NULL COMMENT 'what they bought, free text',
    rating       TINYINT UNSIGNED NOT NULL DEFAULT 5,
    quote        TEXT          NOT NULL,
    photo        VARCHAR(255)  NULL,
    status       ENUM('pending','published','hidden') NOT NULL DEFAULT 'pending',
    featured     TINYINT(1)    NOT NULL DEFAULT 0,
    sort_order   INT           NOT NULL DEFAULT 0,
    created_at   DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    published_at DATETIME      NULL,
    KEY idx_testimonials_status (status, sort_order),
    CONSTRAINT fk_testimonials_user    FOREIGN KEY (user_id)    REFERENCES users(id)    ON DELETE SET NULL,
    CONSTRAINT fk_testimonials_vehicle FOREIGN KEY (vehicle_id) REFERENCES vehicles(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS bank_requests (
    id           INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id      INT UNSIGNED NOT NULL,
    vehicle_id   INT UNSIGNED NULL,
    reason       VARCHAR(190)  NULL,
    status       ENUM('pending','approved','declined') NOT NULL DEFAULT 'pending',
    note         VARCHAR(255)  NULL COMMENT 'admin note shown to the bidder',
    details      TEXT          NULL COMMENT 'JSON: the banking details finance released for this request',
    created_at   DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    decided_at   DATETIME      NULL,
    decided_by   INT UNSIGNED  NULL,
    KEY idx_bank_requests_status (status, created_at),
    CONSTRAINT fk_bank_requests_user    FOREIGN KEY (user_id)    REFERENCES users(id)    ON DELETE CASCADE,
    CONSTRAINT fk_bank_requests_vehicle FOREIGN KEY (vehicle_id) REFERENCES vehicles(id) ON DELETE SET NULL,
    CONSTRAINT fk_bank_requests_admin   FOREIGN KEY (decided_by) REFERENCES users(id)    ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS invoices (
    id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    invoice_number  VARCHAR(30)   NOT NULL,
    kind            ENUM('pre_auction','finance','purchase','deposit') NOT NULL DEFAULT 'pre_auction',
    user_id         INT UNSIGNED  NULL,
    vehicle_id      INT UNSIGNED  NULL,
    buyer_name      VARCHAR(150)  NOT NULL,
    buyer_email     VARCHAR(190)  NULL,
    buyer_phone     VARCHAR(40)   NULL,
    buyer_id_number VARCHAR(30)   NULL,
    buyer_address   VARCHAR(255)  NULL,
    vehicle_summary VARCHAR(255)  NULL,
    total_price     DECIMAL(12,2) NOT NULL DEFAULT 0,
    deposit_amount  DECIMAL(12,2) NOT NULL DEFAULT 0,
    balance         DECIMAL(12,2) NOT NULL DEFAULT 0,
    buyer_code      CHAR(6)       NOT NULL COMMENT 'The six-digit code the buyer quotes at the gate',
    access_token    CHAR(32)      NOT NULL COMMENT 'Lets the buyer open their own invoice without an account',
    status          ENUM('draft','sent','deposit_paid','paid','cancelled','expired') NOT NULL DEFAULT 'draft',
    notes           VARCHAR(500)  NULL,
    created_by      INT UNSIGNED  NULL,
    created_at      DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    sent_at         DATETIME      NULL,
    expires_at      DATETIME      NULL,
    paid_at         DATETIME      NULL,
    UNIQUE KEY uq_invoices_number (invoice_number),
    KEY idx_invoices_status (status, created_at),
    CONSTRAINT fk_invoices_user    FOREIGN KEY (user_id)    REFERENCES users(id)    ON DELETE SET NULL,
    CONSTRAINT fk_invoices_vehicle FOREIGN KEY (vehicle_id) REFERENCES vehicles(id) ON DELETE SET NULL,
    CONSTRAINT fk_invoices_admin   FOREIGN KEY (created_by) REFERENCES users(id)    ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS refund_requests (
    id             INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id        INT UNSIGNED  NULL,
    invoice_id     INT UNSIGNED  NULL,
    enquiry_id     INT UNSIGNED  NULL COMMENT 'A Buy Now request (no account needed)',
    name           VARCHAR(150)  NULL,
    email          VARCHAR(190)  NULL,
    phone          VARCHAR(40)   NULL,
    reason         VARCHAR(500)  NULL,
    amount         DECIMAL(12,2) NULL,
    bank_name      VARCHAR(80)   NULL,
    account_holder VARCHAR(150)  NULL,
    account_number VARCHAR(40)   NULL,
    branch_code    VARCHAR(20)   NULL,
    account_type   VARCHAR(40)   NULL,
    status         ENUM('pending','approved','paid','rejected') NOT NULL DEFAULT 'pending',
    admin_note     VARCHAR(255)  NULL,
    created_at     DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    decided_at     DATETIME      NULL,
    decided_by     INT UNSIGNED  NULL,
    KEY idx_refunds_status (status, created_at),
    CONSTRAINT fk_refunds_user    FOREIGN KEY (user_id)    REFERENCES users(id)    ON DELETE CASCADE,
    CONSTRAINT fk_refunds_invoice FOREIGN KEY (invoice_id) REFERENCES invoices(id) ON DELETE SET NULL,
    CONSTRAINT fk_refunds_admin   FOREIGN KEY (decided_by) REFERENCES users(id)    ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS newsletter_subscribers (
    id             INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    email          VARCHAR(190) NOT NULL,
    name           VARCHAR(120) NULL,
    source         VARCHAR(60)  NULL COMMENT 'Where they signed up',
    is_active      TINYINT(1)   NOT NULL DEFAULT 1,
    unsubscribe_token CHAR(32)  NOT NULL,
    created_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    unsubscribed_at DATETIME    NULL,
    UNIQUE KEY uq_newsletter_email (email),
    KEY idx_newsletter_active (is_active)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS newsletter_campaigns (
    id           INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    subject      VARCHAR(190) NOT NULL,
    content_html MEDIUMTEXT   NOT NULL,
    recipients   INT UNSIGNED NOT NULL DEFAULT 0,
    failed       INT UNSIGNED NOT NULL DEFAULT 0,
    sent_by      INT UNSIGNED NULL,
    sent_at      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_campaigns_sent (sent_at),
    CONSTRAINT fk_campaigns_admin FOREIGN KEY (sent_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS social_posts (
    id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    platform    VARCHAR(20)  NOT NULL COMMENT 'facebook, instagram, telegram',
    kind        VARCHAR(20)  NOT NULL COMMENT 'lot (lot of the day) or closing (closing-soon roundup)',
    vehicle_id  INT UNSIGNED NULL,
    status      VARCHAR(10)  NOT NULL COMMENT 'posted or failed',
    remote_id   VARCHAR(120) NULL COMMENT 'the post id the platform gave back',
    error       VARCHAR(255) NULL,
    caption     TEXT         NULL,
    created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_social_vehicle (vehicle_id),
    KEY idx_social_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS vehicle_alerts (
    id             INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    email          VARCHAR(190) NOT NULL,
    user_id        INT UNSIGNED NULL COMMENT 'Set when a signed-in bidder saved it',
    make           VARCHAR(80)  NULL COMMENT 'Empty means any make',
    model          VARCHAR(80)  NULL COMMENT 'Model family as a buyer writes it, e.g. Hilux',
    category       ENUM('car','bakkie','truck','trailer','plant') NULL COMMENT 'Empty means any category',
    max_price      DECIMAL(12,2) NULL COMMENT 'Their ceiling, measured against the current bid',
    year_min       SMALLINT UNSIGNED NULL,
    year_max       SMALLINT UNSIGNED NULL,
    unsubscribe_token CHAR(32)  NOT NULL,
    is_active      TINYINT(1)   NOT NULL DEFAULT 1,
    created_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    last_sent_at   DATETIME     NULL COMMENT 'Last time we wrote to them about this one',
    KEY idx_alerts_active (is_active, make),
    KEY idx_alerts_email (email),
    KEY idx_alerts_token (unsubscribe_token),
    CONSTRAINT fk_alerts_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS password_resets (
    id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id    INT UNSIGNED NOT NULL,
    token_hash CHAR(64)     NOT NULL,
    expires_at DATETIME     NOT NULL,
    used_at    DATETIME     NULL,
    created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_password_resets_token (token_hash),
    CONSTRAINT fk_password_resets_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS payments (
    id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id     INT UNSIGNED NOT NULL,
    vehicle_id  INT UNSIGNED NULL,
    kind        ENUM('deposit','purchase','other') NOT NULL DEFAULT 'purchase',
    amount      DECIMAL(12,2) NULL,
    reference   VARCHAR(60)   NULL,
    file_path   VARCHAR(255)  NOT NULL COMMENT 'Private: served through admin/proof.php',
    file_type   VARCHAR(60)   NULL,
    status      ENUM('pending','approved','rejected') NOT NULL DEFAULT 'pending',
    note        VARCHAR(255)  NULL COMMENT 'Shown to the bidder',
    created_at  DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    decided_at  DATETIME      NULL,
    decided_by  INT UNSIGNED  NULL,
    KEY idx_payments_status (status, created_at),
    CONSTRAINT fk_payments_user    FOREIGN KEY (user_id)    REFERENCES users(id)    ON DELETE CASCADE,
    CONSTRAINT fk_payments_vehicle FOREIGN KEY (vehicle_id) REFERENCES vehicles(id) ON DELETE SET NULL,
    CONSTRAINT fk_payments_admin   FOREIGN KEY (decided_by) REFERENCES users(id)    ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS announcements (
    id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    message    VARCHAR(255) NOT NULL,
    is_active  TINYINT(1)   NOT NULL DEFAULT 1,
    sort_order INT          NOT NULL DEFAULT 0,
    created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_announcements_active (is_active, sort_order)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS email_log (
    id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    kind        VARCHAR(40)  NOT NULL COMMENT 'welcome, bid, outbid, won, enquiry, custom, bulk, test',
    recipient   VARCHAR(190) NOT NULL,
    name        VARCHAR(150) NULL,
    subject     VARCHAR(255) NOT NULL,
    status      ENUM('sent','failed','skipped') NOT NULL DEFAULT 'sent',
    error       VARCHAR(255) NULL,
    user_id     INT UNSIGNED NULL,
    vehicle_id  INT UNSIGNED NULL,
    created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_email_log_created (created_at),
    KEY idx_email_log_kind (kind, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS settings (
    name       VARCHAR(80)  NOT NULL PRIMARY KEY,
    value      TEXT         NULL,
    updated_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS news_articles (
    id           INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    source       VARCHAR(120) NOT NULL COMMENT 'Publication the article belongs to',
    source_url   VARCHAR(255) NULL COMMENT 'The feed it came from',
    url          VARCHAR(500) NOT NULL COMMENT 'The original article',
    url_hash     CHAR(32)     NOT NULL,
    title        VARCHAR(255) NOT NULL,
    excerpt      TEXT         NULL,
    image_url    VARCHAR(500) NULL,
    published_at DATETIME     NULL,
    fetched_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    status       ENUM('visible','hidden') NOT NULL DEFAULT 'visible',
    UNIQUE KEY uq_news_url (url_hash),
    KEY idx_news_published (status, published_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS dealers (
    id             INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name           VARCHAR(150) NOT NULL,
    contact_name   VARCHAR(120) NULL,
    email          VARCHAR(190) NULL,
    phone          VARCHAR(40)  NULL,
    feed_url       VARCHAR(500) NULL COMMENT 'Their stock feed (CSV, XML or JSON), when their system has one',
    notes          TEXT         NULL,
    sync_enabled   TINYINT(1)   NOT NULL DEFAULT 1 COMMENT 'Fetch the feed link every night',
    new_mode       VARCHAR(10)  NOT NULL DEFAULT 'flag' COMMENT 'New vehicles in the feed: flag (pick them) or draft (bring all in)',
    new_waiting    INT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Vehicles in the latest feed not taken yet',
    feed_count     INT UNSIGNED NULL COMMENT 'Vehicles in the last good feed, to spot a broken one',
    last_batch     VARCHAR(60)  NULL COMMENT 'The latest loaded feed, for the picker',
    last_synced_at DATETIME     NULL,
    last_sync_report VARCHAR(600) NULL,
    last_loaded_at DATETIME     NULL,
    created_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS blog_posts (
    id               INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    slug             VARCHAR(190) NOT NULL,
    title            VARCHAR(190) NOT NULL,
    meta_title       VARCHAR(70)  NULL COMMENT 'The title Google shows, up to about 60 characters',
    meta_description VARCHAR(170) NULL,
    focus_keyword    VARCHAR(120) NULL COMMENT 'The search the article is written to rank for',
    topic_key        VARCHAR(120) NULL COMMENT 'Which planned topic it covers, so a topic is not written twice',
    excerpt          TEXT         NULL,
    body_html        MEDIUMTEXT   NOT NULL,
    faq_json         TEXT         NULL COMMENT 'JSON [{q, a}]: shown under the article and given to Google as FAQ',
    lot_filter       VARCHAR(255) NULL COMMENT 'JSON {category, make, model}: the lots listed under the article',
    image_url        VARCHAR(500) NULL,
    image_alt        VARCHAR(255) NULL,
    image_credit     VARCHAR(120) NULL COMMENT 'Unsplash photographer',
    image_credit_url VARCHAR(255) NULL,
    image_source_id  VARCHAR(40)  NULL COMMENT 'Unsplash photo id, so a photo is not used twice',
    status           ENUM('draft','published') NOT NULL DEFAULT 'draft',
    views            INT UNSIGNED NOT NULL DEFAULT 0,
    written_by       VARCHAR(80)  NULL COMMENT 'AI model, or the admin who wrote it',
    published_at     DATETIME     NULL,
    created_at       DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at       DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_blog_slug (slug),
    KEY idx_blog_published (status, published_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS import_runs (
    id                 INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    source             VARCHAR(190) NOT NULL,
    vehicles_found     INT UNSIGNED NOT NULL DEFAULT 0,
    vehicles_created   INT UNSIGNED NOT NULL DEFAULT 0,
    vehicles_updated   INT UNSIGNED NOT NULL DEFAULT 0,
    images_downloaded  INT UNSIGNED NOT NULL DEFAULT 0,
    log                MEDIUMTEXT   NULL,
    created_at         DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Messages the site sends buyers on its own (includes/buyer-messages.php): "your lot closes
-- soon" to watchers and outbid bidders, and "how was it?" review requests after a sale. One
-- row per person, lot and kind, so nobody gets the same message twice; the office can follow
-- up on WhatsApp from Admin → Buyer messages.
CREATE TABLE IF NOT EXISTS buyer_messages (
    id           INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    kind         VARCHAR(20)  NOT NULL COMMENT 'closing, review',
    vehicle_id   INT UNSIGNED NOT NULL,
    user_id      INT UNSIGNED NULL,
    name         VARCHAR(150) NULL,
    email        VARCHAR(190) NULL,
    phone        VARCHAR(40)  NULL,
    email_status ENUM('sent','failed','skipped') NOT NULL DEFAULT 'skipped',
    whatsapp_at  DATETIME     NULL COMMENT 'when the office sent the WhatsApp',
    created_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_buyer_message (kind, vehicle_id, email),
    KEY idx_buyer_messages_kind (kind, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS buyer_leads (
    id                INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    phone             VARCHAR(20)  NOT NULL COMMENT 'WhatsApp number as wa.me wants it: 27821234567',
    name              VARCHAR(150) NOT NULL,
    email             VARCHAR(190) NULL,
    interest          ENUM('cars','trucks','plant') NULL COMMENT 'cars & bakkies, trucks & trailers, plant & farm',
    vehicle_id        INT UNSIGNED NULL COMMENT 'The vehicle they last asked about',
    vehicle_title     VARCHAR(190) NULL COMMENT 'Kept even if the vehicle is later removed',
    source            VARCHAR(40)  NOT NULL DEFAULT 'enquiry' COMMENT 'enquiry type, or manual',
    enquiries         INT UNSIGNED NOT NULL DEFAULT 0,
    notes             VARCHAR(255) NULL,
    ref_code          VARCHAR(12)  NULL COMMENT 'Their own Bring a buyer code, for people without an account',
    referred_code     VARCHAR(12)  NULL COMMENT 'The Bring a buyer code they arrived with',
    reward_paid_at    DATETIME     NULL COMMENT 'When the person who brought them was rewarded',
    opted_out_at      DATETIME     NULL COMMENT 'Asked us to stop: never message again',
    last_campaign     VARCHAR(10)  NULL COMMENT 'The week of the last campaign sent, e.g. 2026-W44',
    last_contacted_at DATETIME     NULL,
    first_seen_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    last_seen_at      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_buyer_leads_phone (phone),
    UNIQUE KEY uq_buyer_leads_ref (ref_code),
    KEY idx_buyer_leads_referred (referred_code),
    KEY idx_buyer_leads_interest (interest, opted_out_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS max_bids (
    id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    vehicle_id    INT UNSIGNED NOT NULL,
    user_id       INT UNSIGNED NOT NULL COMMENT 'The customer the office bids for',
    max_amount    DECIMAL(12,2) NOT NULL COMMENT 'Bid for them automatically up to this',
    channel       VARCHAR(10)  NOT NULL DEFAULT 'phone',
    created_by    INT UNSIGNED NULL COMMENT 'Staff member who set it',
    active        TINYINT(1)   NOT NULL DEFAULT 1,
    exhausted_at  DATETIME     NULL COMMENT 'Outbid past the maximum: phone them',
    called_at     DATETIME     NULL COMMENT 'The office phoned them about it',
    created_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_max_bids (vehicle_id, user_id),
    KEY idx_max_bids_vehicle (vehicle_id, active)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS lot_followers (
    id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    vehicle_id    INT UNSIGNED NOT NULL,
    lead_id       INT UNSIGNED NOT NULL COMMENT 'buyer_leads: name and WhatsApp number',
    created_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    notified_at   DATETIME     NULL COMMENT 'The office sent the closing message',
    UNIQUE KEY uq_lot_followers (vehicle_id, lead_id),
    KEY idx_lot_followers_lead (lead_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Careers: intakes for entry-level advertisers. Applicants get their own link; three successful
-- leads earn an interview for a permanent position (includes/careers.php, careers.php, admin/careers.php).
CREATE TABLE IF NOT EXISTS career_intakes (
    id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    title       VARCHAR(150) NOT NULL,
    role        VARCHAR(150) NOT NULL DEFAULT 'Advertising Associate (entry level)',
    location    VARCHAR(150) NOT NULL DEFAULT 'Work from anywhere in SADC · Centurion head office',
    summary     TEXT         NULL,
    opens_on    DATE         NOT NULL,
    closes_on   DATE         NOT NULL,
    places      INT UNSIGNED NOT NULL DEFAULT 20,
    leads_needed TINYINT UNSIGNED NOT NULL DEFAULT 3,
    is_open     TINYINT(1)   NOT NULL DEFAULT 1,
    created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS career_applications (
    id           INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    intake_id    INT UNSIGNED NULL,
    token        CHAR(32)     NOT NULL,
    ref_code     VARCHAR(12)  NOT NULL,
    first_name   VARCHAR(80)  NOT NULL,
    last_name    VARCHAR(80)  NOT NULL,
    email        VARCHAR(190) NOT NULL,
    phone        VARCHAR(40)  NOT NULL,
    country      CHAR(2)      NOT NULL DEFAULT 'ZA',
    city         VARCHAR(120) NULL,
    languages    VARCHAR(190) NULL,
    channels     VARCHAR(255) NULL COMMENT 'Where they will advertise: WhatsApp, Facebook, TikTok, word of mouth…',
    pitch        TEXT         NULL COMMENT 'Why they will bring results',
    cv_path      VARCHAR(255) NULL,
    status       ENUM('pending','active','earned','interview','hired','closed','rejected') NOT NULL DEFAULT 'pending',
    has_bank     TINYINT(1)   NOT NULL DEFAULT 0 COMMENT 'Said on applying: a bank account in their own name',
    bank_name    VARCHAR(120) NULL,
    bank_holder  VARCHAR(150) NULL,
    bank_account VARCHAR(40)  NULL,
    bank_branch  VARCHAR(30)  NULL,
    bank_swift   VARCHAR(15)  NULL,
    bank_type    VARCHAR(30)  NULL,
    bank_updated_at DATETIME  NULL,
    commission_rate DECIMAL(4,2) NOT NULL DEFAULT 8.00,
    approved_at  DATETIME     NULL,
    vacancy_id   INT UNSIGNED NULL COMMENT 'The role they are working towards (career_vacancies)',
    answers      TEXT         NULL COMMENT 'JSON: the short interview questions on the application',
    review_rating TINYINT UNSIGNED NULL COMMENT '1-5, given by the office when reviewing',
    interview_rating TINYINT UNSIGNED NULL COMMENT '1-5, after the interview',
    interview_notes TEXT      NULL,
    academy      TEXT         NULL COMMENT 'JSON: Momentum Academy lessons passed',
    referred_by  INT UNSIGNED NULL COMMENT 'The candidate who invited them (Bring a friend)',
    consent_at   DATETIME     NULL COMMENT 'POPIA: agreed to the Careers privacy note',
    tax_number   VARCHAR(30)  NULL,
    interview_at DATETIME     NULL,
    interview_where VARCHAR(190) NULL,
    notes        TEXT         NULL,
    created_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at   DATETIME     NULL ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_career_token (token),
    UNIQUE KEY uq_career_ref (ref_code),
    KEY idx_career_email (email)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS career_leads (
    id             INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    application_id INT UNSIGNED NOT NULL,
    kind           ENUM('registration','enquiry','manual') NOT NULL,
    user_id        INT UNSIGNED NULL,
    enquiry_id     INT UNSIGNED NULL,
    name           VARCHAR(150) NOT NULL,
    phone          VARCHAR(40)  NULL,
    email          VARCHAR(190) NULL,
    detail         VARCHAR(255) NULL,
    status         ENUM('pending','successful','rejected') NOT NULL DEFAULT 'pending',
    decided_at     DATETIME     NULL,
    created_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_career_leads_app (application_id, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Careers: screenshots applicants upload as proof they advertised (kept private, see .htaccess).
CREATE TABLE IF NOT EXISTS career_proofs (
    id             INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    application_id INT UNSIGNED NOT NULL,
    vehicle_id     INT UNSIGNED NULL,
    platform       VARCHAR(30)  NOT NULL DEFAULT 'whatsapp',
    note           VARCHAR(255) NULL,
    file_path      VARCHAR(255) NOT NULL,
    thumb_path     VARCHAR(255) NULL,
    created_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_career_proofs_app (application_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Careers: open roles. Whatever the role, every candidate starts on the entry-level route
-- (approval, own link, 3 successful leads) to earn the interview for it.
CREATE TABLE IF NOT EXISTS career_vacancies (
    id           INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    title        VARCHAR(150) NOT NULL,
    slug         VARCHAR(160) NOT NULL,
    department   VARCHAR(80)  NULL,
    location     VARCHAR(150) NOT NULL DEFAULT 'Randfontein',
    job_type     VARCHAR(40)  NOT NULL DEFAULT 'Permanent',
    pay          VARCHAR(150) NULL,
    summary      VARCHAR(255) NULL,
    description  TEXT         NULL COMMENT 'About the role (paragraphs)',
    duties       TEXT         NULL,
    requirements TEXT         NULL,
    nice_to_have TEXT         NULL,
    places       INT UNSIGNED NOT NULL DEFAULT 30 COMMENT 'Applicants this role takes (declined and closed ones free a place)',
    closes_on    DATE         NULL,
    is_open      TINYINT(1)   NOT NULL DEFAULT 1,
    sort_order   INT          NOT NULL DEFAULT 0,
    created_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_vacancy_slug (slug)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Careers: hiring documents (ID copy, proof of address, bank letter, contract…), kept private.
CREATE TABLE IF NOT EXISTS career_documents (
    id             INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    application_id INT UNSIGNED NOT NULL,
    kind           VARCHAR(30)  NOT NULL,
    file_path      VARCHAR(255) NOT NULL,
    original_name  VARCHAR(190) NULL,
    from_office    TINYINT(1)   NOT NULL DEFAULT 0 COMMENT '1 = the contract the office sent to sign',
    status         ENUM('pending','accepted','rejected') NOT NULL DEFAULT 'pending',
    note           VARCHAR(255) NULL,
    created_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_career_docs_app (application_id, kind)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Careers: commission per sale, from estimate to confirmed to paid.
CREATE TABLE IF NOT EXISTS career_commissions (
    id             INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    application_id INT UNSIGNED NOT NULL,
    vehicle_id     INT UNSIGNED NOT NULL,
    vehicle        VARCHAR(190) NOT NULL,
    buyer          VARCHAR(100) NULL,
    sale_price     DECIMAL(12,2) NOT NULL DEFAULT 0,
    rate           DECIMAL(5,2)  NOT NULL DEFAULT 8.00,
    amount         DECIMAL(12,2) NOT NULL DEFAULT 0,
    sold_at        DATETIME      NULL,
    status         ENUM('estimate','confirmed','paid','cancelled') NOT NULL DEFAULT 'estimate',
    confirmed_at   DATETIME      NULL,
    paid_at        DATE          NULL,
    paid_ref       VARCHAR(60)   NULL,
    note           VARCHAR(255)  NULL,
    created_at     DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_career_commission (application_id, vehicle_id),
    KEY idx_career_commission_status (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS viewing_bookings (
    id           INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id      INT UNSIGNED  NOT NULL,
    vehicle_id   INT UNSIGNED  NULL COMMENT 'The won vehicle, for a collection; NULL for a general preview',
    kind         ENUM('preview','collect') NOT NULL DEFAULT 'preview' COMMENT 'preview = viewing day slot; collect = view & collect a won vehicle',
    visit_date   DATE          NOT NULL,
    visit_time   VARCHAR(5)    NOT NULL,
    mechanic     TINYINT(1)    NOT NULL DEFAULT 0 COMMENT 'Bringing a trusted mechanic',
    note         VARCHAR(300)  NULL,
    status       ENUM('requested','offered','confirmed','cancelled') NOT NULL DEFAULT 'requested',
    slots        TEXT          NULL COMMENT 'JSON [[date, time], …] the office offered',
    office_note  VARCHAR(400)  NULL,
    created_at   DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at   DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    KEY idx_viewing_date (visit_date, status),
    KEY idx_viewing_user (user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Visits to the public pages (Admin → Traffic). No names and no IP addresses are stored:
-- `visitor` is a one-way daily fingerprint, so the same person counts once a day.
CREATE TABLE IF NOT EXISTS page_views (
    id          BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    viewed_on   DATE         NOT NULL,
    viewed_at   DATETIME     NOT NULL,
    path        VARCHAR(190) NOT NULL,
    vehicle_id  INT UNSIGNED NULL,
    source      VARCHAR(40)  NOT NULL DEFAULT 'direct' COMMENT 'google, facebook, instagram, tiktok, whatsapp, other site, direct, or a utm_source',
    ref_host    VARCHAR(120) NULL,
    device      VARCHAR(10)  NOT NULL DEFAULT 'desktop',
    visitor     CHAR(16)     NOT NULL,
    KEY idx_views_day (viewed_on),
    KEY idx_views_path (path),
    KEY idx_views_vehicle (vehicle_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
