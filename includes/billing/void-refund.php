<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Void and refund (manager and admin only).
 *  - VOID: for an unpaid bill. The bill is cancelled and its kitchen stock is returned.
 *  - REFUND: for a paid bill. The money is marked refunded. The order stays as it was,
 *    because the food was already made. Refunded bills drop out of payment totals.
 *  - Both need a reason, and both are written to the audit log.
 */

function qrrs_void_panel_html( $order ) {
    if ( ! function_exists( 'qrrs_user_can_use_restaurant' ) || ! qrrs_user_can_use_restaurant( (int) $order->restaurant_id )
        || ! function_exists( 'qrrs_user_can_menu_at_restaurant' ) || ! qrrs_user_can_menu_at_restaurant( 'billing', (int) $order->restaurant_id )
        || ! function_exists( 'qrrs_user_can_action_at_restaurant' ) || ! qrrs_user_can_action_at_restaurant( 'billing.void', (int) $order->restaurant_id ) ) return '';
    $msgs = [
        'voided'        => [ 'ok',  'Bill voided. Kitchen stock was returned.' ],
        'refunded'      => [ 'ok',  'Refund recorded.' ],
        'not_allowed'   => [ 'err', 'This bill cannot be voided or refunded in its current state.' ],
        'reason_needed' => [ 'err', 'Please write a reason (at least 3 characters).' ],
    ];
    $st = sanitize_key( $_GET['vr_status'] ?? '' );
    if ( isset( $msgs[ $st ] ) ) {
        [ $k, $txt ] = $msgs[ $st ];
        $cls = 'ok' === $k ? 'vr-alert--ok' : 'vr-alert--err';
        echo '<div class="vr-alert ' . esc_attr( $cls ) . '">' . esc_html( $txt ) . '</div>';
    }
    $id   = intval( $order->id );
    $pay  = (string) ( $order->payment_status ?? '' );
    $done = in_array( $pay, [ 'voided', 'refunded' ], true ) || 'cancelled' === $order->order_status;
    echo '<div class="vr-panel-card">';
    if ( $done ) {
        $status_label = 'refunded' === $pay ? 'refunded' : ( 'voided' === $pay || 'cancelled' === $order->order_status ? 'voided' : $order->order_status );
        echo '<strong class="vr-panel-title">This bill is ' . esc_html( $status_label ) . '.</strong>';
        if ( ! empty( $order->void_reason ) || ! empty( $order->refund_reason ) ) {
            echo '<div class="vr-panel-reason">Reason: ' . esc_html( $order->refund_reason ?: $order->void_reason ) . '</div>';
        }
        echo '</div>';
        return;
    }
    global $wpdb;
    $used = (int) $wpdb->get_var( $wpdb->prepare(
        "SELECT COUNT(*) FROM {$wpdb->prefix}qrrs_order_items WHERE order_id = %d AND inventory_deducted = 1", $id
    ) ) > 0;
    $is_paid = 'paid' === $pay;
    $mode    = $is_paid ? 'refund' : 'void';
    $label   = $is_paid ? 'Refund ' . number_format( (float) $order->grand_total, 2 ) . '৳' : 'Void this bill';
    if ( $is_paid ) {
        $warn = 'Money goes back to the customer. The food stays counted as used.';
    } elseif ( $used ) {
        $warn = 'The kitchen already started this order, so the raw materials are used and will NOT go back to stock. The bill is closed as void.';
    } else {
        $warn = 'The kitchen has not started this order, so the raw materials go back to stock.';
    }
    ?>
    <strong class="vr-panel-title"><?php echo esc_html( $is_paid ? 'Refund a paid bill' : 'Void an unpaid bill' ); ?></strong>
    <p class="vr-panel-warn"><?php echo esc_html( $warn ); ?></p>
    <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" onsubmit="return confirm('<?php echo esc_js( $label . '? This cannot be undone.' ); ?>');" class="vr-inline-form">
        <input type="hidden" name="action" value="qrrs_void_refund">
        <input type="hidden" name="order_id" value="<?php echo $id; ?>">
        <input type="hidden" name="mode" value="<?php echo esc_attr( $mode ); ?>">
        <?php wp_nonce_field( 'qrrs_void_refund_' . $id ); ?>
        <input type="text" name="reason" required minlength="3" maxlength="200" placeholder="Reason (required)" class="vr-reason-input">
        <button type="submit" class="vr-btn-submit"><?php echo esc_html( $label ); ?></button>
    </form>
    </div>
    <?php
}

