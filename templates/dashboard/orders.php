<?php if ( function_exists( 'qrrs_can' ) && ! qrrs_can( 'order.cancel' ) ) : ?>
<style>
.qrrs-dashboard-container .btn-cancel { display: none !important; }
</style>
<?php endif; ?>
<?php
if ( ! defined( 'ABSPATH' ) ) exit;

global $wpdb;
$sound_url = QRRS_URL . 'assets/sounds/notification 01.mp3';

/**
 * FIXED: Restaurant ID Logic for AJAX
 */
$active_res_id = function_exists( 'qrrs_inventory_get_active_restaurant_id' )
    ? intval( qrrs_inventory_get_active_restaurant_id() )
    : intval( get_user_meta( get_current_user_id(), 'assigned_restaurant', true ) );
?>

<div class="order-dash-wrapper">
    <?php if (!$active_res_id): ?>
        <div class="dash-empty-state">
            <h2>
                <img class="dash-empty-icon" width="100" height="163" src="../assets/images/restaurant.png" alt="">
                Please select a restaurant first to see orders.
            </h2>
        </div>
    <?php else: ?>
        <div class="dash-header">
            <div class="dash-title-group">
                <h2><span class="material-icons-outlined">fastfood</span> Orders Dashboard</h2>
                <small id="live-clock" class="dash-live-clock"></small>
            </div>

            <div class="dash-header-actions">
                <button
                    type="button"
                    id="dashSoundToggle"
                    class="sound-control"
                    aria-pressed="false"
                    title="Toggle order alert sound"
                >
                    <span class="sound-icon-badge">
                        <span class="material-icons-outlined">notifications_active</span>
                    </span>
                    <span class="sound-label">Sound On</span>
                    <span class="sound-state-dot" aria-hidden="true"></span>
                </button>
            </div>
        </div>

        <div class="orders-stats-grid" role="group" aria-label="Order status summary">
            <div class="stat-card stat-card--total" data-filter="all"><small>Total</small><strong id="stat-all-total">0</strong></div>
            <div class="stat-card stat-card--pending" data-filter="pending"><small>Pending</small><strong id="stat-all-pending">0</strong></div>
            <div class="stat-card stat-card--verification" data-filter="awaiting_verification"><small>QR Review</small><strong id="stat-all-verification">0</strong></div>
            <div class="stat-card stat-card--preparing" data-filter="preparing"><small>Kitchen</small><strong id="stat-all-preparing">0</strong></div>
            <div class="stat-card stat-card--served" data-filter="served"><small>Served</small><strong id="stat-all-served">0</strong></div>
            <div class="stat-card stat-card--settling" data-filter="billing"><small>Billing</small><strong id="stat-all-settling">0</strong></div>
            <div class="stat-card stat-card--completed" data-filter="completed"><small>Completed</small><strong id="stat-all-completed">0</strong></div>
            <div class="stat-card stat-card--cancelled" data-filter="cancelled"><small>Cancelled</small><strong id="stat-all-cancelled">0</strong></div>
        </div>

        <!-- <div class="order-filter-bar" role="tablist" aria-label="Filter orders by status">
            <button type="button" class="order-filter-btn is-active" data-filter="all">All Orders</button>
            <button type="button" class="order-filter-btn" data-filter="awaiting_verification">QR Review</button>
            <button type="button" class="order-filter-btn" data-filter="pending">Pending</button>
            <button type="button" class="order-filter-btn" data-filter="preparing">Kitchen</button>
            <button type="button" class="order-filter-btn" data-filter="ready">Ready</button>
            <button type="button" class="order-filter-btn" data-filter="served">Served</button>
            <button type="button" class="order-filter-btn" data-filter="billing">Billing</button>
        </div> -->

        <div id="orders-display-grid" class="order-grid"></div>
    <?php endif; ?>
</div>

<audio id="dashNotificationSound" preload="auto">
    <source src="<?php echo esc_url($sound_url); ?>" type="audio/mpeg">
</audio>

<script>
let lastOrderCountDash = 0;
let isMutedDash = false;
let activeStatusFilter = 'all';
let cachedOrdersDash = [];
let cachedKitchenModeDash = 'active_kitchen';

const dashSound = document.getElementById('dashNotificationSound');
const qr_nonce = '<?php echo wp_create_nonce("qr_order_nonce"); ?>';
const can_verify = false; // verification moved to Billing & POS
const verify_nonce = '<?php echo wp_create_nonce( "qrrs_verify_advance" ); ?>';
const activeResId = '<?php echo esc_js($active_res_id); ?>';

