<?php
/**
 * Social captions written by AI (Groq), set up in Admin → Social media → Caption writer.
 *
 * The AI writes the words only. The facts it may use are handed to it, and everything that
 * must be exactly right is added by the site afterwards: the link, the phone number and the
 * hashtags. A caption that leaves out the price, or any failure (no key, Groq slow or down),
 * falls back to the written template in social_caption_template(), so posting never stops.
 *
 * Captions are kept for a few hours (storage/cache/captions) so the admin page and the posts
 * in the same slot do not ask Groq again.
 */
declare(strict_types=1);

const GROQ_CHAT_URL = 'https://api.groq.com/openai/v1/chat/completions';
const GROQ_MODELS_URL = 'https://api.groq.com/openai/v1/models';

/**
 * Models in order of preference for writing captions, with a friendly name. Groq changes its
 * line-up often and not every account sees every model, so the admin offers whichever of
 * these (or any other chat model) the key can actually use — see groq_available_models().
 */
const GROQ_PREFERRED = [
    'llama-3.3-70b-versatile'       => 'Llama 3.3 70B — best writing',
    'openai/gpt-oss-120b'           => 'GPT-OSS 120B — strong',
    'moonshotai/kimi-k2-instruct'   => 'Kimi K2 — strong',
    'meta-llama/llama-4-maverick-17b-128e-instruct' => 'Llama 4 Maverick',
    'meta-llama/llama-4-scout-17b-16e-instruct'     => 'Llama 4 Scout — quick',
    'qwen/qwen3-32b'                => 'Qwen 3 32B',
    'openai/gpt-oss-20b'            => 'GPT-OSS 20B — quick',
    'llama-3.1-8b-instant'          => 'Llama 3.1 8B — quickest, plainest',
];

/** @return array{key: string, model: string, enabled: bool} */
function groq_config(): array
{
    return [
        'key'     => trim(setting('groq_api_key', env('GROQ_API_KEY'))),
        'model'   => trim(setting('groq_model', 'llama-3.3-70b-versatile')),
        'enabled' => setting('social_ai_captions', '1') === '1',
    ];
}

/**
 * The chat models this key can use, best first, as id => name. Asked of Groq and kept for a
 * day; [] when there is no key or Groq cannot be reached.
 *
 * @return array<string, string>
 */
function groq_available_models(bool $fresh = false): array
{
    $key = groq_config()['key'];
    if ($key === '') {
        return [];
    }
    $cached = json_decode(setting('groq_models_cache', '{}'), true) ?: [];
    if (!$fresh && ($cached['key'] ?? '') === md5($key) && ($cached['at'] ?? 0) > time() - 86400 && !empty($cached['models'])) {
        return $cached['models'];
    }
    $handle = curl_init(GROQ_MODELS_URL);
    curl_setopt_array($handle, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10, CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $key]]);
    $reply = json_decode((string) curl_exec($handle), true) ?: [];
    curl_close($handle);

    $ids = [];
    foreach ((array) ($reply['data'] ?? []) as $model) {
        $id = (string) ($model['id'] ?? '');
        // Speech, safety and routing models cannot write a caption.
        if ($id !== '' && ($model['active'] ?? true) && !preg_match('~whisper|tts|playai|guard|compound|orpheus|distil~i', $id)) {
            $ids[] = $id;
        }
    }
    if (!$ids) {
        return [];
    }
    $models = [];
    foreach (GROQ_PREFERRED as $id => $name) {
        if (in_array($id, $ids, true)) {
            $models[$id] = $name;
        }
    }
    foreach ($ids as $id) {
        $models[$id] ??= $id;
    }
    set_setting('groq_models_cache', json_encode(['key' => md5($key), 'at' => time(), 'models' => $models]));
    return $models;
}

/** The saved model if this key can use it, otherwise the best one it can. */
function groq_best_model(string $wanted = ''): string
{
    $models = groq_available_models();
    if ($wanted !== '' && isset($models[$wanted])) {
        return $wanted;
    }
    return (string) (array_key_first($models) ?? $wanted);
}

function groq_ready(): bool
{
    $c = groq_config();
    return $c['enabled'] && $c['key'] !== '';
}

