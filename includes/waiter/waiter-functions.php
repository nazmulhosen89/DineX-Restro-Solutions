<?php
/** Adds the making cost column to order lines the first time it is needed. */
if ( ! function_exists( 'qrrs_order_items_ensure_making_cost' ) ) {
    function qrrs_order_items_ensure_making_cost() {
        static $done = false;
        if ( $done ) return;
        $done = true;
        global $wpdb;
        $t    = $wpdb->prefix . 'qrrs_order_items';
        $cols = (array) $wpdb->get_col( "SHOW COLUMNS FROM {$t}", 0 );
        if ( ! in_array( 'making_cost', $cols, true ) ) {
            $wpdb->query( "ALTER TABLE {$t} ADD COLUMN making_cost decimal(12,2) NOT NULL DEFAULT 0" );
        }
    }
}
/** Making cost of one sold line at today's rate: sum of the chosen size options. Fixed-rate outlets only. */
if ( ! function_exists( 'qrrs_order_line_making_cost' ) ) {
    function qrrs_order_line_making_cost( $item_id, $size_value_ids ) {
        qrrs_order_items_ensure_making_cost();
        global $wpdb;
        $rid = function_exists( 'qrrs_inventory_get_active_restaurant_id' ) ? intval( qrrs_inventory_get_active_restaurant_id() ) : 0;
        if ( ! $rid ) return 0;
        $mode = (string) $wpdb->get_var( $wpdb->prepare( "SELECT costing_mode FROM {$wpdb->prefix}qrrs_restaurants WHERE id = %d", $rid ) );
        if ( 'fixed' !== $mode ) return 0;
        $ids = array_filter( array_map( 'intval', explode( ',', (string) $size_value_ids ) ) );
        if ( empty( $ids ) ) return 0;
        $in  = implode( ',', $ids );
        $sum = (float) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(SUM(making_charge),0) FROM {$wpdb->prefix}qrrs_menu_option_values WHERE menu_item_id = %d AND id IN ({$in})", intval( $item_id ) ) );
        return round( $sum, 2 );
    }
}

if ( ! defined( 'ABSPATH' ) ) exit;

