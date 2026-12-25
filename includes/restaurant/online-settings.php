<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Online & Delivery settings (admin only).
 *  - Services: dine-in, take-away, delivery, room service, self-service
 *  - Online ordering on/off, OTP mode and private order token
 *  - Business hours per weekday (Asia/Dhaka)
 *  - Delivery areas with charge and minimum order (inline edit matching prototype)
 */

$od_css_rel = 'assets/css/online-delivery-pro.css';
if ( defined( 'QRRS_PLUGIN_DIR' ) && defined( 'QRRS_PLUGIN_URL' ) && file_exists( QRRS_PLUGIN_DIR . $od_css_rel ) ) {
    wp_enqueue_style(
        'qrrs-online-delivery-pro',
        QRRS_PLUGIN_URL . $od_css_rel,
        [],
        filemtime( QRRS_PLUGIN_DIR . $od_css_rel )
    );
}

function qrrs_online_services() {
    return [
        'dine_in'      => 'Dine-in',
        'take_out'     => 'Take-away',
        'delivery'     => 'Delivery',
        'room_service' => 'Room service',
        'self_service' => 'Self-service (pay at counter)',
    ];
}

function qrrs_online_service_meta() {
    return [
        'dine_in'      => [ 'desc' => 'Waiter or QR at the table', 'icon' => 'restaurant' ],
        'take_out'     => [ 'desc' => 'Customer collects the order', 'icon' => 'takeout_dining' ],
        'delivery'     => [ 'desc' => 'Delivered to a listed area', 'icon' => 'delivery_dining' ],
        'room_service' => [ 'desc' => 'Guests order to their room', 'icon' => 'room_service' ],
        'self_service' => [ 'desc' => 'Order by QR, pay at counter', 'icon' => 'qr_code_2' ],
    ];
}

function qrrs_online_day_names() {
    return [
        0 => 'Sunday',
        1 => 'Monday',
        2 => 'Tuesday',
        3 => 'Wednesday',
        4 => 'Thursday',
        5 => 'Friday',
        6 => 'Saturday',
    ];
}

/** Active services of a restaurant, e.g. [ 'dine_in' => true, ... ]. Defaults: dine-in and take-away on. */
function qrrs_online_services_for( $restaurant_id ) {
    global $wpdb;
    $json  = $wpdb->get_var( $wpdb->prepare( "SELECT services_json FROM {$wpdb->prefix}qrrs_restaurants WHERE id = %d", intval( $restaurant_id ) ) );
    $saved = $json ? (array) json_decode( $json, true ) : [];
    $out   = [];
    foreach ( qrrs_online_services() as $key => $label ) {
        $out[ $key ] = array_key_exists( $key, $saved ) ? (bool) $saved[ $key ] : in_array( $key, [ 'dine_in', 'take_out' ], true );
    }
    return $out;
}

/** Pickup points table (cloud kitchen). Created the first time it is needed. */
if ( ! function_exists( 'qrrs_pickup_ensure_table' ) ) {
    function qrrs_pickup_ensure_table() {
        static $done = false;
        if ( $done ) return;
        $done = true;
        global $wpdb;
        $t       = $wpdb->prefix . 'qrrs_pickup_points';
        $charset = $wpdb->get_charset_collate();
        $wpdb->query( "CREATE TABLE IF NOT EXISTS {$t} (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            restaurant_id bigint(20) NOT NULL,
            point_name varchar(150) NOT NULL,
            address varchar(255) NOT NULL DEFAULT '',
            status varchar(20) NOT NULL DEFAULT 'active',
            PRIMARY KEY (id),
            KEY restaurant_id (restaurant_id)
        ) {$charset};" );
    }
}

/** Pickup points are for cloud kitchen outlets only. */
if ( ! function_exists( 'qrrs_pickup_is_cloud' ) ) {
    function qrrs_pickup_is_cloud( $rid ) {
        global $wpdb;
        return 'cloud_kitchen' === (string) $wpdb->get_var( $wpdb->prepare( "SELECT outlet_type FROM {$wpdb->prefix}qrrs_restaurants WHERE id = %d", intval( $rid ) ) );
    }
}

