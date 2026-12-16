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
        'profile'     => 'My Profile',
        'attendance'  => 'Attendance',
        'take-order' => 'Take an Order',
        'orders'     => 'Order Management',
        'tables'     => 'Table Management',
        'rooms'      => 'Rooms',
        'billing'    => 'Billing & POS',
        'reports'    => 'Reports',
        'reports.overview' => 'Reports › Overview',
        'reports.sales'    => 'Reports › Sales',
        'reports.orders'   => 'Reports › Orders',
        'reports.items'    => 'Reports › Items',
        'reports.kitchen'  => 'Reports › Kitchen',
        'reports.staff'    => 'Reports › Staff',
        'reports.payment'  => 'Reports › Payment',
        'reports.tax'      => 'Reports › VAT / Tax',
        'reports.profit'   => 'Reports › Profit & Loss',
        'accounts'   => 'Accounts & HR',
        'accounts.expenses'  => 'Accounts & HR › Expenses',
        'accounts.suppliers' => 'Accounts & HR › Suppliers',
        'accounts.customers' => 'Accounts & HR › Customer Due',
        'accounts.closing'   => 'Accounts & HR › Daily Closing',
        'accounts.hr'        => 'Accounts & HR › HR Overview',
        'categories' => 'Categories',
        'items'      => 'Items',
        'inventory'  => 'Inventory',
        'inventory.overview'        => 'Inventory › Overview',
        'inventory.items'           => 'Inventory › Raw Materials',
        'inventory.suppliers'       => 'Inventory › Suppliers',
        'inventory.reports'         => 'Inventory › Reports',
        'inventory.stocktake'       => 'Inventory › Stocktake',
        'inventory.variant-recipes' => 'Inventory › Variant Recipes',
        'inventory.menu-options'    => 'Inventory › Menu Options',
        'inventory.stock-in'        => 'Inventory › Stock In',
        'inventory.stock-out'       => 'Inventory › Stock Out',
        'inventory.requisitions'    => 'Inventory › Requisitions',
        'inventory.wastage'         => 'Inventory › Wastage',
        'inventory.low-stock'       => 'Inventory › Low Stock',
        'inventory.ledger'          => 'Inventory › Stock Ledger',
        'crm'        => 'CRM',
        'settings'   => 'Settings',
        'settings.restaurants' => 'Settings › Restaurants (Project Super Admin only)',
        'settings.staff'       => 'Settings › Staff',
        'settings.online'      => 'Settings › Online & Delivery',
        'settings.offers'      => 'Settings › Offers',
        'settings.roles'       => 'Settings › Roles',
        'settings.services'    => 'Settings › Services',
        'settings.setup'       => 'Settings › Setup',
        'settings.menu-import' => 'Settings › Menu Import',
        'settings.license'     => 'Settings › License (Project Super Admin only)',
        'audit'      => 'Advanced Change Tracker',
        'backup'     => 'Backup (Project Super Admin only)',
    ];
}

function qrrs_menu_parent_map() {
    $map = [];
    foreach ( [ 'reports', 'accounts', 'inventory', 'settings' ] as $parent ) {
        foreach ( array_keys( qrrs_menu_catalog() ) as $key ) {
            if ( 0 === strpos( $key, $parent . '.' ) ) $map[ $key ] = $parent;
        }
    }
    return $map;
}

function qrrs_protected_menu_keys() {
    return [ 'settings.restaurants', 'settings.license', 'backup' ];
}

function qrrs_menu_role_defaults( $base ) {
    $all = array_values( array_diff( array_keys( qrrs_menu_catalog() ), qrrs_protected_menu_keys() ) );
    $defaults = [
        'qr_restaurant_admin' => $all,
        'qr_outlet_admin' => array_values( array_diff( $all, [ 'settings', 'settings.roles', 'settings.staff', 'settings.setup', 'settings.menu-import', 'audit' ] ) ),
        'qr_manager' => [ 'profile', 'attendance', 'take-order', 'orders', 'tables', 'rooms', 'billing', 'reports', 'reports.sales', 'reports.orders', 'reports.items', 'reports.kitchen', 'reports.staff', 'reports.payment', 'reports.tax', 'reports.profit', 'accounts', 'accounts.expenses', 'accounts.suppliers', 'accounts.customers', 'accounts.closing', 'accounts.hr', 'categories', 'items', 'inventory', 'inventory.overview', 'inventory.items', 'inventory.suppliers', 'inventory.reports', 'inventory.stocktake', 'inventory.variant-recipes', 'inventory.menu-options', 'inventory.stock-in', 'inventory.stock-out', 'inventory.requisitions', 'inventory.wastage', 'inventory.low-stock', 'inventory.ledger', 'crm' ],
        'qr_waiter' => [ 'profile', 'attendance', 'take-order', 'orders', 'tables' ],
        'qr_kitchen' => [ 'profile', 'attendance', 'orders' ],
    ];
    return $defaults[ $base ] ?? [];
}

