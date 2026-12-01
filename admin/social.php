<?php
/**
 * Admin → Social media.
 *
 * Top: today's lot of the day with a caption written for each platform, ready to copy,
 * plus the photo and one-tap share buttons — for TikTok, WhatsApp and Facebook groups,
 * which no system is allowed to post to — and a field-by-field Facebook Marketplace listing.
 * Below: connect the Facebook Page, Instagram and a Telegram channel so the site posts to
 * them by itself every day, and the log of what it posted.
 */
require_once dirname(__DIR__) . '/config.php';
require_admin();

if (!has_tables('social_posts', 'settings')) {
    $admin_title = 'Social media';
    $admin_nav = 'social';
    require APP_ROOT . '/includes/admin-header.php';
    echo database_update_notice('Social media');
    require APP_ROOT . '/includes/admin-footer.php';
    exit;
}

// The AI captions are asked for one platform at a time once the page is showing (the script at
// the bottom), so a slow or busy Groq never holds the page up.
if (input('ai_caption') !== '') {
    header('Content-Type: application/json');
    $target = find_vehicle(input('lot'));
    $platform = input('ai_caption');
    if (!$target || !in_array($platform, ['facebook', 'instagram', 'tiktok', 'whatsapp'], true)) {
        exit(json_encode(['caption' => '']));
    }
    session_write_close();   // the other three captions are fetched at the same time
    @set_time_limit(40);
    $aiText = social_ai_caption($target, $platform, social_link($target, $platform));
    exit(json_encode(['caption' => $aiText !== '' ? social_with_register($aiText, $platform) : '']));
}

if (is_post()) {
    require_csrf();
    $action = input('action');

    if ($action === 'meta_app') {
        set_setting('social_meta_app_id', preg_replace('/\D/', '', input('meta_app_id')) ?? '');
        set_setting('social_meta_config_id', preg_replace('/\D/', '', input('meta_config_id')) ?? '');
        if (trim((string) ($_POST['meta_app_secret'] ?? '')) !== '') {
            set_setting('social_meta_app_secret', trim((string) $_POST['meta_app_secret']));
        }
        $meta = social_meta_config();
        if ($meta['app_id'] !== '' && $meta['app_secret'] !== '' && input('then_connect') !== '') {
            redirect(url('admin/social-connect.php'));
        }
        flash('success', 'Saved the Meta app details.');
        redirect(url('admin/social.php') . '#connect');
    }
    if ($action === 'check_meta') {
        $check = social_meta_token_check();
        flash($check['ok'] && ($check['missing_instagram'] === [] || social_config()['instagram_id'] === '') ? 'success' : 'error', social_meta_token_report($check));
        redirect(url('admin/social.php') . '#connect');
    }
    if ($action === 'connect') {
        set_setting('social_facebook_page', preg_replace('/\D/', '', input('facebook_page')) ?? '');
        set_setting('social_instagram_id', preg_replace('/\D/', '', input('instagram_id')) ?? '');
        set_setting('social_telegram_chat', mb_substr(trim(input('telegram_chat')), 0, 100));
        // Secrets are only replaced when something new is typed, and can be cleared on purpose.
        foreach (['facebook_token', 'telegram_token'] as $secret) {
            if (input('clear_' . $secret) !== '') {
                set_setting('social_' . $secret, '');
            } elseif (trim((string) ($_POST[$secret] ?? '')) !== '') {
                set_setting('social_' . $secret, trim((string) $_POST[$secret]));
            }
        }
        foreach (['facebook', 'instagram', 'telegram'] as $platform) {
            set_setting('social_auto_' . $platform, input('auto_' . $platform) !== '' ? '1' : '0');
        }
        flash('success', 'Saved.');
    } elseif ($action === 'tiktok') {
        set_setting('social_tiktok_client_key', mb_substr(trim(input('tiktok_client_key')), 0, 100));
        if (trim((string) ($_POST['tiktok_client_secret'] ?? '')) !== '') {
            set_setting('social_tiktok_client_secret', trim((string) $_POST['tiktok_client_secret']));
        }
        set_setting('social_tiktok_mode', input('tiktok_mode') === 'direct' ? 'direct' : 'inbox');
        set_setting('social_auto_tiktok', input('auto_tiktok') !== '' ? '1' : '0');
        $verifyFile = basename(trim(input('tiktok_verify_file')));
        set_setting('social_tiktok_verify_file', preg_match('/^tiktok[A-Za-z0-9]+\.txt$/', $verifyFile) ? $verifyFile : '');
        set_setting('social_tiktok_verify_content', mb_substr(trim(input('tiktok_verify_content')), 0, 255));
        if (input('disconnect_tiktok') !== '') {
            foreach (['access_token', 'refresh_token', 'expires', 'open_id', 'name'] as $key) {
                set_setting('social_tiktok_' . $key, '');
            }
        }
        if (input('then_connect') !== '' && tiktok_config()['client_key'] !== '' && tiktok_config()['client_secret'] !== '') {
            redirect(url('admin/tiktok-connect.php'));
        }
        flash('success', 'Saved the TikTok settings.');
        redirect(url('admin/social.php') . '#tiktok');
    } elseif ($action === 'reels') {
        set_setting('social_lot_format', input('social_lot_format') === 'photos' ? 'photos' : 'reel');
        flash('success', input('social_lot_format') === 'photos' ? 'Daily posts go out as photo carousels.' : 'Daily posts go out as Reels where a video can be made.');
        redirect(url('admin/social.php') . '#reels');
    } elseif ($action === 'install_ffmpeg') {
        $problem = ffmpeg_install();
        flash($problem === '' ? 'success' : 'error', $problem === ''
            ? 'The video encoder is installed: Reels are now made on this server, free and without a monthly limit.'
            : 'The video encoder could not be installed: ' . $problem);
        redirect(url('admin/social.php') . '#reels');
    } elseif ($action === 'find_ffmpeg') {
        flash(ffmpeg_path(true) !== '' ? 'success' : 'error', ffmpeg_path() !== '' ? 'Found the video encoder at ' . ffmpeg_path() . '.' : 'No working video encoder on this server yet.');
        redirect(url('admin/social.php') . '#reels');
    } elseif ($action === 'weekly_video') {
        set_setting('social_video_queued', '1');
        flash('success', 'Queued. The cron job makes the video and posts it within 15 minutes (it takes a few minutes); '
            . 'the result shows under "What the site has posted".');
        redirect(url('admin/social.php') . '#weekly');
    } elseif (in_array($action, ['share_guide', 'share_news', 'share_results', 'share_spotlight'], true)) {
        job_queue($action);
        flash('success', job_queued_message(['share_guide' => 'sharing the newest guide', 'share_news' => 'sharing a motoring story',
            'share_results' => 'posting the weekly results card', 'share_spotlight' => 'posting an area or budget spotlight'][$action]));
        redirect(url('admin/social.php') . '#weekly');
    } elseif ($action === 'groq') {
        if (input('clear_groq_key') !== '') {
            set_setting('groq_api_key', '');
        } elseif (trim((string) ($_POST['groq_api_key'] ?? '')) !== '') {
            set_setting('groq_api_key', trim((string) $_POST['groq_api_key']));
        }
        set_setting('social_ai_captions', input('social_ai_captions') !== '' ? '1' : '0');
        // Only a model this key can use: the one chosen if it is on offer, else the best one that is.
        groq_available_models(true);
        set_setting('groq_model', groq_best_model(trim(input('groq_model'))));
        if (groq_ready()) {
            $error = '';
            $reply = groq_chat([['role' => 'user', 'content' => 'Reply with the single word: ready']], $error, 10);
            $model = groq_config()['model'];
            flash($reply !== '' ? 'success' : 'error', $reply !== ''
                ? 'Saved. Groq is answering with ' . (groq_available_models()[$model] ?? $model) . ' — the captions above are now written by AI.'
                : 'Saved, but Groq did not answer: ' . $error . ' The written template is used until it does.');
        } else {
            flash('success', 'Saved. Captions use the written template.');
        }
        redirect(url('admin/social.php') . '#groq');
    } elseif ($action === 'youtube_showcase') {
        job_queue('youtube_showcase');
        flash('success', job_queued_message('making and uploading the website showcase Short'));
        redirect(url('admin/social.php') . '#youtube');
    } elseif ($action === 'youtube') {
        set_setting('social_youtube_privacy', in_array(input('youtube_privacy'), ['public', 'unlisted', 'private'], true) ? input('youtube_privacy') : 'public');
        set_setting('social_auto_youtube', input('auto_youtube') !== '' ? '1' : '0');
        if (input('disconnect_youtube') !== '') {
            foreach (['refresh_token', 'access_token', 'expires', 'channel'] as $key) {
                set_setting('social_youtube_' . $key, '');
            }
        }
        if (input('then_connect') !== '') {
            redirect(url('admin/youtube-connect.php'));
        }
        flash('success', 'Saved the YouTube settings.');
        redirect(url('admin/social.php') . '#youtube');
    } elseif ($action === 'post') {
        // Posting everywhere (a YouTube Short and Reels are made too) takes minutes: the cron does it.
        $kind = input('kind') === 'closing' ? 'closing' : 'lot';
        job_queue('social_post', ['kind' => $kind, 'platform' => input('platform')], $kind === 'closing' ? 'Post the closing-soon roundup' : 'Post the lot of the day');
        flash('success', job_queued_message($kind === 'closing' ? 'posting the closing-soon roundup' : 'posting the lot of the day'));
    }
    redirect(url('admin/social.php'));
}

