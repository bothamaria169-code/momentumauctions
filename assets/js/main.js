/* ============================================================
   MOMENTUM AUCTIONS — shared behaviour
   Progressive enhancement only: every page works without it.
   ============================================================ */
(function () {
  'use strict';

  /* ── Tabs ─────────────────────────────────────────── */
  window.showTab = function (name, ev) {
    var target = document.getElementById(name);
    if (!target) return;
    var scope = target.parentElement || document;
    scope.querySelectorAll(':scope > .tab-content').forEach(function (el) {
      el.classList.remove('active');
    });
    target.classList.add('active');

    var btn = (ev && ev.currentTarget) || document.querySelector('.tab[data-tab="' + name + '"]');
    var bar = btn ? btn.parentElement : document.querySelector('.tabs');
    if (bar) bar.querySelectorAll('.tab').forEach(function (b) { b.classList.remove('active'); });
    if (btn) btn.classList.add('active');
  };

  document.addEventListener('click', function (e) {
    var t = e.target.closest('.tab[data-tab]');
    if (t) { e.preventDefault(); window.showTab(t.dataset.tab, { currentTarget: t }); }
  });

  /* ── Countdown timers ─────────────────────────────── */
  function pad(n) { return n < 10 ? '0' + n : n; }

  function renderCountdown(el) {
    var end = parseInt(el.dataset.end, 10);
    if (!end) return;
    var diff = end * 1000 - Date.now();

    if (diff <= 0) {
      el.classList.remove('urgent');
      el.classList.add('ended');
      el.innerHTML = '<i class="fas fa-circle-xmark"></i> Auction ended';
      return;
    }

    var d = Math.floor(diff / 86400000);
    var h = Math.floor(diff / 3600000) % 24;
    var m = Math.floor(diff / 60000) % 60;
    var s = Math.floor(diff / 1000) % 60;

    var text = d > 0 ? d + 'd ' + pad(h) + 'h ' + pad(m) + 'm'
                     : pad(h) + ':' + pad(m) + ':' + pad(s);

    el.classList.toggle('urgent', diff < 3600000 * 24); // under 24h
    el.innerHTML = '<i class="fas fa-clock"></i> ' + text;
  }

  function tickAll() {
    document.querySelectorAll('[data-end]').forEach(renderCountdown);
  }
  if (document.querySelector('[data-end]')) {
    tickAll();
    setInterval(tickAll, 1000);
  }

  /* ── Client-side filtering (chips + search) ───────── */
  // Usage: .js-filter-root containing .chip[data-filter] and
  //        .js-filter-item[data-tags]; optional .js-filter-search input.
  document.querySelectorAll('.js-filter-root').forEach(function (root) {
    var chips  = root.querySelectorAll('.chip[data-filter]');
    var items  = root.querySelectorAll('.js-filter-item');
    var search = root.querySelector('.js-filter-search');
    var empty  = root.querySelector('.js-filter-empty');
    var active = 'all';

    function apply() {
      var q = (search && search.value || '').trim().toLowerCase();
      var shown = 0;
      items.forEach(function (it) {
        var tags = (it.dataset.tags || '').toLowerCase();
        var okChip = active === 'all' || tags.indexOf(active) !== -1;
        var okText = !q || (it.dataset.search || tags).toLowerCase().indexOf(q) !== -1;
        var show = okChip && okText;
        it.style.display = show ? '' : 'none';
        if (show) shown++;
      });
      if (empty) empty.style.display = shown ? 'none' : '';
    }

    chips.forEach(function (c) {
      c.addEventListener('click', function () {
        chips.forEach(function (x) { x.classList.remove('active'); });
        c.classList.add('active');
        active = c.dataset.filter;
        apply();
      });
    });
    if (search) search.addEventListener('input', apply);
  });

  /* ── Reveal on scroll ─────────────────────────────── */
  if ('IntersectionObserver' in window && !window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
    var io = new IntersectionObserver(function (entries) {
      entries.forEach(function (en) {
        if (en.isIntersecting) {
          en.target.style.opacity = '1';
          en.target.style.transform = 'none';
          io.unobserve(en.target);
        }
      });
    }, { threshold: .08, rootMargin: '0px 0px -40px 0px' });

    document.querySelectorAll('.js-reveal').forEach(function (el, i) {
      el.style.opacity = '0';
      el.style.transform = 'translateY(14px)';
      el.style.transition = 'opacity .5s ease ' + Math.min(i * 40, 240) + 'ms, transform .5s ease ' + Math.min(i * 40, 240) + 'ms';
      io.observe(el);
    });
  }

  /* ── Image fallback ───────────────────────────────── */
  document.addEventListener('error', function (e) {
    var img = e.target;
    if (img.tagName !== 'IMG' || img.dataset.fallbackApplied) return;
    img.dataset.fallbackApplied = '1';
    var wrap = img.closest('.v-card-media, .js-img-wrap');
    if (wrap) {
      wrap.innerHTML = '<div class="v-card-placeholder">' +
                       '<i class="fas fa-car-side"></i><span>Photo coming soon</span></div>';
    }
  }, true);

  /* ── Toast / alert helper ─────────────────────────── */
  window.showAlert = function (type, message) {
    var box = document.getElementById('alertBox');
    if (!box) { console.log('[' + type + '] ' + message); return; }
    box.className = 'alert alert-' + type;
    box.style.display = 'flex';
    var icon = type === 'success' ? 'fa-circle-check'
             : type === 'error' || type === 'danger' ? 'fa-circle-exclamation'
             : 'fa-circle-info';
    box.innerHTML = '<i class="fas ' + icon + '"></i><span>' + message + '</span>';
    box.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
    clearTimeout(box._t);
    box._t = setTimeout(function () { box.style.display = 'none'; }, 6000);
  };

})();