function qrrs_menu_icons() {
    $icons = [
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
    foreach ( qrrs_menu_catalog() as $key => $label ) {
        if ( ! isset( $icons[ $key ] ) ) {
            $parent = qrrs_menu_parent_map()[ $key ] ?? '';
            $icons[ $key ] = $icons[ $parent ] ?? '↳';
        }
    }
    return $icons;
}

/** Actions inside the modules. Each one is checked on the server, not only hidden on screen. */
function qrrs_action_catalog() {
    return [
        'Order'     => [ 'order.create' => 'Take an order', 'order.edit' => 'Change items', 'order.cancel' => 'Cancel an order', 'order.status' => 'Change order status' ],
        'Billing'   => [ 'billing.settle' => 'Collect payment & settle', 'billing.discount' => 'Give a discount', 'billing.credit' => 'Sell on credit (বাকি)', 'billing.void' => 'Void or refund a bill', 'billing.payment_remove' => 'Remove a payment line' ],
        'Accounts'  => [ 'accounts.expense' => 'Record and remove expenses', 'accounts.closing' => 'Close the day', 'accounts.closing.reopen' => 'Reopen a closed day', 'accounts.supplier.manage' => 'Manage account suppliers', 'accounts.customer.manage' => 'Manage customer dues' ],
        'HR'        => [ 'hr.staff' => 'Manage staff', 'hr.leave' => 'Manage leave', 'hr.salary' => 'Record salary', 'hr.attendance' => 'Manage attendance' ],
        'Menu'      => [ 'menu.edit' => 'Change items, categories, prices & offers', 'menu.import' => 'Import menu items', 'offers.manage' => 'Create and change offers' ],
        'Inventory' => [ 'inventory.edit' => 'Change stock and materials', 'inventory.purchase' => 'Manage stock purchases', 'inventory.supplier.manage' => 'Manage inventory suppliers', 'inventory.stocktake' => 'Perform stocktake', 'inventory.wastage' => 'Record wastage', 'inventory.requisition' => 'Manage requisitions' ],
        'Tables & Rooms' => [ 'tables.manage' => 'Create and manage tables', 'rooms.manage' => 'Manage rooms' ],
        'CRM'        => [ 'crm.manage' => 'Manage customers and CRM data' ],
        'Settings'   => [ 'settings.online.manage' => 'Change online ordering settings', 'settings.roles' => 'Manage roles and their access', 'settings.services' => 'Change enabled services', 'settings.setup' => 'Run restaurant setup' ],
        'Reports'   => [ 'reports.view' => 'View reports' ],
        'Project only' => [ 'restaurant.manage' => 'Create, edit, or delete outlets (Project Super Admin only)', 'staff.admin_accounts' => 'Create or reassign admin accounts (Project Super Admin only)', 'system.backup' => 'Back up or restore the project (Project Super Admin only)' ],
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
        'menu.import',
        'billing.payment_remove',
        'accounts.closing.reopen',
        'staff.admin_accounts',
        'restaurant.manage',
        'system.backup',
        'settings.roles',
        'settings.services',
        'settings.setup',
    ];
}

function qrrs_protected_action_keys() {
    return [ 'restaurant.manage', 'staff.admin_accounts', 'system.backup' ];
}

function qrrs_action_keys() {
    $keys = [];
    foreach ( qrrs_action_catalog() as $items ) { $keys = array_merge( $keys, array_keys( $items ) ); }
    return $keys;
}

function qrrs_default_actions( $base ) {
    $map = [
        'qr_manager' => [ 'order.create', 'order.edit', 'order.cancel', 'order.status', 'billing.settle', 'billing.discount', 'billing.credit', 'billing.void', 'accounts.expense', 'accounts.closing', 'accounts.closing.reopen', 'accounts.supplier.manage', 'accounts.customer.manage', 'hr.leave', 'hr.attendance', 'menu.edit', 'offers.manage', 'inventory.edit', 'inventory.purchase', 'inventory.supplier.manage', 'inventory.stocktake', 'inventory.wastage', 'inventory.requisition', 'crm.manage', 'tables.manage', 'rooms.manage', 'reports.view' ],
        'qr_outlet_admin' => [ 'order.create', 'order.edit', 'order.cancel', 'order.status', 'billing.settle', 'billing.discount', 'billing.credit', 'billing.void', 'billing.payment_remove', 'accounts.expense', 'accounts.closing', 'accounts.closing.reopen', 'accounts.supplier.manage', 'accounts.customer.manage', 'hr.staff', 'hr.leave', 'hr.salary', 'hr.attendance', 'menu.edit', 'offers.manage', 'inventory.edit', 'inventory.purchase', 'inventory.supplier.manage', 'inventory.stocktake', 'inventory.wastage', 'inventory.requisition', 'crm.manage', 'tables.manage', 'rooms.manage', 'reports.view' ],
        'qr_waiter'  => [ 'order.create', 'order.edit', 'order.status', 'tables.manage' ],
        'qr_kitchen' => [ 'order.status' ],
        'qr_cashier' => [ 'billing.settle', 'billing.credit', 'accounts.expense', 'accounts.closing' ],
        'qr_support' => [],
    ];
    if ( 'qr_restaurant_admin' === $base ) return array_values( array_diff( qrrs_action_keys(), qrrs_protected_action_keys() ) );
    return $map[ $base ] ?? [];
}

/** The actions of a role. A role saved before actions existed uses the defaults of its login type. */
function qrrs_role_actions( $role ) {
    if ( ! $role ) return [];
    return isset( $role['actions'] ) ? (array) $role['actions'] : qrrs_default_actions( $role['base'] ?? '' );
}

/** Project administrators bypass role checks; everyone else follows the active outlet role. */
function qrrs_can( $action ) {
    if ( ! is_user_logged_in() ) return false;
    $rid  = function_exists( 'qrrs_inventory_get_active_restaurant_id' ) ? intval( qrrs_inventory_get_active_restaurant_id() ) : 0;
    return qrrs_user_can_action_at_restaurant( $action, $rid );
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
        'menu.edit'        => [ [ 'save_item_action', '*' ] ],
        'offers.manage'    => [ [ 'action', 'qrrs_offer_save' ], [ 'action', 'qrrs_offer_delete' ] ],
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
        $locked_items = qrrs_protected_action_keys();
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
                    $is_locked = in_array( $k, $locked_items, true );
                    ?>
                    <label class="rl-act-item<?php echo $is_locked ? ' is-locked' : ''; ?>">
                        <span class="rl-act-left">
                            <input type="checkbox" name="actions[]" value="<?php echo esc_attr( $k ); ?>" <?php checked( $on ); ?> <?php disabled( $is_locked ); ?>>
                            <span><?php echo esc_html( $label ); ?><?php echo $is_locked ? ' 🔒' : ''; ?></span>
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
        'qr_restaurant_admin' => 'Restaurant admin',
        'qr_outlet_admin'     => 'Outlet admin',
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
            'key'     => 'qr_restaurant_admin',
            'name'    => 'Restaurant admin',
            'base'    => 'qr_restaurant_admin',
            'active'  => 1,
            'menus'   => qrrs_menu_role_defaults( 'qr_restaurant_admin' ),
            'actions' => qrrs_default_actions( 'qr_restaurant_admin' ),
        ],
        [
            'key'     => 'qr_outlet_admin',
            'name'    => 'Outlet admin',
            'base'    => 'qr_outlet_admin',
            'active'  => 1,
            'menus'   => qrrs_menu_role_defaults( 'qr_outlet_admin' ),
            'actions' => qrrs_default_actions( 'qr_outlet_admin' ),
        ],
        [
            'key'    => 'qr_manager',
            'name'   => 'Manager',
            'base'   => 'qr_manager',
            'active' => 1,
            'menus'  => qrrs_menu_role_defaults( 'qr_manager' ),
            'actions' => qrrs_default_actions( 'qr_manager' ),
        ],
        [
            'key'    => 'qr_waiter',
            'name'   => 'Waiter',
            'base'   => 'qr_waiter',
            'active' => 1,
            'menus'  => [ 'profile', 'attendance', 'take-order', 'orders', 'tables' ],
        ],
        [
            'key'    => 'qr_kitchen',
            'name'   => 'Kitchen',
            'base'   => 'qr_kitchen',
            'active' => 1,
            'menus'  => qrrs_menu_role_defaults( 'qr_kitchen' ),
            'actions' => qrrs_default_actions( 'qr_kitchen' ),
        ],
    ];
}

