    </main>
</div>
<?php // On a phone: the desks used most, one tap away, plus the full menu. ?>
<nav class="admin-tabbar" aria-label="Quick navigation">
    <?php foreach ([
        ['today', 'Today', 'fa-list-check', 'admin/today.php', $admin_menu['today'][3] ?? 0],
        ['biddesk', 'Bid desk', 'fa-gavel', 'admin/bid-desk.php', 0],
        ['vehicles', 'Lots', 'fa-truck', 'admin/vehicles.php', 0],
        ['enquiries', 'Inbox', 'fa-envelope', 'admin/enquiries.php', $admin_menu['enquiries'][3] ?? 0],
    ] as [$key, $label, $icon, $path, $count]): ?>
        <a href="<?= url($path) ?>"<?= ($admin_nav ?? '') === $key ? ' class="active"' : '' ?>>
            <span><i class="fa-solid <?= $icon ?>"></i><?php if ($count > 0): ?><b><?= $count > 99 ? '99+' : $count ?></b><?php endif; ?></span><?= e($label) ?>
        </a>
    <?php endforeach; ?>
    <button type="button" data-admin-menu-tab><span><i class="fa-solid fa-bars"></i></span>Menu</button>
</nav>
<div class="toast-stack" id="toastStack" aria-live="polite"></div>
<script src="<?= asset('js/main.js') ?>" defer></script>
</body>
</html>
