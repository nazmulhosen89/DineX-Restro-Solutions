<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * CRM (admin / super admin only).
 *  - Customers are saved automatically from online orders (name, mobile, address).
 *  - Admin can search, view (with order history), add, edit and delete customers.
 *  - Deleting a customer does not delete their orders.
 *  - Public page: typing a known mobile number fills ONLY the name. Address is never shown.
 */

function qrrs_normalize_phone( $raw ) {
    // digits only: removes +, spaces, dashes and any suffix such as @c.us
    $p = preg_replace( '/\D/', '', (string) $raw );
    // a Bangladesh number with the country code becomes the local 01… form
    if ( 0 === strpos( $p, '880' ) && strlen( $p ) >= 12 ) $p = '0' . substr( $p, 3 );
    return $p;
}

/** Called when an online order is placed: create or update the customer. */
function qrrs_crm_upsert( $restaurant_id, $name, $phone, $address ) {
    global $wpdb;
    $t     = $wpdb->prefix . 'qrrs_customers';
    $phone = qrrs_normalize_phone( $phone );
    if ( '' === $phone ) return;
    $now      = current_time( 'mysql' );
    $existing = $wpdb->get_row( $wpdb->prepare( "SELECT id FROM $t WHERE restaurant_id = %d AND phone = %s", intval( $restaurant_id ), $phone ) );
    if ( $existing ) {
        $data = [ 'customer_name' => $name, 'last_order_at' => $now, 'updated_at' => $now ];
        if ( '' !== trim( (string) $address ) ) $data['address'] = $address; // keep the newest address
        $wpdb->update( $t, $data, [ 'id' => $existing->id ] );
    } else {
        $wpdb->insert( $t, [
            'restaurant_id' => intval( $restaurant_id ),
            'customer_name' => $name,
            'phone'         => $phone,
            'address'       => $address,
            'last_order_at' => $now,
            'created_at'    => $now,
            'updated_at'    => $now,
        ] );
    }
}

/** Public: customer name for a known mobile number (name only). */
function qrrs_ajax_public_customer_name() {
    global $wpdb;
    $r = qrrs_public_restaurant_by_token( $_POST['token'] ?? '' );
    if ( ! $r ) wp_send_json_error( 'Not allowed.' );
    $phone = qrrs_normalize_phone( sanitize_text_field( wp_unslash( $_POST['phone'] ?? '' ) ) );
    if ( ! preg_match( '/^01[3-9]\d{8}$/', $phone ) ) wp_send_json_success( [ 'name' => '' ] );
    $name = $wpdb->get_var( $wpdb->prepare(
        "SELECT customer_name FROM {$wpdb->prefix}qrrs_customers WHERE restaurant_id = %d AND phone = %s",
        intval( $r->id ), $phone
    ) );
    wp_send_json_success( [ 'name' => (string) $name ] );
}
add_action( 'wp_ajax_qrrs_public_customer_name', 'qrrs_ajax_public_customer_name' );
add_action( 'wp_ajax_nopriv_qrrs_public_customer_name', 'qrrs_ajax_public_customer_name' );

function qrrs_crm_redirect( $status, $id = 0 ) {
    $args = [ 'tab' => 'crm', 'crm_status' => $status ];
    if ( $id ) $args['crm_id'] = $id;
    wp_safe_redirect( add_query_arg( $args, home_url( '/restaurant-dashboard/' ) ) );
    exit;
}