/** All roles of a restaurant (defaults are used until the admin changes them). */
function qrrs_roles_get( $restaurant_id ) {
    $list = get_option( 'qrrs_roles_' . intval( $restaurant_id ), null );
    if ( ! is_array( $list ) ) $list = qrrs_default_roles();
    $existing_keys = array_map( static function ( $role ) { return (string) ( $role['key'] ?? '' ); }, $list );
    foreach ( qrrs_default_roles() as $default_role ) {
        if ( ! in_array( $default_role['key'], $existing_keys, true ) ) $list[] = $default_role;
    }
    $parent_map = qrrs_menu_parent_map();
    foreach ( $list as &$role ) {
        $menus = array_map( 'sanitize_key', (array) ( $role['menus'] ?? [] ) );
        foreach ( array_unique( array_values( $parent_map ) ) as $parent ) {
            $children = array_keys( array_filter( $parent_map, static function ( $mapped_parent ) use ( $parent ) { return $mapped_parent === $parent; } ) );
            $has_explicit_child = ! empty( array_intersect( $children, $menus ) );
            if ( in_array( $parent, $menus, true ) && ! $has_explicit_child ) {
                foreach ( $children as $child ) {
                    if ( ! in_array( $child, qrrs_protected_menu_keys(), true ) ) $menus[] = $child;
                }
            }
        }
        $role['menus'] = array_values( array_unique( $menus ) );
    }
    unset( $role );
    return array_values( $list );
}

