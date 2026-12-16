<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Daily closing (manager and admin).
 *  - Money received per payment method on the day (from payment lines), minus refunds.
 *  - The cash in hand is counted and compared with the expected cash.
 *  - A day can be closed once. The closing is saved and written to the audit log.
 *  - Refunds are taken from cash (the refund method is not recorded yet).
 */

function qrrs_closing_user_can( $restaurant_id = 0 ) {
    $rid = absint( $restaurant_id ) ?: ( function_exists( 'qrrs_inventory_get_active_restaurant_id' ) ? absint( qrrs_inventory_get_active_restaurant_id() ) : 0 );
    return $rid && function_exists( 'qrrs_user_can_use_restaurant' ) && qrrs_user_can_use_restaurant( $rid )
        && function_exists( 'qrrs_user_can_menu_at_restaurant' ) && qrrs_user_can_menu_at_restaurant( 'accounts.closing', $rid )
        && function_exists( 'qrrs_user_can_action_at_restaurant' ) && qrrs_user_can_action_at_restaurant( 'accounts.closing', $rid );
}

function qrrs_closing_expected( $rid, $date ) {
    global $wpdb;
    $p = $wpdb->prefix;
    $by_method = $wpdb->get_results( $wpdb->prepare(
        "SELECT method, COUNT(*) AS n, COALESCE(SUM(amount),0) AS total
         FROM {$p}qrrs_payments WHERE restaurant_id = %d AND DATE(created_at) = %s
         GROUP BY method ORDER BY total DESC",
        intval( $rid ), $date
    ) );
    $refunds = $wpdb->get_row( $wpdb->prepare(
        "SELECT COUNT(*) AS n, COALESCE(SUM(refund_amount),0) AS total FROM {$p}qrrs_orders
         WHERE restaurant_id = %d AND payment_status = 'refunded' AND DATE(refunded_at) = %s",
        intval( $rid ), $date
    ) );
    $voids = (int) $wpdb->get_var( $wpdb->prepare(
        "SELECT COUNT(*) FROM {$p}qrrs_orders WHERE restaurant_id = %d AND payment_status = 'voided' AND DATE(voided_at) = %s",
        intval( $rid ), $date
    ) );
    // Bills paid before payment lines existed: take method and amount from the order
    $legacy = $wpdb->get_results( $wpdb->prepare(
        "SELECT COALESCE(NULLIF(o.payment_method,''),'cash') AS method, COUNT(*) AS n,
                COALESCE(SUM(COALESCE(o.final_total,o.grand_total)),0) AS total
         FROM {$p}qrrs_orders o
         WHERE o.restaurant_id = %d AND o.payment_status = 'paid' AND COALESCE(o.payment_method,'') <> 'credit' AND DATE(o.created_at) = %s
           AND NOT EXISTS (SELECT 1 FROM {$p}qrrs_payments pl WHERE pl.order_id = o.id)
         GROUP BY method",
        intval( $rid ), $date
    ) );
    $merged = [];
    foreach ( array_merge( (array) $by_method, (array) $legacy ) as $r ) {
        $k = $r->method;
        if ( ! isset( $merged[ $k ] ) ) $merged[ $k ] = (object) [ 'method' => $k, 'n' => 0, 'total' => 0.0 ];
        $merged[ $k ]->n     += (int) $r->n;
        $merged[ $k ]->total += (float) $r->total;
    }
    $by_method = array_values( $merged );
    usort( $by_method, function ( $a, $b ) { return $b->total <=> $a->total; } );

    // Customer due repayments received on this day
    $due_in = $wpdb->get_results( $wpdb->prepare(
        "SELECT method, COUNT(*) AS n, COALESCE(SUM(amount),0) AS total FROM {$p}qrrs_due_payments
         WHERE restaurant_id = %d AND paid_on = %s GROUP BY method",
        intval( $rid ), $date
    ) );
    $merged_due = [];
    foreach ( array_merge( (array) $by_method, (array) $due_in ) as $r ) {
        $k = $r->method;
        if ( ! isset( $merged_due[ $k ] ) ) $merged_due[ $k ] = (object) [ 'method' => $k, 'n' => 0, 'total' => 0.0 ];
        $merged_due[ $k ]->n     += (int) $r->n;
        $merged_due[ $k ]->total += (float) $r->total;
    }
    $by_method = array_values( $merged_due );
    usort( $by_method, function ( $a, $b ) { return $b->total <=> $a->total; } );

    $collected = 0.0; $cash = 0.0;
    foreach ( $by_method as $m ) {
        $collected += (float) $m->total;
        if ( 'cash' === $m->method ) $cash = (float) $m->total;
    }
    $refund_total = (float) $refunds->total;
    return [
        'methods'       => $by_method,
        'collected'     => round( $collected, 2 ),
        'refunds'       => round( $refund_total, 2 ),
        'refund_count'  => (int) $refunds->n,
        'voids'         => $voids,
        'net'           => round( $collected - $refund_total, 2 ),
        'expected_cash' => round( $cash - $refund_total, 2 ),
    ];
}