add_action( 'admin_post_qrrs_void_refund', function () {
    if ( ! is_user_logged_in() ) {
        wp_die( 'You are not allowed to void or refund a bill.' );
    }
    global $wpdb;
    $id   = intval( $_POST['order_id'] ?? 0 );
    check_admin_referer( 'qrrs_void_refund_' . $id );
    $mode   = sanitize_key( $_POST['mode'] ?? '' );
    $reason = sanitize_text_field( wp_unslash( $_POST['reason'] ?? '' ) );
    $back   = add_query_arg( [ 'tab' => 'billing', 'order_id' => $id ], home_url( '/restaurant-dashboard/' ) );
    if ( mb_strlen( trim( $reason ) ) < 3 ) {
        wp_safe_redirect( add_query_arg( 'vr_status', 'reason_needed', $back ) ); exit;
    }
    $t     = $wpdb->prefix . 'qrrs_orders';
    $order = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $t WHERE id = %d", $id ) );
    $now   = current_time( 'mysql' );
    $uid   = get_current_user_id();
    if ( ! $order ) {
        wp_safe_redirect( add_query_arg( 'vr_status', 'not_allowed', $back ) ); exit;
    }
    if ( ! function_exists( 'qrrs_user_can_use_restaurant' ) || ! qrrs_user_can_use_restaurant( (int) $order->restaurant_id )
        || ! function_exists( 'qrrs_user_can_menu_at_restaurant' ) || ! qrrs_user_can_menu_at_restaurant( 'billing', (int) $order->restaurant_id )
        || ! function_exists( 'qrrs_user_can_action_at_restaurant' ) || ! qrrs_user_can_action_at_restaurant( 'billing.void', (int) $order->restaurant_id ) ) {
        wp_die( 'You are not allowed to void or refund a bill for this outlet.' );
    }

    if ( 'void' === $mode && 'paid' !== $order->payment_status && 'cancelled' !== $order->order_status ) {
        $wpdb->update( $t, [
            'order_status'   => 'cancelled',
            'payment_status' => 'voided',
            'void_reason'    => $reason,
            'voided_at'      => $now,
            'voided_by'      => $uid,
        ], [ 'id' => $id ] );
        $used = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->prefix}qrrs_order_items WHERE order_id = %d AND inventory_deducted = 1", $id
        ) ) > 0;
        if ( ! $used ) {
            do_action( 'qrrs_order_status_changed', $id, 'cancelled' );
        }
        qrrs_audit( 'order_voided', 'order', $id, [ 'reason' => $reason, 'total' => $order->grand_total, 'stock_returned' => ! $used ], (int) $order->restaurant_id );
        wp_safe_redirect( add_query_arg( 'vr_status', 'voided', $back ) ); exit;
    }

    if ( 'refund' === $mode && 'paid' === $order->payment_status ) {
        $amount = round( (float) $order->grand_total, 2 );
        $wpdb->update( $t, [
            'payment_status' => 'refunded',
            'refund_reason'  => $reason,
            'refunded_at'    => $now,
            'refunded_by'    => $uid,
            'refund_amount'  => $amount,
        ], [ 'id' => $id ] );
        qrrs_audit( 'order_refunded', 'order', $id, [ 'reason' => $reason, 'amount' => $amount ], (int) $order->restaurant_id );
        wp_safe_redirect( add_query_arg( 'vr_status', 'refunded', $back ) ); exit;
    }

    wp_safe_redirect( add_query_arg( 'vr_status', 'not_allowed', $back ) ); exit;
} );

