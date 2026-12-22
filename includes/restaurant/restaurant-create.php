<?php
if ( ! defined( 'ABSPATH' ) ) exit;

// what this person may do here comes from the role's ticks: "Create, edit, or delete outlets"
if ( ! function_exists( 'qrrs_rc_notice' ) ) {
    function qrrs_rc_notice( $msg ) {
        echo "<div class='qrrs-toast error'>" . esc_html( $msg ) . "</div>";
    }
}
$__rc_rid     = function_exists( 'qrrs_inventory_get_active_restaurant_id' ) ? intval( qrrs_inventory_get_active_restaurant_id() ) : 0;
$__can_manage = function_exists( 'qrrs_user_can_action_at_restaurant' ) && qrrs_user_can_action_at_restaurant( 'restaurant.manage', $__rc_rid );

$css_rel_path = 'assets/css/rest-creat-pro.css';
if ( defined( 'QRRS_PLUGIN_DIR' ) && defined( 'QRRS_PLUGIN_URL' ) && file_exists( QRRS_PLUGIN_DIR . $css_rel_path ) ) {
    wp_enqueue_style(
        'qrrs-rest-creat-pro',
        QRRS_PLUGIN_URL . $css_rel_path,
        [],
        filemtime( QRRS_PLUGIN_DIR . $css_rel_path )
    );
}

global $wpdb;

// Keep the route the user entered through when a save refreshes this page.
$settings_context = isset( $_GET['tab'] ) && 'settings' === sanitize_key( wp_unslash( $_GET['tab'] ) );
$restaurant_list_url = $settings_context
    ? add_query_arg( [ 'tab' => 'settings', 'set' => 'restaurants' ], home_url( '/restaurant-dashboard/' ) )
    : add_query_arg( 'tab', 'restaurants', home_url( '/restaurant-dashboard/' ) );
if ( isset( $_GET['set_res'] ) && absint( $_GET['set_res'] ) ) {
    $restaurant_list_url = add_query_arg( 'set_res', absint( $_GET['set_res'] ), $restaurant_list_url );
}

function qrrs_rcp_initials( $name ) {
    $clean = trim( (string) wp_unslash( $name ) );
    $words = preg_split( '/\s+/', $clean );
    $init  = '';
    foreach ( $words as $w ) {
        if ( '' !== $w ) {
            $init .= mb_strtoupper( mb_substr( $w, 0, 1 ) );
        }
        if ( mb_strlen( $init ) >= 2 ) {
            break;
        }
    }
    return $init ?: 'RS';
}

// 1. Delete
if ( isset( $_GET['action'] ) && 'delete' === sanitize_key( wp_unslash( $_GET['action'] ) ) && isset( $_GET['id'] ) && $__can_manage ) {
    if ( ! $__can_manage ) { qrrs_rc_notice( 'Only the project administrator can delete restaurants.' ); return; }
    $delete_id = absint( $_GET['id'] );
    check_admin_referer( 'qrrs_delete_restaurant_' . $delete_id );
    if ( ! $delete_id || ! function_exists( 'qrrs_user_can_use_restaurant' ) || ! qrrs_user_can_use_restaurant( $delete_id ) ) {
        { qrrs_rc_notice( 'You cannot delete this restaurant.' ); return; }
    }
    if ( function_exists( 'qrrs_delete_restaurant' ) && qrrs_delete_restaurant( $delete_id ) ) {
        echo "<div class='qrrs-toast success'>Restaurant deleted successfully!</div>";
    }
}

// 2. Toggle Status (Active / Inactive) - Direct DB update for reliable switching
if ( isset( $_POST['qrrs_toggle_status'], $_POST['toggle_res_id'], $_POST['new_status'] ) ) {
    if ( ! $__can_manage ) { qrrs_rc_notice( 'Only the project administrator can change restaurant status.' ); return; }
    $tid     = absint( $_POST['toggle_res_id'] );
    check_admin_referer( 'qrrs_toggle_restaurant_' . $tid );
    if ( ! $tid || ! function_exists( 'qrrs_user_can_use_restaurant' ) || ! qrrs_user_can_use_restaurant( $tid ) ) {
        { qrrs_rc_notice( 'You cannot change this restaurant.' ); return; }
    }
    $nstat   = 'inactive' === sanitize_key( wp_unslash( $_POST['new_status'] ) ) ? 'inactive' : 'active';
    $res_tbl = $wpdb->prefix . 'qrrs_restaurants';
    $updated = false;

    if ( $tid > 0 ) {
        $result = $wpdb->update(
            $res_tbl,
            [ 'status' => $nstat ],
            [ 'id' => $tid ],
            [ '%s' ],
            [ '%d' ]
        );
        $updated = ( false !== $result );
    }

    if ( $updated ) {
        echo "<div class='qrrs-toast success'>Restaurant marked as " . esc_html( ucfirst( $nstat ) ) . "!</div>";
    } else {
        echo "<div class='qrrs-toast error'>Could not update restaurant status.</div>";
    }
}

