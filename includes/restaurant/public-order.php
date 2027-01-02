<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Public online order page (token based, no login).
 *  - Page: a WordPress page with the shortcode [qrrs_online_order], opened as /online-order/?t=TOKEN
 *  - Checks: token, online ON, open hours (Asia/Dhaka), service ON, delivery area + minimum order,
 *    customer name / mobile / address (delivery). Totals are calculated on the server.
 *  - The order is then placed through the normal order handler, so it reaches staff for
 *    verification like any QR order. Payment: cash on delivery.
 */

/** Restaurant for a public token, only if online ordering is on. */
function qrrs_public_restaurant_by_token( $token ) {
    global $wpdb;
    $token = preg_replace( '/[^A-Za-z0-9]/', '', (string) $token );
    if ( strlen( $token ) < 16 ) {
        return null;
    }
    return $wpdb->get_row( $wpdb->prepare(
        "SELECT id, restaurant_name, restaurant_logo FROM {$wpdb->prefix}qrrs_restaurants
         WHERE online_token = %s AND online_enabled = 1 AND status = 'active'",
        $token
    ) );
}

/** Open now? Uses the restaurant's business hours in Asia/Dhaka time. */
function qrrs_online_open_now( $restaurant_id ) {
    global $wpdb;
    $hours = [];
    foreach ( $wpdb->get_results( $wpdb->prepare(
        "SELECT day_of_week, open_time, close_time, is_closed FROM {$wpdb->prefix}qrrs_business_hours WHERE restaurant_id = %d",
        intval( $restaurant_id )
    ) ) as $h ) {
        $hours[ intval( $h->day_of_week ) ] = $h;
    }

    $now = new DateTime( 'now', wp_timezone() );
    $dow = intval( $now->format( 'w' ) );
    $t   = $now->format( 'H:i:s' );
    $names = qrrs_online_day_names();

    $today = $hours[ $dow ] ?? null;
    if ( $today && ! $today->is_closed && $today->open_time && $today->close_time ) {
        $o = $today->open_time;
        $c = $today->close_time;
        // Overnight hours (e.g. 18:00 to 02:00) cover the late night too
        $inside = ( $c > $o ) ? ( $t >= $o && $t < $c ) : ( $t >= $o || $t < $c );
        if ( $inside ) {
            return [ 'open' => true, 'next' => null ];
        }
        if ( $t < $o ) {
            return [ 'open' => false, 'next' => 'today at ' . substr( $o, 0, 5 ) ];
        }
    }
    for ( $i = 1; $i <= 7; $i++ ) {
        $d = ( $dow + $i ) % 7;
        $r = $hours[ $d ] ?? null;
        if ( $r && ! $r->is_closed && $r->open_time ) {
            $label = ( 1 === $i ) ? 'tomorrow' : $names[ $d ];
            return [ 'open' => false, 'next' => $label . ' at ' . substr( $r->open_time, 0, 5 ) ];
        }
    }
    return [ 'open' => false, 'next' => null ];
}

