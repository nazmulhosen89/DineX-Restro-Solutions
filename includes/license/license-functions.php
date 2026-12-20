<?php
if ( ! defined( 'ABSPATH' ) ) exit;

define( 'QRRS_LICENSE_OPTION_TYPE', 'qrrs_license_type' );
define( 'QRRS_LICENSE_OPTION_KEY', 'qrrs_license_key' );
define( 'QRRS_LICENSE_OPTION_STATUS', 'qrrs_license_status' );

$lic_css_rel = 'assets/css/license-pro.css';
if ( defined( 'QRRS_PLUGIN_DIR' ) && defined( 'QRRS_PLUGIN_URL' ) && file_exists( QRRS_PLUGIN_DIR . $lic_css_rel ) ) {
    wp_enqueue_style(
        'qrrs-license-pro',
        QRRS_PLUGIN_URL . $lic_css_rel,
        [],
        filemtime( QRRS_PLUGIN_DIR . $lic_css_rel )
    );
}

function qrrs_get_license_type() {
    $type = get_option( QRRS_LICENSE_OPTION_TYPE, 'free' );
    return in_array( $type, [ 'free', 'pro' ], true ) ? $type : 'free';
}

function qrrs_is_pro() {
    return qrrs_get_license_type() === 'pro' && get_option( QRRS_LICENSE_OPTION_STATUS, 'inactive' ) === 'active';
}

function qrrs_get_plan_limits() {
    if ( qrrs_is_pro() ) {
        return [
            'restaurants' => -1,
            'qr_manager'  => -1,
            'qr_waiter'   => -1,
            'qr_kitchen'  => -1,
            'inventory'   => true,
            'recipe'      => true,
            'delivery'    => true,
            'reports'     => 'full',
        ];
    }

    return [
        'restaurants' => 1,
        'qr_manager'  => 1,
        'qr_waiter'   => 1,
        'qr_kitchen'  => 1,
        'inventory'   => false,
        'recipe'      => false,
        'delivery'    => false,
        'reports'     => 'sales_30_days',
    ];
}

function qrrs_can_use_feature( $feature ) {
    $limits = qrrs_get_plan_limits();

    if ( qrrs_is_pro() ) {
        return true;
    }

    switch ( $feature ) {
        case 'inventory':
        case 'recipe':
        case 'delivery':
        case 'full_reports':
            return ! empty( $limits[ $feature ] );
        case 'sales_report':
        case 'tables':
        case 'orders':
        case 'kot':
        case 'billing':
            return true;
    }

    return false;
}

function qrrs_count_restaurants() {
    global $wpdb;
    return intval( $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}qrrs_restaurants" ) );
}

function qrrs_count_staff_by_role( $restaurant_id, $role ) {
    global $wpdb;
    return intval(
        $wpdb->get_var(
            $wpdb->prepare(
                "SELECT COUNT(*) FROM {$wpdb->prefix}qrrs_staff WHERE restaurant_id = %d AND staff_role = %s AND status = 'active'",
                intval( $restaurant_id ),
                sanitize_key( $role )
            )
        )
    );
}

function qrrs_free_limit_reached( $limit_key, $restaurant_id = 0 ) {
    if ( qrrs_is_pro() ) {
        return false;
    }

    $limits = qrrs_get_plan_limits();
    $limit  = isset( $limits[ $limit_key ] ) ? intval( $limits[ $limit_key ] ) : -1;

    if ( $limit < 0 ) {
        return false;
    }

    if ( 'restaurants' === $limit_key ) {
        return qrrs_count_restaurants() >= $limit;
    }

    if ( in_array( $limit_key, [ 'qr_manager', 'qr_waiter', 'qr_kitchen' ], true ) ) {
        return qrrs_count_staff_by_role( $restaurant_id, $limit_key ) >= $limit;
    }

    return false;
}

function qrrs_render_upgrade_notice( $feature_label = 'This feature' ) {
    ?>
    <div class="qrrs-upgrade-lock">
        <h3><?php echo esc_html( $feature_label ); ?> is available in Pro</h3>
        <p>Free version keeps this option visible so restaurants can see what is available. Upgrade once to unlock the full system.</p>
        <a href="<?php echo esc_url( home_url( '/restaurant-dashboard/?tab=license' ) ); ?>" class="qrrs-upgrade-btn">Upgrade to Pro</a>
    </div>
    <?php
}

