<?php
if (!defined('ABSPATH')) exit;

if ( ! is_user_logged_in() ) {
    wp_redirect( home_url( '/restaurant-login/' ) ); 
    exit;
}

// 2
if ( ! current_user_can( 'qr_kitchen' ) && ! current_user_can( 'administrator' ) && ! current_user_can( 'manager' ) && ! ( function_exists( 'qrrs_is_full_admin' ) && qrrs_is_full_admin() ) ) {
    wp_die( 'Access Denied: You do not have permission to view the Waiter Terminal.', 'Permission Error' );
}

$current_tab  = isset($_GET['tab']) ? sanitize_text_field($_GET['tab']) : 'orders';
$current_user = wp_get_current_user();
$sound_url    = QRRS_URL . 'assets/sounds/notification 01.mp3';
?>


<div class="kitchen-wrapper" data-qrrs-partial-root data-qrrs-panel-selector="#qrrs-kitchen-panel">

    <div id="kt-att-overlay" class="wt-att-overlay" style="display:none;" role="dialog" aria-modal="true" aria-label="Attendance">
        <div class="wt-att-box">
            <div class="wt-att-head">
                <span>Attendance</span>
                <button type="button" id="kt-att-close" class="close-x" aria-label="Close">×</button>
            </div>
            <div class="wt-att-body">
                <?php if ( function_exists( 'qrrs_att_manager_qr_render' ) ) { qrrs_att_manager_qr_render( qrrs_inventory_get_active_restaurant_id() ); } ?>
                <?php if ( function_exists( 'qrrs_att_scanner_render' ) ) { qrrs_att_scanner_render( qrrs_inventory_get_active_restaurant_id() ); } ?>
                <?php if ( function_exists( 'qrrs_att_self_render' ) ) { qrrs_att_self_render( qrrs_inventory_get_active_restaurant_id() ); } ?>
            </div>
        </div>
    </div>
    <div class="kitchen-header">
        <div style="display:flex; align-items:center; gap:20px;">
            <div>
                <h2 style="margin:0; color:#fff; font-size:20px; font-weight:700;">👨‍🍳 Kitchen Display</h2>
                <div style="font-size:13px; color:#cbd5e1; margin-top:2px;"><?php echo esc_html( function_exists( 'qrrs_header_restaurant_name' ) ? qrrs_header_restaurant_name() : '' ); ?></div>
                <div id="kitchen-clock" style="color:#636e72; font-weight:600; font-size:13px;"></div>
            </div>
            <button id="soundToggle" class="sound-toggle-btn">
                <span class="icon">🔔</span> <span class="text">Sound On</span>
            </button>
        </div>

        <div class="kitchen-user-nav" style="position:relative;">
            <div style="display:flex; align-items:center; gap:12px; cursor:pointer; padding:8px 15px; border-radius:10px; background:rgba(255,255,255,0.05); border:1px solid #3d3d3d;" onclick="jQuery('#user-dropdown').toggle();">
                <div style="width:35px; height:35px; background:#00d2d3; color:#fff; border-radius:50%; display:flex; align-items:center; justify-content:center; font-weight:bold;">
                    <?php echo strtoupper(substr($current_user->display_name, 0, 1)); ?>
                </div>
                <div style="text-align:left; line-height:1.2;">
                    <span style="display:block; font-size:13px; font-weight:700; color:#fff;"><?php echo esc_html($current_user->display_name); ?></span>
                    <small style="color:#888; font-size:11px;">Kitchen Staff</small>
                </div>
            </div>
            <div id="user-dropdown" style="display:none; position:absolute; right:0; top:55px; background:#2d2d2d; min-width:200px; box-shadow:0 10px 30px rgba(0,0,0,0.5); border-radius:10px; z-index:1000; overflow:hidden; border:1px solid #3d3d3d;">
                <a href="?tab=requisition"><span>INV</span> Requisition</a>
                <a href="?tab=wastage"><span>WST</span> Wastage</a>
                <a href="?tab=profile"><span>👤</span> Profile Settings</a>
                <a href="#" id="kt-open-att"><span>🕒</span> Attendance</a>
                <a href="?tab=orders"><span>🍳</span> Orders View</a>
                <a href="<?php echo wp_logout_url(home_url('/restaurant-login/')); ?>" style="color:#ff7675;"><span>👋</span> Logout</a>
            </div>
        </div>
    </div>

    <div id="qrrs-kitchen-panel">
    <?php if ($current_tab === 'profile'): ?>
        <div style="max-width:800px; margin:0 auto; background:#fff; padding:30px; border-radius:12px; color:#333;">
            <?php
            $profile_path = QRRS_PATH . 'includes/user/profile.php';
            if (file_exists($profile_path)) include $profile_path;
            ?>
        </div>
    <?php elseif ($current_tab === 'wastage'): ?>
        <?php if ( function_exists( 'qrrs_wastage_panel' ) ) { qrrs_wastage_panel( 'kitchen' ); } ?>
    <?php elseif ($current_tab === 'requisition'): ?>
        <?php
        if ( function_exists( 'qrrs_inventory_render_requisition_panel' ) ) {
            qrrs_inventory_render_requisition_panel( 'kitchen' );
        }
        ?>
    <?php else: ?>
        <div class="kitchen-stats">
            <div class="k-stat-box" style="border-bottom: 2px solid #00d2d3;"><strong><span id="k-total">0</span></strong><small>Total Orders</small></div>
            <div class="k-stat-box" style="border-bottom: 2px solid #3498db;"><strong><span id="k-confirmed">0</span></strong><small>Confirmed</small></div>
            <div class="k-stat-box" style="border-bottom: 2px solid #f1c40f;"><strong><span id="k-table">0</span></strong><small>Table Orders</small></div>
            <div class="k-stat-box" style="border-bottom: 2px solid #e67e22;"><strong><span id="k-takeaway">0</span></strong><small>Take Away</small></div>
            <div class="k-stat-box" style="border-bottom: 2px solid #2ecc71;"><strong><span id="k-completed">0</span></strong><small>Completed</small></div>
            <div class="k-stat-box" style="border-bottom: 2px solid #e74c3c;"><strong><span id="k-cancelled">0</span></strong><small>Cancelled</small></div>
            <div class="k-stat-box" style="border-bottom: 2px solid #8b5cf6;"><strong><span id="k-capacity">1</span></strong><small>Kitchen Counters</small></div>
        </div>
        <div id="kitchen-display-grid" class="kitchen-grid"></div>
    <?php endif; ?>
    </div>