// Which lot to write captions for: today's pick, or one chosen from the list.
$chosen = input('lot') !== '' ? find_vehicle(input('lot')) : null;
$lot = $chosen ?: social_pick_lot();
$openLots = fetch_vehicles("v.status = 'active' AND v.auction_ends_at > NOW()", [], 'v.auction_ends_at ASC', 200);
$closing = social_closing_lots();
$config = social_config();
$meta = social_meta_config();
$pagesToPick = $_SESSION['social_meta_pages'] ?? [];
$posts = social_recent_posts();

// Only captions Groq has already written are used here; the rest show the template at once and
// are swapped for the AI version by the script at the bottom when it arrives.
$captions = [];
$aiPending = [];
if ($lot) {
    foreach (['facebook' => 'Facebook', 'instagram' => 'Instagram', 'tiktok' => 'TikTok', 'whatsapp' => 'WhatsApp'] as $key => $label) {
        $written = social_ai_caption($lot, $key, social_link($lot, $key), true);
        $captions[$key] = [$label, social_with_register($written !== '' ? $written : social_caption_template($lot, $key, social_link($lot, $key)), $key)];
        if ($written === '' && groq_ready()) {
            $aiPending[] = $key;
        }
    }
}
$marketplace = $lot ? social_marketplace_listing($lot) : null;
$marketplacePhotos = $lot ? social_photos([$lot], 'facebook') : [];
$closingCaption = $closing ? social_with_register(social_closing_caption($closing, 'facebook'), 'facebook') : '';
$closingWhatsapp = $closing ? social_with_register(social_closing_caption($closing, 'whatsapp'), 'whatsapp') : '';

$admin_title = 'Social media';
$admin_nav = 'social';
require APP_ROOT . '/includes/admin-header.php';
?>

<div class="stat-cards">
    <?php foreach (SOCIAL_PLATFORMS as $platform => $label): ?>
        <div class="stat-card">
            <div class="num" style="font-size:1.5rem"><?= social_connected($platform) ? ($config['auto'][$platform] ? 'Auto' : 'Connected') : 'Off' ?></div>
            <div class="label"><?= e($label) ?></div>
        </div>
    <?php endforeach; ?>
    <div class="stat-card"><div class="num" style="font-size:1.5rem">You</div><div class="label">TikTok, WhatsApp &amp; Marketplace (copy below)</div></div>
</div>

