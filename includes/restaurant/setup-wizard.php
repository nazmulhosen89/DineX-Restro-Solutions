<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Setup wizard for a new restaurant (Settings → Setup).
 * Step 1: restaurant details. Step 2: tables. Step 3: menu categories from a template. Step 4: staff and finish.
 * Only the restaurant admin can run it. Each step saves when submitted, so the wizard can be left and resumed.
 */

$sw_css_rel = 'assets/css/setup-wizard-pro.css';
if ( defined( 'QRRS_PLUGIN_DIR' ) && defined( 'QRRS_PLUGIN_URL' ) && file_exists( QRRS_PLUGIN_DIR . $sw_css_rel ) ) {
    wp_enqueue_style(
        'qrrs-setup-wizard-pro',
        QRRS_PLUGIN_URL . $sw_css_rel,
        [],
        filemtime( QRRS_PLUGIN_DIR . $sw_css_rel )
    );
}

function qrrs_setup_templates() {
    return [
        'pizza'  => [ 'label' => 'Pizza shop',      'cats' => [ 'Pizza', 'Pasta', 'Burgers', 'Sides', 'Drinks', 'Desserts' ] ],
        'fast'   => [ 'label' => 'Fast food',       'cats' => [ 'Burgers', 'Fries & Sides', 'Combo', 'Drinks' ] ],
        'bangla' => [ 'label' => 'Bangla / Indian', 'cats' => [ 'Rice & Biryani', 'Curry', 'Bhuna & Roast', 'Grill', 'Bread', 'Drinks', 'Desserts' ] ],
    ];
}

add_action( 'admin_post_qrrs_setup_save', function () {
    if ( ! is_user_logged_in() ) wp_die( 'Your role cannot run restaurant setup.' );
    check_admin_referer( 'qrrs_setup_save' );
    global $wpdb;
    $rid  = intval( $_POST['restaurant_id'] ?? 0 );
    $step = intval( $_POST['step'] ?? 1 );
    $back = fn( $n, $ok = 1 ) => add_query_arg( [ 'tab' => 'settings', 'set' => 'setup', 'step' => $n, 'ok' => $ok ], home_url( '/restaurant-dashboard/' ) );
    if ( $rid <= 0 || ! qrrs_user_can_use_restaurant( $rid )
        || ( ! qrrs_is_developer_admin() && ( ! qrrs_user_can_menu_at_restaurant( 'settings.setup', $rid ) || ! qrrs_user_can_action_at_restaurant( 'settings.setup', $rid ) ) ) ) {
        wp_safe_redirect( $back( 1, 0 ) );
        exit;
    }

    if ( 1 === $step ) {
        $name = sanitize_text_field( wp_unslash( $_POST['restaurant_name'] ?? '' ) );
        if ( '' === trim( $name ) ) {
            wp_safe_redirect( $back( 1, 0 ) );
            exit;
        }
        $mode = in_array( $_POST['kitchen_mode'] ?? '', [ 'active_kitchen', 'ready_food' ], true ) ? $_POST['kitchen_mode'] : 'active_kitchen';
        $wpdb->update( $wpdb->prefix . 'qrrs_restaurants', [
            'restaurant_name'        => substr( $name, 0, 255 ),
            'phone'                  => substr( sanitize_text_field( wp_unslash( $_POST['phone'] ?? '' ) ), 0, 20 ),
            'address'                => sanitize_textarea_field( wp_unslash( $_POST['address'] ?? '' ) ),
            'bin_number'             => substr( sanitize_text_field( wp_unslash( $_POST['bin_number'] ?? '' ) ), 0, 100 ),
            'currency_symbol'        => substr( sanitize_text_field( wp_unslash( $_POST['currency_symbol'] ?? '' ) ), 0, 10 ) ?: '৳',
            'tax_percent'            => max( 0, min( 100, (float) ( $_POST['tax_percent'] ?? 0 ) ) ),
            'service_charge_percent' => max( 0, min( 100, (float) ( $_POST['service_charge_percent'] ?? 0 ) ) ),
            'kitchen_mode'           => $mode,
            'kitchen_capacity'       => max( 1, intval( $_POST['kitchen_capacity'] ?? 1 ) ),
        ], [ 'id' => $rid ] );
        wp_safe_redirect( $back( 2 ) );
        exit;
    }

    if ( 2 === $step ) {
        $count  = max( 0, min( 200, intval( $_POST['table_count'] ?? 0 ) ) );
        $prefix = substr( sanitize_text_field( wp_unslash( $_POST['table_prefix'] ?? 'T' ) ), 0, 20 ) ?: 'T';
        $cap    = max( 1, min( 50, intval( $_POST['capacity'] ?? 4 ) ) );
        $start  = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}qrrs_tables WHERE restaurant_id = %d", $rid ) );
        for ( $i = 1; $i <= $count; $i++ ) {
            $wpdb->insert( $wpdb->prefix . 'qrrs_tables', [
                'restaurant_id' => $rid,
                'table_name'    => $prefix . ( $start + $i ),
                'capacity'      => $cap,
                'qr_token'      => wp_generate_password( 20, false, false ),
                'status'        => 'available',
            ] );
        }
        wp_safe_redirect( $back( 3 ) );
        exit;
    }

    if ( 3 === $step ) {
        $tpl   = qrrs_setup_templates();
        $key   = sanitize_key( $_POST['template'] ?? '' );
        $names = [];
        if ( isset( $tpl[ $key ] ) ) {
            $names = $tpl[ $key ]['cats'];
        }
        $extra = array_filter( array_map( 'trim', explode( ',', sanitize_text_field( wp_unslash( $_POST['extra_cats'] ?? '' ) ) ) ) );
        $names = array_unique( array_merge( $names, $extra ) );
        foreach ( $names as $n ) {
            $n      = substr( $n, 0, 255 );
            $exists = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}qrrs_categories WHERE restaurant_id = %d AND category_name = %s", $rid, $n ) );
            if ( $exists ) continue;
            $wpdb->insert( $wpdb->prefix . 'qrrs_categories', [
                'restaurant_id' => $rid,
                'category_name' => $n,
                'slug'          => sanitize_title( $n ),
                'image'         => '',
            ] );
        }
        wp_safe_redirect( $back( 4 ) );
        exit;
    }
    wp_safe_redirect( $back( 4 ) );
    exit;
} );

