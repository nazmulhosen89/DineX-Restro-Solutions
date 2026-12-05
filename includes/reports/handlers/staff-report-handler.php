<?php
if ( ! defined( 'ABSPATH' ) ) exit;

function handle_fetch_staff_report() {
    if ( ! isset($_POST['security']) || ! wp_verify_nonce($_POST['security'], 'qrrs_nonce_action') ) {
        wp_send_json_error('Security check failed.');
    }
    if ( function_exists( 'qrrs_free_report_ajax_guard' ) ) {
        qrrs_free_report_ajax_guard( 'Staff Report' );
    }

    parse_str($_POST['formData'], $params);
    global $wpdb;

    $res_id      = intval($params['restaurant_id']);
    $date_range  = isset($params['date_range']) ? sanitize_text_field($params['date_range']) : '';
    $report_type = isset($params['staff_report_type']) ? sanitize_text_field($params['staff_report_type']) : 'sales_performance';

    if ( empty($date_range) ) {
        wp_send_json_success(array('data' => '<p class="rp-empty">Please select a date range.</p>'));
        return;
    }

    $dates      = explode(" to ", $date_range);
    $start_date = trim($dates[0]);
    $end_date   = isset($dates[1]) ? trim($dates[1]) : $start_date;

    $currency     = get_qrrs_restaurant_currency($res_id);
    $orders_table = $wpdb->prefix . 'qrrs_orders';
    $staff_table  = $wpdb->prefix . 'qrrs_staff';
    $users_table  = $wpdb->prefix . 'users';

    // ===================== SALES PERFORMANCE =====================
    if ( $report_type === 'sales_performance' ) {

        $results = $wpdb->get_results($wpdb->prepare(
            "SELECT
                o.waiter_id,
                COALESCE(u.display_name, CONCAT('User #', o.waiter_id)) AS staff_name,
                COALESCE(s.staff_role, 'Staff') AS staff_role,
                COUNT(o.id) AS total_orders,
                SUM(CASE WHEN o.order_status = 'completed' THEN 1 ELSE 0 END) AS completed_orders,
                SUM(CASE WHEN o.order_status = 'cancelled' THEN 1 ELSE 0 END) AS cancelled_orders,
                SUM(CASE WHEN o.order_status = 'completed' THEN COALESCE(o.final_total, o.grand_total) ELSE 0 END) AS total_sales,
                AVG(CASE WHEN o.order_status = 'completed' THEN COALESCE(o.final_total, o.grand_total) END) AS avg_order_value
             FROM {$orders_table} o
             LEFT JOIN {$users_table} u ON u.ID = o.waiter_id
             LEFT JOIN {$staff_table} s ON s.user_id = o.waiter_id AND s.restaurant_id = %d
             WHERE o.restaurant_id = %d
               AND DATE(o.created_at) BETWEEN %s AND %s
               AND o.waiter_id > 0
             GROUP BY o.waiter_id, u.display_name, s.staff_role
             ORDER BY total_sales DESC",
            $res_id, $res_id, $start_date, $end_date
        ));

        if ( $wpdb->last_error ) {
            wp_send_json_success(array('data' => '<p class="rp-err rp-pad">SQL Error: ' . esc_html($wpdb->last_error) . '</p>'));
            return;
        }

        if ( empty($results) ) {
            wp_send_json_success(array('data' => '<p class="rp-empty rp-muted">No sales data found for the selected date range.</p>'));
            return;
        }

        $g_sales = $g_orders = $g_completed = $g_cancelled = 0;
        foreach ( $results as $r ) {
            $g_sales     += floatval($r->total_sales);
            $g_orders    += intval($r->total_orders);
            $g_completed += intval($r->completed_orders);
            $g_cancelled += intval($r->cancelled_orders);
        }

        $top_staff = $results[0];
        $colors = array('#3b82f6','#10b981','#f59e0b','#ef4444','#8b5cf6','#ec4899','#06b6d4','#f97316');

        ob_start();
        ?>

        <div class="report-summary-cards">
            <div class="rp-stat">
                <span class="rp-stat-label"><i class="fas fa-trophy rp-st-1"></i> Top Performer</span>
                <h3 class="rp-stat-value"><?php echo esc_html($top_staff->staff_name); ?></h3>
                <small class="rp-sub"><?php echo $currency . number_format(floatval($top_staff->total_sales), 2); ?> sales</small>
            </div>
            <div class="rp-panel rp-panel-blue">
                <span class="rp-st-2"><i class="fas fa-users"></i> Total Staff</span>
                <h3 class="rp-card-title"><?php echo count($results); ?></h3>
                <small class="rp-sub">active this period</small>
            </div>
            <div class="rp-panel rp-panel-good">
                <span class="rp-kicker rp-good"><i class="fas fa-hand-holding-usd"></i> Total Sales</span>
                <h3 class="rp-card-title"><?php echo $currency . number_format($g_sales, 2); ?></h3>
                <small class="rp-sub"><?php echo $g_completed; ?> completed</small>
            </div>
            <div class="rp-panel rp-panel-amber">
                <span class="rp-kicker rp-warn"><i class="fas fa-receipt"></i> Total Orders</span>
                <h3 class="rp-card-title"><?php echo $g_orders; ?></h3>
                <small class="rp-sub"><?php echo $g_cancelled; ?> cancelled</small>
            </div>
        </div>

        <div class="rp-panel">
            <h4 class="rp-section-title">Sales by Staff Member</h4>
            <canvas id="staff-sales-chart" height="80"></canvas>
        </div>

        <div class="rp-table-scroll rp-table-card">
            <table class="rp-table">
                <thead class="rp-thead">
                    <tr>
                        <th class="rp-th rp-center">#</th>
                        <th class="rp-th">Staff Name</th>
                        <th class="rp-th">Role</th>
                        <th class="rp-th rp-center">Total Orders</th>
                        <th class="rp-th rp-center rp-good">Completed</th>
                        <th class="rp-th rp-center rp-neg">Cancelled</th>
                        <th class="rp-th rp-right">Total Sales</th>
                        <th class="rp-th rp-right">Avg. Order</th>
                        <th class="rp-th rp-right">% Share</th>
                    </tr>
                </thead>
                <tbody>
                <?php
                $i = 1;
                foreach ( $results as $row ) :
                    $pct   = $g_sales > 0 ? round((floatval($row->total_sales) / $g_sales) * 100, 1) : 0;
                    $color = $colors[($i - 1) % count($colors)];
                    $medal = $i === 1 ? '🥇' : ($i === 2 ? '🥈' : ($i === 3 ? '🥉' : $i));
                ?>
                    <tr class="rp-row">
                        <td class="rp-td"><?php echo $medal; ?></td>
                        <td class="rp-td">
                            <div class="rp-st-3">
                                <div style="width:36px; height:36px; border-radius:50%; background:<?php echo $color; ?>22; color:<?php echo $color; ?>; display:flex; align-items:center; justify-content:center; font-weight:700; font-size:14px; flex-shrink:0;">
                                    <?php echo strtoupper(substr($row->staff_name, 0, 1)); ?>
                                </div>
                                <span class="rp-st-4"><?php echo esc_html($row->staff_name); ?></span>
                            </div>
                        </td>
                        <td class="rp-td">
                            <span class="rp-st-5">
                                <?php echo esc_html($row->staff_role); ?>
                            </span>
                        </td>
                        <td class="rp-td rp-center rp-bold"><?php echo $row->total_orders; ?></td>
                        <td class="rp-td rp-center"><?php echo $row->completed_orders; ?></td>
                        <td class="rp-td rp-center rp-neg"><?php echo $row->cancelled_orders; ?></td>
                        <td class="rp-td rp-right"><?php echo $currency . number_format(floatval($row->total_sales), 2); ?></td>
                        <td class="rp-td rp-right"><?php echo $row->avg_order_value ? $currency . number_format(floatval($row->avg_order_value), 2) : '—'; ?></td>
                        <td class="rp-td rp-right">
                            <div class="rp-st-6">
                                <div class="rp-st-7">
                                    <div style="width:<?php echo $pct; ?>%; height:100%; background:<?php echo $color; ?>; border-radius:3px;"></div>
                                </div>
                                <span class="rp-st-8"><?php echo $pct; ?>%</span>
                            </div>
                        </td>
                    </tr>
                <?php $i++; endforeach; ?>
                </tbody>
            </table>
        </div>

        <script>
        (function() {
            if (typeof Chart === 'undefined') {
                console.warn('Chart.js missing. Canvas hidden.');
                var canvas = document.getElementById('staff-sales-chart');
                if(canvas) canvas.parentElement.style.display = 'none';
                return;
            }
            var labels = <?php echo json_encode(array_map(function($r) { return $r->staff_name; }, $results)); ?>;
            var sales  = <?php echo json_encode(array_map(function($r) { return round(floatval($r->total_sales), 2); }, $results)); ?>;
            var colors = <?php echo json_encode(array_slice($colors, 0, count($results))); ?>;

            var ctx = document.getElementById('staff-sales-chart');
            if (!ctx) return;
            if (window._staffSalesChart) window._staffSalesChart.destroy();
            window._staffSalesChart = new Chart(ctx, {
                type: 'bar',
                data: {
                    labels: labels,
                    datasets: [{
                        label: 'Total Sales',
                        data: sales,
                        backgroundColor: colors,
                        borderRadius: 6
                    }]
                },
                options: {
                    responsive: true,
                    plugins: { legend: { display: false } }
                }
            });
        })();
        </script>

        <?php
        $output = ob_get_clean();
        wp_send_json_success(array('data' => $output));
        return;
    }

    // ===================== ORDER HANDLING =====================
    if ( $report_type === 'order_handling' ) {

        $results = $wpdb->get_results($wpdb->prepare(
            "SELECT
                o.waiter_id,
                COALESCE(u.display_name, CONCAT('User #', o.waiter_id)) AS staff_name,
                COALESCE(s.staff_role, 'Staff') AS staff_role,
                COUNT(o.id) AS total_orders,
                SUM(CASE WHEN LOWER(o.table_name) NOT IN ('take out','takeout','delivery') THEN 1 ELSE 0 END) AS dinein_orders,
                SUM(CASE WHEN LOWER(o.table_name) IN ('take out','takeout') THEN 1 ELSE 0 END) AS takeaway_orders,
                SUM(CASE WHEN LOWER(o.table_name) = 'delivery' THEN 1 ELSE 0 END) AS delivery_orders,
                SUM(CASE WHEN o.order_status = 'completed' THEN 1 ELSE 0 END) AS completed,
                SUM(CASE WHEN o.order_status = 'cancelled' THEN 1 ELSE 0 END) AS cancelled
             FROM {$orders_table} o
             LEFT JOIN {$users_table} u ON u.ID = o.waiter_id
             LEFT JOIN {$staff_table} s ON s.user_id = o.waiter_id AND s.restaurant_id = %d
             WHERE o.restaurant_id = %d
               AND DATE(o.created_at) BETWEEN %s AND %s
               AND o.waiter_id > 0
             GROUP BY o.waiter_id, u.display_name, s.staff_role
             ORDER BY total_orders DESC",
            $res_id, $res_id, $start_date, $end_date
        ));

        if ( $wpdb->last_error ) {
            wp_send_json_success(array('data' => '<p class="rp-err rp-pad">SQL Error: ' . esc_html($wpdb->last_error) . '</p>'));
            return;
        }

        if ( empty($results) ) {
            wp_send_json_success(array('data' => '<p class="rp-empty rp-muted">No order data found for the selected date range.</p>'));
            return;
        }

        $g_total = $g_dinein = $g_takeaway = $g_delivery = $g_completed = $g_cancelled = 0;
        foreach ( $results as $r ) {
            $g_total     += intval($r->total_orders);
            $g_dinein    += intval($r->dinein_orders);
            $g_takeaway  += intval($r->takeaway_orders);
            $g_delivery  += intval($r->delivery_orders);
            $g_completed += intval($r->completed);
            $g_cancelled += intval($r->cancelled);
        }

        ob_start();
        ?>

        <div class="report-summary-cards">
            <div class="rp-stat">
                <span class="rp-stat-label">Total Orders Handled</span>
                <h3 class="rp-stat-value"><?php echo $g_total; ?></h3>
            </div>
            <div class="rp-st-9">
                <span class="rp-kicker rp-good"><span class="material-icons-outlined">dinner_dining</span> Dine-in</span>
                <h3 class="rp-card-title"><?php echo $g_dinein; ?></h3>
            </div>
            <div class="rp-st-10">
                <span class="rp-kicker rp-warn"><span class="material-icons-outlined">takeout_dining</span> Takeaway</span>
                <h3 class="rp-card-title"><?php echo $g_takeaway; ?></h3>
            </div>
            <div class="rp-st-11">
                <span class="rp-st-12"><span class="material-icons-outlined">delivery_dining</span> Delivery</span>
                <h3 class="rp-card-title"><?php echo $g_delivery; ?></h3>
            </div>
        </div>

        <div class="rp-table-scroll rp-table-card">
            <table class="rp-table">
                <thead class="rp-thead">
                    <tr>
                        <th class="rp-th rp-center">#</th>
                        <th class="rp-th">Staff Name</th>
                        <th class="rp-th">Role</th>
                        <th class="rp-th rp-center">Total</th>
                        <th class="rp-th rp-center rp-good">Dine-in</th>
                        <th class="rp-th rp-center">Takeaway</th>
                        <th class="rp-th rp-center">Delivery</th>
                        <th class="rp-th rp-center rp-good">Completed</th>
                        <th class="rp-th rp-center rp-neg">Cancelled</th>
                    </tr>
                </thead>
                <tbody>
                <?php
                $i = 1;
                foreach ( $results as $row ) :
                    $medal = $i === 1 ? '🥇' : ($i === 2 ? '🥈' : ($i === 3 ? '🥉' : $i));
                ?>
                    <tr class="rp-row">
                        <td class="rp-td rp-center rp-bold"><?php echo $medal; ?></td>
                        <td class="rp-td"><?php echo esc_html($row->staff_name); ?></td>
                        <td class="rp-td"><?php echo esc_html($row->staff_role); ?></td>
                        <td class="rp-td rp-center rp-bold"><?php echo $row->total_orders; ?></td>
                        <td class="rp-td rp-center"><?php echo $row->dinein_orders; ?></td>
                        <td class="rp-td rp-center rp-warn"><?php echo $row->takeaway_orders; ?></td>
                        <td class="rp-td rp-center"><?php echo $row->delivery_orders; ?></td>
                        <td class="rp-td rp-center"><?php echo $row->completed; ?></td>
                        <td class="rp-td rp-center rp-neg"><?php echo $row->cancelled; ?></td>
                    </tr>
                <?php $i++; endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php
        $output = ob_get_clean();
        wp_send_json_success(array('data' => $output));
        return;
    }

    wp_send_json_error('Invalid report type.');
}
add_action('wp_ajax_fetch_staff_report', 'handle_fetch_staff_report');
add_action('wp_ajax_nopriv_fetch_staff_report', 'handle_fetch_staff_report');