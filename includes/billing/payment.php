<?php
if ( ! defined( 'ABSPATH' ) ) exit;

global $wpdb;
$orders_table = $wpdb->prefix . 'qrrs_orders';
$items_table  = $wpdb->prefix . 'qrrs_order_items';
$today        = current_time('Y-m-d');

/**
 * Restaurant ID Logic (Admin Session + Staff Logic)
 */
$active_res_id = function_exists( 'qrrs_inventory_get_active_restaurant_id' )
    ? intval( qrrs_inventory_get_active_restaurant_id() )
    : intval( get_user_meta( get_current_user_id(), 'assigned_restaurant', true ) );

// Online orders waiting for their advance payment to be verified.
if ( defined( 'QRRS_PATH' ) ) { include QRRS_PATH . 'includes/billing/advance-verify.php'; }

if (!$active_res_id) {
    echo '<div class="billing-empty-notice"><h3>❌ Please select a restaurant from the dashboard first.</h3></div>';
    return;
}

if ( function_exists( 'qrrs_sync_payment_lines' ) && ! empty( $active_res_id ) ) {
    qrrs_sync_payment_lines( intval( $active_res_id ) );
}

if ( isset($_POST['complete_order_id']) && ( ! function_exists( 'qrrs_can' ) || qrrs_can( 'billing.settle' ) ) ) {
    $order_to_complete = intval($_POST['complete_order_id']);
    $GLOBALS['qrrs_auto_bill_id'] = $order_to_complete;
    $discount_type     = sanitize_text_field($_POST['discount_type'] ?? 'none');
    $discount_value    = floatval($_POST['discount_value'] ?? 0);
    if ( function_exists( 'qrrs_can' ) && ! qrrs_can( 'billing.discount' ) ) {
        $discount_type  = 'none';
        $discount_value = 0;
    }
    $payment_method  = sanitize_text_field($_POST['payment_method'] ?? 'cash');
    $amount_received = floatval($_POST['amount_received'] ?? 0);
    if ( function_exists( 'qrrs_payments_sum' ) && qrrs_payments_sum( $order_to_complete ) > 0 ) {
        $payment_method  = qrrs_payments_label( $order_to_complete );
        $amount_received = qrrs_payments_sum( $order_to_complete );
    }

    $orig_order = $wpdb->get_row($wpdb->prepare(
        "SELECT grand_total FROM $orders_table WHERE id = %d AND restaurant_id = %d",
        $order_to_complete, $active_res_id
    ));

    // Credit (বাকিতে): the unpaid part of the bill goes to Customer due
    $credit_on    = ( isset( $_POST['credit_flag'] ) && '1' === $_POST['credit_flag'] && ( ! function_exists( 'qrrs_can' ) || qrrs_can( 'billing.credit' ) ) );
    $credit_name  = sanitize_text_field( wp_unslash( $_POST['credit_name'] ?? '' ) );
    $credit_phone = function_exists( 'qrrs_normalize_phone' ) ? qrrs_normalize_phone( sanitize_text_field( wp_unslash( $_POST['credit_phone'] ?? '' ) ) ) : '';
    if ( mb_strlen( trim( $credit_name ) ) < 2 ) {
        $credit_on = false;
    }

    if ( $orig_order && ( $credit_on || ! ( function_exists( 'qrrs_split_insufficient' ) && qrrs_split_insufficient( $order_to_complete, $orig_order->grand_total, $discount_type, $discount_value ) ) ) ) {
        $grand_total     = floatval($orig_order->grand_total);
        $discount_amount = 0;

        if ($discount_type === 'percent') {
            $discount_value  = min(max($discount_value, 0), 100);
            $discount_amount = round($grand_total * $discount_value / 100, 2);
        } elseif ($discount_type === 'flat') {
            $discount_amount = min(max($discount_value, 0), $grand_total);
        }

        $exact_total     = round($grand_total - $discount_amount, 2);
        $final_total     = round($exact_total);
        $rounding_amount = round($final_total - $exact_total, 2);

        $cash_returned = 0;
        if ($amount_received > $final_total) {
            $cash_returned = $amount_received - $final_total;
        }

        $collect_method = $payment_method;
        if ( $credit_on && round( $final_total - min( $final_total, $amount_received ), 2 ) > 0.005 && mb_strlen( trim( $credit_name ) ) >= 2 ) {
            $payment_method = 'credit';
        }

        // Self-service orders: after the counter payment, the kitchen takes over
        $cur_src       = (string) $wpdb->get_var( $wpdb->prepare( "SELECT order_source FROM $orders_table WHERE id = %d", $order_to_complete ) );
        $cur_status    = (string) $wpdb->get_var( $wpdb->prepare( "SELECT order_status FROM $orders_table WHERE id = %d", $order_to_complete ) );
        $was_self      = ( 'self' === $cur_src && 'awaiting_payment' === $cur_status );
        $settle_status = 'completed';
        if ( $was_self ) {
            $ks_s = qrrs_get_restaurant_kitchen_settings( $active_res_id );
            $settle_status = ( 'ready_food' === ( $ks_s['mode'] ?? '' ) ) ? 'ready' : 'pending';
        }

        $wpdb->update(
            $orders_table,
            array(
                'order_status'    => $settle_status,
                'payment_status'  => 'paid',
                'discount_amount' => $discount_amount,
                'final_total'     => $final_total,
                'payment_method'  => $payment_method,
                'rounding_amount' => $rounding_amount,
                'amount_received' => $amount_received,
                'cash_returned'   => $cash_returned,
            ),
            array('id' => $order_to_complete, 'restaurant_id' => $active_res_id),
            array('%s', '%s', '%f', '%f', '%s', '%f', '%f', '%f'),
            array('%d', '%d')
        );

        // Record the payment as a line (single payment too)
        $existing_lines = (float) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(SUM(amount),0) FROM {$wpdb->prefix}qrrs_payments WHERE order_id = %d", intval( $order_to_complete ) ) );
        if ( $existing_lines <= 0.005 && ( ! $credit_on || min( $final_total, $amount_received ) > 0.005 ) ) {
            $line_method = array_key_exists( $collect_method, qrrs_payment_methods() ) ? $collect_method : 'other';
            $wpdb->insert( $wpdb->prefix . 'qrrs_payments', [
                'order_id'      => $order_to_complete,
                'restaurant_id' => intval( $active_res_id ),
                'method'        => $line_method,
                'amount'        => ( $credit_on ? min( $final_total, $amount_received ) : $final_total ),
                'reference'     => '',
                'created_by'    => get_current_user_id(),
                'created_at'    => current_time( 'mysql' ),
            ] );
            if ( $wpdb->last_error ) {
                error_log( 'QRRS: payment line not saved for order ' . $order_to_complete . ': ' . $wpdb->last_error );
            }
        }

        if ( $credit_on ) {
            $due_amt = round( $final_total - min( $final_total, $amount_received ), 2 );
            if ( $due_amt > 0.005 && function_exists( 'qrrs_due_key' ) ) {
                $wpdb->insert( $wpdb->prefix . 'qrrs_dues', [
                    'restaurant_id' => intval( $active_res_id ),
                    'customer_key'  => qrrs_due_key( $credit_name, $credit_phone ),
                    'customer_name' => substr( $credit_name, 0, 150 ),
                    'phone'         => substr( (string) $credit_phone, 0, 20 ),
                    'amount'        => $due_amt,
                    'note'          => 'Credit bill #' . $order_to_complete,
                    'order_id'      => intval( $order_to_complete ),
                    'due_on'        => current_time( 'Y-m-d' ),
                    'created_by'    => get_current_user_id(),
                    'created_at'    => current_time( 'mysql' ),
                ] );
                qrrs_audit( 'bill_on_credit', 'order', $order_to_complete, [ 'amount' => $due_amt, 'customer' => $credit_name, 'phone' => $credit_phone ], intval( $active_res_id ) );
            }
        }
        ?>
        <script>
            document.addEventListener('DOMContentLoaded', function() {
                showToastPopup("✅ Payment via <?php echo esc_js(ucfirst($payment_method)); ?> settled successfully!");
            });
        </script>
        <?php
    }
}