/**
 * Asks Groq for a reply. Returns the text, or '' with $error set.
 *
 * @param list<array{role: string, content: string}> $messages
 */
function groq_chat(array $messages, string &$error = '', int $maxTokens = 400, array $options = []): string
{
    $c = groq_config();
    $c['model'] = (string) ($options['model'] ?? '') !== '' ? (string) $options['model'] : groq_best_model($c['model']);
    $request = [
        'model'       => $c['model'],
        'messages'    => $messages,
        'temperature' => $options['temperature'] ?? 0.8,
    ] + groq_reasoning_options($c['model'], $maxTokens);
    if (!empty($options['json'])) {
        $request['response_format'] = ['type' => 'json_object'];   // articles: a reply we can take apart
    }
    $handle = curl_init(GROQ_CHAT_URL);
    curl_setopt_array($handle, [
        CURLOPT_POST           => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => (int) ($options['timeout'] ?? 15),
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_HTTPHEADER     => ['Authorization: Bearer ' . $c['key'], 'Content-Type: application/json'],
        CURLOPT_POSTFIELDS     => json_encode($request, JSON_UNESCAPED_UNICODE),
    ]);
    $body = (string) curl_exec($handle);
    $curlError = curl_error($handle);
    curl_close($handle);
    if ($curlError !== '') {
        $error = $curlError;
        return '';
    }
    $reply = json_decode($body, true) ?: [];
    $text = trim((string) ($reply['choices'][0]['message']['content'] ?? ''));
    if ($text === '') {
        $error = (string) ($reply['error']['message'] ?? 'Groq gave an empty reply');
    }
    return $text;
}

/**
 * Thinking models (GPT-OSS, Qwen 3) spend tokens reasoning before they answer: keep that short
 * and hidden, and give them room so the answer itself is not cut off.
 *
 * @return array<string, mixed>
 */
function groq_reasoning_options(string $model, int $maxTokens): array
{
    if (str_contains($model, 'gpt-oss')) {
        return ['max_tokens' => $maxTokens + 1500, 'reasoning_effort' => 'low', 'include_reasoning' => false];
    }
    if (str_contains($model, 'qwen3')) {
        return ['max_tokens' => $maxTokens + 1500, 'reasoning_format' => 'hidden'];
    }
    return ['max_tokens' => $maxTokens];
}

/** Where written captions are kept for a few hours. */
function social_ai_cache_file(string $key): string
{
    $dir = APP_ROOT . '/storage/cache/captions';
    if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
        $dir = sys_get_temp_dir();
    }
    return $dir . '/' . md5($key) . '.txt';
}

/** How long each platform's caption may be, before the link, phone and hashtags. */
const SOCIAL_AI_LENGTH = [
    'facebook'  => 'up to 90 words',
    'instagram' => 'up to 70 words',
    'tiktok'    => 'up to 40 words',
    'youtube'   => 'up to 60 words',
    'telegram'  => 'up to 70 words',
    'whatsapp'  => 'up to 35 words, plain and friendly, as if sent to a WhatsApp group',
];

/** The facts about a lot the AI may use — nothing else. */
function social_ai_facts(array $lot): string
{
    $hasBid = (float) ($lot['current_bid'] ?? 0) > 0;
    $bids = (int) ($lot['bid_count'] ?? 0);
    $lines = [
        'Vehicle: ' . vehicle_title($lot),
        'Category: ' . nice_label((string) ($lot['category'] ?? '')),
        (int) ($lot['mileage'] ?? 0) > 0 ? 'Mileage: ' . format_km($lot['mileage']) : '',
        !empty($lot['transmission']) ? 'Gearbox: ' . nice_label((string) $lot['transmission']) : '',
        !empty($lot['fuel_type']) ? 'Fuel: ' . nice_label((string) $lot['fuel_type']) : '',
        !empty($lot['colour']) ? 'Colour: ' . $lot['colour'] : '',
        !empty($lot['location']) ? 'Where it stands: ' . $lot['location'] : '',
        !empty($lot['lot_number']) ? 'Lot number: ' . (int) $lot['lot_number'] : '',
        ($hasBid ? 'Current bid: ' : 'Opening bid: ') . format_rand((float) ($hasBid ? $lot['current_bid'] : $lot['starting_bid'])),
        $hasBid ? 'Bids so far: ' . $bids : 'No bids yet',
        'Bidding closes: ' . format_datetime($lot['auction_ends_at'], 'l j F \a\t H:i'),
        !empty($lot['description']) ? 'Seller\'s description: ' . mb_substr(trim(strip_tags((string) $lot['description'])), 0, 500) : '',
        'Free delivery anywhere in South Africa. Momentum sells inside South Africa only — never mention other countries or cross-border delivery.',
        'Viewing every Wednesday at our Randfontein warehouse. In-house finance, no banks involved.',
    ];
    return implode("\n", array_filter($lines));
}

