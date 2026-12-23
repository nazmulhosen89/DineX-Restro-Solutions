<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Profit & Loss section of the Reports page (manager and admin).
 */

function qrrs_pl_expense_categories() {
    return [ 'Rent', 'Electricity', 'Gas', 'Water', 'Salary', 'Maintenance', 'Transport', 'Supplies', 'Marketing', 'Other' ];
}

function qrrs_pl_data( $rid, $from, $to ) {
    global $wpdb;
    $p = $wpdb->prefix;
    $rid = intval( $rid );
    $sales = $wpdb->get_row( $wpdb->prepare(
        "SELECT COALESCE(SUM(COALESCE(final_total,grand_total)),0) AS gross,
                COALESCE(SUM(tax_amount + service_charge),0) AS taxes,
                COUNT(*) AS bills
         FROM {$p}qrrs_orders WHERE restaurant_id = %d AND payment_status = 'paid' AND DATE(created_at) BETWEEN %s AND %s",
        $rid, $from, $to
    ) );
    $refund = (float) $wpdb->get_var( $wpdb->prepare(
        "SELECT COALESCE(SUM(refund_amount),0) FROM {$p}qrrs_orders
         WHERE restaurant_id = %d AND payment_status = 'refunded' AND DATE(refunded_at) BETWEEN %s AND %s",
        $rid, $from, $to
    ) );
    $__costing = (string) $wpdb->get_var( $wpdb->prepare( "SELECT costing_mode FROM {$p}qrrs_restaurants WHERE id = %d", $rid ) );
    if ( 'fixed' === $__costing ) {
        // Fixed-rate outlet: cost is the making cost saved on each sold line (at the time of sale).
        $food = $wpdb->get_row( $wpdb->prepare(
            "SELECT COALESCE(SUM(oi.making_cost * oi.quantity),0) AS cost
             FROM {$p}qrrs_order_items oi
             INNER JOIN {$p}qrrs_orders o ON o.id = oi.order_id
             WHERE o.restaurant_id = %d AND o.payment_status = 'paid' AND DATE(o.created_at) BETWEEN %s AND %s",
            $rid, $from, $to
        ) );
    } else {
        $food = $wpdb->get_row( $wpdb->prepare(
            "SELECT COALESCE(SUM(CASE WHEN movement_type = 'sale' THEN quantity_out * unit_cost
                                      WHEN movement_type = 'sale_reversal' THEN -quantity_in * unit_cost ELSE 0 END),0) AS cost
             FROM {$p}qrrs_stock_movements
             WHERE restaurant_id = %d AND movement_type IN ('sale','sale_reversal') AND DATE(created_at) BETWEEN %s AND %s",
            $rid, $from, $to
        ) );
    }
    $exp_rows = $wpdb->get_results( $wpdb->prepare(
        "SELECT category, COALESCE(SUM(amount),0) AS total FROM {$p}qrrs_expenses
         WHERE restaurant_id = %d AND expense_date BETWEEN %s AND %s GROUP BY category ORDER BY total DESC",
        $rid, $from, $to
    ) );
    $exp_total = 0.0; foreach ( $exp_rows as $e ) { $exp_total += (float) $e->total; }

    $gross     = round( (float) ( $sales->gross ?? 0 ), 2 );
    $net_sales = round( $gross - (float) ( $sales->taxes ?? 0 ) - $refund, 2 );
    $food_cost = round( (float) ( $food->cost ?? 0 ), 2 );
    $gp        = round( $net_sales - $food_cost, 2 );
    $np        = round( $gp - $exp_total, 2 );
    return [
        'bills' => (int) ( $sales->bills ?? 0 ), 'gross' => $gross, 'taxes' => round( (float) ( $sales->taxes ?? 0 ), 2 ),
        'refunds' => round( $refund, 2 ), 'net_sales' => $net_sales, 'food_cost' =>$food_cost,
        'gross_profit' => $gp, 'expenses' => round($exp_total, 2 ), 'exp_rows' => $exp_rows, 'net_profit' =>$np,
    ];
}

