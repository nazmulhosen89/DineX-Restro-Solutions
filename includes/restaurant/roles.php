<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Roles and menu access, per restaurant.
 *  - A role has a name, a base login role (manager, waiter, kitchen, cashier), the menus it can open, and active on/off.
 *  - The restaurant admin creates, edits and turns roles on or off in Settings → Roles.
 *  - A staff member gets one role. Their login role follows the base role, their menus follow the role.
 */

$rl_css_rel = 'assets/css/roles-settings-pro.css';
if ( defined( 'QRRS_PLUGIN_DIR' ) && defined( 'QRRS_PLUGIN_URL' ) && file_exists( QRRS_PLUGIN_DIR . $rl_css_rel ) ) {
    wp_enqueue_style(
        'qrrs-roles-settings-pro',
        QRRS_PLUGIN_URL . $rl_css_rel,
        [],
        filemtime( QRRS_PLUGIN_DIR . $rl_css_rel )
    );
}

function qrrs_menu_catalog() {
    return [
        'take-order' => 'Take an Order',
        'orders'     => 'Order Management',
        'tables'     => 'Table Management',
        'rooms'      => 'Rooms',
        'billing'    => 'Billing & POS',
        'reports'    => 'Reports',
        'accounts'   => 'Accounts & HR',
        'categories' => 'Categories',
        'items'      => 'Items',
        'inventory'  => 'Inventory',
        'crm'        => 'CRM',
        'settings'   => 'Settings',
        'audit'      => 'Advanced Change Tracker',
        'backup'     => 'Backup',
    ];
}

function qrrs_menu_icons() {
    return [
        'take-order' => '📝',
        'orders'     => '📋',
        'tables'     => '🪑',
        'rooms'      => '🛏️',
        'billing'    => '💳',
        'reports'    => '📊',
        'accounts'   => '🏦',
        'categories' => '📁',
        'items'      => '🍽️',
        'inventory'  => '📦',
        'crm'        => '🛡️',
        'settings'   => '⚙️',
        'audit'      => '🕵️',
        'backup'     => '💾',
    ];
}

/** Actions inside the modules. Each one is checked on the server, not only hidden on screen. */
function qrrs_action_catalog() {
    return [
        'Order'     => [ 'order.create' => 'Take an order', 'order.edit' => 'Change items', 'order.cancel' => 'Cancel an order' ],
        'Billing'   => [ 'billing.settle' => 'Collect payment & settle', 'billing.discount' => 'Give a discount', 'billing.credit' => 'Sell on credit (বাকি)', 'billing.void' => 'Void or refund a bill' ],
        'Accounts'  => [ 'accounts.expense' => 'Record expenses', 'accounts.closing' => 'Close the day' ],
        'HR'        => [ 'hr.staff' => 'Manage staff', 'hr.leave' => 'Record leave', 'hr.salary' => 'Record salary' ],
        'Menu'      => [ 'menu.edit' => 'Change items, prices & offers' ],
        'Inventory' => [ 'inventory.edit' => 'Change stock' ],
        'Reports'   => [ 'reports.view' => 'View reports' ],
        'Settings'  => [ 'settings.roles' => 'Manage roles' ],
    ];
}

function qrrs_sensitive_actions() {
    return [
        'billing.discount',
        'billing.credit',
        'billing.void',
        'accounts.closing',
        'hr.staff',
        'hr.salary',
        'menu.edit',
        'settings.roles',
    ];
}

function qrrs_action_keys() {
    $keys = [];
    foreach ( qrrs_action_catalog() as $items ) { $keys = array_merge( $keys, array_keys( $items ) ); }
    return $keys;
}

function qrrs_default_actions( $base ) {
    $map = [
        'qr_manager' => [ 'order.create', 'order.edit', 'order.cancel', 'billing.settle', 'billing.discount', 'billing.credit', 'billing.void', 'accounts.expense', 'accounts.closing', 'hr.leave', 'menu.edit', 'inventory.edit', 'reports.view' ],
        'qr_waiter'  => [ 'order.create', 'order.edit' ],
        'qr_kitchen' => [],
        'qr_cashier' => [ 'billing.settle', 'billing.credit', 'accounts.expense', 'accounts.closing' ],
        'qr_support' => [],
    ];
    return $map[ $base ] ?? [];
}

/** The actions of a role. A role saved before actions existed uses the defaults of its login type. */
function qrrs_role_actions( $role ) {
    if ( ! $role ) return [];
    return isset( $role['actions'] ) ? (array) $role['actions'] : qrrs_default_actions( $role['base'] ?? '' );
}

