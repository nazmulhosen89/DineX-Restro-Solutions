<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Supplier payments (Accounts & HR > Suppliers).
 *  - Due = purchases from the supplier − payments made to them.
 *  - A payment cannot be more than the due amount.
 *  - Payments are money out. They are not added to Profit & Loss again,
 *    because the cost of goods is already counted from stock usage.
 */

function qrrs_sup_user_can() {
    return function_exists( 'qrrs_menu_allowed' ) && qrrs_menu_allowed( 'accounts.suppliers' )
        && function_exists( 'qrrs_can' ) && qrrs_can( 'accounts.supplier.manage' );
}

function qrrs_sup_balances( $rid ) {
    global $wpdb;
    $p = $wpdb->prefix;
    return $wpdb->get_results( $wpdb->prepare(
        "SELECT s.id, s.supplier_name,
                COALESCE(pu.total,0) AS purchased,
                COALESCE(pa.total,0) AS paid
         FROM {$p}qrrs_suppliers s
         LEFT JOIN (SELECT supplier_id, SUM(total_amount) AS total FROM {$p}qrrs_purchases WHERE restaurant_id = %d GROUP BY supplier_id) pu ON pu.supplier_id = s.id
         LEFT JOIN (SELECT supplier_id, SUM(amount) AS total FROM {$p}qrrs_supplier_payments WHERE restaurant_id = %d GROUP BY supplier_id) pa ON pa.supplier_id = s.id
         WHERE s.restaurant_id = %d AND s.status = 'active'
         ORDER BY s.supplier_name ASC",
        intval( $rid ), intval( $rid ), intval( $rid )
    ) );
}

function qrrs_sup_due( $rid, $supplier_id ) {
    global $wpdb;
    $p = $wpdb->prefix;
    $bought = (float) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(SUM(total_amount),0) FROM {$p}qrrs_purchases WHERE restaurant_id = %d AND supplier_id = %d", intval( $rid ), intval( $supplier_id ) ) );
    $paid   = (float) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(SUM(amount),0) FROM {$p}qrrs_supplier_payments WHERE restaurant_id = %d AND supplier_id = %d", intval( $rid ), intval( $supplier_id ) ) );
    return round( $bought - $paid, 2 );
}

add_action( 'admin_post_qrrs_pay_supplier', function () {
    if ( ! is_user_logged_in() || ! qrrs_sup_user_can() ) wp_die( 'Not allowed.' );
    global $wpdb;
    check_admin_referer( 'qrrs_pay_supplier' );
    $rid    = intval( qrrs_inventory_get_active_restaurant_id() );
    $sid    = intval( $_POST['supplier_id'] ?? 0 );
    $amt    = round( (float) ( $_POST['amount'] ?? 0 ), 2 );
    $method = sanitize_key( $_POST['method'] ?? 'cash' );
    $ref    = sanitize_text_field( wp_unslash( $_POST['reference'] ?? '' ) );
    $date   = sanitize_text_field( $_POST['paid_on'] ?? '' );
    $note   = sanitize_text_field( wp_unslash( $_POST['note'] ?? '' ) );
    $back   = add_query_arg( [ 'tab' => 'accounts', 'acc' => 'suppliers' ], home_url( '/restaurant-dashboard/' ) );
    $fail   = function ( $code ) use ( $back ) { wp_safe_redirect( add_query_arg( 'sp_status', $code, $back ) ); exit; };

    $exists = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}qrrs_suppliers WHERE id = %d AND restaurant_id = %d", $sid, $rid ) );
    if ( ! $exists ) $fail( 'no_supplier' );
    if ( $amt <= 0 ) $fail( 'bad_amount' );
    if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) $fail( 'bad_date' );
    if ( ! array_key_exists( $method, qrrs_payment_methods() ) ) $fail( 'bad_method' );
    if ( 'cash' !== $method && '' === trim( $ref ) ) $fail( 'ref_needed' );
    $due = qrrs_sup_due( $rid, $sid );
    if ( $amt > $due + 0.005 ) $fail( 'over_due' );

    $wpdb->insert( $wpdb->prefix . 'qrrs_supplier_payments', [
        'restaurant_id' => $rid,
        'supplier_id'   => $sid,
        'amount'        => $amt,
        'method'        => $method,
        'reference'     => substr( $ref, 0, 100 ),
        'note'          => substr( $note, 0, 255 ),
        'paid_on'       => $date,
        'created_by'    => get_current_user_id(),
        'created_at'    => current_time( 'mysql' ),
    ] );
    $pid = (int) $wpdb->insert_id;
    qrrs_audit( 'supplier_paid', 'supplier', $sid, [ 'amount' => $amt, 'method' => $method, 'ref' => $ref, 'payment_id' => $pid ], $rid );
    wp_safe_redirect( add_query_arg( 'sp_status', 'paid', $back ) ); exit;
} );

