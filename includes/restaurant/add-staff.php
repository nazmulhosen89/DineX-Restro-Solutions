<?php
if ( ! defined( 'ABSPATH' ) ) exit;
if ( ! ( qrrs_is_project_admin() ) && ! qrrs_menu_allowed( 'settings.staff' ) ) {
    QRRS_Auth::is_admin_only();
}

$sm_css_rel = 'assets/css/staff-manager-pro.css';
if ( defined( 'QRRS_PLUGIN_DIR' ) && defined( 'QRRS_PLUGIN_URL' ) && file_exists( QRRS_PLUGIN_DIR . $sm_css_rel ) ) {
    wp_enqueue_style(
        'qrrs-staff-manager-pro',
        QRRS_PLUGIN_URL . $sm_css_rel,
        [],
        filemtime( QRRS_PLUGIN_DIR . $sm_css_rel )
    );
}

global $wpdb;

$edit_mode   = false;
$staff_data  = null;
$staff_table = $wpdb->prefix . 'qrrs_staff';
$res_table   = $wpdb->prefix . 'qrrs_restaurants';
$staff_list_url = add_query_arg( [ 'tab' => 'settings', 'set' => 'staff' ], home_url( '/restaurant-dashboard/' ) );

// 1. Restaurant ID
if ( ! session_id() ) {
    session_start();
}
$active_res_id = isset( $_SESSION['qrrs_active_res_id'] ) ? intval( $_SESSION['qrrs_active_res_id'] ) : 0;

if ( ! $active_res_id && ! isset( $_GET['action'] ) ) {
    echo '<div class="qrrs-sm-wrap is-light-theme"><div class="qrrs-sm-empty">Please select a restaurant from the dashboard first.</div></div>';
    return;
}
if ( $active_res_id && function_exists( 'qrrs_user_can_use_restaurant' ) && ! qrrs_user_can_use_restaurant( $active_res_id ) ) {
    wp_die( 'You cannot access staff for this restaurant.' );
}

// 2. Delete
if ( isset( $_GET['action'] ) && 'delete' === $_GET['action'] && isset( $_GET['id'] ) ) {
    $uid_to_delete = intval( $_GET['id'] );
    check_admin_referer( 'qrrs_delete_staff_' . $uid_to_delete );
    $staff_rid = (int) $wpdb->get_var( $wpdb->prepare( "SELECT restaurant_id FROM $staff_table WHERE user_id = %d LIMIT 1", $uid_to_delete ) );
    if ( ! $staff_rid || $staff_rid !== $active_res_id || ( function_exists( 'qrrs_user_can_use_restaurant' ) && ! qrrs_user_can_use_restaurant( $staff_rid ) ) ) {
        wp_die( 'You cannot remove staff from another restaurant.' );
    }
    if ( ! qrrs_is_project_admin() && ( ! qrrs_user_can_menu_at_restaurant( 'settings.staff', $staff_rid ) || ! qrrs_user_can_action_at_restaurant( 'hr.staff', $staff_rid ) ) ) wp_die( 'Your role cannot manage staff.' );
    $target_user = get_userdata( $uid_to_delete );
    if ( ! $target_user || in_array( 'administrator', (array) $target_user->roles, true ) ) {
        wp_die( 'WordPress administrator accounts cannot be removed from restaurant staff.' );
    }
    if ( ! qrrs_can_manage_admin_account( (array) $target_user->roles, intval( qrrs_inventory_get_active_restaurant_id() ) ) ) {
        echo "<div class='qrrs-toast error'>Only the WordPress administrator can remove a restaurant admin account.</div>"; return;
    }
    if ( function_exists( 'qrrs_audit' ) ) {
        qrrs_audit( 'staff_removed', 'user', (int) $uid_to_delete, [], 0 );
    }
    $wpdb->delete( $staff_table, [ 'user_id' => $uid_to_delete ] );
    require_once ABSPATH . 'wp-admin/includes/user.php';
    wp_delete_user( $uid_to_delete );
    echo "<div class='qrrs-toast success'>Staff member removed successfully!</div>";
}

// 3. Edit Mode Detect
if ( isset( $_GET['action'] ) && 'edit' === $_GET['action'] && isset( $_GET['id'] ) ) {
    $edit_mode  = true;
    $staff_id   = intval( $_GET['id'] );
    $staff_rid  = (int) $wpdb->get_var( $wpdb->prepare( "SELECT restaurant_id FROM $staff_table WHERE user_id = %d LIMIT 1", $staff_id ) );
    if ( ! $staff_rid || $staff_rid !== $active_res_id || ( function_exists( 'qrrs_user_can_use_restaurant' ) && ! qrrs_user_can_use_restaurant( $staff_rid ) ) ) {
        wp_die( 'You cannot edit staff from another restaurant.' );
    }
    if ( ! qrrs_is_project_admin() && ( ! qrrs_user_can_menu_at_restaurant( 'settings.staff', $staff_rid ) || ! qrrs_user_can_action_at_restaurant( 'hr.staff', $staff_rid ) ) ) wp_die( 'Your role cannot manage staff.' );
    $staff_data = get_userdata( $staff_id );
    if ( ! $staff_data || in_array( 'administrator', (array) $staff_data->roles, true ) ) {
        wp_die( 'WordPress administrator accounts cannot be managed from restaurant staff.' );
    }
    if ( ! qrrs_can_manage_admin_account( (array) $staff_data->roles, intval( qrrs_inventory_get_active_restaurant_id() ) ) ) {
        echo "<div class='qrrs-toast error'>Only the WordPress administrator can change a restaurant admin account.</div>"; return;
    }
}

