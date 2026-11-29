<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Setup wizard for a new restaurant (Settings → Setup).
 * Step 1: restaurant details. Step 2: tables. Step 3: menu categories from a template. Step 4: staff and finish.
 * Only the restaurant admin can run it. Each step saves when submitted, so the wizard can be left and resumed.
 */

function qrrs_setup_templates() {
    return [
        'pizza'  => [ 'label' => 'Pizza shop',        'cats' => [ 'Pizza', 'Pasta', 'Burgers', 'Sides', 'Drinks', 'Desserts' ] ],
        'fast'   => [ 'label' => 'Fast food',         'cats' => [ 'Burgers', 'Fries & Sides', 'Combo', 'Drinks' ] ],
        'bangla' => [ 'label' => 'Bangla / Indian',   'cats' => [ 'Rice & Biryani', 'Curry', 'Bhuna & Roast', 'Grill', 'Bread', 'Drinks', 'Desserts' ] ],
    ];
}

add_action( 'admin_post_qrrs_setup_save', function () {
    if ( ! is_user_logged_in() || ! function_exists( 'qrrs_is_full_admin' ) || ! qrrs_is_full_admin() ) wp_die( 'Only the restaurant admin can run the setup.' );
    check_admin_referer( 'qrrs_setup_save' );
    global $wpdb;
    $rid  = intval( $_POST['restaurant_id'] ?? 0 );
    $step = intval( $_POST['step'] ?? 1 );
    $back = fn( $n, $ok = 1 ) => add_query_arg( [ 'tab' => 'settings', 'set' => 'setup', 'step' => $n, 'ok' => $ok ], home_url( '/restaurant-dashboard/' ) );
    if ( $rid <= 0 ) { wp_safe_redirect( $back( 1, 0 ) ); exit; }

    if ( 1 === $step ) {
        $name = sanitize_text_field( wp_unslash( $_POST['restaurant_name'] ?? '' ) );
        if ( '' === trim( $name ) ) { wp_safe_redirect( $back( 1, 0 ) ); exit; }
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
        wp_safe_redirect( $back( 2 ) ); exit;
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
        wp_safe_redirect( $back( 3 ) ); exit;
    }

    if ( 3 === $step ) {
        $tpl = qrrs_setup_templates();
        $key = sanitize_key( $_POST['template'] ?? '' );
        $names = [];
        if ( isset( $tpl[ $key ] ) ) {
            $names = $tpl[ $key ]['cats'];
        }
        $extra = array_filter( array_map( 'trim', explode( ',', sanitize_text_field( wp_unslash( $_POST['extra_cats'] ?? '' ) ) ) ) );
        $names = array_unique( array_merge( $names, $extra ) );
        foreach ( $names as $n ) {
            $n = substr( $n, 0, 255 );
            $exists = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}qrrs_categories WHERE restaurant_id = %d AND category_name = %s", $rid, $n ) );
            if ( $exists ) continue;
            $wpdb->insert( $wpdb->prefix . 'qrrs_categories', [
                'restaurant_id' => $rid, 'category_name' => $n, 'slug' => sanitize_title( $n ), 'image' => '' ] );
        }
        wp_safe_redirect( $back( 4 ) ); exit;
    }
    wp_safe_redirect( $back( 4 ) ); exit;
} );

