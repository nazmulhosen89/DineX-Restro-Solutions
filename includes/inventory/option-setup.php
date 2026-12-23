<?php
/** Is the outlet on fixed-rate costing? (then recipe factor is hidden and making charge is used) */
if ( ! function_exists( 'qrrs_outlet_is_fixed' ) ) {
    function qrrs_outlet_is_fixed( $rid = 0 ) {
        global $wpdb;
        $rid = $rid ?: ( function_exists( 'qrrs_inventory_get_active_restaurant_id' ) ? intval( qrrs_inventory_get_active_restaurant_id() ) : 0 );
        if ( ! $rid ) return false;
        return 'fixed' === (string) $wpdb->get_var( $wpdb->prepare( "SELECT costing_mode FROM {$wpdb->prefix}qrrs_restaurants WHERE id = %d", $rid ) );
    }
}
/** Adds the making charge column to the option values table the first time it is needed. */
if ( ! function_exists( 'qrrs_ensure_making_charge_column' ) ) {
    function qrrs_ensure_making_charge_column() {
        static $done = false;
        if ( $done ) return;
        $done = true;
        global $wpdb;
        $t    = $wpdb->prefix . 'qrrs_menu_option_values';
        $cols = (array) $wpdb->get_col( "SHOW COLUMNS FROM {$t}", 0 );
        if ( ! in_array( 'making_charge', $cols, true ) ) {
            $wpdb->query( "ALTER TABLE {$t} ADD COLUMN making_charge decimal(12,2) NOT NULL DEFAULT 0" );
        }
    }
}

if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Menu option setup (admin / super admin).
 *  - Size group: pick one value. Each value has a FULL price and a recipe factor
 *    (Quarter 0.25, Half 0.5, Full 1; drinks 250ml 0.5, 500ml 1, 1L 2).
 *  - Add-on group: pick many. Each value adds an extra price.
 *  - One menu item can have several groups.
 */

function qrrs_option_redirect( $status, $menu_id = 0 ) {
    wp_safe_redirect( add_query_arg( [
        'tab'         => 'inventory',
        'inv_section' => 'menu-options',
        'status'      => $status,
        'om'          => intval( $menu_id ),
    ], home_url( '/restaurant-dashboard/' ) ) );
    exit;
}

/** Active groups with their active values for one menu item (used by Take Order later). */
function qrrs_option_groups_for_item( $restaurant_id, $menu_item_id ) {
    global $wpdb;
    $g_t    = $wpdb->prefix . 'qrrs_menu_option_groups';
    $v_t    = $wpdb->prefix . 'qrrs_menu_option_values';
    $groups = $wpdb->get_results( $wpdb->prepare(
        "SELECT * FROM $g_t WHERE restaurant_id = %d AND menu_item_id = %d AND status = 'active' ORDER BY sort_order ASC, id ASC",
        $restaurant_id,
        $menu_item_id
    ) );
    foreach ( $groups as $g ) {
        $g->values = $wpdb->get_results( $wpdb->prepare(
            "SELECT * FROM $v_t WHERE group_id = %d AND status = 'active' ORDER BY sort_order ASC, id ASC",
            $g->id
        ) );
    }
    return $groups;
}