add_action( 'admin_post_qrrs_add_expense', function () {
    if ( ! is_user_logged_in() || ! qrrs_menu_allowed( 'accounts.expenses' ) || ! qrrs_can( 'accounts.expense' ) ) wp_die( 'Not allowed.' );
    global $wpdb;
    check_admin_referer( 'qrrs_add_expense' );
    $rid  = intval( qrrs_inventory_get_active_restaurant_id() );
    $date = sanitize_text_field($_POST['expense_date'] ?? '' );
    $cat  = sanitize_text_field($_POST['category'] ?? '' );
    $amt  = round( (float) ($_POST['amount'] ?? 0 ), 2 );
    $note = sanitize_text_field( wp_unslash( $_POST['note'] ?? '' ) );$back = qrrs_pl_back_url();
    if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/',$date ) || ! in_array( $cat, qrrs_pl_expense_categories(), true ) ||$amt <= 0 ) {
        wp_safe_redirect( add_query_arg( 'pl_status', 'bad', $back ) ); exit;
    }
    $wpdb->insert($wpdb->prefix . 'qrrs_expenses', [
        'restaurant_id' => $rid, 'expense_date' => $date, 'category' =>$cat, 'note' => substr( $note, 0, 255 ),
        'amount' => $amt, 'created_by' => get_current_user_id(), 'created_at' => current_time( 'mysql' ),
    ] );
    qrrs_audit( 'expense_added', 'expense', (int) $wpdb->insert_id, [ 'date' => $date, 'category' =>$cat, 'amount' => $amt, 'note' => $note ], $rid );
    wp_safe_redirect( add_query_arg( 'pl_status', 'added', $back ) ); exit;
} );

add_action( 'admin_post_qrrs_delete_expense', function () {
    if ( ! is_user_logged_in() || ! qrrs_menu_allowed( 'accounts.expenses' ) || ! qrrs_can( 'accounts.expense' ) ) wp_die( 'Not allowed.' );
    global $wpdb;
    $id = intval($_POST['expense_id'] ?? 0 );
    check_admin_referer( 'qrrs_delete_expense_' . $id );$rid = intval( qrrs_inventory_get_active_restaurant_id() );
    $row =$wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}qrrs_expenses WHERE id = %d AND restaurant_id = %d", $id,$rid ) );
    if ( $row ) {$wpdb->delete( $wpdb->prefix . 'qrrs_expenses', [ 'id' =>$id ] );
        qrrs_audit( 'expense_deleted', 'expense', $id, [ 'date' => $row->expense_date, 'category' =>$row->category, 'amount' => $row->amount ],$rid );
    }
    wp_safe_redirect( add_query_arg( 'pl_status', 'deleted', qrrs_pl_back_url() ) ); exit;
} );

function qrrs_pl_user_can() {
    return function_exists( 'qrrs_menu_allowed' ) && qrrs_menu_allowed( 'reports.profit' )
        && function_exists( 'qrrs_can' ) && qrrs_can( 'reports.view' );
}

function qrrs_pl_back_url() {
    $from = preg_match( '/^\d{4}-\d{2}-\d{2}$/', $_POST['pl_from'] ?? '' ) ?$_POST['pl_from'] : current_time( 'Y-m-01' );
    $to   = preg_match( '/^\d{4}-\d{2}-\d{2}$/', $_POST['pl_to'] ?? '' )   ?$_POST['pl_to']   : current_time( 'Y-m-d' );
    return add_query_arg( [ 'tab' => 'accounts', 'acc' => 'expenses' ], home_url( '/restaurant-dashboard/' ) );
}