add_action( 'wp_ajax_qrrs_get_waiter_menu',        'qrrs_get_waiter_menu' );
add_action( 'wp_ajax_nopriv_qrrs_get_waiter_menu', 'qrrs_get_waiter_menu' );
function qrrs_get_waiter_menu() {
    global $wpdb;
    $res_id  = isset($_POST['restaurant_id']) ? intval($_POST['restaurant_id']) : 1;
    $columns = $wpdb->get_col("SHOW COLUMNS FROM {$wpdb->prefix}qrrs_items");

    $image_col    = "''";
    foreach (['image_url','item_image','image','photo','thumbnail'] as $col)
        if (in_array($col, $columns)) { $image_col = 'i.'.$col; break; }

    $cat_id_col   = in_array('category_id',  $columns) ? 'i.category_id'  : '0';
    $tax_free_col = in_array('is_tax_free',  $columns) ? 'i.is_tax_free'  : '0';
    $name_col     = in_array('item_name',    $columns) ? 'i.item_name'    : 'i.name';
    $variants_col = "''";
    foreach (['variants','variants_json'] as $col)
        if (in_array($col, $columns)) { $variants_col = 'i.'.$col; break; }

    $avail_where = '';
    if (in_array('is_available', $columns))   $avail_where = 'AND i.is_available = 1';
    elseif (in_array('status', $columns))     $avail_where = "AND i.status = 'available'";

    $categories = $wpdb->get_results($wpdb->prepare(
        "SELECT * FROM {$wpdb->prefix}qrrs_categories WHERE restaurant_id = %d ORDER BY id ASC", $res_id
    ));
    $items = $wpdb->get_results($wpdb->prepare("
        SELECT i.id, {$name_col} AS item_name, i.price,
               {$image_col}    AS image_url,
               {$cat_id_col}   AS category_id,
               {$tax_free_col} AS is_tax_free,
               {$variants_col} AS variants
        FROM {$wpdb->prefix}qrrs_items i
        WHERE i.restaurant_id = %d {$avail_where}
        ORDER BY {$cat_id_col} ASC, {$name_col} ASC
    ", $res_id));

    if ($wpdb->last_error) { wp_send_json_error('DB Error: '.$wpdb->last_error); return; }
    if ( function_exists( 'qrrs_best_offer_for_item' ) && $items ) {
        foreach ( $items as $it ) {
            $it->offer = qrrs_best_offer_for_item( $res_id, intval( $it->id ), floatval( $it->price ) );
            $it->variant_offers = function_exists( 'qrrs_variant_offers_for_item' ) ? qrrs_variant_offers_for_item( $res_id, intval( $it->id ) ) : [];
            $it->buyget = function_exists( 'qrrs_buyget_for_item' ) ? qrrs_buyget_for_item( $res_id, intval( $it->id ) ) : null;
            $it->offer_names = function_exists( 'qrrs_offer_names_for_item' ) ? qrrs_offer_names_for_item( $res_id, intval( $it->id ) ) : [];
        }
    }
    wp_send_json_success(['categories' => $categories ?: [], 'items' => $items ?: []]);
}


add_action('wp_ajax_qrrs_get_order_for_edit', 'qrrs_get_order_for_edit');
function qrrs_get_order_for_edit() {
    check_ajax_referer( 'qrrs_nonce_action', 'security' );
    if ( ! is_user_logged_in() ) wp_send_json_error( 'Please log in again.' );
    global $wpdb;
    $order_id = intval($_POST['order_id'] ?? 0);
    if (!$order_id) { wp_send_json_error('Missing order ID'); return; }
    $order_restaurant_id = $wpdb->get_var( $wpdb->prepare(
        "SELECT restaurant_id FROM {$wpdb->prefix}qrrs_orders WHERE id = %d",
        $order_id
    ) );
    if ( ! $order_restaurant_id || ! function_exists( 'qrrs_current_user_can_operate_restaurant' ) || ! qrrs_current_user_can_operate_restaurant( $order_restaurant_id ) ) {
        wp_send_json_error( 'You cannot edit this order.' );
    }
    if ( ! function_exists( 'qrrs_user_can_action_at_restaurant' ) || ! qrrs_user_can_action_at_restaurant( 'order.edit', $order_restaurant_id ) ) {
        wp_send_json_error( 'Your role cannot change orders.' );
    }

    $items = $wpdb->get_results($wpdb->prepare(
        "SELECT item_id as id, item_name as name, price, quantity as qty, variants_selected, size_value_ids,
                (SELECT mi.is_tax_free FROM {$wpdb->prefix}qrrs_items mi WHERE mi.id = item_id LIMIT 1) AS tax_free
         FROM {$wpdb->prefix}qrrs_order_items
         WHERE order_id = %d AND item_type != 'additional'",
        $order_id
    ));

    if ($wpdb->last_error) {
        $items = $wpdb->get_results($wpdb->prepare(
            "SELECT item_id as id, item_name as name, price, quantity as qty, variants_selected, '' as size_value_ids, 0 as tax_free
             FROM {$wpdb->prefix}qrrs_order_items WHERE order_id = %d", $order_id
        ));
    }

    $cart_format = [];
    foreach ($items as $item) {
        $vars = !empty($item->variants_selected)
            ? array_map('trim', explode(',', $item->variants_selected))
            : [];
        $size_ids = array_values(array_filter(array_map('intval', explode(',', (string) $item->size_value_ids))));
        // Same key format as the waiter cart uses when adding items: id|sizes|addons
        $key = $item->id . '|' . implode(',', $size_ids) . '|' . implode(',', $vars);
        $cart_format[] = [
            'key'      => $key,
            'id'       => intval($item->id),
            'name'     => $item->name,
            'price'    => floatval($item->price),
            'qty'      => intval($item->qty),
            'variants' => $vars,
            'size_ids' => $size_ids,
            'tax_free' => intval($item->tax_free),
        ];
    }
    wp_send_json_success($cart_format);
}


add_action('wp_ajax_qrrs_submit_waiter_order', 'qrrs_submit_waiter_order');
function qrrs_submit_waiter_order() {
    check_ajax_referer( 'qrrs_nonce_action', 'security' );
    if ( ! is_user_logged_in() ) wp_send_json_error( 'Please log in again.' );
    global $wpdb;

    $order_mode     = sanitize_text_field($_POST['order_mode']     ?? 'new');
    $order_id       = intval($_POST['order_id']                    ?? 0);
    $table_name     = sanitize_text_field($_POST['table_name']     ?? '');
    $restaurant_id  = intval($_POST['restaurant_id']               ?? 0);
    $subtotal       = floatval($_POST['subtotal']                  ?? 0);
    $tax_amount     = floatval($_POST['tax_amount']                ?? 0);
    $service_charge = floatval($_POST['service_charge']            ?? 0);
    $grand_total    = floatval($_POST['grand_total']               ?? 0);
    $items          = json_decode(wp_unslash($_POST['items'] ?? '[]'), true);

    if (empty($items) || !is_array($items)) { wp_send_json_error('Cart is empty!'); return; }
    if ( ! in_array( $order_mode, [ 'new', 'edit', 'add' ], true ) || ! $restaurant_id
        || ! function_exists( 'qrrs_current_user_can_operate_restaurant' )
        || ! qrrs_current_user_can_operate_restaurant( $restaurant_id ) ) {
        wp_send_json_error( 'You cannot create or change orders for this restaurant.' );
    }
    if ( $order_id > 0 ) {
        $existing_order_restaurant = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT restaurant_id FROM {$wpdb->prefix}qrrs_orders WHERE id = %d",
            $order_id
        ) );
        if ( ! $existing_order_restaurant || $existing_order_restaurant !== $restaurant_id ) {
            wp_send_json_error( 'This order does not belong to the selected restaurant.' );
        }
    }
    if ( is_user_logged_in() ) {
        $need = $order_id > 0 ? 'order.edit' : 'order.create';
        if ( ! function_exists( 'qrrs_user_can_action_at_restaurant' ) || ! qrrs_user_can_action_at_restaurant( $need, $restaurant_id ) ) {
            wp_send_json_error( $order_id > 0 ? 'Your role cannot change orders.' : 'Your role cannot take orders.' );
            return;
        }
    }

    if ( 'new' === $order_mode && function_exists( 'qrrs_online_services_for' ) ) {
        $waiter_services = qrrs_online_services_for( $restaurant_id );
        if ( empty( $waiter_services['dine_in'] ) ) {
            wp_send_json_error( 'Dine-in orders are turned off in Online & Delivery settings.' );
            return;
        }
    }

    // Server recalculates prices, sizes, add-ons, VAT and service charge (waiter orders are dine-in).
    $checked = qrrs_validate_order_items($restaurant_id, $items);
    if (is_string($checked)) { wp_send_json_error($checked); return; }
    $items = $checked['lines'];
    $charges = qrrs_compute_charges($restaurant_id, $checked['subtotal'], $checked['taxable'], 'dine_in');
    if (
        abs($subtotal - $checked['subtotal']) > 0.01 ||
        abs($tax_amount - $charges['vat']) > 0.01 ||
        abs($service_charge - $charges['sc']) > 0.01 ||
        abs($grand_total - $charges['grand']) > 0.01
    ) {
        wp_send_json_error('Prices have changed. Please refresh the page and try again.');
        return;
    }
    $subtotal       = $checked['subtotal'];
    $tax_amount     = $charges['vat'];
    $service_charge = $charges['sc'];
    $grand_total    = $charges['grand'];

    if ( strtolower( trim( $table_name ) ) === 'delivery' && function_exists( 'qrrs_can_use_feature' ) && ! qrrs_can_use_feature( 'delivery' ) ) {
        wp_send_json_error( 'Delivery orders are available in Pro only.' );
        return;
    }

 
    $wp_timezone = wp_timezone();
    $local_now   = new DateTime('now', $wp_timezone);
    $local_mysql_time = $local_now->format('Y-m-d H:i:s');

    if ($order_mode === 'new') {

        if (!$table_name || !$restaurant_id) { wp_send_json_error('Missing info.'); return; }

        $kitchen_settings = function_exists( 'qrrs_get_restaurant_kitchen_settings' )
            ? qrrs_get_restaurant_kitchen_settings( $restaurant_id )
            : [ 'mode' => 'active_kitchen' ];
        $initial_status = $kitchen_settings['mode'] === 'ready_food' ? 'ready' : 'pending';


        $wp_timezone     = wp_timezone(); 
        $local_datetime  = new DateTime('now', $wp_timezone);
        $exact_local_time = $local_datetime->format('Y-m-d H:i:s'); 

        $inserted = $wpdb->insert($wpdb->prefix.'qrrs_orders', [
            'restaurant_id'  => $restaurant_id,
            'table_name'     => $table_name,
            'total_amount'   => $subtotal,
            'tax_amount'     => $tax_amount,
            'service_charge' => $service_charge,
            'grand_total'    => $grand_total,
            'order_status'   => $initial_status,
            'ready_at'       => $initial_status === 'ready' ? $exact_local_time : null,
            'payment_status' => 'unpaid',
            'created_at'     => $exact_local_time,             
            'waiter_id'      => get_current_user_id(),
        ]);
        if ($inserted === false) { wp_send_json_error('DB error: '.$wpdb->last_error); return; }
        $order_id = $wpdb->insert_id;

        foreach ($items as $item) {
            $wpdb->insert($wpdb->prefix.'qrrs_order_items', [
                'order_id'          => $order_id,
                'item_id'           => intval($item['id']),
                'item_name'         => sanitize_text_field($item['name']),
                'price'             => function_exists( 'qrrs_offer_price_for_order_item' ) ? qrrs_offer_price_for_order_item( $order_id, intval( $item['id'] ?? 0 ), floatval( $item['price'] ), $item['size_value_ids'] ?? '', intval( $item['qty'] ?? 1 ) ) : floatval( $item['price'] ),
                'making_cost'        => qrrs_order_line_making_cost( intval($item['id']), $item['size_value_ids'] ?? '' ),
                 'quantity'          => intval($item['qty']),
                'variants_selected' => sanitize_text_field($item['variants_selected'] ?? ''),
                'size_value_ids'    => sanitize_text_field($item['size_value_ids'] ?? ''),
                'size_name'         => sanitize_text_field($item['size_name'] ?? ''),
                'item_status'       => $initial_status === 'ready' ? 'ready' : 'pending',
                'item_type'         => 'original',
                'restaurant_id'     => $restaurant_id,
            ]);
        }

    } elseif ($order_mode === 'edit' && $order_id > 0) {

        $wpdb->update($wpdb->prefix.'qrrs_orders', [
            'total_amount'   => $subtotal,
            'tax_amount'     => $tax_amount,
            'service_charge' => $service_charge,
            'grand_total'    => $grand_total,
        ], ['id' => $order_id]);

        $wpdb->query($wpdb->prepare(
            "DELETE FROM {$wpdb->prefix}qrrs_order_items WHERE order_id = %d AND (item_type = 'original' OR item_type IS NULL OR item_type = '')",
            $order_id
        ));

        foreach ($items as $item) {
            $wpdb->insert($wpdb->prefix.'qrrs_order_items', [
                'order_id'          => $order_id,
                'item_id'           => intval($item['id']),
                'item_name'         => sanitize_text_field($item['name']),
                'price'             => function_exists( 'qrrs_offer_price_for_order_item' ) ? qrrs_offer_price_for_order_item( $order_id, intval( $item['id'] ?? 0 ), floatval( $item['price'] ), $item['size_value_ids'] ?? '', intval( $item['qty'] ?? 1 ) ) : floatval( $item['price'] ),
                'making_cost'        => qrrs_order_line_making_cost( intval($item['id']), $item['size_value_ids'] ?? '' ),
                 'quantity'          => intval($item['qty']),
                'variants_selected' => sanitize_text_field($item['variants_selected'] ?? ''),
                'size_value_ids'    => sanitize_text_field($item['size_value_ids'] ?? ''),
                'size_name'         => sanitize_text_field($item['size_name'] ?? ''),
                'item_status'       => 'pending',
                'item_type'         => 'original',
                'restaurant_id'     => $restaurant_id,
            ]);
        }

        $new_subtotal = floatval($wpdb->get_var($wpdb->prepare(
            "SELECT SUM(price * quantity) FROM {$wpdb->prefix}qrrs_order_items WHERE order_id = %d",
            $order_id
        )));
        $order_charges = $wpdb->get_row($wpdb->prepare(
            "SELECT tax_amount, service_charge FROM {$wpdb->prefix}qrrs_orders WHERE id = %d",
            $order_id
        ));
        $new_grand = $new_subtotal + (float)$order_charges->tax_amount + (float)$order_charges->service_charge;
        $wpdb->update($wpdb->prefix.'qrrs_orders',
            ['total_amount' => $new_subtotal, 'grand_total' => $new_grand],
            ['id' => $order_id]
        );

    } elseif ($order_mode === 'add' && $order_id > 0) {

        foreach ($items as $item) {
            $item_id  = intval($item['id']);
            $qty      = intval($item['qty']);
            $variants = sanitize_text_field($item['variants_selected'] ?? '');

            $existing_item = $wpdb->get_row($wpdb->prepare(
                "SELECT id, quantity FROM {$wpdb->prefix}qrrs_order_items
                 WHERE order_id = %d AND item_id = %d AND item_type = 'additional' AND variants_selected = %s AND size_value_ids = %s",
                $order_id, $item_id, $variants, sanitize_text_field($item['size_value_ids'] ?? '')
            ));

            if ($existing_item) {
                $wpdb->update(
                    $wpdb->prefix.'qrrs_order_items',
                    ['quantity' => $existing_item->quantity + $qty],
                    ['id' => $existing_item->id]
                );
            } else {
                $wpdb->insert($wpdb->prefix.'qrrs_order_items', [
                    'order_id'          => $order_id,
                    'item_id'           => $item_id,
                    'item_name'         => sanitize_text_field($item['name']),
                    'price'             => function_exists( 'qrrs_offer_price_for_order_item' ) ? qrrs_offer_price_for_order_item( $order_id, intval( $item['id'] ?? 0 ), floatval( $item['price'] ), $item['size_value_ids'] ?? '', intval( $item['qty'] ?? 1 ) ) : floatval( $item['price'] ),
                    'making_cost'       => qrrs_order_line_making_cost( intval( $item_id ), $item['size_value_ids'] ?? '' ),
                    'quantity'          => $qty,
                    'variants_selected' => $variants,
                    'size_value_ids'    => sanitize_text_field($item['size_value_ids'] ?? ''),
                    'size_name'         => sanitize_text_field($item['size_name'] ?? ''),
                    'item_status'       => 'pending',
                    'item_type'         => 'additional',
                    'restaurant_id'     => $restaurant_id,
                ]);
            }
        }

        $new_subtotal = floatval($wpdb->get_var($wpdb->prepare(
            "SELECT SUM(price * quantity) FROM {$wpdb->prefix}qrrs_order_items WHERE order_id = %d",
            $order_id
        )));

        $order_charges = $wpdb->get_row($wpdb->prepare(
            "SELECT tax_amount, service_charge FROM {$wpdb->prefix}qrrs_orders WHERE id = %d",
            $order_id
        ));

        $new_tax   = (float)$order_charges->tax_amount   + $tax_amount;   
        $new_sc    = (float)$order_charges->service_charge + $service_charge;
        $new_grand = $new_subtotal + $new_tax + $new_sc;

        $wpdb->update(
            $wpdb->prefix.'qrrs_orders',
            [
                'total_amount'   => $new_subtotal,
                'tax_amount'     => $new_tax,
                'service_charge' => $new_sc,
                'grand_total'    => $new_grand,
            ],
            ['id' => $order_id],
            ['%f', '%f', '%f', '%f'],
            ['%d']
        );
    }

    // Optional customer details. Saved to the order and CRM only when a valid mobile number is given.
    $wc_name  = sanitize_text_field(wp_unslash($_POST['customer_name'] ?? ''));
    $wc_phone = function_exists('qrrs_normalize_phone') ? qrrs_normalize_phone(sanitize_text_field(wp_unslash($_POST['customer_phone'] ?? ''))) : '';
    if ($order_id > 0 && preg_match('/^01[3-9]\d{8}$/', $wc_phone)) {
        $oc_t = $wpdb->prefix . 'qrrs_order_customers';
        $existing = $wpdb->get_row($wpdb->prepare("SELECT id, delivery_address FROM $oc_t WHERE order_id = %d", $order_id));
        // Never overwrite a delivery customer's address
        if (!$existing || '' === trim((string) $existing->delivery_address)) {
            if ($existing) { $wpdb->delete($oc_t, ['order_id' => $order_id]); }
            $name = $wc_name !== '' ? $wc_name : 'Walk-in';
            $wpdb->insert($oc_t, [
                'order_id' => $order_id, 'restaurant_id' => $restaurant_id,
                'customer_name' => $name, 'customer_phone' => $wc_phone,
                'delivery_address' => '', 'delivery_note' => '',
                'created_at' => current_time('mysql'),
            ]);
            if (function_exists('qrrs_crm_upsert')) {
                qrrs_crm_upsert($restaurant_id, $name, $wc_phone, '');
            }
        }
    }

    if ( function_exists( 'qrrs_audit' ) && in_array( $order_mode, [ 'add', 'edit' ], true ) ) {
        $names = [];
        foreach ( (array) $items as $it ) {
            $names[] = ( $it['name'] ?? '' ) . ' x' . intval( $it['qty'] ?? 0 );
        }
        qrrs_audit( 'order_items_' . $order_mode, 'order', $order_id, [
            'lines' => count( (array) $items ),
            'total' => $grand_total,
            'items' => mb_substr( implode( ', ', $names ), 0, 300 ),
        ], $restaurant_id );
    }
    wp_send_json_success(['order_id' => $order_id, 'message' => 'Success!']);
}


