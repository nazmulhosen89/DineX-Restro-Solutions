<?php
/**
 * Dashboard Template for QR Restaurant System
 */

if ( ! defined( 'ABSPATH' ) ) exit;

if ( ! session_id() ) {
    session_start();
}

if ( ! qrrs_is_full_admin() && ! qrrs_is_system_user_only() ) { QRRS_Auth::has_permission('qr_manager'); } 

// Licence check
$license = qrrs_check_system_license(); 

/**
 * license expired check
 */
if ( $license['is_expired'] ) : ?>
    <div class="license-lock-overlay">
        <div class="lock-message-box">
            <span class="material-icons-outlined" style="font-size: 80px; color: #e53e3e; display: block; margin-bottom: 15px;">lock_person</span>
            <h2 style="color: #2d3748; margin-top: 0; font-family: sans-serif;">System License Expired</h2>
            <p style="font-size: 16px; color: #4a5568; font-family: sans-serif;">আপনার সিস্টেমের লাইসেন্সের মেয়াদ শেষ হয়ে গেছে। দয়া করে রিনিউ করতে নিচের প্যাকেজটি বেছে নিন।</p>
            <p style="background: #fff5f5; color: #c53030; display: inline-block; padding: 5px 15px; border-radius: 5px; font-weight: bold; font-family: sans-serif;">
                Expiry Date: <?php echo date('d M, Y', strtotime($license['expiry_date'])); ?>
            </p>
            
            <div class="lock-renewal-form-container" style="margin-top: 30px; border-top: 1px solid #edf2f7; padding-top: 30px; text-align: left;">
                <?php 
                include QRRS_PATH . 'includes/subscriptions/subscription.php'; 
                ?>
            </div>
            
            <div style="margin-top: 30px;">
                 <a href="<?php echo wp_logout_url(home_url('/restaurant-login/')); ?>" style="text-decoration: none; color: #718096; font-size: 14px; font-family: sans-serif; display: flex; align-items: center; justify-content: center; gap: 5px;">
                    <span class="material-icons-outlined" style="font-size: 18px;">logout</span> Logout from System
                 </a>
            </div>
        </div>
    </div>
