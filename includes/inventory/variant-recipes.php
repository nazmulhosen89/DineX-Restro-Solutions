<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Variant (add-on) recipes.
 * A variant such as "Extra Cheese" or "Spicy" can add ingredients on top of the base recipe.
 * Half / Full sizes should be separate menu items (they have different prices), each with its own recipe.
 */

function qrrs_variant_is_locked_outlet( $restaurant_id ) {
    global $wpdb;
    return 'fixed' === (string) $wpdb->get_var( $wpdb->prepare( "SELECT costing_mode FROM {$wpdb->prefix}qrrs_restaurants WHERE id = %d", intval( $restaurant_id ) ) );
}

function qrrs_variant_redirect( $status ) {
    wp_safe_redirect( add_query_arg( [
        'tab'         => 'inventory',
        'inv_section' => 'variant-recipes',
        'status'      => $status,
        'vm'          => intval( $_POST['menu_item_id'] ?? 0 ),
    ], home_url( '/restaurant-dashboard/' ) ) );
    exit;
}

/** Ingredient lines for one selected variant of one menu item (used by order deduction). */
function qrrs_variant_recipe_lines( $restaurant_id, $menu_item_id, $variant_name ) {
    global $wpdb;
    return $wpdb->get_results( $wpdb->prepare(
        "SELECT vr.inventory_item_id, vr.quantity_required, vr.unit_id, vr.wastage_percent,
                i.unit_id AS item_unit_id, i.cost_per_unit
         FROM {$wpdb->prefix}qrrs_variant_recipes vr
         JOIN {$wpdb->prefix}qrrs_inventory_items i ON i.id = vr.inventory_item_id
         WHERE vr.restaurant_id = %d AND vr.menu_item_id = %d AND vr.variant_name = %s",
        $restaurant_id,
        intval( $menu_item_id ),
        $variant_name
    ) );
}

function qrrs_variant_handle_actions( $restaurant_id, $can_manage ) {
    if ( qrrs_variant_is_locked_outlet( $restaurant_id ) ) return;
    global $wpdb;
    $vr_t   = $wpdb->prefix . 'qrrs_variant_recipes';
    $item_t = $wpdb->prefix . 'qrrs_inventory_items';
    $menu_t = $wpdb->prefix . 'qrrs_items';
    $action = sanitize_key( $_POST['qrrs_inventory_action'] ?? '' );

    if ( ! isset( $_POST['qrrs_inventory_nonce'] ) || ! wp_verify_nonce( $_POST['qrrs_inventory_nonce'], 'qrrs_inventory_action' ) ) {
        wp_die( 'Security check failed' );
    }
    if ( ! $can_manage ) {
        qrrs_variant_redirect( 'error' );
    }

    if ( 'variant_add_line' === $action ) {
        $menu_id = intval( $_POST['menu_item_id'] ?? 0 );
        $variant = sanitize_text_field( wp_unslash( $_POST['variant_name'] ?? '' ) );
        $item_id = intval( $_POST['inventory_item_id'] ?? 0 );
        $qty     = floatval( $_POST['quantity'] ?? 0 );
        $waste   = floatval( $_POST['wastage_percent'] ?? 0 );

        $menu    = $wpdb->get_row( $wpdb->prepare( "SELECT id, variants_json FROM $menu_t WHERE id = %d AND restaurant_id = %d", $menu_id, $restaurant_id ) );
        $allowed = $menu ? (array) json_decode( (string) $menu->variants_json, true ) : [];
        if ( ! $menu || '' === $variant || ! in_array( $variant, $allowed, true ) ) {
            qrrs_variant_redirect( 'variant_invalid' );
        }
        $inv = $wpdb->get_row( $wpdb->prepare(
            "SELECT id, unit_id FROM $item_t WHERE id = %d AND restaurant_id = %d AND status = 'active'",
            $item_id,
            $restaurant_id
        ) );
        if ( ! $inv ) {
            qrrs_variant_redirect( 'variant_item_invalid' );
        }
        if ( $qty <= 0 || $waste < 0 || $waste > 100 ) {
            qrrs_variant_redirect( 'variant_qty_invalid' );
        }
        $wpdb->insert( $vr_t, [
            'restaurant_id'     => $restaurant_id,
            'menu_item_id'      => $menu_id,
            'variant_name'      => $variant,
            'inventory_item_id' => $item_id,
            'quantity_required' => round( $qty, 4 ),
            'unit_id'           => intval( $inv->unit_id ),
            'wastage_percent'   => round( $waste, 2 ),
            'created_at'        => current_time( 'mysql' ),
        ] );
        qrrs_variant_redirect( 'variant_saved' );
    }

    if ( 'variant_delete_line' === $action ) {
        $line_id = intval( $_POST['line_id'] ?? 0 );
        $wpdb->delete( $vr_t, [ 'id' => $line_id, 'restaurant_id' => $restaurant_id ] );
        qrrs_variant_redirect( 'variant_deleted' );
    }
}