function qrrs_roles_put( $restaurant_id, array $list ) {
    update_option( 'qrrs_roles_' . intval( $restaurant_id ), array_values( $list ) );
}

/** Keep existing one-outlet restaurant-admin accounts scoped when the new global role is introduced. */
function qrrs_migrate_admin_scope_roles() {
    if ( get_option( 'qrrs_admin_scope_roles_v2_migrated' ) ) return;
    global $wpdb;

    $restaurant_ids = array_map( 'intval', (array) $wpdb->get_col( "SELECT id FROM {$wpdb->prefix}qrrs_restaurants ORDER BY id" ) );
    foreach ( $restaurant_ids as $restaurant_id ) {
        $option_key = 'qrrs_roles_' . $restaurant_id;
        $stored = get_option( $option_key, null );
        if ( ! is_array( $stored ) ) continue;
        $has_outlet_admin = false;
        $has_restaurant_admin = false;
        foreach ( $stored as $index => $role ) {
            $key  = (string) ( $role['key'] ?? '' );
            $base = (string) ( $role['base'] ?? '' );
            if ( 'qr_outlet_admin' === $key ) $has_outlet_admin = true;
            if ( 'qr_restaurant_admin' === $key ) $has_restaurant_admin = true;
            if ( 'qr_restaurant_admin' === $key || ( 'qr_restaurant_admin' === $base && '' !== $key ) ) {
                $stored[ $index ]['key']  = 'qr_outlet_admin';
                $stored[ $index ]['name'] = 'Outlet admin';
                $stored[ $index ]['base'] = 'qr_outlet_admin';
                $has_outlet_admin = true;
                $has_restaurant_admin = false;
            }
        }
        if ( ! $has_outlet_admin ) $stored[] = qrrs_default_roles()[1];
        if ( ! $has_restaurant_admin ) $stored[] = qrrs_default_roles()[0];
        update_option( $option_key, array_values( $stored ) );
    }

    $legacy_admins = get_users( [ 'role' => 'qr_restaurant_admin', 'fields' => 'all' ] );
    foreach ( (array) $legacy_admins as $user ) {
        $uid = absint( $user->ID );
        $assigned = absint( get_user_meta( $uid, 'assigned_restaurant', true ) );
        if ( ! $assigned ) {
            $legacy_ids = array_values( array_filter( array_map( 'absint', (array) get_user_meta( $uid, 'qrrs_admin_restaurants', true ) ) ) );
            $staff_id = absint( $wpdb->get_var( $wpdb->prepare(
                "SELECT restaurant_id FROM {$wpdb->prefix}qrrs_staff WHERE user_id = %d ORDER BY id DESC LIMIT 1",
                $uid
            ) ) );
            $assigned = in_array( $staff_id, $legacy_ids, true ) ? $staff_id : ( $legacy_ids[0] ?? $staff_id );
        }
        $wp_user = new WP_User( $uid );
        $wp_user->set_role( 'qr_outlet_admin' );
        update_user_meta( $uid, 'qrrs_role_key', 'qr_outlet_admin' );
        if ( $assigned ) {
            update_user_meta( $uid, 'assigned_restaurant', $assigned );
            update_user_meta( $uid, 'qrrs_admin_restaurants', [ $assigned ] );
        }
        $wpdb->update( $wpdb->prefix . 'qrrs_staff', [ 'staff_role' => 'qr_outlet_admin' ], [ 'user_id' => $uid ], [ '%s' ], [ '%d' ] );
    }

    update_option( 'qrrs_admin_scope_roles_v2_migrated', 1, false );
}
add_action( 'init', 'qrrs_migrate_admin_scope_roles', 20 );

function qrrs_role_find( $restaurant_id, $key ) {
    foreach ( qrrs_roles_get( $restaurant_id ) as $r ) {
        if ( $r['key'] === $key ) return $r;
    }
    return null;
}