<style>
        .license-lock-overlay {
            position: fixed; top: 0; left: 0; width: 100%; height: 100%;
            background: #f7fafc; z-index: 9999999; display: flex; align-items: center;
            justify-content: center; overflow-y: auto; padding: 40px 20px;
        }
        .lock-message-box {
            background: #fff; padding: 40px; border-radius: 12px;
            box-shadow: 0 20px 25px -5px rgba(0,0,0,0.1); text-align: center;
            width: 100%; border: 1px solid #feb2b2;
        }
        #wpadminbar, .qrrs-sidebar, .qrrs-header { display: none !important; }
        body { overflow: hidden; background: #f7fafc !important; }
    </style>
<?php 
    return;
endif; 


/**
 * license active
 */
global $wpdb;
$user_id = get_current_user_id();

$allowed_res = function_exists( 'qrrs_user_restaurant_ids' ) ? qrrs_user_restaurant_ids( $user_id ) : [];
// a restaurant may be chosen only if this user is allowed to use it
if ( isset( $_GET['set_res'] ) && in_array( intval( $_GET['set_res'] ), $allowed_res, true ) ) {
    $_SESSION['qrrs_active_res_id'] = intval( $_GET['set_res'] );
}
$active_res_id = isset( $_SESSION['qrrs_active_res_id'] ) ? intval( $_SESSION['qrrs_active_res_id'] ) : 0;
if ( ! in_array( $active_res_id, $allowed_res, true ) ) {
    $active_res_id = $allowed_res[0] ?? 0;          // fall back to the first allowed restaurant
    $_SESSION['qrrs_active_res_id'] = $active_res_id;
}

$GLOBALS['qrrs_active_res_id'] = $active_res_id;

$active_res_name = '';
if ( $active_res_id ) {
    $active_res_name = $wpdb->get_var($wpdb->prepare("SELECT restaurant_name FROM {$wpdb->prefix}qrrs_restaurants WHERE id = %d", $active_res_id));
}

$current_tab = isset($_GET['tab']) ? sanitize_text_field($_GET['tab']) : ( ( function_exists( 'qrrs_is_system_user_only' ) && qrrs_is_system_user_only() && ! qrrs_menu_allowed( 'reports' ) ) ? 'attendance' : 'reports' );

// Settings: one menu, several sections
$is_settings = false;
$settings_sections = [
    'restaurants' => [ 'Restaurants',     'restaurants' ],
    'staff'       => [ 'Staff',           'add-staff' ],
    'online'      => [ 'Online & Delivery', 'online-settings' ],
    'offers'      => [ 'Offers',          'offers' ],
    'roles'       => [ 'Roles',           'roles' ],
    'services'    => [ 'Services',        'services' ],
    'setup'       => [ 'Setup',           'setup' ],
    'menu-import' => [ 'Menu import',     'menu-import' ],
    'license'     => [ 'License',         'license' ],
];
if ( ! function_exists( 'qrrs_is_developer_admin' ) || ! qrrs_is_developer_admin() ) {
    unset( $settings_sections['restaurants'] );
    unset( $settings_sections['license'] );
}
foreach ( $settings_sections as $__settings_key => $__settings_info ) {
    if ( function_exists( 'qrrs_tab_allowed' ) && ! qrrs_tab_allowed( $__settings_info[1] ) ) unset( $settings_sections[ $__settings_key ] );
}
if ( 'settings' === $current_tab && qrrs_menu_allowed( 'settings' ) ) {
    $is_settings  = true;
    $default_settings_section = function_exists( 'qrrs_is_developer_admin' ) && qrrs_is_developer_admin()
        ? 'restaurants'
        : ( isset( $settings_sections['staff'] ) ? 'staff' : ( array_key_first( $settings_sections ) ?: '' ) );
    $settings_sub = isset( $_GET['set'] ) ? sanitize_key( $_GET['set'] ) : $default_settings_section;
    if ( ! isset( $settings_sections[ $settings_sub ] ) ) $settings_sub = $default_settings_section;
    if ( isset( $settings_sections[ $settings_sub ] ) ) $current_tab = $settings_sections[ $settings_sub ][1];
}
$nav_tab = ! empty( $is_settings ) ? 'settings' : $current_tab;
$nav_set = ! empty( $is_settings ) ? $settings_sub : '';
$nav_qs  = 'tab=' . rawurlencode( $nav_tab ) . ( $nav_set !== '' ? '&set=' . rawurlencode( $nav_set ) : '' );
?>

<div class="qrrs-dashboard-container" data-qrrs-partial-root data-qrrs-panel-selector=".qrrs-main-content" data-qrrs-nav-sync=".qrrs-sidebar ul" data-qrrs-header-sync=".qrrs-header .header-left h1" data-qrrs-select-sync="qrrs-restaurant-switch">
    
    <?php if ( qrrs_is_developer_admin() && $license['days_left'] <= 15 && $license['days_left'] > 0 ) : ?>
        <div class="qrrs-license-popup-fixed">
            <div class="qrrs-popup-inner">
                <div class="qrrs-popup-icon">
                    <span class="material-icons-outlined">timer</span>
                </div>
                <div class="qrrs-popup-body">
                    <strong style="color: #c53030; display: block; font-size: 14px;">License expiring soon!</strong>
                    <p style="margin: 0; font-size: 13px; color: #4a5568;">System will lock in <b><?php echo $license['days_left']; ?> days</b>. <a href="?tab=license" style="color: #2b6cb0; font-weight: bold;">License Info</a></p>
                </div>
                <button type="button" class="qrrs-popup-close" onclick="this.closest('.qrrs-license-popup-fixed').remove();">×</button>
            </div>
        </div>
    <?php endif; ?>

    <div class="qrrs-header">
        <div style="display:flex; align-items:center; gap:10px; min-width:0;">
            <button type="button" id="dx-menu-btn" class="dx-menu-btn" aria-label="Menu">☰</button>
        </div>
        <div class="header-left">
           <h1 style="margin:0; font-size: 25px;">DineX Restro Solutions for <span style=" color: #2e7d32; font-weight: 600; display: inline-block;"><?php echo esc_html($active_res_name); ?></span></h1>
        </div>

        <div class="site-branding"></div>
    
        <div class="user-actions" style="display:flex; align-items:center; gap:15px;">
            <!-- <a href="<?php echo home_url(); ?>" class="home-btn" style="text-decoration:none; color:#333;"><span class="material-icons-outlined">home</span></a> -->
            
            <?php if ( qrrs_is_full_admin() ) : ?>
                <select id="qrrs-restaurant-switch" data-nav-base="?<?php echo esc_attr( $nav_qs . '&set_res=' ); ?>" style="padding: 8px; border-radius: 6px; border: 1px solid #ddd; font-size: 13px; background: #fff; cursor: pointer;">
                    <option value="">-- Switch Restaurant --</option>
                    <?php 
                    $ids_sql = $allowed_res ? implode( ',', array_map( 'intval', $allowed_res ) ) : '0';
                    $all_res = $wpdb->get_results("SELECT id, restaurant_name FROM {$wpdb->prefix}qrrs_restaurants WHERE status = 'active' AND id IN ($ids_sql) ORDER BY restaurant_name ASC");
                    foreach ( $all_res as $res ) {
                        echo '<option value="'. $res->id .'" '. selected($active_res_id, $res->id, false) .'>'. esc_html($res->restaurant_name) .'</option>';
                    }
                    ?>
                </select>
            <?php endif; ?>

            <div class="kitchen-user-nav" style="position:relative; display:inline-block;">
                <div class="user-profile-trigger" onclick="jQuery('#user-dropdown').toggle();" style="cursor:pointer; display:flex; align-items:center; gap:10px;">
                    <div class="user-avatar" style="width:35px; height:35px; background:#222; color:#fff; border-radius:50%; display:flex; align-items:center; justify-content:center; font-weight:bold;">
                        <?php echo strtoupper(substr(wp_get_current_user()->display_name, 0, 1)); ?>
                    </div>
                    <div class="user-info">
                        <span class="user-name" style="display:block; font-size:14px; font-weight:600;"><?php echo wp_get_current_user()->display_name; ?></span>
                        <small class="user-role" style="color:#666;"><?php echo esc_html( qrrs_role_label( wp_get_current_user() ) ); ?></small>
                    </div>
                </div>

                <div id="user-dropdown" class="qrrs-dropdown-menu" style="display:none; position:absolute; right:0; top:100%; background:#fff; border:1px solid #ddd; border-radius:8px; box-shadow:0 10px 15px rgba(0,0,0,0.1); width:200px; z-index:9999;">
                    <?php if ( qrrs_menu_allowed( 'profile' ) ) : ?><a href="?tab=profile" class="dropdown-item" style="display:block; padding:10px 15px; text-decoration:none; color:#333; border-bottom:1px solid #eee;">👤 My Profile</a><?php endif; ?>
                    <?php if ( qrrs_menu_allowed( 'attendance' ) ) : ?><a href="?tab=attendance" class="dropdown-item" style="display:block; padding:10px 15px; text-decoration:none; color:#333; border-bottom:1px solid #eee;">🕒 Attendance</a><?php endif; ?>
                    <?php if ( qrrs_is_developer_admin() ) : ?>
                        <a href="?tab=license" class="dropdown-item" style="display:block; padding:10px 15px; text-decoration:none; color:#333; border-bottom:1px solid #eee;">License Info</a>
                    <?php endif; ?>
                    <a href="<?php echo wp_logout_url(home_url('/restaurant-login/')); ?>" class="dropdown-item logout" style="display:block; padding:10px 15px; text-decoration:none; color:#d9534f;">👋 Logout</a>
                </div>
            </div>
        </div>
    </div>

    <div class="qrrs-grid">
        <aside class="qrrs-sidebar">
            <ul>
<?php if ( qrrs_menu_allowed( 'take-order' ) ) : ?>                <li><a href="?tab=take-order" class="<?php echo $current_tab == 'take-order' ? 'active' : ''; ?>"><i class="fa-solid fa-utensils"></i> Take an Order</a></li><?php endif; ?>
<?php if ( qrrs_menu_allowed( 'orders' ) ) : ?>                <li><a href="?tab=orders" class="<?php echo $current_tab == 'orders' ? 'active' : ''; ?>"><i class="fa-solid fa-receipt"></i> Order Management</a></li><?php endif; ?>
<?php if ( qrrs_menu_allowed( 'tables' ) ) : ?>                <li><a href="?tab=tables" class="<?php echo $current_tab == 'tables' ? 'active' : ''; ?>"><i class="fa-solid fa-chair"></i> Table Management</a></li><?php endif; ?>
<?php if ( qrrs_menu_allowed( 'rooms' ) ) : ?>                <?php if ( qrrs_room_service_enabled( qrrs_inventory_get_active_restaurant_id() ) ) : ?><li><a href="?tab=rooms" class="<?php echo $current_tab == 'rooms' ? 'active' : ''; ?>"><i class="fa-solid fa-bed"></i> Rooms</a></li><?php endif; ?><?php endif; ?>
<?php if ( qrrs_menu_allowed( 'billing' ) ) : ?>                <li><a href="?tab=billing" class="<?php echo $current_tab == 'billing' ? 'active' : ''; ?>"><i class="fa-solid fa-cash-register"></i> Billing & POS</a></li><?php endif; ?>
<?php if ( qrrs_menu_allowed( 'reports' ) ) : ?>                                <li><a href="?tab=reports" class="<?php echo $current_tab == 'reports' ? 'active' : ''; ?>"><i class="fa-solid fa-chart-line"></i> Reports</a></li><?php endif; ?>
<?php if ( qrrs_menu_allowed( 'accounts' ) ) : ?>                <li><a href="?tab=accounts" class="<?php echo $current_tab == 'accounts' ? 'active' : ''; ?>"><i class="fa-solid fa-briefcase"></i> Accounts &amp; HR</a></li><?php endif; ?>
<?php if ( qrrs_menu_allowed( 'categories' ) ) : ?>                <li><a href="?tab=categories" class="<?php echo $current_tab == 'categories' ? 'active' : ''; ?>"><i class="fa-solid fa-folder-tree"></i> Categories</a></li><?php endif; ?>
<?php if ( qrrs_menu_allowed( 'items' ) ) : ?>                <li><a href="?tab=items" class="<?php echo $current_tab == 'items' ? 'active' : ''; ?>"><i class="fa-solid fa-bowl-food"></i> Items</a></li><?php endif; ?>
<?php if ( qrrs_menu_allowed( 'inventory' ) ) : ?>                <li><a href="?tab=inventory" class="<?php echo $current_tab == 'inventory' ? 'active' : ''; ?>"><i class="fa-solid fa-boxes-stacked"></i> Inventory</a></li><?php endif; ?>
<?php if ( qrrs_menu_allowed( 'crm' ) ) : ?>                <li><a href="?tab=crm" class="<?php echo $current_tab == 'crm' ? 'active' : ''; ?>"><i class="fa-solid fa-address-book"></i> CRM</a></li><?php endif; ?>
                
                <?php if ( qrrs_is_full_admin() || qrrs_menu_allowed( 'audit' ) || qrrs_menu_allowed( 'settings' ) ) : ?>
                <li class="admin-menu-item-separator" style="list-style:none; display:flex; align-items:center; gap:10px; padding:16px 14px 8px;">
                    <span style="flex:1; border-top:1px dashed #cbd5e1;"></span>
                    <span style="background:#fef2f2; color:#b91c1c; padding:3px 10px; border-radius:20px; font-size:10px; font-weight:800; letter-spacing:.12em; white-space:nowrap;">ADMINISTRATION</span>
                    <span style="flex:1; border-top:1px dashed #cbd5e1;"></span>
                </li>
                <?php endif; ?>
                <?php if ( qrrs_is_full_admin() || qrrs_menu_allowed( 'audit' ) || qrrs_menu_allowed( 'backup' ) || qrrs_menu_allowed( 'settings' ) ) : ?>
<?php if ( qrrs_menu_allowed( 'audit' ) ) : ?>                    <li class="admin-menu-item"><a href="?tab=audit" class="<?php echo $current_tab == 'audit' ? 'active' : ''; ?>"><i class="fa-solid fa-clipboard-list"></i> Audit log</a></li><?php endif; ?>
<?php if ( qrrs_menu_allowed( 'backup' ) ) : ?>                    <li class="admin-menu-item"><a href="?tab=backup" class="<?php echo $current_tab == 'backup' ? 'active' : ''; ?>"><i class="fa-solid fa-shield-halved"></i> Backup</a></li><?php endif; ?>
<?php if ( qrrs_menu_allowed( 'settings' ) ) : ?>                    <li class="admin-menu-item"><a href="?tab=settings" class="<?php echo ! empty( $is_settings ) ? 'active' : ''; ?>"><i class="fa-solid fa-gear"></i> Settings</a></li><?php endif; ?>
                <?php endif; ?>
            </ul>
        </aside>

        <main class="qrrs-main-content" id="qrrs-main-content">
            <?php 
           if ( qrrs_is_full_admin() && !$active_res_id && !in_array($current_tab, ['restaurants', 'license', 'profile']) ) {
   
           $default_img_url = plugins_url('assets/images/restaurant.png', dirname(dirname(__FILE__)));

                echo '<div class="no-res-selected" style="text-align:center; padding:50px;  align-content: center; height: 100%;">
                        <div style="margin-bottom:20px;">
                            <img width="100" height="163" src="' . esc_url($default_img_url) . '" alt="Restaurant" style="display:inline-block; vertical-align:middle;">
                        </div>
                        <h2>No Restaurant Selected</h2>
                        <p>Please select a restaurant to manage its data.</p>
                        <div class="res-selection-grid" style="display: flex; flex-wrap: wrap; justify-content: center; gap: 20px; margin-top: 30px; width: 100%;">';
                        
                        $restaurants = $wpdb->get_results("SELECT id, restaurant_name, restaurant_logo FROM {$wpdb->prefix}qrrs_restaurants WHERE status = 'active' AND id IN (" . ( $allowed_res ? implode( ',', array_map( 'intval', $allowed_res ) ) : '0' ) . ") ORDER BY restaurant_name ASC");
                        
                        foreach ($restaurants as $res) {
                            $logo_src = !empty($res->restaurant_logo) ? $res->restaurant_logo : $default_img_url;

                            echo '<a href="?'.$nav_qs.'&set_res='.$res->id.'" style="min-width: 180px; background:#fff; border:1px solid #ddd; padding:20px; border-radius:12px; text-decoration:none; color:#333; font-weight:600; box-shadow:0 4px 10px rgba(0,0,0,0.05); text-align:center; display: flex; flex-direction: column; align-items: center; gap: 10px; transition: transform 0.2s;">
                                    <img src="' . esc_url($logo_src) . '" alt="'.esc_attr($res->restaurant_name).'" style="width: 60px; height: 60px; object-fit: cover; border-radius: 50%; border: 2px solid #eee;">
                                    <span>'.esc_html($res->restaurant_name).'</span>
                                </a>';
                        }
                echo '</div></div>';
            } else {
                if ( ! empty( $is_settings ) ) {
                    // icons for each settings section (shown before the label)
                    $set_icons = [
                        'restaurants' => '🏪', 'staff' => '👥', 'online' => '🛵', 'offers' => '🎁',
                        'roles' => '🔐', 'services' => '🛎️', 'setup' => '⚙️', 'menu-import' => '📥', 'license' => '🪪',
                    ];
                    echo '<nav class="qrrs-set-tabs" aria-label="Settings sections">';
                    foreach ( $settings_sections as $key => $info ) {
                        // a section the person has no access to is shown, but locked
                        $__mk = 'settings.' . $key;
                        if ( array_key_exists( $__mk, qrrs_menu_catalog() ) && ! qrrs_menu_allowed( $__mk ) ) {
                            echo '<span class="qrrs-set-tab is-locked" aria-disabled="true" title="No access to this section">'
                                . '<span class="qrrs-set-tab-ico" aria-hidden="true">🔒</span>'
                                . '<span class="qrrs-set-tab-txt">' . esc_html( $info[0] ) . '</span></span>';
                            continue;
                        }
                        $on   = ( $key === $settings_sub );
                        $href = add_query_arg( [ 'tab' => 'settings', 'set' => $key ], home_url( '/restaurant-dashboard/' ) );
                        echo '<a href="' . esc_url( $href ) . '" class="qrrs-set-tab' . ( $on ? ' is-active' : '' ) . '"' . ( $on ? ' aria-current="page"' : '' ) . '>'
                            . '<span class="qrrs-set-tab-ico" aria-hidden="true">' . esc_html( $set_icons[ $key ] ?? '•' ) . '</span>'
                            . '<span class="qrrs-set-tab-txt">' . esc_html( $info[0] ) . '</span></a>';
                    }
                    echo '</nav>';
                }

                if ( function_exists( 'qrrs_tab_allowed' ) && ! qrrs_tab_allowed( $current_tab ) ) { $current_tab = 'denied'; }
                echo function_exists( 'qrrs_hide_forms_script' ) ? qrrs_hide_forms_script() : '';
                $__rid_f = intval( qrrs_inventory_get_active_restaurant_id() );
                $__pset_f = function_exists( 'qrrs_printer_get' ) ? qrrs_printer_get( $__rid_f ) : [];
                $__fl = array_filter( array_map( 'trim', preg_split( '/\r\n|\r|\n/', (string) ( $__pset_f['footer'] ?? '' ) ) ) );
                $__rn = $wpdb->get_var( $wpdb->prepare( "SELECT restaurant_name FROM {$wpdb->prefix}qrrs_restaurants WHERE id = %d", $__rid_f ) );
                if ( $__rn ) { $__fl[] = 'Developed for ' . $__rn; }
                $__fl[] = 'Proudly powered by DineX Restro Solutions';
                echo '<script>window.qrrsExportFooter = ' . wp_json_encode( array_values( $__fl ) ) . ';</script>';
                switch ($current_tab) {
                    case 'offers':
                        if ( function_exists( 'qrrs_offers_render' ) ) { qrrs_offers_render( qrrs_inventory_get_active_restaurant_id() ); }
                        break;
                    case 'attendance':
                        if ( function_exists( 'qrrs_att_manager_qr_render' ) ) { qrrs_att_manager_qr_render( qrrs_inventory_get_active_restaurant_id() ); }
                        if ( function_exists( 'qrrs_att_scanner_render' ) ) { qrrs_att_scanner_render( qrrs_inventory_get_active_restaurant_id() ); }
                        if ( function_exists( 'qrrs_att_self_render' ) ) { qrrs_att_self_render( qrrs_inventory_get_active_restaurant_id() ); }
                        break;
                    case 'menu-import':
                        if ( function_exists( 'qrrs_menu_import_render' ) ) { qrrs_menu_import_render( qrrs_inventory_get_active_restaurant_id() ); }
                        break;
                    case 'setup':
                        if ( function_exists( 'qrrs_setup_render' ) ) { qrrs_setup_render( qrrs_inventory_get_active_restaurant_id() ); }
                        break;
                    case 'services':
                        if ( function_exists( 'qrrs_services_render' ) ) { qrrs_services_render( qrrs_inventory_get_active_restaurant_id() ); }
                        break;
                    case 'roles':
                        if ( function_exists( 'qrrs_roles_render' ) ) { qrrs_roles_render( qrrs_inventory_get_active_restaurant_id() ); }
                        break;
                    case 'denied':
                        echo "<div style='padding:40px; text-align:center;'><h3>You do not have access to this section.</h3><p>Ask the restaurant admin to give your role access.</p></div>";
                        break;
                    case 'restaurants':
                        if ( ! qrrs_is_developer_admin() ) { QRRS_Auth::is_admin_only(); }
                        include QRRS_PATH . 'includes/restaurant/restaurant-create.php';
                        break;
                    case 'add-staff':
                        if ( ! qrrs_is_developer_admin() && ! qrrs_menu_allowed( 'settings.staff' ) ) { QRRS_Auth::is_admin_only(); }
                        include QRRS_PATH . 'includes/restaurant/add-staff.php';
                        break;
                    case 'audit':
                        if ( function_exists( 'qrrs_audit_render' ) ) { qrrs_audit_render( qrrs_inventory_get_active_restaurant_id() ); }
                        break;
                    case 'backup':
                        qrrs_backup_render();
                        if ( function_exists( 'qrrs_restore_render' ) ) { qrrs_restore_render(); }
                        break;
                    case 'rooms':
                        if ( qrrs_room_service_enabled( qrrs_inventory_get_active_restaurant_id() ) ) {
                            qrrs_rooms_page( qrrs_inventory_get_active_restaurant_id(), qrrs_can( 'rooms.manage' ) );
                        } else {
                            echo "<div style='padding:40px; text-align:center;'><h3>Room service is off for this restaurant.</h3><p>Turn it on in Online &amp; Delivery to manage rooms.</p></div>";
                        }
                        break;
                    case 'tables':
                        include QRRS_PATH . 'includes/restaurant/tables.php';
                        break;
                    case 'categories':
                        include QRRS_PATH . 'includes/menu/category.php';
                        break;
                    case 'take-order':
                        include QRRS_PATH . 'includes/order/take-order.php';
                        break;
                    case 'orders':
                        include QRRS_PATH . 'templates/dashboard/orders.php';
                        break;
                    case 'billing':
                        include QRRS_PATH . 'includes/billing/payment.php';
                        break;
                    case 'accounts':
                        if ( function_exists( 'qrrs_accounts_render' ) ) { qrrs_accounts_render( qrrs_inventory_get_active_restaurant_id() ); }
                        break;
                    case 'closing':
                        if ( function_exists( 'qrrs_closing_render' ) ) { qrrs_closing_render( qrrs_inventory_get_active_restaurant_id() ); }
                        break;
                    case 'reports':
                        include QRRS_PATH . 'includes/reports/reports.php';
                        break;
                    case 'profile':
                        include QRRS_PATH . 'includes/user/profile.php';
                        break;
                    case 'items':
                        include QRRS_PATH . 'includes/menu/items.php';
                        break;
                    case 'inventory':
                        if ( qrrs_can_use_feature( 'inventory' ) ) {
                            include QRRS_PATH . 'includes/inventory/inventory-items.php';
                        } else {
                            qrrs_render_upgrade_notice( 'Inventory Management' );
                        }
                        break;
                    case 'online-settings':
                        if ( ! qrrs_is_developer_admin() && ! qrrs_menu_allowed( 'settings.online' ) ) { QRRS_Auth::is_admin_only(); }
                        require_once QRRS_PATH . 'includes/restaurant/online-settings.php';
                        qrrs_online_render( qrrs_inventory_get_active_restaurant_id(), qrrs_is_developer_admin() || qrrs_can( 'settings.online.manage' ) );
                        break;
                    case 'crm':
                        qrrs_crm_render( qrrs_inventory_get_active_restaurant_id(), qrrs_can( 'crm.manage' ), qrrs_menu_allowed( 'crm' ) );
                        break;
                    case 'license':
                        if ( ! qrrs_is_developer_admin() ) { QRRS_Auth::is_admin_only(); }
                        qrrs_render_license_page();
                        break;
                    default:
                        echo "<div style='padding:40px; text-align:center;'><h3>Welcome to the Dashboard. Please select a module from the sidebar.</h3></div>";
                        break;
                }
            }
            ?>
        </main>
    </div>
</div>

<script>
jQuery(document).ready(function($){
    $(window).on('click', function(event) {
        if (!$(event.target).closest('.kitchen-user-nav').length) {
            $('#user-dropdown').hide();
        }
    });
});
</script>

<script>
// Dashboard shell script: Desktop default open, Tablet & Mobile drawer (default close)
(function () {
    var ICON_SUN  = '<svg viewBox="0 0 24 24" width="20" height="20" aria-hidden="true"><defs><radialGradient id="dxSun" cx="50%" cy="50%" r="50%"><stop offset="0%" stop-color="#fde68a"/><stop offset="100%" stop-color="#f59e0b"/></radialGradient></defs><g stroke="#f97316" stroke-width="2" stroke-linecap="round"><path d="M12 2v2.5M12 19.5V22M4.2 4.2l1.8 1.8M18 18l1.8 1.8M2 12h2.5M19.5 12H22M4.2 19.8L6 18M18 6l1.8-1.8"/></g><circle cx="12" cy="12" r="4.6" fill="url(#dxSun)" stroke="#f59e0b" stroke-width="1.2"/></svg>';
    var ICON_MOON = '<svg viewBox="0 0 24 24" width="20" height="20" aria-hidden="true"><defs><linearGradient id="dxMoon" x1="0" y1="0" x2="1" y2="1"><stop offset="0%" stop-color="#c7d2fe"/><stop offset="100%" stop-color="#6366f1"/></linearGradient></defs><path d="M21 13.2A8.5 8.5 0 1 1 10.8 3a6.8 6.8 0 0 0 10.2 10.2z" fill="url(#dxMoon)" stroke="#4f46e5" stroke-width="1.2" stroke-linejoin="round"/><circle cx="17.5" cy="6.5" r="1" fill="#a5b4fc"/><circle cx="20.5" cy="10.5" r="0.7" fill="#c7d2fe"/></svg>';

    function styleThemeBtn(b, t) {
        var light = t === 'light';
        b.style.cssText = 'position:relative;z-index:5;flex:0 0 auto;display:inline-flex;align-items:center;justify-content:center;'
            + 'width:40px;height:40px;min-width:40px;padding:0;border-radius:12px;cursor:pointer;'
            + 'border:1px solid ' + (light ? 'rgba(245,158,11,.45)' : 'rgba(129,140,248,.45)') + ';'
            + 'background:' + (light ? '#fffbeb' : '#1e1b4b') + ';'
            + 'box-shadow:' + (light ? '0 4px 12px rgba(245,158,11,.28)' : '0 4px 14px rgba(99,102,241,.38)') + ';'
            + 'transition:transform .28s cubic-bezier(.34,1.56,.64,1), box-shadow .25s, border-color .25s;';
    }
    
    var box = document.querySelector('.qrrs-dashboard-container');
    if (!box) return;
    var KEY_T = 'dinex-dash-theme', KEY_C = 'dinex-dash-collapsed';
    var st = null, sc = null;
    try { st = localStorage.getItem(KEY_T); sc = localStorage.getItem(KEY_C); } catch (e) {}
    var light = window.matchMedia && window.matchMedia('(prefers-color-scheme: light)').matches;
    var theme = st || (light ? 'light' : 'dark');
    var collapsed = sc === '1';
    
    // Tablet & Phone (< 1024px) hole drawer mode (default close)
    var isDrawerMode = function () { return window.matchMedia('(max-width: 1023px)').matches; };

    document.querySelectorAll('.qrrs-sidebar ul li a').forEach(function (a) {
        if (!a.getAttribute('title')) a.setAttribute('title', a.textContent.replace(/\s+/g, ' ').trim());
    });

    var backdrop = document.createElement('div');
    backdrop.className = 'dx-backdrop';
    box.appendChild(backdrop);

    function applyTheme() {
        box.setAttribute('data-theme', theme);
        var t = document.getElementById('dx-theme-btn');
        if (t) { t.innerHTML = theme === 'light' ? ICON_MOON : ICON_SUN; styleThemeBtn(t, theme); }
    }

    function applyShell() {
        if (isDrawerMode()) {
            box.classList.remove('dx-collapsed');
            box.classList.remove('dx-open');
            backdrop.classList.remove('show');
        } else {
            // Desktop-e default open (user collapse/expand preference onujayi)
            box.classList.toggle('dx-collapsed', collapsed);
            box.classList.remove('dx-open');
            backdrop.classList.remove('show');
        }
    }

    var menu = document.getElementById('dx-menu-btn');
    if (menu) menu.addEventListener('click', function () {
        if (isDrawerMode()) {
            var open = !box.classList.contains('dx-open');
            box.classList.toggle('dx-open', open);
            backdrop.classList.toggle('show', open);
        } else {
            collapsed = !collapsed;
            try { localStorage.setItem(KEY_C, collapsed ? '1' : '0'); } catch (e) {}
            box.classList.toggle('dx-collapsed', collapsed);
        }
    });

    backdrop.addEventListener('click', function () { 
        box.classList.remove('dx-open'); 
        backdrop.classList.remove('show'); 
    });

    document.querySelectorAll('.qrrs-sidebar a').forEach(function (a) {
        a.addEventListener('click', function () { 
            if (isDrawerMode()) { 
                box.classList.remove('dx-open'); 
                backdrop.classList.remove('show'); 
            } 
        });
    });

    var header = document.querySelector('.qrrs-header');
    if (header && !document.getElementById('dx-theme-btn')) {
        var tb = document.createElement('button');
        tb.id = 'dx-theme-btn'; tb.type = 'button'; tb.className = 'dx-theme-btn'; tb.setAttribute('aria-label', 'Light or dark mode');
        tb.addEventListener('click', function () {
            theme = theme === 'light' ? 'dark' : 'light';
            try { localStorage.setItem(KEY_T, theme); } catch (e) {}
            applyTheme();
        });
        header.appendChild(tb);
    }
    applyTheme();
    applyShell();
    window.addEventListener('resize', applyShell);
})();
</script>