function qrrs_closing_saved( $rid, $date ) {
    global $wpdb;
    return $wpdb->get_row( $wpdb->prepare(
        "SELECT c.*, u.display_name AS by_name FROM {$wpdb->prefix}qrrs_day_closings c
         LEFT JOIN {$wpdb->users} u ON u.ID = c.closed_by
         WHERE c.restaurant_id = %d AND c.closing_date = %s", intval( $rid ), $date
    ) );
}

add_action( 'admin_post_qrrs_day_close', function () {
    if ( ! is_user_logged_in() ) wp_die( 'Your role cannot close the day.' );
    global $wpdb;
    $rid  = intval( $_POST['restaurant_id'] ?? 0 );
    $date = sanitize_text_field( $_POST['closing_date'] ?? '' );
    check_admin_referer( 'qrrs_day_close_' . $date );
    if ( ! qrrs_closing_user_can( $rid ) ) wp_die( 'Your role cannot close this outlet.' );
    $back = add_query_arg( [ 'tab' => 'accounts', 'acc' => 'closing', 'closing_date' => $date ], home_url( '/restaurant-dashboard/' ) );
    if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) || qrrs_closing_saved( $rid, $date ) ) {
        wp_safe_redirect( add_query_arg( 'cl_status', 'exists', $back ) ); exit;
    }
    $counted = round( (float) ( $_POST['counted_cash'] ?? 0 ), 2 );
    $note    = sanitize_text_field( wp_unslash( $_POST['note'] ?? '' ) );
    $exp     = qrrs_closing_expected( $rid, $date );
    $diff    = round( $counted - $exp['expected_cash'], 2 );
    $wpdb->insert( $wpdb->prefix . 'qrrs_day_closings', [
        'restaurant_id' => $rid,
        'closing_date'  => $date,
        'expected_cash' => $exp['expected_cash'],
        'counted_cash'  => $counted,
        'difference'    => $diff,
        'net_total'     => $exp['net'],
        'note'          => substr( $note, 0, 255 ),
        'closed_by'     => get_current_user_id(),
        'closed_at'     => current_time( 'mysql' ),
    ] );
    qrrs_audit( 'day_closed', 'day', 0, [ 'date' => $date, 'net' => $exp['net'], 'expected_cash' => $exp['expected_cash'], 'counted_cash' => $counted, 'difference' => $diff ], $rid );
    wp_safe_redirect( add_query_arg( 'cl_status', 'closed', $back ) ); exit;
} );