<?php if ($lot): ?>
<div class="admin-card">
    <div style="display:flex;justify-content:space-between;gap:12px;flex-wrap:wrap;align-items:center">
        <h2 style="margin:0"><?= $chosen ? 'Captions for' : 'Lot of the day:' ?> <?= e(vehicle_title($lot)) ?></h2>
        <form method="get" class="inline-form" style="gap:8px">
            <select class="select" name="lot" onchange="this.form.submit()" aria-label="Write captions for another lot">
                <option value="">Today's pick</option>
                <?php foreach ($openLots as $row): ?>
                    <option value="<?= e($row['slug']) ?>"<?= $chosen && $chosen['id'] === $row['id'] ? ' selected' : '' ?>><?= e(vehicle_title($row)) ?> — closes <?= e(format_datetime($row['auction_ends_at'], 'D H:i')) ?></option>
                <?php endforeach; ?>
            </select>
        </form>
    </div>

    <div class="form-grid mt-2" style="grid-template-columns:minmax(220px,320px) 1fr;align-items:start">
        <div>
            <img src="<?= e(social_photo($lot)) ?>" alt="" style="width:100%;border-radius:10px;display:block">
            <div class="row mt-2" style="gap:8px;flex-wrap:wrap">
                <a class="btn btn-outline btn-sm" href="<?= e(social_photo($lot)) ?>" target="_blank" rel="noopener" download><i class="fa-solid fa-download"></i> Photo</a>
                <a class="btn btn-outline btn-sm" href="<?= e(vehicle_url($lot)) ?>" target="_blank"><i class="fa-solid fa-up-right-from-square"></i> Lot page</a>
                <a class="btn btn-brand btn-sm" target="_blank" rel="noopener" href="https://wa.me/?text=<?= rawurlencode($captions['whatsapp'][1]) ?>"><i class="fa-brands fa-whatsapp"></i> WhatsApp</a>
                <a class="btn btn-outline btn-sm" target="_blank" rel="noopener" href="https://www.facebook.com/sharer/sharer.php?u=<?= rawurlencode(social_link($lot, 'facebook')) ?>"><i class="fa-brands fa-facebook-f"></i> Share</a>
            </div>
            <p class="help mt-2"><strong>TikTok:</strong> film a 15–30 second walk-around (start the engine, show the cab), put the price on
               screen, paste the TikTok caption. <strong>WhatsApp Status:</strong> save the photo, post it, paste the WhatsApp caption.</p>
        </div>
        <div class="form-grid" style="grid-template-columns:1fr 1fr">
            <?php foreach ($captions as $key => [$label, $text]): ?>
                <div class="field">
                    <label for="cap-<?= e($key) ?>"><?= e($label) ?><?php if (in_array($key, $aiPending, true)): ?> <span class="help" data-ai-note="<?= e($key) ?>"><i class="fa-solid fa-pen-nib fa-fade"></i> AI is writing…</span><?php endif; ?></label>
                    <textarea class="textarea" id="cap-<?= e($key) ?>" rows="11" readonly style="font-size:.85rem"<?= in_array($key, $aiPending, true) ? ' data-ai-caption="' . e($key) . '" data-ai-lot="' . e((string) $lot['slug']) . '"' : '' ?>><?= e($text) ?></textarea>
                    <button type="button" class="btn btn-outline btn-sm mt-1" data-copy-from="#cap-<?= e($key) ?>"><i class="fa-regular fa-copy"></i> Copy <?= e($label) ?> caption</button>
                </div>
            <?php endforeach; ?>
        </div>
    </div>

    <?php if (array_filter(array_keys(SOCIAL_PLATFORMS), 'social_connected')): ?>
        <form method="post" class="inline-form mt-2" style="gap:8px">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="post">
            <input type="hidden" name="kind" value="lot">
            <button class="btn btn-brand" type="submit" data-confirm="Post today's lot of the day to every connected account now?"><i class="fa-solid fa-bullhorn"></i> Post lot of the day now</button>
            <span class="help">Posts today's pick (not the one chosen above) to every connected account, even if it already posted today.</span>
        </form>
    <?php endif; ?>
</div>

<div class="admin-card" id="marketplace">
    <h2 style="margin:0">Facebook Marketplace: <?= e(vehicle_title($lot)) ?></h2>
    <p class="help">Marketplace cannot be posted to automatically. On Facebook: <strong>Marketplace → Create new listing →
       Vehicle for sale</strong>, add the photos below, then copy each field across. Use the lot picker above to switch vehicle.</p>
    <div class="row mt-2" style="gap:8px;flex-wrap:wrap">
        <?php foreach ($marketplacePhotos as $i => $photo): ?>
            <a href="<?= e($photo) ?>" target="_blank" rel="noopener" download title="Photo <?= $i + 1 ?>">
                <img src="<?= e($photo) ?>" alt="Photo <?= $i + 1 ?>" style="width:84px;height:64px;object-fit:cover;border-radius:6px;display:block">
            </a>
        <?php endforeach; ?>
    </div>
    <p class="help">Tap a photo to open or save it. Marketplace takes up to 20.</p>
    <div class="form-grid mt-2" style="grid-template-columns:repeat(auto-fill,minmax(220px,1fr))">
        <?php $n = 0; foreach ($marketplace['fields'] as $label => $value): $n++; ?>
            <div class="field">
                <label for="mp-<?= $n ?>"><?= e($label) ?></label>
                <div class="row" style="gap:6px">
                    <input class="input" id="mp-<?= $n ?>" value="<?= e($value) ?>" readonly>
                    <button type="button" class="btn btn-outline btn-sm" data-copy-from="#mp-<?= $n ?>" aria-label="Copy <?= e($label) ?>"><i class="fa-regular fa-copy"></i></button>
                </div>
            </div>
        <?php endforeach; ?>
    </div>
    <div class="field mt-2">
        <label for="mp-description">Description</label>
        <textarea class="textarea" id="mp-description" rows="12" readonly style="font-size:.85rem"><?= e($marketplace['description']) ?></textarea>
        <button type="button" class="btn btn-outline btn-sm mt-1" data-copy-from="#mp-description"><i class="fa-regular fa-copy"></i> Copy description</button>
    </div>
</div>
<?php else: ?>
<div class="admin-card"><p class="mb-0">There are no open lots with photos, so there is nothing to post today.</p></div>
<?php endif; ?>

<div class="admin-card">
    <h2>Closing soon — one link for everything</h2>
    <p>Share <a href="<?= url('closing-soon.php') ?>" target="_blank"><code><?= e(absolute_url('closing-soon.php')) ?></code></a>
       in WhatsApp groups, Facebook groups and your TikTok and Instagram bio. It always shows what ends in the next 48 hours,
       with live countdowns. <?= count($closing) ?> <?= count($closing) === 1 ? 'lot closes' : 'lots close' ?> in the next 30 hours.</p>
    <?php if ($closing): ?>
        <div class="form-grid" style="grid-template-columns:1fr 1fr">
            <div class="field">
                <label for="cap-closing">Facebook / Telegram</label>
                <textarea class="textarea" id="cap-closing" rows="10" readonly style="font-size:.85rem"><?= e($closingCaption) ?></textarea>
                <button type="button" class="btn btn-outline btn-sm mt-1" data-copy-from="#cap-closing"><i class="fa-regular fa-copy"></i> Copy</button>
            </div>
            <div class="field">
                <label for="cap-closing-wa">WhatsApp groups</label>
                <textarea class="textarea" id="cap-closing-wa" rows="10" readonly style="font-size:.85rem"><?= e($closingWhatsapp) ?></textarea>
                <a class="btn btn-brand btn-sm mt-1" target="_blank" rel="noopener" href="https://wa.me/?text=<?= rawurlencode($closingWhatsapp) ?>"><i class="fa-brands fa-whatsapp"></i> Send on WhatsApp</a>
            </div>
        </div>
    <?php endif; ?>
