<?php
if ( ! defined( 'ABSPATH' ) ) exit;

function handle_fetch_kitchen_report() {
    if ( ! isset($_POST['security']) || ! wp_verify_nonce($_POST['security'], 'qrrs_nonce_action') ) {
        wp_send_json_error('Security check failed.');
    }
    if ( function_exists( 'qrrs_free_report_ajax_guard' ) ) {
        qrrs_free_report_ajax_guard( 'Kitchen/KOT Report' );
    }

    parse_str($_POST['formData'], $params);
    global $wpdb;

    $res_id      = intval($params['restaurant_id'] ?? 0);
    qrrs_report_ajax_authorize_restaurant( $res_id, 'kitchen' );
    $date_range  = isset($params['date_range']) ? sanitize_text_field($params['date_range']) : '';
    $report_type = isset($params['kitchen_report_type']) ? sanitize_text_field($params['kitchen_report_type']) : 'kot_history';

    if ( empty($date_range) ) {
        wp_send_json_success(array('data' => '<p class="rp-empty">Please select a date range.</p>'));
        return;
    }

    $dates      = explode(" to ", $date_range);
    $start_date = trim($dates[0]);
    $end_date   = isset($dates[1]) ? trim($dates[1]) : $start_date;

    $currency     = get_qrrs_restaurant_currency($res_id);
    $orders_table = $wpdb->prefix . 'qrrs_orders';
    $items_table  = $wpdb->prefix . 'qrrs_order_items';

    // ===================== KOT HISTORY =====================
    if ( $report_type === 'kot_history' ) {

        $orders = $wpdb->get_results($wpdb->prepare(
            "SELECT
                o.id,
                o.table_name,
                o.order_status,
                o.payment_status,
                o.grand_total,
                o.created_at,
                COUNT(oi.id)                                        AS unique_items,
                COALESCE(SUM(oi.quantity), 0)                       AS total_qty,
                COALESCE(GROUP_CONCAT(oi.item_name ORDER BY oi.id SEPARATOR ', '), '—') AS item_names
            FROM {$orders_table} o
            LEFT JOIN {$items_table} oi ON oi.order_id = o.id
            WHERE o.restaurant_id = %d
            AND DATE(o.created_at) BETWEEN %s AND %s
            GROUP BY o.id, o.table_name, o.order_status, o.payment_status, o.grand_total, o.created_at
            ORDER BY o.created_at DESC",
            $res_id, $start_date, $end_date
        ));

        if ( $wpdb->last_error ) {
            wp_send_json_success(array('data' => '<p class="rp-err">DB Error: ' . $wpdb->last_error . '</p>'));
            return;
        }

        if ( empty($orders) ) {
            wp_send_json_success(array('data' => '<div class="rp-empty rp-big"><p>No KOT records found.</p></div>'));
            return;
        }

        // Totals
        $g_total = $g_completed = $g_cancelled = $g_pending = $g_processing = 0;
        $g_unique_items = $g_qty = $g_grand = 0;

        foreach ( $orders as $o ) {
            $g_total++;
            $g_unique_items += intval($o->unique_items);
            $g_qty          += intval($o->total_qty);
            $g_grand        += floatval($o->grand_total);
            $s = $o->order_status;
            if ( $s === 'completed' )                           $g_completed++;
            elseif ( $s === 'cancelled' )                       $g_cancelled++;
            elseif ( in_array($s, array('pending','billing')) ) $g_pending++;
            else                                                $g_processing++;
        }

        ob_start();
        ?>

        <!-- Summary Cards -->
        <div class="report-summary-cards">
            <div class="rp-stat">
                <span class="rp-stat-label">Total KOTs</span>
                <h3 class="rp-stat-value"><?php echo $g_total; ?></h3>
                <small class="rp-sub"><?php echo $g_qty; ?> total items ordered</small>
            </div>
            <div class="rp-panel rp-panel-good">
                <span class="rp-kicker rp-good"><i class="far fa-check-circle"></i> Completed</span>
                <h3 class="rp-card-title"><?php echo $g_completed; ?></h3>
                <small class="rp-sub"><?php echo $g_total > 0 ? round(($g_completed/$g_total)*100,1) : 0; ?>%</small>
            </div>
            <div class="rp-panel rp-panel-blue">
                <span class="rp-kt-1"><i class="fas fa-sync"></i> Processing</span>
                <h3 class="rp-card-title"><?php echo $g_processing; ?></h3>
                <small class="rp-sub"><?php echo $g_total > 0 ? round(($g_processing/$g_total)*100,1) : 0; ?>%</small>
            </div>
            <div class="rp-panel rp-panel-bad">
                <span class="rp-kicker rp-neg"><i class="far fas fa-times"></i> Cancelled</span>
                <h3 class="rp-card-title"><?php echo $g_cancelled; ?></h3>
                <small class="rp-sub"><?php echo $g_total > 0 ? round(($g_cancelled/$g_total)*100,1) : 0; ?>%</small>
            </div>
        </div>

        <!-- Item summary row -->
        <div class="rp-cards-grid-2">
            <div class="rp-kt-2">
                <span class="rp-big-num">🍽️</span>
                <div>
                    <div class="rp-kt-3">Total Unique Item Lines</div>
                    <div class="rp-value-lg"><?php echo $g_unique_items; ?> <span class="rp-sub rp-sub-lg">lines across all KOTs</span></div>
                </div>
            </div>
            <div class="rp-kt-4">
                <span class="rp-big-num">📦</span>
                <div>
                    <div class="rp-kicker rp-good">Total Quantity Ordered</div>
                    <div class="rp-value-lg"><?php echo $g_qty; ?> <span class="rp-sub rp-sub-lg">items total</span></div>
                </div>
            </div>
        </div>

        <!-- KOT Table -->
        <div class="rp-table-scroll rp-table-card">
            <table class="rp-table">
                <thead class="rp-thead">
                    <tr>
                        <th class="rp-th">KOT #</th>
                        <th class="rp-th">Table / Type</th>
                        <th class="rp-th">Items Ordered</th>
                        <th class="rp-th rp-center">Item Lines</th>
                        <th class="rp-th rp-center">Total Qty</th>
                        <th class="rp-th">Order Time</th>
                        <th class="rp-th">Status</th>
                        <th class="rp-th rp-right">Amount</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ( $orders as $row ) :
                    $table_val = strtolower(trim($row->table_name));
                    if ( $table_val === 'take out' || $table_val === 'takeout' ) {
                        $type_label = 'Takeaway'; $type_bg = '#fef3c7'; $type_color = '#92400e';
                    } elseif ( $table_val === 'delivery' ) {
                        $type_label = 'Delivery'; $type_bg = '#dbeafe'; $type_color = '#1e40af';
                    } else {
                        $type_label = $row->table_name; $type_bg = '#d1fae5'; $type_color = '#065f46';
                    }

                    $s = $row->order_status;
                    if ( $s === 'completed' )                        { $s_label = 'Completed';       $s_bg = '#d1fae5'; $s_color = '#065f46'; }
                    elseif ( $s === 'cancelled' )                    { $s_label = 'Cancelled';       $s_bg = '#fee2e2'; $s_color = '#991b1b'; }
                    elseif ( $s === 'pending' )                      { $s_label = 'Pending';         $s_bg = '#fef3c7'; $s_color = '#92400e'; }
                    elseif ( $s === 'processing' )                   { $s_label = 'Processing';      $s_bg = '#ede9fe'; $s_color = '#5b21b6'; }
                    elseif ( in_array($s, array('ready','served')) ) { $s_label = ' ' . ucfirst($s); $s_bg = '#dbeafe'; $s_color = '#1e40af'; }
                    else                                             { $s_label = ucfirst($s);          $s_bg = '#f1f5f9'; $s_color = '#475569'; }

                    $inv_no    = '#' . date('Ym', strtotime($row->created_at)) . str_pad($row->id, 4, '0', STR_PAD_LEFT);
                    $item_names = esc_html($row->item_names);
                ?>
                    <tr class="rp-row">
                        <td class="rp-td"><?php echo $inv_no; ?></td>
                        <td class="rp-td">
                            <span style="background:<?php echo $type_bg; ?>; color:<?php echo $type_color; ?>; padding:3px 8px; border-radius:4px; font-size:11px; font-weight:600;">
                                <?php echo esc_html($type_label); ?>
                            </span>
                        </td>
                        <td class="rp-td">
                            <div class="rp-kt-5" title="<?php echo $item_names; ?>">
                                <?php echo $item_names; ?>
                            </div>
                        </td>
                        <td class="rp-td"><?php echo intval($row->unique_items); ?></td>
                        <td class="rp-td"><?php echo intval($row->total_qty); ?></td>
                        <td class="rp-td rp-small rp-muted"><?php echo date('d M, h:i A', strtotime($row->created_at)); ?></td>
                        <td class="rp-td">
                            <span style="background:<?php echo $s_bg; ?>; color:<?php echo $s_color; ?>; padding:3px 8px; border-radius:4px; font-size:11px; font-weight:600;">
                                <?php echo $s_label; ?>
                            </span>
                        </td>
                        <td class="rp-td"><?php echo $currency . number_format(floatval($row->grand_total), 2); ?></td>
                    </tr>
                <?php endforeach; ?>
                    <tr class="rp-total">
                        <td class="rp-td" colspan="2">TOTAL (<?php echo $g_total; ?> KOTs)</td>
                        <td class="rp-td"></td>
                        <td class="rp-td"><?php echo $g_unique_items; ?></td>
                        <td class="rp-td"><?php echo $g_qty; ?></td>
                        <td class="rp-td"></td>
                        <td class="rp-td"></td>
                        <td class="rp-td"><?php echo $currency . number_format($g_grand, 2); ?></td>
                    </tr>
                </tbody>
            </table>
        </div>

        <?php
        $output = ob_get_clean();
        wp_send_json_success(array('data' => $output));
        return;

    }

    // ===================== PENDING VS COMPLETED =====================
    if ( $report_type === 'pending_vs_completed' ) {

        $daily = $wpdb->get_results($wpdb->prepare(
            "SELECT
                DATE(created_at) AS order_date,
                SUM(CASE WHEN order_status = 'completed' THEN 1 ELSE 0 END)                                        AS completed,
                SUM(CASE WHEN order_status = 'pending' THEN 1 ELSE 0 END)                                          AS pending,
                SUM(CASE WHEN order_status = 'processing' THEN 1 ELSE 0 END)                                       AS processing,
                SUM(CASE WHEN order_status IN ('ready','served') THEN 1 ELSE 0 END)                                AS ready_served,
                SUM(CASE WHEN order_status = 'cancelled' THEN 1 ELSE 0 END)                                        AS cancelled,
                SUM(CASE WHEN order_status = 'completed' THEN grand_total ELSE 0 END)                              AS completed_revenue,
                SUM(CASE WHEN order_status NOT IN ('completed','cancelled') THEN grand_total ELSE 0 END)           AS pending_revenue,
                COUNT(id) AS total
             FROM {$orders_table}
             WHERE restaurant_id = %d
               AND DATE(created_at) BETWEEN %s AND %s
             GROUP BY DATE(created_at)
             ORDER BY order_date ASC",
            $res_id, $start_date, $end_date
        ));

        if ( $wpdb->last_error ) {
            wp_send_json_success(array('data' => '<p class="rp-err">DB Error: ' . $wpdb->last_error . '</p>'));
            return;
        }

        if ( empty($daily) ) {
            wp_send_json_success(array('data' => '<div class="rp-empty rp-big"><p>No orders found for this period.</p></div>'));
            return;
        }

        $g_total = $g_completed = $g_pending = $g_processing = $g_ready = $g_cancelled = $g_comp_rev = $g_pend_rev = 0;
        foreach ( $daily as $d ) {
            $g_total      += intval($d->total);
            $g_completed  += intval($d->completed);
            $g_pending    += intval($d->pending);
            $g_processing += intval($d->processing);
            $g_ready      += intval($d->ready_served);
            $g_cancelled  += intval($d->cancelled);
            $g_comp_rev   += floatval($d->completed_revenue);
            $g_pend_rev   += floatval($d->pending_revenue);
        }

        $comp_pct = $g_total > 0 ? round(($g_completed / $g_total) * 100, 1) : 0;
        $pend_pct = $g_total > 0 ? round((($g_pending + $g_processing + $g_ready) / $g_total) * 100, 1) : 0;

        ob_start();
        ?>

        <!-- Summary Cards -->
        <div class="rp-kt-6">
            <div class="rp-kt-7">
                <div class="rp-kt-8">✅</div>
                <div>
                    <div class="rp-kicker rp-good">Completed Orders</div>
                    <div class="rp-value-xl"><?php echo $g_completed; ?></div>
                    <div class="rp-kt-9"><?php echo $comp_pct; ?>% of total &bull; <?php echo $currency . number_format($g_comp_rev, 2); ?> revenue</div>
                    <div class="rp-kt-10">
                        <div style="width:<?php echo $comp_pct; ?>%; height:100%; background:#10b981; border-radius:3px;"></div>
                    </div>
                </div>
            </div>
            <div class="rp-kt-11">
                <div class="rp-kt-8">⏳</div>
                <div>
                    <div class="rp-kicker rp-warn">Active / Pending Orders</div>
                    <div class="rp-value-xl"><?php echo ($g_pending + $g_processing + $g_ready); ?></div>
                    <div class="rp-kt-9"><?php echo $pend_pct; ?>% of total &bull; <?php echo $currency . number_format($g_pend_rev, 2); ?> value</div>
                    <div class="rp-kt-12">
                        <div style="width:<?php echo $pend_pct; ?>%; height:100%; background:#f59e0b; border-radius:3px;"></div>
                    </div>
                </div>
            </div>
        </div>

        <!-- Status breakdown row -->
        <div class="rp-kt-13">
            <div class="rp-kt-14">
                <div class="rp-kt-15">🔄 Processing</div>
                <div class="rp-value-lg rp-mt"><?php echo $g_processing; ?></div>
            </div>
            <div class="rp-kt-16">
                <div class="rp-kt-17">🍽️ Ready/Served</div>
                <div class="rp-value-lg rp-mt"><?php echo $g_ready; ?></div>
            </div>
            <div class="rp-kt-18">
                <div class="rp-kt-19">❌ Cancelled</div>
                <div class="rp-value-lg rp-mt"><?php echo $g_cancelled; ?></div>
            </div>
            <div class="rp-kt-20">
                <div class="rp-kt-21">📋 Total</div>
                <div class="rp-value-lg rp-mt"><?php echo $g_total; ?></div>
            </div>
        </div>

        <!-- Chart -->
        <div class="rp-panel">
            <h4 class="rp-section-title">Daily Status Breakdown</h4>
            <canvas id="pvc-chart" height="85"></canvas>
        </div>

        <!-- Table -->
        <div class="rp-table-scroll rp-table-card">
            <table class="rp-table">
                <thead class="rp-thead">
                    <tr>
                        <th class="rp-th">Date</th>
                        <th class="rp-th rp-center">Total</th>
                        <th class="rp-th rp-center">Completed</th>
                        <th class="rp-th rp-center">Processing</th>
                        <th class="rp-th rp-center">Ready/Served</th>
                        <th class="rp-th rp-center">Pending</th>
                        <th class="rp-th rp-center">Cancelled</th>
                        <th class="rp-th rp-right">Comp. Revenue</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ( $daily as $row ) : ?>
                    <tr class="rp-row">
                        <td class="rp-td"><?php echo date('M d, Y', strtotime($row->order_date)); ?></td>
                        <td class="rp-td"><?php echo $row->total; ?></td>
                        <td class="rp-td"><?php echo $row->completed; ?></td>
                        <td class="rp-td"><?php echo $row->processing; ?></td>
                        <td class="rp-td"><?php echo $row->ready_served; ?></td>
                        <td class="rp-td"><?php echo $row->pending; ?></td>
                        <td class="rp-td"><?php echo $row->cancelled; ?></td>
                        <td class="rp-td"><?php echo $currency . number_format(floatval($row->completed_revenue), 2); ?></td>
                    </tr>
                <?php endforeach; ?>
                    <tr class="rp-total">
                        <td class="rp-td">TOTAL</td>
                        <td class="rp-td"><?php echo $g_total; ?></td>
                        <td class="rp-td"><?php echo $g_completed; ?></td>
                        <td class="rp-td"><?php echo $g_processing; ?></td>
                        <td class="rp-td"><?php echo $g_ready; ?></td>
                        <td class="rp-td"><?php echo $g_pending; ?></td>
                        <td class="rp-td"><?php echo $g_cancelled; ?></td>
                        <td class="rp-td"><?php echo $currency . number_format($g_comp_rev, 2); ?></td>
                    </tr>
                </tbody>
            </table>
        </div>

        <script>
        (function() {
            var labels     = <?php echo json_encode(array_map(function($d) { return date('M d', strtotime($d->order_date)); }, $daily)); ?>;
            var completed  = <?php echo json_encode(array_map(function($d) { return intval($d->completed); }, $daily)); ?>;
            var processing = <?php echo json_encode(array_map(function($d) { return intval($d->processing); }, $daily)); ?>;
            var pending    = <?php echo json_encode(array_map(function($d) { return intval($d->pending); }, $daily)); ?>;
            var cancelled  = <?php echo json_encode(array_map(function($d) { return intval($d->cancelled); }, $daily)); ?>;

            var ctx = document.getElementById('pvc-chart');
            if (!ctx) return;
            if (window._pvcChart) window._pvcChart.destroy();
            window._pvcChart = new Chart(ctx, {
                type: 'bar',
                data: {
                    labels: labels,
                    datasets: [
                        { label: 'Completed',  data: completed,  backgroundColor: '#10b981', borderRadius: 4 },
                        { label: 'Processing', data: processing, backgroundColor: '#8b5cf6', borderRadius: 4 },
                        { label: 'Pending',    data: pending,    backgroundColor: '#f59e0b', borderRadius: 4 },
                        { label: 'Cancelled',  data: cancelled,  backgroundColor: '#ef4444', borderRadius: 4 }
                    ]
                },
                options: {
                    responsive: true,
                    plugins: { legend: { position: 'top' } },
                    scales: {
                        x: { stacked: true, grid: { display: false } },
                        y: { stacked: true, beginAtZero: true, grid: { color: '#f1f5f9' }, ticks: { stepSize: 1 } }
                    }
                }
            });
        })();
        </script>

        <?php
        $output = ob_get_clean();
        wp_send_json_success(array('data' => $output));
        return;
    }

    // ===================== PREP TIME TRACKING =====================
    if ( $report_type === 'prep_time' ) {

    $orders = $wpdb->get_results($wpdb->prepare(
        "SELECT
            o.id,
            o.table_name,
            o.order_status,
            o.created_at,
            o.ready_at,
            TIMESTAMPDIFF(MINUTE, o.created_at, o.ready_at) AS prep_minutes,
            SUM(oi.quantity) AS total_qty,
            COUNT(oi.id)     AS unique_items,
            o.grand_total
         FROM {$orders_table} o
         LEFT JOIN {$items_table} oi ON oi.order_id = o.id
         WHERE o.restaurant_id = %d
           AND DATE(o.created_at) BETWEEN %s AND %s
           AND o.ready_at IS NOT NULL
           AND o.ready_at > o.created_at
         GROUP BY o.id
         ORDER BY prep_minutes DESC",
        $res_id, $start_date, $end_date
    ));

    if ( $wpdb->last_error ) {
        wp_send_json_success(array('data' => '<p class="rp-err">DB Error: ' . $wpdb->last_error . '</p>'));
        return;
    }

    if ( empty($orders) ) {
        wp_send_json_success(array('data' => '
            <div class="rp-empty rp-big">
                <div class="rp-kt-22">⏱️</div>
                <p>No prep time data found for this period.</p>
                <small>Prep time tracks when an order moves from <strong>Pending → Ready</strong>.<br>
                New orders placed after this update will be tracked automatically.</small>
            </div>
        '));
        return;
    }

    // Stats
    $total    = count($orders);
    $sum_prep = 0;
    $max_prep = 0;
    $min_prep = PHP_INT_MAX;
    $max_order = null;
    $min_order = null;
    $fast = $normal = $slow = 0;

    foreach ( $orders as $o ) {
        $m = intval($o->prep_minutes);
        $sum_prep += $m;
        if ( $m > $max_prep ) { $max_prep = $m; $max_order = $o; }
        if ( $m < $min_prep ) { $min_prep = $m; $min_order = $o; }
        if ( $m < 15 )        $fast++;
        elseif ( $m <= 30 )   $normal++;
        else                  $slow++;
    }

    $avg_prep = $total > 0 ? round($sum_prep / $total, 1) : 0;
    if ( $min_prep === PHP_INT_MAX ) $min_prep = 0;

    ob_start();
    ?>

    <!-- Summary Cards -->
    <div class="report-summary-cards">
        <div class="rp-stat">
            <span class="rp-stat-label">⏱ Avg. Prep Time</span>
            <h3 class="rp-stat-value rp-good"><?php echo $avg_prep; ?> min</h3>
            <small class="rp-sub"><?php echo $total; ?> orders tracked</small>
        </div>
        <div class="rp-kt-23">
            <span class="rp-kicker rp-good">🚀 Fast (&lt;15 min)</span>
            <h3 class="rp-card-title rp-title-lg"><?php echo $fast; ?></h3>
            <small class="rp-kt-24"><?php echo $total > 0 ? round(($fast/$total)*100,1) : 0; ?>% of orders</small>
        </div>
        <div class="rp-kt-25">
            <span class="rp-kicker rp-warn">🕐 Normal (15–30 min)</span>
            <h3 class="rp-card-title rp-title-lg"><?php echo $normal; ?></h3>
            <small class="rp-kt-26"><?php echo $total > 0 ? round(($normal/$total)*100,1) : 0; ?>% of orders</small>
        </div>
        <div class="rp-kt-27">
            <span class="rp-kicker rp-neg">🐢 Slow (&gt;30 min)</span>
            <h3 class="rp-card-title rp-title-lg"><?php echo $slow; ?></h3>
            <small class="rp-kt-28"><?php echo $total > 0 ? round(($slow/$total)*100,1) : 0; ?>% of orders</small>
        </div>
    </div>

    <!-- Min / Max highlight -->
    <div class="rp-cards-grid-2">
        <div class="rp-panel rp-panel-row">
            <span class="rp-icon-md">⚡</span>
            <div>
                <div class="rp-kicker rp-good">Fastest Order</div>
                <div class="rp-value-lg"><?php echo $min_prep; ?> <span class="rp-sub rp-sub-lg">minutes</span></div>
                <?php if ($min_order): ?>
                <div class="rp-sub rp-mt">
                    KOT #<?php echo str_pad($min_order->id, 4, '0', STR_PAD_LEFT); ?>
                    &bull; <?php echo date('d M, h:i A', strtotime($min_order->created_at)); ?>
                </div>
                <?php endif; ?>
            </div>
        </div>
        <div class="rp-panel rp-panel-row">
            <span class="rp-icon-md">🐌</span>
            <div>
                <div class="rp-kt-29">Slowest Order</div>
                <div class="rp-value-lg"><?php echo $max_prep; ?> <span class="rp-sub rp-sub-lg">minutes</span></div>
                <?php if ($max_order): ?>
                <div class="rp-sub rp-mt">
                    KOT #<?php echo str_pad($max_order->id, 4, '0', STR_PAD_LEFT); ?>
                    &bull; <?php echo date('d M, h:i A', strtotime($max_order->created_at)); ?>
                </div>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <!-- Chart -->
    <div class="rp-panel">
        <h4 class="rp-section-title">Prep Time Distribution</h4>
        <canvas id="prep-time-chart" height="80"></canvas>
    </div>

    <!-- Table -->
    <div class="rp-table-scroll rp-table-card">
        <table class="rp-table">
            <thead class="rp-thead">
                <tr>
                    <th class="rp-th">KOT #</th>
                    <th class="rp-th">Table / Type</th>
                    <th class="rp-th rp-center">Items (Qty)</th>
                    <th class="rp-th">Order Placed</th>
                    <th class="rp-th">Ready At</th>
                    <th class="rp-th rp-center">Prep Time</th>
                    <th class="rp-th">Speed</th>
                    <th class="rp-th rp-right">Amount</th>
                </tr>
            </thead>
            <tbody>
            <?php
            foreach ( $orders as $row ) :
                $prep = intval($row->prep_minutes);
                if ( $prep < 15 )      { $speed = '🚀 Fast';   $sp_bg = '#d1fae5'; $sp_color = '#065f46'; }
                elseif ( $prep <= 30 ) { $speed = '🕐 Normal'; $sp_bg = '#fef3c7'; $sp_color = '#92400e'; }
                else                   { $speed = '🐢 Slow';   $sp_bg = '#fee2e2'; $sp_color = '#991b1b'; }

                $table_val  = strtolower(trim($row->table_name));
                $type_label = ( $table_val === 'take out' || $table_val === 'takeout' ) ? 'Takeaway'
                            : ( $table_val === 'delivery' ? 'Delivery' : $row->table_name );
                $inv_no     = '#' . date('Ym', strtotime($row->created_at)) . str_pad($row->id, 4, '0', STR_PAD_LEFT);
                $bar_color  = $prep < 15 ? '#10b981' : ($prep <= 30 ? '#f59e0b' : '#ef4444');
                $bar_pct    = $max_prep > 0 ? round(($prep / $max_prep) * 100) : 0;
            ?>
                <tr class="rp-row">
                    <td class="rp-td"><?php echo $inv_no; ?></td>
                    <td class="rp-td"><?php echo esc_html($type_label); ?></td>
                    <td class="rp-td">
                        <span class="rp-kt-30"><?php echo intval($row->unique_items); ?></span>
                        <span class="rp-kt-31"> / <?php echo intval($row->total_qty); ?> qty</span>
                    </td>
                    <td class="rp-td rp-small rp-muted"><?php echo date('h:i A', strtotime($row->created_at)); ?></td>
                    <td class="rp-td rp-small rp-muted"><?php echo date('h:i A', strtotime($row->ready_at)); ?></td>
                    <td class="rp-td">
                        <span class="rp-kt-32"><?php echo $prep; ?> min</span>
                        <div class="rp-kt-33">
                            <div style="width:<?php echo $bar_pct; ?>%; height:100%; background:<?php echo $bar_color; ?>; border-radius:3px;"></div>
                        </div>
                    </td>
                    <td class="rp-td">
                        <span style="background:<?php echo $sp_bg; ?>; color:<?php echo $sp_color; ?>; padding:3px 8px; border-radius:4px; font-size:11px; font-weight:600;">
                            <?php echo $speed; ?>
                        </span>
                    </td>
                    <td class="rp-td"><?php echo $currency . number_format(floatval($row->grand_total), 2); ?></td>
                </tr>
            <?php endforeach; ?>
                <tr class="rp-total">
                    <td class="rp-td" colspan="5">AVG PREP TIME</td>
                    <td class="rp-td"><?php echo $avg_prep; ?> min</td>
                    <td class="rp-td"></td>
                    <td class="rp-td"></td>
                </tr>
            </tbody>
        </table>
    </div>

    <script>
    (function() {
        var labels = <?php echo json_encode(array_map(function($o) {
            return '#' . str_pad($o->id, 4, '0', STR_PAD_LEFT);
        }, array_reverse($orders))); ?>;
        var times  = <?php echo json_encode(array_map(function($o) {
            return intval($o->prep_minutes);
        }, array_reverse($orders))); ?>;
        var colors = times.map(function(t) {
            return t < 15 ? '#10b981' : (t <= 30 ? '#f59e0b' : '#ef4444');
        });

        var ctx = document.getElementById('prep-time-chart');
        if (!ctx) return;
        if (window._prepTimeChart) window._prepTimeChart.destroy();
        window._prepTimeChart = new Chart(ctx, {
            type: 'bar',
            data: {
                labels: labels,
                datasets: [{
                    label: 'Prep Time (min)',
                    data: times,
                    backgroundColor: colors,
                    borderRadius: 5
                }]
            },
            options: {
                responsive: true,
                plugins: { legend: { display: false } },
                scales: {
                    x: { grid: { display: false } },
                    y: { beginAtZero: true, grid: { color: '#f1f5f9' },
                         title: { display: true, text: 'Minutes' } }
                }
            }
        });
    })();
    </script>

    <?php
    $output = ob_get_clean();
    wp_send_json_success(array('data' => $output));
    return;
}

    wp_send_json_error('Invalid report type.');
}
add_action('wp_ajax_fetch_kitchen_report', 'handle_fetch_kitchen_report');