/** Can the current user do this action? Full admins can do everything. */
function qrrs_can( $action ) {
    if ( ! is_user_logged_in() ) return false;
    if ( function_exists( 'qrrs_is_full_admin' ) && qrrs_is_full_admin() ) return true;
    $user = wp_get_current_user();
    $rid  = function_exists( 'qrrs_inventory_get_active_restaurant_id' ) ? intval( qrrs_inventory_get_active_restaurant_id() ) : 0;
    $role = qrrs_role_find( $rid, qrrs_user_role_key( $user ) );
    if ( ! $role || empty( $role['active'] ) ) return false;
    return in_array( $action, qrrs_role_actions( $role ), true );
}

/** Hides the forms and buttons of actions this role cannot use (the server checks them as well). */
function qrrs_hide_forms_script() {
    // [ field name, value ] ; value '*' means any value
    $map = [
        'accounts.expense' => [ [ 'action', 'qrrs_add_expense' ], [ 'action', 'qrrs_delete_expense' ] ],
        'accounts.closing' => [ [ 'action', 'qrrs_day_close' ] ],
        'hr.staff'         => [ [ 'action', 'qrrs_staff_pay_save' ], [ 'action', 'qrrs_staff_row_remove' ] ],
        'hr.leave'         => [ [ 'action', 'qrrs_leave_save' ], [ 'action', 'qrrs_leave_remove' ] ],
        'hr.salary'        => [ [ 'action', 'qrrs_salary_pay' ] ],
        'menu.edit'        => [ [ 'save_item_action', '*' ], [ 'action', 'qrrs_offer_save' ], [ 'action', 'qrrs_offer_delete' ] ],
        'inventory.edit'   => [ [ 'qrrs_inventory_action', '*' ] ],
    ];
    $hide = [];
    foreach ( $map as $perm => $pairs ) {
        if ( ! function_exists( 'qrrs_can' ) || ! qrrs_can( $perm ) ) $hide = array_merge( $hide, $pairs );
    }
    if ( empty( $hide ) ) return '';
    return '<script>(function(){ var P=' . wp_json_encode( $hide ) . '; P.forEach(function(p){ var sel=\'[name="\'+p[0]+\'"]\'+(p[1]===\'*\'?\'\':\'[value="\'+p[1]+\'"]\'); document.querySelectorAll(sel).forEach(function(i){ var f=i.form||i.closest(\'form\'); if(f) f.style.display=\'none\'; }); }); })();</script>';
}

/** Tick boxes for the actions, grouped by module (matching image_09b7b1.png). */
function qrrs_action_pills( $selected, $prefix = '' ) {
    $sel       = (array) $selected;
    $sensitive = qrrs_sensitive_actions();
    ob_start();
    foreach ( qrrs_action_catalog() as $module => $items ) :
        $total_in_mod = count( $items );
        $checked_cnt  = 0;
        foreach ( $items as $k => $label ) {
            if ( in_array( $k, $sel, true ) ) $checked_cnt++;
        }
        ?>
        <div class="rl-act-group" data-mod-group="<?php echo esc_attr( $module ); ?>">
            <div class="rl-act-group-head">
                <div>
                    <span class="rl-act-group-title"><?php echo esc_html( $module ); ?></span>
                    <span class="rl-act-group-count" data-mod-count><?php echo intval( $checked_cnt ) . ' of ' . intval( $total_in_mod ); ?></span>
                </div>
                <button type="button" class="rl-link-btn rl-mod-select-all">Select all</button>
            </div>
            <div class="rl-act-list">
                <?php foreach ( $items as $k => $label ) :
                    $on     = in_array( $k, $sel, true );
                    $is_sen = in_array( $k, $sensitive, true );
                    ?>
                    <label class="rl-act-item">
                        <span class="rl-act-left">
                            <input type="checkbox" name="actions[]" value="<?php echo esc_attr( $k ); ?>" <?php checked( $on ); ?>>
                            <span><?php echo esc_html( $label ); ?></span>
                        </span>
                        <?php if ( $is_sen ) : ?>
                            <span class="rl-sensitive-tag">Sensitive</span>
                        <?php endif; ?>
                    </label>
                <?php endforeach; ?>
            </div>
        </div>
    <?php endforeach;
    return ob_get_clean();
}