function qrrs_free_report_ajax_guard( $report_label ) {
    if ( qrrs_is_pro() ) {
        return false;
    }

    ob_start();
    qrrs_render_upgrade_notice( $report_label );
    $html = ob_get_clean();

    wp_send_json_success( [ 'data' => $html ] );
    return true;
}

function qrrs_generate_local_pro_key( $email = '' ) {
    $domain  = preg_replace( '/^www\./', '', sanitize_text_field( $_SERVER['HTTP_HOST'] ?? home_url() ) );
    $payload = $domain . '|' . sanitize_email( $email ) . '|lifetime';
    $hash    = hash_hmac( 'sha256', $payload, wp_salt( 'auth' ) );
    return base64_encode( $payload . '|' . $hash );
}

function qrrs_verify_local_pro_key( $key ) {
    $decoded = base64_decode( sanitize_text_field( $key ), true );
    if ( ! $decoded ) {
        return false;
    }

    $parts = explode( '|', $decoded );
    if ( count( $parts ) !== 4 ) {
        return false;
    }

    [ $domain, $email, $license_type, $hash ] = $parts;
    $expected       = hash_hmac( 'sha256', $domain . '|' . $email . '|' . $license_type, wp_salt( 'auth' ) );
    $current_domain = preg_replace( '/^www\./', '', sanitize_text_field( $_SERVER['HTTP_HOST'] ?? '' ) );

    return $license_type === 'lifetime' && hash_equals( $expected, $hash ) && strcasecmp( $domain, $current_domain ) === 0;
}

function qrrs_handle_license_post() {
    if ( ! function_exists( 'qrrs_menu_allowed' ) || ! qrrs_menu_allowed( 'settings.license' ) ) {
        return;
    }

    if ( isset( $_POST['qrrs_activate_pro_license'] ) ) {
        check_admin_referer( 'qrrs_pro_license_action', 'qrrs_pro_license_nonce' );
        $key = sanitize_text_field( $_POST['qrrs_pro_license_key'] ?? '' );

        if ( qrrs_verify_local_pro_key( $key ) ) {
            update_option( QRRS_LICENSE_OPTION_TYPE, 'pro' );
            update_option( QRRS_LICENSE_OPTION_STATUS, 'active' );
            update_option( QRRS_LICENSE_OPTION_KEY, $key );
            update_option( 'qrrs_license_activated_at', current_time( 'mysql' ) );
            add_action( 'admin_notices', function() {
                echo '<div class="notice notice-success"><p>NeXt Restro Pro activated.</p></div>';
            } );
        } else {
            update_option( QRRS_LICENSE_OPTION_STATUS, 'inactive' );
            add_action( 'admin_notices', function() {
                echo '<div class="notice notice-error"><p>Invalid Pro license key for this domain.</p></div>';
            } );
        }
    }

    if ( isset( $_POST['qrrs_switch_free_license'] ) ) {
        check_admin_referer( 'qrrs_pro_license_action', 'qrrs_pro_license_nonce' );
        update_option( QRRS_LICENSE_OPTION_TYPE, 'free' );
        update_option( QRRS_LICENSE_OPTION_STATUS, 'inactive' );
    }
}

