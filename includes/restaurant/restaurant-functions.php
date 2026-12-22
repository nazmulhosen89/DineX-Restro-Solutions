<?php
if ( ! defined( 'ABSPATH' ) ) exit;



/** Outlet type and costing method (the choices made when an outlet is set up). */
function qrrs_outlet_type_clean( $v ) {
    $v = sanitize_key( (string) $v );
    return in_array( $v, [ 'restaurant', 'cloud_kitchen', 'bar', 'mixed' ], true ) ? $v : 'restaurant';
}
function qrrs_costing_mode_clean( $v ) {
    return sanitize_key( (string) $v ) === 'fixed' ? 'fixed' : 'recipe';
}
/** Adds the two outlet columns to an existing database the first time they are needed. */
function qrrs_ensure_outlet_columns() {
    static $done = false;
    if ( $done ) return;
    $done = true;
    global $wpdb;
    $t    = $wpdb->prefix . 'qrrs_restaurants';
    $cols = (array) $wpdb->get_col( "SHOW COLUMNS FROM {$t}", 0 );
    if ( ! in_array( 'outlet_type', $cols, true ) ) {
        $wpdb->query( "ALTER TABLE {$t} ADD COLUMN outlet_type varchar(20) NOT NULL DEFAULT 'restaurant'" );
    }
    if ( ! in_array( 'costing_mode', $cols, true ) ) {
        $wpdb->query( "ALTER TABLE {$t} ADD COLUMN costing_mode varchar(20) NOT NULL DEFAULT 'recipe'" );
    }
}
function qrrs_create_restaurant( $data ) {
    if ( ! function_exists( 'qrrs_can' ) || ! qrrs_can( 'restaurant.manage' ) ) return false;
    qrrs_ensure_outlet_columns();
    global $wpdb;
    $table_name = $wpdb->prefix . 'qrrs_restaurants';

    $kitchen_mode = isset( $data['kitchen_mode'] ) && $data['kitchen_mode'] === 'ready_food'
        ? 'ready_food'
        : 'active_kitchen';
    $kitchen_capacity = max( 1, absint( $data['kitchen_capacity'] ?? 1 ) );

    $inserted = $wpdb->insert(
        $table_name,
        [
            'owner_id'               => get_current_user_id(),
            'outlet_type'           => qrrs_outlet_type_clean( $data['outlet_type'] ?? 'restaurant' ),
        'costing_mode'           => qrrs_costing_mode_clean( $data['costing_mode'] ?? 'recipe' ),
        'restaurant_name'        => sanitize_text_field( $data['res_name'] ),
            'restaurant_logo'        => esc_url_raw( $data['res_logo'] ),
            'phone'                  => sanitize_text_field( $data['res_phone'] ),
            'bin_number'             => sanitize_text_field( $data['res_bin'] ),  
            'address'                => sanitize_textarea_field( $data['res_address'] ),
            'currency_symbol'        => sanitize_text_field( $data['currency'] ),
            'tax_percent'            => floatval( $data['tax'] ),
            'service_charge_percent' => floatval( $data['service_charge'] ),
            'kitchen_mode'           => $kitchen_mode,
            'kitchen_capacity'       => $kitchen_capacity,
            'pos_printer_settings' => qrrs_printer_to_json( $data ),
            'status'                 => 'active',
            'created_at'             => current_time( 'mysql' )
        ]
    );
    if ( ! $inserted ) return false;

    $restaurant_id = (int) $wpdb->insert_id;
    if ( function_exists( 'qrrs_default_roles' ) && function_exists( 'qrrs_roles_put' ) ) {
        qrrs_roles_put( $restaurant_id, qrrs_default_roles() );
    }
    return $restaurant_id;
}