/** Public: menu, services, areas and open status for the order page. */
/** Minimum-order columns on the items table (cloud kitchen). Added the first time they are needed. */
if ( ! function_exists( 'qrrs_public_ensure_item_min_cols' ) ) {
    function qrrs_public_ensure_item_min_cols() {
        static $done = false;
        if ( $done ) return;
        $done = true;
        global $wpdb;
        $t    = $wpdb->prefix . 'qrrs_items';
        $cols = (array) $wpdb->get_col( "SHOW COLUMNS FROM {$t}", 0 );
        if ( ! in_array( 'min_order_qty', $cols, true ) ) {
            $wpdb->query( "ALTER TABLE {$t} ADD COLUMN min_order_qty int NOT NULL DEFAULT 1" );
        }
        if ( ! in_array( 'min_order_note', $cols, true ) ) {
            $wpdb->query( "ALTER TABLE {$t} ADD COLUMN min_order_note varchar(190) NOT NULL DEFAULT ''" );
        }
    }
}
function qrrs_ajax_public_menu() {
    global $wpdb;
    $r = qrrs_public_restaurant_by_token( $_REQUEST['token'] ?? '' );
    if ( ! $r ) {
        wp_send_json_error( 'This ordering link is not active.' );
    }
    $rid  = intval( $r->id );
    $open = qrrs_online_open_now( $rid );
    $svc  = qrrs_online_services_for( $rid );
    $online_services = array_values( array_filter( [
        $svc['take_out'] ? 'take_out' : null,
        $svc['delivery'] ? 'delivery' : null,
    ] ) );

    $room = null;
    if ( ! empty( $_REQUEST['rt'] ) ) {
        $room = qrrs_room_for_token( $rid, $_REQUEST['rt'] );
        if ( ! $room ) wp_send_json_error( 'This room link is not active.' );
        if ( empty( $svc['room_service'] ) ) wp_send_json_error( 'Room service is not available right now.' );
        $online_services = [ 'room_service' ];
    }
    if ( ! empty( $_REQUEST['self'] ) ) {
        if ( empty( $svc['self_service'] ) ) wp_send_json_error( 'Self-service is not available right now.' );
        $online_services = [ 'self_service' ];
    }

    $cats = $wpdb->get_results( $wpdb->prepare(
        "SELECT id, category_name FROM {$wpdb->prefix}qrrs_categories WHERE restaurant_id = %d ORDER BY category_name ASC",
        $rid
    ) );
    qrrs_public_ensure_item_min_cols();
    $items = $wpdb->get_results( $wpdb->prepare(
        "SELECT id, category_id, item_name, item_image, description, price, is_tax_free, min_order_qty, min_order_note FROM {$wpdb->prefix}qrrs_items
         WHERE restaurant_id = %d AND is_available = 1 ORDER BY item_name ASC",
        $rid
    ) );
    $custom_ids = array_map( 'intval', $wpdb->get_col( $wpdb->prepare(
        "SELECT DISTINCT menu_item_id FROM {$wpdb->prefix}qrrs_menu_option_groups WHERE restaurant_id = %d AND status = 'active'",
        $rid
    ) ) );
    $pickups = [];
    if ( function_exists( 'qrrs_pickup_ensure_table' ) ) qrrs_pickup_ensure_table();
    if ( qrrs_is_cloud_kitchen( $rid ) ) {
        $pickups = (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, point_name, address FROM {$wpdb->prefix}qrrs_pickup_points WHERE restaurant_id = %d AND status = 'active' ORDER BY point_name ASC", $rid ) );
    }
    $areas = $wpdb->get_results( $wpdb->prepare(
        "SELECT id, area_name, charge, min_order FROM {$wpdb->prefix}qrrs_delivery_areas
         WHERE restaurant_id = %d AND status = 'active' ORDER BY area_name ASC",
        $rid
    ) );

    wp_send_json_success( [
        'restaurant' => $r->restaurant_name,
        'otp'        => qrrs_otp_mode( $rid ),
        'room'       => $room ? [ 'number' => $room->room_number ] : null,
        'rid'        => $rid,
        'open'       => $open['open'],
        'next'       => $open['next'],
        'services'   => $online_services,
        'categories' => $cats,
        'items'      => array_map( fn( $i ) => [
            'id' => (int) $i->id, 'cat' => (int) $i->category_id, 'name' => $i->item_name,
            'min_qty' => max( 1, (int) ( $i->min_order_qty ?? 1 ) ), 'min_note' => (string) ( $i->min_order_note ?? '' ),
            'image' => (string) $i->item_image, 'desc' => (string) $i->description,
            'price' => (float) $i->price, 'tax_free' => (int) $i->is_tax_free,
            'custom' => in_array( (int) $i->id, $custom_ids, true ),
            'offer'          => function_exists( 'qrrs_best_offer_for_item' ) ? qrrs_best_offer_for_item( $rid, (int) $i->id, (float) $i->price ) : null,
            'buyget'         => function_exists( 'qrrs_buyget_for_item' ) ? qrrs_buyget_for_item( $rid, (int) $i->id ) : null,
            'variant_offers' => function_exists( 'qrrs_variant_offers_for_item' ) ? qrrs_variant_offers_for_item( $rid, (int) $i->id ) : [],
            'offer_names'    => function_exists( 'qrrs_offer_names_for_item' ) ? qrrs_offer_names_for_item( $rid, (int) $i->id ) : [],
        ], $items ),
        'cloud'      => qrrs_is_cloud_kitchen( $rid ),
        'advance'    => qrrs_is_cloud_kitchen( $rid ) ? [ 'percent' => qrrs_adv_percent(), 'number' => qrrs_adv_number( $rid ) ] : null,
        'pickups'    => qrrs_is_cloud_kitchen( $rid ) ? array_map( fn( $pp ) => [ 'id' => (int) $pp->id, 'name' => $pp->point_name, 'address' => (string) $pp->address ], $pickups ) : [],
        'areas'      => array_map( fn( $a ) => [
            'id' => (int) $a->id, 'name' => $a->area_name, 'charge' => (float) $a->charge, 'min' => (float) $a->min_order,
        ], $areas ),
    ] );
}
add_action( 'wp_ajax_qrrs_public_menu', 'qrrs_ajax_public_menu' );
add_action( 'wp_ajax_nopriv_qrrs_public_menu', 'qrrs_ajax_public_menu' );

/** Public: place an online order. Every amount is calculated here. */
/** Cloud kitchen only: minutes from a prep time text such as "15 min", "2 hours", "1 ঘণ্টা 30 মিনিট". */
if ( ! function_exists( 'qrrs_prep_minutes' ) ) {
    function qrrs_prep_minutes( $text ) {
        $text = mb_strtolower( (string) $text );
        $mins = 0;
        if ( preg_match_all( '/(\d+(?:\.\d+)?)\s*(h|hr|hrs|hour|hours|ঘণ্টা|ঘন্টা|m|min|mins|minute|minutes|মিনিট)/u', $text, $m, PREG_SET_ORDER ) ) {
            foreach ( $m as $x ) {
                $n     = (float) $x[1];
                $unit  = $x[2];
                $mins += in_array( $unit, [ 'h', 'hr', 'hrs', 'hour', 'hours', 'ঘণ্টা', 'ঘন্টা' ], true ) ? $n * 60 : $n;
            }
        }
        return (int) round( $mins );
    }
}
/** Cloud kitchen only: is this outlet a cloud kitchen? */
if ( ! function_exists( 'qrrs_is_cloud_kitchen' ) ) {
    function qrrs_is_cloud_kitchen( $rid ) {
        global $wpdb;
        return 'cloud_kitchen' === (string) $wpdb->get_var( $wpdb->prepare( "SELECT outlet_type FROM {$wpdb->prefix}qrrs_restaurants WHERE id = %d", intval( $rid ) ) );
    }
}

/** Advance payment (cloud kitchen): percentage, the payee number, and saving the advance on the order. */
if ( ! function_exists( 'qrrs_adv_round10' ) ) {
    function qrrs_adv_round10( $x ) { return round( $x / 10 ) * 10; }
}
if ( ! function_exists( 'qrrs_adv_percent' ) ) {
    function qrrs_adv_percent() { return 50; }
}
if ( ! function_exists( 'qrrs_adv_number' ) ) {
    /** The payment number from Services > Online payment (Manual provider). */
    function qrrs_adv_number( $rid ) {
        $all = get_option( 'qrrs_services_' . intval( $rid ), [] );
        $enc = $all['payment']['values']['payment_number'] ?? '';
        $num = function_exists( 'qrrs_svc_dec' ) ? qrrs_svc_dec( $enc ) : '';
        return (string) $num;
    }
}
if ( ! function_exists( 'qrrs_adv_ensure_cols' ) ) {
    /** Advance-payment columns on the orders table, added the first time they are needed. */
    function qrrs_adv_ensure_cols() {
        static $done = false;
        if ( $done ) return;
        $done = true;
        global $wpdb;
        $t    = $wpdb->prefix . 'qrrs_orders';
        $cols = (array) $wpdb->get_col( "SHOW COLUMNS FROM {$t}", 0 );
        $defs = [
            'advance_amount' => "decimal(12,2) NOT NULL DEFAULT 0",
            'advance_txn'    => "varchar(60) NOT NULL DEFAULT ''",
            'advance_sender' => "varchar(20) NOT NULL DEFAULT ''",
            'advance_required' => "decimal(12,2) NOT NULL DEFAULT 0",
            'advance_status' => "varchar(20) NOT NULL DEFAULT ''",
            'advance_verified_by' => "bigint(20) NOT NULL DEFAULT 0",
            'advance_verified_at' => "datetime NULL",
        ];
        foreach ( $defs as $col => $def ) {
            if ( ! in_array( $col, $cols, true ) ) {
                $wpdb->query( "ALTER TABLE {$t} ADD COLUMN {$col} {$def}" );
            }
        }
    }
}
if ( ! function_exists( 'qrrs_adv_save' ) ) {
    /** Saves the advance on the order just placed. It waits for verification. */
    function qrrs_adv_save( $track_code, $adv ) {
        global $wpdb;
        qrrs_adv_ensure_cols();
        $wpdb->update( $wpdb->prefix . 'qrrs_orders',
            [ 'advance_amount' => $adv['amount'], 'advance_required' => $adv['required'], 'advance_txn' => $adv['txn'], 'advance_sender' => $adv['sender'], 'advance_status' => 'pending' ],
            [ 'track_code' => $track_code ]
        );
    }
}

function qrrs_ajax_public_order() {
    $r = qrrs_public_restaurant_by_token( $_POST['token'] ?? '' );
    if ( ! $r ) {
        wp_send_json_error( 'This ordering link is not active.' );
    }
    $rid  = intval( $r->id );
    $open = qrrs_online_open_now( $rid );
    if ( ! $open['open'] ) {
        wp_send_json_error( 'We are closed right now' . ( $open['next'] ? '. We open ' . $open['next'] . '.' : '.' ) );
    }

    $room = null;
    if ( ! empty( $_POST['rt'] ) ) {
        $room = qrrs_room_for_token( $rid, $_POST['rt'] );
        if ( ! $room ) wp_send_json_error( 'This room link is not active.' );
    }
    $self = ! empty( $_POST['self'] );
    $type = $room ? 'room_service' : ( $self ? 'self_service' : sanitize_key( $_POST['order_type'] ?? '' ) );
    $svc  = qrrs_online_services_for( $rid );
    if ( ! in_array( $type, [ 'take_out', 'delivery', 'room_service', 'self_service' ], true ) || empty( $svc[ $type ] ) ) {
        wp_send_json_error( 'This service is not available.' );
    }

    $name  = sanitize_text_field( wp_unslash( $_POST['customer_name'] ?? '' ) );
    $phone = preg_replace( '/[\s-]/', '', sanitize_text_field( wp_unslash( $_POST['customer_phone'] ?? '' ) ) );
    $addr  = sanitize_textarea_field( wp_unslash( $_POST['delivery_address'] ?? '' ) );
    $note  = sanitize_textarea_field( wp_unslash( $_POST['delivery_note'] ?? '' ) );

    if ( mb_strlen( trim( $name ) ) < 2 || mb_strlen( $name ) > 100 ) {
        wp_send_json_error( 'Please enter your name.' );
    }
    if ( ! preg_match( '/^(?:\+?880|0)?1[3-9]\d{8}$/', $phone ) ) {
        wp_send_json_error( 'Please enter a valid mobile number.' );
    }

    if ( ! qrrs_otp_check_and_consume( intval( $r->id ), qrrs_normalize_phone( $phone ) ) ) {
        wp_send_json_error( 'Please verify your mobile number with the code first.' );
    }
    global $wpdb;
    $delivery_charge = 0.0;
    $min_order       = 0.0;
    if ( 'delivery' === $type ) {
        if ( mb_strlen( trim( $addr ) ) < 5 ) {
            wp_send_json_error( 'Please enter your delivery address.' );
        }
        $area = $wpdb->get_row( $wpdb->prepare(
            "SELECT charge, min_order FROM {$wpdb->prefix}qrrs_delivery_areas WHERE id = %d AND restaurant_id = %d AND status = 'active'",
            intval( $_POST['area_id'] ?? 0 ), $rid
        ) );
        if ( ! $area ) {
            wp_send_json_error( 'Please choose your delivery area.' );
        }
        $delivery_charge = (float) $area->charge;
        $min_order       = (float) $area->min_order;
    }

    $cart = json_decode( wp_unslash( $_POST['items'] ?? '' ), true );
    if ( ! is_array( $cart ) || empty( $cart ) ) {
        wp_send_json_error( 'Your cart is empty.' );
    }
    $pickup_label = '';
    if ( qrrs_is_cloud_kitchen( $rid ) ) {
        if ( ! in_array( $type, [ 'take_out', 'delivery' ], true ) ) {
            wp_send_json_error( 'Online orders are pickup or delivery only.' );
        }
        if ( 'take_out' === $type ) {
            if ( function_exists( 'qrrs_pickup_ensure_table' ) ) qrrs_pickup_ensure_table();
            $pp = $wpdb->get_row( $wpdb->prepare(
                "SELECT point_name, address FROM {$wpdb->prefix}qrrs_pickup_points WHERE id = %d AND restaurant_id = %d AND status = 'active'",
                intval( $_POST['pickup_id'] ?? 0 ), $rid
            ) );
            if ( ! $pp ) {
                wp_send_json_error( 'Please choose a pickup point.' );
            }
            $pickup_label = 'Pickup: ' . $pp->point_name . ( $pp->address ? ' - ' . $pp->address : '' );
        }
    }

    $checked = qrrs_validate_order_items( $rid, $cart );
    if ( is_string( $checked ) ) {
        wp_send_json_error( $checked );
    }
    if ( 'delivery' === $type && $checked['subtotal'] < $min_order ) {
        wp_send_json_error( 'Minimum order for this area is ' . number_format( $min_order, 2 ) . '৳.' );
    }

    // Cloud kitchen: every item must reach its own minimum quantity, and the longest prep time is the ready time.
    $ready_min = 0;
    if ( qrrs_is_cloud_kitchen( $rid ) ) {
        foreach ( $cart as $it ) {
            if ( ! empty( $it['auto_free'] ) ) continue;
            $row = $wpdb->get_row( $wpdb->prepare(
                "SELECT item_name, min_order_qty, min_order_note, prep_time FROM {$wpdb->prefix}qrrs_items WHERE id = %d AND restaurant_id = %d",
                intval( $it['id'] ?? 0 ), $rid
            ) );
            if ( ! $row ) continue;
            $min = max( 1, (int) $row->min_order_qty );
            if ( intval( $it['qty'] ?? 0 ) < $min ) {
                $msg = trim( (string) $row->min_order_note ) !== ''
                    ? $row->min_order_note
                    : sprintf( '%s: minimum %d to order.', $row->item_name, $min );
                wp_send_json_error( $msg );
            }
            $ready_min = max( $ready_min, qrrs_prep_minutes( $row->prep_time ) );
        }
    }

    $charges = qrrs_compute_charges( $rid, $checked['subtotal'], $checked['taxable'], $type, $delivery_charge );

    // Cloud kitchen: an advance (percentage of the total) is paid when the order is placed.
    if ( qrrs_is_cloud_kitchen( $rid ) ) {
        $adv_txn    = sanitize_text_field( wp_unslash( $_POST['advance_txn'] ?? '' ) );
        $adv_sender = preg_replace( '/[^0-9+]/', '', (string) ( $_POST['advance_sender'] ?? '' ) );
        if ( '' === trim( $adv_txn ) ) {
            wp_send_json_error( 'Please enter the transaction ID.' );
        }
        if ( strlen( $adv_sender ) < 11 ) {
            wp_send_json_error( 'Please enter the sender number you paid from.' );
        }
        qrrs_adv_ensure_cols();
        $used = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}qrrs_orders WHERE restaurant_id = %d AND advance_txn = %s", $rid, $adv_txn ) );
        if ( $used > 0 ) {
            wp_send_json_error( 'This transaction ID has already been used.' );
        }
        $adv_req  = qrrs_adv_round10( (float) $charges['grand'] * qrrs_adv_percent() / 100 );
        $adv_paid = round( (float) ( $_POST['advance_paid'] ?? 0 ), 2 );
        if ( $adv_paid <= 0 || $adv_paid > (float) $charges['grand'] ) {
            wp_send_json_error( 'Please enter the amount you paid (more than 0, and not more than the total).' );
        }
        $GLOBALS['qrrs_public_advance'] = [
            'amount'   => $adv_paid,
            'required' => $adv_req,
            'grand'    => (float) $charges['grand'],
            'txn'     => $adv_txn,
            'sender'  => $adv_sender,
            'percent' => qrrs_adv_percent(),
        ];
    }

    // Remember the customer for the CRM
    qrrs_crm_upsert( $rid, $name, $phone, $addr );

    // Hand over to the normal order handler with server-calculated values only.
    $GLOBALS['qrrs_public_delivery_charge'] = $delivery_charge;
    $_POST = [
        'security'         => wp_create_nonce( 'qr_order_nonce' ),
        'restaurant_id'    => $rid,
        'table_id'         => 0,
        'order_type'       => $type,
        'order_source'     => $self ? 'self' : 'qr',
        'items'            => wp_json_encode( $cart ),
        'subtotal'         => $checked['subtotal'],
        'tax_amount'       => $charges['vat'],
        'service_charge'   => $charges['sc'],
        'grand_total'      => $charges['grand'],
        'customer_name'    => $name,
        'customer_phone'   => $phone,
        'delivery_address' => $room ? 'Room ' . $room->room_number : ( $pickup_label !== '' ? $pickup_label : $addr ),
        'delivery_note'    => $note,
    ];
    $ready_min = isset( $ready_min ) ? (int) $ready_min : 0;
    add_filter( 'qrrs_order_placed_response', function ( $msg, $ctx ) use ( $ready_min ) {
        global $wpdb;
        ob_start(); // anything printed while building the reply must not reach the JSON
        if ( ! empty( $GLOBALS['qrrs_public_advance'] ) && ! empty( $ctx['track_code'] ) ) {
            qrrs_adv_save( $ctx['track_code'], $GLOBALS['qrrs_public_advance'] );
        }
        // What the success popup and the WhatsApp message show.
        $cart_items = json_decode( wp_unslash( (string) ( $_POST['items'] ?? '[]' ) ), true );
        $summary_items = [];
        foreach ( (array) $cart_items as $ci ) {
            $nm = (string) ( $ci['name'] ?? $ci['item_name'] ?? '' );
            if ( $nm === '' && ! empty( $ci['id'] ) ) {
                $nm = (string) $wpdb->get_var( $wpdb->prepare( "SELECT item_name FROM {$wpdb->prefix}qrrs_items WHERE id = %d", intval( $ci['id'] ) ) );
            }
            $summary_items[] = [ 'name' => $nm, 'qty' => intval( $ci['qty'] ?? 1 ) ];
        }
        $summary = [
            'items' => $summary_items,
            'total' => (float) ( $_POST['grand_total'] ?? 0 ),
            'type'  => (string) ( $_POST['order_type'] ?? '' ),
            'where' => (string) ( $_POST['delivery_address'] ?? '' ),
        ];
        $track_link = add_query_arg( 'code', $ctx['track_code'], home_url( '/track-order/' ) );
        $wa_sent    = false;
        $to         = preg_replace( '/[^0-9+]/', '', (string) ( $_POST['customer_phone'] ?? '' ) );
        if ( $to !== '' && function_exists( 'qrrs_svc_send_whatsapp' ) ) {
            $wa_text = "Your order has been placed successfully.\n"
                . "Token: " . $ctx['track_code'] . "\n"
                . "Track your order: " . $track_link;
            $sent    = qrrs_svc_send_whatsapp( intval( $_POST['restaurant_id'] ?? 0 ), $to, $wa_text );
            $wa_sent = ! empty( $sent[0] );
        }
        ob_end_clean();
        return [
            'message'    => $msg,
            'summary'    => $summary,
            'advance'    => [ 'paid' => (float) ( $GLOBALS['qrrs_public_advance']['amount'] ?? 0 ), 'required' => (float) ( $GLOBALS['qrrs_public_advance']['required'] ?? 0 ), 'due' => round( (float) ( $GLOBALS['qrrs_public_advance']['grand'] ?? 0 ) - (float) ( $GLOBALS['qrrs_public_advance']['amount'] ?? 0 ), 2 ) ],
            'wa_sent'    => $wa_sent,
            'track_code' => $ctx['track_code'],
            'track_url'  => add_query_arg( 'code', $ctx['track_code'], home_url( '/track-order/' ) ),
            'token_no'   => $ctx['token_no'] ?? '',
            'ready_in'   => $ready_min > 0 ? $ready_min : 0,
            'ready_at'   => $ready_min > 0 ? wp_date( 'h:i A', time() + $ready_min * 60 ) : '',
        ];
    }, 10, 2 );
    handle_qr_order_placement(); // sends the JSON response and exits
}
add_action( 'wp_ajax_qrrs_public_order', 'qrrs_ajax_public_order' );
add_action( 'wp_ajax_nopriv_qrrs_public_order', 'qrrs_ajax_public_order' );

