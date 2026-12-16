<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Supplier management for the inventory module.
 * Suppliers are never deleted. To stop using one, set its status to inactive,
 * so past purchases keep a valid supplier record.
 *
 * Supplier types:
 *  - registered   : a regular supplier with a business record
 *  - local_market : a local bazar/shop bought from without a formal record
 *
 * Functions:
 *  qrrs_supplier_handle_actions()  - save (runs before any output)
 *  qrrs_supplier_render()          - popup form + list (runs inside the dashboard)
 */

function qrrs_supplier_types() {
    return [
        'registered'   => 'Registered Supplier',
        'local_market' => 'Local Market',
    ];
}

function qrrs_supplier_redirect( $status ) {
    wp_safe_redirect( add_query_arg( [
        'tab'         => 'inventory',
        'inv_section' => 'suppliers',
        'status'      => $status,
    ], home_url( '/restaurant-dashboard/' ) ) );
    exit;
}

function qrrs_supplier_handle_actions( $restaurant_id ) {
    global $wpdb;
    $table = $wpdb->prefix . 'qrrs_suppliers';

    if ( ! function_exists( 'qrrs_user_can_use_restaurant' ) || ! qrrs_user_can_use_restaurant( $restaurant_id )
        || ! function_exists( 'qrrs_user_can_menu_at_restaurant' ) || ! qrrs_user_can_menu_at_restaurant( 'inventory.suppliers', $restaurant_id )
        || ! function_exists( 'qrrs_user_can_action_at_restaurant' ) || ! qrrs_user_can_action_at_restaurant( 'inventory.supplier.manage', $restaurant_id ) ) {
        return;
    }

    if ( isset( $_POST['qrrs_supplier_action'] ) && 'save' === $_POST['qrrs_supplier_action'] ) {
        if ( ! isset( $_POST['qrrs_supplier_nonce'] ) || ! wp_verify_nonce( $_POST['qrrs_supplier_nonce'], 'qrrs_supplier_save' ) ) {
            wp_die( 'Security check failed' );
        }

        $name = sanitize_text_field( wp_unslash( $_POST['supplier_name'] ?? '' ) );
        if ( '' === $name ) {
            qrrs_supplier_redirect( 'supplier_name_required' );
        }

        $types = qrrs_supplier_types();
        $type  = sanitize_key( $_POST['supplier_type'] ?? 'registered' );
        if ( ! isset( $types[ $type ] ) ) {
            $type = 'registered';
        }

        $status = ( isset( $_POST['status'] ) && 'inactive' === $_POST['status'] ) ? 'inactive' : 'active';

        $data = [
            'restaurant_id' => intval( $restaurant_id ),
            'supplier_name' => $name,
            'supplier_type' => $type,
            'phone'         => sanitize_text_field( wp_unslash( $_POST['phone'] ?? '' ) ),
            'email'         => sanitize_email( wp_unslash( $_POST['email'] ?? '' ) ),
            'address'       => sanitize_textarea_field( wp_unslash( $_POST['address'] ?? '' ) ),
            'status'        => $status,
        ];
        $format = [ '%d', '%s', '%s', '%s', '%s', '%s', '%s' ];

        $edit_id = intval( $_POST['supplier_id'] ?? 0 );
        if ( $edit_id > 0 ) {
            $ok = $wpdb->update( $table, $data, [ 'id' => $edit_id, 'restaurant_id' => $restaurant_id ], $format, [ '%d', '%d' ] );
            qrrs_supplier_redirect( false !== $ok ? 'supplier_updated' : 'error' );
        }

        $data['created_by'] = get_current_user_id();
        $format[]           = '%d';
        $ok = $wpdb->insert( $table, $data, $format );
        qrrs_supplier_redirect( $ok ? 'supplier_saved' : 'error' );
    }
}

