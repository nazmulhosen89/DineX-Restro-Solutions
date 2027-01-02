/* QRRS public online order page: card grid, popup option sheet, popup checkout */
(function () {
    'use strict';
    var CFG = window.QRRS_PUB || {};
    var AJAX = CFG.ajax, TOKEN = CFG.token;
    var ROOM = new URLSearchParams(window.location.search).get('rt') || '';
    var SELF = new URLSearchParams(window.location.search).get('self') === '1';
    var S = { data: null, type: '', cat: 0, cart: [], busy: false };
    var $ = function (id) { return document.getElementById(id); };
    var money = function (n) { return '৳' + Number(n || 0).toFixed(2); };
    function esc(t) { return String(t == null ? '' : t).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }

    function post(action, data) {
        var b = new URLSearchParams(Object.assign({ action: action, token: TOKEN }, data || {}));
        return fetch(AJAX, { method: 'POST', body: b, credentials: 'same-origin' }).then(function (r) {
            return r.text().then(function (t) {
                try { return JSON.parse(t); }
                catch (e) { return { success: false, data: 'Server error (HTTP ' + r.status + ').' }; }
            });
        }).catch(function () { return { success: false, data: 'Network error. Please try again.' }; });
    }

    /* ---------- header, services, chips ---------- */
    function renderHead() {
        $('qpo-name').textContent = S.data.restaurant;
        if (S.data.room) { $('qpo-name').textContent = S.data.restaurant + ' · Room ' + S.data.room.number; }
        $('qpo-status').innerHTML = S.data.open
            ? '<span class="qpo-status open">● Open now</span>'
            : '<span class="qpo-status closed">● Closed now</span>' + (S.data.next ? ' <small>We open ' + esc(S.data.next) + '</small>' : '');
    }
    function renderServices() {
        var box = $('qpo-services'); box.innerHTML = '';
        if (!S.data.services.length) { box.innerHTML = '<span style="color:#9ca3af;font-size:14px;">Online ordering is not available right now.</span>'; return; }
        if (!S.type) S.type = S.data.services[0];
        var names = { take_out: 'Take-away', delivery: 'Delivery', room_service: 'Room service', self_service: 'Self-service' };
        S.data.services.forEach(function (s) {
            var b = document.createElement('button');
            b.type = 'button'; b.textContent = (s === 'take_out' && S.data.cloud) ? 'Pickup' : (names[s] || s);
            b.className = (S.type === s) ? 'on' : '';
            b.onclick = function () { S.type = s; renderServices(); };
            box.appendChild(b);
        });
    }
    function renderChips() {
        var box = $('qpo-chips'); box.innerHTML = '';
        var all = [{ id: 0, category_name: 'All items' }].concat(S.data.categories);
        all.forEach(function (c) {
            var b = document.createElement('button');
            b.type = 'button'; b.className = 'qpo-chip' + (S.cat === c.id ? ' on' : '');
            b.textContent = c.category_name;
            b.onclick = function () { S.cat = c.id; renderChips(); renderGrid(); };
            box.appendChild(b);
        });
    }

    /* ---------- offers (same rules as the server) ---------- */
    function minQty(it) { return Math.max(1, Number((it && it.min_qty) || 1)); }
    function linePrice(base, o, qty) {
        if (!o) return base;
        var q = qty || 1;
        if (o.type === 'buyget') return base;                       // free units are separate lines
        if (o.type === 'percent') return Math.max(0, Math.round(base * (1 - o.amount / 100) * 100) / 100);
        return Math.max(0, Math.round((base - o.amount) * 100) / 100);
    }
    function pickOfferJS(item, sizeIds, base) {
        var best = item.offer || null;
        function disc(o, p) { if (!o) return 0; return o.type === 'buyget' ? 0 : (o.type === 'percent' ? p * o.amount / 100 : Math.min(o.amount, p)); }
        var bestD = disc(best, base);
        (item.variant_offers || []).forEach(function (vo) {
            var hit = (sizeIds || []).some(function (id) { return vo.ids.indexOf(parseInt(id, 10)) !== -1; });
            if (!hit) return;
            var d = disc(vo, base);
            if (d > bestD) { bestD = d; best = vo; }
        });
        return best;
    }
    function priceTag(i) {
        var o = i.offer, base = Number(i.price), html = money(base);
        if (o && o.type !== 'buyget' && linePrice(base, o, 1) < base) {
            html = '<s style="color:#94a3b8;font-size:12px;margin-right:6px;">' + money(base) + '</s><b style="color:#dc2626;">' + money(linePrice(base, o, 1)) + '</b>';
        }
        (i.offer_names || []).forEach(function (n) {
            if (o && n === o.name) return;
            html += '<span style="display:block;margin-top:4px;background:#fef3c7;color:#92400e;font-size:10px;font-weight:800;padding:2px 6px;border-radius:5px;width:max-content;">' + esc(n) + '</span>';
        });
        return html;
    }
    // Buy X get Y: free units become separate lines at price 0, kept in step with the paid lines
    function syncFree() {
        S.cart = S.cart.filter(function (l) { return !l.auto_free; });
        var extra = [];
        S.cart.forEach(function (l) {
            if (!l.buyget || !l.buyget.amount || !l.buyget.get_qty) return;
            var n = Math.floor(l.qty / l.buyget.amount) * l.buyget.get_qty;
            if (n <= 0) return;
            extra.push({ key: 'free|' + l.key, id: l.buyget.free_item_id, name: 'Free: ' + l.buyget.free_name + ' (' + l.buyget.name + ')',
                         price: 0, base: 0, qty: n, offer: null, buyget: null, auto_free: true, size_value_ids: '', variants_selected: '', label: '' });
        });
        S.cart = S.cart.concat(extra);
    }

    /* ---------- grid ---------- */
    function lineFor(key) { return S.cart.filter(function (l) { return l.key === key; })[0]; }
    function renderGrid() {
        var grid = $('qpo-grid');
        var items = S.data.items.filter(function (i) { return !S.cat || i.cat === S.cat; });
        if (!items.length) { grid.innerHTML = '<div class="qpo-empty">No items in this category.</div>'; return; }
        grid.innerHTML = items.map(function (i) {
            var img = i.image ? '<img src="' + esc(i.image) + '" alt="' + esc(i.name) + '" loading="lazy">' : '🍽';
            var price = (i.custom && !i.price) ? 'Choose size' : priceTag(i);
            var action;
            if (i.custom) {
                action = '<button type="button" class="qpo-add alt" data-act="options" data-id="' + i.id + '">Customize</button>';
            } else {
                var l = lineFor(i.id + '||');
                action = l
                    ? '<div class="qpo-stepper"><button type="button" data-act="minus" data-key="' + esc(i.id + '||') + '">−</button><span>' + l.qty + '</span><button type="button" data-act="plus" data-key="' + esc(i.id + '||') + '">+</button></div>'
                    : '<button type="button" class="qpo-add" data-act="add" data-id="' + i.id + '">+ Add</button>';
            }
            return '<article class="qpo-card"><div class="qpo-img">' + img + '</div><div class="qpo-body">'
                + '<div class="qpo-name">' + esc(i.name) + '</div>'
                + '<div class="qpo-desc">' + esc(i.desc) + '</div>'
                + '<div class="qpo-foot"><span class="qpo-price">' + price + '</span>' + action + '</div></div></article>';
        }).join('');
    }
    function itemById(id) { return S.data.items.filter(function (i) { return i.id === Number(id); })[0]; }

    /* ---------- cart ---------- */
    function cartTotal() { return S.cart.reduce(function (a, l) { return a + l.price * l.qty; }, 0); }
    function cartCount() { return S.cart.reduce(function (a, l) { return a + l.qty; }, 0); }
    function updateBar() {
        syncFree();
        var bar = $('qpo-cartbar');
        if (!S.cart.length) { bar.hidden = true; return; }
        bar.hidden = false;
        $('qpo-cartcount').textContent = cartCount();
        $('qpo-carttotal').textContent = money(cartTotal());
    }
    function changeLine(key, delta) {
        var l = lineFor(key); if (!l || l.auto_free) return;
        l.qty += delta;
        if (l.qty <= 0 || (l.min && l.qty < l.min)) S.cart = S.cart.filter(function (x) { return x !== l; });
        renderGrid(); updateBar();
        var lines = document.getElementById('qpo-lines');
        if (lines) lines.innerHTML = cartRows();
        if (!S.cart.length && !document.getElementById('qpo-body')) return;
        if (!S.cart.length) { closeSheet(); return; }
        refreshCheckoutTotals();
    }
    function minNotice(it) {
        var m = minQty(it);
        if (m <= 1) return;
        var msg = (it.min_note && String(it.min_note).trim()) ? it.min_note : ('Minimum order for this item is ' + m + '.');
        if (!document.getElementById('qpo-note-style')) {
            var st = document.createElement('style');
            st.id = 'qpo-note-style';
            st.textContent = '.qpo-note-bg{position:fixed;inset:0;background:rgba(0,0,0,.6);display:flex;align-items:center;justify-content:center;z-index:99999;padding:16px}'
                + '.qpo-note{background:#161616;color:#f5f5f5;border:1px solid #2a2a2a;border-radius:16px;max-width:360px;width:100%;padding:22px 20px 18px;box-shadow:0 20px 50px rgba(0,0,0,.5);font-family:inherit}'
                + '.qpo-note .ic{width:44px;height:44px;border-radius:50%;background:rgba(249,115,22,.15);color:#f97316;display:flex;align-items:center;justify-content:center;font-size:22px;margin:0 auto 12px}'
                + '.qpo-note h4{margin:0 0 6px;font-size:16px;font-weight:700;text-align:center}'
                + '.qpo-note p{margin:0 0 16px;font-size:14px;line-height:1.55;color:#cbd5e1;text-align:center}'
                + '.qpo-note .qpo-note-ok{display:block;width:100%;border:0;border-radius:10px;background:#f97316;color:#fff;font-weight:700;font-size:15px;padding:11px;cursor:pointer}';
            document.head.appendChild(st);
        }
        var bg = document.createElement('div');
        bg.className = 'qpo-note-bg';
        bg.innerHTML = '<div class="qpo-note" role="dialog" aria-modal="true">'
            + '<div class="ic">!</div>'
            + '<h4>' + esc(it.name) + '</h4>'
            + '<p>' + esc(msg) + '</p>'
            + '<button type="button" class="qpo-note-ok">OK</button></div>';
        document.body.appendChild(bg);
        var close = function () { if (bg.parentNode) bg.parentNode.removeChild(bg); };
        bg.addEventListener('click', function (e) { if (e.target === bg) close(); });
        bg.querySelector('.qpo-note-ok').addEventListener('click', close);
    }
    function addSimple(item) {
        var key = item.id + '||';
        var l = lineFor(key);
        if (!l) minNotice(item);
        if (l) l.qty++; else { var o1 = pickOfferJS(item, [], Number(item.price)); S.cart.push({ key: key, id: item.id, name: item.name, base: Number(item.price), offer: o1, buyget: item.buyget || null, price: linePrice(Number(item.price), o1, 1), qty: minQty(item), min: minQty(item), size_value_ids: '', variants_selected: '', label: '' }); };
        renderGrid(); updateBar();
    }

    /* ---------- option sheet (size + add-ons) ---------- */
    function openSheet(html) {
        $('qpo-sheet').innerHTML = html;
        $('qpo-modal').hidden = false;
        document.body.style.overflow = 'hidden';
    }
    function closeSheet() {
        if (S.busy) return;
        $('qpo-modal').hidden = true;
        $('qpo-sheet').innerHTML = '';
        document.body.style.overflow = '';
    }
    function openOptions(item) {
        minNotice(item);
        post('qrrs_get_item_options', { restaurant_id: S.data.rid, item_id: item.id }).then(function (j) {
            var groups = (j && j.success && j.data) ? j.data.groups : [];
            if (!groups.length) { addSimple(item); return; }
            var hasReqSize = groups.some(function (g) { return g.type === 'size' && g.required; });
            var h = '<div class="qpo-sheet-head"><h2>' + esc(item.name) + '</h2><button class="qpo-x" data-act="close">×</button></div><div class="qpo-sheet-body qpo-opts">';
            groups.forEach(function (g) {
                h += '<div class="qpo-sec"><h3>' + esc(g.name) + (g.type === 'size' && g.required ? ' · required' : '') + '</h3>';
                if (g.type === 'size') {
                    if (!g.required) h += '<label><input type="radio" name="sz' + g.id + '" value="0" checked data-p="0" data-n=""> None</label>';
                    g.values.forEach(function (v) {
                        h += '<label><input type="radio" class="sz" name="sz' + g.id + '" value="' + v.id + '" data-p="' + v.price + '" data-n="' + esc(v.name) + '"> ' + esc(v.name) + '<span class="pr">' + money(v.price) + '</span></label>';
                    });
                } else {
                    g.values.forEach(function (v) {
                        h += '<label><input type="checkbox" class="ad" data-p="' + v.price + '" data-n="' + esc(v.name) + '"> ' + esc(v.name) + '<span class="pr">+' + money(v.price) + '</span></label>';
                    });
                }
                h += '</div>';
            });
            h += '<div class="qpo-totals"><div class="grand"><span>Total</span><span id="qpo-opt-total"></span></div></div>'
               + '<button type="button" class="qpo-submit" id="qpo-opt-add">Add to cart</button></div>';
            openSheet(h);
            var groupsReq = groups.filter(function (g) { return g.type === 'size' && g.required; });
            function total() {
                var p = hasReqSize ? 0 : Number(item.price);
                document.querySelectorAll('#qpo-sheet input:checked').forEach(function (el) { p += Number(el.dataset.p || 0); });
                var sIds = [];
                document.querySelectorAll('input.sz:checked').forEach(function (el) { if (el.value !== '0') sIds.push(el.value); });
                var eff = linePrice(p, pickOfferJS(item, sIds, p), 1);
                $('qpo-opt-total').textContent = money(eff);
                return p;
            }
            document.querySelectorAll('#qpo-sheet input').forEach(function (el) { el.onchange = total; });
            total();
            $('qpo-opt-add').onclick = function () {
                for (var i = 0; i < groupsReq.length; i++) {
                    if (!document.querySelector('input[name="sz' + groupsReq[i].id + '"]:checked')) { alert('Please choose: ' + groupsReq[i].name); return; }
                }
                var sizeIds = [], sizeNames = [], addons = [];
                document.querySelectorAll('input.sz:checked').forEach(function (el) { if (el.value !== '0') { sizeIds.push(el.value); sizeNames.push(el.dataset.n); } });
                document.querySelectorAll('input.ad:checked').forEach(function (el) { addons.push(el.dataset.n); });
                var price = total();
                var label = sizeNames.join(' + ');
                var key = item.id + '|' + sizeIds.join(',') + '|' + addons.join(',');
                var ex = lineFor(key);
                if (ex) ex.qty++;
                else S.cart.push({ key: key, id: item.id, name: item.name + (label ? ' (' + label + ')' : ''), base: price, offer: pickOfferJS(item, sizeIds, price), buyget: item.buyget || null, price: linePrice(price, pickOfferJS(item, sizeIds, price), 1), qty: minQty(item), min: minQty(item), size_value_ids: sizeIds.join(','), variants_selected: addons.join(', '), label: label });
                closeSheet(); renderGrid(); updateBar();
            };
        });
    }

    /* ---------- checkout popup ---------- */
    function areaById(id) { return S.data.areas.filter(function (a) { return a.id === Number(id); })[0]; }
    function deliveryCharge() {
        if (S.type !== 'delivery') return 0;
        var sel = document.getElementById('qpo-area'); var a = sel && areaById(sel.value);
        return a ? a.charge : 0;
    }
    function minOrder() {
        if (S.type !== 'delivery') return 0;
        var sel = document.getElementById('qpo-area'); var a = sel && areaById(sel.value);
        return a ? a.min : 0;
    }
    function cartRows() {
        if (!S.cart.length) return '<div class="qpo-empty" style="padding:14px 0;">Your cart is empty.</div>';
        return S.cart.map(function (l) {
            return '<div class="qpo-line"><div class="nm"><b>' + esc(l.name) + '</b><small>' + money(l.price) + ' each</small></div>'
                + '<div class="qpo-stepper"><button type="button" data-act="minus" data-key="' + esc(l.key) + '">−</button><span>' + l.qty + '</span><button type="button" data-act="plus" data-key="' + esc(l.key) + '">+</button></div>'
                + '<div class="amt">' + money(l.price * l.qty) + '</div></div>';
        }).join('');
    }
    // Minimum advance: share of the total, rounded to the nearest 10 taka.
    function roundTen(x) { return Math.round(x / 10) * 10; }
    function advanceFor(total) {
        var pct = (S.data.advance && S.data.advance.percent) ? S.data.advance.percent : 50;
        return roundTen(total * pct / 100);
    }
    function refreshCheckoutTotals() {
        var box = document.getElementById('qpo-totals'); if (!box) return;
        var sub = cartTotal(), dc = deliveryCharge(), min = minOrder();
        box.innerHTML = '<div><span>Subtotal</span><span>' + money(sub) + '</span></div>'
            + (S.type === 'delivery' ? '<div><span>Delivery charge</span><span>' + money(dc) + '</span></div>' : '')
            + '<div class="grand"><span>Total</span><span>' + money(sub + dc) + '</span></div>'
            + (S.data.cloud && S.data.advance ? '<div class="adv-min"><span>Minimum advance (' + (S.data.advance.percent || 50) + '%)</span><b>' + money(advanceFor(sub + dc)) + '</b></div>' : '')
            + '<div style="font-size:12px;color:#6b7280;margin-top:4px;">VAT applied where applicable (delivery charge is not taxed).</div>';
        S.minAdvance = (S.data.cloud && S.data.advance) ? advanceFor(sub + dc) : 0;
        var warn = document.getElementById('qpo-minwarn');
        if (warn) warn.textContent = (S.type === 'delivery' && min && sub < min) ? 'Minimum order for this area is ' + money(min) + '.' : '';
        var btn = document.getElementById('qpo-submit');
        if (btn) btn.disabled = !S.data.open || !S.cart.length || (S.type === 'delivery' && min && sub < min) || (S.type === 'delivery' && S.areaBad);
    }
    function bindAreaCheck() {
        var an = document.getElementById('qpo-area-name');
        if (!an) return;
        var msg = document.getElementById('qpo-area-msg');
        var hid = document.getElementById('qpo-area');
        function check() {
            var v = an.value.trim().toLowerCase();
            var hit = (S.data.areas || []).filter(function (a) { return String(a.name).trim().toLowerCase() === v; })[0];
            if (!v) { hid.value = ''; msg.textContent = ''; S.areaBad = false; }
            else if (hit) { hid.value = hit.id; msg.textContent = ''; S.areaBad = false; }
            else { hid.value = ''; msg.textContent = 'Delivery is not available in this area. Please choose another area or Pickup.'; S.areaBad = true; }
            refreshCheckoutTotals();
        }
        an.addEventListener('input', check);
        an.addEventListener('change', check);
    }
    function openCheckout() {
        if (!S.cart.length) return;
        var types = S.data.services;
        var seg = types.length > 1 ? '<div class="qpo-seg">' + types.map(function (s) {
            return '<button type="button" data-act="type" data-type="' + s + '" class="' + (S.type === s ? 'on' : '') + '">' + (s === 'delivery' ? 'Delivery' : (S.data.cloud ? 'Pickup' : 'Take-away')) + '</button>';
        }).join('') + '</div>' : '';
        var areaSel = '<select id="qpo-area" class="qpo-input"><option value="">Choose delivery area</option>' + S.data.areas.map(function (a) {
            return '<option value="' + a.id + '">' + esc(a.name) + ' — delivery ' + money(a.charge) + (a.min ? ', min ' + money(a.min) : '') + '</option>';
        }).join('') + '</select><div class="qpo-err" id="qpo-area-msg"></div>';
        var pickSel = '<select id="qpo-pickup" class="qpo-input"><option value="">Choose pickup point</option>' + (S.data.pickups || []).map(function (p) {
            return '<option value="' + p.id + '">' + esc(p.name) + (p.address ? ' — ' + esc(p.address) : '') + '</option>';
        }).join('') + '</select>';
        var h = '<div class="qpo-sheet-head"><h2>Checkout</h2><button class="qpo-x" data-act="close">×</button></div><div class="qpo-sheet-body" id="qpo-body">'
            + '<div class="qpo-sec"><h3>Your order</h3><div id="qpo-lines">' + cartRows() + '</div></div>'
            + '<div class="qpo-sec"><h3>' + (S.data.cloud ? (S.type === 'delivery' ? 'Delivery area' : 'Pickup location') : 'How would you like it') + '</h3>'
                + (S.data.cloud ? '' : seg) + (S.type === 'take_out' && S.data.cloud ? pickSel : '') + '</div>'
            + '<div class="qpo-sec"><h3>Your details</h3>'
            + '<input id="qpo-cname" class="qpo-input" placeholder="Full name *" maxlength="100">'
            + '<input id="qpo-phone" class="qpo-input" placeholder="Mobile number * (e.g. 01XXXXXXXXX)" inputmode="tel" maxlength="20">'
            + (S.data.otp === 'test' ? '<div style="margin-bottom:10px;"><div style="display:flex; gap:8px;"><button type="button" class="qpo-add" id="qpo-otp-send" style="white-space:nowrap;">Send code</button><input id="qpo-otp-code" class="qpo-input" style="margin:0;" placeholder="6-digit code" inputmode="numeric" maxlength="6"><button type="button" class="qpo-add" id="qpo-otp-verify">Verify</button></div><div id="qpo-otp-msg" style="font-size:13px; margin-top:6px; color:#64748b;"></div></div>' : '')
            + (S.type === 'delivery' ? areaSel + '<textarea id="qpo-addr" class="qpo-input" rows="2" placeholder="Address line *"></textarea>' : '')
            + '<textarea id="qpo-note" class="qpo-input" rows="2" placeholder="Note (optional)"></textarea></div>'
            + '<div class="qpo-totals" id="qpo-totals"></div>'
            + '<div class="qpo-cod">💵 Pay cash on delivery / at pickup</div>'
            + '<div class="qpo-err" id="qpo-minwarn"></div>'
            + '<div class="qpo-err" id="qpo-err"></div>'
            + '<button type="button" class="qpo-submit" id="qpo-submit">Place order</button>'
            + (S.data.open ? '' : '<div class="qpo-err">We are closed right now. Please come back during opening hours.</div>')
            + '<button type="button" class="qpo-ghost" data-act="close">Continue browsing</button></div>';
        S.areaBad = false;
        openSheet(h);
        bindAreaCheck();
        var phoneEl = document.getElementById('qpo-phone');
        var nameEl = document.getElementById('qpo-cname');
        if (phoneEl && nameEl) {
            phoneEl.addEventListener('blur', function () {
                var p = phoneEl.value.replace(/[\s-]/g, '');
                if (!/^01[3-9]\d{8}$/.test(p) || nameEl.value.trim()) return;
                post('qrrs_public_customer_name', { phone: p }).then(function (j) {
                    if (j && j.success && j.data && j.data.name && !nameEl.value.trim()) nameEl.value = j.data.name;
                });
            });
        }
        var sendBtn = document.getElementById('qpo-otp-send');
        var verBtn = document.getElementById('qpo-otp-verify');
        var otpMsg = document.getElementById('qpo-otp-msg');
        if (phoneEl) phoneEl.addEventListener('input', function () { S.verifiedPhone = ''; if (otpMsg) otpMsg.textContent = ''; });
        if (sendBtn && phoneEl) sendBtn.onclick = function () {
            var p = phoneEl.value.replace(/[\s-]/g, '');
            if (!/^01[3-9]\d{8}$/.test(p)) { otpMsg.textContent = 'Enter a valid mobile number first.'; return; }
            otpMsg.textContent = 'Sending code...';
            post('qrrs_otp_send', { phone: p }).then(function (j) {
                if (j && j.success) otpMsg.innerHTML = 'Test code: <strong style="color:#f97316; font-size:16px;">' + esc(j.data.code || '') + '</strong> (valid for 5 minutes)';
                else otpMsg.textContent = (j && j.data) ? String(j.data) : 'Could not send code.';
            });
        };
        if (verBtn && phoneEl) verBtn.onclick = function () {
            var p = phoneEl.value.replace(/[\s-]/g, '');
            var c = (document.getElementById('qpo-otp-code') || { value: '' }).value.trim();
            if (!c) { otpMsg.textContent = 'Enter the code first.'; return; }
            post('qrrs_otp_verify', { phone: p, code: c }).then(function (j) {
                if (j && j.success) { S.verifiedPhone = p; otpMsg.innerHTML = '<span style="color:#16a34a; font-weight:700;">✓ Mobile number verified</span>'; }
                else otpMsg.textContent = (j && j.data) ? String(j.data) : 'Verification failed.';
            });
        };
        var areaEl = document.getElementById('qpo-area');
        if (areaEl) areaEl.onchange = refreshCheckoutTotals;
        refreshCheckoutTotals();
    }
    function ensureSuccessStyle() {
        if (document.getElementById('qpo-success-style')) return;
        var st = document.createElement('style');
        st.id = 'qpo-success-style';
        st.textContent = ''
            + '.qpo-ok{text-align:center;padding:4px 2px 0}'
            + '.qpo-ok .badge{width:64px;height:64px;margin:0 auto;border-radius:50%;background:linear-gradient(135deg,#22c55e,#16a34a);color:#fff;display:flex;align-items:center;justify-content:center;font-size:30px;box-shadow:0 10px 26px rgba(34,197,94,.35);animation:qpoPop .5s ease}'
            + '@keyframes qpoPop{0%{transform:scale(.4);opacity:0}100%{transform:scale(1);opacity:1}}'
            + '.qpo-ok h3{margin:14px 0 4px;font-size:20px;font-weight:800;color:#fff}'
            + '.qpo-ok .sub{margin:0;font-size:13px;color:#9ca3af}'
            + '.qpo-tok{margin:18px auto 4px;padding:14px 16px;border-radius:16px;background:linear-gradient(135deg,rgba(249,115,22,.16),rgba(251,146,60,.06));border:1px solid rgba(249,115,22,.35);max-width:280px}'
            + '.qpo-tok .lab{font-size:11px;letter-spacing:.14em;text-transform:uppercase;color:#fdba74;font-weight:700}'
            + '.qpo-tok .num{font-size:32px;font-weight:900;letter-spacing:.22em;color:#fb923c;margin-top:4px;font-family:monospace}'
            + '.qpo-ready{margin-top:10px;font-size:14px;color:#e5e7eb}'
            + '.qpo-ready b{color:#fff}'
            + '.qpo-card{margin-top:16px;padding:14px 16px;border-radius:16px;background:#141414;border:1px solid #262626;text-align:left}'
            + '.qpo-card h5{margin:0 0 10px;font-size:11px;letter-spacing:.12em;text-transform:uppercase;color:#9ca3af;font-weight:700}'
            + '.qpo-line{display:flex;justify-content:space-between;gap:12px;font-size:14px;padding:6px 0;color:#e5e7eb}'
            + '.qpo-line .q{color:#9ca3af;margin-left:6px}'
            + '.qpo-line b{color:#fff;font-weight:700;white-space:nowrap}'
            + '.qpo-total{display:flex;justify-content:space-between;align-items:center;margin-top:10px;padding-top:10px;border-top:1px dashed #333}'
            + '.qpo-total span{font-size:13px;color:#9ca3af}'
            + '.qpo-total b{font-size:18px;color:#fb923c;font-weight:900}'
            + '.qpo-meta{display:flex;justify-content:space-between;gap:12px;font-size:13px;padding:5px 0;color:#d1d5db}'
            + '.qpo-meta b{color:#fff;text-align:right}'
            + '.qpo-pill{display:inline-block;padding:3px 10px;border-radius:999px;background:rgba(249,115,22,.16);color:#fdba74;font-size:12px;font-weight:700}'
            + '.qpo-wa{margin-top:12px;padding:10px 12px;border-radius:12px;font-size:13px;font-weight:600;text-align:center}'
            + '.qpo-wa.ok{background:rgba(34,197,94,.12);color:#86efac}'
            + '.qpo-wa.no{background:rgba(251,191,36,.12);color:#fcd34d}'
            + '.qpo-actions{margin-top:16px;display:grid;gap:10px}'
            + '.qpo-actions a{display:block;text-align:center;text-decoration:none;padding:13px;border-radius:14px;background:linear-gradient(135deg,#f97316,#fb923c);color:#fff;font-weight:800;font-size:15px;box-shadow:0 10px 24px rgba(249,115,22,.3)}'
            + '.qpo-actions button{border:1px solid #333;background:transparent;color:#d1d5db;padding:12px;border-radius:14px;font-weight:700;font-size:14px;cursor:pointer}';
        document.head.appendChild(st);
    }
    var TYPE_LABEL = { take_out: 'Pickup', delivery: 'Delivery', dine_in: 'Dine-in', self: 'Self-service', room: 'Room service' };
    function showSuccess(info) {
        S.cart = []; updateBar(); renderGrid();
        ensureSuccessStyle();
        var code = info && info.track_code ? info.track_code : '';
        var link = info && info.track_url ? info.track_url : '';
        var readyAt = info && info.ready_at ? info.ready_at : '';
        var sum = (info && info.summary) || { items: [], total: 0, type: '', where: '' };
        var adv = (info && info.advance) || null;
        var lines = (sum.items || []).map(function (it) {
            return '<div class="qpo-line"><span>' + esc(it.name || 'Item') + '<span class="q">× ' + it.qty + '</span></span></div>';
        }).join('');
        var where = sum.where ? esc(sum.where) : '';
        var wa = info && info.wa_sent
            ? '<div class="qpo-wa ok">Your token and tracking link were sent on WhatsApp.</div>'
            : '<div class="qpo-wa no">WhatsApp message could not be sent. Please save your token.</div>';
        openSheet('<div class="qpo-sheet-body qpo-ok">'
            + '<div class="badge">✓</div>'
            + '<h3>Order placed successfully</h3>'
            + '<p class="sub">Thank you for ordering with us.</p>'
            + (code ? '<div class="qpo-tok"><div class="lab">Your token</div><div class="num">' + esc(code) + '</div></div>' : '')
            + (readyAt ? '<div class="qpo-ready">Ready around <b>' + esc(readyAt) + '</b></div>' : '')
            + '<div class="qpo-card"><h5>Order details</h5>' + lines
            + '<div class="qpo-total"><span>Total</span><b>৳' + Number(sum.total || 0).toFixed(2) + '</b></div></div>'
            + (adv && adv.required ? '<div class="qpo-card"><h5>Advance payment</h5>'
                + '<div class="qpo-meta"><span>Minimum advance</span><b>' + money(adv.required) + '</b></div>'
                + '<div class="qpo-meta"><span>Paid now</span><b>' + money(adv.paid) + '</b></div>'
                + '<div class="qpo-meta"><span>Due at ' + ((sum.type === 'delivery') ? 'delivery' : 'pickup') + '</span><b>' + money(adv.due) + '</b></div>'
                + (adv.paid < adv.required ? '<div class="qpo-wa no">You paid less than the minimum advance. The remaining amount will be adjusted in your final payment.</div>' : '')
                + '</div>' : '')
            + '<div class="qpo-card"><h5>Delivery details</h5>'
            + '<div class="qpo-meta"><span>Type</span><b><span class="qpo-pill">' + esc(TYPE_LABEL[sum.type] || sum.type || '') + '</span></b></div>'
            + (where ? '<div class="qpo-meta"><span>' + (sum.type === 'delivery' ? 'Address' : 'Pickup point') + '</span><b>' + where + '</b></div>' : '')
            + '</div>'
            + wa
            + '<div class="qpo-actions">'
            + (link ? '<a href="' + esc(link) + '">Track my order</a>' : '')
            + '<button type="button" data-act="close">Done</button></div></div>');
    }
    function ensureNoteStyle() {
        if (document.getElementById('qpo-note-style')) return;
        var st = document.createElement('style');
        st.id = 'qpo-note-style';
        st.textContent = '.qpo-note-bg{position:fixed;inset:0;background:rgba(0,0,0,.6);display:flex;align-items:center;justify-content:center;z-index:99999;padding:16px}'
            + '.qpo-note{background:#161616;color:#f5f5f5;border:1px solid #2a2a2a;border-radius:16px;max-width:380px;width:100%;padding:22px 20px 18px;box-shadow:0 20px 50px rgba(0,0,0,.5);font-family:inherit}'
            + '.qpo-note .ic{width:44px;height:44px;border-radius:50%;background:rgba(249,115,22,.15);color:#f97316;display:flex;align-items:center;justify-content:center;font-size:22px;margin:0 auto 12px}'
            + '.qpo-note h4{margin:0 0 6px;font-size:16px;font-weight:700;text-align:center}'
            + '.qpo-note p{margin:0 0 12px;font-size:14px;line-height:1.55;color:#cbd5e1;text-align:center}'
            + '.qpo-note .qpo-note-ok{display:block;width:100%;border:0;border-radius:10px;background:#f97316;color:#fff;font-weight:700;font-size:15px;padding:11px;cursor:pointer;margin-top:12px}'
            + '.qpo-note .qpo-txn{width:100%;box-sizing:border-box;border-radius:10px;border:1px solid #2a2a2a;background:#0f0f0f;color:#f5f5f5;padding:11px;font-size:14px}'
            + '.qpo-note .qpo-txn-err{color:#f87171;font-size:12.5px;min-height:16px;margin-top:6px;text-align:center}';
        document.head.appendChild(st);
    }

    // Cloud kitchen: before the order is placed, the customer pays the advance and enters the transaction ID.
    function openAdvance() {
        ensureNoteStyle();
        if (!document.getElementById('qpo-adv-style')) {
            var ast = document.createElement('style');
            ast.id = 'qpo-adv-style';
            ast.textContent = '.qpo-fields{display:grid;gap:10px;margin-top:12px}'
                + '.qpo-fields label{display:block;font-size:12px;color:#9ca3af;font-weight:600;margin-bottom:4px}'
                + '.qpo-pay-num{font-size:20px;font-weight:800;letter-spacing:.06em;color:#fb923c;margin:6px 0 2px;text-align:center}'
                + '.qpo-pay-note{font-size:12.5px;color:#fcd34d;margin:4px 0 0;text-align:center}'
                + '.qpo-pay-amt{font-size:20px;font-weight:900;color:#fb923c;margin:10px 0 2px;text-align:center}'
                + '.adv-min{display:flex;justify-content:space-between;margin-top:8px;padding:10px 12px;border-radius:12px;background:rgba(249,115,22,.12);color:#fdba74;font-weight:800}'
                + '.adv-min b{color:#fb923c}';
            document.head.appendChild(ast);
        }
        var adv = S.data.advance || {};
        var pct = adv.percent || 50;
        var num = (adv.number || '').trim();
        var bg = document.createElement('div');
        bg.className = 'qpo-note-bg';
        bg.innerHTML = '<div class="qpo-note" role="dialog" aria-modal="true">'
            + '<div class="ic">৳</div>'
            + '<h4>Advance payment</h4>'
            + '<div class="qpo-pay-amt">Minimum advance: ' + money(S.minAdvance) + '</div>'
            + '<p>Pay the rest at ' + (S.type === 'delivery' ? 'delivery' : 'pickup') + '.</p>'
            + (num
                ? '<p style="margin:10px 0 0; font-size:12px; color:#9ca3af;">Send money to</p><div class="qpo-pay-num">' + esc(num) + '</div>'
                : '<p class="qpo-pay-note">Payment number is not set yet. Please contact the restaurant.</p>')
            + '<div class="qpo-fields">'
            + '<div><label for="qpo-txn">Transaction ID</label><input id="qpo-txn" class="qpo-txn" placeholder="e.g. 9K3F2L8Q1A" autocomplete="off"></div>'
            + '<div><label for="qpo-paid">Amount you paid (৳)</label><input id="qpo-paid" class="qpo-txn" inputmode="decimal" value="' + (S.minAdvance || 0) + '"></div>'
            + '<div><label for="qpo-sender">Sender number (the number you paid from)</label><input id="qpo-sender" class="qpo-txn" placeholder="01XXXXXXXXX" inputmode="numeric" autocomplete="off"></div>'
            + '</div>'
            + '<div class="qpo-partial" id="qpo-partial"></div>'
            + '<div class="qpo-txn-err" id="qpo-txn-msg"></div>'
            + '<button type="button" class="qpo-note-ok" id="qpo-txn-ok">Confirm and place order</button>'
            + '</div>';
        document.body.appendChild(bg);
        var close = function () { if (bg.parentNode) bg.parentNode.removeChild(bg); };
        var paidEl = document.getElementById('qpo-paid');
        var partialEl = document.getElementById('qpo-partial');
        var refreshPartial = function () {
            var v = parseFloat(paidEl.value);
            var min = S.minAdvance || 0;
            partialEl.textContent = (!isNaN(v) && v > 0 && v < min)
                ? 'You are paying less than the minimum advance. The remaining amount will be adjusted in your final payment.'
                : '';
        };
        paidEl.addEventListener('input', refreshPartial);
        // Enter in any of the three boxes confirms, the same as the button.
        ['qpo-txn', 'qpo-sender', 'qpo-paid'].forEach(function (id) {
            var el = document.getElementById(id);
            if (el) el.addEventListener('keydown', function (e) {
                if (e.key === 'Enter') { e.preventDefault(); document.getElementById('qpo-txn-ok').click(); }
            });
        });
        refreshPartial();
        bg.addEventListener('click', function (e) { if (e.target === bg) close(); });
        document.getElementById('qpo-txn-ok').addEventListener('click', function () {
            var v = document.getElementById('qpo-txn').value.trim();
            var sv = document.getElementById('qpo-sender').value.trim();
            var msg = document.getElementById('qpo-txn-msg');
            if (!v) { msg.textContent = 'Please enter the transaction ID.'; return; }
            var paid = parseFloat(document.getElementById('qpo-paid').value);
            if (isNaN(paid) || paid <= 0) { msg.textContent = 'Please enter the amount you paid.'; return; }
            S.advancePaidAmount = paid;
            if (sv.replace(/\D/g, '').length < 11) { msg.textContent = 'Please enter the sender number you paid from.'; return; }
            S.advanceTxn = v;
            S.advanceSender = sv;
            S.advancePaid = true;
            close();
            submitOrder();
        });
    }

    function submitOrder() {
        var err = document.getElementById('qpo-err'); err.textContent = '';
        var name = $('qpo-cname').value.trim();
        var phone = $('qpo-phone').value.replace(/[\s-]/g, '');
        var note = $('qpo-note').value;
        if (name.length < 2) { err.textContent = 'Please enter your name.'; return; }
        if (!/^(?:\+?880|0)?1[3-9]\d{8}$/.test(phone)) { err.textContent = 'Please enter a valid mobile number.'; return; }
        if (S.data.otp === 'test' && S.verifiedPhone !== phone) { err.textContent = 'Please verify your mobile number with the code first.'; return; }
        if (S.data.cloud && S.data.advance && !S.advancePaid) { openAdvance(); return; }
        S.advancePaid = false;
        var data = { advance_txn: S.advanceTxn || '', advance_sender: S.advanceSender || '', advance_paid: S.advancePaidAmount || '', order_type: S.type, rt: ROOM, self: SELF ? '1' : '', customer_name: name, customer_phone: phone, delivery_note: note,
            items: JSON.stringify(S.cart.filter(function (l) { return !l.auto_free; }).map(function (l) { return { id: l.id, qty: l.qty, size_value_ids: l.size_value_ids, variants_selected: l.variants_selected }; })) };
        if (S.type === 'delivery') {
            var area = document.getElementById('qpo-area').value;
            var addr = document.getElementById('qpo-addr').value.trim();
            if (!area) { err.textContent = 'Please choose your delivery area.'; return; }
            if (addr.length < 5) { err.textContent = 'Please enter your full delivery address.'; return; }
            data.area_id = area; data.delivery_address = addr;
        }
        if (S.type === 'take_out' && S.data.cloud) {
            var pkEl = document.getElementById('qpo-pickup');
            var pk = pkEl ? pkEl.value : '';
            if (!pk) { err.textContent = 'Please choose a pickup point.'; return; }
            data.pickup_id = pk;
        }
        var btn = $('qpo-submit'); btn.disabled = true; btn.textContent = 'Placing order...'; S.busy = true;
        post('qrrs_public_order', data).then(function (j) {
            S.busy = false;
            if (j && j.success) { showSuccess(j.data && typeof j.data === 'object' ? j.data : null); return; }
            btn.disabled = false; btn.textContent = 'Place order';
            err.textContent = (j && j.data) ? String(j.data) : 'Could not place order. Please try again.';
        });
    }

    /* ---------- events ---------- */
    document.addEventListener('click', function (e) {
        var t = e.target.closest('[data-act]'); if (!t) return;
        var act = t.dataset.act;
        if (act === 'add') addSimple(itemById(t.dataset.id));
        else if (act === 'options') openOptions(itemById(t.dataset.id));
        else if (act === 'plus') changeLine(t.dataset.key, 1);
        else if (act === 'minus') changeLine(t.dataset.key, -1);
        else if (act === 'close') closeSheet();
        else if (act === 'type') { S.type = t.dataset.type; openCheckout(); }
    });
    document.addEventListener('click', function (e) {
        if (e.target.id === 'qpo-view-cart') openCheckout();
        if (e.target.id === 'qpo-submit' && document.getElementById('qpo-body')) submitOrder();
        if (e.target.id === 'qpo-modal') closeSheet();
    });
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape') closeSheet(); });

    /* ---------- start ---------- */
    if (!$('qpo')) return;
    post('qrrs_public_menu', { rt: ROOM, self: SELF ? '1' : '' }).then(function (j) {
        if (!j || !j.success) { $('qpo-name').textContent = 'Online order'; $('qpo-status').innerHTML = '<span class="qpo-status closed">' + esc(j && j.data ? j.data : 'Could not load the menu.') + '</span>'; return; }
        S.data = j.data;
        // Database ids arrive as strings; items use numbers. Normalise so the category filter matches.
        S.data.categories = (S.data.categories || []).map(function (c) {
            return { id: Number(c.id), category_name: c.category_name };
        });
        S.data.items = (S.data.items || []).map(function (i) {
            i.id = Number(i.id); i.cat = Number(i.cat); i.price = Number(i.price); i.tax_free = Number(i.tax_free);
            return i;
        });
        S.data.rid = Number(S.data.rid);
        renderHead(); renderServices(); renderChips(); renderGrid(); updateBar();
    });
})();