$edit_mode = false;
$res_data  = null;
if ( isset( $_GET['action'] ) && 'edit' === $_GET['action'] && isset( $_GET['id'] ) ) {
    if ( ! $__can_manage ) { qrrs_rc_notice( 'Only the project administrator can edit restaurants.' ); return; }
    $edit_mode = true;
    $edit_id   = absint( $_GET['id'] );
    if ( ! function_exists( 'qrrs_user_can_use_restaurant' ) || ! qrrs_user_can_use_restaurant( $edit_id ) ) {
        { qrrs_rc_notice( 'You cannot edit this restaurant.' ); return; }
    }
    $res_data  = function_exists( 'qrrs_get_restaurant' ) ? qrrs_get_restaurant( $edit_id ) : null;
}

// 3. Save / Update
if ( isset( $_POST['save_restaurant'] ) ) {
    check_admin_referer( 'qrrs_save_restaurant' );
    if ( ! $__can_manage ) { qrrs_rc_notice( 'Only the project administrator can manage restaurants.' ); return; }
    $post_id = absint( $_POST['edit_res_id'] ?? 0 );
    if ( $post_id > 0 && function_exists( 'qrrs_update_restaurant_settings' ) ) {
        if ( ! function_exists( 'qrrs_user_can_use_restaurant' ) || ! qrrs_user_can_use_restaurant( $post_id ) ) {
            { qrrs_rc_notice( 'You cannot edit this restaurant.' ); return; }
        }
        $updated = qrrs_update_restaurant_settings( $post_id, $_POST );
        if ( $updated ) {
            echo "<div class='qrrs-toast success'>Restaurant updated successfully!</div>";
            $edit_mode = false;
            $res_data  = null;
            echo '<script>
                setTimeout(function(){
                    window.location.href=' . wp_json_encode( $restaurant_list_url ) . ';
                }, 1200);
            </script>';
        }
    } else {
        if ( function_exists( 'qrrs_free_limit_reached' ) && qrrs_free_limit_reached( 'restaurants' ) ) {
            echo "<div class='qrrs-toast error'>Free version allows only 1 restaurant. Upgrade to Pro to add more restaurants.</div>";
        } elseif ( ! $__can_manage ) {
            echo "<div class='qrrs-toast error'>Only the project administrator can create a restaurant.</div>";
        } elseif ( ! $__can_manage ) {
            echo "<div class='qrrs-toast error'>Only the WordPress administrator can create a restaurant.</div>";
        } elseif ( function_exists( 'qrrs_create_restaurant' ) ) {
            $res_id = qrrs_create_restaurant( $_POST );
            if ( $res_id ) {
                echo "<div class='qrrs-toast success'>Restaurant created successfully!</div>";
            }
        }
    }
}

$all_res       = function_exists( 'qrrs_get_all_restaurants' ) ? qrrs_get_all_restaurants() : [];
$can_use_ids  = function_exists( 'qrrs_user_restaurant_ids' ) ? qrrs_user_restaurant_ids() : [];
$all_res = array_values( array_filter( (array) $all_res, function ( $r ) use ( $can_use_ids ) { return in_array( intval( $r->id ), $can_use_ids, true ); } ) );
$total_count   = is_array( $all_res ) ? count( $all_res ) : 0;
$active_count  = 0;
$kitchen_count = 0;

if ( is_array( $all_res ) ) {
    foreach ( $all_res as $item ) {
        if ( 'active' === ( $item->status ?? '' ) ) {
            $active_count++;
        }
        if ( 'active_kitchen' === ( $item->kitchen_mode ?? 'active_kitchen' ) ) {
            $kitchen_count++;
        }
    }
}

$limit_reached = ( function_exists( 'qrrs_free_limit_reached' ) && qrrs_free_limit_reached( 'restaurants' ) );
?>