/**
 * The lot-of-the-day caption written by Groq, finished off by the site with the link, phone
 * and hashtags. Returns '' when Groq is not set up or its text cannot be trusted, so the
 * caller uses the template.
 */
function social_ai_caption(array $lot, string $platform, string $link, bool $cachedOnly = false): string
{
    if (!groq_ready()) {
        return '';
    }
    $hasBid = (float) ($lot['current_bid'] ?? 0) > 0;
    $price = format_rand((float) ($hasBid ? $lot['current_bid'] : $lot['starting_bid']));
    // Same lot, platform, price and bids: same caption for six hours (one Groq call per post, not per
    // page view). It used to change every hour, so the admin page waited on Groq most of the time.
    $cacheFile = social_ai_cache_file(implode('|', [$lot['id'], $platform, $price, (int) ($lot['bid_count'] ?? 0), date('Y-m-d'), groq_config()['model']]));
    // A caption Groq could not write is not asked for again for half an hour, so a slow or busy
    // Groq costs one wait, not one on every page view.
    $failFile = $cacheFile . '.fail';
    if (is_file($cacheFile) && filemtime($cacheFile) > time() - 6 * 3600) {
        $body = (string) file_get_contents($cacheFile);
    } elseif ($cachedOnly || (is_file($failFile) && filemtime($failFile) > time() - 1800)) {
        return '';
    } else {
        $error = '';
        $body = groq_chat([
            ['role' => 'system', 'content' => 'You write social media posts for ' . SITE_NAME . ', a South African vehicle auction house '
                . '(cars, bakkies, trucks, trailers and plant) in Gauteng. Write in South African English, warm and confident, '
                . 'never pushy or cheesy. Use a few fitting emojis. STRICT RULES: use ONLY the facts given; never invent condition, '
                . 'history, service records, features or extras; quote the price and closing time exactly as given; no hashtags; '
                . 'no links or web addresses; no phone numbers; no markdown. Reply with the post text only.'],
            ['role' => 'user', 'content' => 'Write a ' . $platform . ' post (' . (SOCIAL_AI_LENGTH[$platform] ?? 'up to 60 words')
                . ') about today\'s lot. Open with a hook that makes people stop scrolling, give the key facts, and end by '
                . 'inviting them to bid before it closes.' . "\n\nFacts:\n" . social_ai_facts($lot)],
        ], $error);
        // Only trust it if the price made it in unchanged and nothing it was told to leave out crept in.
        $digits = preg_replace('/\D/', '', $price);
        if ($body === '' || !str_contains(preg_replace('/\D/', '', $body), $digits)
            || preg_match('~https?://|www\.|#\w~i', $body) || mb_strlen($body) > 1200) {
            if ($error !== '') {
                error_log('Groq caption failed: ' . $error);
            }
            @touch($failFile);
            return '';
        }
        @file_put_contents($cacheFile, $body);
    }

    if ($platform === 'whatsapp') {
        return $body . "\n👉 " . $link;
    }
    $cta = in_array($platform, ['instagram', 'tiktok'], true)
        ? '👉 Bid online — link in bio (momentumauctions.co.za)'
        : '👉 Bid online: ' . $link;
    return $body . "\n\n" . $cta . "\n📞 " . COMPANY_PHONE_LINES . "\n\n" . social_hashtags($lot, $platform === 'tiktok' ? 6 : 12);
}
