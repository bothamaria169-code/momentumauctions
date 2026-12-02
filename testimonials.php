<?php
/**
 * Customer reviews. Published ones are public; anything submitted here waits for an
 * admin to approve it (Admin → Testimonials).
 */
require_once __DIR__ . '/config.php';

$user = current_user();
$vehicle = input('vehicle') !== '' ? find_vehicle(input('vehicle')) : null;
$errors = [];

if (is_post()) {
    require_csrf();
    if (is_spam_submission()) {
        flash('success', 'Thank you! Your review has been sent to our team.');
        redirect(url('testimonials.php'));
    }
    $data = [
        'name'     => input('name'),
        'location' => input('location'),
        'bought'   => input('bought'),
        'rating'   => (int) input('rating', '5'),
        'quote'    => input('quote'),
    ];
    if ($data['name'] === '') {
        $errors['name'] = 'Please enter your name.';
    }
    if (mb_strlen($data['quote']) < 15) {
        $errors['quote'] = 'Please write a sentence or two about how it went.';
    }
    if (!$errors) {
        create_testimonial($data, $vehicle ? (int) $vehicle['id'] : null);
        flash('success', 'Thank you! Our team reads every review and yours will appear on the site once it is approved.');
        redirect(url('testimonials.php'));
    }
}

$fieldClass = static fn(string $field, string $extra = ''): string => trim('field ' . $extra . (isset($errors[$field]) ? ' field-error' : ''));
$fieldError = static fn(string $field): string => isset($errors[$field]) ? '<span class="error-text">' . e($errors[$field]) . '</span>' : '';

$reviews = testimonials();
$google = google_reviews();
$googleLink = google_review_link();
google_reviews_maybe_refresh();
$count = count($reviews);
$average = $count > 0 ? array_sum(array_map(static fn(array $r): int => (int) $r['rating'], $reviews)) / $count : 0;

$page_title = 'Customer reviews';
$page_description = 'What buyers say about ' . SITE_NAME . ' — reviews from people who have registered, bid and driven away with a vehicle.';
$active_nav = 'testimonials';
require __DIR__ . '/includes/header.php';
?>

<section class="page-banner">
    <div class="container">
        <div class="crumbs"><a href="<?= url('index.php') ?>">Home</a><span>Reviews</span></div>
        <h1>Client testimonials</h1>
        <p>Reviews from people who have registered, bid and driven away. Every one is checked by our team before it
           appears here.</p>
    </div>
</section>

<?php if ($count > 0 || $google): ?>
<div class="trust-strip">
    <div class="container trust-items">
        <?php if ($google): ?>
            <a class="trust-item" href="<?= e($google['maps_url'] ?: $googleLink) ?>" target="_blank" rel="noopener"><i class="fa-brands fa-google"></i><div><strong><?= e(number_format($google['rating'], 1)) ?> out of 5 on Google</strong><span><?= number_format($google['count']) ?> Google review<?= $google['count'] === 1 ? '' : 's' ?></span></div></a>
        <?php endif; ?>
        <?php if ($count > 0): ?>
        <div class="trust-item"><i class="fa-solid fa-star"></i><div><strong><?= e(number_format($average, 1)) ?> out of 5</strong><span>Average on this site</span></div></div>
        <div class="trust-item"><i class="fa-solid fa-comments"></i><div><strong><?= number_format($count) ?></strong><span>Published reviews</span></div></div>
        <?php endif; ?>
        <?php if (!$google || $count === 0): ?><div class="trust-item"><i class="fa-solid fa-shield-halved"></i><div><strong>Checked</strong><span>Every review is approved by our team</span></div></div><?php endif; ?>
        <div class="trust-item"><i class="fa-solid fa-award"></i><div><strong>Since <?= COMPANY_FOUNDED ?></strong><span><?= (int) date('Y') - COMPANY_FOUNDED ?> years of auctions</span></div></div>
    </div>
</div>
<?php endif; ?>

<section class="section">
    <div class="container">
        <?php if (!$reviews): ?>
            <div class="empty-state">
                <i class="fa-solid fa-comment-dots"></i>
                <h3>No reviews published yet</h3>
                <p class="text-muted">If you have bought from us, yours could be the first.</p>
                <a class="btn btn-brand mt-2" href="#write">Write a review</a>
            </div>
        <?php else: ?>
            <div class="review-grid">
                <?php foreach ($reviews as $review): ?>
                    <figure class="review-card<?= $review['featured'] ? ' is-featured' : '' ?>">
                        <?= review_photo($review) ?>
                        <?= rating_stars((int) $review['rating']) ?>
                        <blockquote><?= e($review['quote']) ?></blockquote>
                        <figcaption>
                            <strong><?= e($review['name']) ?></strong>
                            <span>
                                <?= $review['location'] ? e($review['location']) . ' &middot; ' : '' ?>
                                <?= e(format_datetime($review['published_at'] ?? $review['created_at'], 'F Y')) ?>
                            </span>
                            <?php if ($review['bought']): ?>
                                <span class="chip">
                                    <i class="fa-solid fa-car-side"></i>
                                    <?php if ($review['vehicle_slug']): ?>
                                        <a href="<?= url('vehicle.php', ['slug' => $review['vehicle_slug']]) ?>"><?= e($review['bought']) ?></a>
                                    <?php else: ?>
                                        <?= e($review['bought']) ?>
                                    <?php endif; ?>
                                </span>
                            <?php endif; ?>
                        </figcaption>
                    </figure>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>
