<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Purchase (Stock In bill) module.
 *  - One purchase = one supplier invoice with many item lines.
 *  - Whole purchase is saved in one DB transaction: header, lines and stock
 *    movements either all succeed or none do.
 *  - Bill attachment (JPG/PNG/PDF, max 5 MB) is stored outside the public
 *    uploads URL and served only to logged-in managers.
 *  - Bill is mandatory when the total is above the restaurant's threshold.
 */

define( 'QRRS_BILL_MAX_BYTES', 5 * 1024 * 1024 );

function qrrs_purchase_default_settings() {
    return [ 'attachment_threshold' => 5000 ];
}

/** Per-restaurant purchase settings (stored in options, keyed by restaurant id). */
function qrrs_purchase_get_settings( $restaurant_id ) {
    $all = get_option( 'qrrs_purchase_settings', [] );
    $own = isset( $all[ $restaurant_id ] ) && is_array( $all[ $restaurant_id ] ) ? $all[ $restaurant_id ] : [];
    return wp_parse_args( $own, qrrs_purchase_default_settings() );
}

function qrrs_purchase_save_settings( $restaurant_id, $threshold ) {
    $all = get_option( 'qrrs_purchase_settings', [] );
    if ( ! is_array( $all ) ) {
        $all = [];
    }
    $all[ $restaurant_id ] = [ 'attachment_threshold' => max( 0, floatval( $threshold ) ) ];
    return update_option( 'qrrs_purchase_settings', $all, false );
}

function qrrs_purchase_bill_dir( $restaurant_id ) {
    $upload = wp_upload_dir();
    $base   = trailingslashit( $upload['basedir'] ) . 'qrrs-private/bills/' . intval( $restaurant_id );
    if ( ! is_dir( $base ) ) {
        wp_mkdir_p( $base );
    }
    $root = trailingslashit( $upload['basedir'] ) . 'qrrs-private';
    if ( ! file_exists( $root . '/.htaccess' ) ) {
        file_put_contents( $root . '/.htaccess', "Deny from all\n" );
        file_put_contents( $root . '/index.php', "<?php // Silence is golden.\n" );
    }
    return $base;
}

/**
 * Validates and stores an uploaded bill. Returns [ 'path' => relative, 'name' => original ]
 * or WP_Error-like string code on failure.
 */
function qrrs_purchase_store_bill( $restaurant_id ) {
    if ( empty( $_FILES['bill_file'] ) || UPLOAD_ERR_NO_FILE === (int) $_FILES['bill_file']['error'] ) {
        return null;
    }
    $file = $_FILES['bill_file'];
    if ( UPLOAD_ERR_OK !== (int) $file['error'] ) {
        return 'bill_upload_failed';
    }
    if ( (int) $file['size'] > QRRS_BILL_MAX_BYTES ) {
        return 'bill_too_large';
    }

    $allowed = [ 'jpg|jpeg' => 'image/jpeg', 'png' => 'image/png', 'pdf' => 'application/pdf' ];
    $check   = wp_check_filetype_and_ext( $file['tmp_name'], $file['name'], $allowed );
    if ( empty( $check['ext'] ) || empty( $check['type'] ) ) {
        return 'bill_type_not_allowed';
    }

    $dir      = qrrs_purchase_bill_dir( $restaurant_id );
    $new_name = wp_generate_password( 32, false, false ) . '.' . $check['ext'];
    $dest     = $dir . '/' . $new_name;

    if ( ! move_uploaded_file( $file['tmp_name'], $dest ) ) {
        return 'bill_upload_failed';
    }

    return [
        'path' => 'qrrs-private/bills/' . intval( $restaurant_id ) . '/' . $new_name,
        'name' => sanitize_file_name( $file['name'] ),
    ];
}

function qrrs_purchase_redirect( $status ) {
    wp_safe_redirect( add_query_arg( [
        'tab'         => 'inventory',
        'inv_section' => 'stock-in',
        'status'      => $status,
    ], home_url( '/restaurant-dashboard/' ) ) );
    exit;
}