function qrrs_option_handle_actions( $restaurant_id, $is_admin ) {
    global $wpdb;
    $g_t    = $wpdb->prefix . 'qrrs_menu_option_groups';
    $v_t    = $wpdb->prefix . 'qrrs_menu_option_values';
    $menu_t = $wpdb->prefix . 'qrrs_items';
    $sl_t   = $wpdb->prefix . 'qrrs_order_items';
    $action = sanitize_key( $_POST['qrrs_inventory_action'] ?? '' );

    if ( ! isset( $_POST['qrrs_inventory_nonce'] ) || ! wp_verify_nonce( $_POST['qrrs_inventory_nonce'], 'qrrs_inventory_action' ) ) {
        wp_die( 'Security check failed' );
    }
    if ( ! $is_admin ) {
        qrrs_option_redirect( 'error' );
    }
    if ( 'opt_migrate_variants' === $action ) {
        $n = qrrs_migrate_legacy_variants( $restaurant_id );
        qrrs_option_redirect( 'variants_migrated_' . intval( $n ) );
    }
    $menu_id = intval( $_POST['menu_item_id'] ?? 0 );
    $menu    = $wpdb->get_row( $wpdb->prepare( "SELECT id FROM $menu_t WHERE id = %d AND restaurant_id = %d", $menu_id, $restaurant_id ) );
    if ( ! $menu ) {
        qrrs_option_redirect( 'option_menu_invalid' );
    }

    if ( 'opt_add_group' === $action ) {
        $name = sanitize_text_field( wp_unslash( $_POST['group_name'] ?? '' ) );
        $type = 'addon' === ( $_POST['group_type'] ?? '' ) ? 'addon' : 'size';
        if ( '' === trim( $name ) ) {
            qrrs_option_redirect( 'option_name_required', $menu_id );
        }
        $wpdb->insert( $g_t, [
            'restaurant_id' => $restaurant_id,
            'menu_item_id'  => $menu_id,
            'group_name'    => $name,
            'group_type'    => $type,
            'is_required'   => ( 'size' === $type && ! empty( $_POST['is_required'] ) ) ? 1 : 0,
            'sort_order'    => intval( $_POST['sort_order'] ?? 0 ),
            'status'        => 'active',
        ] );
        qrrs_option_redirect( 'option_group_saved', $menu_id );
    }

    if ( 'opt_add_value' === $action ) {
        $group_id = intval( $_POST['group_id'] ?? 0 );
        $group    = $wpdb->get_row( $wpdb->prepare(
            "SELECT id, group_type FROM $g_t WHERE id = %d AND restaurant_id = %d AND menu_item_id = %d",
            $group_id,
            $restaurant_id,
            $menu_id
        ) );
        if ( ! $group ) {
            qrrs_option_redirect( 'option_group_invalid', $menu_id );
        }
        $name   = sanitize_text_field( wp_unslash( $_POST['value_name'] ?? '' ) );
        $price  = floatval( $_POST['price'] ?? 0 );
        $factor = isset( $_POST['recipe_factor'] ) ? floatval( $_POST['recipe_factor'] ) : 1;
        $making = max( 0, floatval( $_POST['making_charge'] ?? 0 ) );
        if ( '' === trim( $name ) ) {
            qrrs_option_redirect( 'option_name_required', $menu_id );
        }
        if ( $price < 0 ) {
            qrrs_option_redirect( 'option_price_invalid', $menu_id );
        }
        if ( 'size' === $group->group_type && ( $factor <= 0 || $factor > 100 ) ) {
            qrrs_option_redirect( 'option_factor_invalid', $menu_id );
        }
        if ( 'addon' === $group->group_type ) {
            $factor = 1;
        }
        qrrs_ensure_making_charge_column();
        $wpdb->insert( $v_t, [
            'restaurant_id' => $restaurant_id,
            'group_id'      => $group_id,
            'menu_item_id'  => $menu_id,
            'value_name'    => $name,
            'price'         => round( $price, 2 ),
            'recipe_factor' => round( $factor, 4 ),
            'making_charge' => round( $making, 2 ),
            'sort_order'    => intval( $_POST['sort_order'] ?? 0 ),
            'status'        => 'active',
        ] );
        qrrs_option_redirect( 'option_value_saved', $menu_id );
    }

    if ( 'opt_delete_value' === $action ) {
        $vid  = intval( $_POST['value_id'] ?? 0 );
        $used = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM $sl_t WHERE FIND_IN_SET( %d, size_value_ids ) > 0",
            $vid
        ) );
        if ( $used > 0 ) {
            $wpdb->update( $v_t, [ 'status' => 'inactive' ], [ 'id' => $vid, 'restaurant_id' => $restaurant_id ] );
            qrrs_option_redirect( 'option_value_hidden', $menu_id );
        }
        $wpdb->delete( $v_t, [ 'id' => $vid, 'restaurant_id' => $restaurant_id ] );
        qrrs_option_redirect( 'option_value_deleted', $menu_id );
    }

    if ( 'opt_delete_group' === $action ) {
        $gid = intval( $_POST['group_id'] ?? 0 );
        $wpdb->update(
            $g_t,
            [ 'status' => 'inactive' ],
            [ 'id' => $gid, 'restaurant_id' => $restaurant_id, 'menu_item_id' => $menu_id ]
        );
        qrrs_option_redirect( 'option_group_hidden', $menu_id );
    }
}