/** The page for the shortcode [qrrs_online_order]. */
function qrrs_public_order_shortcode() {
    $token = isset( $_GET['t'] ) ? sanitize_text_field( wp_unslash( $_GET['t'] ) ) : '';
    $rest  = qrrs_public_restaurant_by_token( $token );
    if ( ! $rest ) {
        return '<div style="padding:30px; text-align:center; font-family:sans-serif;">This ordering link is not active.</div>';
    }
    $base = plugin_dir_url( __FILE__ ) . '../../assets/';
    // Version = file modified time, so browsers always load the newest script after an update
    $css_ver = (string) @filemtime( plugin_dir_path( __FILE__ ) . '../../assets/css/public-order.css' );
    $js_ver  = (string) @filemtime( plugin_dir_path( __FILE__ ) . '../../assets/js/public-order.js' );
    wp_enqueue_style( 'qrrs-public-order', $base . 'css/public-order.css', [], $css_ver ?: '1' );
    wp_enqueue_script( 'qrrs-public-order', $base . 'js/public-order.js', [], $js_ver ?: '1', true );
    wp_localize_script( 'qrrs-public-order', 'QRRS_PUB', [
        'ajax'  => admin_url( 'admin-ajax.php' ),
        'token' => $token,
    ] );
    ob_start(); ?>
    <div class="qpo" id="qpo">
        <div class="qpo-hero">
            <div class="qpo-hero-inner">
                <?php if ( ! empty( $rest->restaurant_logo ) ) : ?>
                <img src="<?php echo esc_url( $rest->restaurant_logo ); ?>" alt="<?php echo esc_attr( $rest->restaurant_name ); ?>" style="display:block; margin:0 auto 12px; max-height:90px; max-width:180px; object-fit:contain;">
                <?php endif; ?>
                <h1 id="qpo-name"><?php echo esc_html( $rest->restaurant_name ); ?></h1>
                <div id="qpo-status"></div>
            </div>
        </div>
        <div class="qpo-wrap">
            <div class="qpo-bar">
                <div class="qpo-services" id="qpo-services"></div>
                <div class="qpo-chips" id="qpo-chips"></div>
            </div>
            <div class="qpo-grid" id="qpo-grid"></div>
        </div>
        <div class="qpo-cartbar" id="qpo-cartbar" hidden>
            <div><span id="qpo-cartcount">0</span> items</div>
            <strong id="qpo-carttotal">৳0</strong>
            <button type="button" id="qpo-view-cart">View cart &amp; checkout</button>
        </div>
        <div class="qpo-modal" id="qpo-modal" hidden>
            <div class="qpo-sheet" id="qpo-sheet" role="dialog" aria-modal="true"></div>
        </div>
    </div>
    <?php
    return ob_get_clean();
}
add_shortcode( 'qrrs_online_order', 'qrrs_public_order_shortcode' );