/**
 * Handles the Stock In / Purchase form.
 */
function qrrs_purchase_handle_save( $restaurant_id ) {
    global $wpdb;
    $p_table    = $wpdb->prefix . 'qrrs_purchases';
    $pi_table   = $wpdb->prefix . 'qrrs_purchase_items';
    $item_table = $wpdb->prefix . 'qrrs_inventory_items';
    $sup_table  = $wpdb->prefix . 'qrrs_suppliers';

    if ( ! isset( $_POST['qrrs_inventory_nonce'] ) || ! wp_verify_nonce( $_POST['qrrs_inventory_nonce'], 'qrrs_inventory_action' )
        || ! function_exists( 'qrrs_user_can_use_restaurant' ) || ! qrrs_user_can_use_restaurant( $restaurant_id )
        || ! function_exists( 'qrrs_user_can_menu_at_restaurant' ) || ! qrrs_user_can_menu_at_restaurant( 'inventory.stock-in', $restaurant_id )
        || ! function_exists( 'qrrs_user_can_action_at_restaurant' ) || ! qrrs_user_can_action_at_restaurant( 'inventory.purchase', $restaurant_id ) ) {
        wp_die( 'Security check failed' );
    }

    $supplier_id = intval( $_POST['supplier_id'] ?? 0 );
    $supplier    = $wpdb->get_row( $wpdb->prepare(
        "SELECT id, status FROM $sup_table WHERE id = %d AND restaurant_id = %d",
        $supplier_id,
        $restaurant_id
    ) );
    if ( ! $supplier || 'active' !== $supplier->status ) {
        qrrs_purchase_redirect( 'purchase_supplier_invalid' );
    }

    $invoice_no = sanitize_text_field( wp_unslash( $_POST['invoice_no'] ?? '' ) );
    if ( '' === trim( $invoice_no ) || strlen( $invoice_no ) > 100 ) {
        qrrs_purchase_redirect( 'purchase_invoice_required' );
    }
    $invoice_date = sanitize_text_field( $_POST['invoice_date'] ?? '' );
    if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $invoice_date ) ) {
        $invoice_date = current_time( 'Y-m-d' );
    }

    $dup = $wpdb->get_var( $wpdb->prepare(
        "SELECT id FROM $p_table WHERE restaurant_id = %d AND supplier_id = %d AND invoice_no = %s",
        $restaurant_id,
        $supplier_id,
        $invoice_no
    ) );
    if ( $dup ) {
        qrrs_purchase_redirect( 'purchase_duplicate_invoice' );
    }

    $item_ids = isset( $_POST['item_id'] ) && is_array( $_POST['item_id'] ) ? $_POST['item_id'] : [];
    $qtys     = isset( $_POST['qty'] ) && is_array( $_POST['qty'] ) ? $_POST['qty'] : [];
    $costs    = isset( $_POST['unit_cost'] ) && is_array( $_POST['unit_cost'] ) ? $_POST['unit_cost'] : [];

    $lines = [];
    foreach ( $item_ids as $i => $raw_id ) {
        $item_id = intval( $raw_id );
        $qty     = floatval( $qtys[ $i ] ?? 0 );
        $cost    = floatval( $costs[ $i ] ?? 0 );
        if ( 0 === $item_id && $qty <= 0 ) {
            continue;
        }
        if ( $item_id <= 0 || $qty <= 0 || $cost < 0 ) {
            qrrs_purchase_redirect( 'purchase_line_invalid' );
        }
        $lines[] = [
            'item_id' => $item_id,
            'qty'     => round( $qty, 4 ),
            'cost'    => round( $cost, 2 ),
        ];
    }
    if ( empty( $lines ) ) {
        qrrs_purchase_redirect( 'purchase_no_items' );
    }

    $ids_sql = implode( ',', array_unique( array_map( fn( $l ) => $l['item_id'], $lines ) ) );
    $valid   = $wpdb->get_col( $wpdb->prepare(
        "SELECT id FROM $item_table WHERE restaurant_id = %d AND status = 'active' AND id IN ($ids_sql)",
        $restaurant_id
    ) );
    $valid = array_map( 'intval', $valid );
    foreach ( $lines as $l ) {
        if ( ! in_array( $l['item_id'], $valid, true ) ) {
            qrrs_purchase_redirect( 'purchase_line_invalid' );
        }
    }

    $total = 0;
    foreach ( $lines as &$l ) {
        $l['total'] = round( $l['qty'] * $l['cost'], 2 );
        $total     += $l['total'];
    }
    unset( $l );
    $total = round( $total, 2 );

    $settings  = qrrs_purchase_get_settings( $restaurant_id );
    $threshold = floatval( $settings['attachment_threshold'] );
    $bill      = qrrs_purchase_store_bill( $restaurant_id );

    if ( is_string( $bill ) ) {
        qrrs_purchase_redirect( $bill );
    }
    if ( null === $bill && $total > $threshold ) {
        qrrs_purchase_redirect( 'bill_required' );
    }

    $wpdb->query( 'START TRANSACTION' );
    $fail = function ( $status ) use ( $wpdb, $bill ) {
        $wpdb->query( 'ROLLBACK' );
        if ( is_array( $bill ) ) {
            @unlink( trailingslashit( wp_upload_dir()['basedir'] ) . $bill['path'] );
        }
        qrrs_purchase_redirect( $status );
    };

    $header_ok = $wpdb->insert( $p_table, [
        'restaurant_id'      => $restaurant_id,
        'supplier_id'        => $supplier_id,
        'invoice_no'         => $invoice_no,
        'invoice_date'       => $invoice_date,
        'total_amount'       => $total,
        'bill_file'          => is_array( $bill ) ? $bill['path'] : '',
        'bill_original_name' => is_array( $bill ) ? $bill['name'] : '',
        'notes'              => sanitize_textarea_field( wp_unslash( $_POST['notes'] ?? '' ) ),
        'created_by'         => get_current_user_id(),
        'created_at'         => current_time( 'mysql' ),
    ] );
    if ( ! $header_ok ) {
        $fail( 'purchase_save_failed' );
    }
    $purchase_id = (int) $wpdb->insert_id;

    foreach ( $lines as $l ) {
        $line_ok = $wpdb->insert( $pi_table, [
            'purchase_id'       => $purchase_id,
            'restaurant_id'     => $restaurant_id,
            'inventory_item_id' => $l['item_id'],
            'quantity'          => $l['qty'],
            'unit_cost'         => $l['cost'],
            'line_total'        => $l['total'],
        ] );
        if ( ! $line_ok ) {
            $fail( 'purchase_save_failed' );
        }

        $stock_ok = qrrs_inventory_add_stock_movement( [
            'restaurant_id'     => $restaurant_id,
            'inventory_item_id' => $l['item_id'],
            'movement_type'     => 'purchase',
            'quantity_in'       => $l['qty'],
            'quantity_out'      => 0,
            'unit_cost'         => $l['cost'],
            'reference_type'    => 'purchase',
            'reference_id'      => $purchase_id,
            'note'              => 'Invoice ' . $invoice_no,
            'created_by'        => get_current_user_id(),
            'in_transaction'    => true,
        ] );
        if ( false === $stock_ok ) {
            $fail( 'purchase_stock_failed' );
        }
    }

    $wpdb->query( 'COMMIT' );
    qrrs_purchase_redirect( 'purchase_saved' );
}