function updateClock() {
    const clockEl = document.getElementById('live-clock');
    if (clockEl) {
        const now = new Date();
        clockEl.textContent = now.toLocaleTimeString() + ' | ' + now.toLocaleDateString();
    }
}
updateClock();
setInterval(updateClock, 1000);

function renderSoundButtonUI() {
    const btn = jQuery('#dashSoundToggle');
    btn.toggleClass('is-muted', isMutedDash);
    btn.attr('aria-pressed', isMutedDash ? 'true' : 'false');

    if (isMutedDash) {
        btn.find('.sound-icon-badge .material-icons-outlined').text('notifications_off');
        btn.find('.sound-label').text('Sound Off');
    } else {
        btn.find('.sound-icon-badge .material-icons-outlined').text('notifications_active');
        btn.find('.sound-label').text('Sound On');
    }
}

function triggerSoundRingAnimation() {
    const btn = jQuery('#dashSoundToggle');
    btn.removeClass('is-ringing');
    void btn[0].offsetWidth;
    btn.addClass('is-ringing');
    setTimeout(() => btn.removeClass('is-ringing'), 700);
}

jQuery('#dashSoundToggle').on('click', function() {
    isMutedDash = !isMutedDash;
    renderSoundButtonUI();

    if (!isMutedDash && dashSound) {
        triggerSoundRingAnimation();
        dashSound.play().then(() => {
            dashSound.pause();
            dashSound.currentTime = 0;
        }).catch(() => {});
    }
});

function setActiveFilter(filterKey) {
    activeStatusFilter = filterKey || 'all';

    jQuery('.order-filter-btn').removeClass('is-active');
    jQuery(`.order-filter-btn[data-filter="${activeStatusFilter}"]`).addClass('is-active');

    jQuery('.stat-card').removeClass('is-selected');
    if (activeStatusFilter !== 'all') {
        jQuery(`.stat-card[data-filter="${activeStatusFilter}"]`).addClass('is-selected');
    }

    renderOrdersGrid(cachedOrdersDash, cachedKitchenModeDash);
}

jQuery(document).on('click', '.order-filter-btn, .stat-card[data-filter]', function() {
    const filterKey = jQuery(this).attr('data-filter');
    if (!filterKey) return;
    if (jQuery(this).hasClass('stat-card') && activeStatusFilter === filterKey) {
        setActiveFilter('all');
    } else {
        setActiveFilter(filterKey);
    }
});

function matchesStatusFilter(orderStatus, filterKey) {
    if (!filterKey || filterKey === 'all') return true;
    if (filterKey === 'billing') {
        return ['billing', 'settle_bill', 'awaiting_payment'].includes(orderStatus);
    }
    if (filterKey === 'served') {
        return ['served', 'out_for_delivery', 'delivered'].includes(orderStatus);
    }
    return orderStatus === filterKey;
}