add_action('wp_ajax_qrrs_update_order_status', 'handle_waiter_status_update');
function handle_waiter_status_update() {
    check_ajax_referer( 'qrrs_nonce_action', 'security' );
    if ( ! is_user_logged_in() ) wp_send_json_error( 'Please log in again.' );
    global $wpdb;

    $order_id = intval($_POST['order_id'] ?? 0);
    $status   = sanitize_text_field($_POST['status'] ?? '');
    $allowed_statuses = [ 'pending', 'processing', 'ready', 'served', 'billing', 'completed', 'cancelled' ];
    if (!$order_id || ! in_array( $status, $allowed_statuses, true )) { wp_send_json_error('Invalid order update.'); return; }
    $order = $wpdb->get_row( $wpdb->prepare(
        "SELECT restaurant_id FROM {$wpdb->prefix}qrrs_orders WHERE id = %d",
        $order_id
    ) );
    if ( ! $order || ! function_exists( 'qrrs_current_user_can_operate_restaurant' ) || ! qrrs_current_user_can_operate_restaurant( $order->restaurant_id ) ) {
        wp_send_json_error( 'You cannot update this restaurant order.' );
    }
    $status_action = 'cancelled' === $status ? 'order.cancel' : 'order.status';
    if ( ! function_exists( 'qrrs_user_can_action_at_restaurant' ) || ! qrrs_user_can_action_at_restaurant( $status_action, $order->restaurant_id ) ) {
        wp_send_json_error( 'Your role cannot change order status.' ); return;
    }

    $update = ['order_status' => $status];

    if ($status === 'paid' || $status === 'completed') {
        $update['payment_status'] = 'paid';
        $update['order_status']   = 'completed';
    }

    $updated = $wpdb->update($wpdb->prefix.'qrrs_orders', $update, ['id' => $order_id]);
    if ($updated !== false) {
        do_action( 'qrrs_order_status_changed', $order_id, $status );
        if ( function_exists( 'qrrs_audit' ) ) {
            $rid_s = (int) $wpdb->get_var( $wpdb->prepare( "SELECT restaurant_id FROM {$wpdb->prefix}qrrs_orders WHERE id = %d", $order_id ) );
            qrrs_audit( 'order_status_changed', 'order', $order_id, [ 'status' => $status, 'source' => 'waiter' ], $rid_s );
        }
        wp_send_json_success('Status updated to '.$status);
    }
    else wp_send_json_error('Update failed: '.$wpdb->last_error);
}