function qrrs_closing_render( $rid ) {
    if ( ! qrrs_closing_user_can( $rid ) ) {
        echo '<div class="qrrs-acc-card"><p class="qrrs-sup-muted">Daily closing is for managers and admins.</p></div>';
        return;
    }
    $rid  = intval( $rid );
    $date = preg_match( '/^\d{4}-\d{2}-\d{2}$/', $_GET['closing_date'] ?? '' ) ? $_GET['closing_date'] : current_time( 'Y-m-d' );
    $st   = sanitize_key( $_GET['cl_status'] ?? '' );
    $msgs = [
        'closed'   => [ 'success', 'Day closed and saved.' ],
        'exists'   => [ 'error', 'This day is already closed.' ],
        'reopened' => [ 'success', 'Day reopened. You can close it again.' ],
    ];
    if ( isset( $msgs[ $st ] ) ) {
        [ $k, $txt ] = $msgs[ $st ];
        echo '<div class="qrrs-acc-alert ' . esc_attr( $k ) . '">' . esc_html( $txt ) . '</div>';
    }
    $exp   = qrrs_closing_expected( $rid, $date );
    $saved = qrrs_closing_saved( $rid, $date );
    $names = qrrs_payment_methods();
    $money = fn( $v ) => number_format( (float) $v, 2 ) . ' ৳';
    ?>
    <div class="qrrs-cl-card">
        <div class="qrrs-cl-header">
            <h3 class="qrrs-cl-title">🔒 Daily Closing</h3>
            <form method="get" class="qrrs-cl-date-form">
                <input type="hidden" name="tab" value="accounts">
                <input type="hidden" name="acc" value="closing">
                <input type="date" name="closing_date" value="<?php echo esc_attr( $date ); ?>" class="qrrs-cl-input" aria-label="Closing date">
                <button type="submit" class="qrrs-cl-show-btn">Show</button>
            </form>
        </div>

        <div class="qrrs-cl-kpi-grid">
            <div class="qrrs-cl-kpi">
                <small>Net Collected</small>
                <strong><?php echo esc_html( $money( $exp['net'] ) ); ?></strong>
            </div>
            <div class="qrrs-cl-kpi qrrs-cl-kpi--cash">
                <small>Expected Cash</small>
                <strong><?php echo esc_html( $money( $exp['expected_cash'] ) ); ?></strong>
            </div>
            <div class="qrrs-cl-kpi qrrs-cl-kpi--refund">
                <small>Refunds (<?php echo intval( $exp['refund_count'] ); ?>)</small>
                <strong><?php echo esc_html( $money( $exp['refunds'] ) ); ?></strong>
            </div>
            <div class="qrrs-cl-kpi">
                <small>Voided Bills</small>
                <strong><?php echo intval( $exp['voids'] ); ?></strong>
            </div>
        </div>

        <?php if ( function_exists( 'qrrs_export_buttons' ) ) { qrrs_export_buttons( 'closing-table', 'Daily closing', 'Date: ' . $date, 'daily-closing-' . $date ); } ?>

        <div class="qrrs-acc-table-responsive" style="margin-bottom: 14px;">
            <table id="closing-table" class="qrrs-acc-table">
                <thead>
                    <tr>
                        <th>Method</th>
                        <th>Payments</th>
                        <th class="text-right">Amount</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ( $exp['methods'] as $m ) : ?>
                    <tr>
                        <td><span class="qrrs-acc-cat-badge"><?php echo esc_html( $names[ $m->method ] ?? ( 'split' === $m->method ? 'Split' : $m->method ) ); ?></span></td>
                        <td class="qrrs-sup-muted"><?php echo intval( $m->n ); ?></td>
                        <td class="col-amount text-right"><?php echo esc_html( $money( $m->total ) ); ?></td>
                    </tr>
                <?php endforeach; ?>
                <?php if ( empty( $exp['methods'] ) ) : ?>
                    <tr>
                        <td colspan="3" class="qrrs-acc-empty">
                            <div class="empty-title">No payments on this day</div>
                        </td>
                    </tr>
                <?php endif; ?>
                <tr>
                    <td>Refunds (<?php echo intval( $exp['refund_count'] ); ?>)</td>
                    <td></td>
                    <td class="qrrs-cl-refund-val">− <?php echo esc_html( $money( $exp['refunds'] ) ); ?></td>
                </tr>
                <tr class="qrrs-cl-net-row">
                    <td>Net collected</td>
                    <td></td>
                    <td class="text-right"><?php echo esc_html( $money( $exp['net'] ) ); ?></td>
                </tr>
                </tbody>
            </table>
        </div>

        <p class="qrrs-cl-meta-note">
            Voided bills on this day: <strong><?php echo intval( $exp['voids'] ); ?></strong> ·
            Expected cash in hand: <strong><?php echo esc_html( $money( $exp['expected_cash'] ) ); ?></strong> (cash received minus refunds).
        </p>

        <?php if ( $saved ) :
            $diff_cls = (float) $saved->difference < 0 ? 'qrrs-cl-diff--neg' : 'qrrs-cl-diff--pos';
        ?>
            <div class="qrrs-cl-closed-box">
                <strong class="qrrs-cl-closed-title">✓ Closed</strong>
                <div class="qrrs-cl-closed-details">
                    Counted cash: <strong><?php echo esc_html( $money( $saved->counted_cash ) ); ?></strong> ·
                    Difference: <strong class="<?php echo esc_attr( $diff_cls ); ?>"><?php echo esc_html( $money( $saved->difference ) ); ?></strong><br>
                    By <?php echo esc_html( $saved->by_name ?: 'user' ); ?> at <?php echo esc_html( $saved->closed_at ); ?>
                    <?php if ( $saved->note ) : ?><br>Note: <?php echo esc_html( $saved->note ); ?><?php endif; ?>
                </div>
            </div>
            <?php if ( function_exists( 'qrrs_user_can_use_restaurant' ) && qrrs_user_can_use_restaurant( $rid ) && qrrs_user_can_action_at_restaurant( 'accounts.closing.reopen', $rid ) ) : ?>
            <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" onsubmit="return confirm('Reopen this day? The saved closing will be removed and the day can be closed again.');" class="qrrs-cl-reopen-form">
                <input type="hidden" name="action" value="qrrs_day_reopen">
                <input type="hidden" name="restaurant_id" value="<?php echo $rid; ?>">
                <input type="hidden" name="closing_date" value="<?php echo esc_attr( $date ); ?>">
                <?php wp_nonce_field( 'qrrs_day_reopen_' . $date ); ?>
                <button type="submit" class="qrrs-cl-reopen-btn">Reopen this day</button>
            </form>
            <?php endif; ?>
        <?php else : ?>
            <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" onsubmit="return confirm('Close this day? A closed day cannot be closed again.');" class="qrrs-cl-close-form">
                <input type="hidden" name="action" value="qrrs_day_close">
                <input type="hidden" name="restaurant_id" value="<?php echo $rid; ?>">
                <input type="hidden" name="closing_date" value="<?php echo esc_attr( $date ); ?>">
                <?php wp_nonce_field( 'qrrs_day_close_' . $date ); ?>

                <div class="qrrs-cl-field-group">
                    <label for="qrrs_counted_cash" class="qrrs-cl-label">Cash counted in hand (৳)</label>
                    <input id="qrrs_counted_cash" type="number" name="counted_cash" step="0.01" min="0" required placeholder="0.00" class="qrrs-cl-input qrrs-cl-cash-input">
                </div>

                <div class="qrrs-cl-field-group">
                    <label for="qrrs_closing_note" class="qrrs-cl-label">Note (optional)</label>
                    <input id="qrrs_closing_note" type="text" name="note" maxlength="200" placeholder="Any closing remark..." class="qrrs-cl-input qrrs-cl-note-input">
                </div>

                <button type="submit" class="qrrs-cl-close-btn">Close the day</button>
            </form>
        <?php endif; ?>
    </div>
    <?php
}