/** Saves the form. Returns a message key. */
function qrrs_online_save( $restaurant_id ) {
    global $wpdb;
    if ( ! is_user_logged_in() || ! qrrs_user_can_use_restaurant( $restaurant_id )
        || ! qrrs_user_can_action_at_restaurant( 'settings.online.manage', $restaurant_id ) ) {
        return 'online_no_permission';
    }
    if ( function_exists( 'qrrs_audit' ) && empty( $_POST['online_action'] ) ) {
        qrrs_audit( 'online_settings_saved', 'restaurant', intval( $restaurant_id ), [], intval( $restaurant_id ) );
    }
    $r_t    = $wpdb->prefix . 'qrrs_restaurants';
    $h_t    = $wpdb->prefix . 'qrrs_business_hours';
    $a_t    = $wpdb->prefix . 'qrrs_delivery_areas';
    $p_t    = $wpdb->prefix . 'qrrs_pickup_points';
    qrrs_pickup_ensure_table();
    $rid    = intval( $restaurant_id );
    $action = sanitize_key( $_POST['online_action'] ?? '' );

    if ( ! isset( $_POST['online_nonce'] ) || ! wp_verify_nonce( $_POST['online_nonce'], 'qrrs_online_save' ) ) {
        return 'online_security_failed';
    }

    if ( 'settings' === $action ) {
        $services = [];
        foreach ( qrrs_online_services() as $key => $label ) {
            $services[ $key ] = ! empty( $_POST['service'][ $key ] ) ? 1 : 0;
        }
        $online = ! empty( $_POST['online_enabled'] ) ? 1 : 0;
        if ( function_exists( 'qrrs_otp_save_mode' ) ) {
            qrrs_otp_save_mode( $rid, sanitize_key( $_POST['otp_mode'] ?? 'off' ) );
        }
        $row   = $wpdb->get_row( $wpdb->prepare( "SELECT online_token FROM $r_t WHERE id = %d", $rid ) );
        $token = $row ? $row->online_token : '';
        if ( $online && '' === $token ) {
            $token = wp_generate_password( 32, false, false );
        }
        $wpdb->update(
            $r_t,
            [
                'services_json'  => wp_json_encode( $services ),
                'online_enabled' => $online,
                'online_token'   => $token,
            ],
            [ 'id' => $rid ]
        );

        foreach ( qrrs_online_day_names() as $dow => $name ) {
            $closed = ! empty( $_POST['closed'][ $dow ] ) ? 1 : 0;
            $open   = preg_match( '/^\d{2}:\d{2}$/', $_POST['open'][ $dow ] ?? '' ) ? $_POST['open'][ $dow ] . ':00' : null;
            $close  = preg_match( '/^\d{2}:\d{2}$/', $_POST['close'][ $dow ] ?? '' ) ? $_POST['close'][ $dow ] . ':00' : null;
            if ( ! $closed && ( ! $open || ! $close ) ) {
                return 'hours_required';
            }
            $wpdb->query( $wpdb->prepare(
                "INSERT INTO $h_t (restaurant_id, day_of_week, open_time, close_time, is_closed) VALUES (%d, %d, %s, %s, %d)
                 ON DUPLICATE KEY UPDATE open_time = VALUES(open_time), close_time = VALUES(close_time), is_closed = VALUES(is_closed)",
                $rid,
                $dow,
                $open,
                $close,
                $closed
            ) );
        }
        return 'settings_saved';
    }

    if ( 'delete_pickup' === $action ) {
        if ( ! qrrs_pickup_is_cloud( $rid ) ) return 'pickup_not_allowed';
        $pid = intval( $_POST['pickup_id'] ?? 0 );
        $wpdb->delete( $p_t, [ 'id' => $pid, 'restaurant_id' => $rid ] );
        return 'pickup_deleted';
    }

    if ( 'add_pickup' === $action ) {
        if ( ! qrrs_pickup_is_cloud( $rid ) ) return 'pickup_not_allowed';
        $pname = sanitize_text_field( wp_unslash( $_POST['point_name'] ?? '' ) );
        $paddr = sanitize_textarea_field( wp_unslash( $_POST['point_address'] ?? '' ) );
        if ( '' === trim( $pname ) ) return 'pickup_name_required';
        $wpdb->insert( $p_t, [ 'restaurant_id' => $rid, 'point_name' => $pname, 'address' => $paddr, 'status' => 'active' ] );
        return 'pickup_saved';
    }

    if ( 'update_pickup' === $action ) {
        if ( ! qrrs_pickup_is_cloud( $rid ) ) return 'pickup_not_allowed';
        $pid   = intval( $_POST['pickup_id'] ?? 0 );
        $pname = sanitize_text_field( wp_unslash( $_POST['point_name'] ?? '' ) );
        $paddr = sanitize_textarea_field( wp_unslash( $_POST['point_address'] ?? '' ) );
        $pst   = ( 'inactive' === ( $_POST['status'] ?? '' ) ) ? 'inactive' : 'active';
        if ( '' === trim( $pname ) ) return 'pickup_name_required';
        $wpdb->update( $p_t, [ 'point_name' => $pname, 'address' => $paddr, 'status' => $pst ], [ 'id' => $pid, 'restaurant_id' => $rid ] );
        return 'pickup_saved';
    }

    if ( 'add_area' === $action ) {
        $name   = sanitize_text_field( wp_unslash( $_POST['area_name'] ?? '' ) );
        $charge = floatval( $_POST['charge'] ?? -1 );
        $min    = floatval( $_POST['min_order'] ?? 0 );
        if ( '' === trim( $name ) ) return 'area_name_required';
        if ( $charge < 0 || $min < 0 ) return 'area_value_invalid';
        $wpdb->insert(
            $a_t,
            [
                'restaurant_id' => $rid,
                'area_name'     => $name,
                'charge'        => round( $charge, 2 ),
                'min_order'     => round( $min, 2 ),
                'status'        => 'active',
            ]
        );
        return 'area_saved';
    }

    if ( 'update_area' === $action ) {
        $aid    = intval( $_POST['area_id'] ?? 0 );
        $charge = floatval( $_POST['charge'] ?? -1 );
        $min    = floatval( $_POST['min_order'] ?? 0 );
        $status = ( isset( $_POST['status'] ) && 'inactive' === $_POST['status'] ) ? 'inactive' : 'active';
        if ( $charge < 0 || $min < 0 ) return 'area_value_invalid';
        $wpdb->update(
            $a_t,
            [
                'charge'    => round( $charge, 2 ),
                'min_order' => round( $min, 2 ),
                'status'    => $status,
            ],
            [ 'id' => $aid, 'restaurant_id' => $rid ]
        );
        return 'area_saved';
    }

    if ( 'regen_token' === $action ) {
        $wpdb->update(
            $r_t,
            [ 'online_token' => wp_generate_password( 32, false, false ) ],
            [ 'id' => $rid ]
        );
        return 'token_changed';
    }

    return 'error';
}