// 4. Save / Update
if ( isset( $_POST['save_staff'] ) ) {
    check_admin_referer( 'qrrs_save_staff' );
    $is_project_admin = qrrs_is_project_admin();
    $sid           = $edit_mode ? intval( $_GET['id'] ) : 0;
    $restaurant_id = absint( $_POST['restaurant_id'] );
    if ( function_exists( 'qrrs_user_can_use_restaurant' ) && ! qrrs_user_can_use_restaurant( $restaurant_id ) ) {
        wp_die( 'You cannot manage staff for this restaurant.' );
    }
    if ( ! $is_project_admin && ( ! qrrs_user_can_menu_at_restaurant( 'settings.staff', $restaurant_id ) || ! qrrs_user_can_action_at_restaurant( 'hr.staff', $restaurant_id ) ) ) {
        wp_die( 'Your role cannot manage staff.' );
    }
    $role_key      = sanitize_key( wp_unslash( $_POST['staff_role'] ?? '' ) );
    $staff_role    = function_exists( 'qrrs_role_base' ) ? qrrs_role_base( $restaurant_id, $role_key ) : $role_key;
    $is_admin_login = in_array( $staff_role, [ 'qr_restaurant_admin', 'qr_outlet_admin' ], true );
    if ( $is_admin_login && $role_key !== $staff_role ) {
        wp_die( 'Use the built-in Restaurant Admin or Outlet Admin role for administrator accounts.' );
    }
    $selected_role = function_exists( 'qrrs_role_find' ) ? qrrs_role_find( $restaurant_id, $role_key ) : null;
    if ( ! $selected_role || ( empty( $selected_role['active'] ) && ( ! $edit_mode || $role_key !== (string) get_user_meta( $sid, 'qrrs_role_key', true ) ) ) ) {
        wp_die( 'Select an active role for this outlet.' );
    }
    // A restaurant admin login is created by the WordPress administrator only.
    // An outlet admin login needs the "Create or reassign admin accounts" tick (or a restaurant admin / WordPress administrator).
    if ( 'qr_restaurant_admin' === $staff_role && ! qrrs_user_is_wp_admin() ) {
        echo "<div class='qrrs-toast error'>Only the WordPress administrator can create a restaurant admin account.</div>"; return;
    }
    if ( 'qr_outlet_admin' === $staff_role && ! ( qrrs_user_is_wp_admin() || qrrs_user_is_restaurant_admin() || qrrs_user_can_action_at_restaurant( 'staff.admin_accounts', $restaurant_id ) ) ) {
        echo "<div class='qrrs-toast error'>You are not allowed to assign outlet admin accounts.</div>"; return;
    }
    $admin_restaurant_ids = [];
    if ( $is_admin_login ) {
        if ( ! $edit_mode && empty( $_POST['has_login'] ) ) wp_die( 'An administrator must have a login account.' );
    }
    if ( 'qr_outlet_admin' === $staff_role ) {
        $admin_restaurant_id = absint( $_POST['admin_restaurant_id'] ?? 0 );
        if ( ! $admin_restaurant_id && ! $edit_mode ) $admin_restaurant_id = $restaurant_id;
        if ( ! $admin_restaurant_id ) wp_die( 'Select one outlet for this administrator.' );
        $valid_admin_restaurants = $wpdb->get_col( $wpdb->prepare(
            "SELECT id FROM $res_table WHERE id = %d",
            $admin_restaurant_id
        ) );
        $admin_restaurant_ids = array_map( 'intval', (array) $valid_admin_restaurants );
        if ( 1 !== count( $admin_restaurant_ids ) ) wp_die( 'Select one existing outlet for this administrator.' );
    } elseif ( 'qr_restaurant_admin' === $staff_role ) {
        $admin_restaurant_ids = [ $restaurant_id ]; // qrrs_set_admin_restaurants stores the account as global.
    }
    $status        = in_array( $_POST['staff_status'] ?? '', [ 'active', 'inactive' ], true ) ? sanitize_key( $_POST['staff_status'] ) : 'active';
    $staff_name    = sanitize_text_field( wp_unslash( $_POST['staff_name'] ?? '' ) );
    $staff_restaurant_id = 'qr_outlet_admin' === $staff_role ? (int) $admin_restaurant_ids[0] : $restaurant_id;
    $staff_redirect_url = add_query_arg( 'set_res', $staff_restaurant_id, $staff_list_url );

    if ( $edit_mode && $staff_data ) {
        wp_update_user( [
            'ID'           => $sid,
            'display_name' => $staff_name,
        ] );

        if ( ! empty( $_POST['staff_pass'] ) ) {
            wp_set_password( $_POST['staff_pass'], $sid );
        }

        update_user_meta( $sid, 'staff_photo', esc_url_raw( $_POST['staff_photo'] ?? '' ) );
        update_user_meta( $sid, 'staff_nid_front', esc_url_raw( $_POST['nid_front'] ?? '' ) );
        update_user_meta( $sid, 'staff_nid_back', esc_url_raw( $_POST['nid_back'] ?? '' ) );
        if ( $is_admin_login ) {
            $primary_admin_restaurant = $staff_restaurant_id;
            if ( ! function_exists( 'qrrs_set_admin_restaurants' ) || ! qrrs_set_admin_restaurants( $sid, $admin_restaurant_ids, $primary_admin_restaurant, $staff_role ) ) {
                wp_die( 'Could not save the administrator restaurant assignments.' );
            }
        } else {
            delete_user_meta( $sid, 'qrrs_admin_restaurants' );
            update_user_meta( $sid, 'assigned_restaurant', $restaurant_id );
        }
        update_user_meta( $sid, 'staff_status', $status );
        update_user_meta( $sid, 'qrrs_role_key', $role_key );

        $wpdb->update(
            $staff_table,
            [
                'full_name' => $staff_name,
                'phone'     => sanitize_text_field( $_POST['phone'] ?? '' ),
                'address'   => sanitize_textarea_field( wp_unslash( $_POST['address'] ?? '' ) ),
            ],
            [ 'user_id' => $sid ],
            [ '%s', '%s', '%s' ],
            [ '%d' ]
        );

        $user = new WP_User( $sid );
        $user->set_role( $staff_role );

        $staff_fields = [
            'restaurant_id' => $restaurant_id,
            'staff_role'    => $staff_role,
            'status'        => $status,
        ];
        if ( $is_admin_login ) $staff_fields['restaurant_id'] = $primary_admin_restaurant;
        $staff_rows = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM $staff_table WHERE user_id = %d ORDER BY id DESC", $sid ) );
        if ( ! empty( $staff_rows ) ) {
            $wpdb->update( $staff_table, $staff_fields, [ 'id' => intval( $staff_rows[0] ) ], [ '%d', '%s', '%s' ], [ '%d' ] );
            if ( function_exists( 'qrrs_audit' ) ) {
                qrrs_audit( 'staff_updated', 'user', (int) $sid, [ 'role' => $staff_role, 'status' => $status ], $staff_restaurant_id );
            }
            if ( count( $staff_rows ) > 1 ) {
                $wpdb->query( $wpdb->prepare( "DELETE FROM $staff_table WHERE user_id = %d AND id <> %d", $sid, intval( $staff_rows[0] ) ) );
            }
        } else {
            $wpdb->insert(
                $staff_table,
                array_merge( [ 'user_id' => $sid, 'assigned_by' => get_current_user_id() ], $staff_fields ),
                [ '%d', '%d', '%d', '%s', '%s' ]
            );
        }

        echo "<div class='qrrs-toast success'>Staff updated successfully!</div>";
        echo '<script>setTimeout(function(){ window.location.href=' . wp_json_encode( $staff_redirect_url ) . '; }, 1500);</script>';
    } else {
        $has_login = ! empty( $_POST['has_login'] );
        $sal_type  = in_array( $_POST['salary_type'] ?? '', [ 'daily', 'weekly', 'half_month', 'monthly' ], true ) ? $_POST['salary_type'] : 'monthly';
        $sal_amt   = max( 0, (float) ( $_POST['salary_amount'] ?? 0 ) );
        $phone     = sanitize_text_field( $_POST['phone'] ?? '' );
        $address   = sanitize_textarea_field( wp_unslash( $_POST['address'] ?? '' ) );

        if ( ! $has_login ) {
            if ( function_exists( 'qrrs_free_limit_reached' ) && qrrs_free_limit_reached( $staff_role, $staff_restaurant_id ) ) {
                echo "<div class='qrrs-toast error'>Free version allows only 1 " . esc_html( str_replace( 'qr_', '', $staff_role ) ) . " user per restaurant.</div>";
            } else {
                $wpdb->insert(
                    $staff_table,
                    [
                        'user_id'       => 0,
                        'restaurant_id' => $staff_restaurant_id,
                        'staff_role'    => $role_key,
                        'assigned_by'   => get_current_user_id(),
                        'status'        => $status,
                        'full_name'     => $staff_name,
                        'phone'         => $phone,
                        'salary_type'   => $sal_type,
                        'salary_amount' => $sal_amt,
                        'address'       => $address,
                    ],
                    [ '%d', '%d', '%s', '%d', '%s', '%s', '%s', '%s', '%f', '%s' ]
                );
                if ( function_exists( 'qrrs_audit' ) ) {
                    qrrs_audit( 'staff_added', 'staff', (int) $wpdb->insert_id, [ 'role' => $staff_role, 'login' => 0 ], $restaurant_id );
                }
                echo "<div class='qrrs-toast success'>Staff added (no login).</div>";
                echo '<script>setTimeout(function(){ window.location.href=' . wp_json_encode( $staff_redirect_url ) . '; }, 1500);</script>';
            }
        } else {
            $username = sanitize_user( $_POST['staff_user'] ?? '' );
            $password = $_POST['staff_pass'] ?? '';

            if ( function_exists( 'qrrs_free_limit_reached' ) && qrrs_free_limit_reached( $staff_role, $staff_restaurant_id ) ) {
                echo "<div class='qrrs-toast error'>Free version allows only 1 " . esc_html( str_replace( 'qr_', '', $staff_role ) ) . " user per restaurant. Upgrade to Pro to add more staff.</div>";
            } elseif ( username_exists( $username ) ) {
                echo "<div class='qrrs-toast error'>Error: Username already exists!</div>";
            } else {
                $new_user_id = wp_create_user( $username, $password, $username . '@restaurant.com' );

                if ( ! is_wp_error( $new_user_id ) ) {
                    wp_update_user( [ 'ID' => $new_user_id, 'display_name' => $staff_name ] );
                    update_user_meta( $new_user_id, 'qrrs_role_key', $role_key );
                    update_user_meta( $new_user_id, 'staff_photo', esc_url_raw( $_POST['staff_photo'] ?? '' ) );
                    update_user_meta( $new_user_id, 'staff_nid_front', esc_url_raw( $_POST['nid_front'] ?? '' ) );
                    update_user_meta( $new_user_id, 'staff_nid_back', esc_url_raw( $_POST['nid_back'] ?? '' ) );
                    if ( $is_admin_login ) {
                        if ( ! function_exists( 'qrrs_set_admin_restaurants' ) || ! qrrs_set_admin_restaurants( $new_user_id, $admin_restaurant_ids, $staff_restaurant_id, $staff_role ) ) {
                            require_once ABSPATH . 'wp-admin/includes/user.php';
                            wp_delete_user( $new_user_id );
                            wp_die( 'Could not save the administrator restaurant assignments.' );
                        }
                    } else {
                        update_user_meta( $new_user_id, 'assigned_restaurant', $restaurant_id );
                    }
                    update_user_meta( $new_user_id, 'staff_status', $status );

                    $user = new WP_User( $new_user_id );
                    $user->set_role( $staff_role );

                    $db_inserted = $wpdb->insert(
                        $staff_table,
                        [
                            'user_id'       => $new_user_id,
                            'restaurant_id' => $staff_restaurant_id,
                            'staff_role'    => $staff_role,
                            'assigned_by'   => get_current_user_id(),
                            'status'        => $status,
                        ],
                        [ '%d', '%d', '%s', '%d', '%s' ]
                    );

                    if ( false !== $db_inserted ) {
                        $wpdb->update(
                            $staff_table,
                            [
                                'full_name'     => $staff_name,
                                'phone'         => $phone,
                                'salary_type'   => $sal_type,
                                'salary_amount' => $sal_amt,
                                'address'       => $address,
                            ],
                            [ 'user_id' => $new_user_id ],
                            [ '%s', '%s', '%s', '%f', '%s' ],
                            [ '%d' ]
                        );
                        echo "<div class='qrrs-toast success'>Staff created successfully!</div>";
                        echo '<script>setTimeout(function(){ window.location.href=' . wp_json_encode( $staff_redirect_url ) . '; }, 1500);</script>';
                    } else {
                        require_once ABSPATH . 'wp-admin/includes/user.php';
                        wp_delete_user( $new_user_id );
                        echo "<div class='qrrs-toast error'>Could not create the staff record. The login account was removed.</div>";
                    }
                } else {
                    echo "<div class='qrrs-toast error'>Error: " . esc_html( $new_user_id->get_error_message() ) . "</div>";
                }
            }
        }
    }
}

