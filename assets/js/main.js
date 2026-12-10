/* Momentum Auctions — front-end behaviour (no dependencies). */
(function () {
    'use strict';

    const body = document.body;
    const base = body.dataset.base || '';
    const loggedIn = body.dataset.loggedIn === '1';
    const csrf = document.querySelector('meta[name="csrf-token"]')?.content || '';
    const clockOffset = (Number(body.dataset.serverTime) || Date.now()) - Date.now();
    const $ = (selector, root = document) => root.querySelector(selector);
    const $$ = (selector, root = document) => Array.from(root.querySelectorAll(selector));
    const numberFormat = new Intl.NumberFormat('en-ZA', { maximumFractionDigits: 0 });
    const rand = (amount) => 'R' + numberFormat.format(Math.round(amount));
    const now = () => Date.now() + clockOffset;

    // A tap on a WhatsApp or phone link is a lead too (GA4 "contact" → a Google Ads conversion).
    document.addEventListener('click', (event) => {
        const link = event.target.closest?.('a[href*="wa.me/"], a[href^="tel:"]');
        if (link && window.momentumTrack) {
            window.momentumTrack('contact', { method: link.href.startsWith('tel:') ? 'phone' : 'whatsapp' });
        }
    });

    function toast(message, type = '') {
        const stack = $('#toastStack');
        if (!stack) return;
        const el = document.createElement('div');
        el.className = 'toast ' + type;
        el.textContent = message;
        stack.appendChild(el);
        setTimeout(() => el.remove(), 4500);
    }

    async function postForm(path, data) {
        try {
            const response = await fetch(base + path, {
                method: 'POST',
                headers: { 'X-CSRF-Token': csrf, Accept: 'application/json' },
                body: new URLSearchParams(data),
                credentials: 'same-origin',
            });
            return await response.json();
        } catch (error) {
            return { ok: false, error: 'Connection problem — please check your internet and try again.' };
        }
    }

    async function getJson(path) {
        const response = await fetch(base + path, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
        return response.json();
    }

    function loginRedirect() {
        window.location.href = base + '/login.php?redirect=' + encodeURIComponent(location.pathname + location.search);
    }

    // ── Mobile navigation ─────────────────────────────────────
    const header = $('#siteHeader');
    const navToggle = $('.nav-toggle');
    navToggle?.addEventListener('click', () => {
        const open = header.classList.toggle('open');
        navToggle.setAttribute('aria-expanded', open ? 'true' : 'false');
        navToggle.innerHTML = open ? '<i class="fa-solid fa-xmark"></i>' : '<i class="fa-solid fa-bars"></i>';
    });

    // ── Copy a lot's link ─────────────────────────────────────
    document.addEventListener('click', async (event) => {
        const button = event.target.closest('[data-copy]');
        if (!button) return;
        const label = button.innerHTML;
        try {
            await navigator.clipboard.writeText(button.dataset.copy);
            button.innerHTML = '<i class="fa-solid fa-check"></i> Link copied';
        } catch {
            // Clipboard access is refused on an insecure origin and in some browsers;
            // selecting the address is still better than nothing happening.
            window.prompt('Copy this link', button.dataset.copy);
            return;
        }
        button.classList.add('copied');
        setTimeout(() => { button.innerHTML = label; button.classList.remove('copied'); }, 2200);
    });

    // ── Admin menu (phones) ───────────────────────────────────
    // The admin list is longer than a phone screen, so on a phone it slides in over the
    // page instead of sitting above it.
    const adminMenuBtn = $('[data-admin-menu]');
    if (adminMenuBtn) {
        const setMenu = (open) => {
            document.body.classList.toggle('menu-open', open);
            adminMenuBtn.setAttribute('aria-expanded', open ? 'true' : 'false');
            adminMenuBtn.innerHTML = open ? '<i class="fa-solid fa-xmark"></i>' : '<i class="fa-solid fa-bars"></i>';
            adminMenuBtn.setAttribute('aria-label', open ? 'Close the admin menu' : 'Open the admin menu');
        };
        adminMenuBtn.addEventListener('click', () => setMenu(!document.body.classList.contains('menu-open')));
        $('[data-admin-menu-close]')?.addEventListener('click', () => setMenu(false));
        document.addEventListener('keydown', (event) => {
            if (event.key === 'Escape' && document.body.classList.contains('menu-open')) setMenu(false);
        });
        // Leave the menu open on a wide screen, where it is the permanent sidebar.
        window.matchMedia('(min-width: 901px)').addEventListener('change', (event) => {
            if (event.matches) setMenu(false);
        });
    }

    // Admin menu sections: the one the page is in starts open, and only one is open at a time,
    // so the menu stays short. The phone tab bar's Menu button opens the full menu.
    $$('[data-admin-group]').forEach((group) => {
        group.addEventListener('toggle', () => {
            if (group.open) $$('[data-admin-group][open]').forEach((other) => { if (other !== group) other.open = false; });
        });
    });
    $('[data-admin-menu-tab]')?.addEventListener('click', () => $('[data-admin-menu]')?.click());

    // Admin photo strips (Approve new stock, Vehicles & lots): swipe or scroll on a phone, the
    // arrows on a computer; the "3 / 12" counter follows.
    document.addEventListener('click', (e) => {
        const go = e.target.closest('[data-strip-go]');
        const strip = go?.parentNode.querySelector('[data-strip]');
        if (strip) strip.scrollBy({ left: strip.clientWidth * Number(go.dataset.stripGo), behavior: 'smooth' });
    });
    $$('[data-strip]').forEach((strip) => {
        const at = strip.parentNode.querySelector('[data-strip-at]');
        if (at) strip.addEventListener('scroll', () => { at.textContent = Math.round(strip.scrollLeft / strip.clientWidth) + 1; }, { passive: true });
    });

    // Admin tables become one card per row on a phone (see .admin-main .table in the CSS).
    // Each cell is labelled with its column heading here, so no page has to do it itself.
    $$('.admin-main table.table').forEach((table) => {
        const headings = $$('thead th', table).map((th) => th.textContent.trim());
        if (!headings.length) return;
        table.classList.add('stack-on-phone');
        $$('tbody tr', table).forEach((row) => {
            let column = 0;
            Array.from(row.children).forEach((cell) => {
                if (!cell.hasAttribute('data-label')) cell.setAttribute('data-label', headings[column] || '');
                column += Number(cell.getAttribute('colspan')) || 1;
            });
        });
    });

    // ── Countdowns ────────────────────────────────────────────
    function timeLeft(ms) {
        if (ms <= 0) return 'Closed';
        const s = Math.floor(ms / 1000);
        return `${Math.floor(s / 86400)}d ${Math.floor((s % 86400) / 3600)}h ${Math.floor((s % 3600) / 60)}m ${s % 60}s`;
    }

    function tickCountdowns() {
        const current = now();
        $$('[data-ends]').forEach((el) => {
            const end = Date.parse(el.dataset.ends);
            if (Number.isNaN(end)) return;
            const left = end - current;
            el.textContent = timeLeft(left);
            el.classList.toggle('urgent', left > 0 && left <= 3600 * 1000);
            if (left <= 0 && !el.dataset.closed) {
                el.dataset.closed = '1';
                el.dispatchEvent(new CustomEvent('auction:closed', { bubbles: true }));
            }
        });
    }
    tickCountdowns();
    setInterval(tickCountdowns, 1000);

    // ── Register to bid: slide-in for visitors who are not signed in ──
    (function () {
        const card = document.querySelector('[data-reg-nudge]');
        if (!card) return;
        const store = (fn) => { try { return fn(); } catch (e) { return null; } };
        const until = Number(store(() => localStorage.getItem('regNudgeUntil')) || 0);
        if (until > Date.now()) return;
        // Count lot pages seen this visit: the second lot is a sign of real interest.
        const onLot = !!document.querySelector('[data-bid-panel]');
        const lots = Number(store(() => sessionStorage.getItem('regNudgeLots')) || 0) + (onLot ? 1 : 0);
        store(() => sessionStorage.setItem('regNudgeLots', String(lots)));
        let shown = false;
        const show = () => {
            if (shown) return;
            shown = true;
            card.hidden = false;
            requestAnimationFrame(() => card.classList.add('is-open'));
            if (window.momentumTrack) window.momentumTrack('register_prompt_shown', {});
        };
        const snooze = (days) => store(() => localStorage.setItem('regNudgeUntil', String(Date.now() + days * 86400000)));
        card.querySelector('[data-reg-nudge-close]').addEventListener('click', () => {
            card.classList.remove('is-open');
            setTimeout(() => { card.hidden = true; }, 300);
            snooze(7);
        });
        card.querySelector('[data-reg-nudge-go]').addEventListener('click', () => snooze(2));
        if (lots >= 2) setTimeout(show, 4000);
        setTimeout(show, 25000);
        if (onLot) {
            window.addEventListener('scroll', function onScroll() {
                const seen = (window.scrollY + window.innerHeight) / document.documentElement.scrollHeight;
                if (seen > 0.5) { window.removeEventListener('scroll', onScroll); show(); }
            }, { passive: true });
        }
    })();

    // ── Carousels ─────────────────────────────────────────────
    $$('.carousel-wrap').forEach((wrap) => {
        const track = $('.carousel', wrap);
        if (!track) return;
        const prev = $('.carousel-btn.prev', wrap);
        const next = $('.carousel-btn.next', wrap);
        const distance = () => Math.max(track.clientWidth * 0.8, 280);
        const sync = () => {
            if (prev) prev.hidden = track.scrollLeft <= 4;
            if (next) next.hidden = track.scrollLeft + track.clientWidth >= track.scrollWidth - 4;
        };
        prev?.addEventListener('click', () => track.scrollBy({ left: -distance(), behavior: 'smooth' }));
        next?.addEventListener('click', () => track.scrollBy({ left: distance(), behavior: 'smooth' }));
        track.addEventListener('scroll', sync, { passive: true });
        window.addEventListener('resize', sync);
        sync();
    });

    // ── Watchlist hearts ──────────────────────────────────────
    document.addEventListener('click', async (event) => {
        const button = event.target.closest('[data-watch]');
        if (!button) return;
        event.preventDefault();
        if (!loggedIn) return loginRedirect();
        button.disabled = true;
        const result = await postForm('/ajax/watch.php', { vehicle_id: button.dataset.watch });
        button.disabled = false;
        if (!result.ok) return toast(result.error || 'Could not update your watchlist.', 'error');
        $$(`[data-watch="${button.dataset.watch}"]`).forEach((b) => {
            b.classList.toggle('is-watching', result.watching);
            b.setAttribute('aria-pressed', result.watching ? 'true' : 'false');
            const icon = $('i', b);
            if (icon) icon.className = (result.watching ? 'fa-solid' : 'fa-regular') + ' fa-heart';
            const count = $('[data-watch-count]', b);
            if (count) count.textContent = result.count;
        });
        toast(result.watching ? 'Added to your watchlist' : 'Removed from your watchlist', 'success');
    });

    // ── Modals ────────────────────────────────────────────────
    document.addEventListener('click', (event) => {
        const opener = event.target.closest('[data-modal-open]');
        if (opener) {
            const modal = document.getElementById(opener.dataset.modalOpen);
            if (modal) {
                modal.hidden = false;
                $('input:not([type=hidden]), select, textarea, button', modal)?.focus();
            }
            return;
        }
        const closer = event.target.closest('[data-modal-close]');
        if (closer) {
            closer.closest('.modal').hidden = true;
        } else if (event.target.classList.contains('modal')) {
            event.target.hidden = true;
        }
    });
    document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape') $$('.modal:not([hidden])').forEach((m) => { m.hidden = true; });
    });

    // Confirmation prompts on destructive forms/buttons.
    // {n} in the message becomes the number of ticked vehicles and {s} its plural "s",
    // so the box says exactly how many are about to change. With nothing ticked it says
    // so and stops, instead of asking about a bulk action that would do nothing.
    document.addEventListener('submit', (event) => {
        let message = event.submitter?.dataset.confirm || event.target.dataset.confirm;
        if (!message) return;
        if (message.includes('{n}')) {
            // "Tick all N in this list" means the whole filtered list, not just this page's boxes.
            const flag = event.target.querySelector('[data-all-matching]');
            const picked = flag && flag.value === '1'
                ? parseInt(flag.getAttribute('data-total'), 10) || 0
                : event.target.querySelectorAll('input[name="ids[]"]:checked').length;
            if (!picked) {
                event.preventDefault();
                window.alert('Nothing is ticked yet. Tick the vehicles you want, then press the button again.');
                return;
            }
            message = message.split('{n}').join(picked).split('{s}').join(picked === 1 ? '' : 's');
        }
        if (!window.confirm(message)) event.preventDefault();
    });

    // ── Gallery & lightbox (vehicle page) ─────────────────────
    const gallery = $('[data-gallery]');
    if (gallery) {
        const photos = JSON.parse(gallery.dataset.gallery || '[]');
        const mainImage = $('.gallery-main img', gallery);
        const thumbs = $$('.gallery-thumbs button', gallery);
        const counter = $('[data-gallery-counter]', gallery);
        const lightbox = $('#lightbox');
        let index = 0;

        const show = (i) => {
            if (!photos.length) return;
            index = (i + photos.length) % photos.length;
            mainImage.src = photos[index].src;
            thumbs.forEach((t, n) => t.classList.toggle('active', n === index));
            thumbs[index]?.scrollIntoView({ block: 'nearest', inline: 'nearest' });
            if (counter) counter.textContent = `${index + 1} / ${photos.length}`;
        };
        thumbs.forEach((thumb, n) => thumb.addEventListener('click', () => show(n)));
        $('.gallery-nav.prev', gallery)?.addEventListener('click', () => show(index - 1));
        $('.gallery-nav.next', gallery)?.addEventListener('click', () => show(index + 1));

        if (lightbox && photos.length) {
            const stageImage = $('.lb-stage img', lightbox);
            const lbCounter = $('.lb-counter', lightbox);
            const strip = $('.lb-thumbs', lightbox);
            photos.forEach((photo, n) => {
                const button = document.createElement('button');
                button.type = 'button';
                button.setAttribute('aria-label', `Photo ${n + 1}`);
                const img = document.createElement('img');
                img.src = photo.thumb;
                img.alt = '';
                img.loading = 'lazy';
                button.appendChild(img);
                button.addEventListener('click', () => lbShow(n));
                strip.appendChild(button);
            });
            const lbShow = (i) => {
                show(i);
                stageImage.src = photos[index].src;
                lbCounter.textContent = `${index + 1} / ${photos.length}`;
                $$('button', strip).forEach((b, n) => b.classList.toggle('active', n === index));
                $$('button', strip)[index]?.scrollIntoView({ block: 'nearest', inline: 'center' });
            };
            const open = () => { lightbox.hidden = false; body.style.overflow = 'hidden'; lbShow(index); $('.lb-close', lightbox).focus(); };
            const close = () => { lightbox.hidden = true; body.style.overflow = ''; };
            mainImage.addEventListener('click', open);
            $('.gallery-count', gallery)?.addEventListener('click', open);
            $('.lb-close', lightbox).addEventListener('click', close);
            $('.lb-arrow.prev', lightbox).addEventListener('click', () => lbShow(index - 1));
            $('.lb-arrow.next', lightbox).addEventListener('click', () => lbShow(index + 1));
            lightbox.addEventListener('click', (event) => { if (event.target.classList.contains('lb-stage')) close(); });
            document.addEventListener('keydown', (event) => {
                if (lightbox.hidden) return;
                if (event.key === 'Escape') close();
                if (event.key === 'ArrowLeft') lbShow(index - 1);
                if (event.key === 'ArrowRight') lbShow(index + 1);
            });
            let touchX = null;
            const stage = $('.lb-stage', lightbox);
            stage.addEventListener('touchstart', (event) => { touchX = event.touches[0].clientX; }, { passive: true });
            stage.addEventListener('touchend', (event) => {
                if (touchX === null) return;
                const dx = event.changedTouches[0].clientX - touchX;
                if (Math.abs(dx) > 40) lbShow(index + (dx < 0 ? 1 : -1));
                touchX = null;
            });
        }
    }

    // ── Bid panel (vehicle page) ──────────────────────────────
    const panel = $('[data-bid-panel]');
    if (panel) {
        const vehicleId = panel.dataset.bidPanel;
        const form = $('form.bid-form', panel);
        const amountInput = form ? $('input[name="amount"]', form) : null;

        // Phones: hide the bottom bid bar while the bid box itself is on screen.
        const dock = $('[data-bid-dock]', panel);
        if (dock && form && 'IntersectionObserver' in window) {
            new IntersectionObserver((entries) => {
                dock.classList.toggle('is-hidden', entries[0].isIntersecting);
            }, { threshold: 0.25 }).observe(form);
        }

        // The bid button always says how much it will bid.
        const btnAmount = $('[data-bid-btn-amount]', panel);
        const syncButton = () => {
            if (btnAmount && amountInput) btnAmount.textContent = rand(Math.floor(Number(amountInput.value) || 0));
            $$('[data-quick]', panel).forEach((b) => b.classList.toggle('is-picked', amountInput && b.dataset.value === String(Math.floor(Number(amountInput.value)))));
        };
        amountInput?.addEventListener('input', syncButton);

        // "Last bid by Thabo M. · Pretoria, 3 min ago", kept fresh.
        const lastBid = $('[data-last-bid]', panel);
        const ago = (iso) => {
            const s = Math.max(0, Math.round((Date.now() - new Date(iso).getTime()) / 1000));
            if (s < 45) return 'just now';
            if (s < 3600) return `${Math.round(s / 60)} min ago`;
            if (s < 86400) return `${Math.round(s / 3600)} h ago`;
            return `${Math.round(s / 86400)} d ago`;
        };
        const showLast = () => {
            if (!lastBid || !lastBid.dataset.at) return;
            lastBid.innerHTML = '<i class="fa-solid fa-gavel"></i> Last bid ' + ago(lastBid.dataset.at) + ' by ';
            lastBid.append(document.createTextNode(lastBid.dataset.by));
        };
        showLast();
        setInterval(showLast, 30000);

        let lastSeen = null;
        const render = (state) => {
            if (!state) return;
            // A new bid from someone else: the price pops and a note says so.
            if (lastSeen !== null && state.current_bid !== null && state.current_bid !== lastSeen) {
                const box = $('[data-bid-live]', panel);
                if (box) { box.classList.remove('bid-flash'); void box.offsetWidth; box.classList.add('bid-flash'); }
                if (!state.leading) toast(`New bid: ${state.current_bid_fmt} — your move`);
            }
            lastSeen = state.current_bid;
            if (state.last_bid && lastBid) {
                lastBid.dataset.at = state.last_bid.at;
                lastBid.dataset.by = state.last_bid.by;
                showLast();
            }
            $$('[data-current-bid]', panel).forEach((el) => {
                el.textContent = state.current_bid_fmt || el.dataset.opening || 'None';   // the phone bar has no data-opening, so it says None
                el.classList.toggle('muted', state.current_bid === null);
                const label = el.closest('[data-bid-live]') ? el.previousElementSibling : null;
                if (label && label.tagName === 'SMALL') label.textContent = state.current_bid === null ? 'Opening bid' : 'Current bid';
            });
            $$('[data-next-bid]', panel).forEach((el) => { el.textContent = state.next_bid_fmt; });
            $$('[data-increment]', panel).forEach((el) => { el.textContent = state.increment_fmt; });
            $$('[data-bid-count]').forEach((el) => { el.textContent = state.bid_count; });
            $$('[data-ends-text]', panel).forEach((el) => { el.textContent = state.ends_fmt; });
            $$(`[data-ends-for="${vehicleId}"]`).forEach((el) => {
                if (state.ends_at && el.dataset.ends !== state.ends_at) {
                    el.dataset.ends = state.ends_at;
                    delete el.dataset.closed;
                }
            });

            const bar = $('.reserve-bar', panel);
            if (bar) {
                bar.classList.toggle('met', state.reserve_met);
                $('.reserve-fill', bar).style.width = (state.reserve_met ? 100 : state.reserve_progress) + '%';
                $('.reserve-label', bar).textContent = state.current_bid === null ? 'No bids yet' : (state.reserve_met ? 'Reserve met' : 'Keep bidding');
            }

            if (amountInput && document.activeElement !== amountInput) {
                amountInput.min = state.next_bid;
                if (Number(amountInput.value) < state.next_bid) amountInput.value = state.next_bid;
            }
            $$('[data-quick]', panel).forEach((button) => {
                const value = state.next_bid + Number(button.dataset.quick) * state.increment;
                button.dataset.value = value;
                const amount = $('.qb-amount', button);
                if (amount) amount.textContent = rand(value); else button.textContent = rand(value);
            });
            syncButton();

            const status = $('[data-bid-status]', panel);
            if (status) {
                if (state.leading) {
                    status.hidden = false;
                    status.className = 'bid-status leading';
                    status.textContent = state.reserve_met ? 'You are the highest bidder and the reserve has been met.' : 'You are the highest bidder — the reserve has not been met yet.';
                } else if (panel.dataset.hasBid === '1' && state.current_bid !== null) {
                    status.hidden = false;
                    status.className = 'bid-status outbid';
                    status.textContent = 'You have been outbid. Place a higher bid to get back in front.';
                } else {
                    status.hidden = true;
                }
            }

            if (!state.biddable && form) {
                $$('input, button', form).forEach((el) => { el.disabled = true; });
                const note = $('[data-closed-note]', panel);
                if (note) note.hidden = false;
            }
        };

        $$('[data-quick]', panel).forEach((button) => button.addEventListener('click', () => {
            if (amountInput && button.dataset.value) amountInput.value = button.dataset.value;
            syncButton();
        }));

        form?.addEventListener('submit', async (event) => {
            event.preventDefault();
            const amount = Math.floor(Number(amountInput.value) || 0);
            if (!amount) return;
            if (!window.confirm(`Confirm your bid of ${rand(amount)}?\n\nBids are binding offers and cannot be withdrawn.`)) return;
            const button = $('button[type="submit"]', form);
            const label = button.innerHTML;
            button.disabled = true;
            button.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i> Placing bid…';
            const result = await postForm('/ajax/bid.php', { vehicle_id: vehicleId, amount });
            button.disabled = false;
            button.innerHTML = label;
            if (result.ok) {
                panel.dataset.hasBid = '1';
                if (window.momentumTrack) window.momentumTrack('place_bid', { value: result.amount, currency: 'ZAR' });
                if (lastBid) { lastBid.dataset.at = new Date().toISOString(); lastBid.dataset.by = 'You'; showLast(); }
                lastSeen = result.state ? result.state.current_bid : lastSeen;
                render(result.state);
                toast(`Bid of ${rand(result.amount)} placed${result.extended ? ' — closing time extended by 2 minutes' : ''}`, 'success');
            } else {
                if (result.login) return loginRedirect();
                toast(result.error || 'Your bid could not be placed.', 'error');
                if (result.state) render(result.state);
            }
        });

        const poll = async () => {
            try {
                const result = await getJson(`/ajax/state.php?ids=${vehicleId}`);
                if (result.ok && result.states && result.states[0]) render(result.states[0]);
            } catch (error) { /* try again on the next tick */ }
        };
        setInterval(() => { if (!document.hidden) poll(); }, 8000);
        panel.addEventListener('auction:closed', () => setTimeout(poll, 1500));
        document.addEventListener('visibilitychange', () => { if (!document.hidden) poll(); });
        poll();
    }

    // ── My bids: live bidding board, one-tap bids ─────────────
    const boards = $$('[data-board]');
    if (boards.length) {
        const cards = () => $$('[data-board-lot]');
        const paint = (card, st) => {
            if (!st) return;
            const cur = $('[data-board-current]', card);
            const shown = st.current_bid_fmt || cur.textContent;
            if (cur.textContent !== shown) { card.classList.remove('board-flash'); void card.offsetWidth; card.classList.add('board-flash'); }
            cur.textContent = shown;
            $('[data-board-inc]', card).textContent = st.increment_fmt;
            $$('[data-board-bid]', card).forEach((b) => {
                const value = st.next_bid + Number(b.dataset.boardBid) * st.increment;
                b.dataset.amount = value;
                $('span', b).textContent = rand(value);
                b.disabled = !st.biddable;
            });
            if (card.dataset.hasBid === '1' || st.leading) {
                card.dataset.hasBid = '1';
                const wasLeading = card.classList.contains('is-leading');
                card.classList.toggle('is-leading', st.leading);
                card.classList.toggle('is-outbid', !st.leading);
                $('[data-board-status]', card).innerHTML = st.leading
                    ? '<i class="fa-solid fa-trophy"></i> You are leading'
                    : '<i class="fa-solid fa-triangle-exclamation"></i> You have been outbid';
                if (wasLeading && !st.leading) toast(`Outbid on ${$('.board-title', card).textContent} — bid ${st.next_bid_fmt} to get back in front`, 'error');
            }
            if (!st.biddable) $('[data-board-status]', card).textContent = 'Bidding closed';
        };
        boards.forEach((board) => board.addEventListener('click', async (event) => {
            const button = event.target.closest('[data-board-bid]');
            if (!button) return;
            const card = button.closest('[data-board-lot]');
            const amount = Number(button.dataset.amount);
            const title = $('.board-title', card).textContent;
            if (!window.confirm(`Bid ${rand(amount)} on the ${title}?\n\nBids are binding offers and cannot be withdrawn.`)) return;
            const label = button.innerHTML;
            button.disabled = true;
            button.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i>';
            const result = await postForm('/ajax/bid.php', { vehicle_id: card.dataset.boardLot, amount });
            button.disabled = false;
            button.innerHTML = label;
            if (result.ok) {
                if (window.momentumTrack) window.momentumTrack('place_bid', { value: result.amount, currency: 'ZAR' });
                card.dataset.hasBid = '1';
                paint(card, result.state);
                toast(`Bid of ${rand(result.amount)} placed — you are leading${result.extended ? ' (closing extended by 2 minutes)' : ''}`, 'success');
            } else {
                if (result.login) return loginRedirect();
                toast(result.error || 'Your bid could not be placed.', 'error');
                if (result.state) paint(card, result.state);
            }
        }));
        const refresh = async () => {
            const ids = cards().map((c) => c.dataset.boardLot);
            if (!ids.length || document.hidden) return;
            try {
                const result = await getJson(`/ajax/state.php?ids=${ids.join(',')}`);
                (result.states || []).forEach((st) => {
                    const card = $(`[data-board-lot="${st.id}"]`);
                    if (card) paint(card, st);
                });
            } catch (error) { /* next tick */ }
        };
        setInterval(refresh, 10000);
    }

    // ── Live refresh of lot cards on listing pages ────────────
    const cards = $$('.vehicle-card[data-vehicle]');
    if (cards.length && !panel) {
        const ids = [...new Set(cards.map((card) => card.dataset.vehicle))].slice(0, 60);
        setInterval(async () => {
            if (document.hidden) return;
            try {
                const result = await getJson(`/ajax/state.php?ids=${ids.join(',')}`);
                (result.states || []).forEach((state) => {
                    $$(`.vehicle-card[data-vehicle="${state.id}"]`).forEach((card) => {
                        const price = $('[data-current-bid]', card);
                        if (price && state.current_bid_fmt) price.textContent = state.current_bid_fmt;
                        const label = $('[data-bid-label]', card);
                        if (label && state.current_bid !== null) label.textContent = 'Current bid';
                        const count = $('[data-bid-count]', card);
                        if (count) count.textContent = state.bid_count;
                        const ends = $('[data-ends]', card);
                        if (ends && state.ends_at) ends.dataset.ends = state.ends_at;
                        if (state.ends_at) card.dataset.close = String(Math.floor(Date.parse(state.ends_at) / 1000) || card.dataset.close);
                        if (Number(card.dataset.bids || 0) === 0 && state.bid_count > 0) card.classList.add('vc-moved-up');
                        card.dataset.bids = String(state.bid_count);
                    });
                });
                // Auction pages: lots with bids stay on top, each half in closing order, so a lot that
                // just took its first bid moves up with the others.
                $$('[data-bids-first]').forEach((grid) => {
                    const all = [...grid.children].filter((el) => el.matches('.vehicle-card'));
                    const sorted = [...all].sort((a, b) => ((Number(b.dataset.bids) > 0) - (Number(a.dataset.bids) > 0))
                        || (Number(a.dataset.close) - Number(b.dataset.close)));
                    if (sorted.some((el, i) => el !== all[i])) sorted.forEach((el) => grid.appendChild(el));
                });
            } catch (error) { /* ignore and retry */ }
        }, 20000);
    }

    // ── Auction calculator ────────────────────────────────────
    // One per page is the usual case (the modal on a lot), but the bidder's dashboard
    // carries its own, so each box is wired up on its own fields.
    $$('[data-auction-calc]').forEach((box) => {
        const premiumRate = Number(box.dataset.premium) || 0;
        const adminFee = Number(box.dataset.adminFee) || 0;
        const vatRate = Number(box.dataset.vat) || 0;
        const input = $('[data-calc-bid]', box);
        const vatToggle = $('[data-calc-vat-toggle]', box);
        const set = (name, value) => { const el = $('[data-calc-' + name + ']', box); if (el) el.textContent = rand(value); };
        const update = () => {
            const bid = Math.max(0, Math.floor(Number(input && input.value) || 0));
            const premium = bid * premiumRate;
            const subtotal = bid + premium + adminFee;
            const vat = vatToggle && !vatToggle.checked ? 0 : subtotal * vatRate;
            set('premium', premium);
            set('admin', adminFee);
            set('subtotal', subtotal);
            set('vat', vat);
            set('total', subtotal + vat);
        };
        input?.addEventListener('input', update);
        vatToggle?.addEventListener('change', update);
        update();
    });

    // ── Delivery calculator (includes/delivery-calc.php) ──────
    $$('[data-delivery-calc]').forEach((box) => {
        let data;
        try { data = JSON.parse(box.dataset.deliveryCalc); } catch (e) { return; }
        const country = $('[data-delivery-country]', box);
        const type = $('[data-delivery-type]', box);
        const price = $('[data-delivery-price]', box);
        const note = $('[data-delivery-note]', box);
        const ask = $('[data-delivery-ask]', box);
        const update = () => {
            const code = country.value;
            const heavy = data.heavy === null ? (type && type.value === 'heavy') : data.heavy;
            if (code === 'ZA') {
                price.textContent = 'Free';
                note.textContent = 'Free delivery anywhere in South Africa.';
                ask.hidden = true;
                return;
            }
            const name = data.countries[code] || code;
            const rate = (data.rates[code] || {})[heavy ? 'heavy' : 'light'];
            price.textContent = rate ? 'From ' + rand(rate) : 'We quote';
            note.textContent = rate
                ? 'An estimate to the main centres of ' + name + '. We confirm the exact price before you pay. Duties and border paperwork are the buyer\'s.'
                : 'Delivery to ' + name + ' is quoted per vehicle. Ask us on WhatsApp before you bid, so you know the full cost.';
            const message = 'Hi Momentum Auctions, please quote delivery to ' + name
                + (data.lot ? ' for the ' + data.lot : (heavy ? ' for a truck / plant' : ' for a car / bakkie')) + '.';
            ask.href = data.whatsapp.split('?')[0] + '?text=' + encodeURIComponent(message);
            ask.hidden = false;
        };
        country.addEventListener('change', update);
        type?.addEventListener('change', update);
        update();
    });

    // ── Finance calculator ────────────────────────────────────
    $$('[data-finance-calc]').forEach((box) => {
        const field = (name) => $('[data-calc-' + name + ']', box);
        const price = field('price');
        const deposit = field('deposit');
        const term = field('term');
        const rate = field('rate');
        const balloon = field('balloon');
        const out = (name, value) => { const el = field(name); if (el) el.textContent = value; };
        const num = (el) => Math.max(0, Number(el && el.value) || 0);

        const update = () => {
            const total = num(price);
            const down = Math.min(num(deposit), total);
            const loan = Math.max(0, total - down);
            const months = Math.max(1, Math.round(num(term)) || 60);
            const monthly = num(rate) / 100 / 12;
            const residual = loan * Math.min(num(balloon), 45) / 100;
            let instalment;
            if (monthly === 0) {
                instalment = (loan - residual) / months;
            } else {
                const factor = Math.pow(1 + monthly, -months);
                instalment = (loan - residual * factor) * monthly / (1 - factor);
            }
            if (!isFinite(instalment) || instalment < 0) instalment = 0;
            const repayable = instalment * months + residual;
            out('monthly', rand(instalment));
            out('financed', rand(loan));
            out('interest', rand(Math.max(0, repayable - loan)));
            out('total', rand(repayable));
            out('balloon-amount', rand(residual));
            const row = $('[data-calc-balloon-row]', box);
            if (row) row.hidden = residual <= 0;
        };

        [price, deposit, term, rate, balloon].forEach((el) => {
            if (!el) return;
            el.addEventListener('input', update);
            el.addEventListener('change', update);
        });
        update();
    });

    // ── File pickers with previews (sell form, admin) ─────────
    $$('[data-file-drop]').forEach((drop) => {
        const input = $('input[type="file"]', drop);
        const previews = document.getElementById(drop.dataset.fileDrop);
        const countLabel = $('[data-file-count]', drop);
        const renderPreviews = () => {
            if (previews) {
                previews.innerHTML = '';
                Array.from(input.files).slice(0, 20).forEach((file) => {
                    if (!file.type.startsWith('image/')) return;
                    const img = document.createElement('img');
                    img.alt = file.name;
                    img.src = URL.createObjectURL(file);
                    previews.appendChild(img);
                });
            }
            if (countLabel) countLabel.textContent = input.files.length ? `${input.files.length} photo${input.files.length === 1 ? '' : 's'} selected` : '';
        };
        input.addEventListener('change', renderPreviews);
        ['dragenter', 'dragover'].forEach((type) => drop.addEventListener(type, (event) => { event.preventDefault(); drop.classList.add('dragover'); }));
        ['dragleave', 'drop'].forEach((type) => drop.addEventListener(type, (event) => { event.preventDefault(); drop.classList.remove('dragover'); }));
        drop.addEventListener('drop', (event) => {
            if (event.dataTransfer?.files?.length) {
                input.files = event.dataTransfer.files;
                renderPreviews();
            }
        });
    });

    // ── Inventory filters ─────────────────────────────────────
    $('[data-filter-toggle]')?.addEventListener('click', () => $('#filters')?.classList.toggle('open'));
    $$('form[data-autosubmit] select').forEach((select) => select.addEventListener('change', () => select.form.submit()));

    // ── Keep the floating buttons out of the way while typing ──
    // On a phone they sit over whatever is in the bottom-right corner, which is usually a
    // field or a button when somebody is filling something in.
    const typingFields = 'input:not([type=hidden]):not([type=checkbox]):not([type=radio]), textarea, select';
    document.addEventListener('focusin', (event) => {
        if (event.target.matches(typingFields)) document.body.classList.add('is-typing');
    });
    document.addEventListener('focusout', (event) => {
        if (event.target.matches(typingFields)) document.body.classList.remove('is-typing');
    });

    // ── Count-up stats ────────────────────────────────────────
    const counters = $$('[data-count]');
    if (counters.length && 'IntersectionObserver' in window && !window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
        const observer = new IntersectionObserver((entries) => entries.forEach((entry) => {
            if (!entry.isIntersecting) return;
            const el = entry.target;
            observer.unobserve(el);
            const target = Number(el.dataset.count) || 0;
            const started = performance.now();
            const step = (time) => {
                const progress = Math.min(1, (time - started) / 1200);
                el.textContent = numberFormat.format(Math.round(target * (1 - Math.pow(1 - progress, 3)))) + (el.dataset.suffix || '');
                if (progress < 1) requestAnimationFrame(step);
            };
            requestAnimationFrame(step);
        }), { threshold: 0.4 });
        counters.forEach((el) => observer.observe(el));
    }
})();