function qrrs_update_restaurant_settings( $restaurant_id, $data ) {
    if ( ! function_exists( 'qrrs_can' ) || ! qrrs_can( 'restaurant.manage' ) ) return false;
    qrrs_ensure_outlet_columns();
    global $wpdb;
    $table_name = $wpdb->prefix . 'qrrs_restaurants';

    $kitchen_mode = isset( $data['kitchen_mode'] ) && $data['kitchen_mode'] === 'ready_food'
        ? 'ready_food'
        : 'active_kitchen';
    $kitchen_capacity = max( 1, absint( $data['kitchen_capacity'] ?? 1 ) );

    $updated = $wpdb->update(
        $table_name,
        [
            'outlet_type'           => qrrs_outlet_type_clean( $data['outlet_type'] ?? 'restaurant' ),
        'costing_mode'           => qrrs_costing_mode_clean( $data['costing_mode'] ?? 'recipe' ),
        'restaurant_name'        => sanitize_text_field( $data['res_name'] ),
            'restaurant_logo'        => esc_url_raw( $data['res_logo'] ),
            'phone'                  => sanitize_text_field( $data['res_phone'] ), 
            'bin_number'             => sanitize_text_field( $data['res_bin'] ),  
            'address'                => sanitize_textarea_field( $data['res_address'] ),
            'currency_symbol'        => sanitize_text_field( $data['currency'] ),
            'tax_percent'            => floatval( $data['tax'] ),
            'service_charge_percent' => floatval( $data['service_charge'] ),
            'kitchen_mode'           => $kitchen_mode,
            'kitchen_capacity'       => $kitchen_capacity,
            'pos_printer_settings' => qrrs_printer_to_json( $data )
        ],
        [ 'id' => $restaurant_id ]
    );
    return $updated !== false;
}


function qrrs_get_restaurant( $id ) {
    global $wpdb;
    $table_name = $wpdb->prefix . 'qrrs_restaurants';
    return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $table_name WHERE id = %d", $id ) );
}


function qrrs_get_all_restaurants( $owner_id = null ) {
    global $wpdb;
    $table_name = $wpdb->prefix . 'qrrs_restaurants';
    
    if ( $owner_id ) {
        return $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $table_name WHERE owner_id = %d ORDER BY id DESC", $owner_id ) );
    }
    
    return $wpdb->get_results( "SELECT * FROM $table_name ORDER BY id DESC" );
}


function qrrs_delete_restaurant( $id ) {
    if ( ! function_exists( 'qrrs_can' ) || ! qrrs_can( 'restaurant.manage' ) ) return false;
    qrrs_ensure_outlet_columns();
    global $wpdb;
    $table_name = $wpdb->prefix . 'qrrs_restaurants';
    
    return $wpdb->delete( $table_name, [ 'id' => $id ] );
}


function qrrs_get_current_active_restaurant_id() {
    $user_id = get_current_user_id();
    return get_user_meta( $user_id, 'active_restaurant_id', true );
}



function qrrs_create_staff($data) {
    $restaurant_id = absint( $data['restaurant_id'] ?? 0 );
    $staff_role    = sanitize_key( $data['staff_role'] ?? '' );
    if ( ! $restaurant_id || ! function_exists( 'qrrs_user_can_use_restaurant' ) || ! qrrs_user_can_use_restaurant( $restaurant_id ) ) return false;
    if ( in_array( $staff_role, [ 'qr_restaurant_admin', 'qr_outlet_admin' ], true ) && ( ! function_exists( 'qrrs_is_developer_admin' ) || ! qrrs_is_developer_admin() ) ) return false;

    $user_id = wp_create_user( 
        sanitize_title($data['staff_name']) . '_' . rand(10, 99), 
        '123456', 
        sanitize_title($data['staff_name']) . '@restaurant.com' 
    );

    if ( is_wp_error( $user_id ) ) return false;

    $user = new WP_User( $user_id );
    $user->set_role( $staff_role );

    update_user_meta( $user_id, 'staff_photo', esc_url_raw( $data['staff_photo'] ) );
    update_user_meta( $user_id, 'staff_nid_front', esc_url_raw( $data['nid_front'] ) );
    update_user_meta( $user_id, 'staff_nid_back', esc_url_raw( $data['nid_back'] ) );
    update_user_meta( $user_id, 'staff_address', sanitize_textarea_field( $data['staff_address'] ) );
    if ( in_array( $staff_role, [ 'qr_restaurant_admin', 'qr_outlet_admin' ], true ) ) {
        if ( ! function_exists( 'qrrs_set_admin_restaurants' ) || ! qrrs_set_admin_restaurants( $user_id, [ $restaurant_id ], $restaurant_id, $staff_role ) ) {
            require_once ABSPATH . 'wp-admin/includes/user.php';
            wp_delete_user( $user_id );
            return false;
        }
    } else {
        update_user_meta( $user_id, 'assigned_restaurant', $restaurant_id );
    }
    update_user_meta( $user_id, 'qrrs_role_key', in_array( $staff_role, [ 'qr_restaurant_admin', 'qr_outlet_admin' ], true ) ? $staff_role : $staff_role );
    update_user_meta( $user_id, 'staff_status', sanitize_text_field( $data['staff_status'] ) );
    update_user_meta( $user_id, 'full_name', sanitize_text_field( $data['staff_name'] ) );

    return $user_id;
}