$active_res_name = $wpdb->get_var( $wpdb->prepare( "SELECT restaurant_name FROM $res_table WHERE id = %d", $active_res_id ) );
$active_res_name = $active_res_name ? wp_unslash( $active_res_name ) : 'Outlet';
$__srow          = ( $edit_mode && ! empty( $staff_data->ID ) ) ? $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $staff_table WHERE user_id = %d", $staff_data->ID ) ) : null;
$current_role    = $edit_mode && $staff_data ? ( get_user_meta( $staff_data->ID, 'qrrs_role_key', true ) ?: ( $staff_data->roles[0] ?? '' ) ) : '';
$is_developer_admin = qrrs_is_project_admin();
$available_admin_restaurants = $is_developer_admin && function_exists( 'qrrs_get_all_restaurants' ) ? (array) qrrs_get_all_restaurants() : [];
$selected_admin_restaurant = $active_res_id;
if ( $edit_mode && ! empty( $staff_data->ID ) && in_array( 'qr_outlet_admin', (array) $staff_data->roles, true ) ) {
    $selected_admin_restaurant = absint( get_user_meta( $staff_data->ID, 'assigned_restaurant', true ) );
    if ( ! $selected_admin_restaurant ) {
        $legacy_admin_restaurants = array_map( 'absint', (array) get_user_meta( $staff_data->ID, 'qrrs_admin_restaurants', true ) );
        $selected_admin_restaurant = absint( $legacy_admin_restaurants[0] ?? $active_res_id );
    }
}
$status          = $edit_mode && $staff_data ? ( get_user_meta( $staff_data->ID, 'staff_status', true ) ?: 'active' ) : 'active';
$photo           = $edit_mode && $staff_data ? get_user_meta( $staff_data->ID, 'staff_photo', true ) : '';
$nid_f           = $edit_mode && $staff_data ? get_user_meta( $staff_data->ID, 'staff_nid_front', true ) : '';
$nid_b           = $edit_mode && $staff_data ? get_user_meta( $staff_data->ID, 'staff_nid_back', true ) : '';