</div>

<audio id="orderNotificationSound" preload="auto">
    <source src="<?php echo esc_url($sound_url); ?>" type="audio/mpeg">
</audio>

<script>
let lastOrderCount = 0;
let isMuted = false;
const orderSound  = document.getElementById('orderNotificationSound');
const soundBtn    = document.getElementById('soundToggle');

// Sound toggle
soundBtn.addEventListener('click', function() {
    isMuted = !isMuted;
    if (isMuted) {
        this.classList.add('muted');
        this.querySelector('.icon').innerText = '🔇';
        this.querySelector('.text').innerText = 'Sound Off';
    } else {
        this.classList.remove('muted');
        this.querySelector('.icon').innerText = '🔔';
        this.querySelector('.text').innerText = 'Sound On';
        orderSound.play().then(() => orderSound.pause()).catch(()=>{});
    }
});

// Clock
function updateKitchenClock() {
    const el = document.getElementById('kitchen-clock');
    if (el) el.innerText = new Date().toLocaleTimeString('en-US', {hour12:true}) + ' | ' + new Date().toLocaleDateString('en-GB', {day:'numeric', month:'short'});
}
setInterval(updateKitchenClock, 1000);
updateKitchenClock();

// ✅ Items HTML builder
function buildItemsHtml(items) {
    let originalHtml    = '';
    let additionalHtml  = '';
    let hasAdditional   = false;

    items.forEach(function(item) {
        const isAdditional = (item.item_type === 'additional');
        const statusClass  = 'status-' + item.item_status;  // status-pending / status-processing / status-ready
        const typeClass    = isAdditional ? 'type-additional' : 'type-original';

        // Badge
        let badge = '';
        if (item.item_status === 'ready') {
            badge = '<span class="k-item-badge badge-done">✓ Done</span>';
        } else if (item.item_status === 'processing') {
            badge = '<span class="k-item-badge badge-cooking">Cooking</span>';
        } else if (isAdditional) {
            badge = '<span class="k-item-badge badge-new">New ➕</span>';
        }

        const variantHtml = item.variant
            ? `<div class="k-variant">↳ ${item.variant}</div>` : '';

        const rowHtml = `
            <div class="k-item-row ${typeClass} ${statusClass}">
                <span class="k-item-qty">${item.qty}x</span>
                <div style="flex:1;">
                    <div style="display:flex; justify-content:space-between; align-items:center; gap:6px;">
                        <span>${item.name}</span>
                        ${badge}
                    </div>
                    ${variantHtml}
                </div>
            </div>`;

        if (isAdditional) {
            hasAdditional = true;
            additionalHtml += rowHtml;
        } else {
            originalHtml += rowHtml;
        }
    });

    let finalHtml = originalHtml;

    if (hasAdditional) {
        finalHtml += `
            <div class="k-additional-divider">➕ Additional Items</div>
            ${additionalHtml}`;
    }

    return finalHtml || '<div style="color:#aaa; font-size:13px;">No items</div>';
}