function qrrs_crm_handle_actions( $restaurant_id, $is_admin ) {
    global $wpdb;
    $t      = $wpdb->prefix . 'qrrs_customers';
    $action = sanitize_key( $_POST['crm_action'] ?? '' );
    if ( ! isset( $_POST['crm_nonce'] ) || ! wp_verify_nonce( $_POST['crm_nonce'], 'qrrs_crm' ) ) wp_die( 'Security check failed' );
    if ( ! $is_admin ) qrrs_crm_redirect( 'error' );
    $rid = intval( $restaurant_id );

    if ( 'save' === $action ) {
        $id    = intval( $_POST['customer_id'] ?? 0 );
        $name  = sanitize_text_field( wp_unslash( $_POST['customer_name'] ?? '' ) );
        $phone = qrrs_normalize_phone( sanitize_text_field( wp_unslash( $_POST['phone'] ?? '' ) ) );
        $addr  = sanitize_textarea_field( wp_unslash( $_POST['address'] ?? '' ) );
        $notes = sanitize_textarea_field( wp_unslash( $_POST['notes'] ?? '' ) );
        if ( mb_strlen( trim( $name ) ) < 2 ) qrrs_crm_redirect( 'name_required', $id );
        if ( ! preg_match( '/^01[3-9]\d{8}$/', $phone ) ) qrrs_crm_redirect( 'phone_invalid', $id );
        $dup = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM $t WHERE restaurant_id = %d AND phone = %s AND id <> %d", $rid, $phone, $id ) );
        if ( $dup ) qrrs_crm_redirect( 'phone_exists', $id );
        $now = current_time( 'mysql' );
        if ( $id ) {
            $wpdb->update( $t, [ 'customer_name' => $name, 'phone' => $phone, 'address' => $addr, 'notes' => $notes, 'updated_at' => $now ], [ 'id' => $id, 'restaurant_id' => $rid ] );
            qrrs_crm_redirect( 'saved', $id );
        }
        $wpdb->insert( $t, [ 'restaurant_id' => $rid, 'customer_name' => $name, 'phone' => $phone, 'address' => $addr, 'notes' => $notes, 'created_at' => $now, 'updated_at' => $now ] );
        qrrs_crm_redirect( 'saved', (int) $wpdb->insert_id );
    }

    if ( 'delete' === $action ) {
        $id = intval( $_POST['customer_id'] ?? 0 );
        if ( function_exists( 'qrrs_audit' ) ) { qrrs_audit( 'crm_customer_deleted', 'customer', $id, [], $rid ); }
        $wpdb->delete( $t, [ 'id' => $id, 'restaurant_id' => $rid ] );
        qrrs_crm_redirect( 'deleted' );
    }
    qrrs_crm_redirect( 'error' );
}

/** Most ordered items of one customer (all order types, cancelled excluded). */
function qrrs_customer_favourites( $restaurant_id, $phone, $limit = 5 ) {
    global $wpdb;
    return $wpdb->get_results( $wpdb->prepare(
        "SELECT oi.item_name, SUM(oi.quantity) AS qty
         FROM {$wpdb->prefix}qrrs_order_items oi
         JOIN {$wpdb->prefix}qrrs_order_customers oc ON oc.order_id = oi.order_id
         JOIN {$wpdb->prefix}qrrs_orders o ON o.id = oi.order_id
         WHERE o.restaurant_id = %d AND oc.customer_phone = %s AND o.order_status <> 'cancelled'
         GROUP BY oi.item_name ORDER BY qty DESC LIMIT %d",
        intval( $restaurant_id ), $phone, intval( $limit )
    ) );
}