function renderOrdersGrid(orders, kitchenMode) {
    const filteredOrders = (orders || []).filter(o => matchesStatusFilter(o.status, activeStatusFilter));

    if (!filteredOrders.length) {
        const emptyLabel = activeStatusFilter === 'all'
            ? 'No active orders.'
            : `No orders found for "${activeStatusFilter.replace(/_/g, ' ')}".`;
        jQuery('#orders-display-grid').html(`<div class="order-grid-empty">${escapeHtml(emptyLabel)}</div>`);
        return;
    }

    let html = '';

    filteredOrders.forEach(o => {
        const cardClass = 'card-' + o.status;
        const badgeClass = 'badge-' + o.status;
        let footerHtml = '';
        let billSummaryHtml = '';
        let deliveryCustomerHtml = '';

        const showPricing = (
            o.status === 'served' ||
            o.status === 'billing' ||
            o.status === 'settle_bill' ||
            o.status === 'out_for_delivery' ||
            o.status === 'delivered'
        );

        let itemsProcessedHtml = '';
        if (o.items && Array.isArray(o.items)) {
            o.items.forEach(item => {
                const isAdditional = (item.item_type === 'additional');
                const rowExtraClass = isAdditional ? ' is-additional' : '';
                const additionalLabel = isAdditional ? '<span class="order-item-tag">[ADDITIONAL]</span>' : '';
                const lowStockBadge = item.low ? '<span class="order-item-low">LOW STOCK</span>' : '';
                const variantHtml = item.variant_name
                    ? `<div class="order-item-variant"><span class="material-icons-outlined">subdirectory_arrow_right</span><span>${escapeHtml(item.variant_name)}</span></div>`
                    : '';
                const priceDisplay = showPricing
                    ? `<span class="order-item-price">${parseFloat(item.line_total || 0).toFixed(2)}</span>`
                    : '';

                itemsProcessedHtml += `
                    <div class="order-item-row${rowExtraClass}">
                        <div class="order-item-main">
                            <span class="order-item-qty">${escapeHtml(item.qty)}x</span>${additionalLabel}<span>${escapeHtml(item.name)}</span>${lowStockBadge}
                            ${variantHtml}
                        </div>
                        ${priceDisplay}
                    </div>`;
            });
        } else {
            itemsProcessedHtml = o.items_html || '';
        }

        if (showPricing) {
            const rawTotal =
                parseFloat(o.subtotal || 0) +
                parseFloat(o.vat_amount || 0) +
                parseFloat(o.service_charge || 0) +
                parseFloat(o.delivery_charge || 0);
            const roundTotal = Math.round(rawTotal);

            billSummaryHtml = `
                <div class="bill-summary">
                    <div class="bill-row"><span>Subtotal</span><span>${parseFloat(o.subtotal || 0).toFixed(2)}</span></div>
                    <div class="bill-row"><span>VAT</span><span>${parseFloat(o.vat_amount || 0).toFixed(2)}</span></div>
                    <div class="bill-row"><span>Service</span><span>${parseFloat(o.service_charge || 0).toFixed(2)}</span></div>
                    <div class="bill-row bill-total">
                        <strong>Total</strong>
                        <strong>৳ ${roundTotal}</strong>
                    </div>
                    ${rawTotal !== roundTotal ? `<small class="bill-actual-note">Actual: ৳ ${rawTotal.toFixed(2)}</small>` : ''}
                </div>
            `;
        }

        if (o.delivery_customer) {
            const customer = o.delivery_customer;
            deliveryCustomerHtml = `
                <div class="delivery-customer-box">
                    <strong class="delivery-customer-title">Delivery customer</strong>
                    <span>${escapeHtml(customer.name)}</span> |
                    <a href="tel:${escapeHtml(customer.phone)}" class="delivery-customer-phone">📞 ${escapeHtml(customer.phone)}</a>
                    <span class="delivery-customer-address">${escapeHtml(customer.address)}</span>
                    ${customer.note ? `<small class="delivery-customer-note">Note: ${escapeHtml(customer.note)}</small>` : ''}
                </div>`;
        }

        if (o.status === 'awaiting_verification') {
            footerHtml = `
                <button type="button" onclick="reviewQrOrder(${o.id}, 'cancel')" class="dash-btn btn-cancel">Cancel</button>
                <button type="button" onclick="reviewQrOrder(${o.id}, 'approve')" class="dash-btn btn-process"><span class="material-icons-outlined">verified</span> Accept QR Order</button>`;
        } else if (o.status === 'pending') {
            if (kitchenMode === 'ready_food') {
                footerHtml = `
                    <button type="button" onclick="updateDashStatus(${o.id}, 'cancelled')" class="dash-btn btn-cancel">Cancel</button>
                    <button type="button" onclick="updateDashStatus(${o.id}, 'ready')" class="dash-btn btn-ready"><span class="material-icons-outlined">check_box</span> Mark Ready</button>`;
            } else {
                footerHtml = `
                    <button type="button" onclick="updateDashStatus(${o.id}, 'cancelled')" class="dash-btn btn-cancel">Cancel</button>
                    <button type="button" onclick="updateDashStatus(${o.id}, 'processing')" class="dash-btn btn-process"><span class="material-icons-outlined">outdoor_grill</span> Start Cooking</button>`;
            }
        } else if (o.status === 'processing') {
            footerHtml = `<button type="button" onclick="updateDashStatus(${o.id}, 'ready')" class="dash-btn btn-ready is-full"><span class="material-icons-outlined">check_box</span> Order Ready</button>`;
        } else if (o.status === 'awaiting_payment') {
            footerHtml = `<button type="button" onclick="collectSelfPayment(${o.id})" class="dash-btn btn-ready is-full"><span class="material-icons-outlined">payments</span> Collect payment · Print token</button>`;
        } else if (o.status === 'ready' && o.table_name === 'Delivery') {
            footerHtml = `<button type="button" onclick="updateDashStatus(${o.id}, 'out_for_delivery')" class="dash-btn btn-serve is-full"><span class="material-icons-outlined">delivery_dining</span> Out for delivery</button>`;
        } else if (o.status === 'out_for_delivery') {
            footerHtml = `<button type="button" onclick="updateDashStatus(${o.id}, 'delivered')" class="dash-btn btn-ready is-full"><span class="material-icons-outlined">check_circle</span> Delivered</button>`;
        } else if (o.status === 'delivered') {
            footerHtml = `<button type="button" onclick="updateDashStatus(${o.id}, 'completed')" class="dash-btn btn-ready is-full"><span class="material-icons-outlined">payments</span> Cash collected · Complete</button>`;
        } else if (o.status === 'ready') {
            footerHtml = `<button type="button" onclick="updateDashStatus(${o.id}, 'served')" class="dash-btn btn-serve is-full"><span class="material-icons-outlined">dinner_dining</span> Order Served</button>`;
        } else if (o.status === 'served' && o.paid) {
            footerHtml = `<button type="button" onclick="updateDashStatus(${o.id}, 'completed')" class="dash-btn btn-ready is-full"><span class="material-icons-outlined">check_circle</span> Complete order</button>`;
        } else if (o.status === 'served') {
            footerHtml = `<button type="button" onclick="updateDashStatus(${o.id}, 'billing')" class="dash-btn btn-finalize is-full"><span class="material-icons-outlined">receipt_long</span> Close Order</button>`;
        } else if (o.status === 'billing') {
            footerHtml = `<button type="button" onclick="goToBilling(${o.id})" class="dash-btn btn-pay is-full"><span class="material-icons-outlined">point_of_sale</span> Collect Payment & Complete</button>`;
        }

        // Advance payment: shown on the card, and Verify for those who hold the permission.
        let advHtml = '';
        if (o.advance_status === 'pending') {
            advHtml = `<div class="adv-box"><div><b>Advance ${Number(o.advance_amount).toFixed(2)} ৳</b> · TxID ${escapeHtml(o.advance_txn)}</div><div>From ${escapeHtml(o.advance_sender)}</div></div>`;
        } else if (o.advance_status === 'verified') {
            advHtml = `<div class="adv-box adv-ok">Advance verified · ${Number(o.advance_amount).toFixed(2)} ৳</div>`;
        }
        const verifyBtnHtml = (can_verify && o.advance_status === 'pending')
            ? `<button type="button" onclick="verifyAdvance(${o.id}, '${escapeHtml(o.track_code)}')" class="dash-btn btn-ready is-full">Verify advance payment</button>`
            : '';
        // An online order waits for its advance to be verified in Billing & POS before the kitchen can accept it.
        if (o.advance_status === 'pending') {
            footerHtml = advHtml + '<div class="adv-wait">Waiting for advance verification in Billing &amp; POS</div>';
        } else if (advHtml) {
            footerHtml = advHtml + (footerHtml || '');
        }

        const countdownHtml = o.ready_due_ts
            ? ` · <span class="qrrs-cd" data-due="${escapeHtml(o.ready_due_ts)}" data-now="${escapeHtml(o.server_now)}"></span>`
            : '';

        const bigFlagHtml = o.big
            ? `<span title="Big order" class="flag-badge flag-badge--big">BIG ${Number(o.amount).toFixed(0)} ৳</span>`
            : '';

        const lowFlagHtml = (o.low && o.low.length)
            ? `<span title="${escapeHtml(o.low.join(', '))}" class="flag-badge flag-badge--low">LOW STOCK</span>`
            : '';

        html += `
        <div class="order-card ${cardClass}" id="dash-ord-${o.id}">
            <div class="card-head">
                <div>
                    <strong class="card-table-name">${escapeHtml(o.table_name)}</strong><br>
                    <small class="card-meta">#ORD-${o.id} • ${escapeHtml(o.placement_time)} (${escapeHtml(o.time_ago)})${countdownHtml}</small>
                </div>
                <div class="card-head-right">
                    <span class="status-badge ${badgeClass}">${escapeHtml(String(o.status || '').replace('_', ' '))}</span>
                    <div class="card-flags">
                        ${bigFlagHtml}
                        ${lowFlagHtml}
                    </div>
                </div>
            </div>
            <div class="card-body">
                <div>${itemsProcessedHtml}</div>
                ${billSummaryHtml}
                ${deliveryCustomerHtml}
            </div>
            <div class="card-kot-row">
                <button type="button" onclick="printKot(${o.id})" class="btn-kot">🖨 Print KOT</button>
            </div>
            <div class="card-footer">
                ${footerHtml}
            </div>
        </div>`;
    });

    jQuery('#orders-display-grid').html(html);
}