function qrrs_option_render( $restaurant_id, $is_admin ) {
    global $wpdb;
    $menu_t = $wpdb->prefix . 'qrrs_items';

    if ( ! $is_admin ) {
        echo '<div class="qrrs-inv-empty-state"><h3>Menu options are managed by admins only.</h3></div>';
        return;
    }

    $base     = add_query_arg( [ 'tab' => 'inventory', 'inv_section' => 'menu-options' ], home_url( '/restaurant-dashboard/' ) );
    $legacy_n = qrrs_legacy_variant_count( $restaurant_id );
    ?>

    <?php if ( $legacy_n > 0 ) : ?>
        <div class="qrrs-inv-card" style="border-left:4px solid #f59e0b;">
            <form method="post" action="<?php echo esc_url( $base ); ?>" class="qrrs-inv-inline-form">
                <?php wp_nonce_field( 'qrrs_inventory_action', 'qrrs_inventory_nonce' ); ?>
                <input type="hidden" name="qrrs_inventory_action" value="opt_migrate_variants">
                <span class="qrrs-inv-muted" style="margin:0;">
                    <strong class="qrrs-inv-item-name"><?php echo intval( $legacy_n ); ?></strong> item(s) still use the old Variants list. Move them to an "Extras" add-on group (price 0, recipes kept).
                </span>
                <button type="submit" class="qrrs-inv-btn qrrs-inv-btn--sm">Move Old Variants</button>
            </form>
        </div>
    <?php endif; ?>

    <?php
    $menus = $wpdb->get_results( $wpdb->prepare(
        "SELECT id, item_name, price FROM $menu_t WHERE restaurant_id = %d ORDER BY item_name ASC",
        $restaurant_id
    ) );
    $sel = intval( $_GET['om'] ?? 0 );
    if ( ! $sel && $menus ) {
        $sel = (int) $menus[0]->id;
    }
    $sel_menu = null;
    foreach ( $menus as $m ) {
        if ( (int) $m->id === $sel ) {
            $sel_menu = $m;
        }
    }
    ?>

    <div class="qrrs-inv-card">
        <h3 class="qrrs-inv-section-title">Menu Options Setup</h3>
        <form method="get" action="<?php echo esc_url( home_url( '/restaurant-dashboard/' ) ); ?>" class="qrrs-inv-inline-form">
            <input type="hidden" name="tab" value="inventory">
            <input type="hidden" name="inv_section" value="menu-options">
            <div class="qrrs-inv-field" style="min-width:260px;">
                <label class="qrrs-inv-label" for="qrrs_om_select">Menu Item</label>
                <select id="qrrs_om_select" name="om" onchange="this.form.submit()" class="qrrs-inv-select">
                    <?php foreach ( $menus as $m ) : ?>
                        <option value="<?php echo intval( $m->id ); ?>" <?php selected( $sel, (int) $m->id ); ?>>
                            <?php echo esc_html( $m->item_name . ' (Base ৳' . number_format( (float) $m->price, 2 ) . ')' ); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
        </form>
        <p class="qrrs-inv-muted">Size groups (pick one): Quarter / Half / Full, or 250ml / 500ml / 1L. Each size has its full price and a recipe factor. Add-on groups (pick many) add an extra price.</p>
    </div>

    <?php if ( $sel_menu ) :
        $groups = qrrs_option_groups_for_item( $restaurant_id, $sel_menu->id );
        ?>
        <div class="qrrs-inv-card">
            <h3 class="qrrs-inv-section-title">Add Option Group</h3>
            <form method="post" action="<?php echo esc_url( $base ); ?>">
                <?php wp_nonce_field( 'qrrs_inventory_action', 'qrrs_inventory_nonce' ); ?>
                <input type="hidden" name="qrrs_inventory_action" value="opt_add_group">
                <input type="hidden" name="menu_item_id" value="<?php echo intval( $sel_menu->id ); ?>">

                <div class="qrrs-inv-form-grid">
                    <div class="qrrs-inv-field">
                        <label class="qrrs-inv-label" for="qrrs_grp_name">Group Name *</label>
                        <input id="qrrs_grp_name" type="text" name="group_name" placeholder="e.g. Size or Extra" required class="qrrs-inv-input">
                    </div>
                    <div class="qrrs-inv-field">
                        <label class="qrrs-inv-label" for="qrrs_grp_type">Group Type</label>
                        <select id="qrrs_grp_type" name="group_type" class="qrrs-inv-select">
                            <option value="size">Size (pick one)</option>
                            <option value="addon">Add-on (pick many)</option>
                        </select>
                    </div>
                    <div class="qrrs-inv-field" style="justify-content:flex-end;">
                        <label class="qrrs-inv-inline-form" style="cursor:pointer; min-height:40px;">
                            <input type="checkbox" name="is_required" value="1" checked>
                            <span class="qrrs-inv-item-name">Required (size)</span>
                        </label>
                    </div>
                </div>

                <div class="qrrs-inv-actions">
                    <button type="submit" class="qrrs-inv-btn">
                        <span class="material-icons-outlined">add_circle</span>
                        <span>Add Group</span>
                    </button>
                </div>
            </form>
        </div>

        <?php if ( empty( $groups ) ) : ?>
            <div class="qrrs-inv-card">
                <p class="qrrs-inv-muted" style="margin:0;">No option groups yet. The base price of this item is used as it is.</p>
            </div>
        <?php endif; ?>

        <?php foreach ( $groups as $g ) :
            $is_size = ( 'size' === $g->group_type );
            ?>
            <div class="qrrs-inv-card">
                <div class="qrrs-inv-top-bar">
                    <div>
                        <h3 class="qrrs-inv-section-title" style="margin-bottom:2px;">
                            <?php echo esc_html( $g->group_name ); ?>
                            <span class="qrrs-inv-pill qrrs-inv-pill--ok" style="margin-left:8px;">
                                <?php echo $is_size ? 'Size · Pick One' . ( $g->is_required ? ' · Required' : '' ) : 'Add-on · Pick Many'; ?>
                            </span>
                        </h3>
                    </div>

                    <form method="post" action="<?php echo esc_url( $base ); ?>" onsubmit="return confirm('Hide this group? Past orders are not changed.');" class="qrrs-inv-actions qrrs-inv-actions--compact">
                        <?php wp_nonce_field( 'qrrs_inventory_action', 'qrrs_inventory_nonce' ); ?>
                        <input type="hidden" name="qrrs_inventory_action" value="opt_delete_group">
                        <input type="hidden" name="menu_item_id" value="<?php echo intval( $sel_menu->id ); ?>">
                        <input type="hidden" name="group_id" value="<?php echo intval( $g->id ); ?>">
                        <button type="submit" class="qrrs-inv-btn qrrs-inv-btn--danger qrrs-inv-btn--sm">Hide Group</button>
                    </form>
                </div>

                <div class="qrrs-inv-table-scroll">
                    <table class="qrrs-inv-table">
                        <thead>
                            <tr>
                                <th>Option</th>
                                <th>Price (৳) <?php echo $is_size ? '(Full Price)' : '(Extra)'; ?></th>
                                <?php if ( $is_size && ! qrrs_outlet_is_fixed() ) : ?><th>Recipe Factor</th>
                                <?php endif; ?>
                                <th>Action</th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php foreach ( $g->values as $v ) : ?>
                            <tr>
                                <td><span class="qrrs-inv-item-name"><?php echo esc_html( $v->value_name ); ?></span></td>
                                <td><?php echo esc_html( number_format( (float) $v->price, 2 ) ); ?>
                                    <?php if ( qrrs_outlet_is_fixed() ) : ?><div class="qrrs-inv-item-meta">Making: <?php echo esc_html( number_format( (float) ( $v->making_charge ?? 0 ), 2 ) ); ?></div><?php endif; ?></td>
                                <?php if ( $is_size && ! qrrs_outlet_is_fixed() ) : ?>
                                    <td><?php echo esc_html( rtrim( rtrim( number_format( (float) $v->recipe_factor, 4, '.', '' ), '0' ), '.' ) ); ?></td>
                                <?php endif; ?>
                                <td>
                                    <form method="post" action="<?php echo esc_url( $base ); ?>" onsubmit="return confirm('Remove this option?');" class="qrrs-inv-actions qrrs-inv-actions--compact">
                                        <?php wp_nonce_field( 'qrrs_inventory_action', 'qrrs_inventory_nonce' ); ?>
                                        <input type="hidden" name="qrrs_inventory_action" value="opt_delete_value">
                                        <input type="hidden" name="menu_item_id" value="<?php echo intval( $sel_menu->id ); ?>">
                                        <input type="hidden" name="value_id" value="<?php echo intval( $v->id ); ?>">
                                        <button type="submit" class="qrrs-inv-btn qrrs-inv-btn--danger qrrs-inv-btn--sm">Remove</button>
                                    </form>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        <?php if ( empty( $g->values ) ) : ?>
                            <tr><td colspan="<?php echo $is_size ? 4 : 3; ?>" class="qrrs-inv-empty-cell">No options yet.</td></tr>
                        <?php endif; ?>
                        </tbody>
                    </table>
                </div>

                <form method="post" action="<?php echo esc_url( $base ); ?>" class="qrrs-inv-inline-form" style="margin-top:14px;">
                    <?php wp_nonce_field( 'qrrs_inventory_action', 'qrrs_inventory_nonce' ); ?>
                    <input type="hidden" name="qrrs_inventory_action" value="opt_add_value">
                    <input type="hidden" name="menu_item_id" value="<?php echo intval( $sel_menu->id ); ?>">
                    <input type="hidden" name="group_id" value="<?php echo intval( $g->id ); ?>">
                    <input type="text" name="value_name" placeholder="<?php echo $is_size ? 'e.g. Half' : 'e.g. Extra Cheese'; ?>" required class="qrrs-inv-input qrrs-inv-input--narrow">
                    <input type="number" name="price" step="0.01" min="0" placeholder="<?php echo $is_size ? 'Full price' : 'Extra price'; ?>" required class="qrrs-inv-input qrrs-inv-input--narrow">
                    <?php if ( qrrs_outlet_is_fixed() ) : ?><input type="number" name="making_charge" step="0.01" min="0" placeholder="Making charge" class="qrrs-inv-input qrrs-inv-input--narrow" title="Making charge (fixed cost per portion)"><?php endif; ?>
                    <?php if ( $is_size && ! qrrs_outlet_is_fixed() ) : ?>
                        <input type="number" name="recipe_factor" step="0.0001" min="0.0001" value="1" required class="qrrs-inv-input qrrs-inv-input--narrow" title="Half = 0.5, Full = 1">
                    <?php endif; ?>
                    <button type="submit" class="qrrs-inv-btn qrrs-inv-btn--secondary">
                        <span class="material-icons-outlined">add</span>
                        <span>Add Option</span>
                    </button>
                </form>
            </div>
        <?php endforeach; ?>
    <?php endif;
}

