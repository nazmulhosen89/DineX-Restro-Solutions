<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Customer due (money a customer owes the restaurant).
 *  - A due is recorded with the customer's name and mobile, the amount, and a note.
 *  - Customers are grouped by mobile number (or by name when there is no mobile).
 *  - Repayments are cash in on the day they are paid, so they appear in the daily closing.
 */

function qrrs_due_user_can() {
    return function_exists( 'qrrs_menu_allowed' ) && qrrs_menu_allowed( 'accounts.customers' )
        && function_exists( 'qrrs_can' ) && qrrs_can( 'accounts.customer.manage' );
}

function qrrs_due_key( $name, $phone ) {
    $phone = preg_replace( '/[\s\-]/', '', (string) $phone );
    return $phone !== '' ? 'p:' . $phone : 'n:' . mb_strtolower( trim( (string) $name ) );
}

function qrrs_due_balances( $rid ) {
    global $wpdb;
    $p = $wpdb->prefix;
    $rows = $wpdb->get_results( $wpdb->prepare(
        "SELECT d.customer_key, MAX(d.customer_name) AS customer_name, MAX(d.phone) AS phone,
                COALESCE(SUM(d.amount),0) AS owed,
                (SELECT COALESCE(SUM(p.amount),0) FROM {$p}qrrs_due_payments p
                   WHERE p.restaurant_id = %d AND p.customer_key = d.customer_key) AS repaid
         FROM {$p}qrrs_dues d WHERE d.restaurant_id = %d
         GROUP BY d.customer_key ORDER BY (owed - repaid) DESC, customer_name ASC",
        intval( $rid ), intval( $rid )
    ) );
    return $rows;
}

add_action( 'admin_post_qrrs_add_due', function () {
    if ( ! is_user_logged_in() || ! qrrs_due_user_can() ) wp_die( 'Not allowed.' );
    global $wpdb;
    check_admin_referer( 'qrrs_add_due' );
    $rid   = intval( qrrs_inventory_get_active_restaurant_id() );
    $name  = sanitize_text_field( wp_unslash( $_POST['customer_name'] ?? '' ) );
    $phone = sanitize_text_field( wp_unslash( $_POST['phone'] ?? '' ) );
    $amt   = round( (float) ( $_POST['amount'] ?? 0 ), 2 );
    $note  = sanitize_text_field( wp_unslash( $_POST['note'] ?? '' ) );
    $date  = sanitize_text_field( $_POST['due_on'] ?? '' );
    $back  = add_query_arg( [ 'tab' => 'accounts', 'acc' => 'customers' ], home_url( '/restaurant-dashboard/' ) );
    if ( mb_strlen( trim( $name ) ) < 2 || $amt <= 0 || ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) {
        wp_safe_redirect( add_query_arg( 'cd_status', 'bad', $back ) ); exit;
    }
    $key = qrrs_due_key( $name, $phone );
    $wpdb->insert( $wpdb->prefix . 'qrrs_dues', [
        'restaurant_id' => $rid,
        'customer_key'  => $key,
        'customer_name' => substr( $name, 0, 150 ),
        'phone'         => substr( preg_replace( '/[\s\-]/', '', $phone ), 0, 20 ),
        'amount'        => $amt,
        'note'          => substr( $note, 0, 255 ),
        'due_on'        => $date,
        'created_by'    => get_current_user_id(),
        'created_at'    => current_time( 'mysql' ),
    ] );
    qrrs_audit( 'due_added', 'customer', 0, [ 'customer' => $name, 'phone' => $phone, 'amount' => $amt ], $rid );
    wp_safe_redirect( add_query_arg( 'cd_status', 'added', $back ) ); exit;
} );