$role_descriptions = [
    'qr_restaurant_admin' => 'Manage operations across all outlets. Cannot create or edit outlets.',
    'qr_outlet_admin'     => 'Manage the single assigned outlet only.',
    'qr_manager'          => 'Full access to orders, billing, reports and staff',
    'qr_cashier'          => 'Billing and POS operations',
    'qr_waiter'           => 'Take orders and manage tables',
    'qr_kitchen'          => 'Kitchen display and order preparation',
];
?>

<div class="qrrs-sm-wrap is-light-theme" id="qrrs-add-staff-app">
    <?php if ( function_exists( 'qrrs_staff_list_html' ) ) { qrrs_staff_list_html( $active_res_id, 'page' ); } ?>
</div>

<!-- Right Slide-Over Drawer (Only the Add/Edit Staff Form lives here) -->
<div class="qrrs-sm-drawer-backdrop <?php echo $edit_mode ? 'is-open' : ''; ?>" id="qrrs-staff-drawer" aria-hidden="<?php echo $edit_mode ? 'false' : 'true'; ?>">
    <div class="qrrs-sm-drawer is-light-theme" role="dialog" aria-modal="true" aria-labelledby="qrrs-drawer-title">
        <form method="POST" id="sf-form" class="qrrs-sm-drawer-form">
            <?php wp_nonce_field( 'qrrs_save_staff' ); ?>
            <input type="hidden" name="restaurant_id" value="<?php echo intval( $active_res_id ); ?>">

            <div class="qrrs-sm-drawer-head">
                <h3 class="qrrs-sm-drawer-title" id="qrrs-drawer-title">
                    <?php echo $edit_mode ? 'Edit staff' : 'Add staff'; ?>
                </h3>
                <button type="button" class="qrrs-sm-close-btn" id="qrrs-close-staff-drawer" aria-label="Close drawer">
                    <span class="material-icons-outlined">close</span>
                </button>
            </div>

            <div class="qrrs-sm-drawer-body">
                <!-- 1. Personal -->
                <div>
                    <div class="qrrs-sm-sec-label">Personal</div>

                    <div class="qrrs-sm-photo-center">
                        <div class="qrrs-sm-photo-circle" id="qrrs-sm-avatar-preview">
                            <?php if ( ! empty( $photo ) ) : ?>
                                <img src="<?php echo esc_url( $photo ); ?>" alt="Staff photo">
                            <?php else : ?>
                                <span>?</span>
                            <?php endif; ?>
                        </div>
                        <div class="qrrs-sm-hint">Photo for the staff card</div>
                        <button type="button" class="qrrs-sm-btn upload-media-btn" data-preview="#staff_photo_preview" data-input="#staff_photo_url" data-circle="#qrrs-sm-avatar-preview">
                            Choose photo
                        </button>
                        <input type="hidden" name="staff_photo" id="staff_photo_url" value="<?php echo esc_attr( $photo ); ?>">
                    </div>

                    <div class="qrrs-sm-field-grid">
                        <div class="qrrs-sm-field qrrs-sm-field-span-2">
                            <label class="qrrs-sm-label" for="sf_staff_name">Full name *</label>
                            <input id="sf_staff_name" type="text" name="staff_name" required value="<?php echo $edit_mode && $staff_data ? esc_attr( wp_unslash( $staff_data->display_name ) ) : ''; ?>" placeholder="e.g. Iqbal Mahmud">
                        </div>

                        <div class="qrrs-sm-field">
                            <label class="qrrs-sm-label" for="sf_phone">Phone</label>
                            <input id="sf_phone" type="text" name="phone" maxlength="30" placeholder="01XXXXXXXXX" value="<?php echo $__srow ? esc_attr( wp_unslash( $__srow->phone ) ) : ''; ?>">
                        </div>

                        <div class="qrrs-sm-field">
                            <label class="qrrs-sm-label" for="sf_status">Status *</label>
                            <select id="sf_status" name="staff_status">
                                <option value="active" <?php selected( $status, 'active' ); ?>>Active</option>
                                <option value="inactive" <?php selected( $status, 'inactive' ); ?>>Inactive</option>
                            </select>
                        </div>

                        <div class="qrrs-sm-field qrrs-sm-field-span-2">
                            <label class="qrrs-sm-label" for="sf_address">Address</label>
                            <textarea id="sf_address" name="address" rows="2" maxlength="500" placeholder="Village / road, area, district"><?php echo $__srow ? esc_textarea( wp_unslash( $__srow->address ) ) : ''; ?></textarea>
                        </div>
                    </div>
                </div>

                <!-- 2. Role -->
                <div>
                    <div class="qrrs-sm-sec-label">Role</div>
                    <div class="qrrs-sm-role-list" id="qrrs-sm-role-list">
                        <?php
                        $roles = function_exists( 'qrrs_roles_get' ) ? qrrs_roles_get( $active_res_id ) : [];
                        $default_role_key = '';
                        foreach ( $roles as $__default_role ) {
                            if ( ! empty( $__default_role['active'] ) && ! in_array( ( $__default_role['base'] ?? '' ), [ 'qr_restaurant_admin', 'qr_outlet_admin' ], true ) ) {
                                $default_role_key = $__default_role['key'] ?? '';
                                break;
                            }
                        }
                        $first_done = false;
                        foreach ( $roles as $__r ) :
                            if ( in_array( ( $__r['base'] ?? '' ), [ 'qr_restaurant_admin', 'qr_outlet_admin' ], true ) && function_exists( 'qrrs_user_can_add_admin' ) && ! qrrs_user_can_add_admin( $active_res_id ) ) {
                                continue;
                            }
                            if ( empty( $__r['active'] ) && $__r['key'] !== $current_role ) {
                                continue;
                            }
                            $checked = ( '' !== $current_role ) ? ( $current_role === $__r['key'] ) : ( $default_role_key === $__r['key'] );
                            if ( $checked ) $first_done = true;
                            $desc = $role_descriptions[ $__r['key'] ] ?? 'Restaurant staff access';
                            ?>
                            <label class="qrrs-sm-role-option <?php echo $checked ? 'is-selected' : ''; ?>">
                                <input type="radio" name="staff_role" value="<?php echo esc_attr( $__r['key'] ); ?>" data-role-base="<?php echo esc_attr( $__r['base'] ?? '' ); ?>" <?php checked( $checked ); ?>>
                                <div>
                                    <div class="qrrs-sm-role-name"><?php echo esc_html( $__r['name'] ); ?><?php echo empty( $__r['active'] ) ? ' (inactive)' : ''; ?></div>
                                    <div class="qrrs-sm-role-desc"><?php echo esc_html( $desc ); ?></div>
                                </div>
                            </label>
                        <?php endforeach; ?>

                    </div>
                    <?php if ( $is_developer_admin ) : ?>
                    <div id="qrrs-admin-restaurant-assignments" style="display:none; margin-top:14px; padding:14px; border:1px solid #d7deea; border-radius:12px;">
                        <div id="qrrs-global-restaurant-admin-note" style="display:none;">
                            <div class="qrrs-sm-sec-label" style="margin:0 0 6px;">All outlets</div>
                            <p class="qrrs-sm-hint" style="margin:0;">Restaurant Admin can manage operations across all current and future outlets. Outlet records and admin accounts remain Project Super Admin only.</p>
                        </div>
                        <div id="qrrs-outlet-admin-assignment" style="display:none;">
                            <div class="qrrs-sm-sec-label" style="margin:0 0 6px;">Assign one outlet</div>
                            <p class="qrrs-sm-hint" style="margin:0 0 10px;">Outlet Admin can access only the selected outlet.</p>
                            <div style="display:grid; grid-template-columns:repeat(auto-fit,minmax(210px,1fr)); gap:8px;">
                            <?php foreach ( $available_admin_restaurants as $admin_restaurant ) : ?>
                                <label style="display:flex; align-items:center; gap:8px; padding:8px 10px; border:1px solid #d7deea; border-radius:8px;">
                                    <input type="radio" name="admin_restaurant_id" value="<?php echo intval( $admin_restaurant->id ); ?>" <?php checked( intval( $admin_restaurant->id ), $selected_admin_restaurant ); ?>>
                                    <span><?php echo esc_html( $admin_restaurant->restaurant_name ); ?></span>
                                </label>
                            <?php endforeach; ?>
                            </div>
                        </div>
                    </div>
                    <?php endif; ?>
                </div>

                <?php if ( ! $edit_mode ) : ?>
                <!-- 3. Pay -->
                <div>
                    <div class="qrrs-sm-sec-label">Pay</div>
                    <div class="qrrs-sm-chips" id="sf-pay">
                        <label class="qrrs-sm-chip"><input type="radio" name="salary_type_pick" value="daily"> Daily</label>
                        <label class="qrrs-sm-chip"><input type="radio" name="salary_type_pick" value="weekly"> Weekly</label>
                        <label class="qrrs-sm-chip"><input type="radio" name="salary_type_pick" value="half_month"> Half month</label>
                        <label class="qrrs-sm-chip is-active"><input type="radio" name="salary_type_pick" value="monthly" checked> Monthly</label>
                    </div>
                    <input type="hidden" name="salary_type" id="sf-pay-value" value="monthly">

                    <div class="qrrs-sm-field-grid qrrs-sm-field-grid--1">
                        <div class="qrrs-sm-field">
                            <label class="qrrs-sm-label" for="sf-amt">Amount (৳) for this pay type</label>
                            <input type="number" name="salary_amount" id="sf-amt" step="0.01" min="0" value="0">
                        </div>
                    </div>
                    <div class="qrrs-sm-hint qrrs-sm-mt6" id="sf-preview">Enter the amount to see the per-day value.</div>
                </div>
                <?php endif; ?>

                <!-- 4. Login Access -->
                <div>
                    <div class="qrrs-sm-sec-label">Login access</div>

                    <?php if ( ! $edit_mode ) : ?>
                    <label class="qrrs-sm-toggle">
                        <input type="checkbox" name="has_login" id="sf-has-login" value="1" checked>
                        <span>Give this person a login (username &amp; password)</span>
                    </label>
                    <?php endif; ?>

                    <div class="qrrs-sm-login-box is-show" id="sf-login">
                        <div class="qrrs-sm-field-grid">
                            <div class="qrrs-sm-field">
                                <label class="qrrs-sm-label" for="sf-user">Username *</label>
                                <input type="text" name="staff_user" id="sf-user" autocomplete="off" <?php echo $edit_mode ? 'readonly' : ''; ?> value="<?php echo $edit_mode && $staff_data ? esc_attr( $staff_data->user_login ) : ''; ?>">
                            </div>
                            <div class="qrrs-sm-field">
                                <label class="qrrs-sm-label" for="sf-pass">Password <?php echo $edit_mode ? '(leave blank to keep)' : '*'; ?></label>
                                <input type="password" name="staff_pass" id="sf-pass" autocomplete="new-password">
                            </div>
                            <div class="qrrs-sm-field qrrs-sm-field-span-2">
                                <label class="qrrs-sm-label" for="sf-pass2">Confirm password *</label>
                                <input type="password" id="sf-pass2" autocomplete="new-password">
                            </div>
                        </div>
                        <div class="qrrs-sm-err" id="sf-err"></div>
                    </div>
                </div>

                <!-- 5. Photo & NID -->
                <div>
                    <div class="qrrs-sm-sec-label">Photo &amp; NID</div>
                    <div class="qrrs-sm-doc-grid">
                        <div class="qrrs-sm-doc-col">
                            <span class="qrrs-sm-label">NID Front</span>
                            <div class="qrrs-sm-doc-box upload-media-btn" data-preview="#nid_front_preview" data-input="#nid_front_url">
                                <img id="nid_front_preview" src="<?php echo esc_url( $nid_f ); ?>" alt="NID Front" style="<?php echo $nid_f ? '' : 'display:none;'; ?>">
                                <span class="material-icons-outlined" style="<?php echo $nid_f ? 'display:none;' : ''; ?>">badge</span>
                                <span style="<?php echo $nid_f ? 'display:none;' : ''; ?>">Upload Front</span>
                            </div>
                            <input type="hidden" name="nid_front" id="nid_front_url" value="<?php echo esc_attr( $nid_f ); ?>">
                        </div>

                        <div class="qrrs-sm-doc-col">
                            <span class="qrrs-sm-label">NID Back</span>
                            <div class="qrrs-sm-doc-box upload-media-btn" data-preview="#nid_back_preview" data-input="#nid_back_url">
                                <img id="nid_back_preview" src="<?php echo esc_url( $nid_b ); ?>" alt="NID Back" style="<?php echo $nid_b ? '' : 'display:none;'; ?>">
                                <span class="material-icons-outlined" style="<?php echo $nid_b ? 'display:none;' : ''; ?>">badge</span>
                                <span style="<?php echo $nid_b ? 'display:none;' : ''; ?>">Upload Back</span>
                            </div>
                            <input type="hidden" name="nid_back" id="nid_back_url" value="<?php echo esc_attr( $nid_b ); ?>">
                        </div>
                    </div>
                </div>

                <?php if ( ! $edit_mode && function_exists( 'qrrs_is_pro' ) && ! qrrs_is_pro() ) : ?>
                    <div class="qrrs-sm-hint">Free version allows 1 manager, 1 waiter and 1 kitchen user per restaurant.</div>
                <?php endif; ?>
            </div>

            <div class="qrrs-sm-drawer-foot">
                <button type="button" class="qrrs-sm-btn" id="qrrs-cancel-staff-drawer">Cancel</button>
                <button type="submit" name="save_staff" class="qrrs-sm-btn qrrs-sm-btn--primary" id="sf-submit">
                    <?php echo $edit_mode ? 'Update staff' : 'Save staff'; ?>
                </button>
            </div>
        </form>
    </div>
