<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Order status messages on WhatsApp.
 *  - When an order becomes ready, cancelled, out for delivery or delivered, the customer gets a WhatsApp message,
 *    if a phone number was given and the WhatsApp service is connected and turned on.
 *  - The message is sent in the background, so the order screen does not wait for it.
 *  - Each order sends each status message once.
 */

function qrrs_notify_text( $status, $order_id, $restaurant_name, $customer ) {
    $name = $customer !== '' ? $customer : 'there';
    if ( 'ready' === $status ) {
        return "Hello {$name}, your order #{$order_id} from {$restaurant_name} is ready. Thank you!";
    }
    if ( 'out_for_delivery' === $status ) {
        return "Hello {$name}, your order #{$order_id} from {$restaurant_name} is on the way. It will reach you soon.";
    }
    if ( 'delivered' === $status ) {
        return "Hello {$name}, your order #{$order_id} from {$restaurant_name} has been delivered. Thank you for ordering with us!";
    }
    return "Sorry {$name}, your order #{$order_id} from {$restaurant_name} has been cancelled.";
}

/** Sends one WhatsApp message with the connected provider. */
function qrrs_svc_send_whatsapp( $rid, $to, $text ) {
    $cfg = qrrs_svc_get( $rid )['whatsapp'] ?? null;
    if ( ! $cfg ) return [ false, 'WhatsApp is not set.' ];
    if ( ( $cfg['provider'] ?? '' ) === 'waapi' ) return qrrs_svc_send_waapi( $rid, $to, $text );
    if ( ( $cfg['provider'] ?? '' ) === 'twilio' ) return qrrs_svc_send_twilio( $rid, 'whatsapp', $to, $text );
    return [ false, 'This provider is not connected yet.' ];
}

add_action( 'qrrs_order_status_changed', function ( $order_id, $status ) {
    if ( ! in_array( $status, [ 'ready', 'cancelled', 'out_for_delivery', 'delivered' ], true ) ) return;
    global $wpdb;
    $order_id = intval( $order_id );
    $rid = (int) $wpdb->get_var( $wpdb->prepare( "SELECT restaurant_id FROM {$wpdb->prefix}qrrs_orders WHERE id = %d", $order_id ) );
    if ( $rid <= 0 ) return;
    if ( ! function_exists( 'qrrs_svc_ready' ) || ! qrrs_svc_ready( $rid, 'whatsapp' ) ) return;
    $cust = $wpdb->get_row( $wpdb->prepare(
        "SELECT customer_name, customer_phone FROM {$wpdb->prefix}qrrs_order_customers WHERE order_id = %d", $order_id ) );
    if ( ! $cust || trim( (string) $cust->customer_phone ) === '' ) return;
    // once per order and status
    $key = 'qrrs_wa_' . $order_id . '_' . $status;
    if ( get_transient( $key ) ) return;
    set_transient( $key, 1, DAY_IN_SECONDS * 2 );
    $rname = (string) $wpdb->get_var( $wpdb->prepare( "SELECT restaurant_name FROM {$wpdb->prefix}qrrs_restaurants WHERE id = %d", $rid ) );
    $text  = qrrs_notify_text( $status, $order_id, $rname, trim( (string) $cust->customer_name ) );
    wp_schedule_single_event( time(), 'qrrs_wa_send_event', [ $rid, $cust->customer_phone, $text, $order_id, $status ] );
    spawn_cron();
}, 20, 2 );

add_action( 'qrrs_wa_send_event', function ( $rid, $phone, $text, $order_id, $status ) {
    list( $ok, $msg ) = qrrs_svc_send_whatsapp( intval( $rid ), $phone, $text );
    if ( function_exists( 'qrrs_audit' ) ) {
        qrrs_audit( 'whatsapp_sent', 'order', intval( $order_id ), [ 'status' => $status, 'ok' => $ok, 'msg' => $msg ], intval( $rid ) );
    }
}, 10, 5 );