add_action('wp_loaded', 'qrrs_maybe_add_item_type_column');
function qrrs_maybe_add_item_type_column() {
    global $wpdb;
    $table   = $wpdb->prefix.'qrrs_order_items';
    $columns = $wpdb->get_col("SHOW COLUMNS FROM $table");
    if (!in_array('item_type', $columns)) {
        $wpdb->query("ALTER TABLE $table ADD COLUMN item_type VARCHAR(20) DEFAULT 'original' AFTER item_status");
    }
}


add_action('wp_ajax_qrrs_waiter_poll', 'qrrs_waiter_poll');
function qrrs_waiter_poll() {
    check_ajax_referer( 'qrrs_nonce_action', 'security' );
    if ( ! is_user_logged_in() ) wp_send_json_error( 'Please log in again.' );
    global $wpdb;
    $res_id    = intval($_POST['res_id']    ?? 0);
    $waiter_id = get_current_user_id();
    if ( ! $res_id || ! function_exists( 'qrrs_user_can_use_restaurant' ) || ! qrrs_user_can_use_restaurant( $res_id ) ) { wp_send_json_error('You cannot access this restaurant.'); return; }

    $wp_timezone = wp_timezone();
    $local_now   = new DateTime('now', $wp_timezone);
    $local_start = $local_now->format('Y-m-d 00:00:00');
    $local_end   = $local_now->format('Y-m-d 23:59:59');

    $ready_count = intval($wpdb->get_var($wpdb->prepare(
        "SELECT COUNT(*) FROM {$wpdb->prefix}qrrs_orders
         WHERE restaurant_id = %d AND order_status = 'ready'
           AND waiter_id = %d AND created_at BETWEEN %s AND %s",
        $res_id, $waiter_id, $local_start, $local_end
    )));

    $qr_count = intval($wpdb->get_var($wpdb->prepare(
        "SELECT COUNT(*) FROM {$wpdb->prefix}qrrs_orders
         WHERE restaurant_id = %d AND waiter_id = 0
           AND order_status NOT IN ('completed','cancelled','billing')
           AND created_at BETWEEN %s AND %s",
        $res_id, $local_start, $local_end
    )));

    wp_send_json_success([
        'ready_count' => $ready_count,
        'qr_count'    => $qr_count,
    ]);
}