add_action( 'admin_post_qrrs_repay_due', function () {
    if ( ! is_user_logged_in() || ! qrrs_due_user_can() ) wp_die( 'Not allowed.' );
    global $wpdb;
    check_admin_referer( 'qrrs_repay_due' );
    $rid    = intval( qrrs_inventory_get_active_restaurant_id() );
    $key    = sanitize_text_field( wp_unslash( $_POST['customer_key'] ?? '' ) );
    $amt    = round( (float) ( $_POST['amount'] ?? 0 ), 2 );
    $method = sanitize_key( $_POST['method'] ?? 'cash' );
    $ref    = sanitize_text_field( wp_unslash( $_POST['reference'] ?? '' ) );
    $back   = add_query_arg( [ 'tab' => 'accounts', 'acc' => 'customers' ], home_url( '/restaurant-dashboard/' ) );
    $fail   = function ( $code ) use ( $back ) { wp_safe_redirect( add_query_arg( 'cd_status', $code, $back ) ); exit; };
    $bal    = null;
    foreach ( qrrs_due_balances( $rid ) as $b ) {
        if ( $b->customer_key === $key ) {
            $bal = round( (float) $b->owed - (float) $b->repaid, 2 );
        }
    }
    if ( null === $bal ) $fail( 'no_customer' );
    if ( $amt <= 0 ) $fail( 'bad_amount' );
    if ( $amt > $bal + 0.005 ) $fail( 'over_due' );
    if ( ! array_key_exists( $method, qrrs_payment_methods() ) ) $fail( 'bad_method' );
    if ( 'cash' !== $method && '' === trim( $ref ) ) $fail( 'ref_needed' );
    $wpdb->insert( $wpdb->prefix . 'qrrs_due_payments', [
        'restaurant_id' => $rid,
        'customer_key'  => $key,
        'amount'        => $amt,
        'method'        => $method,
        'reference'     => substr( $ref, 0, 100 ),
        'paid_on'       => current_time( 'Y-m-d' ),
        'created_by'    => get_current_user_id(),
        'created_at'    => current_time( 'mysql' ),
    ] );
    qrrs_audit( 'due_repaid', 'customer', 0, [ 'customer_key' => $key, 'amount' => $amt, 'method' => $method, 'ref' => $ref ], $rid );
    wp_safe_redirect( add_query_arg( 'cd_status', 'repaid', $back ) ); exit;
} );