/** Items that still have old-style comma variants (variants_json). */
function qrrs_legacy_variant_count( $restaurant_id ) {
    global $wpdb;
    $n    = 0;
    $rows = $wpdb->get_col( $wpdb->prepare(
        "SELECT variants_json FROM {$wpdb->prefix}qrrs_items WHERE restaurant_id = %d AND variants_json IS NOT NULL AND variants_json NOT IN ('', '[]', 'null')",
        $restaurant_id
    ) );
    foreach ( $rows as $json ) {
        $arr = json_decode( (string) $json, true );
        if ( is_array( $arr ) && ! empty( $arr ) ) {
            $n++;
        }
    }
    return $n;
}

/**
 * Moves old variants into an "Extras" add-on group per item (price 0, same names, so
 * existing variant recipes still match), then clears the old list. Safe to run again.
 */
function qrrs_migrate_legacy_variants( $restaurant_id ) {
    global $wpdb;
    $menu_t = $wpdb->prefix . 'qrrs_items';
    $g_t    = $wpdb->prefix . 'qrrs_menu_option_groups';
    $v_t    = $wpdb->prefix . 'qrrs_menu_option_values';
    $done   = 0;

    $items = $wpdb->get_results( $wpdb->prepare(
        "SELECT id, variants_json FROM $menu_t WHERE restaurant_id = %d AND variants_json IS NOT NULL AND variants_json NOT IN ('', '[]', 'null')",
        $restaurant_id
    ) );

    foreach ( $items as $it ) {
        $names = array_values( array_unique( array_filter( array_map( 'trim', (array) json_decode( (string) $it->variants_json, true ) ) ) ) );
        if ( empty( $names ) ) {
            continue;
        }

        $gid = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT id FROM $g_t WHERE restaurant_id = %d AND menu_item_id = %d AND group_type = 'addon' AND group_name = 'Extras' AND status = 'active' LIMIT 1",
            $restaurant_id,
            $it->id
        ) );
        if ( ! $gid ) {
            $wpdb->insert( $g_t, [
                'restaurant_id' => $restaurant_id,
                'menu_item_id'  => $it->id,
                'group_name'    => 'Extras',
                'group_type'    => 'addon',
                'is_required'   => 0,
                'sort_order'    => 0,
                'status'        => 'active',
            ] );
            $gid = (int) $wpdb->insert_id;
        }
        foreach ( $names as $name ) {
            $exists = $wpdb->get_var( $wpdb->prepare(
                "SELECT id FROM $v_t WHERE group_id = %d AND value_name = %s",
                $gid,
                $name
            ) );
            if ( ! $exists ) {
                $wpdb->insert( $v_t, [
                    'restaurant_id' => $restaurant_id,
                    'group_id'      => $gid,
                    'menu_item_id'  => $it->id,
                    'value_name'    => $name,
                    'price'         => 0,
                    'recipe_factor' => 1,
                    'sort_order'    => 0,
                    'status'        => 'active',
                ] );
            }
        }
        $wpdb->update( $menu_t, [ 'variants_json' => '[]' ], [ 'id' => $it->id, 'restaurant_id' => $restaurant_id ] );
        $done++;
    }
    return $done;
}