add_action( 'admin_post_qrrs_delete_supplier_payment', function () {
    if ( ! is_user_logged_in() || ! qrrs_sup_user_can() ) wp_die( 'Not allowed.' );
    global $wpdb;
    $pid = intval( $_POST['payment_id'] ?? 0 );
    check_admin_referer( 'qrrs_delete_supplier_payment_' . $pid );
    $rid = intval( qrrs_inventory_get_active_restaurant_id() );
    $row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}qrrs_supplier_payments WHERE id = %d AND restaurant_id = %d", $pid, $rid ) );
    if ( $row ) {
        $wpdb->delete( $wpdb->prefix . 'qrrs_supplier_payments', [ 'id' => $pid ] );
        qrrs_audit( 'supplier_payment_deleted', 'supplier', intval( $row->supplier_id ), [ 'amount' => $row->amount, 'payment_id' => $pid ], $rid );
    }
    wp_safe_redirect( add_query_arg( [ 'tab' => 'accounts', 'acc' => 'suppliers', 'sp_status' => 'deleted' ], home_url( '/restaurant-dashboard/' ) ) ); exit;
} );

function qrrs_suppliers_render( $rid ) {
    if ( ! qrrs_sup_user_can() ) {
        echo '<div class="qrrs-acc-card"><p class="qrrs-sup-muted">Supplier payments are for managers and admins.</p></div>';
        return;
    }
    global $wpdb;
    $rid  = intval( $rid );
    $st   = sanitize_key( $_GET['sp_status'] ?? '' );
    $msgs = [
        'paid'        => [ 'success', 'Payment recorded.' ],
        'deleted'     => [ 'success', 'Payment removed.' ],
        'no_supplier' => [ 'error', 'Choose a supplier.' ],
        'bad_amount'  => [ 'error', 'Enter an amount greater than 0.' ],
        'bad_date'    => [ 'error', 'Choose a valid date.' ],
        'bad_method'  => [ 'error', 'Choose a payment method.' ],
        'ref_needed'  => [ 'error', 'Enter the transaction reference for this payment.' ],
        'over_due'    => [ 'error', 'The amount is more than the due to this supplier.' ],
    ];
    if ( isset( $msgs[ $st ] ) ) {
        [ $k, $txt ] = $msgs[ $st ];
        echo '<div class="qrrs-acc-alert ' . esc_attr( $k ) . '">' . esc_html( $txt ) . '</div>';
    }

    $rows      = qrrs_sup_balances( $rid );
    $money     = fn( $v ) => number_format( (float) $v, 2 ) . ' ৳';
    $total_due = 0.0;
    foreach ( $rows as $r ) {
        $total_due += (float) $r->purchased - (float) $r->paid;
    }
    $sel     = intval( $_GET['sup'] ?? 0 );
    $hist    = $sel ? $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}qrrs_supplier_payments WHERE restaurant_id = %d AND supplier_id = %d ORDER BY paid_on DESC, id DESC", $rid, $sel ) ) : [];
    $methods = qrrs_payment_methods();
    ?>
    <div class="qrrs-sup-wrap">
        <div class="qrrs-sup-summary-row">
            <div class="qrrs-sup-due-card">
                <small>Total due to suppliers</small>
                <strong><?php echo esc_html( $money( $total_due ) ); ?></strong>
            </div>
        </div>

        <div class="qrrs-acc-table-card" style="margin-bottom: 16px;">
            <div class="qrrs-acc-table-responsive">
                <table class="qrrs-acc-table qrrs-sup-table">
                    <thead>
                        <tr>
                            <th>Supplier</th>
                            <th class="text-right">Purchased</th>
                            <th class="text-right">Paid</th>
                            <th class="text-right">Due</th>
                            <th class="text-right">History</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ( $rows as $r ) :
                        $due = round( (float) $r->purchased - (float) $r->paid, 2 );
                        $is_sel = ( $sel === intval( $r->id ) );
                        $hist_url = add_query_arg( [ 'tab' => 'accounts', 'acc' => 'suppliers', 'sup' => intval( $r->id ) ], home_url( '/restaurant-dashboard/' ) );
                    ?>
                        <tr class="<?php echo $is_sel ? 'is-selected-sup' : ''; ?>">
                            <td class="qrrs-sup-name"><?php echo esc_html( $r->supplier_name ); ?></td>
                            <td class="qrrs-sup-num"><?php echo esc_html( $money( $r->purchased ) ); ?></td>
                            <td class="qrrs-sup-num"><?php echo esc_html( $money( $r->paid ) ); ?></td>
                            <td class="qrrs-sup-due-val <?php echo $due > 0 ? 'has-due' : 'is-clear'; ?>"><?php echo esc_html( $money( $due ) ); ?></td>
                            <td class="text-right">
                                <a href="<?php echo esc_url( $hist_url ); ?>" class="qrrs-sup-history-link <?php echo $is_sel ? 'is-active' : ''; ?>">History</a>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    <?php if ( empty( $rows ) ) : ?>
                        <tr>
                            <td colspan="5" class="qrrs-acc-empty">
                                <div class="empty-icon">🚚</div>
                                <div class="empty-title">No suppliers yet</div>
                                <div class="empty-subtitle">Add them in Inventory &gt; Suppliers.</div>
                            </td>
                        </tr>
                    <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <div class="qrrs-acc-card">
            <h3 class="qrrs-acc-card-title">💳 Pay a Supplier</h3>
            <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="qrrs-sup-pay-form">
                <input type="hidden" name="action" value="qrrs_pay_supplier">
                <?php wp_nonce_field( 'qrrs_pay_supplier' ); ?>
                <select name="supplier_id" required class="qrrs-sup-input" aria-label="Choose supplier">
                    <option value="">Choose supplier</option>
                    <?php foreach ( $rows as $r ) : ?>
                        <option value="<?php echo intval( $r->id ); ?>" <?php selected( $sel, $r->id ); ?>><?php echo esc_html( $r->supplier_name ); ?></option>
                    <?php endforeach; ?>
                </select>
                <input type="date" name="paid_on" value="<?php echo esc_attr( current_time( 'Y-m-d' ) ); ?>" required class="qrrs-sup-input" aria-label="Payment date">
                <select name="method" class="qrrs-sup-input" aria-label="Payment method">
                    <?php foreach ( $methods as $k => $v ) : ?>
                        <option value="<?php echo esc_attr( $k ); ?>"><?php echo esc_html( $v ); ?></option>
                    <?php endforeach; ?>
                </select>
                <input type="number" name="amount" step="0.01" min="0.01" required placeholder="Amount (৳)" class="qrrs-sup-input" aria-label="Amount">
                <input type="text" name="reference" maxlength="100" placeholder="Trx ID / reference" class="qrrs-sup-input" aria-label="Reference">
                <input type="text" name="note" maxlength="255" placeholder="Note (optional)" class="qrrs-sup-input" aria-label="Note">
                <button type="submit" class="qrrs-sup-submit-btn">Record payment</button>
            </form>
        </div>

        <?php if ( $sel ) : ?>
            <div class="qrrs-acc-table-card">
                <h3 class="qrrs-acc-card-title">🧾 Payments to This Supplier</h3>
                <div class="qrrs-acc-table-responsive">
                    <table class="qrrs-acc-table">
                        <thead>
                            <tr>
                                <th>Date</th>
                                <th>Method</th>
                                <th>Reference</th>
                                <th>Note</th>
                                <th class="text-right">Amount</th>
                                <th class="text-right">Action</th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php foreach ( $hist as $h ) : ?>
                            <tr>
                                <td class="col-date"><?php echo esc_html( $h->paid_on ); ?></td>
                                <td><span class="qrrs-acc-cat-badge"><?php echo esc_html( $methods[ $h->method ] ?? $h->method ); ?></span></td>
                                <td class="qrrs-sup-ref"><?php echo esc_html( $h->reference ?: '—' ); ?></td>
                                <td class="col-note"><?php echo esc_html( $h->note ?: '—' ); ?></td>
                                <td class="col-amount text-right"><?php echo esc_html( $money( $h->amount ) ); ?></td>
                                <td class="text-right">
                                    <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="inline-form" onsubmit="return confirm('Remove this payment?');">
                                        <input type="hidden" name="action" value="qrrs_delete_supplier_payment">
                                        <input type="hidden" name="payment_id" value="<?php echo intval( $h->id ); ?>">
                                        <?php wp_nonce_field( 'qrrs_delete_supplier_payment_' . intval( $h->id ) ); ?>
                                        <button type="submit" class="qrrs-sup-remove-btn">Remove</button>
                                    </form>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        <?php if ( empty( $hist ) ) : ?>
                            <tr>
                                <td colspan="6" class="qrrs-acc-empty">
                                    <div class="empty-title">No payments yet</div>
                                    <div class="empty-subtitle">Record a payment above to see history here.</div>
                                </td>
                            </tr>
                        <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        <?php endif; ?>
    </div>
    <?php
}