</div>

<div class="admin-card" id="connect">
    <h2>Connect Facebook and Instagram</h2>
    <?php if ($config['facebook_token'] !== '' && $config['facebook_page'] !== ''): ?>
        <p><span class="status-tag green">connected</span>
           Facebook Page <strong><?= e(setting('social_facebook_name', $config['facebook_page'])) ?></strong><?php if ($config['instagram_id'] !== ''): ?>
           and Instagram <strong><?= e(setting('social_instagram_name') !== '' ? '@' . setting('social_instagram_name') : $config['instagram_id']) ?></strong><?php endif; ?>.
           Press <em>Connect with Facebook</em> again to switch Pages or after changing your Facebook password.</p>
        <form method="post" class="mt-1">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="check_meta">
            <button class="btn btn-outline btn-sm" type="submit"><i class="fa-solid fa-stethoscope"></i> Check Facebook connection</button>
            <span class="help">Asks Facebook which permissions the saved token has, and says what is missing.</span>
        </form>
    <?php else: ?>
        <p>One button: log into Facebook as an admin of the Momentum Page, tick the Page and its Instagram account, and the
           site saves a Page token that never expires. First create the free Meta app below (once, about 10 minutes).</p>
    <?php endif; ?>

    <?php if ($pagesToPick): ?>
        <form method="post" action="<?= url('admin/social-connect.php') ?>" class="mt-1">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="pick">
            <div class="field"><label for="page">Which Page should the site post to?</label>
                <select class="select" id="page" name="page">
                    <?php foreach ($pagesToPick as $id => $page): ?>
                        <option value="<?= e($id) ?>"><?= e($page['name']) ?><?= $page['ig_name'] !== '' ? ' · Instagram @' . e($page['ig_name']) : ' · no Instagram linked' ?></option>
                    <?php endforeach; ?>
                </select></div>
            <button class="btn btn-brand mt-1" type="submit">Use this Page</button>
        </form>
    <?php endif; ?>

    <form method="post" class="mt-2">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="meta_app">
        <div class="form-grid">
            <div class="field"><label for="meta_app_id">Meta app ID</label>
                <input class="input" id="meta_app_id" autocomplete="off" name="meta_app_id" value="<?= e($meta['app_id']) ?>" inputmode="numeric" placeholder="1234567890123456"></div>
            <div class="field"><label for="meta_app_secret">Meta app secret</label>
                <input class="input" id="meta_app_secret" name="meta_app_secret" type="password" autocomplete="new-password" data-lpignore="true"
                       placeholder="<?= $meta['app_secret'] !== '' ? 'Saved — type to replace' : 'App settings → Basic → App secret' ?>"></div>
            <div class="field"><label for="meta_config_id">Configuration ID <span class="help">(only if your app uses Facebook Login for Business)</span></label>
                <input class="input" id="meta_config_id" autocomplete="off" name="meta_config_id" value="<?= e($meta['config_id']) ?>" inputmode="numeric" placeholder="Leave empty unless asked"></div>
        </div>
        <button class="btn btn-brand mt-1" type="submit" name="then_connect" value="1"><i class="fa-brands fa-facebook"></i> Save and connect with Facebook</button>
        <button class="btn btn-outline mt-1" type="submit">Save only</button>
    </form>

    <details class="mt-2"<?= $meta['app_id'] === '' ? ' open' : '' ?>>
        <summary><strong>Creating the Meta app (once)</strong></summary>
        <ol>
            <li>Make sure Instagram is a <em>Business</em> (or Creator) account linked to the Momentum Facebook Page
                (Meta Business Suite → Settings → Instagram accounts, or Instagram → Settings → Account type and tools).</li>
            <li>Go to <strong>developers.facebook.com → My Apps → Create app</strong>. Name it "Momentum Auctions poster" and use your email.
                For the use case choose <em>Manage everything on your Page</em> (if offered, also add <em>Manage messaging &amp; content on Instagram</em>),
                and connect it to the Momentum business portfolio.</li>
            <li><strong>App settings → Basic</strong>: privacy policy URL <code><?= e(absolute_url('privacy.php')) ?></code>,
                user data deletion URL <code><?= e(absolute_url('privacy.php')) ?>#delete</code>, app domain <code><?= e(parse_url(absolute_url(''), PHP_URL_HOST)) ?></code>, category <em>Business</em>. Save.</li>
            <li><strong>Facebook Login → Settings</strong> (under Use cases → Customise): add this to <em>Valid OAuth Redirect URIs</em>:
                <code><?= e(social_meta_redirect_uri()) ?></code></li>
            <li>Using <strong>Facebook Login for Business</strong> (a Configuration ID)? Open <em>Facebook Login for Business → Configurations</em>,
                edit yours, choose <em>User access token</em>, and tick these permissions: <code><?= e(implode(', ', SOCIAL_META_SCOPES)) ?></code>.
                Under assets tick <em>Pages</em> and <em>Instagram accounts</em>. Without <code>pages_manage_posts</code> and
                <code>pages_read_engagement</code> every post fails.</li>
            <li>Copy the <strong>App ID</strong> and <strong>App secret</strong> from App settings → Basic into the boxes above, then press
                <em>Save and connect with Facebook</em>. Tick the Momentum Page and Instagram account when Facebook asks.</li>
        </ol>
        <p class="mb-0">The app can stay in <em>Development</em> mode: you are its admin, so it can post to Pages you manage without Meta's app review.</p>
    </details>
</div>