function qrrs_customers_due_render( $rid ) {
    if ( ! qrrs_due_user_can() ) {
        echo '<div class="qrrs-acc-card"><p class="qrrs-sup-muted">Customer due is for managers and admins.</p></div>';
        return;
    }
    global $wpdb;
    $rid  = intval( $rid );
    $st   = sanitize_key( $_GET['cd_status'] ?? '' );
    $msgs = [
        'added'       => [ 'success', 'Due recorded.' ],
        'repaid'      => [ 'success', 'Payment recorded.' ],
        'bad'         => [ 'error', 'Enter the customer name, amount and date.' ],
        'no_customer' => [ 'error', 'Choose a customer.' ],
        'bad_amount'  => [ 'error', 'Enter an amount greater than 0.' ],
        'over_due'    => [ 'error', 'The amount is more than the balance.' ],
        'bad_method'  => [ 'error', 'Choose a payment method.' ],
        'ref_needed'  => [ 'error', 'Enter the transaction reference.' ],
    ];
    if ( isset( $msgs[ $st ] ) ) {
        [ $k, $txt ] = $msgs[ $st ];
        echo '<div class="qrrs-acc-alert ' . esc_attr( $k ) . '">' . esc_html( $txt ) . '</div>';
    }
    $rows    = qrrs_due_balances( $rid );
    $money   = fn( $v ) => number_format( (float) $v, 2 ) . ' ৳';
    $total   = 0.0;
    foreach ( $rows as $r ) {
        $total += (float) $r->owed - (float) $r->repaid;
    }
    $methods = qrrs_payment_methods();
    ?>
    <div class="qrrs-cd-wrap">
        <div class="qrrs-cd-top-bar">
            <div class="qrrs-cd-due-card">
                <small>Total customer due (বাকি)</small>
                <strong><?php echo esc_html( $money( $total ) ); ?></strong>
            </div>
            <?php if ( ! empty( $rows ) ) : ?>
                <input type="search" id="qrrsCdSearch" class="qrrs-cd-search-input" placeholder="Search customer or mobile...">
            <?php endif; ?>
        </div>

        <div class="qrrs-acc-table-card" style="margin-bottom: 16px;">
            <div class="qrrs-acc-table-responsive">
                <table class="qrrs-acc-table" id="qrrsCdTable">
                    <thead>
                        <tr>
                            <th>Customer</th>
                            <th>Mobile</th>
                            <th class="text-right">Owed</th>
                            <th class="text-right">Repaid</th>
                            <th class="text-right">Balance</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ( $rows as $r ) : $bal = round( (float) $r->owed - (float) $r->repaid, 2 ); ?>
                        <tr class="qrrs-cd-row" data-search="<?php echo esc_attr( strtolower( $r->customer_name . ' ' . ( $r->phone ?? '' ) ) ); ?>">
                            <td class="qrrs-cd-name"><?php echo esc_html( $r->customer_name ); ?></td>
                            <td class="qrrs-cd-phone"><?php echo esc_html( $r->phone ?: '—' ); ?></td>
                            <td class="qrrs-cd-num"><?php echo esc_html( $money( $r->owed ) ); ?></td>
                            <td class="qrrs-cd-num"><?php echo esc_html( $money( $r->repaid ) ); ?></td>
                            <td class="qrrs-cd-bal-val <?php echo $bal > 0 ? 'has-due' : 'is-clear'; ?>"><?php echo esc_html( $money( $bal ) ); ?></td>
                        </tr>
                    <?php endforeach; ?>
                    <?php if ( empty( $rows ) ) : ?>
                        <tr>
                            <td colspan="5" class="qrrs-acc-empty">
                                <div class="empty-icon">🧾</div>
                                <div class="empty-title">No customer due yet</div>
                                <div class="empty-subtitle">Record a due below when a customer takes on credit.</div>
                            </td>
                        </tr>
                    <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <div class="qrrs-cd-forms-grid">
            <div class="qrrs-acc-card" style="margin-bottom: 0;">
                <h3 class="qrrs-acc-card-title">📝 Record a Due (বাকি)</h3>
                <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="qrrs-cd-form">
                    <input type="hidden" name="action" value="qrrs_add_due">
                    <?php wp_nonce_field( 'qrrs_add_due' ); ?>
                    <input type="text" name="customer_name" required minlength="2" maxlength="150" placeholder="Customer name" class="qrrs-cd-input" aria-label="Customer name">
                    <input type="text" name="phone" maxlength="20" placeholder="Mobile (01XXXXXXXXX)" class="qrrs-cd-input" aria-label="Mobile number">
                    <input type="number" name="amount" step="0.01" min="0.01" required placeholder="Amount (৳)" class="qrrs-cd-input" aria-label="Amount">
                    <input type="date" name="due_on" value="<?php echo esc_attr( current_time( 'Y-m-d' ) ); ?>" required class="qrrs-cd-input" aria-label="Due date">
                    <input type="text" name="note" maxlength="255" placeholder="Note (what was taken)" class="qrrs-cd-input" aria-label="Note">
                    <button type="submit" class="qrrs-cd-btn-due">Save due</button>
                </form>
            </div>

            <div class="qrrs-acc-card" style="margin-bottom: 0;">
                <h3 class="qrrs-acc-card-title">💵 Customer Paid Back</h3>
                <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="qrrs-cd-form">
                    <input type="hidden" name="action" value="qrrs_repay_due">
                    <?php wp_nonce_field( 'qrrs_repay_due' ); ?>
                    <select name="customer_key" required class="qrrs-cd-input" aria-label="Choose customer">
                        <option value="">Choose customer</option>
                        <?php foreach ( $rows as $r ) : $bal = round( (float) $r->owed - (float) $r->repaid, 2 ); if ( $bal <= 0 ) continue; ?>
                            <option value="<?php echo esc_attr( $r->customer_key ); ?>"><?php echo esc_html( $r->customer_name . ' · ' . $bal ); ?> ৳</option>
                        <?php endforeach; ?>
                    </select>
                    <select name="method" class="qrrs-cd-input" aria-label="Payment method">
                        <?php foreach ( $methods as $k => $v ) : ?><option value="<?php echo esc_attr( $k ); ?>"><?php echo esc_html( $v ); ?></option><?php endforeach; ?>
                    </select>
                    <input type="number" name="amount" step="0.01" min="0.01" required placeholder="Amount received (৳)" class="qrrs-cd-input" aria-label="Amount received">
                    <input type="text" name="reference" maxlength="100" placeholder="Trx ID (non-cash)" class="qrrs-cd-input" aria-label="Transaction ID">
                    <button type="submit" class="qrrs-cd-btn-repay">Record payment</button>
                </form>
            </div>
        </div>
    </div>

    <script>
    (function() {
        var input = document.getElementById('qrrsCdSearch');
        var table = document.getElementById('qrrsCdTable');
        if (!input || !table) return;
        input.addEventListener('input', function() {
            var q = (this.value || '').toLowerCase().trim();
            table.querySelectorAll('tbody tr.qrrs-cd-row').forEach(function(row) {
                var hay = row.getAttribute('data-search') || '';
                row.classList.toggle('is-hidden', q !== '' && hay.indexOf(q) === -1);
            });
        });
    })();
    </script>
    <?php
}