</div>

<?php
// Show the staff list behind the drawer, so Edit opens the form over the list
// (instead of leaving an empty page).
if ( defined( 'QRRS_PLUGIN_DIR' ) && file_exists( QRRS_PLUGIN_DIR . 'includes/hr/staff-list.php' ) ) {
    require_once QRRS_PLUGIN_DIR . 'includes/hr/staff-list.php';
    if ( function_exists( 'qrrs_staff_list_html' ) && $active_res_id ) {
        qrrs_staff_list_html( $active_res_id );
    }
}
?>
<script>
jQuery(function($){
    var $drawer = $('#qrrs-staff-drawer');
    var editMode = <?php echo $edit_mode ? 'true' : 'false'; ?>;

    function parseRgbBrightness(colorStr) {
        if (!colorStr || colorStr === 'transparent' || colorStr === 'rgba(0, 0, 0, 0)') return null;
        var m = colorStr.match(/rgba?\((\d+),\s*(\d+),\s*(\d+)(?:,\s*([0-9.]+))?\)/i);
        if (!m) return null;
        if (m[4] !== undefined && parseFloat(m[4]) === 0) return null;
        return (parseInt(m[1], 10) * 299 + parseInt(m[2], 10) * 587 + parseInt(m[3], 10) * 114) / 1000;
    }

    function detectDarkTheme() {
        var nodes = document.querySelectorAll('.qrrs-sm-wrap');
        var cur = nodes.length ? nodes[0].parentElement : document.body;
        while (cur) {
            var cls = (cur.className && typeof cur.className === 'string') ? cur.className.toLowerCase() : '';
            var dTheme = (cur.getAttribute && (cur.getAttribute('data-theme') || cur.getAttribute('data-mode') || '')).toLowerCase();
            if (dTheme === 'dark' || /\b(dark-mode|qrrs-dark|qrrs-theme-dark|theme-dark|dark)\b/.test(cls)) return true;
            if (dTheme === 'light' || /\b(light-mode|qrrs-light|qrrs-theme-light|theme-light)\b/.test(cls)) return false;
            var b = parseRgbBrightness(window.getComputedStyle(cur).backgroundColor);
            if (b !== null) return b < 120;
            cur = cur.parentElement;
        }
        return false;
    }

    function syncSmTheme() {
        var dark = detectDarkTheme();
        $('.qrrs-sm-wrap')
            .toggleClass('is-dark-theme', dark)
            .toggleClass('is-light-theme', !dark);
        $('#qrrs-staff-drawer .qrrs-sm-drawer')
            .toggleClass('is-dark-theme', dark)
            .toggleClass('is-light-theme', !dark);
    }

    syncSmTheme();
    $(window).on('load', syncSmTheme);
    $(document).on('click', function(){ setTimeout(syncSmTheme, 60); });

    function openDrawer() {
        syncSmTheme();
        $drawer.addClass('is-open').attr('aria-hidden', 'false');
        setTimeout(function(){ $('#sf_staff_name').trigger('focus'); }, 40);
    }

    function closeDrawer() {
        $drawer.removeClass('is-open').attr('aria-hidden', 'true');
        if (editMode) {
            // wait for the slide-out to finish, then return to the staff list
            setTimeout(function(){ window.location.href = '?tab=settings&set=staff'; }, 520);
        }
    }

    $(document).on('click', '#qrrs-open-staff-drawer', function(e){
        e.preventDefault();
        openDrawer();
    });

    $(document).on('click', '#qrrs-close-staff-drawer, #qrrs-cancel-staff-drawer', function(e){
        e.preventDefault();
        closeDrawer();
    });

    $drawer.on('click', function(e){
        if (e.target === this) closeDrawer();
    });

    $(document).on('keydown', function(e){
        if (e.key === 'Escape' && $drawer.hasClass('is-open')) closeDrawer();
    });

    // Role card highlight
    $(document).on('change', '#qrrs-sm-role-list input[type="radio"]', function(){
        $('#qrrs-sm-role-list .qrrs-sm-role-option').removeClass('is-selected');
        $(this).closest('.qrrs-sm-role-option').addClass('is-selected');
        syncRestaurantAdminAssignments();
    });

    function syncRestaurantAdminAssignments() {
        var $selectedRole = $('#qrrs-sm-role-list input[name="staff_role"]:checked');
        var roleBase = $selectedRole.attr('data-role-base');
        var isRestaurantAdmin = roleBase === 'qr_restaurant_admin';
        var isOutletAdmin = roleBase === 'qr_outlet_admin';
        var isAdminLogin = isRestaurantAdmin || isOutletAdmin;
        $('#qrrs-admin-restaurant-assignments').toggle(isAdminLogin);
        $('#qrrs-global-restaurant-admin-note').toggle(isRestaurantAdmin);
        $('#qrrs-outlet-admin-assignment').toggle(isOutletAdmin);
        $('#qrrs-admin-restaurant-assignments input[name="admin_restaurant_id"]').prop('required', isOutletAdmin);

        var loginToggle = document.getElementById('sf-has-login');
        if (isAdminLogin && loginToggle && !loginToggle.checked) {
            loginToggle.checked = true;
            $(loginToggle).trigger('change');
        }
    }
    syncRestaurantAdminAssignments();

    // Pay & login logic
    var form = document.getElementById('sf-form');
    if (form) {
        var cb = document.getElementById('sf-has-login');
        var loginBox = document.getElementById('sf-login');
        var user = document.getElementById('sf-user');
        var pass = document.getElementById('sf-pass');
        var pass2 = document.getElementById('sf-pass2');
        var err = document.getElementById('sf-err');
        var amt = document.getElementById('sf-amt');
        var pv = document.getElementById('sf-preview');
        var val = document.getElementById('sf-pay-value');

        function toggleLoginBox() {
            var on = editMode || (cb && cb.checked);
            if (loginBox) loginBox.classList.toggle('is-show', on);
            if (user && !editMode) user.required = on;
            if (pass && !editMode) pass.required = on;
            if (pass2 && !editMode) pass2.required = on;
            if (!on && err) err.textContent = '';
        }

        if (cb) {
            $(cb).on('change', function(){
                var selectedRole = $('#qrrs-sm-role-list input[name="staff_role"]:checked');
                if (['qr_restaurant_admin', 'qr_outlet_admin'].indexOf(selectedRole.attr('data-role-base')) !== -1 && !cb.checked) {
                    cb.checked = true;
                }
                toggleLoginBox();
            });
        }

        function calcPay() {
            var pick = document.querySelector('input[name="salary_type_pick"]:checked');
            if (!pick) return;
            var t = pick.value;
            var a = parseFloat(amt ? amt.value : 0) || 0;
            if (val) val.value = t;
            $('#sf-pay .qrrs-sm-chip').each(function(){
                $(this).toggleClass('is-active', $(this).find('input').is(':checked'));
            });
            var per = t === 'daily' ? a : (t === 'weekly' ? a / 7 : (t === 'half_month' ? a / 15 : a / 30));
            if (pv) {
                pv.textContent = a > 0
                    ? ('About ৳' + per.toFixed(2) + ' per day (used for leave deduction).')
                    : 'Enter the amount to see the per-day value.';
            }
        }

        $(document).on('change', '#sf-has-login', toggleLoginBox);
        $(document).on('input', '#sf-amt', calcPay);
        $(document).on('change', 'input[name="salary_type_pick"]', calcPay);

        $(form).on('submit', function(e){
            if (err) err.textContent = '';
            var on = editMode || (cb && cb.checked);
            if (!on) return true;
            if (!editMode && user && user.value.trim().length < 3) {
                err.textContent = 'Username must be at least 3 characters.';
                user.focus();
                e.preventDefault();
                return false;
            }
            if (pass && pass.value.length > 0 && pass.value.length < 6) {
                err.textContent = 'Password must be at least 6 characters.';
                pass.focus();
                e.preventDefault();
                return false;
            }
            if (!editMode && pass && pass.value.length < 6) {
                err.textContent = 'Password must be at least 6 characters.';
                pass.focus();
                e.preventDefault();
                return false;
            }
            if (pass && pass2 && pass.value !== pass2.value) {
                err.textContent = 'The two passwords do not match.';
                pass2.focus();
                e.preventDefault();
                return false;
            }
            return true;
        });

        toggleLoginBox();
        calcPay();
    }

    // WP Media uploader
    $(document).on('click', '.upload-media-btn', function(e){
        e.preventDefault();
        if (typeof wp === 'undefined' || !wp.media) return;
        var $btn = $(this);
        var targetInput = $btn.attr('data-input');
        var targetPreview = $btn.attr('data-preview');
        var targetCircle = $btn.attr('data-circle');

        var uploader = wp.media({
            title: 'Select Media',
            multiple: false
        }).open();

        uploader.on('select', function(){
            var att = uploader.state().get('selection').first().toJSON();
            if (!att || !att.url) return;
            if (targetInput) $(targetInput).val(att.url);
            if (targetPreview) {
                $(targetPreview).attr('src', att.url).show();
                $(targetPreview).siblings('span').hide();
            }
            if (targetCircle) {
                $(targetCircle).html('<img src="' + att.url.replace(/"/g, '&quot;') + '" alt="">');
            }
        });
    });

    if ($('.qrrs-toast').length > 0) {
        setTimeout(function() {
            $('.qrrs-toast').addClass('toast-fade-out');
            setTimeout(function() {
                $('.qrrs-toast').remove();
            }, 500);
        }, 3000);
    }
});
</script>