<form class="admin-card" method="post">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="connect">
    <h2>Post automatically every day</h2>
    <p>Once connected and switched on, the site posts three times a day at the busiest times:
       <?= e(implode(', ', array_map(static fn($time, $kind) => $time . ' ' . (['closing' => 'closing-soon roundup', 'article' => 'an article (guide or one about our services)', 'promo' => 'a promo picture'][$kind] ?? 'a lot of the day'), array_keys(SOCIAL_SCHEDULE), SOCIAL_SCHEDULE))) ?>,
       from the cron job in <code>scripts/social_autopost.php --schedule</code>.
       A lot is never the lot of the day twice until every open lot has had its turn.</p>

    <h3 class="mt-2">Facebook Page and Instagram</h3>
    <p class="help">Filled in by <em>Connect with Facebook</em> above — or paste them by hand.</p>
    <div class="form-grid">
        <div class="field"><label for="facebook_page">Facebook Page ID</label>
            <input class="input" id="facebook_page" autocomplete="off" name="facebook_page" value="<?= e($config['facebook_page']) ?>" inputmode="numeric" placeholder="123456789012345"></div>
        <div class="field"><label for="instagram_id">Instagram Business account ID</label>
            <input class="input" id="instagram_id" autocomplete="off" name="instagram_id" value="<?= e($config['instagram_id']) ?>" inputmode="numeric" placeholder="17841400000000000"></div>
        <div class="field field-full"><label for="facebook_token">Page access token (never expires)</label>
            <input class="input" id="facebook_token" name="facebook_token" type="password" autocomplete="new-password" data-lpignore="true"
                   placeholder="<?= $config['facebook_token'] !== '' ? 'Saved — type to replace' : 'Paste the Page access token' ?>">
            <?php if ($config['facebook_token'] !== ''): ?><label class="check mt-1"><input type="checkbox" name="clear_facebook_token" value="1"> Remove the saved token</label><?php endif; ?>
        </div>
    </div>
    <label class="check"><input type="checkbox" name="auto_facebook" value="1"<?= $config['auto']['facebook'] ? ' checked' : '' ?>> Post to the Facebook Page every day</label>
    <label class="check"><input type="checkbox" name="auto_instagram" value="1"<?= $config['auto']['instagram'] ? ' checked' : '' ?>> Post to Instagram every day</label>

    <h3 class="mt-2">Telegram channel <span class="help">(optional — popular with buyers in Zimbabwe and Zambia)</span></h3>
    <div class="form-grid">
        <div class="field"><label for="telegram_token">Bot token</label>
            <input class="input" id="telegram_token" name="telegram_token" type="password" autocomplete="new-password" data-lpignore="true"
                   placeholder="<?= $config['telegram_token'] !== '' ? 'Saved — type to replace' : '123456:ABC-DEF…' ?>">
            <?php if ($config['telegram_token'] !== ''): ?><label class="check mt-1"><input type="checkbox" name="clear_telegram_token" value="1"> Remove the saved token</label><?php endif; ?>
        </div>
        <div class="field"><label for="telegram_chat">Channel</label>
            <input class="input" id="telegram_chat" name="telegram_chat" value="<?= e($config['telegram_chat']) ?>" placeholder="@momentumauctions"></div>
    </div>
    <label class="check"><input type="checkbox" name="auto_telegram" value="1"<?= $config['auto']['telegram'] ? ' checked' : '' ?>> Post to the Telegram channel every day</label>

    <button class="btn btn-brand mt-2" type="submit"><i class="fa-solid fa-floppy-disk"></i> Save</button>

    <details class="mt-2">
        <summary><strong>Pasting the Facebook details by hand instead (Graph API Explorer)</strong></summary>
        <ol>
            <li>Make sure the Instagram account is a <em>Business</em> account and is linked to the Momentum Facebook Page
                (Instagram → Settings → Account type; Page → Settings → Linked accounts).</li>
            <li>Go to <strong>developers.facebook.com</strong> → My Apps → Create app → <em>Other</em> → <em>Business</em>. Name it "Momentum poster".</li>
            <li>Open <strong>Tools → Graph API Explorer</strong>, pick the app, then <em>Get Page Access Token</em> and tick
                <code>pages_manage_posts</code>, <code>pages_read_engagement</code>, <code>instagram_basic</code> and
                <code>instagram_content_publish</code>. Choose the Momentum Page.</li>
            <li>Paste that token into <strong>Tools → Access Token Debugger</strong> → <em>Extend access token</em>. Then, in the
                Graph API Explorer with the long-lived user token, run <code>me/accounts</code>: the <code>access_token</code>
                next to Momentum there is a Page token that does not expire, and <code>id</code> is the Page ID.</li>
            <li>Run <code>&lt;Page ID&gt;?fields=instagram_business_account</code> — that number is the Instagram Business account ID.</li>
            <li>Paste all three here, tick the boxes, Save, then press <em>Post lot of the day now</em> to test.</li>
        </ol>
        <p><strong>Telegram:</strong> message <code>@BotFather</code> → <code>/newbot</code> → copy the token. Create a public
           channel, add the bot as an administrator, and put the channel's <code>@name</code> above.</p>
    </details>
</form>

<?php $encoder = social_encoder(); $format = setting('social_lot_format', 'reel'); ?>
<form class="admin-card" method="post" id="reels">
    <?= csrf_field() ?>
    <h2>Reels <?= social_reels_on() ? '<span class="status-tag green">on</span>' : '<span class="status-tag">' . ($format === 'photos' ? 'off' : 'no encoder') . '</span>' ?></h2>
    <p>Video reaches far more people than photos on Facebook and Instagram. With Reels on, the lot of the day and the closing-soon
       roundup go out as a <strong>15-second video</strong> — the price card, four photos panning under the title and price, and how to
       bid — to the Facebook Page (as a Reel), Instagram (Reel) and TikTok. YouTube keeps its 25-second Shorts. If a video cannot
       be made, the photos go out instead.</p>
    <div class="row" style="gap:8px;flex-wrap:wrap;align-items:center">
        <select class="select" name="social_lot_format" style="width:auto">
            <option value="reel"<?= $format === 'reel' ? ' selected' : '' ?>>Daily posts as Reels (video)</option>
            <option value="photos"<?= $format === 'photos' ? ' selected' : '' ?>>Daily posts as photo carousels</option>
        </select>
        <button class="btn btn-brand" type="submit" name="action" value="reels"><i class="fa-solid fa-floppy-disk"></i> Save</button>
    </div>

    <h3 class="mt-2">Video encoder</h3>
    <?php if ($encoder === 'ffmpeg'): ?>
        <p class="mb-0"><span class="status-tag green">ready</span> Videos are made on this server with ffmpeg (<code><?= e(ffmpeg_path()) ?></code>) — free, no monthly limit.</p>
    <?php else: ?>
        <p>Facebook Reels, Instagram and TikTok need the video as an MP4. The free way, with no limit, is <strong>ffmpeg on this server</strong>.
           <?php if ($encoder === 'imagekit'): ?>Until then ImageKit converts them: <strong><?= imagekit_budget_used() ?> of <?= IMAGEKIT_VIDEO_BUDGET ?></strong> of this month's
           free video units used (about <?= (int) floor(imagekit_budget_left() / 15) ?> more Reels this month), then posts go out as photos.<?php else: ?>
           Right now there is no way to make the MP4, so posts go out as photos.<?php endif; ?></p>
        <div class="row" style="gap:8px;flex-wrap:wrap">
            <button class="btn btn-brand" type="submit" name="action" value="install_ffmpeg" data-confirm="Download the ffmpeg video encoder (about 40 MB, from johnvansickle.com — the static build ffmpeg.org links to) onto this server?"><i class="fa-solid fa-download"></i> Install the video encoder</button>
            <button class="btn btn-outline" type="submit" name="action" value="find_ffmpeg">Look for it again</button>
        </div>
        <p class="help mt-1 mb-0"><?= ffmpeg_can_exec() ? 'This server lets PHP run programs, so the install should work.' : 'This server does not let PHP run programs (proc_open is off) — ask the host to allow it, or ImageKit is used.' ?></p>
    <?php endif; ?>