function qrrs_base_role_names() {
    return [
        'qr_manager' => 'Manager',
        'qr_waiter'  => 'Waiter',
        'qr_kitchen' => 'Kitchen',
        'qr_cashier' => 'Cashier',
        'qr_support' => 'Support staff (profile & attendance only)',
    ];
}

function qrrs_default_roles() {
    return [
        [
            'key'    => 'qr_manager',
            'name'   => 'Manager',
            'base'   => 'qr_manager',
            'active' => 1,
            'menus'  => [ 'take-order', 'orders', 'tables', 'billing', 'reports', 'categories', 'items', 'inventory', 'crm' ],
        ],
        [
            'key'    => 'qr_waiter',
            'name'   => 'Waiter',
            'base'   => 'qr_waiter',
            'active' => 1,
            'menus'  => [ 'take-order', 'orders', 'tables' ],
        ],
        [
            'key'    => 'qr_kitchen',
            'name'   => 'Kitchen',
            'base'   => 'qr_kitchen',
            'active' => 1,
            'menus'  => [ 'orders' ],
        ],
        [
            'key'    => 'qr_cashier',
            'name'   => 'Cashier',
            'base'   => 'qr_cashier',
            'active' => 1,
            'menus'  => [ 'orders', 'billing', 'accounts' ],
        ],
    ];
}

/** All roles of a restaurant (defaults are used until the admin changes them). */
function qrrs_roles_get( $restaurant_id ) {
    $list = get_option( 'qrrs_roles_' . intval( $restaurant_id ), null );
    return is_array( $list ) ? $list : qrrs_default_roles();
}

function qrrs_roles_put( $restaurant_id, array $list ) {
    update_option( 'qrrs_roles_' . intval( $restaurant_id ), array_values( $list ) );
}

function qrrs_role_find( $restaurant_id, $key ) {
    foreach ( qrrs_roles_get( $restaurant_id ) as $r ) {
        if ( $r['key'] === $key ) return $r;
    }
    return null;
}

/** The WordPress login role behind a role key. */
function qrrs_role_base( $restaurant_id, $key ) {
    if ( 'qr_restaurant_admin' === $key ) return 'qr_restaurant_admin';
    $r = qrrs_role_find( $restaurant_id, $key );
    return $r ? $r['base'] : 'qr_waiter';
}

/** The role key of a user (set on the staff form); falls back to the WordPress role. */
function qrrs_user_role_key( $user ) {
    $k = (string) get_user_meta( $user->ID, 'qrrs_role_key', true );
    if ( $k !== '' ) return $k;
    foreach ( [ 'qr_manager', 'qr_waiter', 'qr_kitchen', 'qr_cashier', 'qr_support' ] as $base ) {
        if ( in_array( $base, (array) $user->roles, true ) ) return $base;
    }
    return '';
}

/** Can the current user open this menu? Full admins can open everything. */
function qrrs_menu_allowed( $tab ) {
    if ( ! is_user_logged_in() ) return false;
    if ( function_exists( 'qrrs_is_full_admin' ) && qrrs_is_full_admin() ) return true;
    $user = wp_get_current_user();
    $rid  = function_exists( 'qrrs_inventory_get_active_restaurant_id' ) ? intval( qrrs_inventory_get_active_restaurant_id() ) : 0;
    $role = qrrs_role_find( $rid, qrrs_user_role_key( $user ) );
    if ( ! $role || empty( $role['active'] ) ) return false;
    return in_array( $tab, (array) $role['menus'], true );
}

/** Is the page (tab) open for this user? Used before a page is drawn. */
function qrrs_tab_allowed( $tab ) {
    if ( in_array( $tab, [ 'profile', 'denied' ], true ) ) return true;
    // every restaurant system user can see their own attendance
    if ( 'attendance' === $tab ) return function_exists( 'qrrs_is_system_user_only' ) && qrrs_is_system_user_only();
    if ( in_array( $tab, [ 'restaurants', 'license' ], true ) ) return function_exists( 'qrrs_is_full_admin' ) && qrrs_is_full_admin();
    if ( in_array( $tab, [ 'add-staff', 'online-settings', 'roles', 'offers', 'services', 'setup', 'menu-import' ], true ) ) return qrrs_menu_allowed( 'settings' );
    if ( 'closing' === $tab ) return qrrs_menu_allowed( 'accounts' );
    return qrrs_menu_allowed( $tab );
}