function qrrs_render_license_page() {
    global $wpdb;
    qrrs_handle_license_post();
    $is_pro      = qrrs_is_pro();
    $res_count   = qrrs_count_restaurants();
    $staff_count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}qrrs_staff WHERE status = 'active'" );
    $demo_key    = qrrs_generate_local_pro_key( wp_get_current_user()->user_email );
    ?>
    <div class="lic-pro-wrap" id="lic-pro-app">
        <div class="lic-head">
            <div>
                <h2>DineX Restro License</h2>
                <p>Free is limited but usable. Pro is a one-time lifetime unlock for the full restaurant automation system.</p>
            </div>
            <span class="lic-status-badge <?php echo $is_pro ? 'pro' : 'free'; ?>">
                <span class="lic-dot"></span>
                Status: <?php echo $is_pro ? 'Pro Active' : 'Free Version'; ?>
            </span>
        </div>

        <div class="lic-stats">
            <div class="lic-stat">
                <b><?php echo $is_pro ? 'Unlimited' : '1'; ?></b>
                <span>Restaurant limit (<?php echo intval( $res_count ); ?> active)</span>
            </div>
            <div class="lic-stat">
                <b><?php echo $is_pro ? 'Unlimited' : '1 / role'; ?></b>
                <span>Staff limit (<?php echo intval( $staff_count ); ?> active)</span>
            </div>
            <div class="lic-stat">
                <b><?php echo $is_pro ? 'Full Access' : 'Last 30 days'; ?></b>
                <span>Reports &amp; modules</span>
            </div>
        </div>

        <div class="lic-plans">
            <div class="lic-plan-card">
                <h3>Free Plan</h3>
                <ul>
                    <li>1 restaurant</li>
                    <li>1 manager, 1 waiter, 1 kitchen user</li>
                    <li>Sales report only, last 30 days</li>
                    <li>No inventory, recipe, delivery</li>
                </ul>
            </div>

            <div class="lic-plan-card pro-card">
                <h3>🚀 Pro Lifetime</h3>
                <ul>
                    <li>Multi restaurant support</li>
                    <li>Unlimited staff members</li>
                    <li>Inventory, recipe, wastage &amp; full reports</li>
                    <li>One-time payment, lifetime access</li>
                </ul>
            </div>
        </div>

        <form method="post" class="lic-form-card">
            <?php wp_nonce_field( 'qrrs_pro_license_action', 'qrrs_pro_license_nonce' ); ?>
            <label class="lic-label" for="qrrs_pro_license_key">Pro License Key</label>
            <input type="text" id="qrrs_pro_license_key" name="qrrs_pro_license_key" class="lic-input" value="<?php echo esc_attr( get_option( QRRS_LICENSE_OPTION_KEY, '' ) ); ?>" placeholder="Enter your license key here...">

            <div class="lic-actions">
                <button type="submit" name="qrrs_activate_pro_license" class="lic-btn-blue">Activate Pro</button>
                <button type="submit" name="qrrs_switch_free_license" class="lic-btn-ghost">Switch to Free</button>
            </div>
        </form>

        <div class="lic-dev-box">
            <span class="lic-dev-label">Local test key (for trial/development):</span>
            <code class="lic-dev-code"><?php echo esc_html( $demo_key ); ?></code>
            <small class="lic-dev-note">For production, this should be generated by your purchase/license server after payment.</small>
        </div>
    </div>

    <script>
    jQuery(function($){
        function parseRgbBrightness(colorStr) {
            if (!colorStr || colorStr === "transparent" || colorStr === "rgba(0, 0, 0, 0)") return null;
            var m = colorStr.match(/rgba?\((\d+),\s*(\d+),\s*(\d+)(?:,\s*([0-9.]+))?\)/i);
            if (!m) return null;
            if (m[4] !== undefined && parseFloat(m[4]) === 0) return null;
            return (parseInt(m[1], 10) * 299 + parseInt(m[2], 10) * 587 + parseInt(m[3], 10) * 114) / 1000;
        }

        function detectDarkMode() {
            var app = document.getElementById("lic-pro-app");
            var cur = app ? app.parentElement : document.body;
            while (cur) {
                var cls = (cur.className && typeof cur.className === "string") ? cur.className.toLowerCase() : "";
                var dTheme = (cur.getAttribute && (cur.getAttribute("data-theme") || cur.getAttribute("data-mode") || "")).toLowerCase();
                if (dTheme === "dark" || /\b(dark-mode|qrrs-dark|qrrs-theme-dark|theme-dark|dark)\b/.test(cls)) return true;
                if (dTheme === "light" || /\b(light-mode|qrrs-light|qrrs-theme-light|theme-light|light)\b/.test(cls)) return false;
                var b = parseRgbBrightness(window.getComputedStyle(cur).backgroundColor);
                if (b !== null) return b < 120;
                cur = cur.parentElement;
            }
            return false;
        }

        function syncLicTheme() {
            $("#lic-pro-app").toggleClass("is-dark-theme", detectDarkMode());
        }
        syncLicTheme();
        $(window).on("load", syncLicTheme);
        $(document).on("click", function(){ setTimeout(syncLicTheme, 60); });
    });
    </script>
    <?php
}