/**
 * Public AJAX: option groups of one menu item (used by Take Order).
 * Returns only active groups and values. Legacy variants_json add-ons are added by the page itself.
 */
function qrrs_ajax_get_item_options() {
    global $wpdb;
    $rid     = intval( $_REQUEST['restaurant_id'] ?? 0 );
    $item_id = intval( $_REQUEST['item_id'] ?? 0 );
    $menu    = $wpdb->get_var( $wpdb->prepare(
        "SELECT id FROM {$wpdb->prefix}qrrs_items WHERE id = %d AND restaurant_id = %d",
        $item_id,
        $rid
    ) );
    if ( ! $menu ) {
        wp_send_json_error( 'Item not found.' );
    }
    $groups = qrrs_option_groups_for_item( $rid, $item_id );
    $out    = [];
    foreach ( $groups as $g ) {
        $out[] = [
            'id'       => (int) $g->id,
            'name'     => $g->group_name,
            'type'     => $g->group_type,
            'required' => (int) $g->is_required,
            'values'   => array_map( fn( $v ) => [
                'id'    => (int) $v->id,
                'name'  => $v->value_name,
                'price' => (float) $v->price,
            ], $g->values ),
        ];
    }
    wp_send_json_success( [ 'groups' => $out ] );
}
add_action( 'wp_ajax_qrrs_get_item_options', 'qrrs_ajax_get_item_options' );
add_action( 'wp_ajax_nopriv_qrrs_get_item_options', 'qrrs_ajax_get_item_options' );