function loadAllOrders() {
    if (!activeResId) return;

    jQuery.post('<?php echo admin_url("admin-ajax.php"); ?>', {
        action: 'fetch_all_orders_dashboard',
        restaurant_id: activeResId,
        security: qr_nonce
    }, function(res) {
        if (!res.success) return;

        const s = res.data.stats || {};
        jQuery('#stat-all-total').text(s.total || 0);
        jQuery('#stat-all-pending').text(s.pending || 0);
        jQuery('#stat-all-verification').text(s.awaiting_verification || 0);
        jQuery('#stat-all-preparing').text(s.preparing || 0);
        jQuery('#stat-all-served').text(s.served || 0);
        jQuery('#stat-all-settling').text(s.settling || 0);
        jQuery('#stat-all-completed').text(s.completed || 0);
        jQuery('#stat-all-cancelled').text(s.cancelled || 0);

        const orders = res.data.orders || [];
        const kitchenMode = res.data.kitchen_mode || 'active_kitchen';

        cachedOrdersDash = orders;
        cachedKitchenModeDash = kitchenMode;

        // Sound: only when an order id is new (first load stays silent)
        if (window.dashKnownIds !== undefined) {
            const hasNewDash = orders.some(o => window.dashKnownIds.indexOf(o.id) === -1);
            if (hasNewDash && !isMutedDash && dashSound) {
                triggerSoundRingAnimation();
                dashSound.currentTime = 0;
                dashSound.play().catch(() => {});
            }
        }
        window.dashKnownIds = orders.map(o => o.id);
        lastOrderCountDash = orders.length;

        renderOrdersGrid(orders, kitchenMode);
    });
}