/** Admin: full CRM. Manager: read-only full view. */
function qrrs_crm_render( $restaurant_id, $is_admin, $can_view = false ) {
    global $wpdb;
    if ( ! $is_admin && ! $can_view ) {
        echo '<div class="qrrs-crm-card">CRM is for admins and managers only.</div>';
        return;
    }
    $rid  = intval( $restaurant_id );
    $t    = $wpdb->prefix . 'qrrs_customers';
    $oc   = $wpdb->prefix . 'qrrs_order_customers';
    $o    = $wpdb->prefix . 'qrrs_orders';
    $base = add_query_arg( [ 'tab' => 'crm' ], home_url( '/restaurant-dashboard/' ) );

    $msgs = [
        'saved'         => [ 'ok',  'Customer saved.' ],
        'deleted'       => [ 'ok',  'Customer deleted. Their past orders are kept.' ],
        'name_required' => [ 'err', 'Name must be at least 2 characters.' ],
        'phone_invalid' => [ 'err', 'Enter a valid mobile number (01XXXXXXXXX).' ],
        'phone_exists'  => [ 'err', 'Another customer already uses this mobile number.' ],
        'error'         => [ 'err', 'Something went wrong. Please try again.' ],
    ];
    $st = sanitize_key( $_GET['crm_status'] ?? '' );

    $view_id = intval( $_GET['crm_id'] ?? 0 );
    $editing = isset( $_GET['crm_edit'] );
    $cust    = $view_id ? $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $t WHERE id = %d AND restaurant_id = %d", $view_id, $rid ) ) : null;
    $open_modal_init = ( $is_admin && ( $editing || ( $view_id && ! $cust ) ) ) ? 'is-open' : '';

    echo '<div class="qrrs-crm-page">';

    if ( isset( $msgs[ $st ] ) ) {
        [ $k, $txt ] = $msgs[ $st ];
        $cls = ( 'ok' === $k ) ? 'qrrs-crm-notice--ok' : 'qrrs-crm-notice--err';
        echo '<div class="qrrs-crm-notice ' . esc_attr( $cls ) . '">' . esc_html( $txt ) . '</div>';
    }

    // ---- single customer: details + history ----
    if ( $cust && ! $editing ) {
        $stats = $wpdb->get_row( $wpdb->prepare(
            "SELECT COUNT(*) AS n, COALESCE(SUM(o.grand_total),0) AS total, MAX(o.created_at) AS last
             FROM $oc oc JOIN $o o ON o.id = oc.order_id
             WHERE o.restaurant_id = %d AND oc.customer_phone = %s", $rid, $cust->phone ) );
        $history = $wpdb->get_results( $wpdb->prepare(
            "SELECT o.id, o.created_at, o.order_status, o.order_type, o.grand_total
             FROM $oc oc JOIN $o o ON o.id = oc.order_id
             WHERE o.restaurant_id = %d AND oc.customer_phone = %s ORDER BY o.id DESC LIMIT 15", $rid, $cust->phone ) );
        $favs = qrrs_customer_favourites( $rid, $cust->phone, 5 );
        ?>
        <div class="qrrs-crm-card">
            <div class="qrrs-crm-detail-top">
                <div>
                    <h3 class="qrrs-crm-detail-name"><?php echo esc_html( $cust->customer_name ); ?></h3>
                    <div class="qrrs-crm-detail-meta">📞 <?php echo esc_html( $cust->phone ); ?></div>
                    <?php if ( $cust->address ) : ?>
                        <div class="qrrs-crm-detail-meta">📍 <?php echo esc_html( $cust->address ); ?></div>
                    <?php endif; ?>
                    <?php if ( $cust->notes ) : ?>
                        <div class="qrrs-crm-detail-notes">📝 <?php echo esc_html( $cust->notes ); ?></div>
                    <?php endif; ?>
                </div>
                <div class="qrrs-crm-detail-actions">
                    <?php if ( $is_admin ) : ?>
                        <button type="button"
                            class="qrrs-crm-btn-secondary qrrs-crm-edit-trigger"
                            data-id="<?php echo intval( $cust->id ); ?>"
                            data-name="<?php echo esc_attr( $cust->customer_name ); ?>"
                            data-phone="<?php echo esc_attr( $cust->phone ); ?>"
                            data-address="<?php echo esc_attr( $cust->address ?? '' ); ?>"
                            data-notes="<?php echo esc_attr( $cust->notes ?? '' ); ?>">
                            Edit
                        </button>
                    <?php endif; ?>
                    <a class="qrrs-crm-btn-secondary" href="<?php echo esc_url( $base ); ?>">Back to list</a>
                </div>
            </div>

            <div class="qrrs-crm-stats-grid">
                <div class="qrrs-crm-stat-box">
                    <small class="qrrs-crm-stat-label">Orders</small>
                    <strong class="qrrs-crm-stat-val"><?php echo intval( $stats->n ); ?></strong>
                </div>
                <div class="qrrs-crm-stat-box">
                    <small class="qrrs-crm-stat-label">Total spent</small>
                    <strong class="qrrs-crm-stat-val">৳<?php echo esc_html( number_format( (float) $stats->total, 2 ) ); ?></strong>
                </div>
                <div class="qrrs-crm-stat-box">
                    <small class="qrrs-crm-stat-label">Last order</small>
                    <strong class="qrrs-crm-stat-val"><?php echo $stats->last ? esc_html( substr( $stats->last, 0, 10 ) ) : '—'; ?></strong>
                </div>
            </div>
        </div>

        <div class="qrrs-crm-card">
            <h3 class="qrrs-crm-section-heading">Most ordered</h3>
            <?php if ( $favs ) : ?>
                <div class="qrrs-crm-fav-list">
                <?php foreach ( $favs as $f ) : ?>
                    <span class="qrrs-crm-fav-chip"><?php echo esc_html( $f->item_name ); ?> × <?php echo intval( $f->qty ); ?></span>
                <?php endforeach; ?>
                </div>
            <?php else : ?>
                <p class="qrrs-crm-subtitle">No orders yet.</p>
            <?php endif; ?>
        </div>

        <div class="qrrs-crm-card">
            <h3 class="qrrs-crm-section-heading">Order history</h3>
            <div class="qrrs-crm-table-scroll qrrs-crm-table-scroll--compact">
                <table class="qrrs-crm-table">
                    <thead>
                        <tr>
                            <th>Order</th>
                            <th>Date</th>
                            <th>Type</th>
                            <th>Status</th>
                            <th class="is-right">Total</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ( $history as $h ) : ?>
                        <tr>
                            <td>#<?php echo intval( $h->id ); ?></td>
                            <td><?php echo esc_html( substr( $h->created_at, 0, 16 ) ); ?></td>
                            <td><?php echo esc_html( str_replace( '_', ' ', $h->order_type ) ); ?></td>
                            <td><?php echo esc_html( str_replace( '_', ' ', $h->order_status ) ); ?></td>
                            <td class="is-right">৳<?php echo esc_html( number_format( (float) $h->grand_total, 2 ) ); ?></td>
                        </tr>
                    <?php endforeach; ?>
                    <?php if ( empty( $history ) ) : ?>
                        <tr><td colspan="5" class="qrrs-crm-empty-cell">No orders yet.</td></tr>
                    <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
        <?php
        qrrs_crm_render_modal( $base, $is_admin, $cust, $open_modal_init );
        echo '</div>';
        return;
    }

    // ---- list ----
    $q    = sanitize_text_field( wp_unslash( $_GET['crm_q'] ?? '' ) );
    $like = '%' . $wpdb->esc_like( $q ) . '%';
    $rows = $wpdb->get_results( $wpdb->prepare(
        "SELECT c.id, c.customer_name, c.phone, c.address, c.notes, c.last_order_at,
                (SELECT COUNT(*) FROM $oc oc JOIN $o o ON o.id = oc.order_id WHERE o.restaurant_id = c.restaurant_id AND oc.customer_phone = c.phone) AS orders_n
         FROM $t c WHERE c.restaurant_id = %d AND (c.customer_name LIKE %s OR c.phone LIKE %s)
         ORDER BY c.last_order_at DESC, c.id DESC LIMIT 200",
        $rid, $like, $like
    ) );
    ?>
    <div class="qrrs-crm-card">
        <div class="qrrs-crm-header">
            <div class="qrrs-crm-title-group">
                <h3 class="qrrs-crm-title">
                    <span class="qrrs-crm-title-badge">
                        <span class="material-icons-outlined qrrs-crm-title-icon">groups</span>
                    </span>
                    <span>Customers <span class="qrrs-crm-count">(<?php echo count( $rows ); ?>)</span></span>
                </h3>
                <p class="qrrs-crm-subtitle">Customer directory, order history, and repeat order insights.</p>
            </div>

            <div class="qrrs-crm-toolbar">
                <form method="get" role="search" class="qrrs-crm-search-form">
                    <input type="hidden" name="tab" value="crm">
                    <span class="material-icons-outlined qrrs-crm-search-icon">search</span>
                    <input type="search" name="crm_q" value="<?php echo esc_attr( $q ); ?>" placeholder="Search name or mobile" class="qrrs-crm-search-input">
                </form>

                <?php if ( $is_admin ) : ?>
                    <button type="button" class="qrrs-crm-btn-add" id="qrrsOpenAddCustomerModal">
                        <span class="material-icons-outlined">person_add</span>
                        <span>Add customer</span>
                    </button>
                <?php endif; ?>
            </div>
        </div>

        <div class="qrrs-crm-table-scroll">
            <table class="qrrs-crm-table">
                <thead>
                    <tr>
                        <th>Name</th>
                        <th>Mobile</th>
                        <th>Orders</th>
                        <th>Last order</th>
                        <th class="is-right">Action</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ( $rows as $r ) : ?>
                    <tr>
                        <td><span class="qrrs-crm-name"><?php echo esc_html( $r->customer_name ); ?></span></td>
                        <td><?php echo esc_html( $r->phone ); ?></td>
                        <td><?php echo intval( $r->orders_n ); ?></td>
                        <td><?php echo $r->last_order_at ? esc_html( substr( $r->last_order_at, 0, 10 ) ) : '—'; ?></td>
                        <td class="is-right">
                            <a class="qrrs-crm-btn-link" href="<?php echo esc_url( add_query_arg( 'crm_id', intval( $r->id ), $base ) ); ?>">View</a>
                        </td>
                    </tr>
                <?php endforeach; ?>
                <?php if ( empty( $rows ) ) : ?>
                    <tr><td colspan="5" class="qrrs-crm-empty-cell">No customers yet. They appear automatically after an online order.</td></tr>
                <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
    <?php
    qrrs_crm_render_modal( $base, $is_admin, $cust, $open_modal_init );
    echo '</div>';
}

function qrrs_crm_render_modal( $base, $is_admin, $cust, $open_modal_init ) {
    if ( ! $is_admin ) return;
    $is_edit  = (bool) $cust;
    $cid      = $is_edit ? intval( $cust->id ) : 0;
    $cname    = $is_edit ? (string) $cust->customer_name : '';
    $cphone   = $is_edit ? (string) $cust->phone : '';
    $caddr    = $is_edit ? (string) ( $cust->address ?? '' ) : '';
    $cnotes   = $is_edit ? (string) ( $cust->notes ?? '' ) : '';
    $m_title  = $is_edit ? 'Edit customer' : 'Add customer';
    $m_submit = $is_edit ? 'Update' : 'Save customer';
    ?>
    <div class="qrrs-crm-modal <?php echo esc_attr( $open_modal_init ); ?>" id="qrrsCustomerModal" role="dialog" aria-modal="true" aria-labelledby="qrrsCustomerModalTitle">
        <div class="qrrs-crm-modal-dialog">
            <div class="qrrs-crm-modal-header">
                <div class="qrrs-crm-modal-heading">
                    <span class="qrrs-crm-modal-icon-wrap">
                        <span class="material-icons-outlined" id="qrrsCustomerModalIcon"><?php echo $is_edit ? 'edit' : 'person_add'; ?></span>
                    </span>
                    <div class="qrrs-crm-modal-titles">
                        <h3 class="qrrs-crm-modal-title" id="qrrsCustomerModalTitle"><?php echo esc_html( $m_title ); ?></h3>
                        <p class="qrrs-crm-modal-sub">Customer contact details and internal notes</p>
                    </div>
                </div>
                <button type="button" class="qrrs-crm-modal-close" id="qrrsCloseCustomerModal" aria-label="Close modal">×</button>
            </div>

            <form method="post" action="<?php echo esc_url( $base ); ?>" class="qrrs-crm-form-shell" id="qrrsCustomerForm">
                <?php wp_nonce_field( 'qrrs_crm', 'crm_nonce' ); ?>
                <input type="hidden" name="crm_action" value="save">
                <input type="hidden" name="customer_id" id="qrrs_crm_customer_id" value="<?php echo intval( $cid ); ?>">

                <div class="qrrs-crm-modal-body">
                    <div class="qrrs-crm-grid-2">
                        <div class="qrrs-crm-field">
                            <label class="qrrs-crm-label" for="qrrs_crm_name">Name *</label>
                            <input type="text" name="customer_name" id="qrrs_crm_name" required value="<?php echo esc_attr( $cname ); ?>" class="qrrs-crm-input">
                        </div>
                        <div class="qrrs-crm-field">
                            <label class="qrrs-crm-label" for="qrrs_crm_phone">Mobile *</label>
                            <input type="text" name="phone" id="qrrs_crm_phone" required placeholder="01XXXXXXXXX" value="<?php echo esc_attr( $cphone ); ?>" class="qrrs-crm-input">
                        </div>
                    </div>

                    <div class="qrrs-crm-field">
                        <label class="qrrs-crm-label" for="qrrs_crm_address">Address</label>
                        <textarea name="address" id="qrrs_crm_address" rows="2" class="qrrs-crm-textarea"><?php echo esc_textarea( $caddr ); ?></textarea>
                    </div>

                    <div class="qrrs-crm-field">
                        <label class="qrrs-crm-label" for="qrrs_crm_notes">Notes</label>
                        <textarea name="notes" id="qrrs_crm_notes" rows="2" class="qrrs-crm-textarea"><?php echo esc_textarea( $cnotes ); ?></textarea>
                    </div>
                </div>

                <div class="qrrs-crm-modal-footer">
                    <?php if ( $is_edit ) : ?>
                        <button type="submit" form="qrrsDeleteCustomerForm" class="qrrs-crm-btn-danger">Delete customer</button>
                    <?php endif; ?>
                    <div class="qrrs-crm-footer-right">
                        <button type="button" class="qrrs-crm-btn-cancel" id="qrrsCancelCustomerModal">Cancel</button>
                        <button type="submit" class="qrrs-crm-btn-submit" id="qrrsSubmitCustomerBtn"><?php echo esc_html( $m_submit ); ?></button>
                    </div>
                </div>
            </form>

            <?php if ( $is_edit ) : ?>
            <form method="post" action="<?php echo esc_url( $base ); ?>" id="qrrsDeleteCustomerForm" onsubmit="return confirm('Delete this customer? Their past orders will be kept.');">
                <?php wp_nonce_field( 'qrrs_crm', 'crm_nonce' ); ?>
                <input type="hidden" name="crm_action" value="delete">
                <input type="hidden" name="customer_id" value="<?php echo intval( $cid ); ?>">
            </form>
            <?php endif; ?>
        </div>
    </div>

    <script>
    jQuery(document).ready(function($) {
        var $modal = $('#qrrsCustomerModal');

        function openAddCustomer() {
            $('#qrrs_crm_customer_id').val('0');
            $('#qrrs_crm_name').val('');
            $('#qrrs_crm_phone').val('');
            $('#qrrs_crm_address').val('');
            $('#qrrs_crm_notes').val('');
            $('#qrrsCustomerModalIcon').text('person_add');
            $('#qrrsCustomerModalTitle').text('Add customer');
            $('#qrrsSubmitCustomerBtn').text('Save customer');
            $modal.addClass('is-open');
            setTimeout(function() { $('#qrrs_crm_name').trigger('focus'); }, 60);
        }

        function openEditCustomer($btn) {
            $('#qrrs_crm_customer_id').val($btn.data('id') || '0');
            $('#qrrs_crm_name').val($btn.data('name') || '');
            $('#qrrs_crm_phone').val($btn.data('phone') || '');
            $('#qrrs_crm_address').val($btn.data('address') || '');
            $('#qrrs_crm_notes').val($btn.data('notes') || '');
            $('#qrrsCustomerModalIcon').text('edit');
            $('#qrrsCustomerModalTitle').text('Edit customer');
            $('#qrrsSubmitCustomerBtn').text('Update');
            $modal.addClass('is-open');
            setTimeout(function() { $('#qrrs_crm_name').trigger('focus'); }, 60);
        }

        $('#qrrsOpenAddCustomerModal').on('click', function(e) {
            e.preventDefault();
            openAddCustomer();
        });

        $(document).on('click', '.qrrs-crm-edit-trigger', function(e) {
            e.preventDefault();
            openEditCustomer($(this));
        });

        $('#qrrsCloseCustomerModal, #qrrsCancelCustomerModal').on('click', function(e) {
            e.preventDefault();
            $modal.removeClass('is-open');
        });

        $modal.on('click', function(e) {
            if ($(e.target).is($modal)) {
                $modal.removeClass('is-open');
            }
        });

        $(document).on('keydown', function(e) {
            if (e.key === 'Escape' && $modal.hasClass('is-open')) {
                $modal.removeClass('is-open');
            }
        });
    });
    </script>
    <?php
}

/** Handles CRM form posts early, before the dashboard prints anything (so redirects work). */
add_action( 'init', function () {
    if ( empty( $_POST['crm_action'] ) || ! is_user_logged_in() ) {
        return;
    }
    $rid      = function_exists( 'qrrs_inventory_get_active_restaurant_id' ) ? qrrs_inventory_get_active_restaurant_id() : 0;
    $is_admin = function_exists( 'qrrs_user_can_menu_at_restaurant' )
        && qrrs_user_can_menu_at_restaurant( 'crm', $rid )
        && function_exists( 'qrrs_user_can_action_at_restaurant' )
        && qrrs_user_can_action_at_restaurant( 'crm.manage', $rid );
    qrrs_crm_handle_actions( $rid, $is_admin );
} );

/**
 * Waiter view: name, masked mobile (last 4 digits), visit count and most ordered items only.
 * Search by name or by the last 4 digits. No address, no notes, no full number.
 */
function qrrs_crm_waiter_render( $restaurant_id ) {
    global $wpdb;
    $rid  = intval( $restaurant_id );
    $t    = $wpdb->prefix . 'qrrs_customers';
    $oc   = $wpdb->prefix . 'qrrs_order_customers';
    $o    = $wpdb->prefix . 'qrrs_orders';
    $q    = sanitize_text_field( wp_unslash( $_GET['crm_q'] ?? '' ) );
    $like = '%' . $wpdb->esc_like( $q ) . '%';
    $rows = $wpdb->get_results( $wpdb->prepare(
        "SELECT c.id, c.customer_name, c.phone,
                (SELECT COUNT(*) FROM $oc oc JOIN $o o ON o.id = oc.order_id WHERE o.restaurant_id = c.restaurant_id AND oc.customer_phone = c.phone) AS visits
         FROM $t c
         WHERE c.restaurant_id = %d AND (c.customer_name LIKE %s OR RIGHT(c.phone, 4) = %s)
         ORDER BY c.last_order_at DESC, c.id DESC LIMIT 100",
        $rid, $like, $q
    ) );
    ?>
    <div class="qrrs-crm-page">
        <div class="qrrs-crm-card">
            <div class="qrrs-crm-header">
                <h3 class="qrrs-crm-title">
                    <span class="qrrs-crm-title-badge">
                        <span class="material-icons-outlined qrrs-crm-title-icon">groups</span>
                    </span>
                    <span>Customers</span>
                </h3>
                <form method="get" class="qrrs-crm-search-form">
                    <input type="hidden" name="tab" value="customers">
                    <input type="search" name="crm_q" value="<?php echo esc_attr( $q ); ?>" placeholder="Name or last 4 digits" class="qrrs-crm-search-input qrrs-crm-search-input--plain">
                    <button type="submit" class="qrrs-crm-btn-secondary">Search</button>
                </form>
            </div>

            <div class="qrrs-crm-table-scroll">
                <table class="qrrs-crm-table">
                    <thead>
                        <tr>
                            <th>Name</th>
                            <th>Mobile</th>
                            <th>Visits</th>
                            <th>Most ordered</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ( $rows as $r ) :
                        $favs  = qrrs_customer_favourites( $rid, $r->phone, 3 );
                        $names = array_map( fn( $f ) => $f->item_name . ' × ' . intval( $f->qty ), $favs );
                    ?>
                        <tr>
                            <td><span class="qrrs-crm-name"><?php echo esc_html( $r->customer_name ); ?></span></td>
                            <td>•••• <?php echo esc_html( substr( $r->phone, -4 ) ); ?></td>
                            <td><?php echo intval( $r->visits ); ?></td>
                            <td><?php echo $names ? esc_html( implode( ', ', $names ) ) : '—'; ?></td>
                        </tr>
                    <?php endforeach; ?>
                    <?php if ( empty( $rows ) ) : ?>
                        <tr><td colspan="4" class="qrrs-crm-empty-cell">No matching customer.</td></tr>
                    <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
    <?php
}