add_action( 'admin_post_qrrs_role_save', function () {
    if ( ! is_user_logged_in() || ! function_exists( 'qrrs_is_full_admin' ) || ! qrrs_is_full_admin() ) wp_die( 'Not allowed.' );
    check_admin_referer( 'qrrs_role_save' );
    $rid     = intval( $_POST['restaurant_id'] ?? 0 );
    $key     = sanitize_key( $_POST['role_key'] ?? '' );
    $name    = sanitize_text_field( wp_unslash( $_POST['name'] ?? '' ) );
    $base    = in_array( $_POST['base'] ?? '', array_keys( qrrs_base_role_names() ), true ) ? $_POST['base'] : 'qr_waiter';
    $menus   = array_values( array_intersect( array_map( 'sanitize_key', (array) ( $_POST['menus'] ?? [] ) ), array_keys( qrrs_menu_catalog() ) ) );
    $active  = ! empty( $_POST['active'] ) ? 1 : 0;
    $actions = array_values( array_intersect( array_map( 'sanitize_key', (array) ( $_POST['actions'] ?? [] ) ), qrrs_action_keys() ) );
    $back    = add_query_arg( [ 'tab' => 'settings', 'set' => 'roles' ], home_url( '/restaurant-dashboard/' ) );

    if ( $rid <= 0 || '' === trim( $name ) ) {
        wp_safe_redirect( add_query_arg( 'rl', 'bad', $back ) );
        exit;
    }

    $list  = qrrs_roles_get( $rid );
    $row   = [
        'key'     => $key ?: 'r_' . substr( md5( uniqid( '', true ) ), 0, 8 ),
        'name'    => substr( $name, 0, 60 ),
        'base'    => $base,
        'active'  => $active,
        'menus'   => $menus,
        'actions' => $actions,
    ];
    $found = false;
    foreach ( $list as $i => $r ) {
        if ( $r['key'] === $row['key'] ) {
            $list[ $i ] = $row;
            $found      = true;
        }
    }
    if ( ! $found ) $list[] = $row;
    qrrs_roles_put( $rid, $list );

    if ( function_exists( 'qrrs_audit' ) ) {
        qrrs_audit( $found ? 'role_updated' : 'role_added', 'role', 0, [ 'name' => $row['name'], 'menus' => $menus, 'active' => $active ], $rid );
    }
    wp_safe_redirect( add_query_arg( 'rl', 'saved', $back ) );
    exit;
} );

function qrrs_role_staff_counts( $restaurant_id ) {
    $counts = [];
    if ( ! function_exists( 'get_users' ) ) return $counts;
    $user_ids = get_users( [ 'fields' => 'ID' ] );
    foreach ( (array) $user_ids as $uid ) {
        $uid   = intval( $uid );
        $rk    = (string) get_user_meta( $uid, 'qrrs_role_key', true );
        $u_obj = ( '' === $rk && function_exists( 'get_userdata' ) ) ? get_userdata( $uid ) : null;
        if ( '' === $rk && $u_obj && is_array( $u_obj->roles ) ) {
            foreach ( [ 'qr_manager', 'qr_waiter', 'qr_kitchen', 'qr_cashier', 'qr_support' ] as $b ) {
                if ( in_array( $b, $u_obj->roles, true ) ) {
                    $rk = $b;
                    break;
                }
            }
        }
        if ( '' !== $rk ) {
            $counts[ $rk ] = ( $counts[ $rk ] ?? 0 ) + 1;
        }
    }
    return $counts;
}

