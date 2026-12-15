<?php
?>
<!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
    <meta charset="<?php bloginfo( 'charset' ); ?>">
    <meta name="viewport" content="width=device-width, initial-scale=1, maximum-scale=1, user-scalable=0">
    <?php wp_head(); ?>
    <link rel="stylesheet" href="<?php echo esc_url( plugin_dir_url( __FILE__ ) . 'assets/css/frontend.css?ver=1.3.0' ); ?>">
    <style>
        header, footer, .site-header, .site-footer, #masthead, #colophon, #wpadminbar, .nav-menu {
            display: none !important;
        }
    </style>
</head>
<body <?php body_class( 'qrm-body' ); ?>>

<?php
global $wpdb;
$table_db    = $wpdb->prefix . 'qrrs_tables';
$cat_table   = $wpdb->prefix . 'qrrs_categories';
$items_table = $wpdb->prefix . 'qrrs_items';
$res_table   = $wpdb->prefix . 'qrrs_restaurants';

$token = isset( $_GET['token'] ) ? sanitize_text_field( wp_unslash( $_GET['token'] ) ) : '';
$current_table = $wpdb->get_row( $wpdb->prepare(
    "SELECT * FROM $table_db WHERE qr_token = %s",
    trim( $token )
) );

if ( ! $current_table ) {
    ?>
    <div class="qrm-center-screen">
        <svg width="64" height="64" viewBox="0 0 24 24" fill="none" stroke="#dc2626" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
            <circle cx="12" cy="12" r="10"/><line x1="15" y1="9" x2="9" y2="15"/><line x1="9" y1="9" x2="15" y2="15"/>
        </svg>
        <h3 style="margin:14px 0 6px; color:#1e293b;">Invalid QR Code</h3>
        <p style="color:#64748b; margin:0;">Please scan a valid QR code.</p>
    </div>
    <?php
    wp_footer();
    echo "</body></html>";
    return;
}

$res_id   = intval( $current_table->restaurant_id );
$res_info = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $res_table WHERE id = %d", $res_id ) );
$db_tax   = floatval( $res_info->tax_percent ?? 0 );
$db_sc    = floatval( $res_info->service_charge_percent ?? 0 );

$today_start = current_time( 'Y-m-d 00:00:00' );
$today_end   = current_time( 'Y-m-d 23:59:59' );

