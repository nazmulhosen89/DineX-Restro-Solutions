<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Staff list (all staff, with or without login), with pay details and edit / remove.
 * Staff with login are edited on the Settings → Staff form. Staff without login are edited here.
 */

function qrrs_staff_pay_label( $type ) {
    return [ 'daily' => 'Daily', 'weekly' => 'Weekly', 'half_month' => 'Half month', 'monthly' => 'Monthly' ][ $type ] ?? 'Monthly';
}

function qrrs_staff_per_day( $type, $amount ) {
    $a = (float) $amount;
    switch ( $type ) {
        case 'daily':      return $a;
        case 'weekly':     return $a / 7;
        case 'half_month': return $a / 15;
        default:           return $a / 30;
    }
}

function qrrs_staff_display_name( $row ) {
    if ( intval( $row->user_id ) > 0 ) {
        $u = get_userdata( intval( $row->user_id ) );
        if ( $u ) return $u->display_name;
    }
    return $row->full_name !== '' ? $row->full_name : 'Staff #' . intval( $row->id );
}

add_action( 'admin_post_qrrs_staff_pay_save', function () {
    if ( ! is_user_logged_in() || ! function_exists( 'qrrs_inventory_can_manage' ) || ! qrrs_inventory_can_manage() || ( function_exists( 'qrrs_can' ) && ! qrrs_can( 'hr.staff' ) ) ) wp_die( 'Not allowed.' );
    global $wpdb;
    $id  = intval( $_POST['row_id'] ?? 0 );
    check_admin_referer( 'qrrs_staff_pay_save_' . $id );
    $rid      = intval( $_POST['restaurant_id'] ?? 0 );
    $type     = in_array( $_POST['salary_type'] ?? '', [ 'daily', 'weekly', 'half_month', 'monthly' ], true ) ? $_POST['salary_type'] : 'monthly';
    $role_key = sanitize_key( $_POST['role_key'] ?? '' );
    $row_now  = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}qrrs_staff WHERE id = %d AND restaurant_id = %d", $id, $rid ) );
    if ( $row_now && $role_key !== '' && function_exists( 'qrrs_role_base' ) && qrrs_role_find( $rid, $role_key ) ) {
        $base = qrrs_role_base( $rid, $role_key );
        $wpdb->update( $wpdb->prefix . 'qrrs_staff', [ 'staff_role' => $base ], [ 'id' => $id ], [ '%s' ], [ '%d' ] );
        if ( intval( $row_now->user_id ) > 0 ) {
            $u = get_userdata( intval( $row_now->user_id ) );
            if ( $u && ! in_array( 'administrator', (array) $u->roles, true ) ) {
                $u->set_role( $base );
                update_user_meta( $u->ID, 'qrrs_role_key', $role_key );
            }
        } else {
            $wpdb->update( $wpdb->prefix . 'qrrs_staff', [ 'staff_role' => $role_key ], [ 'id' => $id ], [ '%s' ], [ '%d' ] );
        }
    }
    $wpdb->update( $wpdb->prefix . 'qrrs_staff', [
        'full_name'     => sanitize_text_field( wp_unslash( $_POST['full_name'] ?? '' ) ),
        'phone'         => sanitize_text_field( $_POST['phone'] ?? '' ),
        'salary_type'   => $type,
        'salary_amount' => max( 0, (float) ( $_POST['salary_amount'] ?? 0 ) ),
        'status'        => ( ( $_POST['status'] ?? '' ) === 'inactive' ) ? 'inactive' : 'active',
    ], [ 'id' => $id, 'restaurant_id' => $rid ], [ '%s', '%s', '%s', '%f', '%s' ], [ '%d', '%d' ] );
    if ( function_exists( 'qrrs_audit' ) ) qrrs_audit( 'staff_pay_updated', 'staff', $id, [ 'type' => $type ], $rid );
    wp_safe_redirect( add_query_arg( [ 'tab' => 'accounts', 'acc' => 'hr' ], home_url( '/restaurant-dashboard/' ) ) ); exit;
} );