/**
 * Serves a stored bill to a logged-in manager of the same restaurant.
 */
add_action( 'admin_post_qrrs_download_bill', function () {
    global $wpdb;
    if ( ! is_user_logged_in() ) {
        wp_die( 'Not allowed' );
    }
    $id = intval( $_GET['id'] ?? 0 );
    if ( ! wp_verify_nonce( $_GET['_wpnonce'] ?? '', 'qrrs_download_bill_' . $id ) ) {
        wp_die( 'Security check failed' );
    }
    $restaurant_id = qrrs_inventory_get_active_restaurant_id();
    if ( ! function_exists( 'qrrs_user_can_use_restaurant' ) || ! qrrs_user_can_use_restaurant( $restaurant_id )
        || ! function_exists( 'qrrs_user_can_action_at_restaurant' ) || ! qrrs_user_can_action_at_restaurant( 'inventory.purchase', $restaurant_id ) ) wp_die( 'Not allowed' );
    $row           = $wpdb->get_row( $wpdb->prepare(
        "SELECT bill_file, bill_original_name FROM {$wpdb->prefix}qrrs_purchases WHERE id = %d AND restaurant_id = %d",
        $id,
        $restaurant_id
    ) );
    if ( ! $row || '' === $row->bill_file ) {
        wp_die( 'Bill not found' );
    }
    $path = trailingslashit( wp_upload_dir()['basedir'] ) . $row->bill_file;
    if ( ! is_file( $path ) ) {
        wp_die( 'Bill file missing' );
    }
    $ext  = strtolower( pathinfo( $path, PATHINFO_EXTENSION ) );
    $mime = 'pdf' === $ext ? 'application/pdf' : ( 'png' === $ext ? 'image/png' : 'image/jpeg' );
    nocache_headers();
    header( 'Content-Type: ' . $mime );
    header( 'Content-Disposition: inline; filename="' . basename( $row->bill_original_name ?: $path ) . '"' );
    header( 'Content-Length: ' . filesize( $path ) );
    readfile( $path );
    exit;
} );

