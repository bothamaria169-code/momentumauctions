/*
 * Admin photo editor (Approve new stock, vehicle edit page): crop, rotate, brightness and
 * contrast, blur a box (number plates), cover a box (a dealer's logo or watermark). No AI —
 * the vehicle stays exactly as it is. Saved through admin/photo-edit.php.
 *
 * Open it with a button: data-photo-edit="<image id>", or data-photo-edit-strip on a button
 * inside a photo strip (edits the photo showing). Pictures with data-photo-id="<image id>"
 * are refreshed after saving.
 */
(() => {
    const script = document.currentScript;
    const endpoint = script.dataset.endpoint;
    const token = script.dataset.token;
    const MAX = 2000;   // longest side kept while editing
    let dlg, canvas, ctx, stage, box, imageId, mode = 'crop', drag = null, sel = null, history = [];
    const adjust = { brightness: 0, contrast: 0 };

    function build() {
        dlg = document.createElement('div');
        dlg.className = 'pe-backdrop';
        dlg.hidden = true;
        dlg.innerHTML = `
          <div class="pe-dialog" role="dialog" aria-modal="true" aria-label="Edit photo">
            <div class="pe-head"><strong>Edit photo</strong><span class="pe-msg" data-pe-msg></span>
              <button type="button" class="pe-x" data-pe="close" aria-label="Close">&times;</button></div>
            <div class="pe-tools">
              <span class="pe-group">
                <button type="button" class="btn btn-sm" data-pe-mode="crop"><i class="fa-solid fa-crop-simple"></i> Crop</button>
                <button type="button" class="btn btn-sm" data-pe-mode="blur"><i class="fa-solid fa-droplet-slash"></i> Blur box</button>
                <button type="button" class="btn btn-sm" data-pe-mode="cover"><i class="fa-solid fa-square"></i> Cover box</button>
              </span>
              <span class="pe-group">
                <button type="button" class="btn btn-sm btn-outline" data-pe="left" aria-label="Rotate left"><i class="fa-solid fa-rotate-left"></i></button>
                <button type="button" class="btn btn-sm btn-outline" data-pe="right" aria-label="Rotate right"><i class="fa-solid fa-rotate-right"></i></button>
                <button type="button" class="btn btn-sm btn-outline" data-pe="undo"><i class="fa-solid fa-arrow-rotate-left"></i> Undo</button>
              </span>
              <label class="pe-slider">Brightness <input type="range" min="-60" max="60" value="0" data-pe-adjust="brightness"></label>
              <label class="pe-slider">Contrast <input type="range" min="-60" max="60" value="0" data-pe-adjust="contrast"></label>
            </div>
            <div class="pe-stage" data-pe-stage><canvas></canvas><div class="pe-box" data-pe-box hidden></div>
              <button type="button" class="btn btn-brand btn-sm pe-apply" data-pe="crop-apply" hidden><i class="fa-solid fa-check"></i> Crop to this</button></div>
            <p class="help pe-hint" data-pe-hint></p>
            <div class="pe-foot">
              <button type="button" class="btn btn-outline" data-pe="close">Cancel</button>
              <button type="button" class="btn btn-brand" data-pe="save"><i class="fa-solid fa-floppy-disk"></i> Save photo</button>
            </div>
          </div>`;
        document.body.appendChild(dlg);
        canvas = dlg.querySelector('canvas');
        ctx = canvas.getContext('2d', { willReadFrequently: true });
        stage = dlg.querySelector('[data-pe-stage]');
        box = dlg.querySelector('[data-pe-box]');

        dlg.addEventListener('click', (e) => {
            const m = e.target.closest('[data-pe-mode]');
            if (m) return setMode(m.dataset.peMode);
            const act = e.target.closest('[data-pe]')?.dataset.pe;
            if (act === 'close' || e.target === dlg) close();
            if (act === 'left' || act === 'right') rotate(act === 'left' ? -1 : 1);
            if (act === 'undo') undo();
            if (act === 'crop-apply') cropApply();
            if (act === 'save') save();
        });
        dlg.querySelectorAll('[data-pe-adjust]').forEach((input) => input.addEventListener('input', () => {
            adjust[input.dataset.peAdjust] = Number(input.value);
            canvas.style.filter = `brightness(${100 + adjust.brightness}%) contrast(${100 + adjust.contrast}%)`;
        }));
        stage.addEventListener('pointerdown', (e) => {
            if (e.target.closest('button')) return;
            const p = point(e);
            drag = { x: p.x, y: p.y };
            sel = null;
            stage.setPointerCapture(e.pointerId);
            dlg.querySelector('[data-pe="crop-apply"]').hidden = true;
        });
        stage.addEventListener('pointermove', (e) => {
            if (!drag) return;
            const p = point(e);
            sel = { x: Math.min(drag.x, p.x), y: Math.min(drag.y, p.y), w: Math.abs(p.x - drag.x), h: Math.abs(p.y - drag.y) };
            showBox();
        });
        stage.addEventListener('pointerup', () => {
            if (!drag) return;
            drag = null;
            if (!sel || sel.w < 8 || sel.h < 8) { box.hidden = true; sel = null; return; }
            if (mode === 'crop') { dlg.querySelector('[data-pe="crop-apply"]').hidden = false; return; }
            snapshot();
            mode === 'blur' ? pixelate(sel) : cover(sel);
            box.hidden = true;
            sel = null;
        });
        document.addEventListener('keydown', (e) => { if (!dlg.hidden && e.key === 'Escape') close(); });
    }

    // Canvas pixels under the pointer.
    function point(e) {
        const r = canvas.getBoundingClientRect();
        const x = Math.max(0, Math.min(r.width, e.clientX - r.left)), y = Math.max(0, Math.min(r.height, e.clientY - r.top));
        return { x: x * canvas.width / r.width, y: y * canvas.height / r.height };
    }
    function showBox() {
        const r = canvas.getBoundingClientRect(), s = stage.getBoundingClientRect(), k = r.width / canvas.width;
        Object.assign(box.style, { left: (r.left - s.left + sel.x * k) + 'px', top: (r.top - s.top + sel.y * k) + 'px', width: sel.w * k + 'px', height: sel.h * k + 'px' });
        box.hidden = false;
    }
    function setMode(m) {
        mode = m;
        dlg.querySelectorAll('[data-pe-mode]').forEach((b) => b.classList.toggle('btn-dark', b.dataset.peMode === m));
        dlg.querySelector('[data-pe-hint]').textContent = {
            crop: 'Drag over the part to keep, then press "Crop to this".',
            blur: 'Drag a box over a number plate or anything private — it is blurred straight away.',
            cover: 'Drag a box over a dealer\'s logo or watermark — it is covered with the colour around it.',
        }[m];
        box.hidden = true;
        dlg.querySelector('[data-pe="crop-apply"]').hidden = true;
    }
    function copy() {
        const c = document.createElement('canvas');
        c.width = canvas.width; c.height = canvas.height;
        c.getContext('2d').drawImage(canvas, 0, 0);
        return c;
    }
    function snapshot() { history.push(copy()); if (history.length > 15) history.shift(); }
    function undo() {
        const c = history.pop();
        if (!c) return;
        canvas.width = c.width; canvas.height = c.height;
        ctx.drawImage(c, 0, 0);
    }
    function rotate(dir) {
        snapshot();
        const c = copy();
        canvas.width = c.height; canvas.height = c.width;
        ctx.save();
        ctx.translate(canvas.width / 2, canvas.height / 2);
        ctx.rotate(dir * Math.PI / 2);
        ctx.drawImage(c, -c.width / 2, -c.height / 2);
        ctx.restore();
    }
    function cropApply() {
        if (!sel) return;
        snapshot();
        const c = copy();
        canvas.width = Math.round(sel.w); canvas.height = Math.round(sel.h);
        ctx.drawImage(c, sel.x, sel.y, sel.w, sel.h, 0, 0, canvas.width, canvas.height);
        box.hidden = true; sel = null;
        dlg.querySelector('[data-pe="crop-apply"]').hidden = true;
    }
    // Blur by pixelating: blocks about a sixth of the box's height, unreadable but tidy.
    function pixelate(s) {
        const size = Math.max(6, Math.round(Math.min(s.w, s.h) / 6));
        const small = document.createElement('canvas');
        small.width = Math.max(1, Math.round(s.w / size)); small.height = Math.max(1, Math.round(s.h / size));
        small.getContext('2d').drawImage(canvas, s.x, s.y, s.w, s.h, 0, 0, small.width, small.height);
        ctx.save();
        ctx.imageSmoothingEnabled = false;
        ctx.drawImage(small, 0, 0, small.width, small.height, s.x, s.y, s.w, s.h);
        ctx.restore();
    }
    // Cover with the average colour of a thin frame around the box, so it blends in.
    function cover(s) {
        const pad = Math.max(4, Math.round(Math.min(s.w, s.h) * 0.08));
        const x0 = Math.max(0, Math.round(s.x - pad)), y0 = Math.max(0, Math.round(s.y - pad));
        const x1 = Math.min(canvas.width, Math.round(s.x + s.w + pad)), y1 = Math.min(canvas.height, Math.round(s.y + s.h + pad));
        const data = ctx.getImageData(x0, y0, x1 - x0, y1 - y0).data;
        let r = 0, g = 0, b = 0, n = 0;
        for (let y = 0; y < y1 - y0; y++) {
            for (let x = 0; x < x1 - x0; x++) {
                const inside = x0 + x >= s.x && x0 + x < s.x + s.w && y0 + y >= s.y && y0 + y < s.y + s.h;
                if (inside) continue;
                const i = (y * (x1 - x0) + x) * 4;
                r += data[i]; g += data[i + 1]; b += data[i + 2]; n++;
            }
        }
        ctx.fillStyle = n ? `rgb(${r / n | 0},${g / n | 0},${b / n | 0})` : '#888';
        ctx.fillRect(s.x, s.y, s.w, s.h);
    }
    // Brightness and contrast go into the pixels when saving (the preview is a CSS filter).
    function bake() {
        if (!adjust.brightness && !adjust.contrast) return;
        const img = ctx.getImageData(0, 0, canvas.width, canvas.height), d = img.data;
        const bf = 1 + adjust.brightness / 100, cf = 1 + adjust.contrast / 100;
        for (let i = 0; i < d.length; i += 4) {
            for (let k = 0; k < 3; k++) d[i + k] = Math.max(0, Math.min(255, ((d[i + k] * bf) - 128) * cf + 128));
        }
        ctx.putImageData(img, 0, 0);
    }
    function message(text, bad) {
        const m = dlg.querySelector('[data-pe-msg]');
        m.textContent = text; m.style.color = bad ? 'var(--live)' : '';
    }

    function open(id) {
        if (!dlg) build();
        imageId = id; history = []; adjust.brightness = adjust.contrast = 0;
        dlg.querySelectorAll('[data-pe-adjust]').forEach((i) => { i.value = 0; });
        canvas.style.filter = '';
        dlg.hidden = false;
        document.body.classList.add('pe-open');
        setMode('crop');
        message('Loading the photo…');
        const img = new Image();
        img.onload = () => {
            const k = Math.min(1, MAX / Math.max(img.naturalWidth, img.naturalHeight));
            canvas.width = Math.round(img.naturalWidth * k); canvas.height = Math.round(img.naturalHeight * k);
            ctx.drawImage(img, 0, 0, canvas.width, canvas.height);
            message('');
        };
        img.onerror = () => message('This photo could not be loaded for editing.', true);
        img.src = endpoint + '?image=' + encodeURIComponent(id) + '&t=' + Date.now();
    }
    function close() { if (dlg) { dlg.hidden = true; document.body.classList.remove('pe-open'); } }
    function save() {
        bake();
        message('Saving…');
        canvas.toBlob((blob) => {
            const body = new FormData();
            body.append('_token', token); body.append('image', imageId); body.append('photo', blob, 'photo.jpg');
            fetch(endpoint, { method: 'POST', body, credentials: 'same-origin' })
                .then((r) => r.json())
                .then((res) => {
                    if (!res.ok) return message(res.error || 'Not saved.', true);
                    document.querySelectorAll('[data-photo-id="' + imageId + '"]').forEach((el) => {
                        if (el.tagName === 'IMG') el.src = res.src + (res.src.includes('?') ? '&' : '?') + 'v=' + Date.now();
                        if (el.tagName === 'A') el.href = res.full;
                    });
                    close();
                })
                .catch(() => message('Not saved — check the connection and try again.', true));
        }, 'image/jpeg', 0.9);
    }

    document.addEventListener('click', (e) => {
        const one = e.target.closest('[data-photo-edit]');
        if (one) { e.preventDefault(); return open(one.dataset.photoEdit); }
        const inStrip = e.target.closest('[data-photo-edit-strip]');
        if (inStrip) {
            e.preventDefault();
            const strip = inStrip.parentNode.querySelector('[data-strip]');
            const items = strip ? [...strip.querySelectorAll('[data-photo-id]')].filter((el) => el.tagName === 'IMG') : [];
            const at = strip ? Math.round(strip.scrollLeft / strip.clientWidth) : 0;
            if (items[at]) open(items[at].dataset.photoId);
        }
    });
})();
