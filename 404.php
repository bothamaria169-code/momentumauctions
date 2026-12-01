<?php
require_once __DIR__ . '/config.php';

http_response_code(404);
$page_title = 'Page not found';
require __DIR__ . '/includes/header.php';
?>

<section class="section">
    <div class="container">
        <div class="empty-state">
            <i class="fa-solid fa-road-circle-exclamation"></i>
            <h1 style="font-size:2.4rem">Wrong turn</h1>
            <p class="text-muted">The page you're looking for isn't here. It may have moved, or the lot may have been sold.</p>
            <div class="row" style="justify-content:center">
                <a class="btn btn-brand" href="<?= url('index.php') ?>">Back to home</a>
                <a class="btn btn-outline" href="<?= url('inventory.php') ?>">Browse stock</a>
            </div>
        </div>
    </div>
</section>

<?php require __DIR__ . '/includes/footer.php'; ?>