/** The WordPress login role behind a role key. */
function qrrs_role_base( $restaurant_id, $key ) {
    if ( in_array( $key, [ 'qr_restaurant_admin', 'qr_outlet_admin' ], true ) ) return $key;
    $r = qrrs_role_find( $restaurant_id, $key );
    return $r ? $r['base'] : 'qr_waiter';
}

/** The role key of a user (set on the staff form); falls back to the WordPress role. */
function qrrs_user_role_key( $user ) {
    if ( ! $user || empty( $user->ID ) ) return '';
    // Administrator login types are fixed system roles; stale custom metadata
    // must not make their permission checks look up a different role.
    foreach ( [ 'qr_restaurant_admin', 'qr_outlet_admin' ] as $admin_base ) {
        if ( in_array( $admin_base, (array) $user->roles, true ) ) return $admin_base;
    }
    $k = (string) get_user_meta( $user->ID, 'qrrs_role_key', true );
    if ( $k !== '' ) return $k;
    foreach ( [ 'qr_manager', 'qr_waiter', 'qr_kitchen', 'qr_cashier', 'qr_support' ] as $base ) {
        if ( in_array( $base, (array) $user->roles, true ) ) return $base;
    }
    return '';
}

function qrrs_user_can_menu_at_restaurant( $menu_key, $restaurant_id, $user_id = 0 ) {
    $menu_key = sanitize_key( $menu_key );
    if ( in_array( $menu_key, qrrs_protected_menu_keys(), true ) || 'license' === $menu_key ) {
        return function_exists( 'qrrs_is_developer_admin' ) && qrrs_is_developer_admin( $user_id );
    }
    if ( function_exists( 'qrrs_is_developer_admin' ) && qrrs_is_developer_admin( $user_id ) ) return true;
    $user_id = absint( $user_id ) ?: get_current_user_id();
    $restaurant_id = absint( $restaurant_id );
    if ( ! $user_id || ! $restaurant_id || ! function_exists( 'qrrs_user_can_use_restaurant' ) || ! qrrs_user_can_use_restaurant( $restaurant_id, $user_id ) ) return false;
    $user = get_userdata( $user_id );
    $role = $user ? qrrs_role_find( $restaurant_id, qrrs_user_role_key( $user ) ) : null;
    return $role && ! empty( $role['active'] ) && qrrs_role_has_menu( $role, $menu_key );
}

function qrrs_user_can_action_at_restaurant( $action, $restaurant_id, $user_id = 0 ) {
    if ( in_array( $action, qrrs_protected_action_keys(), true ) ) return function_exists( 'qrrs_is_developer_admin' ) && qrrs_is_developer_admin( $user_id );
    if ( function_exists( 'qrrs_is_developer_admin' ) && qrrs_is_developer_admin( $user_id ) ) return true;
    $user_id = absint( $user_id ) ?: get_current_user_id();
    $restaurant_id = absint( $restaurant_id );
    if ( ! $user_id || ! $restaurant_id || ! function_exists( 'qrrs_user_can_use_restaurant' ) || ! qrrs_user_can_use_restaurant( $restaurant_id, $user_id ) ) return false;
    $user = get_userdata( $user_id );
    $role = $user ? qrrs_role_find( $restaurant_id, qrrs_user_role_key( $user ) ) : null;
    return $role && ! empty( $role['active'] ) && in_array( $action, qrrs_role_actions( $role ), true );
}

function qrrs_role_has_menu( $role, $menu_key ) {
    $menus = array_map( 'sanitize_key', (array) ( $role['menus'] ?? [] ) );
    if ( in_array( $menu_key, $menus, true ) ) return true;
    $parents = qrrs_menu_parent_map();
    foreach ( $parents as $child => $parent ) {
        if ( $parent === $menu_key && in_array( $child, $menus, true ) ) return true;
    }
    return false;
}

/** A parent is visible when at least one of its children is allowed. */
function qrrs_menu_allowed( $tab ) {
    if ( ! is_user_logged_in() ) return false;
    if ( in_array( $tab, qrrs_protected_menu_keys(), true ) || 'license' === $tab ) {
        return function_exists( 'qrrs_is_developer_admin' ) && qrrs_is_developer_admin();
    }
    if ( function_exists( 'qrrs_is_developer_admin' ) && qrrs_is_developer_admin() ) return true;
    $rid  = function_exists( 'qrrs_inventory_get_active_restaurant_id' ) ? intval( qrrs_inventory_get_active_restaurant_id() ) : 0;
    if ( qrrs_user_can_menu_at_restaurant( $tab, $rid ) ) return true;
    foreach ( qrrs_menu_parent_map() as $child => $parent ) {
        if ( $parent === sanitize_key( $tab ) && qrrs_user_can_menu_at_restaurant( $child, $rid ) ) return true;
    }
    return false;
}