add_action('wp_ajax_qrrs_get_all_order_items', 'qrrs_get_all_order_items');
function qrrs_get_all_order_items() {
    check_ajax_referer( 'qrrs_nonce_action', 'security' );
    if ( ! is_user_logged_in() ) wp_send_json_error( 'Please log in again.' );
    global $wpdb;
    $order_id = intval($_POST['order_id'] ?? 0);
    if (!$order_id) { wp_send_json_error('Missing order ID'); return; }

    $order_restaurant_id = $wpdb->get_var( $wpdb->prepare(
        "SELECT restaurant_id FROM {$wpdb->prefix}qrrs_orders WHERE id = %d",
        $order_id
    ) );
    if ( ! $order_restaurant_id || ! function_exists( 'qrrs_current_user_can_operate_restaurant' ) || ! qrrs_current_user_can_operate_restaurant( $order_restaurant_id ) ) {
        wp_send_json_error( 'You cannot view this order.' );
    }

    $items = $wpdb->get_results($wpdb->prepare(
        "SELECT item_name as name, price, quantity as qty, item_type, variants_selected
         FROM {$wpdb->prefix}qrrs_order_items
         WHERE order_id = %d ORDER BY id ASC",
        $order_id
    ));
    wp_send_json_success($items ?: []);
}


