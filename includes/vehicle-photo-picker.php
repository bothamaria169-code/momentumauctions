<?php
/**
 * Choose a vehicle by photo: a "See them with photos" button and a preview of the chosen
 * vehicle under a vehicle <select>. The <select> stays the real field (the calculators listen
 * to it); this only sets it. Needs data-photo / data-km on the options.
 * Set $pickerFor to the select's id before including.
 */
$pickerFor = $pickerFor ?? '';
?>
<div class="vpp" data-vpp-for="<?= e($pickerFor) ?>">
    <div class="vpp-chosen" hidden><img alt="" width="120" height="90"><span></span></div>
    <button class="btn btn-outline btn-sm" type="button" data-vpp-open><i class="fa-regular fa-images"></i> See the vehicles with photos</button>
</div>
<?php if (empty($GLOBALS['vpp_assets'])): $GLOBALS['vpp_assets'] = true; ?>
<dialog class="vpp-dialog" id="vppDialog">
    <div class="vpp-head"><strong>Choose your vehicle</strong><button class="btn btn-outline btn-sm" type="button" data-vpp-close>Close</button></div>
    <input class="input" type="search" placeholder="Search: make, model or year" data-vpp-search>
    <div class="vpp-grid"></div>
</dialog>
<style>
    .vpp{display:flex;flex-direction:column;gap:.4rem;margin-top:.4rem;align-items:flex-start}
    .vpp-chosen{display:flex;gap:.6rem;align-items:center;font-size:.9rem}
    /* display:flex beats the browser's own [hidden] rule, so the empty placeholder photo
       showed as a broken image until one was picked. */
    .vpp-chosen[hidden]{display:none}
    .vpp [hidden]{display:none!important}
    .vpp-chosen img{width:120px;height:90px;object-fit:cover;border-radius:8px;background:#f2f4f3}
    .vpp-dialog{width:min(960px,96vw);max-height:92vh;border:0;border-radius:14px;padding:1rem}
    .vpp-dialog[open]{display:flex;flex-direction:column;gap:.6rem}
    .vpp-dialog::backdrop{background:rgba(0,0,0,.55)}
    .vpp-head{display:flex;justify-content:space-between;align-items:center;gap:.5rem}
    .vpp-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(160px,1fr));gap:.6rem;overflow:auto;max-height:70vh}
    .vpp-item{display:flex;flex-direction:column;gap:.15rem;text-align:left;border:2px solid #e3e8e5;border-radius:10px;padding:.4rem;background:#fff;cursor:pointer;font:inherit;font-size:.85rem;color:inherit}
    .vpp-item:hover,.vpp-item.is-on{border-color:#1d1d6d;box-shadow:0 0 0 3px rgba(31,107,58,.15)}
    .vpp-item img,.vpp-item .vpp-none{width:100%;aspect-ratio:4/3;object-fit:cover;border-radius:6px;background:#f2f4f3;display:flex;align-items:center;justify-content:center;color:#888}
    .vpp-item b{line-height:1.2}
</style>
<script>
(function () {
    var dlg = document.getElementById('vppDialog'), grid = dlg.querySelector('.vpp-grid'), current = null;
    function esc(s) { var d = document.createElement('div'); d.textContent = s; return d.innerHTML; }
    function show(box, sel) {
        var o = sel.options[sel.selectedIndex], c = box.querySelector('.vpp-chosen');
        if (!o || !o.value) { c.hidden = true; return; }
        var img = c.querySelector('img');
        if (o.dataset.photo) { img.src = o.dataset.photo; img.hidden = false; } else { img.hidden = true; }
        c.querySelector('span').textContent = o.textContent.trim();
        c.hidden = false;
    }
    document.querySelectorAll('.vpp').forEach(function (box) {
        var sel = document.getElementById(box.dataset.vppFor);
        if (!sel) return;
        sel.addEventListener('change', function () { show(box, sel); });
        show(box, sel);
        box.querySelector('[data-vpp-open]').addEventListener('click', function () {
            current = {box: box, sel: sel};
            var html = '';
            Array.prototype.forEach.call(sel.options, function (o) {
                if (!o.value) return;
                var label = o.textContent.trim();
                html += '<button type="button" class="vpp-item' + (o.selected ? ' is-on' : '') + '" data-v="' + esc(o.value) + '" data-t="' + esc(label.toLowerCase()) + '">'
                    + (o.dataset.photo ? '<img loading="lazy" alt="" src="' + esc(o.dataset.photo) + '">' : '<span class="vpp-none">No photo yet</span>')
                    + '<b>' + esc(label) + '</b>' + (o.dataset.km ? '<span class="help">' + esc(o.dataset.km) + '</span>' : '') + '</button>';
            });
            grid.innerHTML = html || '<p class="help">No vehicles available right now.</p>';
            dlg.querySelector('[data-vpp-search]').value = '';
            dlg.showModal();
        });
    });
    grid.addEventListener('click', function (ev) {
        var b = ev.target.closest('.vpp-item');
        if (!b || !current) return;
        current.sel.value = b.dataset.v;
        current.sel.dispatchEvent(new Event('change', {bubbles: true}));
        dlg.close();
    });
    dlg.querySelector('[data-vpp-close]').addEventListener('click', function () { dlg.close(); });
    dlg.querySelector('[data-vpp-search]').addEventListener('keydown', function (ev) { if (ev.key === 'Enter') ev.preventDefault(); });
    dlg.querySelector('[data-vpp-search]').addEventListener('input', function () {
        var words = this.value.toLowerCase().trim().split(/\s+/);
        grid.querySelectorAll('.vpp-item').forEach(function (b) {
            b.style.display = words.every(function (w) { return b.dataset.t.indexOf(w) > -1; }) ? '' : 'none';
        });
    });
})();
</script>
<?php endif; ?>