/** Void / refund button (placed beside the collect button) with a reason popup. */
function qrrs_void_button_html( $order ) {
    if ( ! function_exists( 'qrrs_user_can_use_restaurant' ) || ! qrrs_user_can_use_restaurant( (int) $order->restaurant_id )
        || ! function_exists( 'qrrs_user_can_menu_at_restaurant' ) || ! qrrs_user_can_menu_at_restaurant( 'billing', (int) $order->restaurant_id )
        || ! function_exists( 'qrrs_user_can_action_at_restaurant' ) || ! qrrs_user_can_action_at_restaurant( 'billing.void', (int) $order->restaurant_id ) ) return '';
    global $wpdb;
    $id   = intval( $order->id );
    $pay  = (string) ( $order->payment_status ?? '' );
    $st   = sanitize_key( $_GET['vr_status'] ?? '' );
    $msgs = [
        'voided'        => [ 'ok',  'Bill voided.' ],
        'refunded'      => [ 'ok',  'Refund recorded.' ],
        'not_allowed'   => [ 'err', 'This bill cannot be voided or refunded now.' ],
        'reason_needed' => [ 'err', 'Please write a reason (at least 3 characters).' ],
    ];
    if ( isset( $msgs[ $st ] ) ) {
        [ $k, $txt ] = $msgs[ $st ];
        $cls = 'ok' === $k ? 'vr-alert--ok' : 'vr-alert--err';
        echo '<div class="vr-alert ' . esc_attr( $cls ) . '">' . esc_html( $txt ) . '</div>';
    }
    $done = in_array( $pay, [ 'voided', 'refunded' ], true ) || 'cancelled' === $order->order_status;
    if ( $done ) return;

    $is_paid = 'paid' === $pay;
    $mode    = $is_paid ? 'refund' : 'void';
    $used    = (int) $wpdb->get_var( $wpdb->prepare(
        "SELECT COUNT(*) FROM {$wpdb->prefix}qrrs_order_items WHERE order_id = %d AND inventory_deducted = 1", $id
    ) ) > 0;
    if ( $is_paid ) {
        $warn = 'Money goes back to the customer. The food stays counted as used.';
    } elseif ( $used ) {
        $warn = 'The kitchen already started this order, so the raw materials are used and will NOT go back to stock. The bill is closed as void.';
    } else {
        $warn = 'The kitchen has not started this order, so the raw materials go back to stock.';
    }
    $title = $is_paid ? 'Refund this bill?' : 'Void this bill?';
    $label = $is_paid ? 'Refund' : 'Void';
    $modal_id = 'vr-modal-' . $id;
    ?>
    <button type="button" onclick="qrrsVrOpenModal('<?php echo esc_js( $modal_id ); ?>')" class="vr-btn-trigger">
        ✖ <?php echo esc_html( $label ); ?>
    </button>
    <div id="<?php echo esc_attr( $modal_id ); ?>" class="vr-modal" role="dialog" aria-modal="true" onclick="if(event.target===this)qrrsVrCloseModal('<?php echo esc_js( $modal_id ); ?>')">
        <div class="vr-modal-box">
            <h3 class="vr-modal-title"><?php echo esc_html( $title ); ?></h3>
            <p class="vr-modal-warn"><?php echo esc_html( $warn ); ?></p>
            <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
                <input type="hidden" name="action" value="qrrs_void_refund">
                <input type="hidden" name="order_id" value="<?php echo $id; ?>">
                <input type="hidden" name="mode" value="<?php echo esc_attr( $mode ); ?>">
                <?php wp_nonce_field( 'qrrs_void_refund_' . $id ); ?>
                <label class="vr-modal-label">Reason (required)</label>
                <textarea name="reason" required minlength="3" maxlength="200" rows="3" class="vr-modal-textarea"></textarea>
                <div class="vr-modal-actions">
                    <button type="button" onclick="qrrsVrCloseModal('<?php echo esc_js( $modal_id ); ?>')" class="vr-btn-cancel">Cancel</button>
                    <button type="submit" class="vr-btn-confirm">Submit</button>
                </div>
            </form>
        </div>
    </div>
    <script>
    if (typeof qrrsVrOpenModal !== 'function') {
        function qrrsVrOpenModal(id) {
            var el = document.getElementById(id);
            if (el) el.classList.add('is-open');
        }
        function qrrsVrCloseModal(id) {
            var el = document.getElementById(id);
            if (el) el.classList.remove('is-open');
        }
        document.addEventListener('keydown', function(e) {
            if (e.key === 'Escape') {
                document.querySelectorAll('.vr-modal.is-open').forEach(function(m) {
                    m.classList.remove('is-open');
                });
            }
        });
    }
    </script>
    <?php
}