$billing_stats = $wpdb->get_row($wpdb->prepare("
    SELECT 
        COUNT(id) as total_orders,
        SUM(CASE WHEN order_status IN ('pending', 'processing') THEN 1 ELSE 0 END) as pending_orders,
        SUM(CASE WHEN order_status = 'completed' THEN COALESCE(final_total, grand_total) ELSE 0 END) as total_collection,
        SUM(CASE WHEN order_status IN ('settle_bill', 'billing', 'out_for_delivery', 'delivered') AND COALESCE(payment_status,'') <> 'paid' THEN grand_total ELSE 0 END) as pending_collection,
        AVG(CASE WHEN payment_status = 'paid' THEN COALESCE(final_total, grand_total) END) as avg_order
    FROM $orders_table 
    WHERE restaurant_id = %d AND DATE(created_at) = %s", $active_res_id, $today));

$bill_cash_today = (float) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(SUM(amount),0) FROM {$wpdb->prefix}qrrs_payments WHERE restaurant_id = %d AND DATE(created_at) = %s", intval( $active_res_id ), $today ) );
$due_in_today    = (float) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(SUM(amount),0) FROM {$wpdb->prefix}qrrs_due_payments WHERE restaurant_id = %d AND paid_on = %s", intval( $active_res_id ), $today ) );
$credit_today    = (float) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(SUM(amount),0) FROM {$wpdb->prefix}qrrs_dues WHERE restaurant_id = %d AND order_id > 0 AND DATE(created_at) = %s", intval( $active_res_id ), $today ) );
$due_outstanding = (float) $wpdb->get_var( $wpdb->prepare( "SELECT (SELECT COALESCE(SUM(amount),0) FROM {$wpdb->prefix}qrrs_dues WHERE restaurant_id = %d) - (SELECT COALESCE(SUM(amount),0) FROM {$wpdb->prefix}qrrs_due_payments WHERE restaurant_id = %d)", intval( $active_res_id ), intval( $active_res_id ) ) );
$cash_in_today   = $bill_cash_today + $due_in_today;

$settle_orders = $wpdb->get_results($wpdb->prepare(
    "SELECT id, table_name, grand_total, created_at, order_status 
    FROM $orders_table 
    WHERE restaurant_id = %d 
    AND order_status IN ('settle_bill', 'billing', 'out_for_delivery', 'delivered') AND COALESCE(payment_status,'') <> 'paid' 
    AND DATE(created_at) = %s 
    ORDER BY FIELD(order_status, 'billing', 'settle_bill', 'delivered', 'out_for_delivery', 'ready', 'served'), id DESC",
    $active_res_id, $today
));

$selected_order_id = isset($_GET['order_id']) ? intval($_GET['order_id']) : 0;
?>

<!-- Success Toast Popup -->
<div id="qrrs-toast-success" class="qrrs-billing-toast" role="status" aria-live="polite">
    <span id="toast-message"></span>
</div>

<div class="billing-container">
    <div class="billing-page-header">
        <h2 class="billing-page-title">
            <span class="material-icons-outlined">point_of_sale</span>
            Billing &amp; POS System (<?php echo esc_html(date('d M, Y', strtotime($today))); ?>)
        </h2>
    </div>

    <div class="billing-stats-grid">
        <div class="b-stat-card b-total"><small>Today's Total Orders</small><strong><?php echo intval( $billing_stats->total_orders ?: 0 ); ?></strong></div>
        <div class="b-stat-card b-collection"><small>Total Collection</small><strong><?php echo number_format( round( $cash_in_today ), 2 ); ?> ৳</strong></div>
        <div class="b-stat-card b-pending-cash"><small>Pending Collection</small><strong><?php echo number_format( round( (float) $billing_stats->pending_collection ), 2 ); ?> ৳</strong></div>
        <div class="b-stat-card b-avg"><small>Avg. Order Value</small><strong><?php echo number_format( round( (float) $billing_stats->avg_order, 2 ), 2 ); ?> ৳</strong></div>
        <div class="b-stat-card b-credit"><small>Credit Given Today (বাকি)</small><strong><?php echo number_format( round( $credit_today ), 2 ); ?> ৳</strong></div>
        <div class="b-stat-card b-due"><small>Customer Due Outstanding</small><strong><?php echo number_format( round( $due_outstanding ), 2 ); ?> ৳</strong></div>
    </div>

    <div class="billing-main-wrapper">
        <div class="order-selection-list">
            <div class="settle-list-header">
                <h4 class="settle-list-title">Orders for Settle</h4>
                <?php if ($settle_orders): ?>
                    <input type="text" id="qrrsSettleSearch" class="settle-search-input" placeholder="Search table or invoice...">
                <?php endif; ?>
            </div>

            <?php
            if ($settle_orders):
                foreach ($settle_orders as $so):
                    $inv_no = '#' . date('Ym', strtotime($so->created_at)) . str_pad($so->id, 4, '0', STR_PAD_LEFT);
                    $is_selected = ($selected_order_id === intval($so->id));
            ?>
                <div onclick="window.location.href='?tab=billing&order_id=<?php echo intval($so->id); ?>'"
                     class="settle-order-card<?php echo $is_selected ? ' is-selected' : ''; ?>"
                     data-search="<?php echo esc_attr(strtolower($so->table_name . ' ' . $inv_no . ' ' . $so->order_status)); ?>">
                    <div class="settle-card-top">
                        <strong class="settle-table-name"><?php echo esc_html($so->table_name); ?></strong>
                        <span class="settle-amount"><?php echo number_format(round($so->grand_total), 2); ?> ৳</span>
                    </div>
                    <div class="settle-card-bottom">
                        <small class="settle-meta">Order: <?php echo esc_html($inv_no); ?> | Status: <?php echo esc_html($so->order_status); ?></small>
                        <button type="button" onclick="printBillingReceipt()" class="btn-invoice-print">🖨️ Print Bill</button>
                    </div>
                </div>
            <?php
                endforeach;
            else:
            ?>
                <div class="settle-empty-state">No served orders waiting for payment.</div>
            <?php endif; ?>
        </div>

        <div class="billing-form-area" id="billing-invoice-render">
            <?php if ($selected_order_id):
                $order = $wpdb->get_row($wpdb->prepare(
                    "SELECT * FROM $orders_table WHERE id = %d AND restaurant_id = %d",
                    $selected_order_id, $active_res_id
                ));
                if ($order):
                    $items = $wpdb->get_results($wpdb->prepare("SELECT * FROM $items_table WHERE order_id = %d", $selected_order_id));
                    $full_invoice_no = '#' . date('Ym', strtotime($order->created_at)) . str_pad($order->id, 4, '0', STR_PAD_LEFT);
                    $original_grand = $order->grand_total;
                    $rounded_grand  = round($original_grand);
                    $adjustment     = $rounded_grand - $original_grand;
            ?>

            <div class="no-print">
                <div class="invoice-head-row">
                    <h3 class="invoice-title">
                        <span class="invoice-number">Invoice <?php echo esc_html($full_invoice_no); ?></span>
                        <span class="invoice-table-title"><?php echo esc_html($order->table_name); ?></span>
                    </h3>
                    <button type="button" onclick="printBillingReceipt()" class="btn-invoice-print">🖨️ Print Bill</button>
                </div>

                <hr class="invoice-divider">

                <div class="invoice-scroll-body">
                    <div id="invoice-items-load">
                        <?php foreach ($items as $item): ?>
                            <div class="invoice-item-row">
                                <span><?php echo esc_html($item->item_name); ?> (x<?php echo intval($item->quantity); ?>)</span>
                                <strong><?php echo number_format($item->price * $item->quantity, 2); ?> ৳</strong>
                            </div>
                        <?php endforeach; ?>
                    </div>

                    <div class="invoice-totals-box">
                        <div class="invoice-total-line">
                            <span>Subtotal</span><span><?php echo number_format($order->total_amount, 2); ?> ৳</span>
                        </div>

                        <?php if ($order->tax_amount > 0): ?>
                        <div class="invoice-total-line">
                            <span>VAT</span><span><?php echo number_format($order->tax_amount, 2); ?> ৳</span>
                        </div>
                        <?php endif; ?>

                        <?php if ($order->service_charge > 0): ?>
                        <div class="invoice-total-line">
                            <span>Service Charge</span><span><?php echo number_format($order->service_charge, 2); ?> ৳</span>
                        </div>
                        <?php endif; ?>

                        <div class="invoice-total-line is-italic">
                            <span>Adjustment (<?php echo ($adjustment >= 0) ? '+' : '-'; ?>)</span>
                            <span><?php echo number_format(abs($adjustment), 2); ?> ৳</span>
                        </div>

                        <div class="invoice-grand-line">
                            <span>Grand Total</span>
                            <span><?php echo number_format($rounded_grand, 2); ?> ৳</span>
                        </div>
                    </div>

                    <div class="invoice-actions-row">
                        <button type="button"
                            class="btn-collect-settle"
                            onclick="openPaymentModal(<?php echo intval($selected_order_id); ?>, <?php echo floatval($order->grand_total); ?>, '<?php echo esc_js($full_invoice_no); ?>', '<?php echo esc_js($order->table_name); ?>')">
                            💳 COLLECT PAYMENT &amp; SETTLE
                        </button>
                        <?php if ( function_exists( 'qrrs_void_button_html' ) ) { qrrs_void_button_html( $order ); } ?>
                    </div>
                </div>
            </div>

            <!-- Thermal POS Print Layout -->
            <div id="pos-print-area" class="print-only">
                <div style="width: 100%; font-family: 'Courier New', Courier, monospace; color: #000;">
                    <?php
                    $base_path   = plugin_dir_path( dirname( __FILE__, 2 ) );
                    $header_path = $base_path . 'templates/partials/header.php';
                    $footer_path = $base_path . 'templates/partials/footer.php';

                    if ( file_exists( $header_path ) ) {
                        include $header_path;
                    } else {
                        echo "<h2 style='text-align:center;'>RESTAURANT BILL</h2>";
                    }
                    ?>

                    <div style="text-align: center; margin-bottom: 10px; border-bottom: 1px dashed #000; padding-bottom: 5px;">
                        <h4 style="margin: 5px 0; font-size: 16px;"><?php echo esc_html($order->table_name); ?></h4>
                        <?php if ( ! empty( $order->token_no ) ) : ?>
                        <div style="margin: 8px 0 4px;">
                            <div style="font-size: 12px;">TOKEN</div>
                            <div style="font-size: 34px; font-weight: bold; letter-spacing: 2px;"><?php echo esc_html( $order->token_no ); ?></div>
                            <div style="font-size: 11px;"><?php echo esc_html( $order->token_date ); ?></div>
                        </div>
                        <?php endif; ?>
                        <div style="font-size: 12px;">
                            <span>Inv: <?php echo esc_html($full_invoice_no); ?></span><br>
                            <span>Date: <?php echo date('d-m-Y h:i A', strtotime($order->created_at)); ?></span>
                        </div>
                    </div>

                    <table style="width: 100%; border-collapse: collapse; font-size: 13px;">
                        <thead>
                            <tr style="border-bottom: 1px dashed #000;">
                                <th style="text-align: left; padding: 5px 0;">Item</th>
                                <th style="text-align: center;">Qty</th>
                                <th style="text-align: right;">Total</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach($items as $item): ?>
                            <tr>
                                <td style="padding: 5px 0; line-height: 1.2;"><?php echo esc_html($item->item_name); ?></td>
                                <td style="text-align: center;"><?php echo intval($item->quantity); ?></td>
                                <td style="text-align: right;"><?php echo number_format($item->price * $item->quantity, 2); ?></td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>

                    <div style="margin-top:10px; font-size: 13px; border-top: 1px dashed #000; padding-top:5px;">
                        <div style="display:flex; justify-content:space-between;">
                            <span>Subtotal:</span><span><?php echo number_format($order->total_amount, 2); ?></span>
                        </div>

                        <?php if($order->tax_amount > 0): ?>
                            <div style="display:flex; justify-content:space-between;">
                                <span>VAT:</span><span><?php echo number_format($order->tax_amount, 2); ?></span>
                            </div>
                        <?php endif; ?>

                        <?php if($order->service_charge > 0): ?>
                            <div style="display:flex; justify-content:space-between;">
                                <span>S. Charge:</span><span><?php echo number_format($order->service_charge, 2); ?></span>
                            </div>
                        <?php endif; ?>

                        <div style="display:flex; justify-content:space-between; font-style: italic;">
                            <span>Adjustment:</span>
                            <span><?php echo ($adjustment >= 0 ? '+' : '-') . number_format(abs($adjustment), 2); ?></span>
                        </div>

                        <div style="display:flex; justify-content:space-between; font-weight:bold; font-size:16px; margin-top:5px; border-top: 1px double #000; padding-top:5px;">
                            <span>Total:</span><span><?php echo number_format($rounded_grand, 2); ?> ৳</span>
                        </div>
                    </div>

                    <?php if ( file_exists( $footer_path ) ) include $footer_path; ?>
                </div>
            </div>
                <?php endif; ?>
            <?php else: ?>
                <div class="billing-placeholder-box">
                    <span class="material-icons-outlined">receipt_long</span>
                    <strong>Select an order from the left list to view bill &amp; settle payment</strong>
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<!-- ===================== PAYMENT MODAL ===================== -->
<div id="qrrs-payment-modal" class="qrrs-pay-modal" role="dialog" aria-modal="true" aria-labelledby="modal-inv-label">
    <div class="qrrs-pay-modal-box">
        <button type="button" onclick="closePaymentModal()" class="pay-modal-close" aria-label="Close payment modal">✕</button>

        <div class="pay-modal-header">
            <p class="pay-modal-inv" id="modal-inv-label">Invoice —</p>
            <p class="pay-modal-grand">
                Grand Total: <span id="modal-grand-display" class="pay-modal-grand-val"></span>
            </p>
        </div>

        <!-- Discount Section -->
        <div class="pay-section-card">
            <p class="pay-section-label">Discount</p>
            <div class="discount-type-row">
                <button type="button" id="btn-discount-percent" class="discount-type-btn is-active" onclick="setDiscountType('percent')">
                    % Percentage
                </button>
                <button type="button" id="btn-discount-flat" class="discount-type-btn" onclick="setDiscountType('flat')">
                    ৳ Flat Amount
                </button>
            </div>
            <div class="discount-input-row">
                <input type="number" id="discount-value-input" class="pay-input-small" min="0" value="0" placeholder="0" oninput="recalculate()">
                <span id="discount-unit-label" class="pay-muted-text">%</span>
                <span class="pay-muted-text">→ Discount: <strong id="discount-amount-display" class="pay-strong-text">0.00 ৳</strong></span>
            </div>
        </div>

        <!-- Payable Amount -->
        <div class="payable-banner">
            <span class="payable-banner-label">Payable Amount</span>
            <span id="payable-amount-display" class="payable-banner-val">0.00 ৳</span>
        </div>

        <!-- Payment Method -->
        <p class="pay-section-label">Payment Method</p>
        <div class="payment-methods-grid" id="payment-methods">
            <?php foreach (['cash' => '💵 Cash', 'card' => '💳 Card', 'bkash' => '🔴 bKash', 'nagad' => '🟠 Nagad'] as $val => $label): ?>
                <button type="button" class="pay-method-btn" data-method="<?php echo esc_attr($val); ?>" onclick="setPaymentMethod('<?php echo esc_js($val); ?>')">
                    <?php echo esc_html($label); ?>
                </button>
            <?php endforeach; ?>
        </div>

        <!-- Amount Received + Quick Cash Chips -->
        <p class="pay-section-label">Amount Received</p>
        <div class="quick-cash-row">
            <button type="button" class="quick-cash-chip" onclick="fillExactPayable()">Exact</button>
            <button type="button" class="quick-cash-chip" onclick="fillQuickCash(500)">500 ৳</button>
            <button type="button" class="quick-cash-chip" onclick="fillQuickCash(1000)">1,000 ৳</button>
        </div>
        <input type="number" id="amount-received-input" class="pay-amount-input" min="0" step="0.01" placeholder="0.00" oninput="calcChange()">

        <!-- Change -->
        <div id="change-row" class="change-banner">
            <span class="change-banner-label">Change to Return</span>
            <strong id="change-display" class="change-banner-val">0.00 ৳</strong>
        </div>

        <!-- Split & Credit Controls -->
        <?php $split_lines_arr = function_exists( 'qrrs_payment_lines_for_js' ) ? qrrs_payment_lines_for_js( $selected_order_id ) : []; ?>
        <div id="split-area" class="split-area">
            <button type="button" id="split-toggle" class="btn-split-toggle" onclick="splitStart()">✂ Split</button>
            <div id="split-ref-wrap" class="split-ref-wrap">
                <input type="text" id="split-ref" class="pay-text-input" maxlength="100" placeholder="Trx ID (required for bKash / Nagad / Rocket / Card)">
            </div>
            <div id="split-msg" class="split-msg"></div>
            <div id="split-lines" class="split-lines"></div>
        </div>

        <div id="credit-area" class="credit-area">
            <button type="button" id="credit-toggle" class="btn-credit-toggle" onclick="creditToggle()">📝 বাকিতে (Credit)</button>
            <div id="credit-box" class="credit-box">
                <div class="credit-box-title">Unpaid part of the bill goes to Customer due</div>
                <input type="text" id="credit-name" class="pay-text-input pay-text-input--mb" maxlength="150" placeholder="Customer name *">
                <input type="text" id="credit-phone" class="pay-text-input" maxlength="20" placeholder="Mobile (optional, 01XXXXXXXXX)">
                <div id="credit-amt" class="credit-amt-label"></div>
                <button type="button" onclick="creditToggle()" class="btn-credit-cancel">Cancel credit</button>
            </div>
        </div>

        <form method="POST" action="?tab=billing" id="payment-confirm-form">
            <input type="hidden" name="complete_order_id" id="hidden-order-id">
            <input type="hidden" name="discount_type"     id="hidden-discount-type"   value="none">
            <input type="hidden" name="discount_value"    id="hidden-discount-value"  value="0">
            <input type="hidden" name="payment_method"    id="hidden-payment-method"  value="cash">
            <input type="hidden" name="amount_received"   id="hidden-amount-received" value="0">

            <button type="submit" id="confirm-payment-btn" class="btn-confirm-payment">
                ✅ Confirm Payment &amp; Settle
            </button>
        </form>
    </div>
</div>

<!-- Custom Alert Modal -->
<div id="manager-custom-alert" class="v-modal" role="alertdialog" aria-modal="true">
    <div class="v-modal-box">
        <div class="v-modal-icon v-modal-icon--warn">⚠</div>
        <h3 class="v-modal-title">Attention</h3>
        <p id="custom-alert-msg" class="v-modal-msg"></p>
        <button type="button" onclick="closeCustomAlert()" class="v-modal-btn-primary">OK</button>
    </div>
</div>

<!-- Custom Confirm Modal -->
<div id="manager-custom-confirm" class="v-modal" role="alertdialog" aria-modal="true">
    <div class="v-modal-box warning-flash">
        <div class="v-modal-icon v-modal-icon--short blink">❓</div>
        <h3 class="v-modal-title v-modal-title--danger blink">Short Payment</h3>
        <p id="custom-confirm-msg" class="v-modal-msg"></p>
        <div class="v-modal-actions">
            <button type="button" onclick="closeCustomConfirm(false)" class="v-modal-btn-secondary">Cancel</button>
        </div>
    </div>
</div>

<script>
var _grandTotal    = 0;
var _discountType  = 'percent';
var _paymentMethod = 'cash';

// Search filter in Orders for Settle list
var settleSearchEl = document.getElementById('qrrsSettleSearch');
if (settleSearchEl) {
    settleSearchEl.addEventListener('input', function() {
        var q = (this.value || '').toLowerCase().trim();
        document.querySelectorAll('.settle-order-card').forEach(function(card) {
            var text = card.getAttribute('data-search') || '';
            card.classList.toggle('is-hidden', q !== '' && text.indexOf(q) === -1);
        });
    });
}

function fillExactPayable() {
    var payable = splitPayable();
    var remaining = Math.max(0, Math.round((payable - _splitTotal) * 100) / 100);
    document.getElementById('amount-received-input').value = remaining > 0 ? remaining : payable;
    calcChange();
}

function fillQuickCash(amount) {
    document.getElementById('amount-received-input').value = amount;
    calcChange();
}

function openPaymentModal(orderId, grandTotal, invNo, tableName) {
    _grandTotal    = Math.round(grandTotal);
    _discountType  = 'percent';
    _paymentMethod = 'cash';

    document.getElementById('modal-inv-label').textContent = 'Invoice ' + invNo + ' — ' + tableName;
    document.getElementById('modal-grand-display').textContent = _grandTotal.toFixed(2) + ' ৳';

    document.getElementById('hidden-order-id').value = orderId;
    document.getElementById('discount-value-input').value = 0;
    document.getElementById('amount-received-input').value = '';

    setDiscountType('percent');
    setPaymentMethod('cash');
    recalculate();

    document.getElementById('qrrs-payment-modal').classList.add('is-open');
    setTimeout(function() {
        document.getElementById('amount-received-input').focus();
    }, 60);
}

function closePaymentModal() {
    document.getElementById('qrrs-payment-modal').classList.remove('is-open');
}

document.getElementById('qrrs-payment-modal').addEventListener('click', function(e) {
    if (e.target === this) closePaymentModal();
});

document.addEventListener('keydown', function(e) {
    if (e.key === 'Escape') {
        if (document.getElementById('manager-custom-alert').classList.contains('is-open')) {
            closeCustomAlert();
        } else if (document.getElementById('manager-custom-confirm').classList.contains('is-open')) {
            closeCustomConfirm(false);
        } else if (document.getElementById('qrrs-payment-modal').classList.contains('is-open')) {
            closePaymentModal();
        }
    }
});

function setDiscountType(type) {
    _discountType = type;
    var btnP = document.getElementById('btn-discount-percent');
    var btnF = document.getElementById('btn-discount-flat');

    if (type === 'percent') {
        btnP.classList.add('is-active');
        btnF.classList.remove('is-active');
        document.getElementById('discount-unit-label').textContent = '%';
    } else {
        btnF.classList.add('is-active');
        btnP.classList.remove('is-active');
        document.getElementById('discount-unit-label').textContent = '৳';
    }

    document.getElementById('discount-value-input').value = 0;
    document.getElementById('hidden-discount-type').value = type;
    recalculate();
}

function setPaymentMethod(method) {
    if (typeof _usedKeys !== 'undefined' && _usedKeys.indexOf(method) !== -1) { return; }
    _paymentMethod = method;
    document.getElementById('hidden-payment-method').value = method;
    if (typeof splitUpdateUI === 'function') splitUpdateUI();
    document.querySelectorAll('#payment-methods .pay-method-btn').forEach(function(btn) {
        btn.classList.toggle('is-active', btn.dataset.method === method);
    });
}

function recalculate() {
    var val = parseFloat(document.getElementById('discount-value-input').value) || 0;
    var discountAmt = 0;

    if (_discountType === 'percent') {
        val = Math.min(Math.max(val, 0), 100);
        discountAmt = (_grandTotal * val / 100);
    } else {
        val = Math.min(Math.max(val, 0), _grandTotal);
        discountAmt = val;
    }

    var payable = Math.round(_grandTotal - discountAmt);

    document.getElementById('discount-amount-display').textContent = discountAmt.toFixed(2) + ' ৳';
    document.getElementById('payable-amount-display').textContent  = payable.toFixed(2) + ' ৳';
    document.getElementById('hidden-discount-value').value = val;

    calcChange(payable);
}

function calcChange(payableOverride) {
    var payable  = payableOverride !== undefined ? payableOverride
                 : parseFloat(document.getElementById('payable-amount-display').textContent) || 0;
    var received = _splitTotal + (parseFloat(document.getElementById('amount-received-input').value) || 0);
    document.getElementById('hidden-amount-received').value = received;

    var change = received - payable;
    var changeRow = document.getElementById('change-row');
    var changeDisplay = document.getElementById('change-display');

    if (change >= 0) {
        changeDisplay.textContent = change.toFixed(2) + ' ৳';
        changeRow.classList.remove('is-short');
    } else {
        changeDisplay.textContent = '⚠ Short: ' + Math.abs(change).toFixed(2) + ' ৳';
        changeRow.classList.add('is-short');
    }
    splitUpdateUI();
}

var confirmCallback = null;

function showCustomAlert(message) {
    document.getElementById('custom-alert-msg').textContent = message;
    document.getElementById('manager-custom-alert').classList.add('is-open');
}

function closeCustomAlert() {
    document.getElementById('manager-custom-alert').classList.remove('is-open');
    document.getElementById('amount-received-input').focus();
}

function showCustomConfirm(message, callback) {
    document.getElementById('custom-confirm-msg').textContent = message;
    document.getElementById('manager-custom-confirm').classList.add('is-open');
    confirmCallback = callback;
}

function closeCustomConfirm(isConfirmed) {
    document.getElementById('manager-custom-confirm').classList.remove('is-open');
    if (isConfirmed && typeof confirmCallback === 'function') {
        confirmCallback();
    } else {
        document.getElementById('amount-received-input').focus();
    }
    confirmCallback = null;
}

document.getElementById('amount-received-input').addEventListener('keypress', function (e) {
    if (e.key === 'Enter') {
        e.preventDefault();
        validateAndSubmitPayment();
    }
});

document.getElementById('confirm-payment-btn').addEventListener('click', function(e) {
    e.preventDefault();
    validateAndSubmitPayment();
});

var _splitLines   = <?php echo count( $split_lines_arr ); ?>;
var _splitTotal   = <?php echo function_exists( 'qrrs_payments_sum' ) ? qrrs_payments_sum( $selected_order_id ) : 0; ?>;
var _splitOrder   = <?php echo intval( $selected_order_id ); ?>;
var _splitNonce   = '<?php echo esc_js( wp_create_nonce( 'qrrs_add_payment_' . intval( $selected_order_id ) ) ); ?>';
var _splitAjaxUrl = '<?php echo esc_js( admin_url( 'admin-post.php' ) ); ?>';
var _splitInit    = <?php echo wp_json_encode( $split_lines_arr ); ?>;

function splitPayable() { return parseFloat(document.getElementById('payable-amount-display').textContent) || 0; }
function splitTyped()   { return parseFloat(document.getElementById('amount-received-input').value) || 0; }
function splitMethod()  { return document.getElementById('hidden-payment-method').value || 'cash'; }
function splitRef()     { return (document.getElementById('split-ref').value || '').trim(); }

function splitRenderLines(lines) {
    _usedKeys = (lines || []).map(function (l) { return l.key; });
    applyUsedMethodStyles();
    if (_usedKeys.indexOf(splitMethod()) !== -1) {
        var next = firstUnusedMethod();
        if (next) { setPaymentMethod(next); }
    }
    var box = document.getElementById('split-lines');
    if (!lines || !lines.length) { box.innerHTML = ''; return; }
    var h = '<div class="split-lines-title">Payments</div>';
    lines.forEach(function (l) {
        h += '<div class="split-line-row"><span>' + l.method + (l.ref ? ' · ' + l.ref : '') + '</span><strong>' + Number(l.amount).toFixed(2) + ' ৳</strong></div>';
    });
    box.innerHTML = h;
}

var _usedKeys = [];

function paymentMethodButtons() {
    var out = [];
    document.querySelectorAll('#payment-methods .pay-method-btn').forEach(function (el) {
        var key = el.dataset.method;
        if (key) out.push({ el: el, key: key });
    });
    return out;
}

function firstUnusedMethod() {
    var btns = paymentMethodButtons();
    for (var i = 0; i < btns.length; i++) {
        if (_usedKeys.indexOf(btns[i].key) === -1) return btns[i].key;
    }
    return null;
}

function applyUsedMethodStyles() {
    paymentMethodButtons().forEach(function (b) {
        if (_usedKeys.indexOf(b.key) !== -1) {
            b.el.setAttribute('data-used', '1');
            b.el.classList.add('is-used');
            b.el.title = 'Already taken in this bill';
        } else if (b.el.getAttribute('data-used')) {
            b.el.removeAttribute('data-used');
            b.el.classList.remove('is-used');
            b.el.title = '';
        }
    });
}

function splitUpdateUI() {
    var typed = splitTyped();
    var left  = Math.round((splitPayable() - _splitTotal - typed) * 100) / 100;
    var isCash = splitMethod() === 'cash';
    document.getElementById('split-ref-wrap').classList.toggle('is-visible', !isCash);
    document.getElementById('split-toggle').classList.toggle('is-visible', typed > 0 && left > 0.005);
    document.getElementById('credit-toggle').classList.toggle('is-visible', left > 0.005);
    if (creditOn) {
        document.getElementById('credit-amt').textContent = 'On credit: ' + Math.max(0, left).toFixed(2) + ' ৳';
    }
    var amt = document.getElementById('amount-received-input');
    amt.placeholder = (_splitLines > 0 && left > 0) ? left.toFixed(2) : '0.00';
    applyUsedMethodStyles();
    setTimeout(applyUsedMethodStyles, 0);
}

function splitPost(method, amount, ref, onOk) {
    var body = new URLSearchParams({
        action: 'qrrs_add_payment',
        order_id: _splitOrder,
        method: method,
        amount: amount,
        reference: ref,
        ajax: '1',
        _wpnonce: _splitNonce
    });
    fetch(_splitAjaxUrl, { method: 'POST', body: body, credentials: 'same-origin' })
        .then(function (r) { return r.json(); })
        .then(function (j) {
            if (j && j.success) {
                _splitLines = j.data.lines.length;
                _splitTotal = j.data.total;
                splitRenderLines(j.data.lines);
                document.getElementById('split-msg').textContent = '';
                if (onOk) onOk();
                calcChange();
            } else {
                document.getElementById('split-msg').textContent = (j && j.data) ? j.data : 'Could not add the payment.';
            }
        })
        .catch(function () {
            document.getElementById('split-msg').textContent = 'Network error. Please try again.';
        });
}

function splitStart() {
    var typed = splitTyped();
    var m     = splitMethod();
    var ref   = splitRef();
    var msg   = document.getElementById('split-msg');
    if (typed <= 0) { msg.textContent = 'Enter the amount first.'; return; }
    if (m !== 'cash' && !ref) { msg.textContent = 'Enter the Trx ID for ' + m + '.'; return; }
    if (m !== 'cash' && typed > splitPayable() - _splitTotal + 0.005) {
        msg.textContent = 'Only cash can be more than the amount due.';
        return;
    }
    splitPost(m, typed, ref, function () {
        document.getElementById('amount-received-input').value = '';
        document.getElementById('split-ref').value = '';
        splitUpdateUI();
    });
}

function validateAndSubmitPayment() {
    var typed = splitTyped();
    if (_splitLines > 0 && typed > 0) {
        var m = splitMethod(), ref = splitRef();
        if (m !== 'cash' && !ref) {
            showCustomAlert('Enter the Trx ID for ' + m + '.');
            return;
        }
        splitPost(m, typed, ref, function () {
            document.getElementById('amount-received-input').value = '';
            document.getElementById('split-ref').value = '';
            splitSubmitNow();
        });
        return;
    }
    splitSubmitNow();
}

var creditOn = false;

function creditToggle() {
    creditOn = !creditOn;
    document.getElementById('credit-box').classList.toggle('is-open', creditOn);
    document.getElementById('credit-toggle').classList.toggle('is-active', creditOn);
    splitUpdateUI();
}

function splitSubmitNow() {
    var received = _splitLines > 0 ? _splitTotal : splitTyped();
    var payable  = splitPayable();
    if (creditOn) {
        var cname = (document.getElementById('credit-name').value || '').trim();
        if (cname.length < 2) { showCustomAlert('Enter the customer name for the credit.'); return; }
        var cphone = (document.getElementById('credit-phone').value || '').replace(/[\s-]/g, '');
        if (cphone !== '' && !/^(?:\+?880|0)?1[3-9]\d{8}$/.test(cphone)) {
            showCustomAlert('Enter a valid mobile number or leave it empty.');
            return;
        }
        if (received >= payable) { creditOn = false; }
        var form = document.getElementById('payment-confirm-form');
        var add = function (n, v) {
            var i = document.createElement('input');
            i.type = 'hidden';
            i.name = n;
            i.value = v;
            form.appendChild(i);
        };
        add('credit_flag', creditOn ? '1' : '0');
        add('credit_name', cname);
        add('credit_phone', cphone);
        document.getElementById('hidden-amount-received').value = received;
        form.submit();
        return;
    }
    if (received <= 0) {
        showCustomAlert('Please enter the amount received.');
        return;
    }
    document.getElementById('hidden-amount-received').value = received;
    if (received < payable) {
        showCustomConfirm('Amount received is less than payable. Please check the amount', function () {
            document.getElementById('payment-confirm-form').submit();
        });
    } else {
        document.getElementById('payment-confirm-form').submit();
    }
}

function printBillingReceipt() {
    var printSource = document.getElementById('pos-print-area');
    if (!printSource) return;

    var stage = document.getElementById('qrrs-receipt-print-stage');
    if (!stage) {
        stage = document.createElement('div');
        stage.id = 'qrrs-receipt-print-stage';
        document.body.appendChild(stage);
    }

    stage.innerHTML = printSource.innerHTML;
    document.body.classList.add('qrrs-printing-receipt');

    var cleanup = function() {
        document.body.classList.remove('qrrs-printing-receipt');
        stage.innerHTML = '';
        window.removeEventListener('afterprint', cleanup);
    };

    window.addEventListener('afterprint', cleanup);

    setTimeout(function() {
        window.print();
        setTimeout(cleanup, 1200);
    }, 80);
}

function printReceipt() {
    printBillingReceipt();
}

function showToastPopup(message) {
    var toast = document.getElementById('qrrs-toast-success');
    var msgSpan = document.getElementById('toast-message');

    msgSpan.textContent = message;
    toast.classList.remove('is-leaving');
    toast.classList.add('is-open');

    setTimeout(function() {
        toast.classList.add('is-leaving');
        setTimeout(function() {
            toast.classList.remove('is-open', 'is-leaving');
        }, 380);
    }, 3000);
}

if (_splitInit && _splitInit.length) {
    splitRenderLines(_splitInit);
}
</script>

<?php
if ( ! empty( $GLOBALS['qrrs_auto_bill_id'] ) && function_exists( 'qrrs_bill_auto_print_script' ) ) {
    echo qrrs_bill_auto_print_script( (int) $GLOBALS['qrrs_auto_bill_id'] );
}
?>

<script>
var QRRS_BILL = {
    ajax:   <?php echo wp_json_encode( admin_url( 'admin-ajax.php' ) ); ?>,
    nonce:  <?php echo wp_json_encode( wp_create_nonce( 'qr_order_nonce' ) ); ?>,
    device: <?php echo wp_json_encode( (string) ( ( function_exists( 'qrrs_printer_get' ) && $active_res_id ) ? ( qrrs_printer_get( intval( $active_res_id ) )['usb_name'] ?? '' ) : '' ) ); ?>,
    copies: <?php echo max( 1, intval( ( function_exists( 'qrrs_printer_get' ) && $active_res_id ) ? ( qrrs_printer_get( intval( $active_res_id ) )['copies'] ?? 1 ) : 1 ) ); ?>,
    drawer: <?php echo ( function_exists( 'qrrs_printer_get' ) && $active_res_id && ! empty( qrrs_printer_get( intval( $active_res_id ) )['drawer'] ) ) ? 'true' : 'false'; ?>
};
function qrrsPrintBill(orderId) {
    var inApp = !!(window.dinexPos && window.dinexPos.silentPrint);
    var body = new URLSearchParams({ action: 'qrrs_bill_print', order_id: orderId, security: QRRS_BILL.nonce, silent: inApp ? 1 : 0 });
    fetch(QRRS_BILL.ajax, { method: 'POST', body: body, credentials: 'same-origin' })
        .then(function (r) { return r.json(); })
        .then(function (j) {
            if (!j || !j.success) { alert((j && j.data) ? j.data : 'Could not make the bill.'); return; }
            if (inApp) {
                window.dinexPos.silentPrint(j.data.html, QRRS_BILL.device, QRRS_BILL.copies).then(function () {
                    if (QRRS_BILL.drawer && window.dinexPos.openDrawer) window.dinexPos.openDrawer(QRRS_BILL.device);
                });
                return;
            }
            var w = window.open('', '_blank');
            if (!w) { alert('Allow pop-ups to print the bill.'); return; }
            w.document.open(); w.document.write(j.data.html); w.document.close();
        })
        .catch(function () { alert('Network error. Please try again.'); });
}
</script>

<?php
$__perm = [
    'settle'   => ! function_exists( 'qrrs_can' ) || qrrs_can( 'billing.settle' ),
    'discount' => ! function_exists( 'qrrs_can' ) || qrrs_can( 'billing.discount' ),
    'credit'   => ! function_exists( 'qrrs_can' ) || qrrs_can( 'billing.credit' ),
];
if ( ! $__perm['discount'] || ! $__perm['credit'] || ! $__perm['settle'] ) : ?>
<style>
<?php if ( ! $__perm['credit'] ) : ?>.qrrs-dashboard-container #credit-toggle, .qrrs-dashboard-container #credit-box { display: none !important; }<?php endif; ?>
<?php if ( ! $__perm['settle'] ) : ?>.qrrs-dashboard-container #split-toggle, .qrrs-dashboard-container .btn-collect-settle { display: none !important; }<?php endif; ?>
<?php if ( ! $__perm['discount'] ) : ?>.qrrs-dashboard-container .discount-type-row { display: none !important; }<?php endif; ?>
</style>
<?php endif; ?>