// ✅ Main fetch function
function loadKitchenOrders() {
    if (new URLSearchParams(window.location.search).get('tab') !== 'orders') return;

    jQuery.post(qrrs_vars.ajax_url, {
        action:   'fetch_kitchen_orders',
        security: qrrs_vars.qr_nonce
    }, function(res) {
        if (!res.success) return;

        // Stats
        const s = res.data.stats;
        jQuery('#k-total').text(s.total || 0);
        jQuery('#k-confirmed').text(s.confirmed || 0);
        jQuery('#k-table').text(s.table_order || 0);
        jQuery('#k-takeaway').text(s.take_away || 0);
        jQuery('#k-completed').text(s.complete || 0);
        jQuery('#k-cancelled').text(s.cancel || 0);
        jQuery('#k-capacity').text(res.data.kitchen_capacity || 1);

        const orders = res.data.orders || [];

        // Sound: only when an order id is new (first load stays silent)
        const currentIds = orders.map(o => o.id);
        if (window.kitchenKnownIds !== undefined) {
            const hasNew = currentIds.some(id => window.kitchenKnownIds.indexOf(id) === -1);
            if (hasNew && !isMuted) {
                orderSound.currentTime = 0;
                orderSound.play().catch(() => {});
            }
        }
        window.kitchenKnownIds = currentIds;
        lastOrderCount = orders.length;

        if (!orders.length) {
            jQuery('#kitchen-display-grid').html('<div style="grid-column:1/-1; text-align:center; padding:100px; color:#636e72;"><h3>No active orders.</h3></div>');
            return;
        }

        let html = '';
        orders.forEach(function(o) {
            const itemsHtml = buildItemsHtml(o.items || []);

            const borderColor = o.raw_status === 'processing' ? '#f39c12'
                              : o.raw_status === 'ready'      ? '#27ae60'
                              : '#00d2d3';

            html += `
            <div class="k-card" id="order-${o.id}" style="border-top-color:${borderColor};">
                <div class="k-card-header">
                    <div>
                        <span style="font-weight:bold; font-size:11px; color:#e67e22;">#ORD-${o.id}</span><br>
                        <strong style="font-size:17px; color:#2d3436;">${o.table_name}</strong>
                    </div>
                    <div style="text-align:right;">
                        <small style="color:#888; display:block; font-size:11px;">${o.time_ago}</small>
                        <span style="font-size:9px; background:#383838a9; padding:2px 6px; border-radius:4px; text-transform:uppercase; font-weight:700;">${o.raw_status.replace('_',' ')}</span>
                    </div>
                </div>
                <div class="k-card-body">
                    <div style="margin-bottom:10px; padding:8px 10px; border-radius:6px; background:#eff6ff; color:#1d4ed8; font-size:12px; font-weight:700;">
                        ${o.ready_due_ts ? '<span class="qrrs-cd" data-due="' + o.ready_due_ts + '" data-now="' + o.server_now + '">Ready in --:--</span>' : 'Estimated ready in ' + (o.estimated_ready_minutes || 0) + ' min'}
                    </div>
                    ${itemsHtml}
                </div>
                <div style="padding:8px 12px 0;">
                    <button onclick="printKot(${o.id})" style="background:none; border:1px solid #475569; color:#cbd5e1; border-radius:8px; padding:6px 12px; font-size:12px; cursor:pointer;">🖨 Print KOT</button>
                </div>
                <div class="k-card-footer">
                    <button onclick="updateKitchenStatus(${o.id}, '${o.next_status}')"
                            class="k-action-btn ${o.btn_class}">
                        ${o.btn_label}
                    </button>
                </div>
            </div>`;
        });

        jQuery('#kitchen-display-grid').html(html);
    });
}

function printKot(orderId) {
    jQuery.post(qrrs_vars.ajax_url, { action: 'qrrs_kot_print', order_id: orderId, security: qrrs_vars.qr_nonce }, function (res) {
        if (res && res.success) {
            var w = window.open('', '_blank');
            w.document.write(res.data.html);
            w.document.close();
        } else {
            alert((res && res.data) ? res.data : 'Could not print the KOT.');
        }
    });
}

function updateKitchenStatus(id, status) {
    const card = jQuery('#order-' + id);
    card.css({'opacity': '0.5', 'pointer-events': 'none'});

    jQuery.post(qrrs_vars.ajax_url, {
        action:   'update_qr_order_status',
        security: qrrs_vars.qr_nonce,
        order_id: id,
        status:   status
    }, function(res) {
        if (res.success) {
            lastOrderCount = Math.max(0, lastOrderCount - 1);
            loadKitchenOrders();
        } else {
            card.css({'opacity': '1', 'pointer-events': 'auto'});
        }
    });
}

jQuery(document).on('click', function(e) {
    if (!jQuery(e.target).closest('.kitchen-user-nav').length) {
        jQuery('#user-dropdown').hide();
    }
});