/** Is the page (tab) open for this user? Used before a page is drawn. */
function qrrs_tab_allowed( $tab ) {
    if ( 'denied' === $tab ) return true;
    if ( in_array( $tab, [ 'profile', 'attendance' ], true ) ) return qrrs_menu_allowed( $tab );
    if ( in_array( $tab, [ 'restaurants', 'license', 'backup' ], true ) ) return function_exists( 'qrrs_is_developer_admin' ) && qrrs_is_developer_admin();
    $settings_permissions = [
        'restaurants' => 'settings.restaurants',
        'add-staff' => 'settings.staff',
        'online-settings' => 'settings.online',
        'offers' => 'settings.offers',
        'roles' => 'settings.roles',
        'services' => 'settings.services',
        'setup' => 'settings.setup',
        'menu-import' => 'settings.menu-import',
        'license' => 'settings.license',
    ];
    if ( isset( $settings_permissions[ $tab ] ) ) return qrrs_menu_allowed( $settings_permissions[ $tab ] );
    if ( 'closing' === $tab ) return qrrs_menu_allowed( 'accounts.closing' );
    if ( 'inventory' === $tab ) {
        if ( ! isset( $_GET['inv_section'] ) ) return qrrs_menu_allowed( 'inventory' );
        $section = sanitize_key( wp_unslash( $_GET['inv_section'] ) );
        return qrrs_menu_allowed( 'inventory.' . $section );
    }
    if ( 'accounts' === $tab ) {
        if ( ! isset( $_GET['acc'] ) ) return qrrs_menu_allowed( 'accounts' );
        $section = sanitize_key( wp_unslash( $_GET['acc'] ) );
        return qrrs_menu_allowed( 'accounts.' . $section );
    }
    if ( 'reports' === $tab ) {
        if ( ! isset( $_GET['rs'] ) ) return qrrs_menu_allowed( 'reports' );
        $section = sanitize_key( wp_unslash( $_GET['rs'] ) );
        return qrrs_menu_allowed( 'reports.' . $section );
    }
    return qrrs_menu_allowed( $tab );
}