$active_order = $wpdb->get_row( $wpdb->prepare( "
    SELECT 
        o.id, 
        o.created_at, 
        o.grand_total,
        u.display_name AS waiter_name,
        COUNT(oi.id) AS item_count
    FROM {$wpdb->prefix}qrrs_orders o
    LEFT JOIN {$wpdb->prefix}users u ON o.waiter_id = u.ID
    LEFT JOIN {$wpdb->prefix}qrrs_order_items oi ON o.id = oi.order_id
    WHERE o.restaurant_id = %d
      AND o.table_name = %s
      AND o.order_status NOT IN ('completed', 'cancelled', 'billing')
      AND o.created_at BETWEEN %s AND %s
    GROUP BY o.id
    LIMIT 1
", $res_id, $current_table->table_name, $today_start, $today_end ) );

if ( $active_order ) {
    $time_ago = human_time_diff( qrrs_local_ts( $active_order->created_at ), current_time( 'timestamp' ) );
    ?>
    <div class="qrm-center-screen">
        <div class="qrm-occupied-icon">
            <svg width="40" height="40" viewBox="0 0 24 24" fill="none" stroke="#f97316" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/>
                <circle cx="9" cy="7" r="4"/>
                <path d="M23 21v-2a4 4 0 0 0-3-3.87"/>
                <path d="M16 3.13a4 4 0 0 1 0 7.75"/>
            </svg>
        </div>

        <div class="qrm-occupied-card">
            <div class="qrm-status-pill">Occupied</div>
            <h2 style="margin:0 0 4px; color:#1e293b; font-size:20px; font-weight:700;">
                <?php echo esc_html( $current_table->table_name ); ?>
            </h2>
            <p style="color:#64748b; font-size:13.5px; margin:0 0 16px;">
                <?php echo esc_html( $res_info->restaurant_name ?? '' ); ?>
            </p>

            <div class="qrm-info-row">
                <span style="color:#64748b; font-size:12.5px;">Order Placed</span>
                <span style="font-weight:700; font-size:12.5px; color:#1e293b;">
                    <?php echo esc_html( $time_ago ); ?> ago
                </span>
            </div>

            <div class="qrm-help-box">
                An order is already active on this table.<br>
                <span style="font-weight:400;">Please call a waiter for assistance.</span>
            </div>
        </div>
    </div>
    <?php
    wp_footer();
    echo "</body></html>";
    return;
}

$categories = $wpdb->get_results( $wpdb->prepare(
    "SELECT * FROM $cat_table WHERE restaurant_id = %d ORDER BY id ASC",
    $res_id
) );
$items = $wpdb->get_results( $wpdb->prepare(
    "SELECT * FROM $items_table WHERE restaurant_id = %d",
    $res_id
) );
?>

<div class="menu-wrapper" id="qrm-app">
    <!-- Left Sidebar: Categories -->
    <div class="sidebar-left">
        <div class="cat-item active" data-cat="all">
            <span style="font-size:18px; line-height:1;">🍽️</span>
            <h4>ALL</h4>
        </div>
        <?php foreach ( $categories as $cat ) :
            $c_name = $cat->category_name ?? $cat->name ?? 'Category';
            $c_img  = $cat->image_url ?? $cat->image ?? '';
            ?>
            <div class="cat-item" data-cat="<?php echo intval( $cat->id ); ?>">
                <img src="<?php echo esc_url( $c_img ); ?>" alt="<?php echo esc_attr( $c_name ); ?>" class="cat-icon"
                     onerror="this.src='<?php echo esc_url( QRRS_URL . 'assets/images/placeholder-category.svg' ); ?>'">
                <h4><?php echo esc_html( $c_name ); ?></h4>
            </div>
        <?php endforeach; ?>
    </div>

    <!-- Main Content: Items Grid -->
    <div class="main-content">
        <div class="table-sticky-header">
            <?php if ( ! empty( $res_info->restaurant_logo ) ) : ?>
                <img src="<?php echo esc_url( $res_info->restaurant_logo ); ?>" alt="<?php echo esc_attr( $res_info->restaurant_name ?? '' ); ?>" class="qrm-logo">
            <?php endif; ?>
            <div>
                <div class="qrm-table-title"><?php echo esc_html( $current_table->table_name ); ?></div>
                <div class="qrm-res-sub"><?php echo esc_html( $res_info->restaurant_name ?? '' ); ?></div>
            </div>
        </div>

        <div class="item-grid">
            <?php foreach ( $items as $item ) :
                $i_name      = $item->item_name ?? $item->name ?? 'Item';
                $i_img       = $item->image_url ?? $item->item_image ?? '';
                $i_cat       = intval( $item->category_id ?? 0 );
                $is_avail    = isset( $item->is_available ) ? intval( $item->is_available ) : 1;
                $item_offers = function_exists( 'qrrs_best_offer_for_item' ) ? [
                    'offer'          => qrrs_best_offer_for_item( $res_id, (int) $item->id, (float) $item->price ),
                    'buyget'         => qrrs_buyget_for_item( $res_id, (int) $item->id ),
                    'variant_offers' => qrrs_variant_offers_for_item( $res_id, (int) $item->id ),
                    'offer_names'    => qrrs_offer_names_for_item( $res_id, (int) $item->id ),
                ] : [];
                $item_json   = wp_json_encode( array_merge( (array) $item, $item_offers ) );
                $__base      = (float) $item->price;
                $__op        = $__base;
                $__o         = $item_offers['offer'] ?? null;
                if ( $__o && 'buyget' !== $__o['type'] ) {
                    $__op = ( 'percent' === $__o['type'] ) ? round( $__base * ( 1 - $__o['amount'] / 100 ), 2 ) : round( max( 0, $__base - $__o['amount'] ), 2 );
                }
                ?>
                <div class="item-card <?php echo ( 0 === $is_avail ) ? 'out-of-stock' : ''; ?>"
                     id="card-<?php echo intval( $item->id ); ?>"
                     data-cat-id="<?php echo $i_cat; ?>"
                     data-avail="<?php echo $is_avail; ?>"
                     data-item="<?php echo esc_attr( $item_json ); ?>">

                    <div class="item-qty-badge" id="badge-<?php echo intval( $item->id ); ?>">0</div>
                    <img src="<?php echo esc_url( $i_img ); ?>" alt="<?php echo esc_attr( $i_name ); ?>" class="item-img"
                         onerror="this.src='<?php echo esc_url( QRRS_URL . 'assets/images/placeholder-food.svg' ); ?>'">

                    <div class="qrm-card-body">
                        <h4 class="qrm-card-title"><?php echo esc_html( $i_name ); ?></h4>
                        <div class="qrm-card-foot">
                            <div class="qrm-price-wrap">
                                <?php if ( $__op < $__base ) : ?>
                                    <span class="qrm-old-price"><?php echo esc_html( number_format( $__base, 2 ) ); ?>৳</span>
                                    <span class="qrm-offer-price"><?php echo esc_html( number_format( $__op, 2 ) ); ?>৳</span>
                                <?php else : ?>
                                    <span><?php echo esc_html( number_format( $__base, 2 ) ); ?>৳</span>
                                <?php endif; ?>
                                <?php foreach ( ( $item_offers['offer_names'] ?? [] ) as $__n ) :
                                    if ( $__o && $__n === $__o['name'] ) continue;
                                    ?>
                                    <span class="qrm-offer-tag"><?php echo esc_html( $__n ); ?></span>
                                <?php endforeach; ?>
                            </div>

                            <div class="qrm-action-slot" id="action-<?php echo intval( $item->id ); ?>">
                                <?php if ( 0 === $is_avail ) : ?>
                                    <span style="color:#dc2626; font-size:10.5px; font-weight:700;">N/A</span>
                                <?php else : ?>
                                    <div class="card-controls" id="controls-<?php echo intval( $item->id ); ?>">
                                        <button type="button" class="qty-btn qrm-step-btn" data-id="<?php echo intval( $item->id ); ?>" data-delta="-1">-</button>
                                        <span class="q-text">0</span>
                                        <button type="button" class="qty-btn qrm-step-btn" data-id="<?php echo intval( $item->id ); ?>" data-delta="1">+</button>
                                    </div>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    </div>

    <!-- Right Sidebar: Order Details -->
    <div class="sidebar-right">
        <div class="qrm-cart-head">Order Details</div>
        <div id="cart-list" class="qrm-cart-list"></div>
        <div id="cart-summary" class="qrm-cart-summary"></div>
    </div>
</div>

<!-- Mobile Floating Button -->
<div id="mobile-order-btn" class="floating-order-btn">
    <div>
        <span class="count-tag" id="mobile-count">0 Items</span>
        <span>View Order</span>
    </div>
    <span id="mobile-total">0.00৳</span>
</div>

<!-- Variant / Confirm Modal -->
<div id="vModal" class="v-modal">
    <div class="v-modal-content" id="vBody"></div>
</div>

<!-- Success Popup -->
<div id="successPopup" class="v-modal" style="display:none; z-index:9999;">
    <div class="v-modal-content" style="text-align:center; padding:32px 20px;">
        <div class="success-icon">
            <svg width="68" height="68" viewBox="0 0 24 24" fill="none" stroke="#16a34a"
                 stroke-width="3" stroke-linecap="round" stroke-linejoin="round">
                <path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/>
                <polyline points="22 4 12 14.01 9 11.01"/>
            </svg>
        </div>
        <h2 style="margin:14px 0 6px; color:#1e293b;">Thank You!</h2>
        <p style="color:#64748b; font-size:14px; margin:0;">Your order is waiting for restaurant confirmation.</p>
        <p style="margin-top:12px; font-size:12.5px; color:#94a3b8;">
            Redirecting to home in <span id="timer">3</span> seconds...
        </p>
    </div>
</div>

<script>
const qrrs_vars = {
    ajax_url: '<?php echo esc_url( admin_url( 'admin-ajax.php' ) ); ?>',
    nonce: '<?php echo esc_js( wp_create_nonce( 'qr_order_nonce' ) ); ?>'
};

const TAX_RATE = <?php echo floatval( $db_tax ); ?>;
const SC_RATE  = <?php echo floatval( $db_sc ); ?>;
let cart = [];

let tqPending = null;
let tqOptionCache = {};

function tqEsc(t) {
    return String(t == null ? '' : t).replace(/[&<>"']/g, c => ({
        '&': '&amp;',
        '<': '&lt;',
        '>': '&gt;',
        '"': '&quot;',
        "'": '&#39;'
    }[c]));
}

function tqParseLegacy(item) {
    let raw = item.variants || item.variants_json || "";
    try {
        if (typeof raw === 'string' && raw.trim() !== "" && raw !== "[]") return JSON.parse(raw) || [];
        if (Array.isArray(raw)) return raw;
    } catch (e) {}
    return [];
}

function tqFetchOptions(itemId) {
    if (tqOptionCache[itemId]) return Promise.resolve(tqOptionCache[itemId]);
    const body = new URLSearchParams({
        action: 'qrrs_get_item_options',
        restaurant_id: <?php echo intval( $res_id ); ?>,
        item_id: itemId
    });
    return fetch(qrrs_vars.ajax_url, { method: 'POST', body: body })
        .then(r => r.json())
        .then(j => {
            const groups = (j && j.success && j.data && j.data.groups) ? j.data.groups : [];
            tqOptionCache[itemId] = groups;
            return groups;
        })
        .catch(() => []);
}

function prepareItem(item) {
    tqPending = item;
    const legacy = tqParseLegacy(item);
    tqFetchOptions(item.id).then(groups => {
        if (groups.length === 0 && legacy.length === 0) {
            addToCart(item, [], [], [], parseFloat(item.price));
            return;
        }
        tqRenderOptions(item, groups, legacy);
    });
}

function tqRenderOptions(item, groups, legacy) {
    let html = `<h3 style="margin:0 0 10px 0; color:#1e293b;">${tqEsc(item.item_name || item.name)}</h3>`;
    groups.forEach(g => {
        html += `<p style="font-weight:700; margin:12px 0 6px; font-size:13px;">${tqEsc(g.name)}${g.type === 'size' && g.required ? ' <span style="color:#dc2626;">*</span>' : ''}</p>`;
        if (g.type === 'size') {
            if (!g.required) {
                html += `<label class="qrm-opt-row"><input type="radio" name="tq_size_${g.id}" value="0" checked data-price="0" data-name=""><span>None</span></label>`;
            }
            g.values.forEach(v => {
                html += `<label class="qrm-opt-row"><input type="radio" class="tq_size" name="tq_size_${g.id}" value="${tqEsc(v.id)}" data-price="${tqEsc(v.price)}" data-name="${tqEsc(v.name)}"><span style="font-weight:600;">${tqEsc(v.name)}</span><span style="margin-left:auto; font-weight:700; color:#f97316;">${Number(v.price).toFixed(2)}৳</span></label>`;
            });
        } else {
            g.values.forEach(v => {
                html += `<label class="qrm-opt-row"><input type="checkbox" class="v_opt_cb" value="${tqEsc(v.name)}" data-price="${tqEsc(v.price)}" data-name="${tqEsc(v.name)}" style="width:16px; height:16px;"><span style="font-weight:600;">${tqEsc(v.name)}</span><span style="margin-left:auto; color:#64748b;">+${Number(v.price).toFixed(2)}৳</span></label>`;
            });
        }
    });
    if (legacy.length) {
        html += `<p style="font-weight:700; margin:12px 0 6px; font-size:13px;">Extras</p>`;
        legacy.forEach(v => {
            html += `<label class="qrm-opt-row"><input type="checkbox" class="v_opt_cb" value="${tqEsc(v)}" data-price="0" data-name="${tqEsc(v)}" style="width:16px; height:16px;"><span style="font-weight:600;">${tqEsc(v)}</span></label>`;
        });
    }
    html += `<p id="tq_total" style="font-weight:800; text-align:right; margin:10px 0; color:#f97316;"></p>`;
    html += `<button type="button" id="tqConfirmAddBtn" class="qrm-primary-btn" style="margin-top:4px;">Add to Order</button>`;
    html += `<button type="button" class="qrm-ghost-btn qrm-close-modal-btn">Cancel</button>`;
    document.getElementById('vBody').innerHTML = html;
    document.getElementById('vModal').style.display = 'flex';
    document.querySelectorAll('#vBody input').forEach(el => el.addEventListener('change', tqUpdateTotal));
    document.getElementById('tqConfirmAddBtn').addEventListener('click', confirmAdd);
    tqUpdateTotal();
}

function tqSelection() {
    const groups = tqOptionCache[tqPending.id] || [];
    const hasRequiredSize = groups.some(g => g.type === 'size' && g.required);
    let price = hasRequiredSize ? 0 : parseFloat(tqPending.price);
    let sizeIds = [], sizeNames = [], addons = [];
    document.querySelectorAll('input.tq_size:checked').forEach(el => {
        sizeIds.push(el.value);
        sizeNames.push(el.dataset.name);
        price += parseFloat(el.dataset.price || 0);
    });
    document.querySelectorAll('.v_opt_cb:checked').forEach(el => {
        addons.push(el.dataset.name || el.value);
        price += parseFloat(el.dataset.price || 0);
    });
    return { sizeIds, sizeNames, addons, price };
}

function tqUpdateTotal() {
    const el = document.getElementById('tq_total');
    if (el && tqPending) el.textContent = 'Total: ' + tqSelection().price.toFixed(2) + '৳';
}

function confirmAdd() {
    if (!tqPending) return;
    const groups = tqOptionCache[tqPending.id] || [];
    for (const g of groups) {
        if (g.type === 'size' && g.required && !document.querySelector(`input[name="tq_size_${g.id}"]:checked`)) {
            alert('Please choose: ' + g.name);
            return;
        }
    }
    const sel = tqSelection();
    addToCart(tqPending, sel.addons, sel.sizeIds, sel.sizeNames, sel.price);
    closeM();
}

function linePriceT(base, o) {
    if (!o || o.type === 'buyget') return base;
    if (o.type === 'percent') return Math.max(0, Math.round(base * (1 - o.amount / 100) * 100) / 100);
    return Math.max(0, Math.round((base - o.amount) * 100) / 100);
}

function pickOfferT(item, sizeIds, base) {
    let best = item.offer || null;
    const disc = (o, p) => !o ? 0 : (o.type === 'buyget' ? 0 : (o.type === 'percent' ? p * o.amount / 100 : Math.min(o.amount, p)));
    let bestD = disc(best, base);
    (item.variant_offers || []).forEach(vo => {
        const hit = (sizeIds || []).some(id => vo.ids.indexOf(parseInt(id, 10)) !== -1);
        if (!hit) return;
        const d = disc(vo, base);
        if (d > bestD) { bestD = d; best = vo; }
    });
    return best;
}

function syncFree() {
    cart = cart.filter(x => !x.auto_free);
    const extra = [];
    cart.forEach(x => {
        if (!x.buyget || !x.buyget.amount || !x.buyget.get_qty) return;
        const n = Math.floor(x.qty / x.buyget.amount) * x.buyget.get_qty;
        if (n <= 0) return;
        extra.push({
            key: 'free|' + x.key,
            id: x.buyget.free_item_id,
            name: 'Free: ' + x.buyget.free_name + ' (' + x.buyget.name + ')',
            price: 0,
            base: 0,
            qty: n,
            variants: [],
            size_ids: [],
            offer: null,
            buyget: null,
            auto_free: true,
            tax_free: 0
        });
    });
    cart = cart.concat(extra);
}

function addToCart(item, variants, sizeIds = [], sizeNames = [], unitPrice = null) {
    const base = (unitPrice === null) ? parseFloat(item.price) : unitPrice;
    const o = pickOfferT(item, sizeIds, base);
    const price = linePriceT(base, o);
    const label = sizeNames.join(' + ');
    const key = item.id + '|' + sizeIds.join(',') + '|' + variants.join(',');
    let exist = cart.find(x => x.key === key && !x.auto_free);
    if (exist) {
        exist.qty++;
    } else {
        cart.push({
            key: key,
            id: item.id,
            name: (item.item_name || item.name) + (label ? ' (' + label + ')' : ''),
            price: price,
            base: base,
            offer: o,
            buyget: item.buyget || null,
            variants: variants,
            size_ids: sizeIds,
            qty: 1,
            tax_free: parseInt(item.is_tax_free || 0, 10)
        });
    }
    render();
}

function updateQty(id, delta) {
    let itemIdx = -1;
    cart.forEach((x, i) => {
        if (String(x.id) === String(id) && !x.auto_free) itemIdx = i;
    });
    if (itemIdx > -1) {
        cart[itemIdx].qty += delta;
        if (cart[itemIdx].qty <= 0) cart.splice(itemIdx, 1);
        render();
    }
}

function render() {
    syncFree();
    let html = '';
    let sub = 0, taxable = 0, totalItemsCount = 0;

    document.querySelectorAll('.item-card').forEach(c => {
        c.classList.remove('selected');
        let id = c.id.replace('card-', '');
        let b = document.getElementById('badge-' + id);
        let ctrl = document.getElementById('controls-' + id);
        if (b) b.style.display = 'none';
        if (ctrl) ctrl.style.display = 'none';
    });

    cart.forEach(i => {
        let total = i.price * i.qty;
        sub += total;
        totalItemsCount += i.qty;
        if (i.tax_free === 0) taxable += total;

        let b = document.getElementById('badge-' + i.id);
        let ctrl = document.getElementById('controls-' + i.id);
        let card = document.getElementById('card-' + i.id);

        if (b) { b.innerText = i.qty; b.style.display = 'flex'; }
        if (ctrl) { ctrl.style.display = 'flex'; ctrl.querySelector('.q-text').innerText = i.qty; }
        if (card) card.classList.add('selected');

        html += `<div class="qrm-cart-item">
                    <div>
                        <div style="font-weight:600; font-size:12.5px; color:#1e293b;">${tqEsc(i.name)}</div>
                        <div style="font-size:11px; color:#64748b; margin-top:2px;">
                            ${tqEsc(i.qty)} × ${Number(i.price).toFixed(2)}৳
                            ${i.variants.length ? '<br><span style="color:#94a3b8;">(' + tqEsc(i.variants.join(', ')) + ')</span>' : ''}
                        </div>
                    </div>
                    <div style="font-weight:700; font-size:12.5px; color:#1e293b; white-space:nowrap;">${total.toFixed(2)}৳</div>
                 </div>`;
    });

    document.getElementById('cart-list').innerHTML = cart.length
        ? html
        : '<div style="text-align:center; color:#94a3b8; font-size:13px; margin-top:50px;">No items selected</div>';

    let vat = taxable * (TAX_RATE / 100);
    let sc = sub * (SC_RATE / 100);
    let grand = sub + vat + sc;

    if (cart.length > 0) {
        document.getElementById('cart-summary').innerHTML = `
            <div style="display:flex; justify-content:space-between; font-size:12px; color:#64748b; margin-bottom:5px;">
                <span>Subtotal</span><span>${sub.toFixed(2)}৳</span>
            </div>
            <div style="display:flex; justify-content:space-between; font-size:12px; color:#64748b; margin-bottom:5px;">
                <span>VAT (${TAX_RATE}%)</span><span>${vat.toFixed(2)}৳</span>
            </div>
            <div style="display:flex; justify-content:space-between; font-size:12px; color:#64748b; margin-bottom:8px;">
                <span>S. Charge (${SC_RATE}%)</span><span>${sc.toFixed(2)}৳</span>
            </div>
            <div class="total-box" style="display:flex; justify-content:space-between;">
                <span>Total</span><span>${grand.toFixed(2)}৳</span>
            </div>
            <button type="button" class="qrm-primary-btn" id="qrmDesktopPlaceBtn">PLACE ORDER</button>`;
        document.getElementById('qrmDesktopPlaceBtn').addEventListener('click', showOrderPreview);
    } else {
        document.getElementById('cart-summary').innerHTML = '';
    }

    const mobileBtn = document.getElementById('mobile-order-btn');
    if (mobileBtn) {
        if (cart.length > 0 && window.innerWidth <= 799) {
            mobileBtn.style.display = 'flex';
            document.getElementById('mobile-count').innerText = totalItemsCount + ' Items';
            document.getElementById('mobile-total').innerText = grand.toFixed(2) + '৳';
        } else {
            mobileBtn.style.display = 'none';
        }
    }
}

function showOrderPreview() {
    if (cart.length === 0) return alert('Your cart is empty!');

    let sub = 0, taxable = 0;
    let itemsHtml = '';

    cart.forEach(i => {
        let total = i.price * i.qty;
        sub += total;
        if (i.tax_free === 0) taxable += total;
        itemsHtml += `<div style="display:flex; justify-content:space-between; margin-bottom:7px; font-size:12.5px; border-bottom:1px solid #e2e8f0; padding-bottom:5px;">
                        <span>${tqEsc(i.qty)}× ${tqEsc(i.name)}
                            ${i.variants.length ? '<br><small style="color:#64748b;">(' + tqEsc(i.variants.join(', ')) + ')</small>' : ''}
                        </span>
                        <span style="font-weight:700;">${total.toFixed(2)}৳</span>
                      </div>`;
    });

    let vat = taxable * (TAX_RATE / 100);
    let sc = sub * (SC_RATE / 100);
    let grand = sub + vat + sc;

    let previewHtml = `
        <div style="text-align:center; margin-bottom:14px;">
            <span style="background:#fff7ed; color:#ea580c; border:1px solid #fed7aa; padding:3px 10px; border-radius:999px; font-size:11px; font-weight:700;">
                CONFIRM ORDER
            </span>
            <h2 style="margin:8px 0 0 0; color:#1e293b; font-size:20px;">
                <?php echo esc_js( $current_table->table_name ); ?>
            </h2>
        </div>
        <div style="max-height:180px; overflow-y:auto; margin-bottom:12px; padding:10px; border:1px solid #e2e8f0; border-radius:8px; background:#f9fafb;">
            ${itemsHtml}
        </div>
        <div style="background:#f9fafb; padding:12px; border-radius:10px; border:1px solid #e2e8f0;">
            <div style="display:flex; justify-content:space-between; font-size:12px; color:#64748b; margin-bottom:4px;">
                <span>Subtotal:</span><span>${sub.toFixed(2)}৳</span>
            </div>
            <div style="display:flex; justify-content:space-between; font-size:12px; color:#64748b; margin-bottom:4px;">
                <span>VAT (${TAX_RATE}%):</span><span>${vat.toFixed(2)}৳</span>
            </div>
            <div style="display:flex; justify-content:space-between; font-size:12px; color:#64748b; margin-bottom:6px;">
                <span>S. Charge (${SC_RATE}%):</span><span>${sc.toFixed(2)}৳</span>
            </div>
            <div style="display:flex; justify-content:space-between; font-weight:800; font-size:15.5px; border-top:1px dashed #cbd5e1; padding-top:8px; margin-top:6px;">
                <span>Grand Total:</span>
                <span style="color:#f97316;">${grand.toFixed(2)}৳</span>
            </div>
        </div>
        <div style="margin-top:10px; display:grid; gap:7px;">
            <input id="tqName" class="qrm-modal-input" type="text" maxlength="100" placeholder="Your name (optional)">
            <input id="tqPhone" class="qrm-modal-input" type="tel" maxlength="20" placeholder="Mobile number (optional)">
            <div id="tqErr" style="color:#dc2626; font-size:12px; min-height:15px;"></div>
        </div>
        <button type="button" id="finalConfirmBtn" class="qrm-confirm-btn">CONFIRM &amp; SEND</button>
        <button type="button" class="qrm-ghost-btn qrm-close-modal-btn">Keep Ordering</button>`;

    document.getElementById('vBody').innerHTML = previewHtml;
    document.getElementById('vModal').style.display = 'flex';
    document.getElementById('finalConfirmBtn').addEventListener('click', function() {
        processFinalOrder(grand);
    });
}

function processFinalOrder(grandTotal) {
    const custName = (document.getElementById('tqName') ? document.getElementById('tqName').value : '').trim();
    const custPhone = (document.getElementById('tqPhone') ? document.getElementById('tqPhone').value : '').replace(/\D/g, '');
    const errEl = document.getElementById('tqErr');
    if (custName.length === 1) {
        if (errEl) errEl.textContent = 'Please enter a full name, or leave it empty.';
        return;
    }
    if (custPhone !== '' && !/^\d{8,15}$/.test(custPhone)) {
        if (errEl) errEl.textContent = 'Please enter a valid mobile number, or leave it empty.';
        return;
    }
    if (errEl) errEl.textContent = '';

    const btn = document.getElementById('finalConfirmBtn');
    btn.disabled = true;
    btn.innerText = 'Processing...';

    let sub = cart.reduce((sum, i) => sum + (i.price * i.qty), 0);
    let taxable = cart.filter(i => i.tax_free === 0).reduce((sum, i) => sum + (i.price * i.qty), 0);
    let vatVal = taxable * (TAX_RATE / 100);
    let scVal = sub * (SC_RATE / 100);

    let processedCart = cart.filter(i => !i.auto_free).map(item => ({
        id: item.id,
        name: item.name,
        price: (item.base !== undefined ? item.base : item.price),
        qty: item.qty,
        variants_selected: item.variants.join(', '),
        size_value_ids: (item.size_ids || []).join(',')
    }));

    jQuery.ajax({
        url: qrrs_vars.ajax_url,
        type: 'POST',
        data: {
            action: 'place_qr_order',
            restaurant_id: <?php echo intval( $res_id ); ?>,
            table_id: <?php echo intval( $current_table->id ); ?>,
            order_type: 'dine_in',
            order_source: 'qr',
            customer_name: custName,
            customer_phone: custPhone,
            items: JSON.stringify(processedCart),
            subtotal: sub,
            tax_amount: vatVal,
            service_charge: scVal,
            grand_total: grandTotal,
            security: qrrs_vars.nonce
        },
        success: function(response) {
            if (response.success) {
                closeM();
                document.getElementById('successPopup').style.display = 'flex';

                let timeLeft = 3;
                let timerEl = document.getElementById('timer');
                let countdown = setInterval(function() {
                    timeLeft--;
                    timerEl.innerText = timeLeft;
                    if (timeLeft <= 0) {
                        clearInterval(countdown);
                        window.location.href = "<?php echo esc_url( home_url() ); ?>";
                    }
                }, 1000);
            } else {
                alert('Error: ' + (response.data || 'Unknown error'));
                btn.disabled = false;
                btn.innerText = 'TRY AGAIN';
            }
        },
        error: function() {
            alert('Server Error. Please try again.');
            btn.disabled = false;
            btn.innerText = 'TRY AGAIN';
        }
    });
}

function closeM() {
    document.getElementById('vModal').style.display = 'none';
}

document.addEventListener('click', function(e) {
    const stepBtn = e.target.closest('.qrm-step-btn');
    if (stepBtn) {
        e.stopPropagation();
        updateQty(stepBtn.dataset.id, parseInt(stepBtn.dataset.delta, 10));
        return;
    }

    if (e.target.closest('.qrm-close-modal-btn') || e.target.id === 'vModal') {
        closeM();
        return;
    }

    const card = e.target.closest('.item-card');
    if (card && card.dataset.avail === '1') {
        try {
            const parsed = JSON.parse(card.dataset.item || '{}');
            if (parsed && parsed.id) prepareItem(parsed);
        } catch (err) {}
    }
});

document.getElementById('mobile-order-btn').addEventListener('click', showOrderPreview);

document.querySelectorAll('.cat-item').forEach(el => {
    el.onclick = function() {
        document.querySelectorAll('.cat-item').forEach(c => c.classList.remove('active'));
        this.classList.add('active');
        let cat = this.dataset.cat;
        document.querySelectorAll('.item-card').forEach(c => {
            c.style.display = (cat === 'all' || c.dataset.catId === cat) ? 'flex' : 'none';
        });
    };
});

window.addEventListener('resize', render);
render();
</script>

<?php wp_footer(); ?>
</body>
</html>
