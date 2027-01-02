<?php
/**
 * Billing & POS: online orders waiting for their advance payment to be verified.
 * The cashier checks the bank/SMS record, compares the amount, then verifies.
 */
if ( ! defined( 'ABSPATH' ) ) exit;

global $wpdb;
$av_rid = function_exists( 'qrrs_inventory_get_active_restaurant_id' ) ? intval( qrrs_inventory_get_active_restaurant_id() ) : 0;
$av_t   = $wpdb->prefix . 'qrrs_orders';
$av_oc  = $wpdb->prefix . 'qrrs_order_customers';

if ( $av_rid ) {
    $av_cols = (array) $wpdb->get_col( "SHOW COLUMNS FROM {$av_t}", 0 );
    $av_rows = [];
    if ( in_array( 'advance_status', $av_cols, true ) ) {
        $wpdb->suppress_errors( true );
        $av_rows = (array) $wpdb->get_results( $wpdb->prepare(
            "SELECT o.id, o.tracking_code, o.grand_total, o.advance_amount, o.advance_required, o.advance_txn, o.advance_sender, o.created_at, oc.customer_name, oc.customer_phone
             FROM {$av_t} o LEFT JOIN {$av_oc} oc ON oc.order_id = o.id
             WHERE o.restaurant_id = %d AND o.advance_status = 'pending'
             ORDER BY o.id DESC",
            $av_rid
        ) );
        $wpdb->suppress_errors( false );
    }
    $av_can = function_exists( 'qrrs_can' ) && qrrs_can( 'order.verify_payment' );
    ?>
    <section class="av-panel" id="av-panel">
        <div class="av-head">
            <div>
                <h3>Advance payments to verify</h3>
                <p>Check each transaction ID against the bKash / Nagad record, then verify. The kitchen receives the order after it is verified and accepted.</p>
            </div>
            <span class="av-count"><?php echo count( $av_rows ); ?> waiting</span>
        </div>

        <?php if ( empty( $av_rows ) ) : ?>
            <div class="av-empty">No advance payments are waiting for verification.</div>
        <?php endif; ?>

        <div class="av-grid">
        <?php foreach ( $av_rows as $av ) :
            $av_req  = (float) $av->advance_required;
            $av_paid = (float) $av->advance_amount;
            $av_due  = round( (float) $av->grand_total - $av_paid, 2 );
            $av_ok   = $av_paid >= $av_req;
            ?>
            <article class="av-card">
                <header>
                    <b>Order #ORD-<?php echo intval( $av->id ); ?></b>
                    <span class="av-state <?php echo $av_ok ? 'is-ok' : 'is-short'; ?>"><?php echo $av_ok ? 'Amount matches' : 'Short by ' . number_format( $av_req - $av_paid, 2 ); ?></span>
                </header>
                <dl>
                    <div><dt>Transaction ID</dt><dd><?php echo esc_html( $av->advance_txn ); ?></dd></div>
                    <div><dt>Sent from</dt><dd><?php echo esc_html( $av->advance_sender ); ?></dd></div>
                    <div><dt>Amount received</dt><dd><?php echo number_format( $av_paid, 2 ); ?></dd></div>
                    <div><dt>Minimum advance</dt><dd><?php echo number_format( $av_req, 2 ); ?></dd></div>
                    <div><dt>Order total</dt><dd><?php echo number_format( (float) $av->grand_total, 2 ); ?></dd></div>
                    <div><dt>Due after advance</dt><dd><?php echo number_format( $av_due, 2 ); ?></dd></div>
                    <div><dt>Customer</dt><dd><?php echo esc_html( $av->customer_name ); ?> · <?php echo esc_html( $av->customer_phone ); ?></dd></div>
                </dl>
                <?php if ( $av_can ) : ?>
                    <button type="button" class="av-verify" data-track="<?php echo esc_attr( $av->tracking_code ); ?>">Verify payment</button>
                <?php else : ?>
                    <div class="av-note">Only a role with "Verify advance payment" can verify.</div>
                <?php endif; ?>
            </article>
        <?php endforeach; ?>
        </div>
    </section>
    <script>
    (function () {
        if (!document.getElementById('av-style')) {
            var st = document.createElement('style');
            st.id = 'av-style';
            st.textContent = '.av-panel{margin:0 0 18px;padding:16px;border-radius:18px;background:#141414;border:1px solid #262626;color:#f5f5f5}'
                + '.av-head{display:flex;justify-content:space-between;gap:12px;align-items:flex-start;margin-bottom:12px}'
                + '.av-head h3{margin:0 0 4px;font-size:16px;font-weight:800}'
                + '.av-head p{margin:0;font-size:12.5px;color:#9ca3af}'
                + '.av-count{padding:4px 10px;border-radius:999px;background:rgba(249,115,22,.16);color:#fdba74;font-size:12px;font-weight:800;white-space:nowrap}'
                + '.av-empty{padding:14px;text-align:center;color:#9ca3af;border:1px dashed #333;border-radius:12px}'
                + '.av-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(260px,1fr));gap:12px}'
                + '.av-card{padding:14px;border-radius:14px;background:#1a1a1a;border:1px solid #2a2a2a}'
                + '.av-card header{display:flex;justify-content:space-between;gap:8px;align-items:center;margin-bottom:8px}'
                + '.av-state{padding:3px 9px;border-radius:999px;font-size:11.5px;font-weight:800}'
                + '.av-state.is-ok{background:rgba(34,197,94,.16);color:#86efac}'
                + '.av-state.is-short{background:rgba(251,191,36,.16);color:#fcd34d}'
                + '.av-card dl{margin:0 0 12px;display:grid;gap:6px}'
                + '.av-card dl div{display:flex;justify-content:space-between;gap:10px;font-size:13px}'
                + '.av-card dt{color:#9ca3af}.av-card dd{margin:0;color:#f5f5f5;font-weight:700;text-align:right}'
                + '.av-verify{width:100%;padding:10px;border-radius:10px;border:0;background:linear-gradient(135deg,#16a34a,#22c55e);color:#fff;font-weight:800;cursor:pointer}'
                + '.av-verify:disabled{opacity:.6;cursor:wait}'
                + '.av-note{font-size:12px;color:#9ca3af;text-align:center}';
            document.head.appendChild(st);
        }
        document.addEventListener('click', function (e) {
            var b = e.target.closest ? e.target.closest('.av-verify') : null;
            if (!b) return;
            b.disabled = true;
            b.textContent = 'Verifying...';
            var body = new URLSearchParams({
                action: 'qrrs_verify_advance',
                nonce: '<?php echo esc_js( wp_create_nonce( 'qrrs_verify_advance' ) ); ?>',
                track_code: b.getAttribute('data-track')
            });
            fetch('<?php echo esc_url( admin_url( 'admin-ajax.php' ) ); ?>', { method: 'POST', body: body, credentials: 'same-origin' })
                .then(function (r) { return r.json(); })
                .then(function (j) {
                    if (j && j.success) { location.reload(); return; }
                    alert((j && j.data) ? j.data : 'Could not verify the payment.');
                    b.disabled = false; b.textContent = 'Verify payment';
                })
                .catch(function () { alert('Network error. Please try again.'); b.disabled = false; b.textContent = 'Verify payment'; });
        });
    })();
    </script>
    <?php
}