/**
 * Server-side VAT, service charge and grand total (same rules as the browser):
 *  - VAT = taxable items (not tax-free) x restaurant tax %
 *  - Service charge = subtotal x service %, dine-in only (take-out and delivery: 0)
 */
function qrrs_compute_charges( $restaurant_id, $subtotal, $taxable, $order_type, $delivery_charge = 0.0 ) {
    global $wpdb;
    $rates = $wpdb->get_row( $wpdb->prepare(
        "SELECT tax_percent, service_charge_percent FROM {$wpdb->prefix}qrrs_restaurants WHERE id = %d",
        intval( $restaurant_id )
    ) );
    $tax_rate = $rates ? (float) $rates->tax_percent : 0.0;
    $sc_rate  = $rates ? (float) $rates->service_charge_percent : 0.0;

    $vat      = round( $taxable * $tax_rate / 100, 2 );
    $sc       = ( 'dine_in' === $order_type ) ? round( $subtotal * $sc_rate / 100, 2 ) : 0.0;
    $delivery = round( max( 0, (float) $delivery_charge ), 2 );

    return [
        'vat'      => $vat,
        'sc'       => $sc,
        'delivery' => $delivery,
        'grand'    => round( $subtotal + $vat + $sc + $delivery, 2 ),
    ];
}