function escapeHtml(value) {
    return String(value ?? '').replace(/[&<>'"]/g, function(character) {
        return ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', "'": '&#039;', '"': '&quot;' })[character];
    });
}

function verifyAdvance(id, trackCode) {
    jQuery.post('<?php echo admin_url("admin-ajax.php"); ?>', {
        action: 'qrrs_verify_advance', nonce: verify_nonce, track_code: trackCode
    }, function (res) {
        if (res && res.success) { loadAllOrders(); }
        else { alert((res && res.data) ? res.data : 'Could not verify the payment.'); }
    });
}
function reviewQrOrder(id, decision) {
    const card = jQuery('#dash-ord-' + id);
    card.addClass('is-busy');

    jQuery.post('<?php echo admin_url("admin-ajax.php"); ?>', {
        action: 'qrrs_review_qr_order',
        order_id: id,
        decision: decision,
        security: qr_nonce
    }, function(res) {
        if (res.success) {
            loadAllOrders();
        } else {
            card.removeClass('is-busy');
            alert('Failed: ' + (res.data || 'Unknown error'));
        }
    });
}

function printKot(orderId) {
    jQuery.post(qrrs_vars.ajax_url, { action: 'qrrs_kot_print', order_id: orderId, security: qr_nonce }, function (res) {
        if (res && res.success) {
            const w = window.open('', '_blank');
            w.document.write(res.data.html);
            w.document.close();
        } else {
            alert((res && res.data) ? res.data : 'Could not print the KOT.');
        }
    });
}

function collectSelfPayment(orderId) {
    jQuery.post(qrrs_vars.ajax_url, { action: 'qrrs_self_slip', order_id: orderId, security: qr_nonce }, function (res) {
        if (res && res.success) {
            const w = window.open('', '_blank');
            w.document.write(res.data.html);
            w.document.close();
        }
        window.location.href = window.location.pathname + '?tab=billing&order_id=' + orderId + '&self_pay=1';
    });
}

function confirmSelfPayment(orderId) {
    jQuery.post(qrrs_vars.ajax_url, { action: 'qrrs_confirm_self_payment', order_id: orderId, security: qr_nonce }, function (res) {
        if (res && res.success) {
            const w = window.open('', '_blank');
            w.document.write(res.data.slip);
            w.document.close();
            location.reload();
        } else {
            alert((res && res.data) ? res.data : 'Could not confirm payment.');
        }
    });
}

function updateDashStatus(id, status) {
    const card = jQuery('#dash-ord-' + id);
    card.addClass('is-busy');

    jQuery.post('<?php echo admin_url("admin-ajax.php"); ?>', {
        action: 'update_dashboard_order_status',
        order_id: id,
        status: status,
        security: qr_nonce
    }, function(res) {
        if (res.success) {
            loadAllOrders();
        } else {
            card.removeClass('is-busy');
            alert('Failed: ' + (res.data || 'Unknown error'));
        }
    });
}

function goToBilling(orderId) {
    window.location.href = `?tab=billing&order_id=${orderId}`;
}

jQuery(document).ready(loadAllOrders);
setInterval(loadAllOrders, 10000);
</script>