add_action('wp_ajax_qrrs_claim_qr_order', 'handle_qrrs_claim_qr_order');
function handle_qrrs_claim_qr_order() {
    check_ajax_referer('qrrs_nonce_action', 'security');

    if (!isset($_POST['order_id'])) {
        wp_send_json_error('Invalid Order ID');
        return;
    }

    global $wpdb;
    $order_id  = intval($_POST['order_id']);
    $waiter_id = get_current_user_id();
    $order = $wpdb->get_row( $wpdb->prepare(
        "SELECT restaurant_id, waiter_id FROM {$wpdb->prefix}qrrs_orders WHERE id = %d",
        $order_id
    ) );
    if ( ! $order || intval( $order->waiter_id ) !== 0 || ! function_exists( 'qrrs_current_user_can_operate_restaurant' ) || ! qrrs_current_user_can_operate_restaurant( $order->restaurant_id ) ) {
        wp_send_json_error( 'You cannot claim this order.' );
    }

    $updated = $wpdb->update(
        $wpdb->prefix . 'qrrs_orders',
        array('waiter_id' => $waiter_id),
        array(
            'id' => $order_id, 
            'waiter_id' => 0 
        )
    );

    if ($updated !== false) {
        wp_send_json_success('Ownership updated.');
    } else {
        wp_send_json_error('Database update failed.');
    }
}