<div class="qrrs-rcp-wrap" id="qrrs-rcp-app">
    <div class="qrrs-rcp-top">
        <div>
            <h2 class="qrrs-rcp-heading">Restaurants</h2>
            <p class="qrrs-rcp-subtitle">Manage every outlet, its kitchen setup, tax and billing details.</p>
        </div>

        <?php if ( $__can_manage ) : ?><button
            type="button"
            class="qrrs-rcp-btn qrrs-rcp-btn--primary"
            id="qrrs-open-add-modal"
            <?php echo $limit_reached ? 'disabled' : ''; ?>
        >
            <span class="material-icons-outlined">add</span>
            <span>Add restaurant</span>
        </button><?php endif; ?>
    </div>

    <?php
    if ( $limit_reached && function_exists( 'qrrs_render_upgrade_notice' ) ) {
        qrrs_render_upgrade_notice( 'Multiple Restaurants' );
    }
    ?>

    <div class="qrrs-rcp-stats">
        <div class="qrrs-rcp-stat-card">
            <div class="qrrs-rcp-stat-num"><?php echo intval( $total_count ); ?></div>
            <div class="qrrs-rcp-stat-label">Restaurants</div>
        </div>
        <div class="qrrs-rcp-stat-card">
            <div class="qrrs-rcp-stat-num"><?php echo intval( $active_count ); ?></div>
            <div class="qrrs-rcp-stat-label">Active</div>
        </div>
        <div class="qrrs-rcp-stat-card">
            <div class="qrrs-rcp-stat-num"><?php echo intval( $kitchen_count ); ?></div>
            <div class="qrrs-rcp-stat-label">Active kitchen mode</div>
        </div>
    </div>

    <div class="qrrs-rcp-toolbar">
        <div class="qrrs-rcp-search-box">
            <span class="material-icons-outlined qrrs-rcp-search-icon">search</span>
            <input
                type="search"
                id="qrrs-rcp-search"
                class="qrrs-rcp-search-input"
                placeholder="Search by name, address, phone or BIN"
            >
        </div>

        <div class="qrrs-rcp-filters" role="tablist" aria-label="Filter restaurants">
            <button type="button" class="qrrs-rcp-pill is-active" data-rcp-filter="all">All</button>
            <button type="button" class="qrrs-rcp-pill" data-rcp-filter="active">Active</button>
            <button type="button" class="qrrs-rcp-pill" data-rcp-filter="inactive">Inactive</button>
            <button type="button" class="qrrs-rcp-pill" data-rcp-filter="ready_food">Ready food</button>
        </div>
    </div>

    <div class="qrrs-rcp-grid-cards" id="qrrs-rcp-cards">
        <?php if ( ! empty( $all_res ) ) : ?>
            <?php foreach ( $all_res as $res ) :
                $clean_name  = wp_unslash( $res->restaurant_name ?? '' );
                $clean_addr  = wp_unslash( $res->address ?? '' );
                $clean_phone = wp_unslash( $res->phone ?? '' );
                $clean_bin   = wp_unslash( $res->bin_number ?? '' );
                $status      = 'inactive' === ( $res->status ?? 'active' ) ? 'inactive' : 'active';
                $k_mode      = ( $res->kitchen_mode ?? 'active_kitchen' ) === 'ready_food' ? 'ready_food' : 'active_kitchen';
                $k_cap       = max( 1, intval( $res->kitchen_capacity ?? 1 ) );
                $k_text      = 'ready_food' === $k_mode ? 'Ready food' : 'Active · ' . $k_cap . ' counter' . ( $k_cap > 1 ? 's' : '' );
                $currency    = $res->currency_symbol ?: '৳';
                $vat_sc_text = ( $res->tax_percent ?? 0 ) . '% / ' . ( $res->service_charge_percent ?? 0 ) . '%';
                $bin_text    = '' !== $clean_bin ? $clean_bin : 'Not set';
                $phone_text  = '' !== $clean_phone ? $clean_phone : 'Not set';
                $addr_text   = '' !== $clean_addr ? $clean_addr : 'Address not set';
                $next_status = 'active' === $status ? 'inactive' : 'active';
                $search_blob = strtolower( implode( ' ', [ $clean_name, $clean_addr, $clean_phone, $clean_bin ] ) );
                ?>
                <article
                    class="qrrs-rcp-res-card"
                    data-status="<?php echo esc_attr( $status ); ?>"
                    data-kitchen="<?php echo esc_attr( $k_mode ); ?>"
                    data-search="<?php echo esc_attr( $search_blob ); ?>"
                >
                    <div class="qrrs-rcp-res-head">
                        <div class="qrrs-rcp-res-brand">
                            <div class="qrrs-rcp-avatar">
                                <?php if ( ! empty( $res->restaurant_logo ) ) : ?>
                                    <img src="<?php echo esc_url( $res->restaurant_logo ); ?>" alt="<?php echo esc_attr( $clean_name ); ?>">
                                <?php else : ?>
                                    <span><?php echo esc_html( qrrs_rcp_initials( $clean_name ) ); ?></span>
                                <?php endif; ?>
                            </div>
                            <div>
                                <h3 class="qrrs-rcp-res-name"><?php echo esc_html( $clean_name ); ?></h3>
                                <div class="qrrs-rcp-res-sub">
                                    <span><?php echo esc_html( $addr_text ); ?></span>
                                    <span>•</span>
                                    <span>Currency: <strong><?php echo esc_html( $currency ); ?></strong></span>
                                </div>
                            </div>
                        </div>

                        <form class="qrrs-rcp-m0" method="POST">
                            <input type="hidden" name="toggle_res_id" value="<?php echo intval( $res->id ); ?>">
                            <input type="hidden" name="new_status" value="<?php echo esc_attr( $next_status ); ?>">
                            <?php wp_nonce_field( 'qrrs_toggle_restaurant_' . intval( $res->id ) ); ?>
                            <button
                                type="submit"
                                name="qrrs_toggle_status"
                                class="qrrs-rcp-status-btn <?php echo 'active' === $status ? 'qrrs-rcp-status-btn--active' : 'qrrs-rcp-status-btn--inactive'; ?>"
                                title="Click to switch Active / Inactive"
                            >
                                <?php echo esc_html( ucfirst( $status ) ); ?>
                            </button>
                        </form>
                    </div>

                    <div class="qrrs-rcp-meta-grid">
                        <div class="qrrs-rcp-meta-item">
                            <div class="qrrs-rcp-meta-label">Kitchen</div>
                            <div class="qrrs-rcp-meta-val"><?php echo esc_html( $k_text ); ?></div>
                        </div>
                        <div class="qrrs-rcp-meta-item">
                            <div class="qrrs-rcp-meta-label">Contact</div>
                            <div class="qrrs-rcp-meta-val"><?php echo esc_html( $phone_text ); ?></div>
                        </div>
                        <div class="qrrs-rcp-meta-item">
                            <div class="qrrs-rcp-meta-label">VAT / SC</div>
                            <div class="qrrs-rcp-meta-val"><?php echo esc_html( $vat_sc_text ); ?></div>
                        </div>
                        <div class="qrrs-rcp-meta-item">
                            <div class="qrrs-rcp-meta-label">BIN</div>
                            <div class="qrrs-rcp-meta-val"><?php echo esc_html( $bin_text ); ?></div>
                        </div>
                    </div>

                    <div class="qrrs-rcp-card-actions">
                        <button
                            type="button"
                            class="qrrs-rcp-btn qrrs-rcp-edit-trigger"
                            data-id="<?php echo intval( $res->id ); ?>"
                            data-name="<?php echo esc_attr( $clean_name ); ?>"
                            data-logo="<?php echo esc_attr( $res->restaurant_logo ?? '' ); ?>"
                            data-kitchen-mode="<?php echo esc_attr( $k_mode ); ?>" data-outlet-type="<?php echo esc_attr( $res->outlet_type ?? 'restaurant' ); ?>" data-costing-mode="<?php echo esc_attr( $res->costing_mode ?? 'recipe' ); ?>"
                            data-kitchen-capacity="<?php echo intval( $k_cap ); ?>"
                            data-address="<?php echo esc_attr( $clean_addr ); ?>"
                            data-phone="<?php echo esc_attr( $clean_phone ); ?>"
                            data-bin="<?php echo esc_attr( $clean_bin ); ?>"
                            data-currency="<?php echo esc_attr( $currency ); ?>"
                            data-tax="<?php echo esc_attr( $res->tax_percent ?? '0' ); ?>"
                            data-service-charge="<?php echo esc_attr( $res->service_charge_percent ?? '0' ); ?>"
                        >
                            <span class="material-icons-outlined qrrs-rcp-icon16">edit</span>
                            <span>Edit</span>
                        </button>
                        <a
                            href="<?php echo esc_url( wp_nonce_url( add_query_arg( [ 'action' => 'delete', 'id' => intval( $res->id ) ], $restaurant_list_url ), 'qrrs_delete_restaurant_' . intval( $res->id ) ) ); ?>"
                            class="qrrs-rcp-btn qrrs-rcp-btn--danger-outline"
                            onclick="return confirm('Are you sure you want to delete this restaurant?')"
                        >
                            <span class="material-icons-outlined qrrs-rcp-icon16">delete</span>
                            <span>Delete</span>
                        </a>
                    </div>
                </article>
            <?php endforeach; ?>
        <?php else : ?>
            <div class="qrrs-rcp-empty">No restaurants found. Click "+ Add restaurant" to create one.</div>
        <?php endif; ?>
    </div>