function qrrs_roles_render( $restaurant_id ) {
    global $wpdb;
    $rid       = intval( $restaurant_id );
    $roles     = qrrs_roles_get( $rid );
    $cat       = qrrs_menu_catalog();
    $icons     = qrrs_menu_icons();
    $bases     = qrrs_base_role_names();
    $st        = sanitize_key( $_GET['rl'] ?? '' );
    $res_name  = $wpdb->get_var( $wpdb->prepare( "SELECT restaurant_name FROM {$wpdb->prefix}qrrs_restaurants WHERE id = %d", $rid ) );
    $staff_map = qrrs_role_staff_counts( $rid );

    $active_roles_count = 0;
    $total_staff_count  = 0;
    foreach ( $roles as $r ) {
        if ( ! empty( $r['active'] ) ) $active_roles_count++;
        $total_staff_count += intval( $staff_map[ $r['key'] ] ?? 0 );
    }

    $templates = [
        'qr_manager' => [
            'base'    => 'qr_manager',
            'menus'   => [ 'take-order', 'orders', 'tables', 'billing', 'reports', 'categories', 'items', 'inventory', 'crm' ],
            'actions' => qrrs_default_actions( 'qr_manager' ),
        ],
        'qr_waiter'  => [
            'base'    => 'qr_waiter',
            'menus'   => [ 'take-order', 'orders', 'tables' ],
            'actions' => qrrs_default_actions( 'qr_waiter' ),
        ],
        'qr_cashier' => [
            'base'    => 'qr_cashier',
            'menus'   => [ 'orders', 'billing', 'accounts' ],
            'actions' => qrrs_default_actions( 'qr_cashier' ),
        ],
        'qr_kitchen' => [
            'base'    => 'qr_kitchen',
            'menus'   => [ 'orders' ],
            'actions' => qrrs_default_actions( 'qr_kitchen' ),
        ],
    ];

    $login_cards = [
        'qr_manager' => [ 'title' => 'Manager', 'sub' => 'Full back office' ],
        'qr_waiter'  => [ 'title' => 'Waiter', 'sub' => 'Floor and orders' ],
        'qr_kitchen' => [ 'title' => 'Kitchen', 'sub' => 'Kitchen screen' ],
        'qr_cashier' => [ 'title' => 'Cashier', 'sub' => 'Billing and cash' ],
        'qr_support' => [ 'title' => 'Support staff', 'sub' => 'Own profile and attendance' ],
    ];

    $roles_payload = [];
    foreach ( $roles as $r ) {
        $roles_payload[ $r['key'] ] = [
            'key'     => $r['key'],
            'name'    => $r['name'],
            'base'    => $r['base'],
            'active'  => ! empty( $r['active'] ) ? 1 : 0,
            'menus'   => array_values( (array) ( $r['menus'] ?? [] ) ),
            'actions' => array_values( qrrs_role_actions( $r ) ),
        ];
    }
    ?>
    <div class="rl-pro-wrap" id="rl-pro-app">
        <div class="rl-head">
            <div>
                <h2>Roles &amp; menu access</h2>
                <p>Decide what each role can open and do at <strong><?php echo esc_html( $res_name ? wp_unslash( $res_name ) : 'this outlet' ); ?></strong>.</p>
            </div>
            <button type="button" class="rl-add-btn" id="rl-open-add">+ Add role</button>
        </div>

        <?php if ( 'saved' === $st ) : ?>
            <div class="rl-alert ok">Role saved.</div>
        <?php elseif ( 'bad' === $st ) : ?>
            <div class="rl-alert err">Enter a role name.</div>
        <?php endif; ?>

        <div class="rl-stats">
            <div class="rl-stat">
                <b><?php echo intval( count( $roles ) ); ?></b>
                <span>Roles</span>
            </div>
            <div class="rl-stat">
                <b><?php echo intval( $active_roles_count ); ?></b>
                <span>Active</span>
            </div>
            <div class="rl-stat">
                <b><?php echo intval( $total_staff_count ); ?></b>
                <span>Staff with a role</span>
            </div>
        </div>

        <div class="rl-grid">
            <?php foreach ( $roles as $r ) :
                $is_on      = ! empty( $r['active'] );
                $r_menus    = (array) ( $r['menus'] ?? [] );
                $r_actions  = qrrs_role_actions( $r );
                $r_staff    = intval( $staff_map[ $r['key'] ] ?? 0 );
                $base_label = $bases[ $r['base'] ] ?? $r['base'];
                ?>
                <div class="rl-role-card <?php echo $is_on ? '' : 'is-inactive'; ?>">
                    <div class="rl-card-top">
                        <div>
                            <h3 class="rl-role-title"><?php echo esc_html( $r['name'] ); ?></h3>
                            <div class="rl-role-sub">Login: <?php echo esc_html( $base_label ); ?></div>
                        </div>
                        <span class="rl-status-badge <?php echo $is_on ? 'active' : 'inactive'; ?>">
                            <?php echo $is_on ? 'Active' : 'Inactive'; ?>
                        </span>
                    </div>

                    <div class="rl-metrics">
                        <div class="rl-metric">
                            <b><?php echo intval( count( $r_menus ) ); ?></b>
                            <span>Menus</span>
                        </div>
                        <div class="rl-metric">
                            <b><?php echo intval( count( $r_actions ) ); ?></b>
                            <span>Actions</span>
                        </div>
                        <div class="rl-metric">
                            <b><?php echo intval( $r_staff ); ?></b>
                            <span>Staff</span>
                        </div>
                    </div>

                    <div class="rl-icon-matrix" aria-label="Menu access icons">
                        <?php foreach ( $cat as $mk => $ml ) :
                            $has_m = in_array( $mk, $r_menus, true );
                            $ico   = $icons[ $mk ] ?? '•';
                            ?>
                            <span class="rl-menu-ico <?php echo $has_m ? 'on' : ''; ?>" title="<?php echo esc_attr( $ml . ( $has_m ? ' (Allowed)' : ' (Restricted)' ) ); ?>">
                                <?php echo esc_html( $ico ); ?>
                            </span>
                        <?php endforeach; ?>
                    </div>

                    <div class="rl-card-foot">
                        <button type="button" class="rl-edit-btn rl-open-edit" data-role-key="<?php echo esc_attr( $r['key'] ); ?>">Edit</button>

                        <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="rl-quick-toggle-form" style="margin:0;">
                            <input type="hidden" name="action" value="qrrs_role_save">
                            <input type="hidden" name="restaurant_id" value="<?php echo intval( $rid ); ?>">
                            <input type="hidden" name="role_key" value="<?php echo esc_attr( $r['key'] ); ?>">
                            <input type="hidden" name="name" value="<?php echo esc_attr( $r['name'] ); ?>">
                            <input type="hidden" name="base" value="<?php echo esc_attr( $r['base'] ); ?>">
                            <?php foreach ( $r_menus as $m_item ) : ?>
                                <input type="hidden" name="menus[]" value="<?php echo esc_attr( $m_item ); ?>">
                            <?php endforeach; ?>
                            <?php foreach ( $r_actions as $a_item ) : ?>
                                <input type="hidden" name="actions[]" value="<?php echo esc_attr( $a_item ); ?>">
                            <?php endforeach; ?>
                            <?php wp_nonce_field( 'qrrs_role_save' ); ?>

                            <label class="rl-toggle-wrap">
                                <span>Active</span>
                                <span class="rl-switch">
                                    <input type="checkbox" class="rl-quick-active-cb" name="active" value="1" <?php checked( $is_on ); ?>>
                                    <span class="rl-slider"></span>
                                </span>
                            </label>
                        </form>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>

        <!-- Scrim & Slide-in Drawer -->
        <div class="rl-scrim" id="rl-scrim"></div>
        <aside class="rl-drawer" id="rl-drawer" role="dialog" aria-modal="true" aria-labelledby="rl-drawer-title">
            <div class="rl-drawer-head">
                <h3 id="rl-drawer-title">Add role</h3>
                <button type="button" class="rl-close-btn" id="rl-close-drawer" aria-label="Close">×</button>
            </div>

            <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" id="rl-drawer-form" class="rl-drawer-body">
                <input type="hidden" name="action" value="qrrs_role_save">
                <input type="hidden" name="restaurant_id" value="<?php echo intval( $rid ); ?>">
                <input type="hidden" name="role_key" id="rl_f_key" value="">
                <?php wp_nonce_field( 'qrrs_role_save' ); ?>

                <div>
                    <div class="rl-sec-label">Role</div>
                    <label class="rl-field-label" for="rl_f_name">Role name *</label>
                    <input type="text" class="rl-input" id="rl_f_name" name="name" required maxlength="60" placeholder="e.g. Assistant Manager">
                </div>

                <div>
                    <label class="rl-field-label">Login type</label>
                    <input type="hidden" name="base" id="rl_f_base" value="qr_waiter">
                    <div class="rl-login-grid" id="rl-login-cards">
                        <?php foreach ( $login_cards as $bk => $card ) : ?>
                            <button type="button" class="rl-login-opt" data-base="<?php echo esc_attr( $bk ); ?>">
                                <b><?php echo esc_html( $card['title'] ); ?></b>
                                <span><?php echo esc_html( $card['sub'] ); ?></span>
                            </button>
                        <?php endforeach; ?>
                    </div>
                    <div class="rl-help-note">Login type sets the WordPress level. The menus and actions below decide what the person can actually do.</div>
                </div>

                <div class="rl-active-row">
                    <div>
                        <b>Active</b>
                        <span>Inactive roles lock out everyone who has them</span>
                    </div>
                    <label class="rl-switch">
                        <input type="checkbox" name="active" id="rl_f_active" value="1" checked>
                        <span class="rl-slider"></span>
                    </label>
                </div>

                <div>
                    <div class="rl-sec-label">Start from a template</div>
                    <div class="rl-tpl-row">
                        <button type="button" class="rl-tpl-btn" data-tpl="qr_manager">Manager</button>
                        <button type="button" class="rl-tpl-btn" data-tpl="qr_waiter">Waiter</button>
                        <button type="button" class="rl-tpl-btn" data-tpl="qr_cashier">Cashier</button>
                        <button type="button" class="rl-tpl-btn" data-tpl="qr_kitchen">Kitchen</button>
                    </div>
                </div>

                <div>
                    <div class="rl-sec-head">
                        <div class="rl-sec-label" style="margin:0;">Menus this role can open</div>
                        <button type="button" class="rl-link-btn" id="rl-select-all-menus">Select all</button>
                    </div>
                    <div class="rl-menu-grid" id="rl-drawer-menus">
                        <?php foreach ( $cat as $mk => $ml ) :
                            $ico = $icons[ $mk ] ?? '•';
                            ?>
                            <label class="rl-menu-tile" data-menu-key="<?php echo esc_attr( $mk ); ?>">
                                <span><?php echo esc_html( $ico . ' ' . $ml ); ?></span>
                                <input type="checkbox" name="menus[]" value="<?php echo esc_attr( $mk ); ?>">
                            </label>
                        <?php endforeach; ?>
                    </div>
                </div>

                <div>
                    <div class="rl-sec-label">What this role can do</div>
                    <div id="rl-drawer-actions">
                        <?php echo qrrs_action_pills( [] ); ?>
                    </div>
                </div>

                <div class="rl-summary-box">
                    <div class="rl-sec-label">Summary</div>
                    <div class="rl-summary-msg is-empty" id="rl-summary-msg">
                        This role cannot open any menu yet. Pick menus above or start from a template.
                    </div>
                </div>
            </form>

            <div class="rl-drawer-foot">
                <span class="rl-foot-note">Changes apply when staff reload the dashboard</span>
                <div class="rl-foot-actions">
                    <button type="button" class="rl-cancel-btn" id="rl-cancel-drawer">Cancel</button>
                    <button type="submit" form="rl-drawer-form" class="rl-save-btn" id="rl-submit-role">Save role</button>
                </div>
            </div>
        </aside>
    </div>

    <script>
    jQuery(function($){
        var ROLES_DATA = <?php echo wp_json_encode( $roles_payload ); ?>;
        var TEMPLATES  = <?php echo wp_json_encode( $templates ); ?>;

        function parseRgbBrightness(colorStr) {
            if (!colorStr || colorStr === "transparent" || colorStr === "rgba(0, 0, 0, 0)") return null;
            var m = colorStr.match(/rgba?\((\d+),\s*(\d+),\s*(\d+)(?:,\s*([0-9.]+))?\)/i);
            if (!m) return null;
            if (m[4] !== undefined && parseFloat(m[4]) === 0) return null;
            return (parseInt(m[1], 10) * 299 + parseInt(m[2], 10) * 587 + parseInt(m[3], 10) * 114) / 1000;
        }

        function detectDarkMode() {
            var app = document.getElementById("rl-pro-app");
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

        function syncRlTheme() {
            $("#rl-pro-app").toggleClass("is-dark-theme", detectDarkMode());
        }
        syncRlTheme();
        $(window).on("load", syncRlTheme);
        $(document).on("click", function(){ setTimeout(syncRlTheme, 60); });

        function setLoginBase(base) {
            var val = base || "qr_waiter";
            $("#rl_f_base").val(val);
            $("#rl-login-cards .rl-login-opt").each(function(){
                $(this).toggleClass("on", $(this).attr("data-base") === val);
            });
        }

        function syncDrawerUI() {
            var pickedMenus = [];
            $("#rl-drawer-menus .rl-menu-tile").each(function(){
                var isOn = $(this).find("input[type='checkbox']").is(":checked");
                $(this).toggleClass("on", isOn);
                if (isOn) {
                    var labelTxt = $(this).find("span").first().text().trim();
                    pickedMenus.push(labelTxt);
                }
            });

            var totalActCount = 0;
            $("#rl-drawer-actions .rl-act-group").each(function(){
                var $grp = $(this);
                var $boxes = $grp.find("input[name='actions[]']");
                var checkedInGrp = $boxes.filter(":checked").length;
                totalActCount += checkedInGrp;
                $grp.find("[data-mod-count]").text(checkedInGrp + " of " + $boxes.length);
            });

            var roleTitle = ($("#rl_f_name").val() || "").trim() || "This role";
            var $sum = $("#rl-summary-msg");
            if (pickedMenus.length === 0) {
                $sum.addClass("is-empty").text("This role cannot open any menu yet. Pick menus above or start from a template.");
            } else {
                $sum.removeClass("is-empty").text(
                    roleTitle + " can open " + pickedMenus.length + " menu(s) (" + pickedMenus.join(", ") + ") and perform " + totalActCount + " action(s)."
                );
            }
        }

        function openDrawer(mode, roleKey) {
            $("#rl-drawer-form")[0].reset();
            $("#rl-drawer-menus input[type='checkbox']").prop("checked", false);
            $("#rl-drawer-actions input[type='checkbox']").prop("checked", false);

            if (mode === "edit" && roleKey && ROLES_DATA[roleKey]) {
                var r = ROLES_DATA[roleKey];
                $("#rl-drawer-title").text("Edit role");
                $("#rl_f_key").val(r.key);
                $("#rl_f_name").val(r.name);
                $("#rl_f_active").prop("checked", Boolean(r.active));
                setLoginBase(r.base);

                (r.menus || []).forEach(function(mk){
                    $("#rl-drawer-menus input[name='menus[]'][value='" + mk + "']").prop("checked", true);
                });
                (r.actions || []).forEach(function(ak){
                    $("#rl-drawer-actions input[name='actions[]'][value='" + ak + "']").prop("checked", true);
                });
            } else {
                $("#rl-drawer-title").text("Add role");
                $("#rl_f_key").val("");
                $("#rl_f_name").val("");
                $("#rl_f_active").prop("checked", true);
                setLoginBase("qr_waiter");
            }

            syncDrawerUI();
            $("#rl-scrim").addClass("show");
            $("#rl-drawer").addClass("open");
            setTimeout(function(){ $("#rl_f_name").trigger("focus"); }, 120);
        }

        function closeDrawer() {
            $("#rl-drawer").removeClass("open");
            $("#rl-scrim").removeClass("show");
        }

        $("#rl-open-add").on("click", function(){ openDrawer("add", ""); });
        $(".rl-open-edit").on("click", function(){ openDrawer("edit", $(this).attr("data-role-key")); });
        $("#rl-close-drawer, #rl-cancel-drawer, #rl-scrim").on("click", closeDrawer);

        $(document).on("keydown", function(e){
            if (e.key === "Escape" && $("#rl-drawer").hasClass("open")) closeDrawer();
        });

        $("#rl-login-cards .rl-login-opt").on("click", function(){
            setLoginBase($(this).attr("data-base"));
        });

        $(".rl-tpl-btn").on("click", function(){
            var tplKey = $(this).attr("data-tpl");
            var tpl = TEMPLATES[tplKey];
            if (!tpl) return;
            setLoginBase(tpl.base);
            $("#rl-drawer-menus input[type='checkbox']").prop("checked", false);
            $("#rl-drawer-actions input[type='checkbox']").prop("checked", false);
            (tpl.menus || []).forEach(function(mk){
                $("#rl-drawer-menus input[name='menus[]'][value='" + mk + "']").prop("checked", true);
            });
            (tpl.actions || []).forEach(function(ak){
                $("#rl-drawer-actions input[name='actions[]'][value='" + ak + "']").prop("checked", true);
            });
            syncDrawerUI();
        });

        $("#rl-select-all-menus").on("click", function(){
            var $boxes = $("#rl-drawer-menus input[type='checkbox']");
            var allChecked = $boxes.length > 0 && $boxes.filter(":checked").length === $boxes.length;
            $boxes.prop("checked", !allChecked);
            syncDrawerUI();
        });

        $(".rl-mod-select-all").on("click", function(){
            var $boxes = $(this).closest(".rl-act-group").find("input[name='actions[]']");
            var allChecked = $boxes.length > 0 && $boxes.filter(":checked").length === $boxes.length;
            $boxes.prop("checked", !allChecked);
            syncDrawerUI();
        });

        $(document).on("change input", "#rl-drawer-menus input[type='checkbox'], #rl-drawer-actions input[type='checkbox'], #rl_f_name", syncDrawerUI);

        $(".rl-quick-active-cb").on("change", function(){
            $(this).closest("form.rl-quick-toggle-form").trigger("submit");
        });
    });
    </script>
    <?php
}