add_action( 'admin_post_qrrs_staff_row_remove', function () {
    if ( ! is_user_logged_in() || ! function_exists( 'qrrs_inventory_can_manage' ) || ! qrrs_inventory_can_manage() || ( function_exists( 'qrrs_can' ) && ! qrrs_can( 'hr.staff' ) ) ) wp_die( 'Not allowed.' );
    global $wpdb;
    $id  = intval( $_POST['row_id'] ?? 0 );
    check_admin_referer( 'qrrs_staff_row_remove_' . $id );
    $rid = intval( $_POST['restaurant_id'] ?? 0 );
    $wpdb->delete( $wpdb->prefix . 'qrrs_staff', [ 'id' => $id, 'restaurant_id' => $rid, 'user_id' => 0 ], [ '%d', '%d', '%d' ] );
    if ( function_exists( 'qrrs_audit' ) ) qrrs_audit( 'staff_removed', 'staff', $id, [], $rid );
    wp_safe_redirect( add_query_arg( [ 'tab' => 'accounts', 'acc' => 'hr' ], home_url( '/restaurant-dashboard/' ) ) ); exit;
} );

function qrrs_staff_list_html( $restaurant_id, $context = 'page' ) {
    global $wpdb;
    $rid  = intval( $restaurant_id );
    $can  = function_exists( 'qrrs_inventory_can_manage' ) && qrrs_inventory_can_manage();
    $rows = $wpdb->get_results( $wpdb->prepare(
        "SELECT * FROM {$wpdb->prefix}qrrs_staff WHERE restaurant_id = %d ORDER BY status = 'active' DESC, id ASC", $rid ) );
    $role_names = [ 'qr_manager' => 'Manager', 'qr_waiter' => 'Waiter', 'qr_kitchen' => 'Kitchen', 'qr_cashier' => 'Cashier' ];
    foreach ( qrrs_roles_get( $rid ) as $__rn ) { $role_names[ $__rn['key'] ] = $__rn['name']; }
    ?>
    <div class="qrrs-hr-panel">
        <div class="qrrs-hr-sec-title">All staff (<?php echo count( $rows ); ?>)</div>
        <?php if ( empty( $rows ) ) : ?>
            <div class="qrrs-hr-empty-box">No staff yet. Add staff below.</div>
        <?php else : ?>
        <div class="qrrs-hr-staff-list">
        <?php foreach ( $rows as $r ) :
            $name  = qrrs_staff_display_name( $r );
            $login = intval( $r->user_id ) > 0;
            $per   = qrrs_staff_per_day( $r->salary_type, $r->salary_amount ); ?>
            <details class="qrrs-hr-staff-item <?php echo $r->status === 'active' ? '' : 'is-inactive'; ?>">
                <summary class="qrrs-hr-staff-summary">
                    <span class="qrrs-hr-staff-name"><?php echo esc_html( $name ); ?></span>
                    <span class="qrrs-hr-badge qrrs-hr-badge--info"><?php echo esc_html( $role_names[ $r->staff_role ] ?? $r->staff_role ); ?></span>
                    <span class="qrrs-hr-badge <?php echo $login ? 'qrrs-hr-badge--ok' : 'qrrs-hr-badge--neutral'; ?>"><?php echo $login ? 'Has login' : 'No login'; ?></span>
                    <span class="qrrs-hr-badge <?php echo $r->status === 'active' ? 'qrrs-hr-badge--ok' : 'qrrs-hr-badge--err'; ?>"><?php echo $r->status === 'active' ? 'Active' : 'Inactive'; ?></span>
                    <span class="qrrs-hr-staff-pay">৳<?php echo esc_html( number_format( (float) $r->salary_amount, 2 ) ); ?> · <?php echo esc_html( qrrs_staff_pay_label( $r->salary_type ) ); ?> <span class="qrrs-hr-staff-perday">(≈ ৳<?php echo esc_html( number_format( $per, 2 ) ); ?>/day)</span></span>
                </summary>

                <div class="qrrs-hr-staff-phone">Phone: <?php echo esc_html( $r->phone ?: '—' ); ?></div>

                <?php if ( $can ) : ?>
                <div class="qrrs-hr-staff-edit-wrap">
                <?php if ( $login ) : ?>
                    <a href="<?php echo esc_url( add_query_arg( [ 'tab' => 'add-staff', 'action' => 'edit', 'id' => intval( $r->user_id ) ], home_url( '/restaurant-dashboard/' ) ) ); ?>" class="qrrs-hr-btn-blue">Edit login &amp; role</a>
                <?php endif; ?>
                    <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="qrrs-hr-staff-form">
                        <input type="hidden" name="action" value="qrrs_staff_pay_save">
                        <input type="hidden" name="row_id" value="<?php echo intval( $r->id ); ?>">
                        <input type="hidden" name="restaurant_id" value="<?php echo $rid; ?>">
                        <?php wp_nonce_field( 'qrrs_staff_pay_save_' . intval( $r->id ) ); ?>
                        <label class="qrrs-hr-label">Name<input type="text" name="full_name" value="<?php echo esc_attr( $r->full_name ); ?>" class="qrrs-hr-input"></label>
                        <label class="qrrs-hr-label">Phone<input type="text" name="phone" value="<?php echo esc_attr( $r->phone ); ?>" class="qrrs-hr-input"></label>
                        <label class="qrrs-hr-label">Pay type
                            <select name="salary_type" class="qrrs-hr-input">
                                <?php foreach ( [ 'daily' => 'Daily', 'weekly' => 'Weekly', 'half_month' => 'Half month', 'monthly' => 'Monthly' ] as $k => $lbl ) : ?>
                                    <option value="<?php echo $k; ?>" <?php selected( $r->salary_type, $k ); ?>><?php echo $lbl; ?></option>
                                <?php endforeach; ?>
                            </select>
                        </label>
                        <label class="qrrs-hr-label">Amount (৳)<input type="number" step="0.01" min="0" name="salary_amount" value="<?php echo esc_attr( $r->salary_amount ); ?>" class="qrrs-hr-input"></label>
                        <label class="qrrs-hr-label">Role
                            <select name="role_key" class="qrrs-hr-input">
                                <?php $cur_key = $login ? ( get_user_meta( intval( $r->user_id ), 'qrrs_role_key', true ) ?: $r->staff_role ) : $r->staff_role; ?>
                                <?php foreach ( qrrs_roles_get( $rid ) as $__rr ) : if ( empty( $__rr['active'] ) && $__rr['key'] !== $cur_key ) continue; ?>
                                    <option value="<?php echo esc_attr( $__rr['key'] ); ?>" <?php selected( $cur_key, $__rr['key'] ); ?>><?php echo esc_html( $__rr['name'] ); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </label>
                        <label class="qrrs-hr-label">Status
                            <select name="status" class="qrrs-hr-input">
                                <option value="active" <?php selected( $r->status, 'active' ); ?>>Active</option>
                                <option value="inactive" <?php selected( $r->status, 'inactive' ); ?>>Inactive</option>
                            </select>
                        </label>
                        <button type="submit" class="qrrs-hr-btn-green">Save</button>
                    </form>
                <?php if ( ! $login ) : ?>
                    <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" onsubmit="return confirm('Remove this staff member?');" class="inline-form">
                        <input type="hidden" name="action" value="qrrs_staff_row_remove">
                        <input type="hidden" name="row_id" value="<?php echo intval( $r->id ); ?>">
                        <input type="hidden" name="restaurant_id" value="<?php echo $rid; ?>">
                        <?php wp_nonce_field( 'qrrs_staff_row_remove_' . intval( $r->id ) ); ?>
                        <button type="submit" class="qrrs-hr-btn-red">Remove</button>
                    </form>
                <?php endif; ?>
                </div>
                <?php endif; ?>
            </details>
        <?php endforeach; ?>
        </div>
        <?php endif; ?>
    </div>
    <?php
}