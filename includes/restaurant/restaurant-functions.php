<?php
if ( ! defined( 'ABSPATH' ) ) exit;



function qrrs_create_restaurant( $data ) {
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
    return $inserted ? $wpdb->insert_id : false;
}


function qrrs_update_restaurant_settings( $restaurant_id, $data ) {
    global $wpdb;
    $table_name = $wpdb->prefix . 'qrrs_restaurants';

    $kitchen_mode = isset( $data['kitchen_mode'] ) && $data['kitchen_mode'] === 'ready_food'
        ? 'ready_food'
        : 'active_kitchen';
    $kitchen_capacity = max( 1, absint( $data['kitchen_capacity'] ?? 1 ) );

    $updated = $wpdb->update(
        $table_name,
        [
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
    global $wpdb;
    $table_name = $wpdb->prefix . 'qrrs_restaurants';
    
    return $wpdb->delete( $table_name, [ 'id' => $id ] );
}


function qrrs_get_current_active_restaurant_id() {
    $user_id = get_current_user_id();
    return get_user_meta( $user_id, 'active_restaurant_id', true );
}



function qrrs_create_staff($data) {
    $user_id = wp_create_user( 
        sanitize_title($data['staff_name']) . '_' . rand(10, 99), 
        '123456', 
        sanitize_title($data['staff_name']) . '@restaurant.com' 
    );

    if ( is_wp_error( $user_id ) ) return false;

    $user = new WP_User( $user_id );
    $user->set_role( $data['staff_role'] );

    update_user_meta( $user_id, 'staff_photo', esc_url_raw( $data['staff_photo'] ) );
    update_user_meta( $user_id, 'staff_nid_front', esc_url_raw( $data['nid_front'] ) );
    update_user_meta( $user_id, 'staff_nid_back', esc_url_raw( $data['nid_back'] ) );
    update_user_meta( $user_id, 'staff_address', sanitize_textarea_field( $data['staff_address'] ) );
    update_user_meta( $user_id, 'assigned_restaurant', intval( $data['restaurant_id'] ) );
    update_user_meta( $user_id, 'staff_status', sanitize_text_field( $data['staff_status'] ) );
    update_user_meta( $user_id, 'full_name', sanitize_text_field( $data['staff_name'] ) );

    return $user_id;
}


/* ==========================================================================
   ACCESS: which restaurants a user may use.
   - WordPress administrator: every restaurant, and may create or delete them.
   - Restaurant admin: the restaurants listed in their qrrs_admin_restaurants
     meta (one or more), plus their assigned restaurant. They may add admins
     only to those restaurants.
   - Everyone else: their assigned restaurant only.
   ========================================================================== */
if ( ! function_exists( 'qrrs_user_restaurant_ids' ) ) {
    function qrrs_user_restaurant_ids( $uid = 0 ) {
        global $wpdb;
        $uid = $uid ?: get_current_user_id();
        if ( ! $uid ) return [];
        if ( user_can( $uid, 'administrator' ) ) {
            return array_map( 'intval', (array) $wpdb->get_col( "SELECT id FROM {$wpdb->prefix}qrrs_restaurants ORDER BY id" ) );
        }
        $ids = (array) get_user_meta( $uid, 'qrrs_admin_restaurants', true );
        $ids[] = (int) get_user_meta( $uid, 'assigned_restaurant', true );
        return array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
    }
}
if ( ! function_exists( 'qrrs_user_can_use_restaurant' ) ) {
    function qrrs_user_can_use_restaurant( $rid, $uid = 0 ) {
        return in_array( intval( $rid ), qrrs_user_restaurant_ids( $uid ), true );
    }
}
if ( ! function_exists( 'qrrs_user_can_add_admin' ) ) {
    // Only a WordPress administrator, or a restaurant admin of this restaurant, may add a restaurant admin
    function qrrs_user_can_add_admin( $rid ) {
        if ( current_user_can( 'administrator' ) ) return true;
        return current_user_can( 'qr_restaurant_admin' ) && qrrs_user_can_use_restaurant( $rid );
    }
}
if ( ! function_exists( 'qrrs_sync_admin_restaurant' ) ) {
    // Keeps the list of restaurants a restaurant admin may use in step with their role
    function qrrs_sync_admin_restaurant( $uid, $role, $rid ) {
        if ( 'qr_restaurant_admin' !== $role || ! $uid || ! $rid ) return;
        $list = (array) get_user_meta( $uid, 'qrrs_admin_restaurants', true );
        $list[] = intval( $rid );
        update_user_meta( $uid, 'qrrs_admin_restaurants', array_values( array_unique( array_map( 'intval', $list ) ) ) );
    }
}