</form>

<form class="admin-card" method="post" id="weekly">
    <?= csrf_field() ?>
    <h2>Every week</h2>
    <p>On top of the daily lot posts, the site also posts these by itself (South African time):</p>
    <ul>
        <li><strong>Wednesday 18:30 — "This week at Momentum" video.</strong> Fresh phone screenshots of the home page, the auctions, the
            busiest lot and closing-soon, scrolled through, to the Facebook Page, Instagram (Reel), TikTok and YouTube (Short).
            <?= setting('social_video_queued') === '1' ? '<span class="status-tag">queued — going out within 15 minutes</span>' : '' ?></li>
        <li><strong>Tuesday and Friday 12:15 — the newest buying guide</strong> to Facebook, Instagram and Telegram.</li>
        <li><strong>Monday and Saturday 12:15 / 10:15 — a motoring news story</strong> from the news feeds, as a link to the
            publisher with a line of our own, to Facebook and Telegram.</li>
        <li><strong>Monday 08:15 — last week's results card</strong> (the picture from Promo pictures) with the sold vehicles, to Facebook,
            Instagram and Telegram. Skipped in a week when nothing sold.</li>
        <li><strong>Thursday and Sunday 12:15 — a spotlight</strong> on one area or budget page, e.g. "Bakkies under R150 000 — 7 available"
            or "Buying trucks from Botswana?", with up to 4 lot photos and a link to that page, where visitors can set an alert.
            It takes the next page in turn that has at least 3 lots<?php $sp = social_spotlight_pages(); $nx = $sp[(int) setting('social_spotlight_next', '0') % max(1, count($sp))] ?? null;
            echo $nx ? ' — next up: <em>' . e(SEO_TYPES[$nx['type']][1] . ($nx['under'] ? ' under ' . seo_rand($nx['under']) : ' — ' . SEO_PLACES[$nx['place']][0])) . '</em> (or the next one with stock)' : ''; ?>.</li>
    </ul>
    <?php if (!imagekit_ready()): ?>
        <p class="flash flash-info">ImageKit is not set up, so the video can only go to YouTube (Instagram and TikTok need ImageKit to make an MP4).</p>
    <?php endif; ?>
    <div class="row" style="gap:8px;flex-wrap:wrap">
        <button class="btn btn-brand" type="submit" name="action" value="weekly_video" data-confirm="Make this week's video and post it now?"><i class="fa-solid fa-film"></i> Make this week's video now</button>
        <button class="btn btn-outline" type="submit" name="action" value="share_guide"><i class="fa-solid fa-book-open"></i> Share the newest guide now</button>
        <button class="btn btn-outline" type="submit" name="action" value="share_news"><i class="fa-solid fa-newspaper"></i> Share a news story now</button>
        <button class="btn btn-outline" type="submit" name="action" value="share_results"><i class="fa-solid fa-trophy"></i> Post the results card now</button>
        <button class="btn btn-outline" type="submit" name="action" value="share_spotlight"><i class="fa-solid fa-magnifying-glass-location"></i> Post a spotlight now</button>
    </div>
</form>

<?php $groq = groq_config(); ?>
<form class="admin-card" method="post" id="groq">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="groq">
    <h2>Caption writer (Groq AI) <?= groq_ready() ? '<span class="status-tag green">on</span>' : '<span class="status-tag">off</span>' ?></h2>
    <p>Lets AI write each lot-of-the-day caption fresh for every platform, so posts never read the same twice. It only gets the
       lot's real facts and is told never to invent anything; the site adds the link, phone number and hashtags itself, and any
       caption that leaves out the price — or any time Groq is down — falls back to the written template.</p>
    <div class="form-grid">
        <div class="field"><label for="groq_api_key">Groq API key</label>
            <input class="input" id="groq_api_key" name="groq_api_key" type="password" autocomplete="new-password" data-lpignore="true"
                   placeholder="<?= $groq['key'] !== '' ? 'Saved — type to replace' : 'gsk_…' ?>">
            <span class="help">Free at <strong>console.groq.com</strong> → API Keys → Create API key.</span>
            <?php if ($groq['key'] !== ''): ?><label class="check mt-1"><input type="checkbox" name="clear_groq_key" value="1"> Remove the saved key</label><?php endif; ?>
        </div>
        <div class="field"><label for="groq_model">Model</label>
            <select class="select" id="groq_model" name="groq_model">
                <?php $groqModels = groq_available_models() ?: GROQ_PREFERRED; ?>
                <?php foreach ($groqModels as $value => $label): ?>
                    <option value="<?= e($value) ?>"<?= $groq['model'] === $value ? ' selected' : '' ?>><?= e($label) ?></option>
                <?php endforeach; ?>
            </select></div>
    </div>
    <label class="check"><input type="checkbox" name="social_ai_captions" value="1"<?= $groq['enabled'] ? ' checked' : '' ?>> Write the captions with AI</label>
    <button class="btn btn-brand mt-2" type="submit"><i class="fa-solid fa-wand-magic-sparkles"></i> Save and test</button>
</form>