function qrrs_supplier_render( $restaurant_id, $can_manage ) {
    global $wpdb;
    $table = $wpdb->prefix . 'qrrs_suppliers';
    $types = qrrs_supplier_types();

    $messages = [
        'supplier_saved'         => [ 'ok', 'Supplier added.' ],
        'supplier_updated'       => [ 'ok', 'Supplier updated.' ],
        'supplier_name_required' => [ 'err', 'Supplier name is required.' ],
        'error'                  => [ 'err', 'Something went wrong. Please try again.' ],
    ];
    $status = isset( $_GET['status'] ) ? sanitize_key( $_GET['status'] ) : '';
    if ( isset( $messages[ $status ] ) ) {
        [ $kind, $text ] = $messages[ $status ];
        $alert_cls = 'ok' === $kind ? 'qrrs-sup-alert qrrs-sup-alert--ok' : 'qrrs-sup-alert qrrs-sup-alert--err';
        echo '<div class="' . esc_attr( $alert_cls ) . '">' . esc_html( $text ) . '</div>';
    }

    $edit_id      = isset( $_GET['supplier_id'] ) ? intval( $_GET['supplier_id'] ) : 0;
    $edit_row     = $edit_id ? $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $table WHERE id = %d AND restaurant_id = %d", $edit_id, $restaurant_id ) ) : null;
    $base_url     = add_query_arg( [ 'tab' => 'inventory', 'inv_section' => 'suppliers' ], home_url( '/restaurant-dashboard/' ) );
    $modal_open   = $edit_row ? ' is-open' : '';
    $modal_hidden = $edit_row ? 'false' : 'true';

    $rows = $wpdb->get_results( $wpdb->prepare(
        "SELECT * FROM $table WHERE restaurant_id = %d ORDER BY supplier_name ASC",
        $restaurant_id
    ) );
    ?>

    <?php if ( $can_manage ) : ?>
    <!-- Modal: Add / Edit Supplier -->
    <div id="qrrs-modal-supplier" class="qrrs-inv-modal-backdrop<?php echo esc_attr( $modal_open ); ?>" role="dialog" aria-modal="true" aria-hidden="<?php echo esc_attr( $modal_hidden ); ?>">
        <div class="qrrs-inv-modal">
            <div class="qrrs-inv-modal-head">
                <div class="qrrs-sup-card-title-wrap">
                    <span class="material-icons-outlined qrrs-sup-card-icon"><?php echo $edit_row ? 'edit_note' : 'local_shipping'; ?></span>
                    <h3 class="qrrs-inv-modal-title"><?php echo $edit_row ? 'Edit Supplier' : 'Add Supplier'; ?></h3>
                </div>
                <?php if ( $edit_row ) : ?>
                    <a href="<?php echo esc_url( $base_url ); ?>" class="qrrs-inv-modal-close" aria-label="Close modal">
                        <span class="material-icons-outlined">close</span>
                    </a>
                <?php else : ?>
                    <button type="button" class="qrrs-inv-modal-close" data-qrrs-close-modal aria-label="Close modal">
                        <span class="material-icons-outlined">close</span>
                    </button>
                <?php endif; ?>
            </div>

            <form method="post" action="<?php echo esc_url( $base_url ); ?>">
                <?php wp_nonce_field( 'qrrs_supplier_save', 'qrrs_supplier_nonce' ); ?>
                <input type="hidden" name="qrrs_supplier_action" value="save">
                <input type="hidden" name="supplier_id" value="<?php echo $edit_row ? intval( $edit_row->id ) : 0; ?>">

                <div class="qrrs-inv-form-grid">
                    <div class="qrrs-inv-field">
                        <label class="qrrs-inv-label" for="qrrs_sup_name">Supplier / Shop Name *</label>
                        <input id="qrrs_sup_name" type="text" name="supplier_name" required value="<?php echo esc_attr( $edit_row->supplier_name ?? '' ); ?>" placeholder="e.g. Fresh Meat House" class="qrrs-inv-input">
                    </div>
                    <div class="qrrs-inv-field">
                        <label class="qrrs-inv-label" for="qrrs_sup_type">Type</label>
                        <select id="qrrs_sup_type" name="supplier_type" class="qrrs-inv-select">
                            <?php foreach ( $types as $key => $label ) : ?>
                                <option value="<?php echo esc_attr( $key ); ?>" <?php selected( $edit_row->supplier_type ?? 'registered', $key ); ?>><?php echo esc_html( $label ); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="qrrs-inv-field">
                        <label class="qrrs-inv-label" for="qrrs_sup_phone">Phone</label>
                        <input id="qrrs_sup_phone" type="text" name="phone" value="<?php echo esc_attr( $edit_row->phone ?? '' ); ?>" placeholder="01XXXXXXXXX" class="qrrs-inv-input">
                    </div>
                    <div class="qrrs-inv-field">
                        <label class="qrrs-inv-label" for="qrrs_sup_email">Email</label>
                        <input id="qrrs_sup_email" type="email" name="email" value="<?php echo esc_attr( $edit_row->email ?? '' ); ?>" placeholder="supplier@gmail.com" class="qrrs-inv-input">
                    </div>
                    <div class="qrrs-inv-field">
                        <label class="qrrs-inv-label" for="qrrs_sup_status">Status</label>
                        <select id="qrrs_sup_status" name="status" class="qrrs-inv-select">
                            <option value="active"   <?php selected( $edit_row->status ?? 'active', 'active' ); ?>>Active</option>
                            <option value="inactive" <?php selected( $edit_row->status ?? '', 'inactive' ); ?>>Inactive (stop using)</option>
                        </select>
                    </div>
                    <div class="qrrs-inv-field">
                        <label class="qrrs-inv-label" for="qrrs_sup_address">Address</label>
                        <input id="qrrs_sup_address" type="text" name="address" value="<?php echo esc_attr( $edit_row->address ?? '' ); ?>" placeholder="Full store address..." class="qrrs-inv-input">
                    </div>
                </div>

                <div class="qrrs-sup-modal-actions">
                    <button type="submit" class="qrrs-inv-btn">
                        <span class="material-icons-outlined"><?php echo $edit_row ? 'save' : 'add_circle_outline'; ?></span>
                        <span><?php echo $edit_row ? 'Update Supplier' : 'Add Supplier'; ?></span>
                    </button>
                    <?php if ( $edit_row ) : ?>
                        <a href="<?php echo esc_url( $base_url ); ?>" class="qrrs-inv-btn qrrs-inv-btn--secondary">Cancel</a>
                    <?php else : ?>
                        <button type="button" class="qrrs-inv-btn qrrs-inv-btn--secondary" data-qrrs-close-modal>Cancel</button>
                    <?php endif; ?>
                </div>
            </form>
        </div>
    </div>
    <?php endif; ?>

    <div class="qrrs-inv-card">
        <div class="qrrs-sup-list-head">
            <h3 class="qrrs-inv-section-title">Suppliers List</h3>
            <?php if ( $can_manage ) : ?>
                <button type="button" class="qrrs-inv-btn" data-qrrs-open-modal="qrrs-modal-supplier">
                    <span class="material-icons-outlined"><?php echo $edit_row ? 'edit_note' : 'add_business'; ?></span>
                    <span><?php echo $edit_row ? 'Edit Supplier' : 'Add Supplier'; ?></span>
                </button>
            <?php endif; ?>
        </div>

        <div class="qrrs-inv-table-scroll">
            <table class="qrrs-inv-table">
                <thead>
                    <tr>
                        <th>Name</th>
                        <th>Type</th>
                        <th>Phone</th>
                        <th>Email</th>
                        <th>Status</th>
                        <?php if ( $can_manage ) : ?><th class="qrrs-sup-col-right">Action</th><?php endif; ?>
                    </tr>
                </thead>
                <tbody>
                <?php if ( $rows ) : foreach ( $rows as $r ) :
                    $is_active = ( 'active' === $r->status );
                    ?>
                    <tr>
                        <td><span class="qrrs-inv-item-name"><?php echo esc_html( $r->supplier_name ); ?></span></td>
                        <td><?php echo esc_html( $types[ $r->supplier_type ] ?? 'Registered Supplier' ); ?></td>
                        <td><span class="qrrs-inv-muted"><?php echo esc_html( $r->phone ?: '—' ); ?></span></td>
                        <td><span class="qrrs-inv-muted"><?php echo esc_html( $r->email ?: '—' ); ?></span></td>
                        <td>
                            <span class="qrrs-inv-pill <?php echo $is_active ? 'qrrs-inv-pill--ok' : 'qrrs-inv-pill--err'; ?>">
                                <?php echo $is_active ? 'Active' : 'Inactive'; ?>
                            </span>
                        </td>
                        <?php if ( $can_manage ) : ?>
                        <td class="qrrs-sup-col-right">
                            <a href="<?php echo esc_url( add_query_arg( 'supplier_id', intval( $r->id ), $base_url ) ); ?>" class="qrrs-inv-btn qrrs-inv-btn--secondary qrrs-inv-btn--sm">Edit</a>
                        </td>
                        <?php endif; ?>
                    </tr>
                <?php endforeach; else : ?>
                    <tr><td colspan="6" class="qrrs-inv-empty-cell">No suppliers added yet.</td></tr>
                <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>

    <?php if ( $can_manage ) : ?>
    <script>
    (function () {
        if (window.__qrrsModalBound) return;
        window.__qrrsModalBound = true;

        document.addEventListener('click', function (e) {
            var openBtn = e.target.closest('[data-qrrs-open-modal]');
            if (openBtn) {
                var modal = document.getElementById(openBtn.getAttribute('data-qrrs-open-modal'));
                if (modal) {
                    modal.classList.add('is-open');
                    modal.setAttribute('aria-hidden', 'false');
                }
                return;
            }

            if (e.target.closest('[data-qrrs-close-modal]') || (e.target.classList && e.target.classList.contains('qrrs-inv-modal-backdrop'))) {
                var backdrop = e.target.closest('.qrrs-inv-modal-backdrop') || e.target;
                if (backdrop && backdrop.classList) {
                    backdrop.classList.remove('is-open');
                    backdrop.setAttribute('aria-hidden', 'true');
                }
            }
        });

        document.addEventListener('keydown', function (e) {
            if (e.key === 'Escape') {
                document.querySelectorAll('.qrrs-inv-modal-backdrop.is-open').forEach(function (modal) {
                    modal.classList.remove('is-open');
                    modal.setAttribute('aria-hidden', 'true');
                });
            }
        });
    })();
    </script>
    <?php endif;
}