function qrrs_variant_render( $restaurant_id, $can_manage ) {
    if ( qrrs_variant_is_locked_outlet( $restaurant_id ) ) {
        echo "<div class='qrrs-toast error'>Variant recipes are not used at a fixed-rate outlet.</div>";
        return;
    }
    global $wpdb;
    $vr_t   = $wpdb->prefix . 'qrrs_variant_recipes';
    $item_t = $wpdb->prefix . 'qrrs_inventory_items';
    $unit_t = $wpdb->prefix . 'qrrs_inventory_units';
    $menu_t = $wpdb->prefix . 'qrrs_items';

    if ( ! $can_manage ) {
        echo '<div class="qrrs-inv-empty-state"><h3>Variant recipes are for managers and admins only.</h3></div>';
        return;
    }

    $base  = add_query_arg( [ 'tab' => 'inventory', 'inv_section' => 'variant-recipes' ], home_url( '/restaurant-dashboard/' ) );
    $menus = $wpdb->get_results( $wpdb->prepare(
        "SELECT id, item_name, variants_json FROM $menu_t WHERE restaurant_id = %d ORDER BY item_name ASC",
        $restaurant_id
    ) );
    $with_variants = array_filter( $menus, fn( $m ) => ! empty( json_decode( (string) $m->variants_json, true ) ) );

    $sel = intval( $_GET['vm'] ?? 0 );
    if ( ! $sel && $with_variants ) {
        $sel = (int) reset( $with_variants )->id;
    }
    $sel_menu = null;
    foreach ( $with_variants as $m ) {
        if ( (int) $m->id === $sel ) {
            $sel_menu = $m;
        }
    }
    $items = $wpdb->get_results( $wpdb->prepare(
        "SELECT i.id, i.item_name, u.unit_code FROM $item_t i
         LEFT JOIN $unit_t u ON u.id = i.unit_id
         WHERE i.restaurant_id = %d AND i.status = 'active' ORDER BY i.item_name ASC",
        $restaurant_id
    ) );
    ?>
    <div class="qrrs-inv-card">
        <h3 class="qrrs-inv-section-title">Variant Recipes</h3>
        <p class="qrrs-inv-muted">Add-on ingredients for variants (like Extra Cheese or Spicy). They are added on top of the base recipe when the customer picks that variant. Half and Full sizes should be separate menu items.</p>

        <?php if ( empty( $with_variants ) ) : ?>
            <p class="qrrs-inv-muted">No menu item has variants yet. Add variants in the Menu &rarr; Items form first.</p>
        <?php else : ?>
            <form method="get" action="<?php echo esc_url( home_url( '/restaurant-dashboard/' ) ); ?>" class="qrrs-inv-inline-form" style="margin-top:14px;">
                <input type="hidden" name="tab" value="inventory">
                <input type="hidden" name="inv_section" value="variant-recipes">
                <div class="qrrs-inv-field" style="min-width:240px;">
                    <label class="qrrs-inv-label" for="qrrs_vm_select">Menu Item</label>
                    <select id="qrrs_vm_select" name="vm" onchange="this.form.submit()" class="qrrs-inv-select">
                        <?php foreach ( $with_variants as $m ) : ?>
                            <option value="<?php echo intval( $m->id ); ?>" <?php selected( $sel, (int) $m->id ); ?>><?php echo esc_html( $m->item_name ); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </form>
        <?php endif; ?>
    </div>

    <?php if ( $sel_menu ) :
        $variants = (array) json_decode( (string) $sel_menu->variants_json, true );
        $lines    = $wpdb->get_results( $wpdb->prepare(
            "SELECT vr.*, i.item_name, u.unit_code FROM $vr_t vr
             JOIN $item_t i ON i.id = vr.inventory_item_id
             LEFT JOIN $unit_t u ON u.id = vr.unit_id
             WHERE vr.restaurant_id = %d AND vr.menu_item_id = %d
             ORDER BY vr.variant_name ASC, vr.id ASC",
            $restaurant_id,
            $sel_menu->id
        ) );
        $fmt = function ( $n ) {
            return rtrim( rtrim( number_format( (float) $n, 3, '.', '' ), '0' ), '.' );
        };
        ?>
        <div class="qrrs-inv-card">
            <h3 class="qrrs-inv-section-title">Add Ingredient to a Variant</h3>
            <form method="post" action="<?php echo esc_url( $base ); ?>">
                <?php wp_nonce_field( 'qrrs_inventory_action', 'qrrs_inventory_nonce' ); ?>
                <input type="hidden" name="qrrs_inventory_action" value="variant_add_line">
                <input type="hidden" name="menu_item_id" value="<?php echo intval( $sel_menu->id ); ?>">

                <div class="qrrs-inv-form-grid">
                    <div class="qrrs-inv-field">
                        <label class="qrrs-inv-label" for="qrrs_vr_variant">Variant *</label>
                        <select id="qrrs_vr_variant" name="variant_name" required class="qrrs-inv-select">
                            <?php foreach ( $variants as $v ) : ?>
                                <option value="<?php echo esc_attr( $v ); ?>"><?php echo esc_html( $v ); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="qrrs-inv-field">
                        <label class="qrrs-inv-label" for="qrrs_vr_item">Raw Material *</label>
                        <select id="qrrs_vr_item" name="inventory_item_id" required class="qrrs-inv-select">
                            <option value="">Select item</option>
                            <?php foreach ( $items as $it ) : ?>
                                <option value="<?php echo intval( $it->id ); ?>"><?php echo esc_html( $it->item_name . ' (' . $it->unit_code . ')' ); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="qrrs-inv-field">
                        <label class="qrrs-inv-label" for="qrrs_vr_qty">Quantity Per Portion *</label>
                        <input id="qrrs_vr_qty" type="number" step="0.0001" min="0.0001" name="quantity" required class="qrrs-inv-input">
                    </div>
                    <div class="qrrs-inv-field">
                        <label class="qrrs-inv-label" for="qrrs_vr_waste">Wastage %</label>
                        <input id="qrrs_vr_waste" type="number" step="0.01" min="0" max="100" name="wastage_percent" value="0" class="qrrs-inv-input">
                    </div>
                </div>

                <div class="qrrs-inv-actions">
                    <button type="submit" class="qrrs-inv-btn">
                        <span class="material-icons-outlined">add_circle</span>
                        <span>Add Ingredient</span>
                    </button>
                </div>
            </form>
        </div>

        <div class="qrrs-inv-card">
            <h3 class="qrrs-inv-section-title">Variant Ingredients: <?php echo esc_html( $sel_menu->item_name ); ?></h3>
            <div class="qrrs-inv-table-scroll">
                <table class="qrrs-inv-table">
                    <thead>
                        <tr>
                            <th>Variant</th>
                            <th>Ingredient</th>
                            <th>Quantity</th>
                            <th>Wastage</th>
                            <th>Action</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ( $lines as $ln ) : ?>
                        <tr>
                            <td><span class="qrrs-inv-item-name"><?php echo esc_html( $ln->variant_name ); ?></span></td>
                            <td><?php echo esc_html( $ln->item_name ); ?></td>
                            <td><?php echo esc_html( $fmt( $ln->quantity_required ) . ' ' . $ln->unit_code ); ?></td>
                            <td><?php echo esc_html( $fmt( $ln->wastage_percent ) ); ?>%</td>
                            <td>
                                <form method="post" action="<?php echo esc_url( $base ); ?>" onsubmit="return confirm('Remove this ingredient?');" class="qrrs-inv-actions qrrs-inv-actions--compact">
                                    <?php wp_nonce_field( 'qrrs_inventory_action', 'qrrs_inventory_nonce' ); ?>
                                    <input type="hidden" name="qrrs_inventory_action" value="variant_delete_line">
                                    <input type="hidden" name="menu_item_id" value="<?php echo intval( $sel_menu->id ); ?>">
                                    <input type="hidden" name="line_id" value="<?php echo intval( $ln->id ); ?>">
                                    <button type="submit" class="qrrs-inv-btn qrrs-inv-btn--danger qrrs-inv-btn--sm">Remove</button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    <?php if ( empty( $lines ) ) : ?>
                        <tr><td colspan="5" class="qrrs-inv-empty-cell">No variant ingredients yet. The base recipe is used for every order.</td></tr>
                    <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    <?php endif;
}