/* QRRS order tracking page: English, modern layout. Keeps the same form ids and lookup. */
(function () {
    'use strict';
    var CFG = window.QRRS_TRACK || {};
    var $ = function (id) { return document.getElementById(id); };
    var timer = null;

    function esc(t) {
        return String(t == null ? '' : t).replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    }
    function money(n) { return '৳' + Number(n || 0).toFixed(2); }

    function ensureStyle() {
        if (document.getElementById('qtr-style')) return;
        var st = document.createElement('style');
        st.id = 'qtr-style';
        st.textContent = ''
            + '#qtr-result .qtr-card{background:linear-gradient(160deg,#1c1c1c,#141414);border:1px solid #262626;border-radius:20px;padding:20px;color:#f5f5f5;box-shadow:0 20px 50px rgba(0,0,0,.35)}'
            + '.qtr-top{display:flex;justify-content:space-between;align-items:flex-start;gap:12px;flex-wrap:wrap}'
            + '.qtr-code{font-size:12px;color:#9ca3af;letter-spacing:.06em}'
            + '.qtr-code b{display:block;font-size:22px;color:#fb923c;letter-spacing:.2em;font-family:monospace;margin-top:2px}'
            + '.qtr-pill{padding:5px 12px;border-radius:999px;font-size:12px;font-weight:800;background:rgba(249,115,22,.16);color:#fdba74}'
            + '.qtr-pill.ok{background:rgba(34,197,94,.16);color:#86efac}'
            + '.qtr-pill.bad{background:rgba(239,68,68,.16);color:#fca5a5}'
            + '.qtr-sec{margin-top:20px;padding-top:16px;border-top:1px solid #262626}'
            + '.qtr-sec h4{margin:0 0 10px;font-size:11px;letter-spacing:.12em;text-transform:uppercase;color:#9ca3af;font-weight:800}'
            + '.qtr-steps{position:relative}'
            + '.qtr-step{display:flex;gap:14px;align-items:flex-start;padding:8px 0;position:relative}'
            + '.qtr-step:not(:last-child)::after{content:"";position:absolute;left:13px;top:34px;bottom:-8px;width:2px;background:#2a2a2a}'
            + '.qtr-step.done:not(:last-child)::after{background:#16a34a}'
            + '.qtr-dot{width:28px;height:28px;border-radius:50%;flex:0 0 28px;display:flex;align-items:center;justify-content:center;font-size:13px;font-weight:800;background:#262626;color:#64748b}'
            + '.qtr-step.done .qtr-dot{background:#16a34a;color:#fff}'
            + '.qtr-step.now .qtr-dot{background:#f97316;color:#fff;box-shadow:0 0 0 5px rgba(249,115,22,.2);animation:qtrPulse 1.6s infinite}'
            + '@keyframes qtrPulse{0%,100%{box-shadow:0 0 0 5px rgba(249,115,22,.2)}50%{box-shadow:0 0 0 9px rgba(249,115,22,.05)}}'
            + '.qtr-label{font-size:14px;font-weight:600;color:#6b7280;padding-top:4px}'
            + '.qtr-step.done .qtr-label{color:#e5e7eb}'
            + '.qtr-step.now .qtr-label{color:#fff;font-weight:800}'
            + '.qtr-now{font-size:11px;color:#fb923c;margin-left:6px;font-weight:800;letter-spacing:.06em}'
            + '.qtr-item{display:flex;justify-content:space-between;gap:12px;padding:9px 0;border-bottom:1px dashed #262626;font-size:14px}'
            + '.qtr-item:last-child{border-bottom:0}'
            + '.qtr-item .n{color:#e5e7eb}'
            + '.qtr-item .n small{color:#9ca3af;margin-left:6px}'
            + '.qtr-item .p{color:#fff;font-weight:700;white-space:nowrap}'
            + '.qtr-total{display:flex;justify-content:space-between;align-items:center;margin-top:10px;padding-top:12px;border-top:1px solid #333}'
            + '.qtr-total span{color:#9ca3af;font-size:13px}'
            + '.qtr-total b{font-size:20px;color:#fb923c;font-weight:900}'
            + '.qtr-info{display:grid;gap:10px}'
            + '.qtr-row{display:flex;justify-content:space-between;gap:12px;font-size:14px}'
            + '.qtr-row span{color:#9ca3af}'
            + '.qtr-row b{color:#fff;text-align:right;font-weight:700}'
            + '.qtr-foot{margin-top:16px;font-size:12px;color:#6b7280;text-align:center}'
            + '.qtr-banner{margin-top:14px;padding:12px 14px;border-radius:14px;font-weight:800;text-align:center}'
            + '.qtr-banner.ok{background:rgba(34,197,94,.14);color:#86efac}'
            + '.qtr-banner.bad{background:rgba(239,68,68,.14);color:#fca5a5}';
        document.head.appendChild(st);
    }

    function render(d) {
        ensureStyle();
        var box = $('qtr-result');
        var statusPill = d.cancelled
            ? '<span class="qtr-pill bad">Cancelled</span>'
            : (d.done ? '<span class="qtr-pill ok">Completed</span>' : '<span class="qtr-pill">In progress</span>');

        var steps = (d.steps || []).map(function (label, i) {
            var state = d.cancelled ? 'todo' : (i < d.current ? 'done' : (i === d.current ? 'now' : 'todo'));
            var dot = state === 'done' ? '✓' : (i + 1);
            return '<div class="qtr-step ' + state + '"><div class="qtr-dot">' + dot + '</div>'
                + '<div class="qtr-label">' + esc(label) + (state === 'now' ? '<span class="qtr-now">NOW</span>' : '') + '</div></div>';
        }).join('');

        var items = (d.items || []).map(function (it) {
            return '<div class="qtr-item"><div class="n">' + esc(it.name) + '<small>× ' + it.qty + '</small></div>'
                + '<div class="p">' + money(it.price) + '</div></div>';
        }).join('');

        var info = '<div class="qtr-info">'
            + (d.name ? '<div class="qtr-row"><span>Name</span><b>' + esc(d.name) + '</b></div>' : '')
            + '<div class="qtr-row"><span>Order type</span><b>' + esc(d.mode || (d.delivery ? 'Delivery' : 'Pickup')) + '</b></div>'
            + (d.address ? '<div class="qtr-row"><span>' + (d.delivery ? 'Delivery address' : 'Pickup point') + '</span><b>' + esc(d.address) + '</b></div>' : '')
            + '<div class="qtr-row"><span>Placed</span><b>' + esc(d.placed) + '</b></div>'
            + '</div>';

        var banner = d.cancelled
            ? '<div class="qtr-banner bad">This order was cancelled.</div>'
            : (d.done ? '<div class="qtr-banner ok">Thank you! Your order is complete.</div>' : '');

        box.innerHTML = '<div class="qtr-card">'
            + '<div class="qtr-top"><div class="qtr-code">Order token<b>' + esc(d.code) + '</b></div>' + statusPill + '</div>'
            + banner
            + '<div class="qtr-sec"><h4>Progress</h4><div class="qtr-steps">' + steps + '</div></div>'
            + (items ? '<div class="qtr-sec"><h4>Items</h4>' + items
                + (d.total != null ? '<div class="qtr-total"><span>Total</span><b>' + money(d.total) + '</b></div>' : '') + '</div>' : '')
            + '<div class="qtr-sec"><h4>Details</h4>' + info + '</div>'
            + '<div class="qtr-foot">This page refreshes automatically.</div>'
            + '</div>';
    }

    function lookup(code, phone) {
        var body = new URLSearchParams({ action: 'qrrs_track_order', code: code, phone: phone });
        return fetch(CFG.ajax, { method: 'POST', body: body, credentials: 'same-origin' })
            .then(function (r) { return r.text(); })
            .then(function (t) {
                var j; try { j = JSON.parse(t); } catch (e) { j = { success: false, data: 'Server error. Please try again.' }; }
                if (!j.success) { $('qtr-err').textContent = j.data; $('qtr-result').innerHTML = ''; return; }
                $('qtr-err').textContent = '';
                render(j.data);
                clearTimeout(timer);
                if (!j.data.done && !j.data.cancelled) {
                    timer = setTimeout(function () { lookup(code, phone); }, 30000);
                }
            })
            .catch(function () { $('qtr-err').textContent = 'Network error. Please try again.'; });
    }

    function start() {
        if (!$('qtr')) return;
        if (CFG.code) { $('qtr-code').value = CFG.code; }
        // Enter in either box does the same as the Track order button.
        ['qtr-code', 'qtr-phone'].forEach(function (id) {
            $(id).addEventListener('keydown', function (e) {
                if (e.key === 'Enter') { e.preventDefault(); $('qtr-go').click(); }
            });
        });
        $('qtr-go').addEventListener('click', function () {
            var code = $('qtr-code').value.replace(/[^A-Za-z0-9]/g, '').toUpperCase();
            var phone = $('qtr-phone').value.replace(/[\s-]/g, '');
            if (code.length !== 6) { $('qtr-err').textContent = 'Enter the 6-character order token.'; return; }
            if (!/^01[3-9]\d{8}$/.test(phone)) { $('qtr-err').textContent = 'Enter the mobile number used for the order.'; return; }
            lookup(code, phone);
        });
    }
    start();
})();