/** Saves the purchase settings card (bill attachment threshold). */
function qrrs_purchase_handle_settings( $restaurant_id ) {
    if ( ! isset( $_POST['qrrs_inventory_nonce'] ) || ! wp_verify_nonce( $_POST['qrrs_inventory_nonce'], 'qrrs_inventory_action' )
        || ! function_exists( 'qrrs_user_can_use_restaurant' ) || ! qrrs_user_can_use_restaurant( $restaurant_id )
        || ! function_exists( 'qrrs_user_can_menu_at_restaurant' ) || ! qrrs_user_can_menu_at_restaurant( 'inventory.overview', $restaurant_id )
        || ! function_exists( 'qrrs_user_can_action_at_restaurant' ) || ! qrrs_user_can_action_at_restaurant( 'inventory.purchase', $restaurant_id ) ) {
        wp_die( 'Security check failed' );
    }
    $threshold = floatval( $_POST['attachment_threshold'] ?? 0 );
    qrrs_purchase_save_settings( $restaurant_id, $threshold );
    wp_safe_redirect( add_query_arg( [
        'tab'         => 'inventory',
        'inv_section' => 'overview',
        'status'      => 'purchase_settings_saved',
    ], home_url( '/restaurant-dashboard/' ) ) );
    exit;
}

/** Status messages for the Stock In / purchase page. */
function qrrs_purchase_status_messages() {
    return [
        'purchase_saved'             => [ 'ok',  'Purchase saved and stock updated.' ],
        'purchase_settings_saved'    => [ 'ok',  'Purchase settings saved.' ],
        'purchase_supplier_invalid'  => [ 'err', 'Please select an active supplier.' ],
        'purchase_invoice_required'  => [ 'err', 'Invoice number is required.' ],
        'purchase_duplicate_invoice' => [ 'err', 'This invoice number already exists for this supplier.' ],
        'purchase_no_items'          => [ 'err', 'Add at least one item to the purchase.' ],
        'purchase_line_invalid'      => [ 'err', 'Check item lines: each needs an item, a quantity above 0 and a valid cost.' ],
        'bill_required'              => [ 'err', 'Bill attachment is required for purchases above the set limit.' ],
        'bill_too_large'             => [ 'err', 'Bill file must be 5 MB or smaller.' ],
        'bill_type_not_allowed'      => [ 'err', 'Bill must be a JPG, PNG or PDF file.' ],
        'bill_upload_failed'         => [ 'err', 'Bill upload failed. Please try again.' ],
        'purchase_save_failed'       => [ 'err', 'Purchase could not be saved. Nothing was changed.' ],
        'purchase_stock_failed'      => [ 'err', 'Stock could not be updated. Nothing was saved.' ],
    ];
}

