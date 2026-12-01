<?php
/**
 * AI pictures from a text prompt, through Hugging Face's Inference API — for article headers
 * and other pictures that are not of a particular vehicle. Vehicle photos are never made or
 * redrawn by AI: buyers bid on what the photos show (they are touched up with the photo editor
 * instead, admin/photo-edit.php).
 *
 * Needs a Hugging Face access token (huggingface.co → Settings → Access Tokens, "Read" is
 * enough), saved on Admin → Guides. Free accounts get a small monthly allowance of credits.
 */
declare(strict_types=1);

const HF_API = 'https://router.huggingface.co/hf-inference/models/';
const HF_DEFAULT_MODEL = 'black-forest-labs/FLUX.1-schnell';

function hf_token(): string
{
    return trim(setting('hf_token'));
}

function hf_model(): string
{
    return trim(setting('hf_model')) ?: HF_DEFAULT_MODEL;
}

function hf_ready(): bool
{
    return hf_token() !== '';
}

/**
 * A picture from a prompt, as image bytes; null with $error when Hugging Face says no. A model
 * that is still waking up is asked again once.
 */
function hf_text_to_image(string $prompt, string &$error = '', int $width = 1216, int $height = 640): ?string
{
    if (!hf_ready()) {
        $error = 'Add the Hugging Face access token first (Admin → Guides → Settings).';
        return null;
    }
    $payload = json_encode(['inputs' => $prompt, 'parameters' => ['width' => $width, 'height' => $height]]);
    for ($try = 0; $try < 2; $try++) {
        $handle = curl_init(HF_API . hf_model());
        curl_setopt_array($handle, [
            CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 120, CURLOPT_POSTFIELDS => $payload,
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . hf_token(), 'Content-Type: application/json', 'Accept: image/jpeg, image/png, image/webp'],
        ]);
        $body = curl_exec($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        $type = (string) curl_getinfo($handle, CURLINFO_CONTENT_TYPE);
        $curlError = curl_error($handle);
        curl_close($handle);
        if ($status === 200 && is_string($body) && str_starts_with($type, 'image/')) {
            return $body;
        }
        $reply = is_string($body) ? json_decode($body, true) : null;
        $message = is_array($reply) ? (string) ($reply['error'] ?? $reply['message'] ?? '') : '';
        if ($status === 503 && $try === 0) {   // the model is loading: wait as long as it says, then once more
            sleep(min(30, max(5, (int) ($reply['estimated_time'] ?? 15))));
            continue;
        }
        $error = match (true) {
            $curlError !== '' => 'Hugging Face could not be reached: ' . $curlError,
            $status === 401, $status === 403 => 'Hugging Face did not accept the access token — check it on huggingface.co → Settings → Access Tokens.',
            $status === 402 => 'This month\'s free Hugging Face credits are used up. They renew next month (or add credit on huggingface.co).',
            $status === 404 => 'Hugging Face does not offer the model "' . hf_model() . '" — leave the model box empty to use ' . HF_DEFAULT_MODEL . '.',
            $status === 429 => 'Hugging Face says too many requests just now — try again in a minute.',
            default => 'Hugging Face answered ' . $status . ($message !== '' ? ': ' . mb_substr($message, 0, 200) : '.'),
        };
        return null;
    }
    $error = 'The model was still loading — try again in a minute.';
    return null;
}

/**
 * Saves a generated picture as a JPEG (on ImageKit when it is set up, else in uploads/ai) and
 * returns its public address, or null with $error.
 */
function hf_save_image(string $bytes, string $name, string &$error = ''): ?string
{
    $image = @imagecreatefromstring($bytes);
    if (!$image) {
        $error = 'Hugging Face sent something that is not a picture.';
        return null;
    }
    $dir = APP_ROOT . '/uploads/ai';
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }
    $file = slugify($name) . '-' . date('YmdHis') . '.jpg';
    imagejpeg($image, $dir . '/' . $file, 86);
    imagedestroy($image);
    if (function_exists('imagekit_ready') && imagekit_ready() && ($uploaded = imagekit_upload($dir . '/' . $file, $file, 'ai'))) {
        @unlink($dir . '/' . $file);
        return imagekit_variant($uploaded['url'], 'w-1600');
    }
    return absolute_link(url('uploads/ai/' . $file));
}
