<?php
/** One buying-guide card. Expects $guide (a blog_posts row). */
$guide_date = $guide['published_at'] ?? $guide['created_at'];
?>
<article class="news-card">
    <a class="news-media" href="<?= e(article_url($guide)) ?>" tabindex="-1" aria-hidden="true">
        <img src="<?= e($guide['image_url'] ?: asset('img/news-placeholder.svg')) ?>" alt="" loading="lazy" width="800" height="450">
        <span class="news-source">Buying guide</span>
    </a>
    <div class="news-body">
        <time datetime="<?= e(date('c', strtotime((string) $guide_date))) ?>"><?= e(format_datetime($guide_date, 'j M Y')) ?></time>
        <h3><a href="<?= e(article_url($guide)) ?>"><?= e($guide['title']) ?></a></h3>
        <?php if (!empty($guide['excerpt'])): ?><p><?= e($guide['excerpt']) ?></p><?php endif; ?>
        <a class="btn btn-outline btn-sm" href="<?= e(article_url($guide)) ?>">Read the guide <i class="fa-solid fa-arrow-right"></i></a>
    </div>
</article>