/** Renders the Stock In / Purchase page: supplier, invoice, bill, and many item lines. */
function qrrs_purchase_render_form( $restaurant_id, $can_manage ) {
    global $wpdb;

    if ( ! $can_manage ) {
        echo '<div class="qrrs-inv-empty-state"><h3>You do not have access to Stock In.</h3></div>';
        return;
    }

    $suppliers = $wpdb->get_results( $wpdb->prepare(
        "SELECT id, supplier_name FROM {$wpdb->prefix}qrrs_suppliers WHERE restaurant_id = %d AND status = 'active' ORDER BY supplier_name ASC",
        $restaurant_id
    ) );
    $items = $wpdb->get_results( $wpdb->prepare(
        "SELECT i.id, i.item_name, i.cost_per_unit, u.unit_code
         FROM {$wpdb->prefix}qrrs_inventory_items i
         LEFT JOIN {$wpdb->prefix}qrrs_inventory_units u ON u.id = i.unit_id
         WHERE i.restaurant_id = %d AND i.status = 'active'
         ORDER BY i.item_name ASC",
        $restaurant_id
    ) );

    $threshold  = floatval( qrrs_purchase_get_settings( $restaurant_id )['attachment_threshold'] );
    $action_url = add_query_arg( [ 'tab' => 'inventory', 'inv_section' => 'stock-in' ], home_url( '/restaurant-dashboard/' ) );

    $item_options = '<option value="">Select item</option>';
    foreach ( $items as $it ) {
        $label        = $it->item_name . ( $it->unit_code ? ' (' . $it->unit_code . ')' : '' );
        $item_options .= '<option value="' . intval( $it->id ) . '" data-cost="' . esc_attr( $it->cost_per_unit ) . '">' . esc_html( $label ) . '</option>';
    }
    ?>
    

    <div class="qrrs-inv-card qrrs-pur-box">
        <div class="qrrs-pur-head">
            <div>
                <h3 class="qrrs-inv-section-title" style="margin:0;">Stock In / Purchase Entry</h3>
                <p class="qrrs-pur-sub">Record a supplier invoice and update raw material stock in one go.</p>
            </div>
        </div>

        <?php if ( empty( $suppliers ) ) : ?>
            <div class="qrrs-inv-empty-state">
                <h3>No Active Supplier Found</h3>
                <p class="qrrs-inv-muted">Add an active supplier in the Suppliers section before recording a purchase.</p>
            </div>
        <?php elseif ( empty( $items ) ) : ?>
            <div class="qrrs-inv-empty-state">
                <h3>No Active Raw Material Found</h3>
                <p class="qrrs-inv-muted">Add raw materials in the Raw Materials section before recording a purchase.</p>
            </div>
        <?php else : ?>
            <div class="qrrs-pur-meta-strip">
                <div class="qrrs-pur-stat">
                    <span class="qrrs-pur-stat-label">Active Lines</span>
                    <span class="qrrs-pur-stat-val" id="qrrs-pur-line-count">0</span>
                </div>
                <div class="qrrs-pur-stat">
                    <span class="qrrs-pur-stat-label">Estimated Bill Total</span>
                    <span class="qrrs-pur-stat-val">৳<span id="qrrs-pur-top-total">0.00</span></span>
                </div>
                <div class="qrrs-pur-stat">
                    <span class="qrrs-pur-stat-label">Bill Rule</span>
                    <?php if ( $threshold > 0 ) : ?>
                        <span class="qrrs-pur-bill-status is-opt" id="qrrs-pur-bill-badge">
                            Optional up to ৳<?php echo esc_html( number_format( $threshold, 2 ) ); ?>
                        </span>
                    <?php else : ?>
                        <span class="qrrs-pur-bill-status is-req" id="qrrs-pur-bill-badge">
                            Bill Required Above ৳0.00
                        </span>
                    <?php endif; ?>
                </div>
            </div>

            <form method="post" action="<?php echo esc_url( $action_url ); ?>" enctype="multipart/form-data" id="qrrs-purchase-form">
                <?php wp_nonce_field( 'qrrs_inventory_action', 'qrrs_inventory_nonce' ); ?>
                <input type="hidden" name="qrrs_inventory_action" value="save_purchase">

                <div class="qrrs-inv-form-grid">
                    <div class="qrrs-inv-field">
                        <label class="qrrs-inv-label" for="qrrs_pur_supplier">Supplier *</label>
                        <select id="qrrs_pur_supplier" name="supplier_id" required class="qrrs-inv-select">
                            <option value="">Select supplier</option>
                            <?php foreach ( $suppliers as $sp ) : ?>
                                <option value="<?php echo intval( $sp->id ); ?>"><?php echo esc_html( $sp->supplier_name ); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="qrrs-inv-field">
                        <label class="qrrs-inv-label" for="qrrs_pur_invoice">Invoice / Bill No *</label>
                        <input id="qrrs_pur_invoice" type="text" name="invoice_no" maxlength="100" required placeholder="e.g. INV-2026-0041" class="qrrs-inv-input">
                    </div>

                    <div class="qrrs-inv-field">
                        <label class="qrrs-inv-label" for="qrrs_pur_date">Invoice Date</label>
                        <input id="qrrs_pur_date" type="date" name="invoice_date" value="<?php echo esc_attr( current_time( 'Y-m-d' ) ); ?>" class="qrrs-inv-input">
                    </div>

                    <div class="qrrs-inv-field">
                        <label class="qrrs-inv-label" for="qrrs_pur_bill">Bill Attachment</label>
                        <input id="qrrs_pur_bill" type="file" name="bill_file" accept=".jpg,.jpeg,.png,.pdf" class="qrrs-inv-input">
                        <span class="qrrs-pur-sub">
                            JPG, PNG or PDF · Max 5 MB<?php echo $threshold > 0 ? ' · Mandatory above ৳' . esc_html( number_format( $threshold, 2 ) ) : ''; ?>
                        </span>
                    </div>

                    <div class="qrrs-inv-field is-full">
                        <label class="qrrs-inv-label" for="qrrs_pur_notes">Notes</label>
                        <input id="qrrs_pur_notes" type="text" name="notes" maxlength="255" placeholder="Optional delivery or payment note" class="qrrs-inv-input">
                    </div>
                </div>

                <div style="margin-top:20px;">
                    <h4 class="qrrs-inv-section-title" style="margin-bottom:10px;">Items in This Bill</h4>
                    <div class="qrrs-inv-table-scroll">
                        <table class="qrrs-inv-table" id="qrrs-purchase-lines">
                            <thead>
                                <tr>
                                    <th>Raw Material</th>
                                    <th style="width:140px;">Quantity</th>
                                    <th style="width:160px;">Unit Cost (৳)</th>
                                    <th style="width:150px;">Line Total (৳)</th>
                                    <th style="width:64px;">Action</th>
                                </tr>
                            </thead>
                            <tbody></tbody>
                            <tfoot>
                                <tr>
                                    <td colspan="3" style="text-align:right; font-weight:800;">Bill Total</td>
                                    <td style="font-weight:800;">৳<span id="qrrs-purchase-total">0.00</span></td>
                                    <td></td>
                                </tr>
                            </tfoot>
                        </table>
                    </div>
                </div>

                <div class="qrrs-pur-foot-bar">
                    <button type="button" class="qrrs-inv-btn qrrs-inv-btn--secondary qrrs-inv-btn--sm" id="qrrs-add-line">
                        <span class="material-icons-outlined">add</span>
                        <span>Add Item Line</span>
                    </button>

                    <button type="submit" class="qrrs-inv-btn">
                        <span class="material-icons-outlined">check_circle</span>
                        <span>Save Purchase</span>
                    </button>
                </div>
            </form>

            <template id="qrrs-line-template">
                <tr>
                    <td><select name="item_id[]" class="qrrs-inv-select qrrs-line-item"><?php echo $item_options; ?></select></td>
                    <td><input type="number" name="qty[]" step="0.0001" min="0" placeholder="0.00" class="qrrs-inv-input qrrs-line-qty"></td>
                    <td><input type="number" name="unit_cost[]" step="0.01" min="0" placeholder="0.00" class="qrrs-inv-input qrrs-line-cost"></td>
                    <td><strong class="qrrs-line-total">0.00</strong></td>
                    <td>
                        <button type="button" class="qrrs-inv-btn qrrs-inv-btn--danger qrrs-inv-btn--sm qrrs-line-remove" title="Remove line">&times;</button>
                    </td>
                </tr>
            </template>

            <script>
            (function () {
                var form = document.getElementById('qrrs-purchase-form');
                if (!form) return;

                var tbody      = document.querySelector('#qrrs-purchase-lines tbody');
                var tpl        = document.getElementById('qrrs-line-template');
                var totalE     = document.getElementById('qrrs-purchase-total');
                var topTotalE  = document.getElementById('qrrs-pur-top-total');
                var lineCountE = document.getElementById('qrrs-pur-line-count');
                var billBadge  = document.getElementById('qrrs-pur-bill-badge');
                var threshold  = <?php echo wp_json_encode( $threshold ); ?>;

                function recalc() {
                    var grand = 0;
                    var activeLines = 0;

                    tbody.querySelectorAll('tr').forEach(function (tr) {
                        var itemVal = tr.querySelector('.qrrs-line-item').value;
                        var q = parseFloat(tr.querySelector('.qrrs-line-qty').value) || 0;
                        var c = parseFloat(tr.querySelector('.qrrs-line-cost').value) || 0;
                        var t = Math.round(q * c * 100) / 100;

                        tr.querySelector('.qrrs-line-total').textContent = t.toFixed(2);
                        grand += t;

                        if (itemVal || q > 0) {
                            activeLines++;
                        }
                    });

                    var grandFixed = (Math.round(grand * 100) / 100).toFixed(2);
                    if (totalE) totalE.textContent = grandFixed;
                    if (topTotalE) topTotalE.textContent = grandFixed;
                    if (lineCountE) lineCountE.textContent = String(activeLines);

                    if (billBadge && threshold > 0) {
                        if (grand > threshold) {
                            billBadge.classList.remove('is-opt');
                            billBadge.classList.add('is-req');
                            billBadge.textContent = 'Bill Required (Over ৳' + threshold.toFixed(2) + ')';
                        } else {
                            billBadge.classList.remove('is-req');
                            billBadge.classList.add('is-opt');
                            billBadge.textContent = 'Optional up to ৳' + threshold.toFixed(2);
                        }
                    }
                }

                function addLine() {
                    var node = tpl.content.cloneNode(true);
                    tbody.appendChild(node);
                    var tr = tbody.lastElementChild;

                    tr.querySelector('.qrrs-line-item').addEventListener('change', function (e) {
                        var opt  = e.target.options[e.target.selectedIndex];
                        var cost = tr.querySelector('.qrrs-line-cost');
                        if (opt && opt.dataset.cost && !cost.value) {
                            cost.value = opt.dataset.cost;
                        }
                        recalc();
                    });

                    tr.querySelectorAll('.qrrs-line-qty, .qrrs-line-cost').forEach(function (el) {
                        el.addEventListener('input', recalc);
                    });

                    tr.querySelector('.qrrs-line-remove').addEventListener('click', function () {
                        if (tbody.rows.length > 1) {
                            tr.remove();
                        } else {
                            tr.querySelector('.qrrs-line-item').value = '';
                            tr.querySelector('.qrrs-line-qty').value  = '';
                            tr.querySelector('.qrrs-line-cost').value = '';
                        }
                        recalc();
                    });

                    recalc();
                }

                document.getElementById('qrrs-add-line').addEventListener('click', addLine);
                for (var i = 0; i < 3; i++) {
                    addLine();
                }
            })();
            </script>
        <?php endif; ?>
    </div>
    <?php
}
