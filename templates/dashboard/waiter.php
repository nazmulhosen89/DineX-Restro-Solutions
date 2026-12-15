<?php
if ( ! defined( 'ABSPATH' ) ) exit;

if ( ! is_user_logged_in() ) {
    wp_redirect( home_url( '/restaurant-login/' ) ); 
    exit;
}

if ( ! current_user_can( 'qr_waiter' ) && ! current_user_can( 'administrator' ) && ! current_user_can( 'manager' ) ) {
    wp_die( 'Access Denied: You do not have permission to view the Waiter Terminal.', 'Permission Error' );
}

wp_enqueue_script( 'qrrs-app-js' );

global $wpdb;

$current_user      = wp_get_current_user();
$table_tables      = $wpdb->prefix . 'qrrs_tables';
$table_orders      = $wpdb->prefix . 'qrrs_orders';
$table_items_db    = $wpdb->prefix . 'qrrs_order_items';
$user_res_id       = get_user_meta( get_current_user_id(), 'restaurant_id', true ) ?: 1;
$current_waiter_id = get_current_user_id();
$current_tab       = isset($_GET['tab']) ? sanitize_text_field($_GET['tab']) : 'terminal';



$wp_timezone = wp_timezone();
$local_now   = new DateTime('now', $wp_timezone);

$local_today_start = $local_now->format('Y-m-d 00:00:00');
$local_today_end   = $local_now->format('Y-m-d 23:59:59');