</div>

<!-- Interactive Solid Popup Modal -->
<div class="qrrs-rcp-modal-backdrop" id="qrrs-rcp-modal" aria-hidden="true">
    <div class="qrrs-rcp-modal" role="dialog" aria-modal="true" aria-labelledby="qrrs-modal-title-text">
        <div class="qrrs-rcp-modal-head">
            <div>
                <h3 class="qrrs-rcp-modal-title" id="qrrs-modal-title">
                    <span class="material-icons-outlined">storefront</span>
                    <span id="qrrs-modal-title-text">Add New Restaurant</span>
                </h3>
                <div class="qrrs-rcp-help" id="qrrs-modal-subtitle">Switch tabs or fill details to configure outlet, billing and printer.</div>
            </div>
            <button type="button" class="qrrs-rcp-close-btn" id="qrrs-close-modal" aria-label="Close modal">
                <span class="material-icons-outlined">close</span>
            </button>
        </div>

        <div class="qrrs-rcp-modal-topstrip">
            <div class="qrrs-rcp-preview-box">
                <div class="qrrs-rcp-avatar" id="qrrs-live-avatar"><span>NR</span></div>
                <div>
                    <div class="qrrs-rcp-preview-title" id="qrrs-live-name">New Restaurant Outlet</div>
                    <div class="qrrs-rcp-preview-meta" id="qrrs-live-sub">Address not set · Currency: ৳</div>
                </div>
            </div>

            <div class="qrrs-rcp-metrics-strip">
                <div class="qrrs-rcp-metric-chip">
                    <span class="qrrs-rcp-help">Total Tax + SC</span>
                    <strong id="qrrs-combined-charge">0%</strong>
                </div>
                <div class="qrrs-rcp-metric-chip">
                    <span class="qrrs-rcp-help">Kitchen Mode</span>
                    <strong id="qrrs-workflow-preview">Active · 1</strong>
                </div>
            </div>
        </div>

        <div class="qrrs-rcp-step-tabs" role="tablist">
            <button type="button" class="qrrs-rcp-step-tab is-active" data-step="outlet">
                <span class="material-icons-outlined qrrs-rcp-icon16">store</span>
                <span>1. Outlet & Kitchen</span>
            </button>
            <button type="button" class="qrrs-rcp-step-tab" data-step="billing">
                <span class="material-icons-outlined qrrs-rcp-icon16">receipt_long</span>
                <span>2. Contact & Tax</span>
            </button>
            <?php if ( function_exists( 'qrrs_printer_fields_html' ) ) : ?>
            <button type="button" class="qrrs-rcp-step-tab" data-step="printer">
                <span class="material-icons-outlined qrrs-rcp-icon16">print</span>
                <span>3. Printer</span>
            </button>
            <?php endif; ?>
        </div>

        <form method="POST" id="qrrs-restaurant-form">
            <?php wp_nonce_field( 'qrrs_save_restaurant' ); ?>
            <input type="hidden" name="edit_res_id" id="qrrs_edit_res_id" value="0">

            <!-- Step 1: Outlet & Kitchen -->
            <div class="qrrs-rcp-section-panel is-active" data-panel="outlet">
                <div class="qrrs-rcp-grid">
                    <div class="qrrs-rcp-field">
                        <label class="qrrs-rcp-label" for="qrrs_res_name">Restaurant Name *</label>
                        <input id="qrrs_res_name" type="text" name="res_name" required placeholder="e.g. Spice Route Uttarkhan" class="qrrs-rcp-input">
                    </div>

                    <div class="qrrs-rcp-field">
                        <label class="qrrs-rcp-label">Restaurant Logo</label>
                        <div class="qrrs-rcp-uploader">
                            <input type="hidden" name="res_logo" id="qrrs_res_logo_url" value="">
                            <div class="qrrs-rcp-row">
                                <div id="logo-preview" class="qrrs-rcp-logo-preview">
                                    <img src="" alt="Logo preview" style="display:none;">
                                </div>
                                <button type="button" class="qrrs-rcp-btn" id="upload_logo_btn">
                                    <span class="material-icons-outlined qrrs-rcp-icon16">image</span>
                                    <span>Select Logo</span>
                                </button>
                            </div>
                            <button type="button" class="qrrs-rcp-btn qrrs-rcp-btn--danger-outline" id="qrrs-clear-logo-btn" style="display:none; height:30px; padding:0 10px; font-size:11px;">
                                Remove
                            </button>
                        </div>
                    </div>
                </div>

                <div class="qrrs-rcp-grid">
                    <div class="qrrs-rcp-field">
                        <label class="qrrs-rcp-label" for="qrrs-outlet-type">Outlet type</label><select name="outlet_type" id="qrrs-outlet-type" class="qrrs-rcp-select"><option value="restaurant">Restaurant</option><option value="cloud_kitchen">Cloud kitchen</option><option value="bar">Bar</option><option value="mixed">Restaurant + Bar</option></select></div>
                    <div class="qrrs-rcp-field"><label class="qrrs-rcp-label" for="qrrs-costing-mode">Food costing method</label><select name="costing_mode" id="qrrs-costing-mode" class="qrrs-rcp-select"><option value="recipe">Recipe based (stock deducted)</option><option value="fixed">Fixed making rate</option></select><span class="qrrs-rcp-help">Bar items always use a fixed rate.</span></div>
                    <div class="qrrs-rcp-field">
                        <label class="qrrs-rcp-label" for="qrrs-kitchen-mode">Food Preparation Mode</label>
                        <select name="kitchen_mode" id="qrrs-kitchen-mode" class="qrrs-rcp-select">
                            <option value="active_kitchen">Active Kitchen (send orders to KOT)</option>
                            <option value="ready_food">Ready Food (skip cooking step)</option>
                        </select>
                        <span class="qrrs-rcp-help">Ready Food orders are accepted as ready and do not show a Start Cooking action.</span>
                    </div>

                    <div class="qrrs-rcp-field" id="qrrs-kitchen-capacity-wrap">
                        <label class="qrrs-rcp-label" for="qrrs_kitchen_capacity">Kitchen Counters / Burners</label>
                        <input id="qrrs_kitchen_capacity" type="number" min="1" step="1" name="kitchen_capacity" value="1" class="qrrs-rcp-input">
                        <span class="qrrs-rcp-help">Used to calculate the estimated KOT queue time.</span>
                    </div>
                </div>

                <div class="qrrs-rcp-grid qrrs-rcp-grid--1">
                    <div class="qrrs-rcp-field">
                        <label class="qrrs-rcp-label" for="qrrs_res_address">Restaurant Address</label>
                        <textarea id="qrrs_res_address" name="res_address" rows="2" placeholder="Street, area, city..." class="qrrs-rcp-textarea"></textarea>
                    </div>
                </div>
            </div>

            <!-- Step 2: Contact & Tax -->
            <div class="qrrs-rcp-section-panel" data-panel="billing">
                <div class="qrrs-rcp-grid">
                    <div class="qrrs-rcp-field">
                        <label class="qrrs-rcp-label" for="qrrs_res_phone">Contact Number</label>
                        <input id="qrrs_res_phone" type="text" name="res_phone" placeholder="e.g. 017XXXXXXXX" class="qrrs-rcp-input">
                    </div>

                    <div class="qrrs-rcp-field">
                        <label class="qrrs-rcp-label" for="qrrs_res_bin">BIN Number</label>
                        <input id="qrrs_res_bin" type="text" name="res_bin" placeholder="VAT Registration Number" class="qrrs-rcp-input">
                    </div>
                </div>

                <div class="qrrs-rcp-preset-row">
                    <span class="qrrs-rcp-help"><strong>Quick Tax Presets:</strong></span>
                    <button type="button" class="qrrs-rcp-preset-btn" data-vat="0" data-sc="0">No Tax (0%)</button>
                    <button type="button" class="qrrs-rcp-preset-btn" data-vat="5" data-sc="0">VAT 5%</button>
                    <button type="button" class="qrrs-rcp-preset-btn" data-vat="7.5" data-sc="5">VAT 7.5% + SC 5%</button>
                    <button type="button" class="qrrs-rcp-preset-btn" data-vat="15" data-sc="10">VAT 15% + SC 10%</button>
                </div>

                <div class="qrrs-rcp-grid qrrs-rcp-grid--3">
                    <div class="qrrs-rcp-field">
                        <label class="qrrs-rcp-label" for="qrrs_currency">Currency Symbol</label>
                        <input id="qrrs_currency" type="text" name="currency" value="৳" class="qrrs-rcp-input">
                    </div>

                    <div class="qrrs-rcp-field">
                        <label class="qrrs-rcp-label" for="qrrs_tax">VAT / Tax (%)</label>
                        <input id="qrrs_tax" type="number" step="0.01" name="tax" value="0" class="qrrs-rcp-input">
                    </div>

                    <div class="qrrs-rcp-field">
                        <label class="qrrs-rcp-label" for="qrrs_service_charge">Service Charge (%)</label>
                        <input id="qrrs_service_charge" type="number" step="0.01" name="service_charge" value="0" class="qrrs-rcp-input">
                    </div>
                </div>
            </div>

            <!-- Step 3: Printer -->
            <?php if ( function_exists( 'qrrs_printer_fields_html' ) ) : ?>
            <div class="qrrs-rcp-section-panel" data-panel="printer">
                <?php echo qrrs_printer_fields_html( ( $edit_mode && $res_data ) ? intval( $res_data->id ) : 0 ); ?>
            </div>
            <?php endif; ?>

            <div class="qrrs-rcp-modal-foot">
                <button type="button" class="qrrs-rcp-btn" id="qrrs-cancel-modal">Cancel</button>
                <div class="qrrs-rcp-row">
                    <button type="submit" name="save_restaurant" class="qrrs-rcp-btn qrrs-rcp-btn--primary" id="qrrs-save-res-btn">
                        <span class="material-icons-outlined" id="qrrs-save-res-icon">add_task</span>
                        <span id="qrrs-save-res-label">Create Restaurant</span>
                    </button>
                </div>
            </div>
        </form>
    </div>
