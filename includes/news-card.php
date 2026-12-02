<?php
/**
 * One automotive news card. Expects $article (a row from news_latest()).
 * Headline, excerpt and preview image only — the article itself stays on the
 * publisher's site, which every link goes to.
 */
$news_date = $article['published_at'] ?? $article['fetched_at'];
?>
<article class="news-card">
    <a class="news-media" href="<?= e($article['url']) ?>" target="_blank" rel="noopener" tabindex="-1" aria-hidden="true">
        <img src="<?= e(news_image($article['image_url'])) ?>" alt="" loading="lazy" width="800" height="450"
             onerror="this.onerror=null;this.src='<?= e(asset('img/news-placeholder.svg')) ?>'">
        <span class="news-source"><?= e($article['source']) ?></span>
    </a>
    <div class="news-body">
        <time datetime="<?= e(date('c', strtotime((string) $news_date))) ?>"><?= e(format_datetime($news_date, 'j M Y')) ?></time>
        <h3><a href="<?= e($article['url']) ?>" target="_blank" rel="noopener"><?= e($article['title']) ?></a></h3>
        <?php if (!empty($article['excerpt'])): ?><p><?= e($article['excerpt']) ?></p><?php endif; ?>
        <a class="btn btn-outline btn-sm" href="<?= e($article['url']) ?>" target="_blank" rel="noopener">
            Read more on <?= e($article['source']) ?> <i class="fa-solid fa-arrow-up-right-from-square"></i>
        </a>
    </div>
</article>