/**
 * Server-side check of every cart line. Prices are recalculated here, never taken from the browser.
 *  - size values: must be active values of an active size group of this item; one per group;
 *    every required group must have one. Unit price = sum of the chosen size values' prices.
 *  - add-ons: names must be active add-on values of this item (or legacy variants). Extra price added.
 *  - no required size group: the menu item's price is the base; optional sizes are added to it.
 * Returns [ 'lines' => [...], 'subtotal' => float ] or a WP_Error-like string message.
 */
function qrrs_validate_order_items( $restaurant_id, array $items ) {
    global $wpdb;
    $menu_t = $wpdb->prefix . 'qrrs_items';
    $g_t    = $wpdb->prefix . 'qrrs_menu_option_groups';
    $v_t    = $wpdb->prefix . 'qrrs_menu_option_values';

    $lines    = [];
    $subtotal = 0.0;

    foreach ( $items as $it ) {
        if ( ! empty( $it['auto_free'] ) ) {
            continue;
        }
        $item_id = intval( $it['id'] ?? 0 );
        $qty     = intval( $it['qty'] ?? 0 );
        if ( $item_id <= 0 || $qty <= 0 || $qty > 999 ) {
            return 'Invalid item quantity.';
        }
        $menu = $wpdb->get_row( $wpdb->prepare(
            "SELECT id, item_name, price, variants_json, is_tax_free FROM $menu_t WHERE id = %d AND restaurant_id = %d",
            $item_id,
            $restaurant_id
        ) );
        if ( ! $menu ) {
            return 'An item in your cart is no longer available.';
        }

        // ---- size values ----
        $size_ids_raw = array_filter( array_map( 'intval', explode( ',', (string) ( $it['size_value_ids'] ?? '' ) ) ) );
        $size_ids     = [];
        $size_price   = 0.0;
        $size_names   = [];
        $seen_groups  = [];
        foreach ( $size_ids_raw as $vid ) {
            $row = $wpdb->get_row( $wpdb->prepare(
                "SELECT v.id, v.value_name, v.price, v.group_id
                 FROM $v_t v JOIN $g_t g ON g.id = v.group_id
                 WHERE v.id = %d AND v.menu_item_id = %d AND v.restaurant_id = %d
                   AND v.status = 'active' AND g.status = 'active' AND g.group_type = 'size'",
                $vid,
                $item_id,
                $restaurant_id
            ) );
            if ( ! $row ) {
                return 'A size option is no longer available. Please refresh the page.';
            }
            if ( isset( $seen_groups[ $row->group_id ] ) ) {
                return 'Choose only one option per size group.';
            }
            $seen_groups[ $row->group_id ] = true;
            $size_ids[]   = (int) $row->id;
            $size_names[] = $row->value_name;
            $size_price  += (float) $row->price;
        }
        $required_groups = $wpdb->get_col( $wpdb->prepare(
            "SELECT id FROM $g_t WHERE menu_item_id = %d AND restaurant_id = %d AND status = 'active' AND group_type = 'size' AND is_required = 1",
            $item_id,
            $restaurant_id
        ) );
        foreach ( $required_groups as $gid ) {
            if ( ! isset( $seen_groups[ (int) $gid ] ) ) {
                return 'Please choose a size for ' . $menu->item_name . '.';
            }
        }

        // ---- add-ons ----
        $legacy     = (array) json_decode( (string) $menu->variants_json, true );
        $addon_rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT v.value_name, v.price FROM $v_t v JOIN $g_t g ON g.id = v.group_id
             WHERE v.menu_item_id = %d AND v.restaurant_id = %d AND v.status = 'active'
               AND g.status = 'active' AND g.group_type = 'addon'",
            $item_id,
            $restaurant_id
        ) );
        $addon_price_map = [];
        foreach ( $addon_rows as $ar ) {
            $addon_price_map[ $ar->value_name ] = (float) $ar->price;
        }
        foreach ( $legacy as $ln ) {
            if ( ! isset( $addon_price_map[ $ln ] ) ) {
                $addon_price_map[ $ln ] = 0.0;
            }
        }

        $chosen_addons = [];
        $addon_price   = 0.0;
        $addon_text    = (string) ( $it['variants_selected'] ?? '' );
        foreach ( array_unique( array_filter( array_map( 'trim', explode( ',', $addon_text ) ) ) ) as $an ) {
            if ( ! array_key_exists( $an, $addon_price_map ) ) {
                return 'An add-on for ' . $menu->item_name . ' is no longer available.';
            }
            $chosen_addons[] = $an;
            $addon_price    += $addon_price_map[ $an ];
        }

        $base = ! empty( $required_groups ) ? 0.0 : (float) $menu->price;
        $unit = round( $base + $size_price + $addon_price, 2 );

        $label = implode( ' + ', $size_names );
        $name  = $menu->item_name . ( $label ? ' (' . $label . ')' : '' );

        $eff_unit = $unit;
        if ( function_exists( 'qrrs_best_offer_for_item' ) ) {
            $ofr = qrrs_best_offer_for_item( $restaurant_id, $item_id, $unit, $size_ids, $qty );
            if ( $ofr ) {
                $eff_unit = qrrs_offer_unit_price( $ofr['type'], $ofr['amount'], $ofr['get_qty'], $unit, $qty );
            }
        }

        $line_total = round( $eff_unit * $qty, 2 );
        $lines[]    = [
            'tax_free'          => (int) $menu->is_tax_free,
            'line_total'        => $line_total,
            'id'                => $item_id,
            'item_id'           => $item_id,
            'name'              => mb_substr( $name, 0, 100 ),
            'qty'               => $qty,
            'price'             => $unit,
            'variants_selected' => implode( ', ', $chosen_addons ),
            'size_value_ids'    => implode( ',', $size_ids ),
            'size_name'         => mb_substr( $label, 0, 255 ),
        ];
        $subtotal += $eff_unit * $qty;
    }

    if ( function_exists( 'qrrs_buyget_for_item' ) ) {
        $free_lines = [];
        foreach ( $lines as $ln ) {
            $sids = array_filter( array_map( 'intval', explode( ',', (string) $ln['size_value_ids'] ) ) );
            $bg   = qrrs_buyget_for_item( $restaurant_id, intval( $ln['item_id'] ), $sids );
            if ( ! $bg || $bg['amount'] < 1 ) {
                continue;
            }
            $n = (int) floor( $ln['qty'] / $bg['amount'] ) * (int) $bg['get_qty'];
            if ( $n <= 0 ) {
                continue;
            }
            $fmenu        = $wpdb->get_row( $wpdb->prepare(
                "SELECT is_tax_free FROM $menu_t WHERE id = %d AND restaurant_id = %d",
                $bg['free_item_id'],
                $restaurant_id
            ) );
            $free_lines[] = [
                'tax_free'          => $fmenu ? (int) $fmenu->is_tax_free : 0,
                'line_total'        => 0.0,
                'id'                => $bg['free_item_id'],
                'item_id'           => $bg['free_item_id'],
                'name'              => mb_substr( 'Free: ' . $bg['free_name'] . ' (' . $bg['name'] . ')', 0, 100 ),
                'qty'               => $n,
                'price'             => 0.0,
                'variants_selected' => '',
                'size_value_ids'    => '',
                'size_name'         => '',
            ];
        }
        $lines = array_merge( $lines, $free_lines );
    }

    $taxable = 0.0;
    foreach ( $lines as $ln ) {
        if ( 0 === (int) $ln['tax_free'] ) {
            $taxable += $ln['line_total'];
        }
    }

    return [ 'lines' => $lines, 'subtotal' => round( $subtotal, 2 ), 'taxable' => round( $taxable, 2 ) ];
}