function qrrs_pl_render( $rid ) {
    if ( ! qrrs_pl_user_can() ) {
        echo '<div class="qrrs-card rp-pad20">Profit &amp; Loss is for managers and admins.</div>';
        return;
    }
    $rid   = intval( $rid );
    $today = current_time( 'Y-m-d' );
    $from  = preg_match( '/^\d{4}-\d{2}-\d{2}$/', $_GET['pl_from'] ?? '' ) ? $_GET['pl_from'] : current_time( 'Y-m-01' );
    $to    = preg_match( '/^\d{4}-\d{2}-\d{2}$/', $_GET['pl_to'] ?? '' )   ? $_GET['pl_to']   : $today;
    if ( $to > $today ) $to = $today; // Future date safeguard
    if ( $to < $from ) $to = $from;
    
    // Default range string for Flatpickr
    $date_range_val = $from . ' to ' . $to;

    $d     = qrrs_pl_data( $rid, $from, $to );
    $money = fn( $v ) => number_format( (float) $v, 2 ) . ' ৳';

    $gp_pct   = $d['net_sales'] > 0 ? round( ( $d['gross_profit'] / $d['net_sales'] ) * 100, 1 ) : 0;
    $np_pct   = $d['net_sales'] > 0 ? round( ( $d['net_profit'] / $d['net_sales'] ) * 100, 1 ) : 0;
    $fc_pct   = $d['net_sales'] > 0 ? round( ( $d['food_cost'] / $d['net_sales'] ) * 100, 1 ) : 0;
    $is_loss  = $d['net_profit'] < 0;
    ?>
    <div class="rp-pl-wrapper">

        <!-- Filter & Quick Presets Bar -->
        <div class="rp-pl-filter-card">
            <form method="get" id="qrrs-pl-filter-form" class="rp-toolbar-wide">
                <input type="hidden" name="tab" value="reports">
                <input type="hidden" name="rs" value="profit">
                <!-- Hidden inputs to submit individual From and To dates to PHP -->
                <input type="hidden" id="pl_from" name="pl_from" value="<?php echo esc_attr( $from ); ?>">
                <input type="hidden" id="pl_to" name="pl_to" value="<?php echo esc_attr( $to ); ?>">

                <div class="rp-pl-date-group">
                    <label class="rp-label">Date Range</label>
                    <div class="date-input-wrapper">
                        <input type="text" id="pl-date-range" value="<?php echo esc_attr( $date_range_val ); ?>" class="filter-input date-input-field" placeholder="Select dates..." readonly>
                        <span class="date-input-icon">📅</span>
                    </div>
                </div>

                <button type="submit" class="rp-btn-primary">
                    <i class="fas fa-filter"></i> Show Report
                </button>

                <!-- Quick Date Preset Buttons -->
                <div class="rp-pl-presets">
                    <button type="button" class="rp-preset-btn" data-range="today">Today</button>
                    <button type="button" class="rp-preset-btn" data-range="week">This Week</button>
                    <button type="button" class="rp-preset-btn" data-range="month">This Month</button>
                    <button type="button" class="rp-preset-btn" data-range="last_month">Last Month</button>
                </div>
            </form>

            <!-- Export Buttons -->
            <div class="rp-pl-export-wrap">
                <?php if ( function_exists( 'qrrs_export_buttons' ) ) { qrrs_export_buttons( 'pl-table', 'Profit & Loss', 'Period: ' . $from . ' to ' . $to, 'profit-loss' ); } ?>
            </div>
        </div>

        <!-- 4 KPI Summary Cards -->
        <div class="rp-pl-kpi-grid">
            <div class="rp-pl-kpi-card kpi-blue">
                <div class="rp-pl-kpi-head">
                    <span class="rp-pl-kpi-label">Net Sales</span>
                    <span class="rp-pl-kpi-icon"><i class="fas fa-shopping-bag"></i></span>
                </div>
                <div class="rp-pl-kpi-val"><?php echo $money( $d['net_sales'] ); ?></div>
                <div class="rp-pl-kpi-sub"><?php echo intval( $d['bills'] ); ?> paid bills &bull; Gross: <?php echo $money( $d['gross'] ); ?></div>
            </div>

            <div class="rp-pl-kpi-card kpi-amber">
                <div class="rp-pl-kpi-head">
                    <span class="rp-pl-kpi-label">Food Cost (COGS)</span>
                    <span class="rp-pl-kpi-icon"><i class="fas fa-utensils"></i></span>
                </div>
                <div class="rp-pl-kpi-val"><?php echo $money( $d['food_cost'] ); ?></div>
                <div class="rp-pl-kpi-sub"><?php echo $fc_pct; ?>% of net sales</div>
            </div>

            <div class="rp-pl-kpi-card kpi-purple">
                <div class="rp-pl-kpi-head">
                    <span class="rp-pl-kpi-label">Gross Profit</span>
                    <span class="rp-pl-kpi-icon"><i class="fas fa-chart-line"></i></span>
                </div>
                <div class="rp-pl-kpi-val"><?php echo $money( $d['gross_profit'] ); ?></div>
                <div class="rp-pl-kpi-sub">Gross Margin: <strong><?php echo $gp_pct; ?>%</strong></div>
            </div>

            <div class="rp-pl-kpi-card <?php echo $is_loss ? 'kpi-red' : 'kpi-green'; ?>">
                <div class="rp-pl-kpi-head">
                    <span class="rp-pl-kpi-label"><?php echo $is_loss ? 'Net Loss' : 'Net Profit'; ?></span>
                    <span class="rp-pl-kpi-icon"><i class="fas <?php echo $is_loss ? 'fa-arrow-trend-down' : 'fa-sack-dollar'; ?>"></i></span>
                </div>
                <div class="rp-pl-kpi-val <?php echo $is_loss ? 'rp-neg' : 'rp-good'; ?>"><?php echo $money( $d['net_profit'] ); ?></div>
                <div class="rp-pl-kpi-sub">Net Margin: <strong><?php echo $np_pct; ?>%</strong> &bull; Expenses: <?php echo $money( $d['expenses'] ); ?></div>
            </div>
        </div>

        <!-- Main 2-Column Interactive Layout: Statement Table + Expense Breakdown -->
        <div class="rp-pl-main-grid">

            <!-- Left Column: Income Statement Table -->
            <div class="rp-pl-card">
                <div class="rp-pl-card-header">
                    <h4 class="rp-pl-card-title"><i class="fas fa-file-invoice-dollar"></i> Income Statement</h4>
                    <span class="rp-pl-period-badge"><?php echo esc_html( date( 'M d, Y', strtotime( $from ) ) . ' – ' . date( 'M d, Y', strtotime( $to ) ) ); ?></span>
                </div>

                <!-- Table wrapped inside scrollable container -->
                <div class="rp-table-scroll rp-table-card">
                    <table id="pl-table" class="rp-table rp-pl-table">
                        <tbody>
                            <tr class="rp-row">
                                <td class="rp-td rp-pad9">Gross Sales (<?php echo intval( $d['bills'] ); ?> paid bills)</td>
                                <td class="rp-td rp-pad9 rp-right rp-bold"><?php echo $money( $d['gross'] ); ?></td>
                            </tr>
                            <tr class="rp-row">
                                <td class="rp-td rp-pad9 rp-muted rp-pl-indent">Less: VAT &amp; Service Charge</td>
                                <td class="rp-td rp-pad9 rp-right rp-muted">− <?php echo $money( $d['taxes'] ); ?></td>
                            </tr>
                            <tr class="rp-row">
                                <td class="rp-td rp-pad9 rp-muted rp-pl-indent">Less: Customer Refunds</td>
                                <td class="rp-td rp-pad9 rp-right rp-neg">− <?php echo $money( $d['refunds'] ); ?></td>
                            </tr>
                            <tr class="rp-row-subtotal">
                                <td class="rp-td rp-pad9 rp-bold">Net Sales</td>
                                <td class="rp-td rp-pad9 rp-right rp-bold"><?php echo $money( $d['net_sales'] ); ?></td>
                            </tr>
                            <tr class="rp-row">
                                <td class="rp-td rp-pad9 rp-muted rp-pl-indent">Less: Food Cost (Ingredients Consumed)</td>
                                <td class="rp-td rp-pad9 rp-right rp-muted">− <?php echo $money( $d['food_cost'] ); ?></td>
                            </tr>
                            <tr class="rp-row-subtotal">
                                <td class="rp-td rp-pad9 rp-bold">Gross Profit <span class="rp-pl-margin-pill"><?php echo $gp_pct; ?>%</span></td>
                                <td class="rp-td rp-pad9 rp-right rp-bold"><?php echo $money( $d['gross_profit'] ); ?></td>
                            </tr>
                            <tr class="rp-row">
                                <td class="rp-td rp-pad9 rp-muted rp-pl-indent">Less: Operating Expenses</td>
                                <td class="rp-td rp-pad9 rp-right rp-muted">− <?php echo $money( $d['expenses'] ); ?></td>
                            </tr>
                            <tr class="rp-row-final <?php echo $is_loss ? 'is-loss' : 'is-profit'; ?>">
                                <td class="rp-td rp-total-cell"><?php echo $is_loss ? 'Net Loss' : 'Net Profit'; ?></td>
                                <td class="rp-td rp-total-cell rp-right <?php echo $is_loss ? 'rp-neg' : 'rp-good'; ?>"><?php echo $money( $d['net_profit'] ); ?></td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <div class="rp-pl-footer-note">
                    <i class="fas fa-info-circle"></i>
                    <span>Operating expenses are managed under the <strong>Accounts &amp; HR &rarr; Expenses</strong> menu.</span>
                </div>
            </div>

            <!-- Right Column: Expense Breakdown Visual Card -->
            <div class="rp-pl-card">
                <div class="rp-pl-card-header">
                    <h4 class="rp-pl-card-title"><i class="fas fa-chart-pie"></i> Expense Breakdown</h4>
                    <span class="rp-pl-exp-total"><?php echo $money( $d['expenses'] ); ?></span>
                </div>

                <?php if ( empty( $d['exp_rows'] ) ) : ?>
                    <div class="rp-empty">
                        <i class="fas fa-receipt rp-pl-empty-icon"></i>
                        <p>No operating expenses recorded for this period.</p>
                    </div>
                <?php else : ?>
                    <div class="rp-pl-exp-list">
                        <?php foreach ( $d['exp_rows'] as $exp ) :
                            $cat_amt = (float) $exp->total;
                            $cat_pct = $d['expenses'] > 0 ? round( ( $cat_amt / $d['expenses'] ) * 100, 1 ) : 0;
                        ?>
                            <div class="rp-pl-exp-item">
                                <div class="rp-pl-exp-meta">
                                    <span class="rp-pl-exp-cat"><?php echo esc_html( $exp->category ); ?></span>
                                    <span class="rp-pl-exp-val"><?php echo $money( $cat_amt ); ?> <small class="rp-muted">(<?php echo $cat_pct; ?>%)</small></span>
                                </div>
                                <div class="rp-pl-exp-track">
                                    <div class="rp-pl-exp-fill" style="width: <?php echo $cat_pct; ?>%;"></div>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>

        </div>
    </div>

    <script>
    jQuery(document).ready(function($) {
        // Initialize Flatpickr range picker with maxDate restriction to today
        $("#pl-date-range").flatpickr({
            mode: "range",
            dateFormat: "Y-m-d",
            maxDate: "today", // আজকের পরের তারিখ পুরোপুরি বন্ধ রাখা হলো
            onChange: function(selectedDates, dateStr, instance) {
                if (selectedDates.length === 2) {
                    var formatDate = function(d) {
                        var month = '' + (d.getMonth() + 1),
                            day = '' + d.getDate(),
                            year = d.getFullYear();
                        if (month.length < 2) month = '0' + month;
                        if (day.length < 2) day = '0' + day;
                        return [year, month, day].join('-');
                    };
                    $('#pl_from').val(formatDate(selectedDates[0]));
                    $('#pl_to').val(formatDate(selectedDates[1]));
                }
            }
        });

        // Quick Date Presets Handler
        var presetBtns = document.querySelectorAll('.rp-preset-btn');
        var fromInput  = document.getElementById('pl_from');
        var toInput    = document.getElementById('pl_to');
        var form       = document.getElementById('qrrs-pl-filter-form');
        var fpInstance = document.querySelector("#pl-date-range") ? document.querySelector("#pl-date-range")._flatpickr : null;

        if (!presetBtns.length || !fromInput || !toInput || !form) return;

        function fmtDate(d) {
            var m = '' + (d.getMonth() + 1),
                day = '' + d.getDate(),
                y = d.getFullYear();
            if (m.length < 2) m = '0' + m;
            if (day.length < 2) day = '0' + day;
            return [y, m, day].join('-');
        }

        presetBtns.forEach(function(btn) {
            btn.addEventListener('click', function() {
                var range = this.getAttribute('data-range');
                var now   = new Date();
                var start = new Date();
                var end   = new Date();

                if (range === 'today') {
                    // start and end are today
                } else if (range === 'week') {
                    var day = now.getDay();
                    start.setDate(now.getDate() - day);
                } else if (range === 'month') {
                    start = new Date(now.getFullYear(), now.getMonth(), 1);
                } else if (range === 'last_month') {
                    start = new Date(now.getFullYear(), now.getMonth() - 1, 1);
                    end   = new Date(now.getFullYear(), now.getMonth(), 0);
                }

                var sStr = fmtDate(start);
                var eStr = fmtDate(end);

                fromInput.value = sStr;
                toInput.value   = eStr;
                
                if (fpInstance) {
                    fpInstance.setDate([sStr, eStr], true);
                }
                
                form.submit();
            });
        });
    });
    </script>
    <?php
}