jQuery(document).ready(function() {
    loadKitchenOrders();
});
</script>

<script>
// Kitchen screen: light / dark theme (remembered on this device)
    // Sun and moon icons as SVG (they show on every device, unlike emoji)
    var ICON_SUN  = '<svg viewBox="0 0 24 24" width="20" height="20" aria-hidden="true"><defs><radialGradient id="dxSun" cx="50%" cy="50%" r="50%"><stop offset="0%" stop-color="#fde68a"/><stop offset="100%" stop-color="#f59e0b"/></radialGradient></defs><g stroke="#f97316" stroke-width="2" stroke-linecap="round"><path d="M12 2v2.5M12 19.5V22M4.2 4.2l1.8 1.8M18 18l1.8 1.8M2 12h2.5M19.5 12H22M4.2 19.8L6 18M18 6l1.8-1.8"/></g><circle cx="12" cy="12" r="4.6" fill="url(#dxSun)" stroke="#f59e0b" stroke-width="1.2"/></svg>';
    var ICON_MOON = '<svg viewBox="0 0 24 24" width="20" height="20" aria-hidden="true"><defs><linearGradient id="dxMoon" x1="0" y1="0" x2="1" y2="1"><stop offset="0%" stop-color="#c7d2fe"/><stop offset="100%" stop-color="#6366f1"/></linearGradient></defs><path d="M21 13.2A8.5 8.5 0 1 1 10.8 3a6.8 6.8 0 0 0 10.2 10.2z" fill="url(#dxMoon)" stroke="#4f46e5" stroke-width="1.2" stroke-linejoin="round"/><circle cx="17.5" cy="6.5" r="1" fill="#a5b4fc"/><circle cx="20.5" cy="10.5" r="0.7" fill="#c7d2fe"/></svg>';

    // the theme button: size, colours and a playful hover/press, set directly so no stylesheet can hide it
    function styleThemeBtn(b, t) {
        var light = t === 'light';
        b.style.cssText = 'position:relative;z-index:5;flex:0 0 auto;display:inline-flex;align-items:center;justify-content:center;'
            + 'width:40px;height:40px;min-width:40px;padding:0;border-radius:12px;cursor:pointer;'
            + 'border:1px solid ' + (light ? 'rgba(245,158,11,.45)' : 'rgba(129,140,248,.45)') + ';'
            + 'background:' + (light ? '#fffbeb' : '#1e1b4b') + ';'
            + 'box-shadow:' + (light ? '0 4px 12px rgba(245,158,11,.28)' : '0 4px 14px rgba(99,102,241,.38)') + ';'
            + 'transition:transform .28s cubic-bezier(.34,1.56,.64,1), box-shadow .25s, border-color .25s;';
    }
    
(function () {
    var wrap = document.querySelector('.kitchen-wrapper');
    if (!wrap) return;
    var KEY = 'dinex-kitchen-theme';
    var saved = null;
    try { saved = localStorage.getItem(KEY); } catch (e) {}
    var prefersLight = window.matchMedia && window.matchMedia('(prefers-color-scheme: light)').matches;
    var theme = saved || (prefersLight ? 'light' : 'dark');
    function applyTheme(t) {
        wrap.setAttribute('data-theme', t);
        var b = document.getElementById('wt-theme-btn');
        if (b) { b.innerHTML = t === 'light' ? ICON_MOON : ICON_SUN; styleThemeBtn(b, t); b.setAttribute('aria-label', t === 'light' ? 'Dark mode' : 'Light mode'); }
    }
    var sound = document.getElementById('soundToggle');
    if (sound && !document.getElementById('wt-theme-btn')) {
        var btn = document.createElement('button');
        btn.id = 'wt-theme-btn';
        btn.type = 'button';
        btn.addEventListener('click', function () {
            theme = theme === 'light' ? 'dark' : 'light';
            try { localStorage.setItem(KEY, theme); } catch (e) {}
            applyTheme(theme);
        });
        sound.parentNode.insertBefore(btn, sound.nextSibling);
    }
    applyTheme(theme);

    // Attendance panel: open from the profile menu, close with x or a tap outside
    var attOv = document.getElementById('kt-att-overlay');
    var openAtt = document.getElementById('kt-open-att');
    if (attOv && openAtt) {
        openAtt.addEventListener('click', function (e) {
            e.preventDefault();
            var dd = document.getElementById('user-dropdown');
            if (dd) dd.style.display = 'none';
            attOv.style.display = 'flex';
        });
        document.getElementById('kt-att-close').addEventListener('click', function () { attOv.style.display = 'none'; });
        attOv.addEventListener('click', function (e) { if (e.target === attOv) attOv.style.display = 'none'; });
    }
})();
</script>
