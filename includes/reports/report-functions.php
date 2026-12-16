<?php
// includes/reports/report-functions.php

/** Stop direct report AJAX requests from reading another outlet or bypassing report permissions. */
function qrrs_report_ajax_authorize_restaurant( $restaurant_id, $section = '' ) {
    $restaurant_id = absint( $restaurant_id );
    if ( ! is_user_logged_in() || ! $restaurant_id || ! function_exists( 'qrrs_user_can_use_restaurant' ) || ! qrrs_user_can_use_restaurant( $restaurant_id ) ) {
        wp_send_json_error( 'You cannot view reports for this restaurant.' );
    }
    if ( function_exists( 'qrrs_user_can_action_at_restaurant' ) && ! qrrs_user_can_action_at_restaurant( 'reports.view', $restaurant_id ) ) {
        wp_send_json_error( 'Your role cannot view reports.' );
    }
    if ( $section && function_exists( 'qrrs_user_can_menu_at_restaurant' ) && ! qrrs_user_can_menu_at_restaurant( 'reports.' . sanitize_key( $section ), $restaurant_id ) ) {
        wp_send_json_error( 'Your role cannot view this report section.' );
    }
}

if ( ! function_exists( 'qrrs_get_active_restaurant_id' ) ) {
    function qrrs_get_active_restaurant_id() {
        if ( function_exists( 'qrrs_inventory_get_active_restaurant_id' ) ) {
            return intval( qrrs_inventory_get_active_restaurant_id() );
        }
        return intval( get_user_meta( get_current_user_id(), 'assigned_restaurant', true ) );
    }
}

function get_qrrs_active_restaurant_name() {
    global $wpdb;
    $restaurant_id = qrrs_get_active_restaurant_id();

    if ( $restaurant_id > 0 ) {
        $res_table = $wpdb->prefix . 'qrrs_restaurants';
        
        $restaurant_name = $wpdb->get_var( $wpdb->prepare(
            "SELECT restaurant_name FROM $res_table WHERE id = %d", 
            $restaurant_id
        ) );

        return $restaurant_name ? $restaurant_name : 'Unknown Restaurant';
    }

    return 'No Restaurant Assigned';
}


function get_qrrs_daily_stats($res_id) {
    global $wpdb;
    $today = current_time('Y-m-d');
    
    $stats = $wpdb->get_row($wpdb->prepare(
        "SELECT 
            SUM(grand_total) as sales, 
            COUNT(id) as orders 
         FROM {$wpdb->prefix}qrrs_orders 
         WHERE restaurant_id = %d AND DATE(created_at) = %s AND order_status != 'cancelled'", 
        $res_id, $today
    ));

    return $stats;
}


function get_qrrs_restaurant_currency($restaurant_id) {
    global $wpdb;
    $table_name = $wpdb->prefix . 'qrrs_restaurants';
    
    $symbol = $wpdb->get_var($wpdb->prepare(
        "SELECT currency_symbol FROM $table_name WHERE id = %d", 
        $restaurant_id
    ));

    return $symbol ? $symbol : '$'; 
}
