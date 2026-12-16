/* QRRS live refresh: updates the list in place; never reloads the page */
(function () {
    'use strict';
    var cfg = window.qrrsLiveCfg;
    if (!cfg || typeof jQuery === 'undefined') return;

    var tab = new URLSearchParams(window.location.search).get('tab') || '';
    var live = ['', 'orders', 'billing', 'kitchen', 'waiter'];
    var waiterPath = /\/waiter-dashboard\/?$/.test(window.location.pathname);
    var kitchenPath = /\/kitchen-dashboard\/?$/.test(window.location.pathname);
    var last = null;
    var banner = null;
    var knownNew = null;
    var knownReady = null;
    var readySound = cfg.sound ? new Audio(cfg.sound) : null;
    var panelRefreshPending = false;
    var checking = false;

    function isWaiterTerminal() {
        return waiterPath && (!tab || tab === 'terminal');
    }

    function isKitchenOrders() {
        return kitchenPath && (!tab || tab === 'orders');
    }

    function isLiveRoute() {
        if (waiterPath) return isWaiterTerminal();
        if (kitchenPath) return isKitchenOrders();
        return live.indexOf(tab) !== -1;
    }

    function canRefreshWaiterPanel() {
        return isWaiterTerminal()
            && !jQuery('#order-popup').is(':visible')
            && !jQuery('#variant-modal').is(':visible')
            && !jQuery('.v-modal-overlay:visible').length;
    }

    // Kitchen and Orders have their own loaders: call them, no page reload
    function refreshInPlace() {
        if (isWaiterTerminal() && typeof window.qrrsRefreshPartialPanel === 'function') {
            if (canRefreshWaiterPanel()) {
                panelRefreshPending = false;
                window.qrrsRefreshPartialPanel({ preserveScroll: true, silent: true });
            } else {
                panelRefreshPending = true;
            }
            return true;
        }
        if (isKitchenOrders() && typeof window.loadKitchenOrders === 'function') {
            window.loadKitchenOrders();
            return true;
        }
        var done = false;
        if (typeof window.loadKitchenOrders === 'function') { window.loadKitchenOrders(); done = true; }
        if (typeof window.loadAllOrders === 'function') { window.loadAllOrders(); done = true; }
        return done;
    }

    // Waiter has no loader: show a small notice, the waiter refreshes when ready
    function showNotice() {
        if (banner) return;
        banner = document.createElement('div');
        banner.textContent = 'Updates available · tap to refresh';
        banner.style.cssText = 'position:fixed; top:14px; right:14px; z-index:99999; background:#0f172a; color:#fff; padding:10px 16px; border-radius:10px; font-size:13px; font-weight:600; cursor:pointer; box-shadow:0 8px 24px rgba(0,0,0,.25);';
        banner.onclick = function () {
            if (typeof window.qrrsRefreshPartialPanel === 'function') window.qrrsRefreshPartialPanel({ preserveScroll: true, silent: true });
            else window.location.reload();
        };
        document.body.appendChild(banner);
    }

    function check() {
        tab = new URLSearchParams(window.location.search).get('tab') || '';
        if (document.hidden || checking || !isLiveRoute()) return;
        checking = true;
        jQuery.post(cfg.ajax, { action: 'qrrs_live_signature', security: cfg.nonce }, function (res) {
            if (!res || !res.success) return;
            var sig = res.data.sig;
            var newIds = res.data.new_ids || [];
            var readyIds = res.data.ready_ids || [];
            if (last === null) {
                last = sig;
                knownNew = newIds;
                knownReady = readyIds;
                return;
            }

            var freshOrder = isWaiterTerminal() && knownNew !== null && newIds.some(function (id) { return knownNew.indexOf(id) === -1; });
            var freshReady = isWaiterTerminal() && knownReady !== null && readyIds.some(function (id) { return knownReady.indexOf(id) === -1; });
            knownNew = newIds;
            knownReady = readyIds;

            if (freshOrder) {
                if (typeof window.qrrsWaiterPlayQRSound === 'function') window.qrrsWaiterPlayQRSound();
                else if (readySound) { readySound.currentTime = 0; readySound.play().catch(function () {}); }
                if (typeof window.qrrsWaiterShowToast === 'function') window.qrrsWaiterShowToast('🛎️ New order received!', 'success');
            } else if (freshReady) {
                if (typeof window.qrrsWaiterPlayNotificationSound === 'function') window.qrrsWaiterPlayNotificationSound();
                else if (readySound) { readySound.currentTime = 0; readySound.play().catch(function () {}); }
                if (typeof window.qrrsWaiterShowToast === 'function') window.qrrsWaiterShowToast('✅ Order is ready to serve!', 'success');
            }

            if (sig !== last) {
                last = sig;
                if (!refreshInPlace()) { showNotice(); }
            }
        }).always(function () { checking = false; });
    }

    setInterval(function () {
        check();
        if (panelRefreshPending && canRefreshWaiterPanel()) refreshInPlace();
    }, cfg.every || 5000);
    document.addEventListener('qrrs:panel-navigation', function (event) {
        tab = new URL(event.detail && event.detail.url || window.location.href, window.location.href).searchParams.get('tab') || '';
        if (isKitchenOrders() && typeof window.loadKitchenOrders === 'function') window.loadKitchenOrders();
        if (live.indexOf(tab) !== -1 && typeof window.loadAllOrders === 'function') window.loadAllOrders();
    });
    check();
})();