</section>

<?php if ($google && $google['reviews']): ?>
<section class="section section-alt" id="google">
    <div class="container">
        <div class="section-head">
            <div><h2><i class="fa-brands fa-google"></i> On Google</h2><p><?= google_rating_badge($google) ?></p></div>
            <?php if ($googleLink): ?><a class="btn btn-brand" href="<?= e($googleLink) ?>" target="_blank" rel="noopener"><i class="fa-solid fa-pen"></i> Review us on Google</a><?php endif; ?>
        </div>
        <div class="review-grid">
            <?php foreach ($google['reviews'] as $review): ?>
                <figure class="review-card google-review">
                    <?= rating_stars((int) $review['rating']) ?>
                    <?php if ($review['text'] !== ''): ?><blockquote><?= nl2br(e($review['text'])) ?></blockquote><?php endif; ?>
                    <figcaption>
                        <div class="google-author">
                            <?php if ($review['photo'] !== ''): ?><img src="<?= e($review['photo']) ?>" alt="" width="40" height="40" loading="lazy" referrerpolicy="no-referrer"><?php endif; ?>
                            <div>
                                <strong><?php if ($review['author_url'] !== ''): ?><a href="<?= e($review['author_url']) ?>" target="_blank" rel="noopener nofollow"><?= e($review['author']) ?></a><?php else: ?><?= e($review['author']) ?><?php endif; ?></strong>
                                <span><?= e($review['when']) ?> · <a href="<?= e($review['url'] ?: $google['maps_url']) ?>" target="_blank" rel="noopener">on Google</a></span>
                            </div>
                        </div>
                    </figcaption>
                </figure>
            <?php endforeach; ?>
        </div>
        <p class="help mt-1 mb-0">Reviews from Google, brought in automatically. <a href="<?= e($google['maps_url']) ?>" target="_blank" rel="noopener">Read all <?= number_format($google['count']) ?> on Google</a>.</p>
    </div>
</section>
<?php endif; ?>

<section class="section<?= $google && $google['reviews'] ? '' : ' section-alt' ?>" id="write">
    <div class="container content-grid" style="align-items:start">
        <div>
            <h2>Share your experience</h2>
            <p>Bought a car, bakkie, truck or piece of plant from us? Tell the next buyer how it went — the registration,
               the bidding, the test drive, the handover, whatever stood out.</p>
            <ul class="check-list">
                <li>Your review goes to our team first and appears once approved</li>
                <li>We publish your first name, your town and what you bought — never your contact details</li>
                <li>Keep it to a sentence if that is all you have time for</li>
            </ul>
            <p class="mb-0">Something went wrong instead? Please
               <a class="view-all" href="<?= url('contact.php', ['subject' => 'Other']) ?>">tell us directly</a> so we can fix it.</p>
            <?php if ($googleLink): ?>
                <p class="mt-2 mb-0"><a class="btn btn-outline" href="<?= e($googleLink) ?>" target="_blank" rel="noopener"><i class="fa-brands fa-google"></i> Or review us on Google</a></p>
            <?php endif; ?>
        </div>
        <form class="form-card" method="post" novalidate>
            <?= csrf_field() ?><?= honeypot_field() ?>
            <?php if ($vehicle): ?>
                <input type="hidden" name="vehicle" value="<?= e($vehicle['slug']) ?>">
                <div class="chip mb-0"><i class="fa-solid fa-car-side"></i> <?= e(vehicle_title($vehicle)) ?></div>
            <?php endif; ?>
            <div class="form-grid mt-1">
                <div class="<?= $fieldClass('name') ?>">
                    <label for="name">Your name</label>
                    <input class="input" id="name" name="name" autocomplete="name" value="<?= e(old('name', $user ? trim($user['first_name'] . ' ' . $user['last_name']) : '')) ?>" required>
                    <?= $fieldError('name') ?>
                </div>
                <div class="field">
                    <label for="location">Town or city</label>
                    <input class="input" id="location" name="location" value="<?= e(old('location')) ?>" placeholder="e.g. Centurion">
                </div>
                <div class="field">
                    <label for="bought">What did you buy?</label>
                    <input class="input" id="bought" name="bought" value="<?= e(old('bought', $vehicle ? vehicle_title($vehicle) : '')) ?>" placeholder="e.g. 2021 Toyota Hilux">
                </div>
                <div class="field">
                    <label for="rating">Rating</label>
                    <select class="select" id="rating" name="rating">
                        <?php foreach ([5 => 'Excellent', 4 => 'Good', 3 => 'Okay', 2 => 'Poor', 1 => 'Bad'] as $value => $label): ?>
                            <option value="<?= $value ?>"<?= (int) old('rating', '5') === $value ? ' selected' : '' ?>><?= $value ?> &ndash; <?= e($label) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="<?= $fieldClass('quote', 'field-full') ?>">
                    <label for="quote">Your review</label>
                    <textarea class="textarea" id="quote" name="quote" rows="5" required placeholder="How did the auction go? Anything the next buyer should know?"><?= e(old('quote')) ?></textarea>
                    <?= $fieldError('quote') ?>
                </div>
            </div>
            <button class="btn btn-brand btn-lg mt-2" type="submit"><i class="fa-solid fa-paper-plane"></i> Send my review</button>
            <p class="help mt-1 mb-0">By sending this you are happy for us to publish your first name, your town and what
               you bought alongside your review.</p>
        </form>
    </div>
</section>

<?php require __DIR__ . '/includes/footer.php'; ?>