$stats = $wpdb->get_row($wpdb->prepare("
    SELECT 
        COUNT(id) AS resto_total,
        SUM(CASE WHEN waiter_id = %d AND order_status NOT IN ('completed','cancelled','billing') THEN 1 ELSE 0 END) AS my_total,
        SUM(CASE WHEN waiter_id = %d AND order_status = 'pending' THEN 1 ELSE 0 END) AS my_pending,
        SUM(CASE WHEN order_status = 'processing' THEN 1 ELSE 0 END) AS resto_kitchen,
        SUM(CASE WHEN waiter_id = %d AND order_status = 'ready' THEN 1 ELSE 0 END) AS my_ready,
        SUM(CASE WHEN waiter_id = %d AND order_status = 'served' THEN 1 ELSE 0 END) AS my_served,
        SUM(CASE WHEN waiter_id = %d AND order_status = 'completed' THEN 1 ELSE 0 END) AS my_completed
    FROM $table_orders
    WHERE restaurant_id = %d 
    AND created_at BETWEEN %s AND %s 
", $current_waiter_id, $current_waiter_id, $current_waiter_id, $current_waiter_id, $current_waiter_id, $user_res_id, $local_today_start, $local_today_end));


$tables_data = $wpdb->get_results($wpdb->prepare("
    SELECT t.*, 
        o.order_status, 
        o.id AS active_order_id,
        o.waiter_id,
        o.created_at,
        u.display_name as waiter_name
    FROM $table_tables t
    LEFT JOIN $table_orders o ON t.table_name = o.table_name 
        AND o.restaurant_id = %d 
        AND o.order_status NOT IN ('completed','cancelled')
        AND o.created_at BETWEEN %s AND %s
    LEFT JOIN {$wpdb->prefix}users u ON o.waiter_id = u.ID
    WHERE t.restaurant_id = %d
    GROUP BY t.table_name
    ORDER BY CAST(SUBSTRING_INDEX(t.table_name,' ',-1) AS UNSIGNED) ASC, t.table_name ASC
", $user_res_id, $local_today_start, $local_today_end, $user_res_id));


$where_clause = "AND (o.waiter_id = $current_waiter_id OR o.waiter_id = 0)";
if ( current_user_can('administrator') ) {
    $where_clause = ""; 
}
$active_orders = $wpdb->get_results($wpdb->prepare("
    SELECT o.*, u.display_name as waiter_name
    FROM $table_orders o
    LEFT JOIN {$wpdb->prefix}users u ON o.waiter_id = u.ID
    WHERE o.restaurant_id = %d 
      AND o.order_status NOT IN ('completed','cancelled','billing')
      AND o.created_at BETWEEN %s AND %s
      AND (
          o.waiter_id = %d
          OR o.waiter_id = 0
          OR o.waiter_id IN (
              SELECT ID FROM {$wpdb->base_prefix}users u 
              INNER JOIN {$wpdb->base_prefix}usermeta um ON u.ID = um.user_id 
              WHERE um.meta_key = '{$wpdb->prefix}capabilities' 
              AND (um.meta_value LIKE '%%administrator%%' OR um.meta_value LIKE '%%manager%%')
          )
      )
    ORDER BY o.id DESC
", $user_res_id, $local_today_start, $local_today_end, $current_waiter_id));


if (!$tables_data) $tables_data = [];

$res_table = $wpdb->prefix . 'qrrs_restaurants';
$res_info  = $wpdb->get_row( $wpdb->prepare("SELECT * FROM $res_table WHERE id = %d", $user_res_id) );
$db_tax    = isset($res_info->tax_percent) ? floatval($res_info->tax_percent) : 0;
$db_sc     = isset($res_info->service_charge_percent) ? floatval($res_info->service_charge_percent) : 0;

$item_cols = $wpdb->get_col("SHOW COLUMNS FROM $table_items_db");
$has_item_type = in_array('item_type', $item_cols);
?>

<div id="waiter-terminal-ultra">

    <div id="wt-att-overlay" class="wt-att-overlay" style="display:none;" role="dialog" aria-modal="true" aria-label="Attendance">
        <div class="wt-att-box">
            <div class="wt-att-head">
                <span>Attendance</span>
                <button type="button" id="wt-att-close" class="close-x" aria-label="Close">×</button>
            </div>
            <div class="wt-att-body">
                <?php if ( function_exists( 'qrrs_att_manager_qr_render' ) ) { qrrs_att_manager_qr_render( $user_res_id ); } ?>
                <?php if ( function_exists( 'qrrs_att_scanner_render' ) ) { qrrs_att_scanner_render( $user_res_id ); } ?>
                <?php if ( function_exists( 'qrrs_att_self_render' ) ) { qrrs_att_self_render( $user_res_id ); } ?>
            </div>
        </div>
    </div>

    <div class="ultra-header">
        <div class="h-left">
            <div class="app-icon">W</div>
            <div class="brand-info">
                <h1>Waiter Terminal for <span class="wt-s-01"><?php echo esc_html( function_exists( 'qrrs_restaurant_name' ) ? qrrs_restaurant_name( $user_res_id ) : '' ); ?></span> </h1>
                <div class="live-status"><span class="dot"></span> System Online</div>
            </div>
        </div>
        <div class="h-right">
            <div id="sound-btn" onclick="enableSound()" class="sound-toggle off" title="Click to enable sound">🔇</div>
            <div class="clock" id="live-clock">00:00:00</div>

            <div class="kitchen-user-nav wt-s-02">
                <div class="user-chip-premium" onclick="jQuery('#user-dropdown').toggle();">
                    <div class="u-avatar-premium">
                        <?php echo strtoupper(substr($current_user->display_name, 0, 1)); ?>
                    </div>
                    <div class="u-info-premium">
                        <span class="u-name"><?php echo esc_html($current_user->display_name); ?></span>
                        <small class="u-role">Waiter Staff</small>
                    </div>
                    <span class="u-arrow">▾</span>
                </div>

                <div id="user-dropdown" class="u-drop-premium">
                    <a href="?tab=requisition"><span>INV</span> Requisition</a>
                    <a href="?tab=wastage"><span>WST</span> Wastage</a>
                    <a href="?tab=customers"><span>CRM</span> Customers</a>
                    <a href="?tab=profile"><span>👤</span> Profile Settings</a>
                    <a href="#" id="wt-open-att"><span>🕒</span> Attendance</a>
                    <a href="?tab=terminal"><span>📊</span> My Performance</a>
                    <hr class="wt-s-03">
                    <a href="<?php echo wp_logout_url(home_url('/restaurant-login/')); ?>" class="logout-link">
                        <span>👋</span> Logout
                    </a>
                </div>
            </div>
        </div>
    </div>
<?php if ( $current_tab == 'profile' ): ?>
        <div class="wt-pf-frame">
            <?php 
            $profile_path = QRRS_PATH . 'includes/user/profile.php';
            if ( file_exists( $profile_path ) ) include $profile_path;
            ?>
        </div>
    <?php elseif ( $current_tab == 'customers' ): ?>
        <?php if ( function_exists( 'qrrs_crm_waiter_render' ) ) { qrrs_crm_waiter_render( $user_res_id ); } ?>
    <?php elseif ( $current_tab == 'wastage' ): ?>
        <?php if ( function_exists( 'qrrs_wastage_panel' ) ) { qrrs_wastage_panel( 'waiter' ); } ?>
    <?php elseif ( $current_tab == 'requisition' ): ?>
        <?php
        if ( function_exists( 'qrrs_inventory_render_requisition_panel' ) ) {
            qrrs_inventory_render_requisition_panel( 'waiter' );
        }
        ?>
    <?php else: ?>
    <div class="ultra-stats-grid">
        <div class="u-stat-card"><div class="s-icon">🏢</div><div class="s-info"><span>Resto. Total</span><strong><?php echo intval($stats->resto_total); ?></strong></div></div>
        <div class="u-stat-card mine"><div class="s-icon">👤</div><div class="s-info"><span>My Total</span><strong><?php echo intval($stats->my_total); ?></strong></div></div>
        <div class="u-stat-card mine"><div class="s-icon">⏳</div><div class="s-info"><span>My Pending</span><strong><?php echo intval($stats->my_pending); ?></strong></div></div>
        <div class="u-stat-card"><div class="s-icon">🍳</div><div class="s-info"><span>Resto. Kitchen</span><strong><?php echo intval($stats->resto_kitchen); ?></strong></div></div>
        <div class="u-stat-card mine"><div class="s-icon">🔔</div><div class="s-info"><span>My Ready</span><strong><?php echo intval($stats->my_ready); ?></strong></div></div>
        <div class="u-stat-card mine"><div class="s-icon">🚀</div><div class="s-info"><span>My Served</span><strong><?php echo intval($stats->my_served); ?></strong></div></div>
        <div class="u-stat-card mine"><div class="s-icon">✅</div><div class="s-info"><span>My Done</span><strong><?php echo intval($stats->my_completed); ?></strong></div></div>
    </div>

    <div class="ultra-main-layout">
        
        <aside class="ultra-sidebar">
            <div class="panel-head">
                <h2>Floor Plan</h2>
                <span class="count-badge"><?php echo count($tables_data); ?> Tables</span>
            </div>
            <div class="floor-grid">
                <?php foreach ($tables_data as $table):
                    $is_occupied = !empty($table->active_order_id);
                    $is_inactive = (($table->status ?? '') === 'inactive');
                    $w_id = intval($table->waiter_id);
                    
                    $user_label = "";
                    if ($is_occupied) {
                        if ($w_id === 0) $user_label = "Customer (QR)";
                        else if ($w_id === $current_waiter_id) $user_label = "Me";
                        else $user_label = $table->waiter_name ?: "Other Waiter";
                    }
                ?>
                <div class="floor-table <?php echo $is_inactive ? 'is-inactive' : ($is_occupied ? 'is-busy' : 'is-free'); ?>" <?php echo $is_inactive ? 'style="opacity:.45;"' : ''; ?>
                    <?php if (!$is_occupied && !$is_inactive) echo 'onclick="openPopup(\'new\',null,\''.esc_js($table->table_name).'\')"'; ?>>
                    <div class="table-name"><?php echo esc_html($table->table_name); ?></div>
                        <div class="wt-s-04">🪑 Cap: <?php echo intval($table->capacity); ?></div>

                        <?php if ($is_occupied): ?>
                            <div class="table-status wt-s-05"><?php echo ucfirst($table->order_status); ?></div>
                            <div class="table-user wt-s-06">👤 <?php echo esc_html($user_label); ?></div>
                        <?php else: ?>
                            <div class="table-status"><?php echo $is_inactive ? 'Inactive' : 'Vacant'; ?></div>
                            <div class="add-mark">+</div>
                        <?php endif; ?>
                </div>
                <?php endforeach; ?>
            </div>
        </aside>

        <main class="ultra-content">
            <div class="panel-head">
                <h2>Operational Tasks</h2>
                <button class="add-order-btn" onclick="openPopup('new',null,null)">+ New Service Order</button>
            </div>

            <div class="service-flow-grid">
    <?php 
    $active_exists = false;
    if ( ! empty( $active_orders ) ) :
        foreach ( $active_orders as $order ) :
            
            $order_id = intval($order->id); 
            
            $item_count = $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $table_items_db WHERE order_id = %d", $order_id));
            if ( ! $item_count ) continue;

            $active_exists = true;
            $status    = $order->order_status;
            $is_ready  = ($status === 'ready');
            $can_edit  = ($status === 'pending');
            $can_add   = in_array($status, ['pending', 'processing', 'ready', 'served']);

            $steps     = ['awaiting_verification'=>'Verification', 'pending'=>'Pending', 'processing'=>'Cooking', 'ready'=>'Ready', 'served'=>'Served'];
            $step_keys = array_keys($steps);
            $cur_idx   = array_search($status, $step_keys);
            if ($cur_idx === false) $cur_idx = 0;

            $orig_items = $wpdb->get_results($wpdb->prepare(
                "SELECT item_name, quantity, COALESCE(item_status, 'pending') as item_status 
                FROM $table_items_db 
                WHERE order_id = %d AND (item_type != 'additional' OR item_type IS NULL OR item_type = '')
                ORDER BY id ASC", $order_id
            ));
            $add_items = $wpdb->get_results($wpdb->prepare(
                "SELECT item_name, quantity, COALESCE(item_status, 'pending') as item_status 
                FROM $table_items_db 
                WHERE order_id = %d AND item_type = 'additional'
                ORDER BY id ASC", $order_id
            ));
        ?>
            <div class="task-card <?php echo $is_ready ? 'is-ready-pulse' : ''; ?>">
                <div class="task-header">
                    <span class="task-table">
                        <?php echo esc_html($order->table_name); ?>
                        <?php 
                        $order_time = qrrs_local_ts($order->created_at);
                        $current_local_time = $local_now->getTimestamp(); // Database object timestamp integration
                        if (($current_local_time - $order_time) < 300): 
                        ?>
                            <span class="new-tag-pulse wt-s-07">NEW</span>
                        <?php endif; ?>
                    </span>
                    <div class="wt-s-08">
                        <span class="task-id">#ORD-<?php echo $order_id; ?></span><br>
                        <span class="wt-s-09">👤 <?php echo $order->waiter_id == 0 ? 'Customer (QR)' : esc_html($order->waiter_name); ?></span>
                        <?php $__due = function_exists( 'qrrs_ready_due_ts_by_id' ) ? qrrs_ready_due_ts_by_id( $order_id ) : 0; if ( $__due ) : ?>
                        <br><span class="qrrs-cd" data-due="<?php echo intval( $__due ); ?>" data-now="<?php echo time(); ?>" class="wt-s-10"></span>
                        <?php endif; ?>
                    </div>
                </div>

                <div class="status-bar">
                    <?php foreach ($steps as $k => $label):
                        $idx = array_search($k, $step_keys);
                        $cls = $idx < $cur_idx ? 'done' : ($idx === $cur_idx ? 'active' : '');
                    ?>
                        <div class="sb-step <?php echo $cls; ?>">
                            <div class="sb-dot"></div>
                            <span><?php echo $label; ?></span>
                        </div>
                    <?php endforeach; ?>
                </div>

                <div class="task-items">
                    <?php foreach ($orig_items as $it): 
                        $is_done = in_array($it->item_status, ['ready']);
                    ?>
                        <div class="t-row <?php echo $is_done ? 'item-done' : ''; ?>">
                            <span><?php echo esc_html($it->item_name); ?></span>
                            <div class="wt-s-11">
                                <?php if ($is_done): ?>
                                    <span class="item-done-badge">✓</span>
                                <?php endif; ?>
                                <b>x<?php echo intval($it->quantity); ?></b>
                            </div>
                        </div>
                    <?php endforeach; ?>

                    <?php if (!empty($add_items)): ?>
                        <div class="additional-section">
                            <div class="additional-label">➕ Additional Items</div>
                            <?php foreach ($add_items as $it): 
                                $is_done = in_array($it->item_status, ['ready', 'processing']);
                            ?>
                                <div class="t-row t-row-add <?php echo $is_done ? 'item-done' : ''; ?>">
                                    <span><?php echo esc_html($it->item_name); ?></span>
                                    <div class="wt-s-11">
                                        <?php if ($is_done): ?>
                                            <span class="item-done-badge">✓</span>
                                        <?php endif; ?>
                                        <b>x<?php echo intval($it->quantity); ?></b>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </div>

                <div class="task-footer">
                    <?php if ( $status === 'awaiting_verification' ) : ?>
                        <button class="btn-action wt-s-12" onclick="reviewWaiterQrOrder(<?php echo $order_id; ?>, 'approve')">✓ ACCEPT QR ORDER</button>
                        <button class="btn-sm wt-s-13" onclick="reviewWaiterQrOrder(<?php echo $order_id; ?>, 'cancel')">Cancel</button>
                    <?php elseif ( $status === 'pending' ) : ?>
                        <button class="btn-edit-order wt-s-14" 
                           
                            onclick="handleEditClick(<?php echo $order_id; ?>, '<?php echo esc_js($order->table_name); ?>', '<?php echo $status; ?>', <?php echo $order->waiter_id; ?>)">
                            ✏️ Edit Order
                        </button>
                        <div class="pending-status-notice wt-s-15">⏳ Waiting for Kitchen...</div>
                    
                    <?php elseif ($status === 'processing'): ?>
                        <div class="kitchen-loader wt-s-16">👨‍🍳 Cooking in progress...</div>
                    
                    <?php elseif ($status === 'ready'): ?>
                        <button class="btn-action deliver pulse-btn" onclick="changeStatus(<?php echo $order_id; ?>, 'served')">🚀 SERVED NOW</button>
                    
                    <?php elseif ($status === 'served'): ?>
                        <button class="btn-action billing-btn" onclick="changeStatus(<?php echo $order_id; ?>, 'billing')">🧾 CLOSE ORDER → BILLING</button>
                    <?php endif; ?>

                    <?php if ( $status !== 'pending' && $can_add ) : ?>
                        <button class="btn-sm btn-add-item" 
                            onclick="openPopup('add', <?php echo $order_id; ?>, '<?php echo esc_js($order->table_name); ?>')">
                            ➕ Add Items
                        </button>
                    <?php endif; ?>
                </div>
            </div>
        <?php 
        endforeach; 
    endif;

    if ( ! $active_exists ) echo '<div class="empty-state">No orders available.</div>'; 
    ?>
</div>
        </main>
        <?php endif; ?>
    </div>


    <div id="order-popup" class="ultra-modal" style="display:none;">
        <div class="modal-box order-modal-box">

            <div id="popup-step-1" style="display:none;">
                <div class="modal-header-minimal">
                    <h3>Select a Table</h3>
                    <button onclick="closePopup()" class="close-x">&times;</button>
                </div>
                <div class="v-table-grid-premium">
                    <?php
                    if (!empty($tables_data)) :
                        foreach ($tables_data as $t):
                            $is_occupied = !empty($t->active_order_id);
                            $is_inactive = (($t->status ?? '') === 'inactive');
                            
                            $box_class = $is_occupied ? 'v-table-box occupied-table' : 'v-table-box vacant-table';
                            $onclick_attr = (!$is_occupied && !$is_inactive) ? 'onclick="selectTable(\''.esc_js($t->table_name).'\')"' : '';
                            $style_attr = ($is_occupied || $is_inactive) ? 'style="opacity: 0.55; cursor: not-allowed; border: 1px dashed #ef4444;"' : 'style="cursor: pointer;"';
                    ?>
                    <div class="<?php echo $box_class; ?>" <?php echo $style_attr; ?> <?php echo $onclick_attr; ?>>
                        <div class="wt-s-17">🪑</div>
                        <strong><?php echo esc_html($t->table_name); ?></strong><?php if ($is_inactive) echo ' <small class="wt-s-18">(Inactive)</small>'; ?>
                        <span class="wt-s-19">Capacity: <?php echo intval($t->capacity); ?></span>
                        
                        <?php if ($is_occupied): ?>
                            <span class="wt-s-20">Occupied</span>
                        <?php else: ?>
                            <span class="wt-s-21">Available</span>
                        <?php endif; ?>
                    </div>
                    <?php 
                        endforeach;
                    else:
                        echo '<div class="wt-s-22">No tables found right now.</div>';
                    endif; 
                    ?>
                </div>
            </div>

            <div id="popup-step-2" style="display:none;height:100%;">
                <div class="order-interface">
                    <div class="order-topbar">
                        <div class="wt-s-23">
                            <button id="topbar-back-btn" onclick="goBackToStep1()" class="back-btn" style="display:none;">← Change Table</button>
                            <div class="table-pill" id="topbar-pill">Table: --</div>
                            <span id="topbar-mode-badge" class="mode-badge"></span>
                        </div>
                        <button onclick="closePopup()" class="close-x">&times;</button>
                    </div>
                    <div class="menu-layout">
                        <div class="cat-sidebar" id="cat-sidebar">
                            <div class="cat-item-w active" onclick="filterCat('all',this)">
                                <div class="wt-s-24">🏠</div><h4>ALL</h4>
                            </div>
                        </div>
                        <div class="items-area">
                            <div class="item-grid-w" id="waiter-menu-list">
                                <div class="wt-s-25">Loading Menu...</div>
                            </div>
                        </div>
                        <div class="cart-sidebar">
                            <div class="cart-title" id="cart-title">Order Details</div>
                            <div class="cart-list-w" id="waiter-cart-items">
                                <div class="wt-s-26">Your cart is empty</div>
                            </div>
                            <div class="cart-summary-w" id="waiter-cart-summary"></div>
                        </div>
                    </div>
                </div>
            </div>

        </div>
    </div>

    <div id="variant-modal" class="v-modal-overlay" style="display:none;">
        <div class="v-modal-box" id="variant-modal-body"></div>
    </div>

    <div id="wt-toast" class="wt-toast"></div>

</div>


<div id="qr-claim-modal" class="ultra-modal" style="display:none; z-index: 999999;">
    <div class="modal-box claim-modal-box">
        <div class="claim-icon-wrapper">
            <span class="material-icons-outlined">qr_code_scanner</span>
            <div class="claim-badge">?</div>
        </div>
        <h2>QR Order Ownership</h2>
        <p>This is a <strong>Customer QR Order</strong>. To edit or modify this, you must take responsibility for this table.</p>
        <div class="claim-info-note">
            <span class="material-icons-outlined">info</span>
            This order will be recorded under your name.
        </div>
        <div class="claim-actions">
            <button id="confirm-claim-btn" class="btn-confirm-claim">Yes, Claim & Edit</button>
            <button onclick="closeClaimModal()" class="btn-cancel-claim">Not Now</button>
        </div>
    </div>
</div>


<script>
(function($){
    const TAX_RATE = <?php echo floatval($db_tax); ?>;
    const SC_RATE  = <?php echo floatval($db_sc); ?>;
    const RES_ID   = <?php echo intval($user_res_id); ?>;

    let cart          = [];
    let existingItems = [];
    let allItems      = [];
    let allCategories = [];
    let currentMode      = 'new';
    let currentOrderId   = null;
    let currentTableName = '';
    let autoRefreshTimer;
    
    let lastOrderStatuses = {};

    function syncCurrentStatuses() {
        $('.task-card').each(function(){
            let id = $(this).find('.task-id').text().trim();
            let status = $(this).find('.sb-step.active span').text().trim();
            lastOrderStatuses[id] = status;
        });
    }
    syncCurrentStatuses();

    var _audioCtx = null;
    var _soundEnabled = (localStorage.getItem('wt_sound') === '1');

    (function(){
        var btn = document.getElementById('sound-btn');
        if (!btn) return;
        if (_soundEnabled) { btn.textContent = '🔔'; btn.className = 'sound-toggle on'; }
        else               { btn.textContent = '🔇'; btn.className = 'sound-toggle off'; }
    })();

    window.enableSound = function() {
        try {
            if (!_audioCtx) _audioCtx = new (window.AudioContext || window.webkitAudioContext)();
            _soundEnabled = !_soundEnabled;
            localStorage.setItem('wt_sound', _soundEnabled ? '1' : '0');
            var btn = document.getElementById('sound-btn');
            if (_soundEnabled) {
                btn.textContent = '🔔'; btn.className = 'sound-toggle on';
                _playBeeps([880], 'sine', 0.3);
                showToast('🔔 Sound enabled!', 'success');
            } else {
                btn.textContent = '🔇'; btn.className = 'sound-toggle off';
                showToast('🔇 Sound disabled', 'info');
            }
        } catch(e) { showToast('Sound not supported', 'error'); }
    };

    function _playBeeps(freqs, type, dur) {
        if (!_soundEnabled || !_audioCtx) return;
        if (_audioCtx.state === 'suspended') _audioCtx.resume();
        freqs.forEach(function(freq, i) {
            var osc  = _audioCtx.createOscillator();
            var gain = _audioCtx.createGain();
            osc.connect(gain); gain.connect(_audioCtx.destination);
            osc.type = type;
            var t = _audioCtx.currentTime + i * (dur + 0.06);
            osc.frequency.setValueAtTime(freq, t);
            gain.gain.setValueAtTime(0, t);
            gain.gain.linearRampToValueAtTime(0.35, t + 0.02);
            gain.gain.exponentialRampToValueAtTime(0.001, t + dur);
            osc.start(t); osc.stop(t + dur);
        });
    }

    function playNotificationSound() { _playBeeps([880, 1100], 'sine', 0.45); }
    function playQRSound() { _playBeeps([660, 660, 880], 'square', 0.2); }

    function checkUpdates() {
        if (!$('#order-popup').is(':hidden') || !$('#variant-modal').is(':hidden') || $('.v-modal-overlay').is(':visible')) return;

        $.ajax({
            url: window.location.href,
            type: 'GET',
            cache: false,
            success: function(data) {
                let $html = $(data);
                let $newTasks = $html.find('.service-flow-grid');
                let currentOrderIds = [];
                let hasReadyStatusChange = false; 
                let hasOtherStatusChange = false;
                let newStatuses = {};

                $newTasks.find('.task-card').each(function(){
                    let id = $(this).find('.task-id').text().trim();
                    let status = $(this).find('.sb-step.active span').text().trim().toLowerCase();
                    
                    currentOrderIds.push(id);
                    newStatuses[id] = status;

                    if (lastOrderStatuses[id] && lastOrderStatuses[id] !== status) {
                        if (status === 'ready') {
                            hasReadyStatusChange = true;
                        } else {
                            hasOtherStatusChange = true;
                        }
                    }
                });

                let hasNewOrder = currentOrderIds.some(id => !lastOrderStatuses.hasOwnProperty(id));

                if (hasNewOrder) {
                    playQRSound(); 
                    showToast("🛎️ New Order Received!", "success");
                    setTimeout(() => { location.reload(); }, 2000);
                } 
                else if (hasReadyStatusChange) {
                    playNotificationSound(); 
                    showToast("✅ Order is READY to serve!", "success");
                    setTimeout(() => { location.reload(); }, 2500);
                }
                else if (hasOtherStatusChange) {
                    showToast("🔄 Order Status Updated", "info");
                    setTimeout(() => { location.reload(); }, 2000);
                }

                lastOrderStatuses = newStatuses;
            }
        });
    }
    setInterval(checkUpdates, 15000);

    function showToast(msg, type) {
        var t = document.getElementById('wt-toast');
        t.textContent = msg;
        t.className = 'wt-toast ' + (type||'success') + ' show';
        setTimeout(function(){ t.classList.remove('show'); }, 3000);
    }

    setInterval(function(){
        var el = document.getElementById('live-clock');
        if (el) el.innerText = new Date().toLocaleTimeString();
    }, 1000);

    function startRefresh() {
        autoRefreshTimer = setInterval(function(){
            if ($('#order-popup').is(':hidden') && $('#variant-modal').is(':hidden') && $('.v-modal-overlay').is(':hidden'))
                location.reload();
        }, 60000); 
    }
    function stopRefresh() { clearInterval(autoRefreshTimer); }
    startRefresh();

    /* =================== FIXED OPEN POPUP LOGIC =================== */
    window.openPopup = function(mode, orderId, tableName, currentStatus) {
        stopRefresh();
        currentMode      = mode;
        currentOrderId   = orderId   || null;
        currentTableName = tableName || '';
        cart = [];

        if(mode === 'edit' && currentStatus !== 'pending') {
            showToast('Cannot edit order once cooking starts!', 'error');
            return;
        }
        
        if (mode === 'new' && !tableName) {
            let vacantGridHtml = '';
            let foundVacant = false;

            $('.floor-grid .floor-table').each(function(){
                let $tableEl = $(this);
                if ($tableEl.hasClass('is-free')) {
                    foundVacant = true;
                    let name = $tableEl.find('.table-name').text().trim();
                    let cap  = $tableEl.find('div:nth-child(2)').text().replace('🪑', '').trim();
                    
                    vacantGridHtml += `
                    <div class="v-table-box" onclick="selectTable('${name}')">
                        <div class="wt-s-17">🪑</div>
                        <strong>${name}</strong>
                        <span class="wt-s-19">${cap}</span>
                    </div>`;
                }
            });

            if (!foundVacant) {
                vacantGridHtml = '<div class="wt-s-22">No vacant tables right now.</div>';
            }

            $('#popup-step-1 .v-table-grid-premium').html(vacantGridHtml);
            $('#popup-step-1').show();
            $('#popup-step-2').hide();
        } else {
            $('#popup-step-1').hide();
            setupStep2();
        }
        $('#order-popup').fadeIn('fast');
        if (allItems.length === 0) loadMenu(afterMenuLoaded);
        else afterMenuLoaded();
    };
    /* ============================================================== */

    function setupStep2() {
        var pill    = document.getElementById('topbar-pill');
        var badge   = document.getElementById('topbar-mode-badge');
        var backBtn = document.getElementById('topbar-back-btn');

        pill.textContent = 'Table: ' + currentTableName;
        document.getElementById('cart-title').textContent =
            currentMode === 'edit' ? 'Edit Order' :
            currentMode === 'add'  ? '➕ Additional Items' : 'Order Details';

        if (currentMode === 'new') {
            pill.style.background = 'var(--primary)';
            badge.textContent = ''; badge.className = 'mode-badge';
            backBtn.style.display = 'none';
        } else if (currentMode === 'edit') {
            pill.style.background = '#f59e0b';
            badge.textContent = '✏️ Editing #ORD-' + currentOrderId;
            badge.className = 'mode-badge edit';
            backBtn.style.display = 'none';
        } else {
            pill.style.background = '#8b5cf6';
            badge.textContent = '➕ Adding to #ORD-' + currentOrderId;
            badge.className = 'mode-badge add';
            backBtn.style.display = 'none';
        }
        $('#popup-step-2').show();

        if (currentMode === 'edit') {
            $.post(qrrs_vars.ajax_url, {
                action: 'qrrs_get_order_for_edit',
                order_id: currentOrderId,
                security: qrrs_vars.nonce
            }, function(res) {
                if (res.success) { cart = res.data; renderMenuItems(allItems); renderCart(); }
            });
        }

        if (currentMode === 'add') {
            existingItems = [];
            $.post(qrrs_vars.ajax_url, {
                action: 'qrrs_get_all_order_items',
                order_id: currentOrderId,
                security: qrrs_vars.nonce
            }, function(res) {
                if (res.success) { existingItems = res.data; renderCart(); }
            });
        }
    }

    window.selectTable = function(name) {
        currentTableName = name;
        $('#popup-step-1').hide();
        setupStep2();
        renderMenuItems(allItems);
    };
    window.goBackToStep1 = function() { $('#popup-step-2').hide(); $('#popup-step-1').show(); };
    window.closePopup = function() {
        $('#order-popup').fadeOut('fast');
        cart = []; renderCart(); startRefresh();
    };

    function loadMenu(cb) {
        $('#waiter-menu-list').html('<div class="wt-s-25">Loading...</div>');
        $.post(qrrs_vars.ajax_url, {
            action:'qrrs_get_waiter_menu', restaurant_id:RES_ID, security:qrrs_vars.qr_nonce
        }, function(res) {
            if (res.success) {
                allCategories = res.data.categories || [];
                allItems      = res.data.items      || [];
                if (cb) cb(); else renderMenuItems(allItems);
            } else {
                $('#waiter-menu-list').html('<div class="wt-s-27">'+res.data+'</div>');
            }
        });
    }
    function afterMenuLoaded() {
        renderCategorySidebar(allCategories);
        if (currentMode !== 'edit') renderMenuItems(allItems);
    }

    function renderCategorySidebar(cats) {
        var placeholderCategory = <?php echo wp_json_encode( QRRS_URL . 'assets/images/placeholder-category.svg' ); ?>;
        var html = '<div class="cat-item-w active" onclick="filterCat(\'all\',this)"><div class="wt-s-24">🏠</div><h4>ALL</h4></div>';
        cats.forEach(function(c){
            var name = c.category_name || c.name || '';
            var img  = c.image_url || c.image || '';
            html += '<div class="cat-item-w" onclick="filterCat(\''+c.id+'\',this)">'
                  + (img ? '<img src="'+img+'" class="cat-icon-w" onerror="this.src=\''+placeholderCategory+'\'">' : '<div class="wt-s-24">🍽️</div>')
                  + '<h4>'+name+'</h4></div>';
        });
        $('#cat-sidebar').html(html);
    }
    window.filterCat = function(catId, el) {
        $('.cat-item-w').removeClass('active'); $(el).addClass('active');
        renderMenuItems(catId==='all' ? allItems : allItems.filter(function(i){ return String(i.category_id)===String(catId); }));
    };

    function renderMenuItems(items) {
        window._menuItems = items;
        if (!items||!items.length) {
            $('#waiter-menu-list').html('<div class="wt-s-22">No items.</div>');
            return;
        }
        var html = '';
        items.forEach(function(item, idx){
            var inCart = cart.find(function(x){ return x.id==item.id; });
            var qty    = inCart ? inCart.qty : 0;
            var img    = item.image_url || '';
            html += '<div class="item-card-w '+(qty>0?'selected':'')+'" id="wcard-'+item.id+'" onclick="prepareItem('+idx+')">'
                  +   '<div class="item-qty-badge-w wt-s-28" id="wbadge-'+item.id+'">' + qty + '</div>'
                  +   (img ? '<img src="'+img+'" class="item-img-w wt-s-29" onerror="this.outerHTML=\'<div class=item-img-w>🍽️</div>\'">' : '<div class="item-img-w">🍽️</div>')
                  +   '<div class="item-body-w"><h4>'+(item.item_name||'Item')+'</h4>'
                  +   '<div class="item-bottom-w">'
                  +     (item.offer ? '<span class="wt-s-30"><span class="wt-s-31">৳'+parseFloat(item.price).toFixed(2)+'</span><span class="item-price-w wt-s-32">৳'+offerPrice(item,parseFloat(item.price)).toFixed(2)+'</span><span class="wt-s-33">'+String(item.offer.name||'Offer').replace(/</g,'&lt;')+'</span></span>' : '<span class="item-price-w">৳'+parseFloat(item.price).toFixed(2)+'</span>'+(item.offer_names||[]).filter(function(n){ return !(item.offer && n === item.offer.name); }).map(function(n){ return ' <span class="wt-s-33">'+String(n).replace(/</g,'&lt;')+'</span>'; }).join('')+((item.variant_offers&&item.variant_offers.length)?' <span class="wt-s-33">'+String(item.variant_offers[0].name||'Offer').replace(/</g,'&lt;')+'</span>':''))
                  +     '<div class="item-ctrl-w wt-s-28" id="wctrl-'+item.id+'" onclick="event.stopPropagation();">'
                  +       '<button class="qty-btn-w" onclick="changeQty('+item.id+',-1);event.stopPropagation();">−</button>'
                  +       '<span class="qty-num-w" id="wqnum-'+item.id+'">'+qty+'</span>'
                  +       '<button class="qty-btn-w" onclick="prepareItem('+idx+');event.stopPropagation();">+</button>'
                  +     '</div>'
                  +   '</div></div></div>';
        });
        $('#waiter-menu-list').html(html);
    }

    var waiterOptionCache = {};
    var waiterPending = null;

    function wEsc(t){ return String(t).replace(/[&<>"']/g, function(c){ return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]; }); }

    function wFetchOptions(itemId) {
        if (waiterOptionCache[itemId]) return Promise.resolve(waiterOptionCache[itemId]);
        var body = new URLSearchParams({ action:'qrrs_get_item_options', restaurant_id: RES_ID, item_id: itemId });
        return fetch(qrrs_vars.ajax_url, { method:'POST', body: body })
            .then(function(r){ return r.json(); })
            .then(function(j){
                var g = (j && j.success && j.data && j.data.groups) ? j.data.groups : [];
                waiterOptionCache[itemId] = g; return g;
            })
            .catch(function(){ return []; });
    }

    window.prepareItem = function(idx) {
        var item = window._menuItems[idx]; if (!item) return;
        waiterPending = { idx: idx, item: item };
        var rawVar = item.variants || '', variants = [];
        try { if (typeof rawVar==='string'&&rawVar.trim()&&rawVar!=='[]') variants=JSON.parse(rawVar); else if (Array.isArray(rawVar)) variants=rawVar; } catch(e){}
        wFetchOptions(item.id).then(function(groups){
            if (groups.length === 0 && variants.length === 0) { addToCart(item, [], [], [], parseFloat(item.price)); return; }
            renderWaiterModal(item, groups, variants);
        });
    };

    function renderWaiterModal(item, groups, legacy) {
        var html = '<h3 class="wt-s-34">'+wEsc(item.item_name)+'</h3>';
        groups.forEach(function(g){
            html += '<p class="wt-s-35">'+wEsc(g.name)+(g.type==='size'&&g.required?' <span class="wt-s-32">*</span>':'')+'</p>';
            if (g.type === 'size') {
                if (!g.required) {
                    html += '<label class="wt-s-36"><input type="radio" name="wsize_'+g.id+'" value="0" checked data-price="0" data-name=""><span>None</span></label>';
                }
                g.values.forEach(function(v){
                    html += '<label class="wt-s-37"><input type="radio" class="w_size_rb" name="wsize_'+g.id+'" value="'+v.id+'" data-price="'+v.price+'" data-name="'+wEsc(v.name)+'"><span class="wt-s-38">'+wEsc(v.name)+'</span><span class="wt-s-39">'+(function(){ var op = pickOffer(item, [v.id], parseFloat(v.price)); var offp = offerPrice({ offer: op }, parseFloat(v.price)); return (op && offp < parseFloat(v.price)) ? '<span class="wt-s-40">'+Number(v.price).toFixed(2)+'৳</span><span class="wt-s-41">'+offp.toFixed(2)+'৳</span>' : '<span class="wt-s-42">'+Number(v.price).toFixed(2)+'৳</span>'; })()+'</span></label>';
                });
            } else {
                g.values.forEach(function(v){
                    html += '<label class="wt-s-43"><input type="checkbox" class="v_opt_cb wt-s-44" value="'+wEsc(v.name)+'" data-price="'+v.price+'" data-name="'+wEsc(v.name)+'"><span class="wt-s-38">'+wEsc(v.name)+'</span><span class="wt-s-45">+'+Number(v.price).toFixed(2)+'৳</span></label>';
                });
            }
        });
        if (legacy.length) {
            html += '<p class="wt-s-35">Extras</p>';
            legacy.forEach(function(v){
                html += '<label class="wt-s-43"><input type="checkbox" class="v_opt_cb wt-s-44" value="'+wEsc(v)+'" data-price="0" data-name="'+wEsc(v)+'"><span class="wt-s-38">'+wEsc(v)+'</span></label>';
            });
        }
        html += '<p id="w_vtotal" class="wt-s-46"></p>';
        html += '<button onclick="confirmVariant()" class="wt-s-47">Add to Order</button>';
        html += '<button onclick="closeVariant()" class="wt-s-48">Maybe later</button>';
        $('#variant-modal-body').html(html);
        $('#variant-modal').show();
        document.querySelectorAll('#variant-modal-body input').forEach(function(el){ el.addEventListener('change', wUpdateTotal); });
        wUpdateTotal();
    }

    function wSelection() {
        var item = waiterPending.item, groups = waiterOptionCache[item.id] || [];
        var requiredSize = groups.filter(function(g){ return g.type==='size' && g.required; }).length;
        var price = requiredSize > 0 ? 0 : parseFloat(item.price);
        var sizeIds = [], sizeNames = [], addons = [];
        document.querySelectorAll('input[type="radio"]:checked').forEach(function(rb){
            if (rb.value === '0') return;
            sizeIds.push(rb.value); sizeNames.push(rb.dataset.name); price += parseFloat(rb.dataset.price || 0);
        });
        document.querySelectorAll('.v_opt_cb:checked').forEach(function(cb){
            addons.push(cb.dataset.name || cb.value); price += parseFloat(cb.dataset.price || 0);
        });
        return { sizeIds: sizeIds, sizeNames: sizeNames, addons: addons, price: price };
    }

    function wUpdateTotal() {
        var el = document.getElementById('w_vtotal'); if (!el || !waiterPending) return;
        var sel = wSelection();
        var off = pickOffer(waiterPending.item, sel.sizeIds, sel.price);
        var offPrice = offerPrice({ offer: off }, sel.price);
        if (off && offPrice < sel.price) {
            el.innerHTML = '<span class="wt-s-49">' + sel.price.toFixed(2) + '৳</span>'
                + '<span class="wt-s-50">' + offPrice.toFixed(2) + '৳</span>';
        } else {
            el.textContent = 'Total: ' + sel.price.toFixed(2) + '৳';
        }
    }

    window.confirmVariant = function() {
        if (!waiterPending) return;
        var item = waiterPending.item, groups = waiterOptionCache[item.id] || [];
        for (var i=0;i<groups.length;i++) {
            var g = groups[i];
            if (g.type==='size' && g.required && !document.querySelector('input[name="wsize_'+g.id+'"]:checked')) {
                alert('Please choose: ' + g.name); return;
            }
        }
        var sel = wSelection();
        addToCart(item, sel.addons, sel.sizeIds, sel.sizeNames, sel.price);
        closeVariant();
    };

    window.closeVariant = function() { $('#variant-modal').hide(); };

    // The offer for this line: the whole-item offer, or a variant offer when the chosen size matches it
    function pickOffer(item, sizeIds, base) {
        var best = item.offer || null;
        function disc(o, p) { if (!o) return 0; return o.type === 'percent' ? p * o.amount / 100 : Math.min(o.amount, p); }
        var bestD = disc(best, base);
        (item.variant_offers || []).forEach(function (vo) {
            var hit = (sizeIds || []).some(function (id) { return vo.ids.indexOf(parseInt(id, 10)) !== -1; });
            if (!hit) return;
            var d = disc(vo, base);
            if (d > bestD) { bestD = d; best = vo; }
        });
        return best;
    }

    function offerPrice(item, p, qty) {
        var o = item && item.offer;
        if (!o) return p;
        var q = qty || 1;
        if (o.type === 'buyget') return p;
        if (o.type === 'percent') return Math.max(0, Math.round(p * (1 - o.amount / 100) * 100) / 100);
        return Math.max(0, Math.round((p - o.amount) * 100) / 100);
    }

    function addToCart(item, variants, sizeIds, sizeNames, unitPrice) {
        sizeIds = sizeIds || []; sizeNames = sizeNames || [];
        var base = (unitPrice === undefined || unitPrice === null) ? parseFloat(item.price) : unitPrice;
        var offerObj = pickOffer(item, sizeIds, base);
        var price = offerPrice({ offer: offerObj }, base, 1);
        var label = sizeNames.join(' + ');
        var key = item.id + '|' + sizeIds.join(',') + '|' + variants.join(',');
        var ex = cart.find(function(x){ return x.key===key; });
        if (ex) ex.qty++;
        else cart.push({key:key, id:item.id, name:item.item_name + (label ? ' ('+label+')' : ''), price:price, base:base, offer:offerObj || null, buyget:item.buyget || null, variants:variants, size_ids:sizeIds, qty:1, tax_free:parseInt(item.is_tax_free||0)});
        syncUI(item.id); renderCart();
    }
    // Grid "−": removes one from the most recently added line of this item
    window.changeQty = function(id, delta) {
        if (delta >= 0) return;
        var idxs = []; cart.forEach(function(x, i){ if (x.id == id && !x.auto_free) idxs.push(i); });
        if (!idxs.length) return;
        changeLine(idxs[idxs.length - 1], -1);
    };

    // Cart row buttons: change exactly this line
    window.changeLine = function(index, delta) {
        var it = cart[index]; if (!it || it.auto_free) return;
        var itemId = it.id;
        it.qty += delta;
        if (it.base !== undefined) { it.price = offerPrice({ offer: it.offer }, it.base, it.qty); }
        if (it.qty <= 0) cart.splice(index, 1);
        syncUI(itemId); renderCart();
    };

    function syncUI(id) {
        var qty=cart.reduce(function(sum,x){ return (x.id==id && !x.auto_free) ? sum+x.qty : sum; },0);
        var badge=document.getElementById('wbadge-'+id), ctrl=document.getElementById('wctrl-'+id),
            qnum=document.getElementById('wqnum-'+id), card=document.getElementById('wcard-'+id);
        if (badge){badge.innerText=qty;badge.style.display=qty>0?'flex':'none';}
        if (ctrl) ctrl.style.display=qty>0?'flex':'none';
        if (qnum) qnum.innerText=qty;
        if (card) qty>0?card.classList.add('selected'):card.classList.remove('selected');
    }

    // Buy X get Y: the free units are separate cart lines at price 0, kept in step with the paid lines
    function syncFree() {
        cart = cart.filter(function (x) { return !x.auto_free; });
        var extra = [];
        cart.forEach(function (x) {
            if (!x.buyget || !x.buyget.amount || !x.buyget.get_qty) return;
            var n = Math.floor(x.qty / x.buyget.amount) * x.buyget.get_qty;
            if (n <= 0) return;
            extra.push({ key: 'free|' + x.key, id: x.buyget.free_item_id, name: 'Free: ' + x.buyget.free_name + ' (' + x.buyget.name + ')',
                         price: 0, base: 0, qty: n, variants: [], offer: null, buyget: null, auto_free: true, size_ids: [] });
        });
        cart = cart.concat(extra);
    }

    function renderCart() {
        syncFree();
        if (!cart.length) {
            $('#waiter-cart-items').html('<div class="wt-s-26">Your cart is empty</div>');
            $('#waiter-cart-summary').html(''); return;
        }
        var html='', sub=0, taxable=0;
        cart.forEach(function(i, idx){
            var total=i.price*i.qty; sub+=total;
            if (!i.tax_free) taxable+=total;
            html+='<div class="cart-row-w"><div><div class="cr-name">'+i.name+'</div>'
                + '<div class="cr-sub">'+i.qty+' x ৳'+i.price.toFixed(2)+(i.variants.length?'<br>['+i.variants.join(', ')+']':'')+'</div></div>'
                + '<div class="wt-s-51"><div class="cr-total">৳'+total.toFixed(2)+'</div>'
                + '<div class="wt-s-52">'
                + '<button onclick="changeLine('+idx+',-1)" class="wt-s-53">−</button>'
                + '<button onclick="changeLine('+idx+',1)" class="wt-s-53">+</button>'
                + '</div></div></div>';
        });
        $('#waiter-cart-items').html(html);

        if (currentMode === 'add') {
            var existingHtml = '';
            if (existingItems && existingItems.length) {
                existingHtml += '<div class="wt-s-54">📋 Existing Items</div>';
                existingItems.forEach(function(i){
                    var isAdd = (i.item_type === 'additional');
                    existingHtml += '<div class="cart-row-w wt-s-55">'
                        + '<div><div class="cr-name wt-s-56">'+i.name+(isAdd?' <small>[+]</small>':'')+'</div>'
                        + '<div class="cr-sub">'+i.qty+' x ৳'+parseFloat(i.price).toFixed(2)+'</div></div>'
                        + '<div class="cr-total">৳'+(i.price*i.qty).toFixed(2)+'</div></div>';
                });
                existingHtml += '<div class="wt-s-57"></div>'
                            + '<div class="wt-s-58">➕ New Items</div>';
            }

            $('#waiter-cart-items').html(existingHtml + html);

            var taxable_new = 0;
            cart.forEach(function(i){ if(!i.tax_free) taxable_new += i.price*i.qty; });
            var addVat   = taxable_new * (TAX_RATE / 100);
            var addSc    = sub * (SC_RATE / 100);
            var addGrand = sub + addVat + addSc;

            $('#waiter-cart-summary').html(
                '<div class="sum-row"><span>New Items Subtotal</span><span>৳'+sub.toFixed(2)+'</span></div>'
            + '<div class="sum-row"><span>VAT ('+TAX_RATE+'%)</span><span>৳'+addVat.toFixed(2)+'</span></div>'
            + '<div class="sum-row"><span>S. Charge ('+SC_RATE+'%)</span><span>৳'+addSc.toFixed(2)+'</span></div>'
            + '<div class="sum-total"><span>Total to Add</span><span>৳'+addGrand.toFixed(2)+'</span></div>'
            + '<button class="place-order-btn wt-s-59" onclick="submitOrder('+addGrand+','+sub+','+addVat+','+addSc+')">ADD TO ORDER ➕</button>'
            );
            return;
        }

        var vat=taxable*(TAX_RATE/100), sc=sub*(SC_RATE/100), grand=sub+vat+sc;
        var btnLabel = currentMode==='edit' ? 'SAVE CHANGES' : 'PLACE ORDER';
        var btnColor = currentMode==='edit' ? '#f59e0b'       : 'var(--primary)';
        $('#waiter-cart-summary').html(
            '<div class="sum-row"><span>Subtotal</span><span>৳'+sub.toFixed(2)+'</span></div>'
          + '<div class="sum-row"><span>VAT ('+TAX_RATE+'%)</span><span>৳'+vat.toFixed(2)+'</span></div>'
          + '<div class="sum-row"><span>S. Charge ('+SC_RATE+'%)</span><span>৳'+sc.toFixed(2)+'</span></div>'
          + '<div class="sum-total"><span>Total</span><span>৳'+grand.toFixed(2)+'</span></div>'
          + '<button class="place-order-btn wt-s-60" onclick="showConfirm('+grand+','+sub+','+vat+','+sc+')">'+btnLabel+'</button>'
        );
    }

    window.showConfirm = function(grand, sub, vat, sc) {
        if (!cart.length) return;
        var label = currentMode==='edit' ? 'Save Changes' : 'Confirm Order';
        var itemsHtml='';
        cart.forEach(function(i){ itemsHtml+='<div class="wt-s-61"><span>'+i.qty+'x '+i.name+'</span><span class="wt-s-62">৳'+(i.price*i.qty).toFixed(2)+'</span></div>'; });
        var html='<h3 class="wt-s-63">'+label+'</h3>'
               + '<div class="wt-s-64">'+itemsHtml+'</div>'
               + '<div class="wt-s-65">'
               + '<div class="wt-s-66"><span>Subtotal:</span><span>৳'+sub.toFixed(2)+'</span></div>'
               + '<div class="wt-s-66"><span>Tax & Charges:</span><span>৳'+(vat+sc).toFixed(2)+'</span></div>'
               + '<div class="wt-s-67"><span>Grand Total:</span><span>৳'+grand.toFixed(2)+'</span></div>'
               + '</div>'
               + '<div class="wt-s-68"><div class="wt-s-69">Customer (optional, saved to CRM if mobile is given)</div><input id="wc_name" type="text" maxlength="100" placeholder="Customer name" class="wt-s-70"><input id="wc_phone" type="tel" maxlength="20" placeholder="Mobile number (01XXXXXXXXX)" class="wt-s-70"></div>'
               + '<button id="finalBtn" onclick="submitOrder('+grand+','+sub+','+vat+','+sc+')" class="wt-s-71">CONFIRM</button>'
               + '<button onclick="closeVariant()" class="wt-s-48">Cancel</button>';
        $('#variant-modal-body').html(html);
        $('#variant-modal').show();
    };

    window.submitOrder = function(grand, sub, vat, sc) {
        if (!cart.length) { showToast('Cart is empty!','error'); return; }
        var btn = document.getElementById('finalBtn') || document.querySelector('#waiter-cart-summary .place-order-btn');
        if (btn) { btn.disabled=true; btn.textContent='Sending...'; }
        
        var processed = cart.map(function(i){ return {id:i.id,name:i.name,price:(i.base!==undefined?i.base:i.price),qty:i.qty,variants_selected:i.variants.join(', '),size_value_ids:(i.size_ids||[]).join(','),auto_free:i.auto_free?1:0}; });

        // ✨ LOCAL DEVICE TIME GENERATOR (MySQL Format: YYYY-MM-DD HH:MM:SS)
        var now = new Date();
        var offset = now.getTimezoneOffset() * 60000; 
        var localISODate = new Date(now.getTime() - offset).toISOString();
        var localDeviceTime = localISODate.slice(0, 19).replace('T', ' '); // Output hobe exact local time string

        $.post(qrrs_vars.ajax_url, {
            action:'qrrs_submit_waiter_order', security:qrrs_vars.nonce,
            order_mode:currentMode, order_id:currentOrderId||0,
            table_name:currentTableName, restaurant_id:RES_ID,
            items:JSON.stringify(processed),
            subtotal:sub||0, tax_amount:vat||0, service_charge:sc||0, grand_total:grand||0,
            customer_name: ($('#wc_name').val()||''), customer_phone: ($('#wc_phone').val()||''),
            local_time: localDeviceTime // 👈 payload e local time pathay dilam
        }, function(res){
            if (res.success) {
                closeVariant(); closePopup();
                showToast('✅ Done!','success');
                setTimeout(function(){ location.reload(); }, 2000);
            } else {
                showToast('Error: '+res.data,'error');
                if (btn){btn.disabled=false;btn.textContent='Retry';}
            }
        });
    };

    window.changeStatus = function(orderId, status) {
        $.post(qrrs_vars.ajax_url, {action:'qrrs_update_order_status', order_id:orderId, status:status, security:qrrs_vars.nonce},
        function(res){
            if (res.success) {
                showToast('Order ' + status, 'success');
                setTimeout(function(){ location.reload(); }, 1000);
            }
        });
    };

    window.reviewWaiterQrOrder = function(orderId, decision) {
        $.post(qrrs_vars.ajax_url, {
            action: 'qrrs_review_qr_order',
            order_id: orderId,
            decision: decision,
            security: '<?php echo wp_create_nonce( 'qr_order_nonce' ); ?>'
        }, function(res) {
            if (res.success) {
                showToast(decision === 'approve' ? 'QR order accepted' : 'QR order cancelled', 'success');
                setTimeout(function(){ location.reload(); }, 700);
            } else {
                showToast('Error: ' + (res.data || 'Unable to review order'), 'error');
            }
        });
    };


    window.handleEditClick = function(orderId, tableName, status, waiterId) {
        if (waiterId === 0) {
            $('#qr-claim-modal').fadeIn('fast');
            
            $('#confirm-claim-btn').off('click').on('click', function() {
                $(this).prop('disabled', true).text('Processing...');
                
                claimOrder(orderId, function() {
                    $('#qr-claim-modal').fadeOut('fast');
                    openPopup('edit', orderId, tableName, status);
                    $('#confirm-claim-btn').prop('disabled', false).text('Yes, Claim & Edit');
                });
            });
        } else {
            openPopup('edit', orderId, tableName, status);
        }
    };

    window.closeClaimModal = function() {
        $('#qr-claim-modal').fadeOut('fast');
    };

    function claimOrder(orderId, callback) {
        $.post(qrrs_vars.ajax_url, {
            action: 'qrrs_claim_qr_order',
            order_id: orderId,
            security: qrrs_vars.nonce
        }, function(res) {
            if (res.success) {
                showToast('✅ Order assigned to you!', 'success');
                if (callback) callback();
            } else {
                showToast('Error: ' + res.data, 'error');
            }
        });
    }
    
    jQuery(document).on('click', function(event) {
        if (!jQuery(event.target).closest('.kitchen-user-nav').length) {
            jQuery('#user-dropdown').hide();
        }
    });

})(jQuery);
</script>

<script>
// Waiter screen: light / dark theme (remembered on this device) and the cart sheet on phones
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
    var root = document.getElementById('waiter-terminal-ultra');
    if (!root) return;
    var KEY = 'dinex-waiter-theme';
    var saved = null;
    try { saved = localStorage.getItem(KEY); } catch (e) {}
    var prefersLight = window.matchMedia && window.matchMedia('(prefers-color-scheme: light)').matches;
    function applyTheme(t) {
        root.setAttribute('data-theme', t);
        var b = document.getElementById('wt-theme-btn');
        if (b) { b.innerHTML = t === 'light' ? ICON_MOON : ICON_SUN; styleThemeBtn(b, t); b.setAttribute('aria-label', t === 'light' ? 'Dark mode' : 'Light mode'); }
    }
    var theme = saved || (prefersLight ? 'light' : 'dark');
    var header = root.querySelector('.ultra-header');
    if (header && !document.getElementById('wt-theme-btn')) {
        var btn = document.createElement('button');
        btn.id = 'wt-theme-btn';
        btn.type = 'button';
        btn.addEventListener('click', function () {
            theme = theme === 'light' ? 'dark' : 'light';
            try { localStorage.setItem(KEY, theme); } catch (e) {}
            applyTheme(theme);
        });
        header.appendChild(btn);
    }
    applyTheme(theme);

    // Attendance panel: open from the profile menu, close with x or a tap outside
    var attOv = document.getElementById('wt-att-overlay');
    var openAtt = document.getElementById('wt-open-att');
    if (attOv && openAtt) {
        openAtt.addEventListener('click', function (e) {
            e.preventDefault();
            var dd = document.getElementById('user-dropdown');
            if (dd) dd.style.display = 'none';
            attOv.style.display = 'flex';
        });
        document.getElementById('wt-att-close').addEventListener('click', function () { attOv.style.display = 'none'; });
        attOv.addEventListener('click', function (e) { if (e.target === attOv) attOv.style.display = 'none'; });
    }

    // phone: tap the cart title to open or close the cart sheet
    var cart = root.querySelector('.cart-sidebar');
    var title = root.querySelector('.cart-title');
    if (cart && title) {
        title.addEventListener('click', function () {
            if (window.matchMedia('(max-width: 1023px)').matches) cart.classList.toggle('wt-open');
        });
    }
})();
</script>