</div>

<script>
jQuery(function($){
    var $modal = $('#qrrs-rcp-modal');
    var $form  = $('#qrrs-restaurant-form');
    var lastResolvedDark = null;

    function parseRgbBrightness(colorStr) {
        if (!colorStr || colorStr === 'transparent' || colorStr === 'rgba(0, 0, 0, 0)') {
            return null;
        }
        var m = colorStr.match(/rgba?\((\d+),\s*(\d+),\s*(\d+)(?:,\s*([0-9.]+))?\)/i);
        if (!m) return null;
        if (m[4] !== undefined && parseFloat(m[4]) === 0) return null;
        var r = parseInt(m[1], 10);
        var g = parseInt(m[2], 10);
        var b = parseInt(m[3], 10);
        return (r * 299 + g * 587 + b * 114) / 1000;
    }

    function detectIsDark() {
        var el = document.getElementById('qrrs-rcp-app');
        var cur = el ? el.parentElement : document.body;
        while (cur) {
            var cls = (cur.className && typeof cur.className === 'string') ? cur.className.toLowerCase() : '';
            var dataTheme = (cur.getAttribute && (cur.getAttribute('data-theme') || cur.getAttribute('data-mode') || '')).toLowerCase();
            if (dataTheme === 'dark' || /\b(dark-mode|qrrs-dark|qrrs-theme-dark|theme-dark|dark)\b/.test(cls)) {
                return true;
            }
            if (dataTheme === 'light' || /\b(light-mode|qrrs-light|qrrs-theme-light|theme-light)\b/.test(cls)) {
                return false;
            }
            var bright = parseRgbBrightness(window.getComputedStyle(cur).backgroundColor);
            if (bright !== null) {
                return bright < 120;
            }
            cur = cur.parentElement;
        }
        return lastResolvedDark !== null ? lastResolvedDark : false;
    }

    function applyThemeMode(forceState) {
        var dark = (typeof forceState === 'boolean') ? forceState : detectIsDark();
        lastResolvedDark = dark;
        $('#qrrs-rcp-app')
            .toggleClass('is-dark-theme', dark)
            .toggleClass('is-light-theme', !dark);
        $('#qrrs-rcp-modal .qrrs-rcp-modal')
            .toggleClass('is-dark-theme', dark)
            .toggleClass('is-light-theme', !dark);
    }

    // Apply immediately without flashing light if parent shell is still mounting
    applyThemeMode();
    $(window).on('load', function() {
        applyThemeMode();
    });

    if (window.MutationObserver) {
        var debounceTimer = null;
        var themeObserver = new MutationObserver(function() {
            clearTimeout(debounceTimer);
            debounceTimer = setTimeout(function() {
                applyThemeMode();
            }, 30);
        });
        var target = document.getElementById('qrrs-rcp-app');
        var p = target ? target.parentElement : document.body;
        while (p) {
            themeObserver.observe(p, { attributes: true, attributeFilter: ['class', 'style', 'data-theme', 'data-mode'] });
            p = p.parentElement;
        }
    }

    $(document).on('click', function() {
        setTimeout(function() {
            applyThemeMode();
        }, 60);
    });

    function initialsFromName(name) {
        var words = (name || '').trim().split(/\s+/).filter(Boolean);
        if (!words.length) return 'NR';
        var init = '';
        for (var i = 0; i < words.length && init.length < 2; i++) {
            init += words[i].charAt(0).toUpperCase();
        }
        return init || 'NR';
    }

    function setStep(stepName) {
        $('.qrrs-rcp-step-tab').removeClass('is-active');
        $('.qrrs-rcp-step-tab[data-step="' + stepName + '"]').addClass('is-active');
        $('.qrrs-rcp-section-panel').removeClass('is-active');
        $('.qrrs-rcp-section-panel[data-panel="' + stepName + '"]').addClass('is-active');
    }

    function syncLiveBanner() {
        var name = ($('#qrrs_res_name').val() || '').trim() || 'New Restaurant Outlet';
        var addr = ($('#qrrs_res_address').val() || '').trim() || 'Address not set';
        var curr = ($('#qrrs_currency').val() || '').trim() || '৳';
        var logo = ($('#qrrs_res_logo_url').val() || '').trim();
        var mode = $('#qrrs-kitchen-mode').val() || 'active_kitchen';
        var cap  = Math.max(1, parseInt($('#qrrs_kitchen_capacity').val(), 10) || 1);
        var vat  = parseFloat($('#qrrs_tax').val()) || 0;
        var sc   = parseFloat($('#qrrs_service_charge').val()) || 0;
        var sum  = Math.round((vat + sc) * 100) / 100;

        $('#qrrs-kitchen-capacity-wrap').toggle(mode === 'active_kitchen');
        $('#qrrs-combined-charge').text(sum + '%');
        $('#qrrs-workflow-preview').text(mode === 'ready_food' ? 'Ready Food' : ('Active · ' + cap));

        $('#qrrs-live-name').text(name);
        $('#qrrs-live-sub').text(addr + ' · Currency: ' + curr);

        if (logo) {
            $('#qrrs-live-avatar').html('<img src="' + logo.replace(/"/g, '&quot;') + '" alt="">');
        } else {
            $('#qrrs-live-avatar').html('<span>' + initialsFromName(name) + '</span>');
        }
    }

    function syncLogoUi(url) {
        var cleanUrl = url || '';
        $('#qrrs_res_logo_url').val(cleanUrl);
        if (cleanUrl) {
            $('#logo-preview img').attr('src', cleanUrl).show();
            $('#qrrs-clear-logo-btn').show();
        } else {
            $('#logo-preview img').attr('src', '').hide();
            $('#qrrs-clear-logo-btn').hide();
        }
        syncLiveBanner();
    }

    function openModal(data) {
        applyThemeMode();
        setStep('outlet');
        if (data && data.id) {
            $('#qrrs-modal-title-text').text('Edit Restaurant: ' + (data.name || ''));
            $('#qrrs-modal-subtitle').text('Update restaurant profile, kitchen settings, tax and billing info.');
            $('#qrrs-save-res-label').text('Update Restaurant');
            $('#qrrs-save-res-icon').text('update');
            $('#qrrs_edit_res_id').val(data.id);
            $('#qrrs_res_name').val(data.name || '');
            syncLogoUi(data.logo || '');
            $('#qrrs-kitchen-mode').val(data.kitchenMode || 'active_kitchen');
            $('#qrrs-outlet-type').val(data.outletType || 'restaurant');
            $('#qrrs-costing-mode').val(data.costingMode || 'recipe');
            $('#qrrs_kitchen_capacity').val(data.kitchenCapacity || 1);
            $('#qrrs_res_address').val(data.address || '');
            $('#qrrs_res_phone').val(data.phone || '');
            $('#qrrs_res_bin').val(data.bin || '');
            $('#qrrs_currency').val(data.currency || '৳');
            $('#qrrs_tax').val(data.tax !== undefined ? data.tax : '0');
            $('#qrrs_service_charge').val(data.serviceCharge !== undefined ? data.serviceCharge : '0');
        } else {
            $('#qrrs-modal-title-text').text('Add New Restaurant');
            $('#qrrs-modal-subtitle').text('Switch tabs or fill details to configure outlet, billing and printer.');
            $('#qrrs-save-res-label').text('Create Restaurant');
            $('#qrrs-save-res-icon').text('add_task');
            if ($form.length && $form[0]) {
                $form[0].reset();
            }
            $('#qrrs_edit_res_id').val('0');
            syncLogoUi('');
            $('#qrrs_currency').val('৳');
            $('#qrrs_tax').val('0');
            $('#qrrs_service_charge').val('0');
            $('#qrrs_kitchen_capacity').val('1');
        }
        syncLiveBanner();
        $modal.addClass('is-open').attr('aria-hidden', 'false');
        setTimeout(function(){ $('#qrrs_res_name').trigger('focus'); }, 40);
    }

    function closeModal() {
        $modal.removeClass('is-open').attr('aria-hidden', 'true');
    }

    $(document).on('click', '.qrrs-rcp-step-tab', function(e) {
        e.preventDefault();
        setStep($(this).attr('data-step') || 'outlet');
    });

    $(document).on('click', '.qrrs-rcp-preset-btn', function(e) {
        e.preventDefault();
        $('#qrrs_tax').val($(this).attr('data-vat') || '0');
        $('#qrrs_service_charge').val($(this).attr('data-sc') || '0');
        syncLiveBanner();
    });

    $(document).on('click', '#qrrs-open-add-modal', function(e) {
        e.preventDefault();
        if ($(this).is(':disabled')) return;
        openModal(null);
    });

    $(document).on('click', '.qrrs-rcp-edit-trigger', function(e) {
        e.preventDefault();
        var $btn = $(this);
        openModal({
            id: $btn.attr('data-id'),
            name: $btn.attr('data-name'),
            logo: $btn.attr('data-logo'),
            kitchenMode: $btn.attr('data-kitchen-mode'),
            outletType: $btn.attr('data-outlet-type'),
            costingMode: $btn.attr('data-costing-mode'),
            kitchenCapacity: $btn.attr('data-kitchen-capacity'),
            address: $btn.attr('data-address'),
            phone: $btn.attr('data-phone'),
            bin: $btn.attr('data-bin'),
            currency: $btn.attr('data-currency'),
            tax: $btn.attr('data-tax'),
            serviceCharge: $btn.attr('data-service-charge')
        });
    });

    $(document).on('click', '#qrrs-close-modal, #qrrs-cancel-modal', function(e) {
        e.preventDefault();
        closeModal();
    });

    $modal.on('click', function(e) {
        if (e.target === this) closeModal();
    });

    $(document).on('keydown', function(e) {
        if (e.key === 'Escape' && $modal.hasClass('is-open')) closeModal();
    });

    $(document).on('change input', '#qrrs_res_name, #qrrs_res_address, #qrrs_currency, #qrrs-kitchen-mode, #qrrs_kitchen_capacity, #qrrs_tax, #qrrs_service_charge', syncLiveBanner);

    $(document).on('click', '#upload_logo_btn', function(e) {
        e.preventDefault();
        if (typeof wp === 'undefined' || !wp.media) return;
        var frame = wp.media({ title: 'Select Logo', multiple: false }).open();
        frame.on('select', function(){
            var attachment = frame.state().get('selection').first().toJSON();
            if (attachment && attachment.url) {
                syncLogoUi(attachment.url);
            }
        });
    });

    $(document).on('click', '#qrrs-clear-logo-btn', function(e) {
        e.preventDefault();
        syncLogoUi('');
    });

    var activeFilter = 'all';
    function applyCardFilters() {
        var q = ($('#qrrs-rcp-search').val() || '').trim().toLowerCase();
        var visible = 0;
        $('#qrrs-rcp-cards .qrrs-rcp-res-card').each(function() {
            var $card  = $(this);
            var st     = $card.attr('data-status') || '';
            var km     = $card.attr('data-kitchen') || '';
            var blob   = $card.attr('data-search') || '';
            var matchF = (activeFilter === 'all')
                || (activeFilter === 'active' && st === 'active')
                || (activeFilter === 'inactive' && st === 'inactive')
                || (activeFilter === 'ready_food' && km === 'ready_food');
            var matchS = !q || blob.indexOf(q) !== -1;
            var show   = matchF && matchS;
            $card.toggle(show);
            if (show) visible++;
        });
        $('#qrrs-rcp-no-match').toggle(visible === 0);
    }

    if ($('#qrrs-rcp-cards .qrrs-rcp-res-card').length > 0) {
        $('#qrrs-rcp-cards').append('<div class="qrrs-rcp-empty" id="qrrs-rcp-no-match" style="display:none;">No matching restaurants found.</div>');
    }

    $(document).on('click', '.qrrs-rcp-pill', function() {
        activeFilter = $(this).attr('data-rcp-filter') || 'all';
        $('.qrrs-rcp-pill').removeClass('is-active');
        $(this).addClass('is-active');
        applyCardFilters();
    });

    $(document).on('input', '#qrrs-rcp-search', applyCardFilters);

    if ($('.qrrs-toast').length > 0) {
        setTimeout(function() {
            $('.qrrs-toast').addClass('toast-fade-out');
            setTimeout(function() {
                $('.qrrs-toast').remove();
            }, 500);
        }, 3000);
    }

    <?php if ( $edit_mode && $res_data ) : ?>
    openModal({
        id: "<?php echo intval( $res_data->id ); ?>",
        name: "<?php echo esc_js( wp_unslash( $res_data->restaurant_name ) ); ?>",
        logo: "<?php echo esc_js( $res_data->restaurant_logo ); ?>",
        kitchenMode: "<?php echo esc_js( $res_data->kitchen_mode ?? 'active_kitchen' ); ?>",
        outletType: "<?php echo esc_js( $res_data->outlet_type ?? 'restaurant' ); ?>",
        costingMode: "<?php echo esc_js( $res_data->costing_mode ?? 'recipe' ); ?>",
        kitchenCapacity: "<?php echo max( 1, intval( $res_data->kitchen_capacity ?? 1 ) ); ?>",
        address: "<?php echo esc_js( wp_unslash( $res_data->address ) ); ?>",
        phone: "<?php echo esc_js( wp_unslash( $res_data->phone ) ); ?>",
        bin: "<?php echo esc_js( wp_unslash( $res_data->bin_number ) ); ?>",
        currency: "<?php echo esc_js( $res_data->currency_symbol ?: '৳' ); ?>",
        tax: "<?php echo esc_js( $res_data->tax_percent ?? '0' ); ?>",
        serviceCharge: "<?php echo esc_js( $res_data->service_charge_percent ?? '0' ); ?>"
    });
    <?php endif; ?>
});
</script>