<?php $tiktok = tiktok_config(); ?>
<form class="admin-card" method="post" id="tiktok">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="tiktok">
    <h2>TikTok <?= social_connected('tiktok') ? '<span class="status-tag green">connected</span>' : '<span class="status-tag">not connected</span>' ?></h2>
    <?php if (social_connected('tiktok')): ?>
        <p>Posting as <strong><?= e($tiktok['name'] ?: 'the connected account') ?></strong>, a photo carousel at
           <?= e(implode(', ', SOCIAL_PLATFORM_SLOTS['tiktok'])) ?> (the evening one is the closing-soon roundup).</p>
    <?php else: ?>
        <p>Posts a swipeable photo carousel of the lot to TikTok three times a day, with its caption and hashtags.
           Create the free TikTok app below first (once, about 15 minutes).</p>
    <?php endif; ?>

    <div class="form-grid">
        <div class="field"><label for="tiktok_client_key">Client key</label>
            <input class="input" id="tiktok_client_key" name="tiktok_client_key" autocomplete="off" value="<?= e($tiktok['client_key']) ?>" placeholder="aw1b2c3d4e5f6g7h"></div>
        <div class="field"><label for="tiktok_client_secret">Client secret</label>
            <input class="input" id="tiktok_client_secret" name="tiktok_client_secret" type="password" autocomplete="new-password" data-lpignore="true"
                   placeholder="<?= $tiktok['client_secret'] !== '' ? 'Saved — type to replace' : 'From the app\'s Basic information' ?>"></div>
        <div class="field field-full"><label for="tiktok_mode">How posts go out</label>
            <select class="select" id="tiktok_mode" name="tiktok_mode">
                <option value="inbox"<?= $tiktok['mode'] === 'inbox' ? ' selected' : '' ?>>To the TikTok app inbox — tap the notification, add a sound, Post (works straight away)</option>
                <option value="direct"<?= $tiktok['mode'] === 'direct' ? ' selected' : '' ?>>Straight to the profile — only public once TikTok has audited the app</option>
            </select></div>
        <div class="field"><label for="tiktok_verify_file">Domain check file name</label>
            <input class="input" id="tiktok_verify_file" name="tiktok_verify_file" autocomplete="off" value="<?= e(setting('social_tiktok_verify_file')) ?>" placeholder="tiktokAbC123.txt"></div>
        <div class="field"><label for="tiktok_verify_content">Domain check file contents</label>
            <input class="input" id="tiktok_verify_content" name="tiktok_verify_content" autocomplete="off" value="<?= e(setting('social_tiktok_verify_content')) ?>" placeholder="tiktok-developers-site-verification=…"></div>
    </div>
    <?php if (setting('social_tiktok_verify_file') !== ''): ?>
        <p class="help">Served at <a href="<?= e(absolute_url(setting('social_tiktok_verify_file'))) ?>" target="_blank" rel="noopener"><?= e(absolute_url(setting('social_tiktok_verify_file'))) ?></a> — open it to check before pressing Verify on TikTok.</p>
    <?php endif; ?>
    <label class="check"><input type="checkbox" name="auto_tiktok" value="1"<?= $config['auto']['tiktok'] ? ' checked' : '' ?>> Post to TikTok every day</label>
    <?php if (social_connected('tiktok')): ?>
        <label class="check"><input type="checkbox" name="disconnect_tiktok" value="1"> Disconnect the TikTok account</label>
    <?php endif; ?>
    <div class="row mt-2" style="gap:8px;flex-wrap:wrap">
        <button class="btn btn-brand" type="submit" name="then_connect" value="1"><i class="fa-brands fa-tiktok"></i> Save and connect TikTok</button>
        <button class="btn btn-outline" type="submit">Save only</button>
    </div>

    <details class="mt-2"<?= $tiktok['client_key'] === '' ? ' open' : '' ?>>
        <summary><strong>Creating the TikTok app (once)</strong></summary>
        <ol>
            <li>Go to <strong>developers.tiktok.com</strong>, log in with the Momentum TikTok account and choose <em>Manage apps → Connect an app</em>. Name it "Momentum Auctions poster".</li>
            <li>Fill in <em>Basic information</em>: app icon (the Momentum logo), category <em>Business</em>, description
                "Posts Momentum Auctions lots to our own TikTok account", terms <code><?= e(absolute_url('terms.php')) ?></code>,
                privacy <code><?= e(absolute_url('privacy.php')) ?></code>, platform <em>Web</em> with website <code><?= e(absolute_url('')) ?></code>.</li>
            <li><strong>Add products</strong>: <em>Login Kit</em> and <em>Content Posting API</em>. In Content Posting API switch on <em>Direct Post</em>.
                Under Login Kit add the redirect URI <code><?= e(tiktok_redirect_uri()) ?></code>.</li>
            <li><strong>Scopes</strong>: <code>user.info.basic</code>, <code>video.upload</code> and <code>video.publish</code>.</li>
            <li><strong>URL properties → Verify domain</strong>: add <code><?= e(parse_url(absolute_url(''), PHP_URL_HOST)) ?></code>, choose the
                <em>file</em> method, copy the file name and the text inside it into the two boxes above and press <em>Save only</em>,
                then press Verify on TikTok. (TikTok takes photos only from a domain you have proved you own; the site hands them over itself.)</li>
            <li>Copy the <strong>client key</strong> and <strong>client secret</strong> into the boxes above and press <em>Save and connect TikTok</em>.</li>
            <li>Submit the app for review when TikTok asks. Until it is approved, use <em>inbox</em> mode — posts are made public by you, from the app.</li>
        </ol>
    </details>
</form>
<?php if (social_connected('tiktok')): ?>
    <form class="admin-card" method="post" id="tiktok-test">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="post">
        <input type="hidden" name="kind" value="lot">
        <input type="hidden" name="platform" value="tiktok">
        <h2>Test TikTok</h2>
        <p>Sends today's lot of the day to <strong>TikTok only</strong>: Facebook, Instagram and YouTube are left alone.
           <?= $tiktok['mode'] === 'inbox' ? 'It arrives as a draft in the TikTok app\'s inbox, where you add a sound and post it.' : 'It goes straight to the profile.' ?></p>
        <button class="btn btn-brand" type="submit"><i class="fa-brands fa-tiktok"></i> Send a test post to TikTok</button>
    </form>
<?php endif; ?>