function qrrs_setup_render( $restaurant_id ) {
    global $wpdb;
    $rid  = intval( $restaurant_id );
    $step = max( 1, min( 4, intval( $_GET['step'] ?? 1 ) ) );
    $ok   = $_GET['ok'] ?? '';
    $r    = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}qrrs_restaurants WHERE id = %d", $rid ) );
    $tables = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}qrrs_tables WHERE restaurant_id = %d", $rid ) );
    $cats   = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}qrrs_categories WHERE restaurant_id = %d", $rid ) );
    $staff  = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}qrrs_staff WHERE restaurant_id = %d AND status = 'active'", $rid ) );
    $inp = 'padding:10px 12px; border:1px solid #cbd5e1; border-radius:10px; font-size:14px; width:100%; box-sizing:border-box;';
    $lbl = 'font-size:12px; font-weight:700; color:#334155; display:block; margin-bottom:5px;';
    $steps = [ 1 => 'Restaurant', 2 => 'Tables', 3 => 'Menu', 4 => 'Staff & finish' ];
    $post  = fn( $inner ) => '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="margin:0;">'
        . '<input type="hidden" name="action" value="qrrs_setup_save"><input type="hidden" name="restaurant_id" value="' . $rid . '"><input type="hidden" name="step" value="' . $step . '">'
        . wp_nonce_field( 'qrrs_setup_save', '_wpnonce', true, false ) . $inner . '</form>';
    ?>
    <style>
    .sw-steps{display:flex;gap:8px;flex-wrap:wrap;margin-bottom:16px;}
    .sw-step{padding:8px 14px;border-radius:999px;font-size:13px;font-weight:700;text-decoration:none;border:1.5px solid #cbd5e1;color:#475569;background:#fff;}
    .sw-step.on{background:#0f172a;border-color:#0f172a;color:#fff;}
    .sw-step.done{border-color:#16a34a;color:#166534;}
    .sw-card{background:#fff;border:1px solid #e2e8f0;border-radius:16px;padding:20px;max-width:760px;}
    .sw-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:12px;}
    .sw-tpl{display:flex;align-items:center;gap:10px;padding:14px;border:1.5px solid #cbd5e1;border-radius:12px;cursor:pointer;font-weight:700;color:#0f172a;}
    .sw-tpl input{width:18px;height:18px;}
    .sw-tpl.on{border-color:#2563eb;background:#eff6ff;}
    </style>
    <div style="font-size:16px; font-weight:800; color:#0f172a; margin-bottom:4px;">Setup</div>
    <div style="font-size:13px; color:#64748b; margin-bottom:14px;">Set up a new restaurant step by step. You can leave and come back.</div>

    <div class="sw-steps">
        <?php foreach ( $steps as $n => $label ) :
            $done = ( $n === 1 && $r && $r->restaurant_name ) || ( $n === 2 && $tables > 0 ) || ( $n === 3 && $cats > 0 ) || ( $n === 4 && $staff > 0 );
            $url  = add_query_arg( [ 'tab' => 'settings', 'set' => 'setup', 'step' => $n ], home_url( '/restaurant-dashboard/' ) ); ?>
            <a class="sw-step <?php echo $n === $step ? 'on' : ( $done ? 'done' : '' ); ?>" href="<?php echo esc_url( $url ); ?>"><?php echo intval( $n ); ?>. <?php echo esc_html( $label ); ?><?php echo $done ? ' ✓' : ''; ?></a>
        <?php endforeach; ?>
    </div>

    <?php if ( '1' === $ok ) : ?><div style="background:#dcfce7; color:#166534; padding:10px 14px; border-radius:10px; margin-bottom:12px; max-width:760px;">Saved.</div>
    <?php elseif ( '0' === $ok ) : ?><div style="background:#fee2e2; color:#991b1b; padding:10px 14px; border-radius:10px; margin-bottom:12px; max-width:760px;">Please check the details and try again.</div><?php endif; ?>

    <div class="sw-card">
    <?php if ( 1 === $step ) :
        echo '<div style="font-size:15px; font-weight:800; margin-bottom:12px;">Step 1: Restaurant details</div>';
        echo $post( '<div class="sw-grid">
            <div><label style="' . $lbl . '">Restaurant name *</label><input type="text" name="restaurant_name" required maxlength="255" value="' . esc_attr( $r->restaurant_name ?? '' ) . '" style="' . $inp . '"></div>
            <div><label style="' . $lbl . '">Phone</label><input type="text" name="phone" maxlength="20" value="' . esc_attr( $r->phone ?? '' ) . '" style="' . $inp . '"></div>
            <div><label style="' . $lbl . '">BIN number</label><input type="text" name="bin_number" maxlength="100" value="' . esc_attr( $r->bin_number ?? '' ) . '" style="' . $inp . '"></div>
            <div><label style="' . $lbl . '">Currency symbol</label><input type="text" name="currency_symbol" maxlength="10" value="' . esc_attr( $r->currency_symbol ?? '৳' ) . '" style="' . $inp . '"></div>
            <div><label style="' . $lbl . '">VAT / Tax (%)</label><input type="number" step="0.01" min="0" max="100" name="tax_percent" value="' . esc_attr( $r->tax_percent ?? 0 ) . '" style="' . $inp . '"></div>
            <div><label style="' . $lbl . '">Service charge (%)</label><input type="number" step="0.01" min="0" max="100" name="service_charge_percent" value="' . esc_attr( $r->service_charge_percent ?? 0 ) . '" style="' . $inp . '"></div>
            <div><label style="' . $lbl . '">Kitchen mode</label><select name="kitchen_mode" style="' . $inp . '">
                <option value="active_kitchen"' . selected( $r->kitchen_mode ?? '', 'active_kitchen', false ) . '>Active kitchen (send orders to KOT)</option>
                <option value="ready_food"' . selected( $r->kitchen_mode ?? '', 'ready_food', false ) . '>Ready food (no cooking step)</option></select></div>
            <div><label style="' . $lbl . '">Kitchen counters / burners</label><input type="number" min="1" name="kitchen_capacity" value="' . esc_attr( $r->kitchen_capacity ?? 1 ) . '" style="' . $inp . '"></div>
            <div style="grid-column:1/-1;"><label style="' . $lbl . '">Address</label><textarea name="address" rows="2" style="' . $inp . '">' . esc_textarea( $r->address ?? '' ) . '</textarea></div>
        </div>
        <div style="margin-top:16px;"><button type="submit" style="padding:12px 22px; border:none; border-radius:10px; background:#16a34a; color:#fff; font-weight:800; cursor:pointer;">Save and next →</button></div>' );

    elseif ( 2 === $step ) :
        echo '<div style="font-size:15px; font-weight:800; margin-bottom:4px;">Step 2: Tables</div>';
        echo '<div style="font-size:13px; color:#64748b; margin-bottom:12px;">You have ' . intval( $tables ) . ' table(s) now. New tables are added after the existing ones.</div>';
        echo $post( '<div class="sw-grid">
            <div><label style="' . $lbl . '">How many tables to add</label><input type="number" name="table_count" min="0" max="200" value="10" style="' . $inp . '"></div>
            <div><label style="' . $lbl . '">Name prefix</label><input type="text" name="table_prefix" maxlength="20" value="T" style="' . $inp . '"></div>
            <div><label style="' . $lbl . '">Seats per table</label><input type="number" name="capacity" min="1" max="50" value="4" style="' . $inp . '"></div>
        </div>
        <div style="margin-top:16px; display:flex; gap:10px; flex-wrap:wrap;">
            <button type="submit" style="padding:12px 22px; border:none; border-radius:10px; background:#16a34a; color:#fff; font-weight:800; cursor:pointer;">Add tables and next →</button>
            <a href="' . esc_url( add_query_arg( [ 'tab' => 'settings', 'set' => 'setup', 'step' => 3 ], home_url( '/restaurant-dashboard/' ) ) ) . '" style="padding:12px 18px; border:1px solid #cbd5e1; border-radius:10px; color:#334155; text-decoration:none; font-weight:700;">Skip</a>
        </div>' );

    elseif ( 3 === $step ) :
        echo '<div style="font-size:15px; font-weight:800; margin-bottom:4px;">Step 3: Menu categories</div>';
        echo '<div style="font-size:13px; color:#64748b; margin-bottom:12px;">Pick a starting list. You can change every category later in Categories.</div>';
        $cards = '';
        foreach ( qrrs_setup_templates() as $k => $t ) {
            $cards .= '<label class="sw-tpl"><input type="radio" name="template" value="' . esc_attr( $k ) . '"' . ( $k === 'pizza' ? ' checked' : '' ) . '> ' . esc_html( $t['label'] ) . '<span style="font-size:11px; font-weight:600; color:#64748b;">' . esc_html( implode( ', ', $t['cats'] ) ) . '</span></label>';
        }
        echo $post( '<div class="sw-grid" style="grid-template-columns:1fr 1fr 1fr;">' . $cards . '</div>
        <div style="margin-top:14px;"><label style="' . $lbl . '">Extra categories (comma separated, optional)</label><input type="text" name="extra_cats" maxlength="500" placeholder="e.g. Salads, Soups" style="' . $inp . '"></div>
        <div style="margin-top:16px;"><button type="submit" style="padding:12px 22px; border:none; border-radius:10px; background:#16a34a; color:#fff; font-weight:800; cursor:pointer;">Add categories and next →</button></div>' );

    else :
        echo '<div style="font-size:15px; font-weight:800; margin-bottom:12px;">Step 4: Staff and finish</div>';
        echo '<div class="sw-grid" style="margin-bottom:14px;">
            <div style="padding:12px; background:#f8fafc; border-radius:10px;"><div style="font-size:12px; color:#64748b;">Tables</div><div style="font-size:22px; font-weight:800;">' . intval( $tables ) . '</div></div>
            <div style="padding:12px; background:#f8fafc; border-radius:10px;"><div style="font-size:12px; color:#64748b;">Categories</div><div style="font-size:22px; font-weight:800;">' . intval( $cats ) . '</div></div>
            <div style="padding:12px; background:#f8fafc; border-radius:10px;"><div style="font-size:12px; color:#64748b;">Active staff</div><div style="font-size:22px; font-weight:800;">' . intval( $staff ) . '</div></div>
        </div>';
        echo '<div style="font-size:13px; color:#334155; margin-bottom:14px;">Add the staff with their login and roles in the Staff page. Each person gets a login, and their role decides what they can open.</div>';
        echo '<a href="' . esc_url( add_query_arg( [ 'tab' => 'add-staff' ], home_url( '/restaurant-dashboard/' ) ) ) . '" style="display:inline-block; padding:12px 22px; border-radius:10px; background:#2563eb; color:#fff; font-weight:800; text-decoration:none;">Go to Staff →</a>';
        echo ' <a href="' . esc_url( add_query_arg( [ 'tab' => 'settings', 'set' => 'services' ], home_url( '/restaurant-dashboard/' ) ) ) . '" style="display:inline-block; margin-left:8px; padding:12px 18px; border:1px solid #cbd5e1; border-radius:10px; color:#334155; text-decoration:none; font-weight:700;">Connect WhatsApp / SMS</a>';
    endif; ?>
    </div>
    <?php
}