/* ==========================================================================
   ACCESS: which restaurants a user may use.
   - WordPress administrator: every restaurant, and may create or delete them.
   - Restaurant admin: every outlet; it cannot create or edit outlet records.
   - Outlet admin: one outlet, recorded by assigned_restaurant.
     Only the project administrator can create, move, or replace either admin account.
   - Everyone else: their assigned restaurant only.
   ========================================================================== */
if ( ! function_exists( 'qrrs_is_developer_admin' ) ) {
    /** Site/network administrators are the only people who can assign restaurant-admin accounts. */
    function qrrs_is_developer_admin( $uid = 0 ) {
        $uid = absint( $uid );
        if ( $uid ) {
            $user = get_userdata( $uid );
            return ( $user && in_array( 'administrator', (array) $user->roles, true ) )
                || user_can( $uid, 'manage_options' )
                || ( function_exists( 'is_super_admin' ) && is_super_admin( $uid ) );
        }
        $user = wp_get_current_user();
        return ( $user && in_array( 'administrator', (array) $user->roles, true ) )
            || current_user_can( 'manage_options' )
            || ( function_exists( 'is_super_admin' ) && is_super_admin() );
    }
}

if ( ! function_exists( 'qrrs_user_restaurant_ids' ) ) {
    function qrrs_user_restaurant_ids( $uid = 0 ) {
        global $wpdb;
        $uid = $uid ?: get_current_user_id();
        if ( ! $uid ) return [];
        if ( function_exists( 'qrrs_is_developer_admin' ) && qrrs_is_developer_admin( $uid ) ) {
            return array_map( 'intval', (array) $wpdb->get_col( "SELECT id FROM {$wpdb->prefix}qrrs_restaurants ORDER BY id" ) );
        }
        $user = get_userdata( $uid );
        $is_restaurant_admin = $user && in_array( 'qr_restaurant_admin', (array) $user->roles, true );
        $is_outlet_admin = $user && in_array( 'qr_outlet_admin', (array) $user->roles, true );
        if ( $is_restaurant_admin ) {
            $ids = array_map( 'intval', (array) $wpdb->get_col( "SELECT id FROM {$wpdb->prefix}qrrs_restaurants ORDER BY id" ) );
            if ( function_exists( 'qrrs_role_find' ) ) {
                $role_key = 'qr_restaurant_admin';
                $ids = array_values( array_filter( $ids, static function ( $rid ) use ( $role_key ) {
                    $role = qrrs_role_find( $rid, $role_key );
                    return $role && 'qr_restaurant_admin' === ( $role['base'] ?? '' ) && ! empty( $role['active'] );
                } ) );
            }
            return $ids;
        }

        // Outlet admins are pinned to a single validated outlet. Ignore extra
        // legacy IDs so old records cannot retain cross-outlet access.
        $assigned_id = (int) get_user_meta( $uid, 'assigned_restaurant', true );
        if ( $is_outlet_admin && ! $assigned_id ) {
            $legacy_ids = array_values( array_filter( array_map( 'absint', (array) get_user_meta( $uid, 'qrrs_admin_restaurants', true ) ) ) );
            $staff_id = (int) $wpdb->get_var( $wpdb->prepare(
                "SELECT restaurant_id FROM {$wpdb->prefix}qrrs_staff WHERE user_id = %d ORDER BY id DESC LIMIT 1",
                $uid
            ) );
            $assigned_id = in_array( $staff_id, $legacy_ids, true ) ? $staff_id : ( $legacy_ids[0] ?? 0 );
        }
        $ids = [ $assigned_id ];
        $ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
        if ( $ids ) {
            $placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
            $valid_ids    = $wpdb->get_col( $wpdb->prepare(
                "SELECT id FROM {$wpdb->prefix}qrrs_restaurants WHERE id IN ($placeholders)",
                $ids
            ) );
            $ids = array_values( array_intersect( $ids, array_map( 'intval', (array) $valid_ids ) ) );
        }
        if ( $is_outlet_admin && function_exists( 'qrrs_role_find' ) ) {
            $role_key = 'qr_outlet_admin';
            $ids = array_values( array_filter( $ids, static function ( $rid ) use ( $role_key ) {
                $role = qrrs_role_find( $rid, $role_key );
                return $role && 'qr_outlet_admin' === ( $role['base'] ?? '' ) && ! empty( $role['active'] );
            } ) );
        }
        return $ids;
    }
}
if ( ! function_exists( 'qrrs_user_can_use_restaurant' ) ) {
    function qrrs_user_can_use_restaurant( $rid, $uid = 0 ) {
        return in_array( intval( $rid ), qrrs_user_restaurant_ids( $uid ), true );
    }
}
if ( ! function_exists( 'qrrs_user_can_add_admin' ) ) {
    // Restaurant-admin accounts are created and assigned by the developer/site administrator only.
    function qrrs_user_can_add_admin( $rid ) {
        return function_exists( 'qrrs_is_developer_admin' ) && qrrs_is_developer_admin();
    }
}
if ( ! function_exists( 'qrrs_set_admin_restaurants' ) ) {
    /** Assign a restaurant-wide admin globally or an outlet admin to one validated outlet. */
    function qrrs_set_admin_restaurants( $uid, $restaurant_ids, $primary_id = 0, $role = 'qr_outlet_admin' ) {
        global $wpdb;
        $uid = absint( $uid );
        $role = sanitize_key( $role );
        if ( ! $uid || ! qrrs_is_developer_admin() || ! in_array( $role, [ 'qr_restaurant_admin', 'qr_outlet_admin' ], true ) ) return false;

        $restaurant_ids = array_values( array_unique( array_filter( array_map( 'absint', (array) $restaurant_ids ) ) ) );
        if ( $restaurant_ids ) {
            $placeholders = implode( ',', array_fill( 0, count( $restaurant_ids ), '%d' ) );
            $valid_ids    = $wpdb->get_col( $wpdb->prepare(
                "SELECT id FROM {$wpdb->prefix}qrrs_restaurants WHERE id IN ($placeholders)",
                $restaurant_ids
            ) );
            $restaurant_ids = array_values( array_intersect( $restaurant_ids, array_map( 'intval', (array) $valid_ids ) ) );
        }

        if ( 'qr_restaurant_admin' === $role ) {
            $restaurant_ids = array_map( 'intval', (array) $wpdb->get_col( "SELECT id FROM {$wpdb->prefix}qrrs_restaurants ORDER BY id" ) );
            if ( ! $restaurant_ids ) return false;
        } elseif ( 1 !== count( $restaurant_ids ) ) {
            return false;
        }

        $primary_id = absint( $primary_id );
        if ( ! in_array( $primary_id, $restaurant_ids, true ) ) $primary_id = $restaurant_ids[0];

        update_user_meta( $uid, 'qrrs_admin_restaurants', $restaurant_ids );
        update_user_meta( $uid, 'assigned_restaurant', $primary_id );
        update_user_meta( $uid, 'qrrs_role_key', $role );
        return true;
    }
}
if ( ! function_exists( 'qrrs_sync_admin_restaurant' ) ) {
    // Backward-compatible helper; only the site administrator may grant another outlet.
    function qrrs_sync_admin_restaurant( $uid, $role, $rid ) {
        if ( ! in_array( $role, [ 'qr_restaurant_admin', 'qr_outlet_admin' ], true ) || ! $uid || ! $rid || ! qrrs_is_developer_admin() ) return;
        qrrs_set_admin_restaurants( $uid, [ intval( $rid ) ], $rid, $role );
    }
}