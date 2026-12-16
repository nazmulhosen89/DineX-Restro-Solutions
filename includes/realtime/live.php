<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Real-time updates for Kitchen, Orders, Billing and Waiter screens.
 *  - The browser asks the server every few seconds for a short signature of today's
 *    active orders, items and table states.
 *  - When it changes, the relevant order panel updates without a full page reload.
 *  - Reports, Accounts and Settings pages do not poll for order changes.
 */

add_action( 'wp_enqueue_scripts', function () {
    if ( ! is_user_logged_in() ) return;
    $ver = (string) @filemtime( QRRS_PATH . 'assets/js/qrrs-live.js' );
    wp_enqueue_script( 'qrrs-live', QRRS_URL . 'assets/js/qrrs-live.js', [], $ver ?: '1', true );
    wp_localize_script( 'qrrs-live', 'qrrsLiveCfg', [
        'ajax'  => admin_url( 'admin-ajax.php' ),
        'nonce' => wp_create_nonce( 'qr_order_nonce' ),
        'every' => 5000,
        'printer' => function_exists( 'qrrs_printer_get' ) ? qrrs_printer_get( intval( qrrs_inventory_get_active_restaurant_id() ) ) : [],
        'sound' => str_replace( ' ', '%20', QRRS_URL . 'assets/sounds/notification 01.mp3' ),
    ] );
} );

add_action( 'wp_ajax_qrrs_live_signature', function () {
    check_ajax_referer( 'qr_order_nonce', 'security' );
    if ( ! is_user_logged_in() ) wp_send_json_error( 'Please log in again.' );
    global $wpdb;
    $p   = $wpdb->prefix;
    $rid = intval( qrrs_inventory_get_active_restaurant_id() );
    $today = current_time( 'Y-m-d' );
    // avoid truncated lists, otherwise a change beyond the limit would be missed
    $wpdb->query( 'SET SESSION group_concat_max_len = 1000000' );
    $orders = (string) $wpdb->get_var( $wpdb->prepare(
        "SELECT COALESCE(GROUP_CONCAT(CONCAT(id,':',order_status,':',COALESCE(payment_status,'')) ORDER BY id SEPARATOR ','),'')
         FROM {$p}qrrs_orders WHERE restaurant_id = %d AND DATE(created_at) = %s
           AND order_status NOT IN ('completed','cancelled')",
        $rid, $today
    ) );
    $items = (string) $wpdb->get_var( $wpdb->prepare(
        "SELECT COALESCE(GROUP_CONCAT(CONCAT(oi.order_id,':',oi.id,':',oi.quantity,':',COALESCE(oi.item_status,'')) ORDER BY oi.order_id,oi.id SEPARATOR ','),'')
         FROM {$p}qrrs_order_items oi
         INNER JOIN {$p}qrrs_orders o ON o.id = oi.order_id AND o.restaurant_id = oi.restaurant_id
         WHERE oi.restaurant_id = %d AND DATE(o.created_at) = %s
           AND o.order_status NOT IN ('completed','cancelled')",
        $rid, $today
    ) );
    $tables = (string) $wpdb->get_var( $wpdb->prepare(
        "SELECT COALESCE(GROUP_CONCAT(CONCAT(id,':',COALESCE(status,'')) ORDER BY id SEPARATOR ','),'')
         FROM {$p}qrrs_tables WHERE restaurant_id = %d",
        $rid
    ) );
    $ready_ids = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare(
        "SELECT id FROM {$p}qrrs_orders WHERE restaurant_id = %d AND DATE(created_at) = %s AND order_status = 'ready' ORDER BY id",
        $rid, $today
    ) ) );
    $new_ids = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare(
        "SELECT id FROM {$p}qrrs_orders WHERE restaurant_id = %d AND DATE(created_at) = %s AND order_status IN ('awaiting_verification','pending','processing') ORDER BY id",
        $rid, $today
    ) ) );
    wp_send_json_success( [
        'sig'       => md5( $orders . '|' . $items . '|' . $tables ),
        'ready_ids' => $ready_ids,
        'new_ids'   => $new_ids,
    ] );
} );

add_action( 'wp_ajax_qrrs_live_ready', function () {
    check_ajax_referer( 'qr_order_nonce', 'security' );
    if ( ! is_user_logged_in() ) wp_send_json_error( 'Please log in again.' );
    global $wpdb;
    $rid = intval( qrrs_inventory_get_active_restaurant_id() );
    $ids = $wpdb->get_col( $wpdb->prepare(
        "SELECT id FROM {$wpdb->prefix}qrrs_orders WHERE restaurant_id = %d AND DATE(created_at) = %s AND order_status = 'ready' ORDER BY id",
        $rid, current_time( 'Y-m-d' )
    ) );
    wp_send_json_success( [ 'ids' => array_map( 'intval', $ids ) ] );
} );

add_action( 'wp_ajax_qrrs_live_new', function () {
    check_ajax_referer( 'qr_order_nonce', 'security' );
    if ( ! is_user_logged_in() ) wp_send_json_error( 'Please log in again.' );
    global $wpdb;
    $rid = intval( qrrs_inventory_get_active_restaurant_id() );
    $ids = $wpdb->get_col( $wpdb->prepare(
        "SELECT id FROM {$wpdb->prefix}qrrs_orders WHERE restaurant_id = %d AND DATE(created_at) = %s AND order_status IN ('awaiting_verification','pending','processing') ORDER BY id",
        $rid, current_time( 'Y-m-d' )
    ) );
    wp_send_json_success( [ 'ids' => array_map( 'intval', $ids ) ] );
} );