function qrrs_setup_render( $restaurant_id ) {
    global $wpdb;
    $rid    = intval( $restaurant_id );
    $step   = max( 1, min( 4, intval( $_GET['step'] ?? 1 ) ) );
    $ok     = $_GET['ok'] ?? '';
    $r      = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}qrrs_restaurants WHERE id = %d", $rid ) );
    $tables = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}qrrs_tables WHERE restaurant_id = %d", $rid ) );
    $cats   = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}qrrs_categories WHERE restaurant_id = %d", $rid ) );
    $staff  = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}qrrs_staff WHERE restaurant_id = %d AND status = 'active'", $rid ) );

    $steps = [ 1 => 'Restaurant', 2 => 'Tables', 3 => 'Menu', 4 => 'Staff & finish' ];
    $post  = fn( $inner ) => '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="margin:0;">'
        . '<input type="hidden" name="action" value="qrrs_setup_save"><input type="hidden" name="restaurant_id" value="' . intval( $rid ) . '"><input type="hidden" name="step" value="' . intval( $step ) . '">'
        . wp_nonce_field( 'qrrs_setup_save', '_wpnonce', true, false ) . $inner . '</form>';
    ?>
    <div class="sw-pro-wrap" id="sw-pro-app">
        <div class="sw-head">
            <div>
                <h2>Setup</h2>
                <p>Set up a new restaurant step by step. You can leave and come back anytime.</p>
            </div>
        </div>

        <div class="sw-steps">
            <?php foreach ( $steps as $n => $label ) :
                $done = ( $n === 1 && $r && $r->restaurant_name ) || ( $n === 2 && $tables > 0 ) || ( $n === 3 && $cats > 0 ) || ( $n === 4 && $staff > 0 );
                $url  = add_query_arg( [ 'tab' => 'settings', 'set' => 'setup', 'step' => $n ], home_url( '/restaurant-dashboard/' ) );
                ?>
                <a class="sw-step <?php echo $n === $step ? 'on' : ( $done ? 'done' : '' ); ?>" href="<?php echo esc_url( $url ); ?>">
                    <span><?php echo intval( $n ); ?>. <?php echo esc_html( $label ); ?><?php echo $done ? ' ✓' : ''; ?></span>
                </a>
            <?php endforeach; ?>
        </div>

        <?php if ( '1' === $ok ) : ?>
            <div class="sw-alert ok">Saved.</div>
        <?php elseif ( '0' === $ok ) : ?>
            <div class="sw-alert err">Please check the details and try again.</div>
        <?php endif; ?>

        <div class="sw-card">
            <?php if ( 1 === $step ) : ?>
                <h3 class="sw-card-title">Step 1: Restaurant details</h3>
                <p class="sw-card-sub">Basic outlet information, billing rates and kitchen workflow.</p>
                <?php
                echo $post(
                    '<div class="sw-grid">'
                    . '<div class="sw-field"><label>Restaurant name *</label><input class="sw-input" type="text" name="restaurant_name" required maxlength="255" value="' . esc_attr( $r->restaurant_name ?? '' ) . '"></div>'
                    . '<div class="sw-field"><label>Phone</label><input class="sw-input" type="text" name="phone" maxlength="20" value="' . esc_attr( $r->phone ?? '' ) . '"></div>'
                    . '<div class="sw-field"><label>BIN number</label><input class="sw-input" type="text" name="bin_number" maxlength="100" value="' . esc_attr( $r->bin_number ?? '' ) . '"></div>'
                    . '<div class="sw-field"><label>Currency symbol</label><input class="sw-input" type="text" name="currency_symbol" maxlength="10" value="' . esc_attr( $r->currency_symbol ?? '৳' ) . '"></div>'
                    . '<div class="sw-field"><label>VAT / Tax (%)</label><input class="sw-input" type="number" step="0.01" min="0" max="100" name="tax_percent" value="' . esc_attr( $r->tax_percent ?? 0 ) . '"></div>'
                    . '<div class="sw-field"><label>Service charge (%)</label><input class="sw-input" type="number" step="0.01" min="0" max="100" name="service_charge_percent" value="' . esc_attr( $r->service_charge_percent ?? 0 ) . '"></div>'
                    . '<div class="sw-field"><label>Kitchen mode</label><select class="sw-select" name="kitchen_mode">'
                        . '<option value="active_kitchen"' . selected( $r->kitchen_mode ?? '', 'active_kitchen', false ) . '>Active kitchen (send orders to KOT)</option>'
                        . '<option value="ready_food"' . selected( $r->kitchen_mode ?? '', 'ready_food', false ) . '>Ready food (no cooking step)</option>'
                    . '</select></div>'
                    . '<div class="sw-field"><label>Kitchen counters / burners</label><input class="sw-input" type="number" min="1" name="kitchen_capacity" value="' . esc_attr( $r->kitchen_capacity ?? 1 ) . '"></div>'
                    . '<div class="sw-field full"><label>Address</label><textarea class="sw-textarea" name="address" rows="2">' . esc_textarea( $r->address ?? '' ) . '</textarea></div>'
                    . '</div>'
                    . '<div class="sw-actions"><button type="submit" class="sw-btn-primary">Save and next →</button></div>'
                );
                ?>

            <?php elseif ( 2 === $step ) : ?>
                <h3 class="sw-card-title">Step 2: Tables</h3>
                <p class="sw-card-sub">You have <strong><?php echo intval( $tables ); ?></strong> table(s) now. New tables are added after the existing ones.</p>
                <?php
                $skip_url = add_query_arg( [ 'tab' => 'settings', 'set' => 'setup', 'step' => 3 ], home_url( '/restaurant-dashboard/' ) );
                echo $post(
                    '<div class="sw-grid" style="grid-template-columns:repeat(3,minmax(0,1fr));">'
                    . '<div class="sw-field"><label>How many tables to add</label><input class="sw-input" type="number" name="table_count" min="0" max="200" value="10"></div>'
                    . '<div class="sw-field"><label>Name prefix</label><input class="sw-input" type="text" name="table_prefix" maxlength="20" value="T"></div>'
                    . '<div class="sw-field"><label>Seats per table</label><input class="sw-input" type="number" name="capacity" min="1" max="50" value="4"></div>'
                    . '</div>'
                    . '<div class="sw-actions">'
                        . '<button type="submit" class="sw-btn-primary">Add tables and next →</button>'
                        . '<a href="' . esc_url( $skip_url ) . '" class="sw-btn-ghost">Skip</a>'
                    . '</div>'
                );
                ?>

            <?php elseif ( 3 === $step ) : ?>
                <h3 class="sw-card-title">Step 3: Menu categories</h3>
                <p class="sw-card-sub">Pick a starting list. You can change every category later in Categories.</p>
                <?php
                $cards = '';
                foreach ( qrrs_setup_templates() as $k => $t ) {
                    $is_def = ( 'pizza' === $k );
                    $cards .= '<label class="sw-tpl ' . ( $is_def ? 'on' : '' ) . '">'
                        . '<span class="sw-tpl-top"><input type="radio" name="template" value="' . esc_attr( $k ) . '"' . ( $is_def ? ' checked' : '' ) . '> ' . esc_html( $t['label'] ) . '</span>'
                        . '<span class="sw-tpl-cats">' . esc_html( implode( ', ', $t['cats'] ) ) . '</span>'
                        . '</label>';
                }
                echo $post(
                    '<div class="sw-tpl-grid">' . $cards . '</div>'
                    . '<div class="sw-field" style="margin-top:14px;"><label>Extra categories (comma separated, optional)</label><input class="sw-input" type="text" name="extra_cats" maxlength="500" placeholder="e.g. Salads, Soups"></div>'
                    . '<div class="sw-actions"><button type="submit" class="sw-btn-primary">Add categories and next →</button></div>'
                );
                ?>

            <?php else : ?>
                <h3 class="sw-card-title">Step 4: Staff and finish</h3>
                <p class="sw-card-sub">Review your outlet setup and add staff accounts or messaging services.</p>
                <div class="sw-summary-grid">
                    <div class="sw-stat-box"><span>Tables</span><b><?php echo intval( $tables ); ?></b></div>
                    <div class="sw-stat-box"><span>Categories</span><b><?php echo intval( $cats ); ?></b></div>
                    <div class="sw-stat-box"><span>Active staff</span><b><?php echo intval( $staff ); ?></b></div>
                </div>
                <p class="sw-card-sub" style="margin-bottom:0;">Add the staff with their login and roles in the Staff page. Each person gets a login, and their role decides what they can open.</p>
                <div class="sw-actions">
                    <a href="<?php echo esc_url( add_query_arg( [ 'tab' => 'add-staff' ], home_url( '/restaurant-dashboard/' ) ) ); ?>" class="sw-btn-blue">Go to Staff →</a>
                    <a href="<?php echo esc_url( add_query_arg( [ 'tab' => 'settings', 'set' => 'services' ], home_url( '/restaurant-dashboard/' ) ) ); ?>" class="sw-btn-ghost">Connect WhatsApp / SMS</a>
                </div>
            <?php endif; ?>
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
            var app = document.getElementById("sw-pro-app");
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

        function syncSwTheme() {
            $("#sw-pro-app").toggleClass("is-dark-theme", detectDarkMode());
        }
        syncSwTheme();
        $(window).on("load", syncSwTheme);
        $(document).on("click", function(){ setTimeout(syncSwTheme, 60); });

        function syncTplCards() {
            $(".sw-tpl").each(function(){
                $(this).toggleClass("on", $(this).find("input[type='radio']").is(":checked"));
            });
        }
        $(document).on("change", ".sw-tpl input[type='radio']", syncTplCards);
        syncTplCards();
    });
    </script>
    <?php
}