add_action( 'admin_post_qrrs_day_reopen', function () {
    if ( ! is_user_logged_in() ) wp_die( 'Your role cannot reopen a closed day.' );
    global $wpdb;
    $rid  = intval( $_POST['restaurant_id'] ?? 0 );
    $date = sanitize_text_field( $_POST['closing_date'] ?? '' );
    check_admin_referer( 'qrrs_day_reopen_' . $date );
    if ( ! $rid || ! function_exists( 'qrrs_user_can_use_restaurant' ) || ! qrrs_user_can_use_restaurant( $rid )
        || ! qrrs_user_can_menu_at_restaurant( 'accounts.closing', $rid )
        || ! qrrs_user_can_action_at_restaurant( 'accounts.closing.reopen', $rid ) ) wp_die( 'You cannot reopen a day for this restaurant.' );
    $old = qrrs_closing_saved( $rid, $date );
    if ( $old ) {
        $wpdb->delete( $wpdb->prefix . 'qrrs_day_closings', [ 'id' => intval( $old->id ) ] );
        qrrs_audit( 'day_reopened', 'day', 0, [ 'date' => $date, 'was_counted' => $old->counted_cash, 'was_net' => $old->net_total ], $rid );
    }
    wp_safe_redirect( add_query_arg( [ 'tab' => 'accounts', 'acc' => 'closing', 'closing_date' => $date, 'cl_status' => 'reopened' ], home_url( '/restaurant-dashboard/' ) ) ); exit;
} );