add_action( 'admin_post_qrrs_role_save', function () {
    $is_project_admin = function_exists( 'qrrs_is_developer_admin' ) && qrrs_is_developer_admin();
    if ( ! is_user_logged_in() ) wp_die( 'Not allowed.' );
    check_admin_referer( 'qrrs_role_save' );
    $rid     = intval( $_POST['restaurant_id'] ?? 0 );
    $key     = sanitize_key( $_POST['role_key'] ?? '' );
    $name    = sanitize_text_field( wp_unslash( $_POST['name'] ?? '' ) );
    $base    = in_array( $_POST['base'] ?? '', array_keys( qrrs_base_role_names() ), true ) ? $_POST['base'] : 'qr_waiter';
    $system_bases = [ 'qr_restaurant_admin' => 'qr_restaurant_admin', 'qr_outlet_admin' => 'qr_outlet_admin', 'qr_manager' => 'qr_manager', 'qr_waiter' => 'qr_waiter', 'qr_kitchen' => 'qr_kitchen' ];
    if ( isset( $system_bases[ $key ] ) ) $base = $system_bases[ $key ];
    if ( in_array( $base, [ 'qr_restaurant_admin', 'qr_outlet_admin' ], true ) && $key !== $base ) {
        wp_die( 'Administrator login types use the built-in Restaurant Admin or Outlet Admin role.' );
    }
    if ( in_array( $base, [ 'qr_restaurant_admin', 'qr_outlet_admin' ], true ) && ! $is_project_admin ) {
        wp_die( 'Only the Project Super Admin can create or assign administrator login types.' );
    }
    $menus   = array_values( array_diff( array_intersect( array_map( 'sanitize_key', (array) ( $_POST['menus'] ?? [] ) ), array_keys( qrrs_menu_catalog() ) ), qrrs_protected_menu_keys() ) );
    $active  = ! empty( $_POST['active'] ) ? 1 : 0;
    $actions = array_values( array_intersect( array_map( static function ( $action ) {
        return preg_replace( '/[^a-z0-9_.-]/', '', strtolower( (string) $action ) );
    }, (array) ( $_POST['actions'] ?? [] ) ), array_diff( qrrs_action_keys(), qrrs_protected_action_keys() ) ) );
    $back    = add_query_arg( [ 'tab' => 'settings', 'set' => 'roles' ], home_url( '/restaurant-dashboard/' ) );

    if ( $rid <= 0 || '' === trim( $name ) || ( function_exists( 'qrrs_user_can_use_restaurant' ) && ! qrrs_user_can_use_restaurant( $rid ) ) ) {
        wp_safe_redirect( add_query_arg( 'rl', 'bad', $back ) );
        exit;
    }
    if ( ! $is_project_admin && ( ! qrrs_user_can_menu_at_restaurant( 'settings.roles', $rid )
        || ! qrrs_user_can_action_at_restaurant( 'settings.roles', $rid ) ) ) wp_die( 'Not allowed.' );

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
        // Role cards are outlet scoped; count an administrator only in their one assigned outlet.
        $user_restaurants = function_exists( 'qrrs_user_restaurant_ids' ) ? qrrs_user_restaurant_ids( $uid ) : [ intval( get_user_meta( $uid, 'assigned_restaurant', true ) ) ];
        if ( ! in_array( intval( $restaurant_id ), array_map( 'intval', (array) $user_restaurants ), true ) ) continue;
        $rk    = (string) get_user_meta( $uid, 'qrrs_role_key', true );
        $u_obj = ( '' === $rk && function_exists( 'get_userdata' ) ) ? get_userdata( $uid ) : null;
        if ( '' === $rk && $u_obj && is_array( $u_obj->roles ) ) {
            foreach ( [ 'qr_restaurant_admin', 'qr_outlet_admin', 'qr_manager', 'qr_waiter', 'qr_kitchen', 'qr_cashier', 'qr_support' ] as $b ) {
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
        'qr_restaurant_admin' => [
            'base'    => 'qr_restaurant_admin',
            'menus'   => qrrs_menu_role_defaults( 'qr_restaurant_admin' ),
            'actions' => qrrs_default_actions( 'qr_restaurant_admin' ),
        ],
        'qr_outlet_admin' => [
            'base'    => 'qr_outlet_admin',
            'menus'   => qrrs_menu_role_defaults( 'qr_outlet_admin' ),
            'actions' => qrrs_default_actions( 'qr_outlet_admin' ),
        ],
        'qr_manager' => [
            'base'    => 'qr_manager',
            'menus'   => qrrs_menu_role_defaults( 'qr_manager' ),
            'actions' => qrrs_default_actions( 'qr_manager' ),
        ],
        'qr_waiter'  => [
            'base'    => 'qr_waiter',
            'menus'   => [ 'profile', 'attendance', 'take-order', 'orders', 'tables' ],
            'actions' => qrrs_default_actions( 'qr_waiter' ),
        ],
        'qr_cashier' => [
            'base'    => 'qr_cashier',
            'menus'   => [ 'orders', 'billing', 'accounts' ],
            'actions' => qrrs_default_actions( 'qr_cashier' ),
        ],
        'qr_kitchen' => [
            'base'    => 'qr_kitchen',
            'menus'   => [ 'profile', 'attendance', 'orders' ],
            'actions' => qrrs_default_actions( 'qr_kitchen' ),
        ],
    ];

    $login_cards = [
        'qr_restaurant_admin' => [ 'title' => 'Restaurant admin', 'sub' => 'Manage operations across all outlets' ],
        'qr_outlet_admin' => [ 'title' => 'Outlet admin', 'sub' => 'Manage one assigned outlet' ],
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
            'menu_form_values' => array_values( array_filter( array_keys( qrrs_menu_catalog() ), static function ( $menu_key ) use ( $r ) {
                $menus = array_map( 'sanitize_key', (array) ( $r['menus'] ?? [] ) );
                return in_array( $menu_key, $menus, true );
            } ) ),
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
                            $has_m = qrrs_role_has_menu( $r, $mk );
                            $ico   = $icons[ $mk ] ?? '•';
                            ?>
                            <span class="rl-menu-ico <?php echo $has_m ? 'on' : ''; ?>" title="<?php echo esc_attr( $ml . ( $has_m ? ' (Allowed)' : ' (Restricted)' ) ); ?>">
                                <?php echo esc_html( $ico ); ?>
                            </span>
                        <?php endforeach; ?>
                    </div>

                    <div class="rl-card-foot">
                        <button type="button" class="rl-edit-btn rl-open-edit" data-role-key="<?php echo esc_attr( $r['key'] ); ?>">Edit</button>

                        <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="rl-quick-toggle-form rl-m0">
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
                        <button type="button" class="rl-tpl-btn" data-tpl="qr_restaurant_admin">Restaurant admin</button>
                        <button type="button" class="rl-tpl-btn" data-tpl="qr_outlet_admin">Outlet admin</button>
                        <button type="button" class="rl-tpl-btn" data-tpl="qr_manager">Manager</button>
                        <button type="button" class="rl-tpl-btn" data-tpl="qr_waiter">Waiter</button>
                        <button type="button" class="rl-tpl-btn" data-tpl="qr_cashier">Cashier</button>
                        <button type="button" class="rl-tpl-btn" data-tpl="qr_kitchen">Kitchen</button>
                    </div>
                </div>

                <div>
                    <div class="rl-sec-head">
                        <div class="rl-sec-label rl-m0">Menus this role can open</div>
                        <button type="button" class="rl-link-btn" id="rl-select-all-menus">Select all</button>
                    </div>
                    <div class="rl-menu-grid" id="rl-drawer-menus">
                        <?php foreach ( $cat as $mk => $ml ) :
                            $ico = $icons[ $mk ] ?? '•';
                            $menu_locked = in_array( $mk, qrrs_protected_menu_keys(), true );
                            $menu_parent = qrrs_menu_parent_map()[ $mk ] ?? '';
                            ?>
                            <label class="rl-menu-tile<?php echo $menu_parent ? ' is-submenu' : ''; ?><?php echo $menu_locked ? ' is-locked' : ''; ?>" data-menu-key="<?php echo esc_attr( $mk ); ?>"<?php echo $menu_parent ? ' data-menu-parent="' . esc_attr( $menu_parent ) . '"' : ''; ?>>
                                <span><?php echo esc_html( $ico . ' ' . $ml ); ?><?php echo $menu_locked ? ' 🔒' : ''; ?></span>
                                <input type="checkbox" name="menus[]" value="<?php echo esc_attr( $mk ); ?>" <?php disabled( $menu_locked ); ?>>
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
        var roleBeingEdited = "";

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
                var cardBase = $(this).attr("data-base");
                var adminBase = cardBase === "qr_restaurant_admin" || cardBase === "qr_outlet_admin";
                $(this).prop("disabled", adminBase && roleBeingEdited !== cardBase)
                    .toggleClass("is-disabled", adminBase && roleBeingEdited !== cardBase)
                    .toggleClass("on", cardBase === val);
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
            roleBeingEdited = mode === "edit" ? (roleKey || "") : "";
            $(".rl-tpl-btn").each(function(){
                var tplBase = $(this).attr("data-tpl");
                var adminTemplate = tplBase === "qr_restaurant_admin" || tplBase === "qr_outlet_admin";
                $(this).prop("disabled", adminTemplate && roleBeingEdited !== tplBase)
                    .toggleClass("is-disabled", adminTemplate && roleBeingEdited !== tplBase);
            });

            if (mode === "edit" && roleKey && ROLES_DATA[roleKey]) {
                var r = ROLES_DATA[roleKey];
                $("#rl-drawer-title").text("Edit role");
                $("#rl_f_key").val(r.key);
                $("#rl_f_name").val(r.name);
                $("#rl_f_active").prop("checked", Boolean(r.active));
                setLoginBase(r.base);

                (r.menu_form_values || r.menus || []).forEach(function(mk){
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

        $(document).on("change", "#rl-drawer-menus input[name='menus[]']", function(){
            var $box = $(this);
            var key = $box.val();
            var menuParents = <?php echo wp_json_encode( qrrs_menu_parent_map() ); ?>;
            var isParent = Object.keys(menuParents).some(function(child){ return menuParents[child] === key; });
            if (isParent) {
                $("#rl-drawer-menus input[name='menus[]']").each(function(){
                    if (menuParents[$(this).val()] === key) $(this).prop("checked", $box.is(":checked"));
                });
            } else if (menuParents[key]) {
                var parent = menuParents[key];
                var children = Object.keys(menuParents).filter(function(child){ return menuParents[child] === parent; });
                var allChildrenChecked = children.every(function(child){ return $("#rl-drawer-menus input[name='menus[]'][value='" + child + "']").is(":checked"); });
                $("#rl-drawer-menus input[name='menus[]'][value='" + parent + "']").prop("checked", allChildrenChecked);
            }
            syncDrawerUI();
        });

        $(document).on("change", "#rl-drawer-menus input[name='menus[]']", function(){
            var $box = $(this);
            var key = $box.val();
            var menuParents = <?php echo wp_json_encode( qrrs_menu_parent_map() ); ?>;
            var isParent = Object.keys(menuParents).some(function(child){ return menuParents[child] === key; });
            if (isParent) {
                $("#rl-drawer-menus input[name='menus[]']").each(function(){
                    if (menuParents[$(this).val()] === key) $(this).prop("checked", $box.is(":checked"));
                });
            } else if (menuParents[key]) {
                var parent = menuParents[key];
                var children = Object.keys(menuParents).filter(function(child){ return menuParents[child] === parent; });
                var allChildrenChecked = children.every(function(child){ return $("#rl-drawer-menus input[name='menus[]'][value='" + child + "']").is(":checked"); });
                $("#rl-drawer-menus input[name='menus[]'][value='" + parent + "']").prop("checked", allChildrenChecked);
            }
            syncDrawerUI();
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