function qrrs_online_render( $restaurant_id, $is_admin ) {
    global $wpdb;
    if ( ! $is_admin ) {
        echo '<div class="qrrs-od-wrap is-light-theme"><div class="qrrs-od-empty">Only admins can change online and delivery settings.</div></div>';
        return;
    }
    $rid = intval( $restaurant_id );
    if ( ! $rid ) {
        echo '<div class="qrrs-od-wrap is-light-theme"><div class="qrrs-od-empty">Select a restaurant first.</div></div>';
        return;
    }

    $msg = '';
    if ( isset( $_POST['online_action'] ) ) {
        $msg = qrrs_online_save( $rid );
    }

    $texts = [
        'settings_saved'       => [ 'ok',  'Settings saved.' ],
        'hours_required'       => [ 'err', 'Set opening and closing time for every open day, or tick "Closed".' ],
        'area_saved'           => [ 'ok',  'Delivery area saved.' ],
        'pickup_saved'         => [ 'ok',  'Pickup point saved.' ],
        'pickup_deleted'       => [ 'ok',  'Pickup point deleted.' ],
        'online_no_permission'  => [ 'err', 'Your role cannot change online and delivery settings.' ],
        'online_security_failed' => [ 'err', 'Security check failed. Please refresh the page and try again.' ],
        'pickup_name_required' => [ 'err', 'Pickup point name is required.' ],
        'pickup_not_allowed'   => [ 'err', 'Pickup points are only for cloud kitchen outlets.' ],
        'area_name_required'   => [ 'err', 'Area name is required.' ],
        'area_value_invalid'   => [ 'err', 'Charge and minimum order must be 0 or more.' ],
        'token_changed'        => [ 'ok',  'New link created. The old link and QR code will stop working.' ],
        'room_saved'           => [ 'ok',  'Room saved.' ],
        'room_regenerated'     => [ 'ok',  'New QR created for this room. The old QR will stop working.' ],
        'room_exists'          => [ 'err', 'This room number already exists.' ],
        'room_number_required' => [ 'err', 'Enter a room number.' ],
        'error'                => [ 'err', 'Something went wrong. Please try again.' ],
    ];

    $r        = $wpdb->get_row( $wpdb->prepare( "SELECT restaurant_name, online_enabled, online_token FROM {$wpdb->prefix}qrrs_restaurants WHERE id = %d", $rid ) );
    $res_name = ( $r && ! empty( $r->restaurant_name ) ) ? wp_unslash( $r->restaurant_name ) : 'Current Outlet';
    $services = qrrs_online_services_for( $rid );
    $svc_meta = qrrs_online_service_meta();
    $hours    = [];
    foreach ( $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}qrrs_business_hours WHERE restaurant_id = %d", $rid ) ) as $h ) {
        $hours[ intval( $h->day_of_week ) ] = $h;
    }
    $areas    = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}qrrs_delivery_areas WHERE restaurant_id = %d ORDER BY area_name ASC", $rid ) );
    $areas    = is_array( $areas ) ? $areas : [];
    $base     = add_query_arg( [ 'tab' => 'settings', 'set' => 'online' ], home_url( '/restaurant-dashboard/' ) );
    $otp_mode = function_exists( 'qrrs_otp_mode' ) ? qrrs_otp_mode( $rid ) : 'off';

    $active_svc_count  = count( array_filter( $services ) );
    $active_area_count = 0;
    foreach ( $areas as $a ) {
        if ( 'active' === ( $a->status ?? 'active' ) ) $active_area_count++;
    }

    $dt_now     = new DateTime( 'now', new DateTimeZone( 'Asia/Dhaka' ) );
    $dhaka_time = $dt_now->format( 'H:i' );
    $today_dow  = intval( $dt_now->format( 'w' ) );
    $today_hour = $hours[ $today_dow ] ?? null;
    $today_text = ( $today_hour && (int) $today_hour->is_closed === 1 )
        ? 'Closed today'
        : 'Open ' . ( ( $today_hour && $today_hour->open_time ) ? substr( $today_hour->open_time, 0, 5 ) : '10:00' ) . ' – ' . ( ( $today_hour && $today_hour->close_time ) ? substr( $today_hour->close_time, 0, 5 ) : '22:00' );
    $is_online  = ( $r && (int) $r->online_enabled === 1 );
    ?>

    <script src="<?php echo esc_url( QRRS_URL . 'assets/vendor/qrcodejs/qrcode.min.js' ); ?>"></script>
    <div class="qrrs-od-wrap is-light-theme" id="qrrs-online-delivery-app">
        <?php if ( $msg && isset( $texts[ $msg ] ) ) :
            [ $k, $t ] = $texts[ $msg ]; ?>
            <div class="qrrs-od-alert <?php echo 'ok' === $k ? 'qrrs-od-alert--ok' : 'qrrs-od-alert--err'; ?>">
                <?php echo esc_html( $t ); ?>
            </div>
        <?php endif; ?>

        <!-- Hero Banner -->
        <div class="qrrs-od-hero">
            <div>
                <span class="qrrs-od-live"><i></i> Live · <span id="qrrs-od-clock"><?php echo esc_html( $dhaka_time ); ?></span> Dhaka time</span>
                <h2>Online &amp; Delivery</h2>
                <p>Choose how customers order from <strong><?php echo esc_html( $res_name ); ?></strong>, when you take orders and where you deliver.</p>
            </div>
            <div class="qrrs-od-hero-badge <?php echo $is_online ? '' : 'is-paused'; ?>">
                <?php echo $is_online ? 'Accepting orders' : 'Orders paused'; ?>
            </div>
        </div>

        <!-- Summary Cards -->
        <section class="qrrs-od-summary" aria-label="Status summary">
            <div class="qrrs-od-sum">
                <div class="qrrs-od-sum-dot"><span class="material-icons-outlined">public</span></div>
                <div>
                    <b><?php echo $is_online ? 'Online ordering on' : 'Online ordering off'; ?></b>
                    <span><?php echo $is_online ? 'Accepting orders now' : 'Order link paused'; ?></span>
                </div>
            </div>
            <div class="qrrs-od-sum">
                <div class="qrrs-od-sum-dot"><span class="material-icons-outlined">schedule</span></div>
                <div>
                    <b><?php echo esc_html( $today_text ); ?></b>
                    <span>Today's online hours</span>
                </div>
            </div>
            <div class="qrrs-od-sum">
                <div class="qrrs-od-sum-dot"><span class="material-icons-outlined">moped</span></div>
                <div>
                    <b><?php echo intval( count( $areas ) ); ?> delivery areas</b>
                    <span><?php echo intval( $active_area_count ); ?> active</span>
                </div>
            </div>
        </section>

        <!-- Main Settings Form -->
        <form method="post" action="<?php echo esc_url( $base ); ?>" id="qrrs-od-settings-form">
            <?php wp_nonce_field( 'qrrs_online_save', 'online_nonce' ); ?>
            <input type="hidden" name="online_action" value="settings">

            <div class="qrrs-od-layout">
                <!-- Services -->
                <section class="qrrs-od-panel qrrs-od-span2">
                    <div class="qrrs-od-panel-head">
                        <div>
                            <h3>Services</h3>
                            <p>Turn on the ways you serve customers. Off services are hidden from the POS and the public page.</p>
                        </div>
                        <span class="qrrs-od-pill qrrs-od-pill--neutral" id="qrrs-od-svc-count"><?php echo intval( $active_svc_count ); ?> active</span>
                    </div>

                    <div class="qrrs-od-services">
                        <?php foreach ( qrrs_online_services() as $key => $label ) :
                            $on   = ! empty( $services[ $key ] );
                            $meta = $svc_meta[ $key ] ?? [ 'desc' => '', 'icon' => 'tune' ];
                            ?>
                            <label class="qrrs-od-svc <?php echo $on ? 'is-on' : ''; ?>">
                                <span class="qrrs-od-svc-left">
                                    <span class="qrrs-od-svc-ico"><span class="material-icons-outlined"><?php echo esc_html( $meta['icon'] ); ?></span></span>
                                    <span>
                                        <b><?php echo esc_html( ( 'take_out' === $key && qrrs_pickup_is_cloud( $rid ) ) ? 'Pickup' : $label ); ?></b>
                                        <small><?php echo esc_html( $meta['desc'] ); ?></small>
                                    </span>
                                </span>
                                <input type="checkbox" name="service[<?php echo esc_attr( $key ); ?>]" value="1" <?php checked( $on ); ?>>
                            </label>
                        <?php endforeach; ?>
                    </div>
                    <p class="qrrs-od-note">Room service needs room QR codes, managed from the Rooms section.</p>
                </section>

                <!-- Online Ordering, OTP, Link & QR -->
                <section class="qrrs-od-panel">
                    <div class="qrrs-od-panel-head">
                        <div>
                            <h3>Online ordering</h3>
                            <p>Customers order from the public order page using your link or QR.</p>
                        </div>
                    </div>

                    <label class="qrrs-od-switch-row">
                        <span>
                            <b>Accept online orders</b>
                            <small>Off pauses orders from the public link</small>
                        </span>
                        <input type="checkbox" name="online_enabled" value="1" <?php checked( $is_online ); ?>>
                    </label>

                    <div class="qrrs-od-mt14">
                        <span class="qrrs-od-field"><label>Mobile verification (OTP)</label></span>
                        <input type="hidden" name="otp_mode" id="qrrs_otp_mode_input" value="<?php echo esc_attr( $otp_mode ); ?>">
                        <div class="qrrs-od-seg" id="qrrs-od-otp-seg">
                            <button type="button" class="qrrs-od-seg-btn <?php echo 'off' === $otp_mode ? 'is-active' : ''; ?>" data-otp="off">
                                <b>Off</b>
                                <span>No code check</span>
                            </button>
                            <button type="button" class="qrrs-od-seg-btn <?php echo 'test' === $otp_mode ? 'is-active' : ''; ?>" data-otp="test">
                                <b>Test mode</b>
                                <span>Code shown on page, no SMS</span>
                            </button>
                        </div>
                        <p class="qrrs-od-note">SMS and WhatsApp providers can be added later. Test mode is only for trying the flow.</p>
                    </div>

                    <?php if ( $r && $r->online_token ) :
                        $pub_url = add_query_arg( 't', $r->online_token, home_url( '/online-order/' ) );
                        ?>
                        <div class="qrrs-od-mt16">
                            <span class="qrrs-od-field"><label>Delivery &amp; take-away link</label></span>
                            <div class="qrrs-od-link-box">
                                <code id="qrrs-od-pub-link"><?php echo esc_html( $pub_url ); ?></code>
                                <button type="button" class="qrrs-od-btn" id="qrrs-od-copy-link">Copy</button>
                            </div>
                            <p class="qrrs-od-note">Create a WordPress page named <strong>online-order</strong> with shortcode <code>[qrrs_online_order]</code>.</p>

                            <div class="qrrs-od-qr-row">
                                <div class="qrrs-od-qr-img qrrs-local-qr" data-qr-text="<?php echo esc_attr( $pub_url ); ?>" role="img" aria-label="Order QR code"></div>
                                <div class="qrrs-od-qr-txt">
                                    <p>Print this QR and place it on tables or at the counter. Customers scan it to order online.</p>
                                    <a href="#" class="qrrs-od-btn qrrs-qr-download" download="order-qr.png">
                                        <span class="material-icons-outlined qrrs-od-icon16">download</span>
                                        <span>Download QR</span>
                                    </a>
                                </div>
                            </div>
                        </div>
                    <?php endif; ?>
                </section>

                <!-- Business Hours -->
                <section class="qrrs-od-panel">
                    <div class="qrrs-od-panel-head">
                        <div>
                            <h3>Business hours</h3>
                            <p>Online orders are accepted inside these hours (Asia/Dhaka).</p>
                        </div>
                    </div>

                    <div class="qrrs-od-hours" id="qrrs-od-hours-list">
                        <?php foreach ( qrrs_online_day_names() as $dow => $name ) :
                            $h         = $hours[ $dow ] ?? null;
                            $is_closed = $h ? (int) $h->is_closed : 0;
                            $open_val  = ( $h && $h->open_time ) ? substr( $h->open_time, 0, 5 ) : '10:00';
                            $close_val = ( $h && $h->close_time ) ? substr( $h->close_time, 0, 5 ) : '22:00';
                            ?>
                            <div class="qrrs-od-hour-row <?php echo $is_closed ? 'is-closed' : ''; ?>" data-dow="<?php echo intval( $dow ); ?>">
                                <b><?php echo esc_html( $name ); ?></b>
                                <div class="qrrs-od-times">
                                    <input type="time" name="open[<?php echo intval( $dow ); ?>]" value="<?php echo esc_attr( $open_val ); ?>" <?php disabled( $is_closed, 1 ); ?>>
                                    <span>to</span>
                                    <input type="time" name="close[<?php echo intval( $dow ); ?>]" value="<?php echo esc_attr( $close_val ); ?>" <?php disabled( $is_closed, 1 ); ?>>
                                </div>
                                <label class="qrrs-od-closed-lbl">
                                    <span>Closed</span>
                                    <input type="checkbox" name="closed[<?php echo intval( $dow ); ?>]" value="1" <?php checked( $is_closed, 1 ); ?>>
                                </label>
                            </div>
                        <?php endforeach; ?>
                    </div>

                    <div class="qrrs-od-hours-tools">
                        <button type="button" class="qrrs-od-btn" id="qrrs-od-copy-mon">Copy Monday to open days</button>
                        <button type="button" class="qrrs-od-btn" id="qrrs-od-reset-hours">Reset 10:00 – 22:00</button>
                    </div>
                </section>

                <div class="qrrs-od-span2 qrrs-od-end">
                    <button type="submit" class="qrrs-od-btn qrrs-od-btn--primary">Save online &amp; services</button>
                </div>
            </div>
        </form>

        <?php
        $__return_to = sanitize_key( wp_unslash( $_POST['return_to'] ?? '' ) );
        if ( in_array( $__return_to, [ 'qrrs-od-areas-panel', 'qrrs-od-pickup-panel' ], true ) ) : ?>
        <script>
            document.addEventListener('DOMContentLoaded', function () {
                var el = document.getElementById('<?php echo esc_js( $__return_to ); ?>');
                if (el) { el.scrollIntoView({ behavior: 'smooth', block: 'start' }); }
            });
        </script>
        <?php endif; ?>


            <script>
                document.addEventListener('click', function (e) {
                    var pk = e.target.closest ? e.target.closest('[data-pk-edit]') : null;
                    if (pk) {
                        var pf = document.getElementById('qrrs-pk-add-form');
                        pf.querySelector('[name="online_action"]').value = 'update_pickup';
                        pf.querySelector('[name="pickup_id"]').value = pk.getAttribute('data-pk-id');
                        pf.querySelector('[name="status"]').value = pk.getAttribute('data-pk-status');
                        document.getElementById('qrrs_od_pickup_name').value = pk.getAttribute('data-pk-name');
                        document.getElementById('qrrs_od_pickup_addr').value = pk.getAttribute('data-pk-addr');
                        document.getElementById('qrrs-pk-submit').textContent = 'Update pickup point';
                        pf.scrollIntoView({ behavior: 'smooth', block: 'center' });
                        document.getElementById('qrrs_od_pickup_name').focus();
                        return;
                    }
                    var ar = e.target.closest ? e.target.closest('.qrrs-od-area-edit-btn') : null;
                    if (ar) {
                        var card = ar.closest('.qrrs-od-area');
                        var af = document.getElementById('qrrs-area-add-form');
                        af.querySelector('[name="online_action"]').value = 'update_area';
                        af.querySelector('[name="area_id"]').value = card.getAttribute('data-area-id');
                        af.querySelector('[name="status"]').value = card.querySelector('.qrrs-od-area-status-input').value;
                        document.getElementById('qrrs_od_area_name').value = card.querySelector('b').textContent.trim();
                        document.getElementById('qrrs_od_area_charge').value = card.querySelector('input[name="charge"]').value;
                        document.getElementById('qrrs_od_area_min').value = card.querySelector('input[name="min_order"]').value;
                        document.getElementById('qrrs-area-submit').textContent = 'Update area';
                        af.scrollIntoView({ behavior: 'smooth', block: 'center' });
                        document.getElementById('qrrs_od_area_name').focus();
                    }
                });
            </script>
        <?php if ( qrrs_pickup_is_cloud( $rid ) ) :
            qrrs_pickup_ensure_table();
            $pickups = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}qrrs_pickup_points WHERE restaurant_id = %d ORDER BY point_name ASC", $rid ) );
            $pickups = is_array( $pickups ) ? $pickups : [];
            ?>
        <section class="qrrs-od-panel" id="qrrs-od-pickup-panel" <?php echo empty( $services['take_out'] ) ? 'hidden' : ''; ?>>
            <div class="qrrs-od-panel-head">
                <div>
                    <h3>Pickup points</h3>
                    <p>Customers choose one of these points when they pick up an order.</p>
                </div>
            </div>
            <?php if ( empty( $pickups ) ) : ?>
                <div class="qrrs-od-empty">No pickup point yet. Add the points customers can pick up from.</div>
            <?php endif; ?>
            <div class="qrrs-od-pickup-grid">
            <?php foreach ( $pickups as $pp ) :
                $pk_on   = ( 'active' === $pp->status );
                $pk_name = wp_unslash( $pp->point_name );
                $pk_addr = wp_unslash( $pp->address );
                ?>
                <article class="qrrs-od-pickup-card <?php echo $pk_on ? 'is-on' : 'is-off'; ?>">
                    <div class="qrrs-pk-head">
                        <span class="qrrs-pk-ico material-icons-outlined">storefront</span>
                        <div class="qrrs-pk-title">
                            <b><?php echo esc_html( $pk_name ); ?></b>
                            <small><?php echo esc_html( $pk_addr !== '' ? $pk_addr : 'No address' ); ?></small>
                        </div>
                        <span class="qrrs-pk-pill"><?php echo $pk_on ? 'Active' : 'Inactive'; ?></span>
                    </div>
                    <div class="qrrs-pk-actions">
                        <form method="post" action="<?php echo esc_url( $base ); ?>#qrrs-od-pickup-panel" class="qrrs-pk-toggle-form">
                            <?php wp_nonce_field( 'qrrs_online_save', 'online_nonce' ); ?>
                            <input type="hidden" name="online_action" value="update_pickup">
                            <input type="hidden" name="pickup_id" value="<?php echo intval( $pp->id ); ?>">
                            <input type="hidden" name="point_name" value="<?php echo esc_html( $pk_name !== '' ? $pk_name : 'Unnamed pickup point' ); ?>">
                            <input type="hidden" name="point_address" value="<?php echo esc_attr( $pk_addr ); ?>">
                            <input type="hidden" name="status" value="<?php echo $pk_on ? 'inactive' : 'active'; ?>">
                            <input type="hidden" name="return_to" value="qrrs-od-pickup-panel">
                            <button type="submit" class="qrrs-pk-switch <?php echo $pk_on ? 'is-on' : ''; ?>" aria-pressed="<?php echo $pk_on ? 'true' : 'false'; ?>">
                                <span class="qrrs-pk-knob"></span>
                                <span class="qrrs-pk-switch-label"><?php echo $pk_on ? 'Active' : 'Inactive'; ?></span>
                            </button>
                        </form>
                        <button type="button" class="qrrs-pk-edit-btn" data-pk-edit data-pk-id="<?php echo intval( $pp->id ); ?>" data-pk-name="<?php echo esc_attr( $pk_name ); ?>" data-pk-addr="<?php echo esc_attr( $pk_addr ); ?>" data-pk-status="<?php echo $pk_on ? 'active' : 'inactive'; ?>">Edit</button>
                        <form method="post" action="<?php echo esc_url( $base ); ?>#qrrs-od-pickup-panel" class="qrrs-pk-del-form">
                            <?php wp_nonce_field( 'qrrs_online_save', 'online_nonce' ); ?>
                            <input type="hidden" name="online_action" value="delete_pickup">
                            <input type="hidden" name="pickup_id" value="<?php echo intval( $pp->id ); ?>">
                            <input type="hidden" name="return_to" value="qrrs-od-pickup-panel">
                            <button type="submit" class="qrrs-pk-delete">Delete</button>
                        </form>
                    </div>
                </article>
            <?php endforeach; ?>
            </div>
            <form id="qrrs-pk-add-form" method="post" action="<?php echo esc_url( $base ); ?>#qrrs-od-pickup-panel" class="qrrs-od-pickup-add">
                <?php wp_nonce_field( 'qrrs_online_save', 'online_nonce' ); ?>
                <input type="hidden" name="online_action" value="add_pickup">
                <input type="hidden" name="pickup_id" value="">
                <input type="hidden" name="status" value="active">
                <input type="hidden" name="return_to" value="qrrs-od-pickup-panel">
                <div class="qrrs-od-field">
                    <label for="qrrs_od_pickup_name">Pickup point name</label>
                    <input id="qrrs_od_pickup_name" type="text" name="point_name" placeholder="e.g. Uttarkhan shop" required>
                </div>
                <div class="qrrs-od-field">
                    <label for="qrrs_od_pickup_addr">Address</label>
                    <input id="qrrs_od_pickup_addr" type="text" name="point_address" placeholder="Optional">
                </div>
                <button type="submit" id="qrrs-pk-submit" class="qrrs-od-btn qrrs-od-btn--primary">+ Add pickup point</button>
            </form>
            <script>
                document.addEventListener('click', function (e) {
                    var btn = e.target.closest ? e.target.closest('[data-pk-cancel]') : null;
                    if (btn) {
                        var d = btn.closest('details');
                        if (d) d.open = false;
                    }
                });
                document.addEventListener('submit', function (e) {
                    if (e.target.classList && e.target.classList.contains('qrrs-pk-del-form') && !confirm('এই পিকআপ পয়েন্টটি মুছে ফেলবেন?')) {
                        e.preventDefault();
                    }
                });
            </script>
        </section>
        <?php endif; ?>

        <!-- Delivery Areas (Inline Edit Card Mode) -->
        <section class="qrrs-od-panel" id="qrrs-od-areas-panel" <?php echo empty( $services['delivery'] ) ? 'hidden' : ''; ?>>
            <div class="qrrs-od-panel-head">
                <div>
                    <h3>Delivery areas</h3>
                    <p>Charge and minimum order per area. Delivery charge is never taxed; VAT applies to food only.</p>
                </div>
                <span class="qrrs-od-pill qrrs-od-pill--neutral"><?php echo intval( count( $areas ) ); ?> total</span>
            </div>

            <div class="qrrs-od-areas">
                <?php if ( empty( $areas ) ) : ?>
                    <div class="qrrs-od-empty">No delivery area yet. Add the areas you deliver to below.</div>
                <?php else : ?>
                    <?php foreach ( $areas as $a ) :
                        $st_act     = ( 'active' === ( $a->status ?? 'active' ) );
                        $next_st    = $st_act ? 'inactive' : 'active';
                        $next_label = $st_act ? 'Set inactive' : 'Set active';
                        ?>
                        <div class="qrrs-od-area <?php echo $st_act ? '' : 'is-inactive'; ?>" data-area-id="<?php echo intval( $a->id ); ?>">
                            <div class="qrrs-od-area-top">
                                <b><?php echo esc_html( wp_unslash( $a->area_name ) ); ?></b>
                                <span class="qrrs-od-pill <?php echo $st_act ? 'qrrs-od-pill--ok' : 'qrrs-od-pill--off'; ?>">
                                    <?php echo $st_act ? 'Active' : 'Inactive'; ?>
                                </span>
                            </div>

                            <div class="qrrs-od-area-vals">
                                <span>Charge <strong>৳<?php echo esc_html( number_format( (float) $a->charge, 0 ) ); ?></strong></span>
                                <span>Minimum <strong><?php echo (float) $a->min_order > 0 ? '৳' . esc_html( number_format( (float) $a->min_order, 0 ) ) : 'None'; ?></strong></span>
                            </div>

                            <form method="post" action="<?php echo esc_url( $base ); ?>" class="qrrs-od-area-edit">
                                <?php wp_nonce_field( 'qrrs_online_save', 'online_nonce' ); ?>
                                <input type="hidden" name="online_action" value="update_area">
                                <input type="hidden" name="return_to" value="qrrs-od-areas-panel">
                                <input type="hidden" name="area_id" value="<?php echo intval( $a->id ); ?>">
                                <input type="hidden" name="status" class="qrrs-od-area-status-input" value="<?php echo esc_attr( $st_act ? 'active' : 'inactive' ); ?>">

                                <div>
                                    <label for="qrrs_area_charge_<?php echo intval( $a->id ); ?>">Charge (৳)</label>
                                    <input id="qrrs_area_charge_<?php echo intval( $a->id ); ?>" type="number" name="charge" step="0.01" min="0" value="<?php echo esc_attr( $a->charge ); ?>" required>
                                </div>

                                <div>
                                    <label for="qrrs_area_min_<?php echo intval( $a->id ); ?>">Minimum order (৳)</label>
                                    <input id="qrrs_area_min_<?php echo intval( $a->id ); ?>" type="number" name="min_order" step="0.01" min="0" value="<?php echo esc_attr( $a->min_order ); ?>" required>
                                </div>

                                <div class="qrrs-od-area-edit-foot">
                                    <button type="button" class="qrrs-od-btn qrrs-od-area-cancel">Cancel</button>
                                    <button type="button" class="qrrs-od-btn qrrs-od-area-toggle-st" data-next-status="<?php echo esc_attr( $next_st ); ?>">
                                        <?php echo esc_html( $next_label ); ?>
                                    </button>
                                    <button type="submit" class="qrrs-od-btn qrrs-od-btn--primary qrrs-od-btn-sm">Done</button>
                                </div>
                            </form>

                            <div class="qrrs-od-area-actions">
                                <button type="button" class="qrrs-od-btn qrrs-od-area-edit-btn">Edit</button>
                            </div>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>

            <form method="post" action="<?php echo esc_url( $base ); ?>" id="qrrs-area-add-form" class="qrrs-od-add-area">
                <?php wp_nonce_field( 'qrrs_online_save', 'online_nonce' ); ?>
                <input type="hidden" name="online_action" value="add_area">
                <input type="hidden" name="area_id" value="">
                <input type="hidden" name="status" value="active">
                <input type="hidden" name="return_to" value="qrrs-od-areas-panel">
                <div class="qrrs-od-field">
                    <label for="qrrs_od_area_name">Area name</label>
                    <input id="qrrs_od_area_name" type="text" name="area_name" placeholder="e.g. Uttarkhan" required>
                </div>
                <div class="qrrs-od-field">
                    <label for="qrrs_od_area_charge">Charge (৳)</label>
                    <input id="qrrs_od_area_charge" type="number" name="charge" step="0.01" min="0" placeholder="60" required>
                </div>
                <div class="qrrs-od-field">
                    <label for="qrrs_od_area_min">Minimum order (৳)</label>
                    <input id="qrrs_od_area_min" type="number" name="min_order" step="0.01" min="0" value="0" placeholder="0 = none">
                </div>
                <button type="submit" id="qrrs-area-submit" class="qrrs-od-btn qrrs-od-btn--primary">+ Add area</button>
            </form>
        </section>

        <!-- Self-service QR & Private Link -->
        <div class="qrrs-od-layout">
            <?php if ( ! empty( $services['self_service'] ) && $r && $r->online_token ) :
                $self_url = add_query_arg( [ 't' => $r->online_token, 'self' => 1 ], home_url( '/online-order/' ) );
                ?>
                <section class="qrrs-od-panel">
                    <div class="qrrs-od-panel-head">
                        <div>
                            <h3>Self-service QR</h3>
                            <p>Whole-restaurant QR. Customers order, get a token number and pay at the counter.</p>
                        </div>
                    </div>
                    <div class="qrrs-od-qr-row qrrs-od-m0">
                        <div class="qrrs-od-qr-img qrrs-local-qr" data-qr-text="<?php echo esc_attr( $self_url ); ?>" role="img" aria-label="Self-service QR"></div>
                        <div class="qrrs-od-qr-txt">
                            <p>Place one QR at the entrance or on the counter.</p>
                            <a href="#" class="qrrs-od-btn qrrs-qr-download" download="self-service-qr.png">
                                <span class="material-icons-outlined qrrs-od-icon16">download</span>
                                <span>Download QR</span>
                            </a>
                        </div>
                    </div>
                </section>
            <?php endif; ?>

            <section class="qrrs-od-panel">
                <div class="qrrs-od-panel-head">
                    <div>
                        <h3>Private link</h3>
                        <p>Create a new link only if this one was shared by mistake. Old QR codes will stop working.</p>
                    </div>
                </div>
                <form method="post" action="<?php echo esc_url( $base ); ?>" onsubmit="return confirm('Create a new link? Old QR codes will stop working.');">
                    <?php wp_nonce_field( 'qrrs_online_save', 'online_nonce' ); ?>
                    <input type="hidden" name="online_action" value="regen_token">
                    <button type="submit" class="qrrs-od-btn qrrs-od-btn--danger">Create new link</button>
                </form>
            </section>
        </div>
    </div>

    <script>
    jQuery(function($){
        $('.qrrs-local-qr').each(function(){
            var host = this, text = host.getAttribute('data-qr-text') || '';
            if (!window.QRCode || !text) return;
            new QRCode(host, { text: text, width: 220, height: 220, correctLevel: QRCode.CorrectLevel.M });
            var canvas = host.querySelector('canvas');
            var link = host.parentElement.querySelector('.qrrs-qr-download');
            if (canvas && link) link.href = canvas.toDataURL('image/png');
        });

        function parseRgbBrightness(colorStr) {
            if (!colorStr || colorStr === 'transparent' || colorStr === 'rgba(0, 0, 0, 0)') return null;
            var m = colorStr.match(/rgba?\((\d+),\s*(\d+),\s*(\d+)(?:,\s*([0-9.]+))?\)/i);
            if (!m) return null;
            if (m[4] !== undefined && parseFloat(m[4]) === 0) return null;
            return (parseInt(m[1], 10) * 299 + parseInt(m[2], 10) * 587 + parseInt(m[3], 10) * 114) / 1000;
        }

        function detectDarkMode() {
            var app = document.getElementById('qrrs-online-delivery-app');
            var cur = app ? app.parentElement : document.body;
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

        function syncOdTheme() {
            var dark = detectDarkMode();
            $('#qrrs-online-delivery-app')
                .toggleClass('is-dark-theme', dark)
                .toggleClass('is-light-theme', !dark);
        }

        syncOdTheme();
        $(window).on('load', syncOdTheme);
        $(document).on('click', function(){ setTimeout(syncOdTheme, 60); });

        // Service card toggle + live counter + panel visibility
        $(document).on('change', '.qrrs-od-svc input[type="checkbox"]', function(){
            var $cb = $(this);
            $cb.closest('.qrrs-od-svc').toggleClass('is-on', $cb.is(':checked'));
            var activeCount = $('.qrrs-od-svc input[type="checkbox"]:checked').length;
            $('#qrrs-od-svc-count').text(activeCount + ' active');

            var name = $cb.attr('name') || '';
            if (name === 'service[take_out]') {
                var pk = document.getElementById('qrrs-od-pickup-panel');
                if (pk) pk.hidden = !$cb.is(':checked');
            }
            if (name === 'service[delivery]') {
                var ar = document.getElementById('qrrs-od-areas-panel');
                if (ar) ar.hidden = !$cb.is(':checked');
            }
        });

        // OTP segmented buttons
        $(document).on('click', '#qrrs-od-otp-seg .qrrs-od-seg-btn', function(){
            var mode = $(this).attr('data-otp') || 'off';
            $('#qrrs_otp_mode_input').val(mode);
            $('#qrrs-od-otp-seg .qrrs-od-seg-btn').removeClass('is-active');
            $(this).addClass('is-active');
        });

        // Closed checkbox toggle
        $(document).on('change', '.qrrs-od-closed-lbl input[type="checkbox"]', function(){
            var closed = $(this).is(':checked');
            var $row = $(this).closest('.qrrs-od-hour-row');
            $row.toggleClass('is-closed', closed);
            $row.find('input[type="time"]').prop('disabled', closed);
        });

        // Copy Monday to open days
        $(document).on('click', '#qrrs-od-copy-mon', function(){
            var $mon = $('.qrrs-od-hour-row[data-dow="1"]');
            var monOpen = $mon.find('input[type="time"]').eq(0).val();
            var monClose = $mon.find('input[type="time"]').eq(1).val();
            if (!monOpen || !monClose) return;
            $('.qrrs-od-hour-row').each(function(){
                var dow = parseInt($(this).attr('data-dow'), 10);
                var isClosed = $(this).find('.qrrs-od-closed-lbl input[type="checkbox"]').is(':checked');
                if (dow !== 0 && !isClosed) {
                    $(this).find('input[type="time"]').eq(0).val(monOpen);
                    $(this).find('input[type="time"]').eq(1).val(monClose);
                }
            });
        });

        // Reset hours 10:00 - 22:00
        $(document).on('click', '#qrrs-od-reset-hours', function(){
            $('.qrrs-od-hour-row').each(function(){
                $(this).removeClass('is-closed');
                $(this).find('.qrrs-od-closed-lbl input[type="checkbox"]').prop('checked', false);
                $(this).find('input[type="time"]').prop('disabled', false);
                $(this).find('input[type="time"]').eq(0).val('10:00');
                $(this).find('input[type="time"]').eq(1).val('22:00');
            });
        });

        // Delivery area inline edit controls
        

        $(document).on('click', '.qrrs-od-area-cancel', function(){
            $(this).closest('.qrrs-od-area').removeClass('is-editing');
        });

        $(document).on('click', '.qrrs-od-area-toggle-st', function(){
            var $form = $(this).closest('form');
            var nextSt = $(this).attr('data-next-status') || 'inactive';
            $form.find('.qrrs-od-area-status-input').val(nextSt);
            $form.trigger('submit');
        });

        // Copy order link with feedback
        $(document).on('click', '#qrrs-od-copy-link', function(){
            var $btn = $(this);
            var txt = $('#qrrs-od-pub-link').text().trim();
            if (!txt) return;
            var done = function(){
                var old = $btn.text();
                $btn.text('Copied!');
                setTimeout(function(){ $btn.text(old); }, 1500);
            };
            if (navigator.clipboard && navigator.clipboard.writeText) {
                navigator.clipboard.writeText(txt).then(done).catch(done);
            } else {
                done();
            }
        });

        // Live Dhaka clock
        setInterval(function(){
            var el = document.getElementById('qrrs-od-clock');
            if (!el) return;
            try {
                el.textContent = new Intl.DateTimeFormat('en-GB', {
                    timeZone: 'Asia/Dhaka', hour: '2-digit', minute: '2-digit', hour12: false
                }).format(new Date());
            } catch (e) {}
        }, 30000);

        // Auto-dismiss toast alert
        setTimeout(function(){
            $('.qrrs-od-alert').addClass('is-leaving');
            setTimeout(function(){ $('.qrrs-od-alert').remove(); }, 350);
        }, 4200);
    });
    </script>
    <?php
}