<?php $youtube = youtube_config(); ?>
<form class="admin-card" method="post" id="youtube">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="youtube">
    <h2>YouTube Shorts <?= social_connected('youtube') ? '<span class="status-tag green">connected</span>' : '<span class="status-tag">not connected</span>' ?></h2>
    <?php if (social_connected('youtube')): ?>
        <p>Uploading to <strong><?= e($youtube['channel'] ?: 'the connected channel') ?></strong> at
           <?= e(implode(', ', SOCIAL_PLATFORM_SLOTS['youtube'])) ?>: a 25-second vertical video the site makes from the lot's photos,
           with its title, price and closing time on screen.</p>
    <?php else: ?>
        <p>Three Shorts a day: the site turns the lot of the day's photos into a 25-second vertical video — an opening card with
           the price, each photo with the title and closing time, and a closing card with how to bid — and uploads it.</p>
    <?php endif; ?>
    <div class="form-grid">
        <div class="field"><label for="youtube_privacy">Who can see the Shorts</label>
            <select class="select" id="youtube_privacy" name="youtube_privacy">
                <?php foreach (['public' => 'Public', 'unlisted' => 'Unlisted (only people with the link)', 'private' => 'Private (only you)'] as $value => $label): ?>
                    <option value="<?= $value ?>"<?= $youtube['privacy'] === $value ? ' selected' : '' ?>><?= e($label) ?></option>
                <?php endforeach; ?>
            </select></div>
    </div>
    <label class="check"><input type="checkbox" name="auto_youtube" value="1"<?= $config['auto']['youtube'] ? ' checked' : '' ?>> Upload a Short every day</label>
    <?php if (social_connected('youtube')): ?>
        <label class="check"><input type="checkbox" name="disconnect_youtube" value="1"> Disconnect the YouTube channel</label>
    <?php endif; ?>
    <div class="row mt-2" style="gap:8px;flex-wrap:wrap">
        <button class="btn btn-brand" type="submit" name="then_connect" value="1"<?= google_login_config()['client_secret'] === '' ? ' disabled' : '' ?>><i class="fa-brands fa-youtube"></i> Save and connect YouTube</button>
        <button class="btn btn-outline" type="submit">Save only</button>
    </div>

    <?php if (social_connected('youtube')): ?>
        <div class="mt-2" style="padding:.9rem 1rem;border:1px solid var(--line);border-radius:var(--radius-sm)">
            <strong>Website showcase</strong>
            <p class="mb-1">A 26-second Short that scrolls through the home page, the auctions, a lot and the contact page —
               how buying at Momentum works. Takes about a minute to make and upload.</p>
            <button class="btn btn-outline" type="submit" name="action" value="youtube_showcase" data-confirm="Make the website showcase Short and upload it to YouTube now?"><i class="fa-brands fa-youtube"></i> Upload website showcase Short</button>
        </div>
    <?php endif; ?>

    <details class="mt-2"<?= !social_connected('youtube') ? ' open' : '' ?>>
        <summary><strong>Setting it up (once, about 5 minutes)</strong></summary>
        <ol>
            <li>It uses the Google project you made for Login with Google<?= google_login_config()['client_secret'] === '' ? ' — <strong>set that up first in Admin → Marketing</strong>' : '' ?>.</li>
            <li><strong>console.cloud.google.com</strong> → that project → <em>APIs &amp; Services → Library</em> → search
                <em>YouTube Data API v3</em> → <strong>Enable</strong>.</li>
            <li><em>Google Auth Platform → Clients</em> → your web client → under <em>Authorised redirect URIs</em> add
                <code><?= e(youtube_redirect_uri()) ?></code> → Save.</li>
            <li><em>Google Auth Platform → Data access → Add or remove scopes</em>: tick <code>youtube.upload</code> and
                <code>youtube.readonly</code> → Update → Save.</li>
            <li>Press <em>Save and connect YouTube</em> above and log in with the Google account that owns the Momentum YouTube channel.
                Google may warn that the app is not verified for YouTube — choose <em>Advanced → Go to Momentum Auctions</em>; only you see this.</li>
        </ol>
    </details>
</form>

<?php if ($posts): ?>
<div class="admin-card table-wrap">
    <h2>What the site has posted</h2>
    <table class="table">
        <thead><tr><th>When</th><th>Where</th><th>What</th><th>Result</th></tr></thead>
        <tbody>
        <?php foreach ($posts as $row): ?>
            <tr>
                <td><?= e(format_datetime($row['created_at'], 'j M H:i')) ?></td>
                <td><?= e(SOCIAL_PLATFORMS[$row['platform']] ?? $row['platform']) ?></td>
                <td><?= $row['kind'] === 'closing' ? 'Closing soon: ' : '' ?><?= $row['make'] ? e(vehicle_title($row)) : '—' ?></td>
                <td><?= $row['status'] === 'posted'
                        ? '<span class="status-tag green">posted</span>'
                        : '<span class="status-tag red">failed</span> <span class="help">' . e((string) $row['error']) . '</span>'
                          . (str_contains((string) $row['error'], 'impersonating') ? '<br><strong class="help">The Facebook connection is missing posting permissions — press <a href="#connect">Check Facebook connection</a>.</strong>' : '') ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>
<?php endif; ?>

<script>
document.addEventListener('click', async function (event) {
    var button = event.target.closest('[data-copy-from]');
    if (!button) return;
    var box = document.querySelector(button.dataset.copyFrom), label = button.innerHTML;
    try { await navigator.clipboard.writeText(box.value); } catch (e) { box.select(); document.execCommand('copy'); }
    button.innerHTML = '<i class="fa-solid fa-check"></i> Copied';
    setTimeout(function () { button.innerHTML = label; }, 2000);
});

// Fill in the AI captions after the page has loaded; the written ones stay if Groq is slow or says no.
document.querySelectorAll('[data-ai-caption]').forEach(function (box) {
    var platform = box.dataset.aiCaption, note = document.querySelector('[data-ai-note="' + platform + '"]');
    var done = function (text) { if (text) { box.value = text; } if (note) { note.remove(); } };
    var controller = window.AbortController ? new AbortController() : null;
    var timer = setTimeout(function () { if (controller) { controller.abort(); } }, 30000);
    fetch('?ai_caption=' + encodeURIComponent(platform) + '&lot=' + encodeURIComponent(box.dataset.aiLot),
        {credentials: 'same-origin', signal: controller ? controller.signal : undefined})
        .then(function (r) { return r.ok ? r.json() : {}; })
        .then(function (data) { done((data && data.caption) || ''); })
        .catch(function () { done(''); })
        .finally(function () { clearTimeout(timer); });
});
</script>

<?php require APP_ROOT . '/includes/admin-footer.php'; ?>
