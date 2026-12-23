<?php
if ( ! defined( 'ABSPATH' ) ) exit;

global $wpdb;

$restaurant_id = qrrs_inventory_get_active_restaurant_id();

if ( ! $restaurant_id ) {
    echo '<div class="qrrs-inv-page"><div class="qrrs-inv-empty-state"><h3>Please select a restaurant first.</h3></div></div>';
    return;
}

$can_manage  = qrrs_inventory_can_manage();
$is_admin    = $can_manage;
$can_purchase = function_exists( 'qrrs_can' ) && qrrs_can( 'inventory.purchase' );
$can_suppliers = function_exists( 'qrrs_can' ) && qrrs_can( 'inventory.supplier.manage' );
$can_stocktake = function_exists( 'qrrs_can' ) && qrrs_can( 'inventory.stocktake' );
$can_wastage = function_exists( 'qrrs_can' ) && qrrs_can( 'inventory.wastage' );
$can_requisition = function_exists( 'qrrs_can' ) && qrrs_can( 'inventory.requisition' );
// Menu Options can be changed by anyone with the Menu Options tab, or with the Menu edit action.
$can_menu_options = ( function_exists( 'qrrs_can' ) && qrrs_can( 'menu.edit' ) )
    || ( function_exists( 'qrrs_user_can_menu_at_restaurant' ) && qrrs_user_can_menu_at_restaurant( 'inventory.menu-options', $restaurant_id ) );
$can_request = qrrs_inventory_can_request();
$section     = isset( $_GET['inv_section'] ) ? sanitize_key( $_GET['inv_section'] ) : 'overview';

$cat_table      = $wpdb->prefix . 'qrrs_inventory_categories';
$unit_table     = $wpdb->prefix . 'qrrs_inventory_units';
$item_table     = $wpdb->prefix . 'qrrs_inventory_items';
$movement_table = $wpdb->prefix . 'qrrs_stock_movements';
$req_table      = $wpdb->prefix . 'qrrs_requisitions';
$req_item_table = $wpdb->prefix . 'qrrs_requisition_items';
$wastage_table  = $wpdb->prefix . 'qrrs_wastage';

if ( ! function_exists( 'qrrs_inventory_redirect' ) ) {
    function qrrs_inventory_redirect( $status, $section = 'overview' ) {
        wp_safe_redirect( add_query_arg( [ 'tab' => 'inventory', 'inv_section' => $section, 'status' => $status ], home_url( '/restaurant-dashboard/' ) ) );
        exit;
    }
}

require_once __DIR__ . '/suppliers.php';
require_once __DIR__ . '/purchases.php';
require_once __DIR__ . '/wastage.php';
require_once __DIR__ . '/csv-import.php';
require_once __DIR__ . '/stock-alerts.php';
require_once __DIR__ . '/reports.php';
require_once __DIR__ . '/stocktake.php';
require_once __DIR__ . '/variant-recipes.php';
require_once __DIR__ . '/option-setup.php';
qrrs_supplier_handle_actions( $restaurant_id );

if ( isset( $_POST['qrrs_inventory_action'] ) ) {
    if ( ! isset( $_POST['qrrs_inventory_nonce'] ) || ! wp_verify_nonce( $_POST['qrrs_inventory_nonce'], 'qrrs_inventory_action' ) ) {
        wp_die( 'Security check failed' );
    }

    $action = sanitize_key( $_POST['qrrs_inventory_action'] );
    $action_permissions = [
        'save_category' => 'inventory.edit', 'save_item' => 'inventory.edit', 'stock_movement' => 'inventory.edit',
        'stocktake_start' => 'inventory.stocktake', 'stocktake_save' => 'inventory.stocktake', 'stocktake_cancel' => 'inventory.stocktake', 'stocktake_finalize' => 'inventory.stocktake',
        'variant_add_line' => 'inventory.edit', 'variant_delete_line' => 'inventory.edit',
        'opt_add_group' => 'menu.edit', 'opt_add_value' => 'menu.edit', 'opt_delete_value' => 'menu.edit', 'opt_delete_group' => 'menu.edit', 'opt_migrate_variants' => 'menu.edit',
        'save_purchase' => 'inventory.purchase', 'save_purchase_settings' => 'inventory.purchase',
        'create_requisition' => 'inventory.requisition', 'requisition_action' => 'inventory.requisition',
        'report_wastage' => 'inventory.wastage', 'approve_wastage' => 'inventory.wastage', 'reject_wastage' => 'inventory.wastage',
    ];
    // Menu option actions (opt_*) are checked by the Menu Options page itself (Menu Options tab or Menu edit).
    $is_option_action = 0 === strpos( $action, 'opt_' );
    if ( isset( $action_permissions[ $action ] ) && ! $is_option_action && ( ! function_exists( 'qrrs_can' ) || ! qrrs_can( $action_permissions[ $action ] ) ) ) {
        if ( function_exists( 'qrrs_page_notice' ) ) qrrs_page_notice( 'Your role cannot perform this inventory action.' );
        return;
    }

    if ( 'save_category' === $action && $is_admin ) {
        $wpdb->insert(
            $cat_table,
            [
                'restaurant_id' => $restaurant_id,
                'category_name' => sanitize_text_field( wp_unslash( $_POST['category_name'] ?? '' ) ),
                'category_type' => sanitize_key( $_POST['category_type'] ?? 'raw_material' ),
                'status'        => 'active',
                'created_by'    => get_current_user_id(),
                'created_at'    => current_time( 'mysql' ),
            ],
            [ '%d', '%s', '%s', '%s', '%d', '%s' ]
        );
        qrrs_inventory_redirect( $wpdb->insert_id ? 'category_saved' : 'error', 'items' );
    }

    if ( in_array( $action, [ 'stocktake_start', 'stocktake_save', 'stocktake_cancel', 'stocktake_finalize' ], true ) ) {
        qrrs_stocktake_handle_actions( $restaurant_id, $can_stocktake );
    }

    if ( in_array( $action, [ 'variant_add_line', 'variant_delete_line' ], true ) ) {
        qrrs_variant_handle_actions( $restaurant_id, $can_manage );
    }

    if ( in_array( $action, [ 'opt_add_group', 'opt_add_value', 'opt_delete_value', 'opt_delete_group' ], true ) ) {
        qrrs_option_handle_actions( $restaurant_id, $can_menu_options );
    }

    if ( 'save_purchase' === $action && $can_purchase ) {
        qrrs_purchase_handle_save( $restaurant_id );
    }

    if ( 'save_purchase_settings' === $action && $can_purchase ) {
        qrrs_purchase_handle_settings( $restaurant_id );
    }

    if ( 'save_item' === $action && $is_admin ) {
        $edit_id = isset( $_POST['edit_id'] ) ? intval( $_POST['edit_id'] ) : 0;
        $data    = [
            'restaurant_id'    => $restaurant_id,
            'category_id'      => intval( $_POST['category_id'] ?? 0 ),
            'unit_id'          => intval( $_POST['unit_id'] ?? 0 ),
            'item_name'        => sanitize_text_field( wp_unslash( $_POST['item_name'] ?? '' ) ),
            'item_type'        => sanitize_key( $_POST['item_type'] ?? 'raw_material' ),
            'sku'              => sanitize_text_field( wp_unslash( $_POST['sku'] ?? '' ) ),
            'min_stock_level'  => floatval( $_POST['min_stock_level'] ?? 0 ),
            'cost_per_unit'    => floatval( $_POST['cost_per_unit'] ?? 0 ),
            'storage_location' => sanitize_text_field( wp_unslash( $_POST['storage_location'] ?? '' ) ),
            'status'           => isset( $_POST['status'] ) ? sanitize_key( $_POST['status'] ) : 'active',
            'updated_at'       => current_time( 'mysql' ),
        ];

        if ( $edit_id ) {
            $saved = $wpdb->update(
                $item_table,
                $data,
                [ 'id' => $edit_id, 'restaurant_id' => $restaurant_id ],
                [ '%d', '%d', '%d', '%s', '%s', '%s', '%f', '%f', '%s', '%s', '%s' ],
                [ '%d', '%d' ]
            );
            qrrs_inventory_redirect( false !== $saved ? 'item_updated' : 'error', 'items' );
        }

        $data['current_stock'] = 0;
        $data['created_by']    = get_current_user_id();
        $data['created_at']    = current_time( 'mysql' );
        $saved = $wpdb->insert(
            $item_table,
            $data,
            [ '%d', '%d', '%d', '%s', '%s', '%s', '%f', '%f', '%s', '%s', '%s', '%f', '%d', '%s' ]
        );

        $new_item_id   = $wpdb->insert_id;
        $opening_stock = isset( $_POST['opening_stock'] ) ? floatval( $_POST['opening_stock'] ) : 0;

        if ( $saved && $opening_stock > 0 ) {
            qrrs_inventory_add_stock_movement( [
                'restaurant_id'     => $restaurant_id,
                'inventory_item_id' => $new_item_id,
                'movement_type'     => 'opening',
                'quantity_in'       => $opening_stock,
                'unit_cost'         => floatval( $_POST['cost_per_unit'] ?? 0 ),
                'reference_type'    => 'inventory_item',
                'reference_id'      => $new_item_id,
                'note'              => 'Opening stock',
            ] );
        }

        qrrs_inventory_redirect( $saved ? 'item_saved' : 'error', 'items' );
    }

    if ( 'stock_movement' === $action && $can_manage ) {
        $movement_type = sanitize_key( $_POST['movement_type'] ?? 'manual_out' );
        $qty           = max( 0, floatval( $_POST['quantity'] ?? 0 ) );
        $is_in         = in_array( $movement_type, [ 'purchase', 'return', 'opening', 'adjustment_in' ], true );

        $saved = qrrs_inventory_add_stock_movement( [
            'restaurant_id'     => $restaurant_id,
            'inventory_item_id' => intval( $_POST['inventory_item_id'] ?? 0 ),
            'movement_type'     => $movement_type,
            'quantity_in'       => $is_in ? $qty : 0,
            'quantity_out'      => $is_in ? 0 : $qty,
            'unit_cost'         => floatval( $_POST['unit_cost'] ?? 0 ),
            'reference_type'    => 'manual',
            'note'              => sanitize_textarea_field( wp_unslash( $_POST['note'] ?? '' ) ),
        ] );

        qrrs_inventory_redirect( $saved ? 'stock_saved' : 'error', $is_in ? 'stock-in' : 'stock-out' );
    }

    if ( 'create_requisition' === $action && $can_request && $can_requisition ) {
        $user  = wp_get_current_user();
        $roles = (array) $user->roles;

        $wpdb->insert(
            $req_table,
            [
                'restaurant_id'  => $restaurant_id,
                'requested_by'   => get_current_user_id(),
                'requested_role' => implode( ',', array_map( 'sanitize_key', $roles ) ),
                'department'     => sanitize_key( $_POST['department'] ?? 'kitchen' ),
                'request_type'   => sanitize_key( $_POST['request_type'] ?? 'raw_material' ),
                'priority'       => sanitize_key( $_POST['priority'] ?? 'normal' ),
                'status'         => 'pending',
                'note'           => sanitize_textarea_field( wp_unslash( $_POST['note'] ?? '' ) ),
                'created_at'     => current_time( 'mysql' ),
            ],
            [ '%d', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s' ]
        );

        $req_id   = $wpdb->insert_id;
        $item_ids = isset( $_POST['req_item_id'] ) ? (array) $_POST['req_item_id'] : [];
        $qtys     = isset( $_POST['req_qty'] ) ? (array) $_POST['req_qty'] : [];
        $notes    = isset( $_POST['req_note'] ) ? (array) $_POST['req_note'] : [];

        foreach ( $item_ids as $index => $item_id ) {
            $item_id = intval( $item_id );
            $qty     = isset( $qtys[ $index ] ) ? floatval( $qtys[ $index ] ) : 0;

            if ( ! $req_id || ! $item_id || $qty <= 0 ) {
                continue;
            }

            $unit_id = $wpdb->get_var(
                $wpdb->prepare( "SELECT unit_id FROM $item_table WHERE id = %d AND restaurant_id = %d", $item_id, $restaurant_id )
            );

            $wpdb->insert(
                $req_item_table,
                [
                    'requisition_id'    => $req_id,
                    'inventory_item_id' => $item_id,
                    'requested_qty'     => $qty,
                    'unit_id'           => intval( $unit_id ),
                    'note'              => isset( $notes[ $index ] ) ? sanitize_text_field( wp_unslash( $notes[ $index ] ) ) : '',
                ],
                [ '%d', '%d', '%f', '%d', '%s' ]
            );
        }

        qrrs_inventory_redirect( $req_id ? 'requisition_saved' : 'error', 'requisitions' );
    }

    if ( 'requisition_action' === $action && $can_requisition ) {
        $req_id     = intval( $_POST['requisition_id'] ?? 0 );
        $req_action = sanitize_key( $_POST['req_action'] ?? '' );

        if ( 'reject' === $req_action ) {
            $wpdb->update( $req_table, [ 'status' => 'rejected', 'approved_by' => get_current_user_id(), 'approved_at' => current_time( 'mysql' ) ], [ 'id' => $req_id, 'restaurant_id' => $restaurant_id ] );
            qrrs_inventory_redirect( 'requisition_rejected', 'requisitions' );
        }

        if ( 'approve' === $req_action ) {
            $wpdb->query(
                $wpdb->prepare(
                    "UPDATE $req_item_table ri
                     INNER JOIN $req_table r ON ri.requisition_id = r.id
                     SET ri.approved_qty = ri.requested_qty
                     WHERE ri.requisition_id = %d AND r.restaurant_id = %d",
                    $req_id,
                    $restaurant_id
                )
            );
            $wpdb->update( $req_table, [ 'status' => 'approved', 'approved_by' => get_current_user_id(), 'approved_at' => current_time( 'mysql' ) ], [ 'id' => $req_id, 'restaurant_id' => $restaurant_id ] );
            qrrs_inventory_redirect( 'requisition_approved', 'requisitions' );
        }

        if ( 'issue' === $req_action ) {
            $req_status = $wpdb->get_var(
                $wpdb->prepare( "SELECT status FROM $req_table WHERE id = %d AND restaurant_id = %d", $req_id, $restaurant_id )
            );

            if ( 'approved' !== $req_status ) {
                qrrs_inventory_redirect( 'approve_before_issue', 'requisitions' );
            }

            $req_items = $wpdb->get_results(
                $wpdb->prepare(
                    "SELECT ri.* FROM $req_item_table ri
                     INNER JOIN $req_table r ON ri.requisition_id = r.id
                     WHERE ri.requisition_id = %d AND r.restaurant_id = %d",
                    $req_id,
                    $restaurant_id
                )
            );

            foreach ( $req_items as $req_item ) {
                $qty         = $req_item->approved_qty > 0 ? $req_item->approved_qty : $req_item->requested_qty;
                $movement_id = qrrs_inventory_add_stock_movement( [
                    'restaurant_id'     => $restaurant_id,
                    'inventory_item_id' => $req_item->inventory_item_id,
                    'movement_type'     => 'requisition_issue',
                    'quantity_out'      => $qty,
                    'reference_type'    => 'requisition',
                    'reference_id'      => $req_id,
                    'note'              => 'Issued against requisition #' . $req_id,
                ] );

                if ( ! $movement_id ) {
                    qrrs_inventory_redirect( 'insufficient_stock', 'requisitions' );
                }

                $wpdb->update( $req_item_table, [ 'issued_qty' => $qty ], [ 'id' => $req_item->id ], [ '%f' ], [ '%d' ] );
            }

            $wpdb->update( $req_table, [ 'status' => 'issued', 'issued_by' => get_current_user_id(), 'issued_at' => current_time( 'mysql' ) ], [ 'id' => $req_id, 'restaurant_id' => $restaurant_id ] );
            qrrs_inventory_redirect( 'requisition_issued', 'requisitions' );
        }
    }

    if ( in_array( $action, [ 'report_wastage', 'approve_wastage', 'reject_wastage' ], true ) ) {
        qrrs_wastage_handle_actions( $restaurant_id, $can_wastage, $can_wastage );
    }
}

if ( isset( $_POST['import_inventory_csv_action'] ) && $is_admin ) {
    qrrs_csv_handle_import( $restaurant_id );
}

$units        = qrrs_inventory_get_units();
$categories   = qrrs_inventory_get_categories( $restaurant_id );
$active_items = qrrs_inventory_get_items( $restaurant_id, true );

$unique_categories = [];
if ( ! empty( $categories ) ) {
    foreach ( $categories as $cat ) {
        $norm_key = strtolower( trim( (string) ( $cat->category_name ?? '' ) ) );
        if ( '' === $norm_key ) {
            continue;
        }
        if ( ! isset( $unique_categories[ $norm_key ] ) ) {
            $unique_categories[ $norm_key ] = $cat;
        }
    }
}

$edit_item_id = isset( $_GET['edit_inventory_item'] ) ? intval( $_GET['edit_inventory_item'] ) : 0;
$edit_item    = $edit_item_id ? $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $item_table WHERE id = %d AND restaurant_id = %d", $edit_item_id, $restaurant_id ) ) : null;

$stats = [
    'items' => intval( $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $item_table WHERE restaurant_id = %d", $restaurant_id ) ) ),
    'low'   => intval( $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $item_table WHERE restaurant_id = %d AND status = 'active' AND current_stock <= min_stock_level", $restaurant_id ) ) ),
    'req'   => intval( $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $req_table WHERE restaurant_id = %d AND status = 'pending'", $restaurant_id ) ) ),
    'waste' => intval( $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $wastage_table WHERE restaurant_id = %d AND status = 'pending'", $restaurant_id ) ) ),
];

$tabs = [
    'overview'        => [ 'label' => 'Overview',         'icon' => 'dashboard' ],
    'items'           => [ 'label' => 'Raw Materials',    'icon' => 'kitchen' ],
    'suppliers'       => [ 'label' => 'Suppliers',        'icon' => 'local_shipping' ],
    'reports'         => [ 'label' => 'Reports',          'icon' => 'assessment' ],
    'stocktake'       => [ 'label' => 'Stocktake',        'icon' => 'fact_check' ],
    'variant-recipes' => [ 'label' => 'Variant Recipes',  'icon' => 'menu_book' ],
    'menu-options'    => [ 'label' => 'Menu Options',     'icon' => 'tune' ],
    'stock-in'        => [ 'label' => 'Stock In',         'icon' => 'add_circle_outline' ],
    'stock-out'       => [ 'label' => 'Stock Out',        'icon' => 'remove_circle_outline' ],
    'requisitions'    => [ 'label' => 'Requisitions',     'icon' => 'assignment' ],
    'wastage'         => [ 'label' => 'Wastage',          'icon' => 'delete_sweep' ],
    'low-stock'       => [ 'label' => 'Low Stock',        'icon' => 'warning_amber' ],
    'ledger'          => [ 'label' => 'Stock Ledger',     'icon' => 'receipt_long' ],
];
$__vr_fixed = (bool) $wpdb->get_var( $wpdb->prepare( "SELECT costing_mode = 'fixed' FROM {$wpdb->prefix}qrrs_restaurants WHERE id = %d", $restaurant_id ) );
$__inv_allowed = array_filter( $tabs, static function ( $meta, $key ) use ( $restaurant_id, $__vr_fixed ) {
    if ( 'variant-recipes' === $key && $__vr_fixed ) return false; // fixed-rate outlets do not use recipes
    return function_exists( 'qrrs_user_can_menu_at_restaurant' )
        && qrrs_user_can_menu_at_restaurant( 'inventory.' . $key, $restaurant_id );
}, ARRAY_FILTER_USE_BOTH );
// every tab is shown; the ones the person may not open are locked, and only allowed sections show
if ( ! isset( $__inv_allowed[ $section ] ) ) {
    $section = (string) ( array_key_first( $__inv_allowed ) ?: 'overview' );
}
?>

<div class="qrrs-inv-page">
    <div class="qrrs-inv-page-header">
        <div class="qrrs-inv-top-bar">
            <div class="qrrs-inv-heading-wrap">
                <span class="qrrs-inv-icon-badge">
                    <span class="material-icons-outlined">inventory_2</span>
                </span>
                <div>
                    <h2 class="qrrs-inv-title">Inventory Management</h2>
                    <p class="qrrs-inv-muted">Raw materials, stock ledger, requisitions, wastage and low stock control.</p>
                </div>
            </div>
            <span class="qrrs-inv-rid-pill">Restaurant ID: <?php echo esc_html( $restaurant_id ); ?></span>
        </div>
    </div>

    <?php if ( isset( $_GET['status'] ) && '' !== $_GET['status'] ) :
        $raw_status = sanitize_key( wp_unslash( $_GET['status'] ) );

        $status_map = [
            // Stocktake
            'stocktake_started'       => [ 'ok',  'Stocktake started. Enter the counted quantities below.' ],
            'stocktake_saved'         => [ 'ok',  'Progress saved.' ],
            'stocktake_cancelled'     => [ 'ok',  'Stocktake cancelled. No stock was changed.' ],
            'stocktake_type_required' => [ 'err', 'Please choose the count type.' ],
            'stocktake_already_open'  => [ 'err', 'A stocktake is already open. Finish or cancel it first.' ],
            'stocktake_value_invalid' => [ 'err', 'Counted quantity must be a number, 0 or more. Nothing was saved.' ],
            'stocktake_not_open'      => [ 'err', 'This stocktake is no longer open.' ],
            'stocktake_adjust_failed' => [ 'err', 'Could not adjust stock. Nothing was finalized.' ],

            // Suppliers
            'supplier_saved'          => [ 'ok',  'Supplier added.' ],
            'supplier_updated'        => [ 'ok',  'Supplier updated.' ],
            'supplier_name_required'  => [ 'err', 'Supplier name is required.' ],

            // Items, Categories, Stock & Requisitions
            'category_saved'          => [ 'ok',  'Category saved.' ],
            'item_saved'              => [ 'ok',  'Inventory item saved.' ],
            'item_updated'            => [ 'ok',  'Inventory item updated.' ],
            'stock_saved'             => [ 'ok',  'Stock movement saved.' ],
            'requisition_saved'       => [ 'ok',  'Requisition submitted.' ],
            'requisition_approved'    => [ 'ok',  'Requisition approved.' ],
            'requisition_rejected'    => [ 'ok',  'Requisition rejected.' ],
            'requisition_issued'      => [ 'ok',  'Requisition issued.' ],
            'approve_before_issue'    => [ 'err', 'Approve the requisition before issuing stock.' ],
            'insufficient_stock'      => [ 'err', 'Insufficient stock to issue this requisition.' ],
            'error'                   => [ 'err', 'Something went wrong. Please try again.' ],

            'variant_saved'        => [ 'ok',  'Variant ingredient added.' ],
            'variant_deleted'      => [ 'ok',  'Ingredient removed.' ],
            'variant_invalid'      => [ 'err', 'Choose a menu item and one of its variants.' ],
            'variant_item_invalid' => [ 'err', 'Choose an active raw material.' ],
            'variant_qty_invalid'  => [ 'err', 'Quantity must be above 0 and wastage between 0 and 100.' ],


            'option_group_saved'    => [ 'ok',  'Option group added.' ],
            'option_value_saved'    => [ 'ok',  'Option value added.' ],
            'option_value_deleted'  => [ 'ok',  'Option value deleted.' ],
            'option_value_hidden'   => [ 'ok',  'Option value is used in past orders, so it was hidden instead of deleted.' ],
            'option_group_hidden'   => [ 'ok',  'Option group hidden.' ],
            'option_menu_invalid'   => [ 'err', 'Please choose a menu item.' ],
            'option_name_required'  => [ 'err', 'Name is required.' ],
            'option_group_invalid'  => [ 'err', 'That group does not belong to this menu item.' ],
            'option_price_invalid'  => [ 'err', 'Price must be 0 or more.' ],
            'option_factor_invalid' => [ 'err', 'Recipe factor must be above 0 (Half = 0.5, Full = 1).' ],
        ];

        if ( preg_match( '/^stocktake_finalized_(\d+)$/', $raw_status, $m ) ) {
            $notice_kind = 'ok';
            $notice_text = 'Stocktake finalized. ' . intval( $m[1] ) . ' item(s) adjusted.';
        } elseif ( isset( $status_map[ $raw_status ] ) ) {
            [ $notice_kind, $notice_text ] = $status_map[ $raw_status ];
        } else {
            $notice_kind = 'ok';
            $notice_text = ucwords( str_replace( '_', ' ', $raw_status ) );
        }

        $notice_cls = 'qrrs-inv-notice ' . ( 'err' === $notice_kind ? 'qrrs-sup-alert--err' : 'qrrs-sup-alert--ok' );
        ?>
        <div class="<?php echo esc_attr( $notice_cls ); ?>"><?php echo esc_html( $notice_text ); ?></div>
    <?php endif; ?>

    <div class="qrrs-inv-tabs" role="tablist" aria-label="Inventory sections">
        <?php foreach ( $tabs as $tab_key => $tab_meta ) :
            $tab_url    = add_query_arg( [ 'tab' => 'inventory', 'inv_section' => $tab_key ], home_url( '/restaurant-dashboard/' ) );
            $is_current = ( $section === $tab_key );
            $tab_cls    = $is_current ? 'qrrs-inv-tab is-active' : 'qrrs-inv-tab';
            ?>
            <?php if ( ! isset( $__inv_allowed[ $tab_key ] ) ) : ?><span class="qrrs-inv-tab is-locked" aria-disabled="true"><?php echo esc_html( $tab_meta['label'] ); ?></span><?php else : ?><a
                href="<?php echo esc_url( $tab_url ); ?>"
                class="<?php echo esc_attr( $tab_cls ); ?>"
                role="tab"
                aria-selected="<?php echo $is_current ? 'true' : 'false'; ?>"
            >
                <span class="material-icons-outlined" aria-hidden="true"><?php echo esc_html( $tab_meta['icon'] ); ?></span>
                <span><?php echo esc_html( $tab_meta['label'] ); ?></span>
            </a><?php endif; ?>
        <?php endforeach; ?>
    </div>

    <div class="qrrs-inv-cont">
        <div class="qrrs-inv-stats">
            <div class="qrrs-inv-stat">
                <strong class="qrrs-inv-stat-val"><?php echo esc_html( $stats['items'] ); ?></strong>
                <span class="qrrs-inv-stat-lbl">Total Items</span>
            </div>
            <div class="qrrs-inv-stat">
                <strong class="qrrs-inv-stat-val"><?php echo esc_html( $stats['low'] ); ?></strong>
                <span class="qrrs-inv-stat-lbl">Low Stock</span>
            </div>
            <div class="qrrs-inv-stat">
                <strong class="qrrs-inv-stat-val"><?php echo esc_html( $stats['req'] ); ?></strong>
                <span class="qrrs-inv-stat-lbl">Pending Requisitions</span>
            </div>
            <div class="qrrs-inv-stat">
                <strong class="qrrs-inv-stat-val"><?php echo esc_html( $stats['waste'] ); ?></strong>
                <span class="qrrs-inv-stat-lbl">Pending Wastage</span>
            </div>
        </div>

        <?php qrrs_stock_alert_banner( $restaurant_id, $section ); ?>

        <?php if ( 'overview' === $section ) :
            $pset = qrrs_purchase_get_settings( $restaurant_id );
            if ( $can_purchase ) : ?>
                <div class="qrrs-inv-card">
                    <h3 class="qrrs-inv-section-title">Purchase Settings</h3>
                    <form method="post">
                        <?php wp_nonce_field( 'qrrs_inventory_action', 'qrrs_inventory_nonce' ); ?>
                        <input type="hidden" name="qrrs_inventory_action" value="save_purchase_settings">
                        <div class="qrrs-inv-field">
                            <label class="qrrs-inv-label" for="qrrs_att_threshold">Bill attachment required above (৳)</label>
                            <input id="qrrs_att_threshold" type="number" step="0.01" min="0" name="attachment_threshold" value="<?php echo esc_attr( $pset['attachment_threshold'] ); ?>" class="qrrs-inv-input qrrs-inv-input--narrow">
                            <p class="qrrs-inv-muted">Purchases above this total must have a bill (JPG, PNG or PDF, max 5 MB). Below it, the bill is optional.</p>
                        </div>
                        <div class="qrrs-inv-actions">
                            <button type="submit" class="qrrs-inv-btn">Save Settings</button>
                        </div>
                    </form>
                </div>
            <?php endif; ?>

            <div class="qrrs-inv-card">
                <h3 class="qrrs-inv-section-title">Inventory Overview</h3>
                <p class="qrrs-inv-muted">Start with categories and raw materials, then record stock in/out. Kitchen and waiter staff can submit requisitions from this module.</p>
                <div class="qrrs-inv-actions">
                    <a class="qrrs-inv-btn" href="<?php echo esc_url( add_query_arg( [ 'tab' => 'inventory', 'inv_section' => 'items' ], home_url( '/restaurant-dashboard/' ) ) ); ?>">Manage Items</a>
                    <a class="qrrs-inv-btn qrrs-inv-btn--secondary" href="<?php echo esc_url( add_query_arg( [ 'tab' => 'inventory', 'inv_section' => 'requisitions' ], home_url( '/restaurant-dashboard/' ) ) ); ?>">Requisitions</a>
                </div>
            </div>
        <?php endif; ?>

        <?php if ( 'suppliers' === $section ) { qrrs_supplier_render( $restaurant_id, $can_suppliers ); } ?>

        <?php if ( 'items' === $section ) :
            $modal_open_default = $edit_item ? 'item' : '';
            ?>
            <?php if ( $is_admin ) : ?>
                <div class="qrrs-inv-toolbar">
                    <div class="qrrs-inv-toolbar-actions">
                        <button type="button" class="qrrs-inv-btn" data-qrrs-open-modal="qrrs-modal-item">
                            <span class="material-icons-outlined">add_box</span>
                            <span><?php echo $edit_item ? 'Edit Item' : 'Add Item'; ?></span>
                        </button>
                        <button type="button" class="qrrs-inv-btn qrrs-inv-btn--accent" data-qrrs-open-modal="qrrs-modal-import">
                            <span class="material-icons-outlined">upload_file</span>
                            <span>Bulk Import</span>
                        </button>
                        <button type="button" class="qrrs-inv-btn qrrs-inv-btn--secondary" data-qrrs-open-modal="qrrs-modal-category">
                            <span class="material-icons-outlined">create_new_folder</span>
                            <span>Add Category</span>
                        </button>
                    </div>
                </div>

                <!-- Modal 1: Add / Edit Inventory Item -->
                <div id="qrrs-modal-item" class="qrrs-inv-modal-backdrop <?php echo 'item' === $modal_open_default ? 'is-open' : ''; ?>" role="dialog" aria-modal="true" aria-hidden="<?php echo 'item' === $modal_open_default ? 'false' : 'true'; ?>">
                    <div class="qrrs-inv-modal">
                        <div class="qrrs-inv-modal-head">
                            <h3 class="qrrs-inv-modal-title"><?php echo $edit_item ? 'Edit Inventory Item' : 'Add Inventory Item'; ?></h3>
                            <button type="button" class="qrrs-inv-modal-close" data-qrrs-close-modal aria-label="Close modal">
                                <span class="material-icons-outlined">close</span>
                            </button>
                        </div>
                        <form method="post" id="qrrs-item-form">
                            <?php wp_nonce_field( 'qrrs_inventory_action', 'qrrs_inventory_nonce' ); ?>
                            <input type="hidden" name="qrrs_inventory_action" value="save_item">
                            <input type="hidden" name="edit_id" value="<?php echo esc_attr( $edit_item->id ?? 0 ); ?>">
                            <div class="qrrs-inv-form-grid">
                                <div class="qrrs-inv-field">
                                    <label class="qrrs-inv-label" for="qrrs_item_name">Item Name</label>
                                    <input id="qrrs_item_name" type="text" name="item_name" value="<?php echo esc_attr( $edit_item->item_name ?? '' ); ?>" placeholder="e.g. Basmati Rice, Olive Oil" required class="qrrs-inv-input">
                                </div>
                                <div class="qrrs-inv-field">
                                    <label class="qrrs-inv-label" for="qrrs_category_id">Category</label>
                                    <select id="qrrs_category_id" name="category_id" class="qrrs-inv-select">
                                        <option value="0">Uncategorized</option>
                                        <?php foreach ( $unique_categories as $cat ) : ?>
                                            <option value="<?php echo esc_attr( $cat->id ); ?>" <?php selected( $edit_item->category_id ?? 0, $cat->id ); ?>><?php echo esc_html( $cat->category_name ); ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <div class="qrrs-inv-field">
                                    <label class="qrrs-inv-label" for="qrrs_unit_id">Unit</label>
                                    <select id="qrrs_unit_id" name="unit_id" required class="qrrs-inv-select">
                                        <?php foreach ( $units as $unit ) : ?>
                                            <option value="<?php echo esc_attr( $unit->id ); ?>" <?php selected( $edit_item->unit_id ?? 0, $unit->id ); ?>><?php echo esc_html( $unit->unit_name . ' (' . $unit->unit_code . ')' ); ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <div class="qrrs-inv-field">
                                    <label class="qrrs-inv-label" for="qrrs_item_type">Type</label>
                                    <select id="qrrs_item_type" name="item_type" class="qrrs-inv-select">
                                        <?php foreach ( [ 'raw_material', 'consumable', 'cutlery', 'packaging', 'asset_supply', 'other' ] as $type ) : ?>
                                            <option value="<?php echo esc_attr( $type ); ?>" <?php selected( $edit_item->item_type ?? 'raw_material', $type ); ?>><?php echo esc_html( ucwords( str_replace( '_', ' ', $type ) ) ); ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <div class="qrrs-inv-field">
                                    <div class="qrrs-inv-field-head">
                                        <label class="qrrs-inv-label" for="qrrs_sku">SKU</label>
                                        <button type="button" class="qrrs-inv-mini-btn" id="qrrs-gen-sku-btn" title="Generate SKU from item name">
                                            <span class="material-icons-outlined">auto_fix_high</span>
                                            <span>Auto SKU</span>
                                        </button>
                                    </div>
                                    <input id="qrrs_sku" type="text" name="sku" value="<?php echo esc_attr( $edit_item->sku ?? '' ); ?>" placeholder="e.g. RAW-RICE-01" class="qrrs-inv-input">
                                </div>
                                <div class="qrrs-inv-field">
                                    <label class="qrrs-inv-label" for="qrrs_cost_per_unit">Cost Per Unit</label>
                                    <div class="qrrs-inv-input-wrap">
                                        <span class="qrrs-inv-prefix">৳</span>
                                        <input id="qrrs_cost_per_unit" type="number" step="0.0001" min="0" name="cost_per_unit" value="<?php echo esc_attr( $edit_item->cost_per_unit ?? 0 ); ?>" class="qrrs-inv-input qrrs-inv-input--has-prefix">
                                    </div>
                                </div>
                                <?php if ( ! $edit_item ) : ?>
                                    <div class="qrrs-inv-field">
                                        <label class="qrrs-inv-label" for="qrrs_opening_stock">Opening Stock</label>
                                        <input id="qrrs_opening_stock" type="number" step="0.0001" min="0" name="opening_stock" value="0" class="qrrs-inv-input">
                                    </div>
                                <?php endif; ?>
                                <div class="qrrs-inv-field">
                                    <label class="qrrs-inv-label" for="qrrs_min_stock_level">Low Stock Level</label>
                                    <input id="qrrs_min_stock_level" type="number" step="0.0001" min="0" name="min_stock_level" value="<?php echo esc_attr( $edit_item->min_stock_level ?? 0 ); ?>" class="qrrs-inv-input">
                                </div>
                                <div class="qrrs-inv-field">
                                    <label class="qrrs-inv-label" for="qrrs_storage_location">Storage Location</label>
                                    <input id="qrrs_storage_location" type="text" name="storage_location" value="<?php echo esc_attr( $edit_item->storage_location ?? '' ); ?>" placeholder="e.g. Dry Rack A2, Cold Room" class="qrrs-inv-input">
                                </div>
                                <div class="qrrs-inv-field">
                                    <label class="qrrs-inv-label" for="qrrs_item_status">Status</label>
                                    <select id="qrrs_item_status" name="status" class="qrrs-inv-select">
                                        <option value="active" <?php selected( $edit_item->status ?? 'active', 'active' ); ?>>Active</option>
                                        <option value="inactive" <?php selected( $edit_item->status ?? 'active', 'inactive' ); ?>>Inactive</option>
                                    </select>
                                </div>
                            </div>

                            <div class="qrrs-inv-live-preview" aria-live="polite">
                                <div class="qrrs-inv-preview-box">
                                    <span class="qrrs-inv-preview-lbl"><?php echo $edit_item ? 'Current Stock × Cost' : 'Estimated Opening Value'; ?></span>
                                    <strong class="qrrs-inv-preview-val qrrs-inv-preview-val--accent" id="qrrs-est-value">৳0.00</strong>
                                </div>
                                <div class="qrrs-inv-preview-box">
                                    <span class="qrrs-inv-preview-lbl">Low Stock Alert Trigger</span>
                                    <strong class="qrrs-inv-preview-val" id="qrrs-alert-trigger">At or below 0</strong>
                                </div>
                            </div>

                            <div class="qrrs-inv-actions">
                                <button class="qrrs-inv-btn" type="submit">
                                    <span class="material-icons-outlined">check_circle</span>
                                    <span>Save Item</span>
                                </button>
                                <button type="button" class="qrrs-inv-btn qrrs-inv-btn--secondary" data-qrrs-close-modal>Cancel</button>
                            </div>
                        </form>
                    </div>
                </div>

                <!-- Modal 2: CSV Bulk Import -->
                <div id="qrrs-modal-import" class="qrrs-inv-modal-backdrop" role="dialog" aria-modal="true" aria-hidden="true">
                    <div class="qrrs-inv-modal">
                        <div class="qrrs-inv-modal-head">
                            <h3 class="qrrs-inv-modal-title">Bulk Import Items (CSV)</h3>
                            <button type="button" class="qrrs-inv-modal-close" data-qrrs-close-modal aria-label="Close modal">
                                <span class="material-icons-outlined">close</span>
                            </button>
                        </div>
                        <?php qrrs_csv_render_panel(); ?>
                    </div>
                </div>

                <!-- Modal 3: Add Category -->
                <div id="qrrs-modal-category" class="qrrs-inv-modal-backdrop" role="dialog" aria-modal="true" aria-hidden="true">
                    <div class="qrrs-inv-modal qrrs-inv-modal--sm">
                        <div class="qrrs-inv-modal-head">
                            <h3 class="qrrs-inv-modal-title">Add Category</h3>
                            <button type="button" class="qrrs-inv-modal-close" data-qrrs-close-modal aria-label="Close modal">
                                <span class="material-icons-outlined">close</span>
                            </button>
                        </div>
                        <form method="post" id="qrrs-category-form">
                            <?php wp_nonce_field( 'qrrs_inventory_action', 'qrrs_inventory_nonce' ); ?>
                            <input type="hidden" name="qrrs_inventory_action" value="save_category">
                            <input type="hidden" name="category_type" id="qrrs_category_type_input" value="raw_material">
                            <div class="qrrs-inv-form-grid">
                                <div class="qrrs-inv-field is-full">
                                    <label class="qrrs-inv-label" for="qrrs_category_name">Category Name</label>
                                    <input id="qrrs_category_name" type="text" name="category_name" placeholder="e.g. Spices, Dairy, Takeaway Boxes" required class="qrrs-inv-input">
                                </div>
                                <div class="qrrs-inv-field is-full">
                                    <span class="qrrs-inv-label">Category Type</span>
                                    <div class="qrrs-inv-type-grid" role="group" aria-label="Category Type">
                                        <button type="button" class="qrrs-inv-type-card is-selected" data-cat-type="raw_material">
                                            <span class="material-icons-outlined">kitchen</span>
                                            <span>Raw Material</span>
                                        </button>
                                        <button type="button" class="qrrs-inv-type-card" data-cat-type="consumable">
                                            <span class="material-icons-outlined">cleaning_services</span>
                                            <span>Consumable</span>
                                        </button>
                                        <button type="button" class="qrrs-inv-type-card" data-cat-type="cutlery">
                                            <span class="material-icons-outlined">restaurant</span>
                                            <span>Cutlery</span>
                                        </button>
                                        <button type="button" class="qrrs-inv-type-card" data-cat-type="packaging">
                                            <span class="material-icons-outlined">inventory_2</span>
                                            <span>Packaging</span>
                                        </button>
                                    </div>
                                </div>
                            </div>
                            <div class="qrrs-inv-actions">
                                <button class="qrrs-inv-btn" type="submit">
                                    <span class="material-icons-outlined">folder_open</span>
                                    <span>Add Category</span>
                                </button>
                                <button type="button" class="qrrs-inv-btn qrrs-inv-btn--secondary" data-qrrs-close-modal>Cancel</button>
                            </div>
                        </form>
                    </div>
                </div>
            <?php endif; ?>

            <div class="qrrs-inv-card">
                <h3 class="qrrs-inv-section-title">Inventory Items</h3>
                <?php
                $items = $wpdb->get_results(
                    $wpdb->prepare(
                        "SELECT i.*, c.category_name, u.unit_code
                         FROM $item_table i
                         LEFT JOIN $cat_table c ON i.category_id = c.id
                         LEFT JOIN $unit_table u ON i.unit_id = u.id
                         WHERE i.restaurant_id = %d
                         ORDER BY i.id DESC",
                        $restaurant_id
                    )
                );
                ?>
                <div class="qrrs-inv-table-scroll">
                    <table class="qrrs-inv-table">
                        <thead>
                            <tr>
                                <th>Item Name</th>
                                <th>Category</th>
                                <th>Type</th>
                                <th>SKU</th>
                                <th>Current Stock</th>
                                <th>Cost/Unit</th>
                                <th>Status</th>
                                <?php if ( $is_admin ) : ?><th>Actions</th><?php endif; ?>
                            </tr>
                        </thead>
                        <tbody>
                        <?php foreach ( $items as $item ) :
                            $current_stock = floatval( $item->current_stock );
                            $cost_per_unit = floatval( $item->cost_per_unit );
                            $is_active     = ( 'active' === ( $item->status ?? 'active' ) );
                            ?>
                            <tr>
                                <td><span class="qrrs-inv-item-name"><?php echo esc_html( $item->item_name ); ?></span></td>
                                <td>
                                    <?php if ( ! empty( $item->category_name ) ) : ?>
                                        <?php echo esc_html( $item->category_name ); ?>
                                    <?php else : ?>
                                        <span class="qrrs-inv-muted">Uncategorized</span>
                                    <?php endif; ?>
                                </td>
                                <td><?php echo esc_html( ucwords( str_replace( '_', ' ', $item->item_type ) ) ); ?></td>
                                <td><span class="qrrs-inv-sku"><?php echo esc_html( $item->sku ?: '-' ); ?></span></td>
                                <td><strong><?php echo esc_html( $current_stock . ' ' . ( $item->unit_code ?: '' ) ); ?></strong></td>
                                <td><?php echo esc_html( number_format( $cost_per_unit, 2 ) ); ?></td>
                                <td>
                                    <span class="qrrs-inv-pill <?php echo $is_active ? 'qrrs-inv-pill--ok' : 'qrrs-inv-pill--err'; ?>">
                                        <?php echo $is_active ? 'Active' : 'Inactive'; ?>
                                    </span>
                                </td>
                                <?php if ( $is_admin ) : ?>
                                    <td>
                                        <a href="<?php echo esc_url( add_query_arg( [ 'tab' => 'inventory', 'inv_section' => 'items', 'edit_inventory_item' => $item->id ], home_url( '/restaurant-dashboard/' ) ) ); ?>" class="qrrs-inv-btn qrrs-inv-btn--secondary qrrs-inv-btn--sm">Edit</a>
                                    </td>
                                <?php endif; ?>
                            </tr>
                        <?php endforeach; ?>
                        <?php if ( empty( $items ) ) : ?>
                            <tr><td colspan="<?php echo $is_admin ? 8 : 7; ?>" class="qrrs-inv-empty-cell">No inventory items found.</td></tr>
                        <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        <?php endif; ?>

        <?php if ( 'stock-in' === $section ) { qrrs_purchase_render_form( $restaurant_id, $can_purchase ); } ?>

        <?php if ( 'stock-out' === $section ) : ?>
            <div class="qrrs-inv-card">
                <h3 class="qrrs-inv-section-title">Stock Out / Manual Issue</h3>
                <?php if ( $can_manage ) : ?>
                    <form method="post">
                        <?php wp_nonce_field( 'qrrs_inventory_action', 'qrrs_inventory_nonce' ); ?>
                        <input type="hidden" name="qrrs_inventory_action" value="stock_movement">
                        <input type="hidden" name="movement_type" value="manual_out">
                        <div class="qrrs-inv-form-grid">
                            <div class="qrrs-inv-field">
                                <label class="qrrs-inv-label">Item</label>
                                <select name="inventory_item_id" required class="qrrs-inv-select">
                                    <?php foreach ( $active_items as $item ) : ?>
                                        <option value="<?php echo esc_attr( $item->id ); ?>"><?php echo esc_html( $item->item_name . ' - Stock: ' . $item->current_stock . ' ' . $item->unit_code ); ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="qrrs-inv-field">
                                <label class="qrrs-inv-label">Quantity</label>
                                <input type="number" step="0.0001" name="quantity" required class="qrrs-inv-input">
                            </div>
                            <div class="qrrs-inv-field">
                                <label class="qrrs-inv-label">Unit Cost</label>
                                <input type="number" step="0.0001" name="unit_cost" value="0" class="qrrs-inv-input">
                            </div>
                            <div class="qrrs-inv-field is-full">
                                <label class="qrrs-inv-label">Note</label>
                                <textarea name="note" rows="2" class="qrrs-inv-textarea"></textarea>
                            </div>
                        </div>
                        <div class="qrrs-inv-actions">
                            <button class="qrrs-inv-btn" type="submit">Save Movement</button>
                        </div>
                    </form>
                <?php else : ?>
                    <p class="qrrs-inv-muted">You can submit a requisition instead of direct stock changes.</p>
                <?php endif; ?>
            </div>
        <?php endif; ?>

        <?php if ( 'requisitions' === $section ) : ?>
            <div class="qrrs-inv-card">
                <div class="qrrs-inv-top-bar">
                    <div>
                        <h3 class="qrrs-inv-section-title" style="margin-bottom:2px;">Requisition List</h3>
                        <p class="qrrs-inv-muted" style="margin:0;">Department requisitions, approval status, and stock issue tracking.</p>
                    </div>
                    <?php if ( $can_request ) : ?>
                        <button type="button" class="qrrs-inv-btn" data-qrrs-open-modal="qrrs-modal-requisition">
                            <span class="material-icons-outlined">add_circle</span>
                            <span>Create Requisition</span>
                        </button>
                    <?php endif; ?>
                </div>

                <?php
                $requisitions = $wpdb->get_results(
                    $wpdb->prepare(
                        "SELECT r.*, u.display_name
                         FROM $req_table r
                         LEFT JOIN {$wpdb->users} u ON r.requested_by = u.ID
                         WHERE r.restaurant_id = %d
                         ORDER BY r.id DESC LIMIT 50",
                        $restaurant_id
                    )
                );
                ?>
                <div class="qrrs-inv-table-scroll" style="margin-top:16px;">
                    <table class="qrrs-inv-table">
                        <thead>
                            <tr>
                                <th>ID</th>
                                <th>By</th>
                                <th>Dept</th>
                                <th>Priority</th>
                                <th>Status</th>
                                <th>Items</th>
                                <th>Action</th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php foreach ( $requisitions as $req ) :
                            $req_items = $wpdb->get_results(
                                $wpdb->prepare(
                                    "SELECT ri.*, i.item_name, u.unit_code
                                     FROM $req_item_table ri
                                     LEFT JOIN $item_table i ON ri.inventory_item_id = i.id
                                     LEFT JOIN $unit_table u ON ri.unit_id = u.id
                                     WHERE ri.requisition_id = %d",
                                    $req->id
                                )
                            );
                            ?>
                            <tr>
                                <td>#<?php echo esc_html( $req->id ); ?></td>
                                <td><?php echo esc_html( $req->display_name ?: $req->requested_by ); ?></td>
                                <td><?php echo esc_html( $req->department ); ?></td>
                                <td><?php echo esc_html( $req->priority ); ?></td>
                                <td><strong><?php echo esc_html( $req->status ); ?></strong></td>
                                <td>
                                    <?php foreach ( $req_items as $ri ) : ?>
                                        <div><?php echo esc_html( $ri->item_name . ' - ' . $ri->requested_qty . ' ' . $ri->unit_code ); ?></div>
                                    <?php endforeach; ?>
                                </td>
                                <td>
                                    <?php if ( $can_requisition && in_array( $req->status, [ 'pending', 'approved' ], true ) ) : ?>
                                        <form method="post" class="qrrs-inv-actions qrrs-inv-actions--compact">
                                            <?php wp_nonce_field( 'qrrs_inventory_action', 'qrrs_inventory_nonce' ); ?>
                                            <input type="hidden" name="qrrs_inventory_action" value="requisition_action">
                                            <input type="hidden" name="requisition_id" value="<?php echo esc_attr( $req->id ); ?>">
                                            <?php if ( 'pending' === $req->status ) : ?>
                                                <button class="qrrs-inv-btn qrrs-inv-btn--secondary qrrs-inv-btn--sm" name="req_action" value="approve">Approve</button>
                                                <button class="qrrs-inv-btn qrrs-inv-btn--danger qrrs-inv-btn--sm" name="req_action" value="reject">Reject</button>
                                            <?php endif; ?>
                                            <?php if ( 'approved' === $req->status ) : ?>
                                                <button class="qrrs-inv-btn qrrs-inv-btn--sm" name="req_action" value="issue">Issue</button>
                                            <?php endif; ?>
                                        </form>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        <?php if ( empty( $requisitions ) ) : ?>
                            <tr><td colspan="7" class="qrrs-inv-empty-cell">No requisitions found.</td></tr>
                        <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>

            <?php if ( $can_request ) :
                $req_item_options = '<option value="">Select item</option>';
                foreach ( $active_items as $item ) {
                    $stock_val = floatval( $item->current_stock ?? 0 );
                    $unit_code = (string) ( $item->unit_code ?? '' );
                    $req_item_options .= '<option value="' . esc_attr( $item->id ) . '" data-stock="' . esc_attr( $stock_val ) . '" data-unit="' . esc_attr( $unit_code ) . '">' . esc_html( $item->item_name . ( $unit_code ? ' (' . $unit_code . ')' : '' ) ) . '</option>';
                }
                ?>
                <!-- Modal: Create Requisition -->
                <div id="qrrs-modal-requisition" class="qrrs-inv-modal-backdrop" role="dialog" aria-modal="true" aria-hidden="true">
                    <div class="qrrs-inv-modal">
                        <div class="qrrs-inv-modal-head">
                            <div>
                                <h3 class="qrrs-inv-modal-title">Create Requisition</h3>
                                <p class="qrrs-inv-muted" style="margin:2px 0 0; font-size:12px;">Select items, check live stock availability, and submit your request.</p>
                            </div>
                            <button type="button" class="qrrs-inv-modal-close" data-qrrs-close-modal aria-label="Close modal">
                                <span class="material-icons-outlined">close</span>
                            </button>
                        </div>

                        <form method="post" id="qrrs-requisition-form">
                            <?php wp_nonce_field( 'qrrs_inventory_action', 'qrrs_inventory_nonce' ); ?>
                            <input type="hidden" name="qrrs_inventory_action" value="create_requisition">

                            <div class="qrrs-inv-live-preview" style="margin-bottom:14px;">
                                <div class="qrrs-inv-preview-box">
                                    <span class="qrrs-inv-preview-lbl">Selected Items</span>
                                    <strong class="qrrs-inv-preview-val qrrs-inv-preview-val--accent" id="qrrs-req-item-count">0</strong>
                                </div>
                                <div class="qrrs-inv-preview-box">
                                    <span class="qrrs-inv-preview-lbl">Total Requested Qty</span>
                                    <strong class="qrrs-inv-preview-val" id="qrrs-req-total-qty">0</strong>
                                </div>
                                <div class="qrrs-inv-preview-box">
                                    <span class="qrrs-inv-preview-lbl">Urgency</span>
                                    <strong class="qrrs-inv-preview-val" id="qrrs-req-priority-badge">Normal</strong>
                                </div>
                            </div>

                            <div class="qrrs-inv-form-grid">
                                <div class="qrrs-inv-field">
                                    <label class="qrrs-inv-label" for="qrrs_req_dept">Department</label>
                                    <select id="qrrs_req_dept" name="department" class="qrrs-inv-select">
                                        <?php foreach ( [ 'kitchen', 'waiter', 'manager', 'admin' ] as $dept ) : ?>
                                            <option value="<?php echo esc_attr( $dept ); ?>" <?php selected( qrrs_inventory_user_department(), $dept ); ?>><?php echo esc_html( ucfirst( $dept ) ); ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <div class="qrrs-inv-field">
                                    <label class="qrrs-inv-label" for="qrrs_req_type">Request Type</label>
                                    <select id="qrrs_req_type" name="request_type" class="qrrs-inv-select">
                                        <option value="raw_material">Raw Material</option>
                                        <option value="cutlery">Cutlery</option>
                                        <option value="consumable">Consumable</option>
                                        <option value="asset_supply">Asset Supply</option>
                                        <option value="other">Other</option>
                                    </select>
                                </div>
                                <div class="qrrs-inv-field">
                                    <label class="qrrs-inv-label" for="qrrs_req_priority">Priority</label>
                                    <select id="qrrs_req_priority" name="priority" class="qrrs-inv-select">
                                        <option value="normal">Normal</option>
                                        <option value="urgent">Urgent</option>
                                        <option value="low">Low</option>
                                    </select>
                                </div>
                            </div>

                            <div style="margin-top:16px;">
                                <div class="qrrs-inv-top-bar" style="margin-bottom:8px;">
                                    <label class="qrrs-inv-label" style="margin:0;">Requested Items</label>
                                    <span class="qrrs-inv-muted" id="qrrs-req-stock-warning" style="font-size:12px;"></span>
                                </div>
                                <div class="qrrs-inv-table-scroll">
                                    <table class="qrrs-inv-table" id="qrrs-req-lines">
                                        <thead>
                                            <tr>
                                                <th>Item &amp; Available Stock</th>
                                                <th style="width:140px;">Quantity</th>
                                                <th>Item Note</th>
                                                <th style="width:60px;"></th>
                                            </tr>
                                        </thead>
                                        <tbody></tbody>
                                    </table>
                                </div>
                                <div class="qrrs-inv-actions" style="margin-top:10px;">
                                    <button type="button" class="qrrs-inv-btn qrrs-inv-btn--secondary qrrs-inv-btn--sm" id="qrrs-req-add-line">
                                        <span class="material-icons-outlined">add</span>
                                        <span>Add Item</span>
                                    </button>
                                </div>
                            </div>

                            <div class="qrrs-inv-field is-full" style="margin-top:16px;">
                                <label class="qrrs-inv-label" for="qrrs_req_note">Request Note</label>
                                <textarea id="qrrs_req_note" name="note" rows="2" placeholder="Add context or delivery instructions..." class="qrrs-inv-textarea"></textarea>
                            </div>

                            <div class="qrrs-inv-actions">
                                <button class="qrrs-inv-btn" type="submit" id="qrrs-req-submit-btn">
                                    <span class="material-icons-outlined">check_circle</span>
                                    <span>Submit Requisition</span>
                                </button>
                                <button type="button" class="qrrs-inv-btn qrrs-inv-btn--secondary" data-qrrs-close-modal>Cancel</button>
                            </div>
                        </form>
                    </div>
                </div>

                <template id="qrrs-req-line-template">
                    <tr>
                        <td>
                            <select name="req_item_id[]" required class="qrrs-inv-select qrrs-req-item-select"><?php echo $req_item_options; ?></select>
                            <div class="qrrs-inv-muted qrrs-req-stock-info" style="font-size:11px; margin-top:4px;">Select an item to view stock</div>
                        </td>
                        <td>
                            <input type="number" step="0.0001" min="0.0001" name="req_qty[]" placeholder="0.00" required class="qrrs-inv-input qrrs-req-qty-input">
                        </td>
                        <td>
                            <input type="text" name="req_note[]" placeholder="Optional" class="qrrs-inv-input">
                        </td>
                        <td>
                            <button type="button" class="qrrs-inv-btn qrrs-inv-btn--danger qrrs-inv-btn--sm qrrs-req-remove" title="Remove row">&times;</button>
                        </td>
                    </tr>
                </template>
            <?php endif; ?>
        <?php endif; ?>

        <?php if ( 'wastage' === $section ) { qrrs_wastage_render( $restaurant_id, $can_wastage, $can_wastage ); } ?>

        <?php if ( 'reports' === $section ) { qrrs_reports_render( $restaurant_id, true ); } ?>

        <?php if ( 'stocktake' === $section ) { qrrs_stocktake_render( $restaurant_id, $can_stocktake ); } ?>

        <?php if ( 'variant-recipes' === $section ) { qrrs_variant_render( $restaurant_id, $can_manage ); } ?>

        <?php if ( 'menu-options' === $section ) {
    if ( $can_menu_options ) {
        qrrs_option_render( $restaurant_id, true );
    } else {
        // Visible but read-only without the Menu Options tick.
        ob_start();
        qrrs_option_render( $restaurant_id, true );
        $__mo_html = ob_get_clean();
        $__mo_html = preg_replace( '/<(button|input|select|textarea)\b(?![^>]*\bdisabled\b)/i', '<$1 disabled', $__mo_html );
        echo '<div class="qrrs-ro-area" aria-disabled="true">' . $__mo_html . '</div>';
    }
} ?>

        <?php if ( 'low-stock' === $section ) { qrrs_low_stock_render( $restaurant_id ); } ?>

        <?php if ( 'ledger' === $section ) : ?>
            <div class="qrrs-inv-card">
                <h3 class="qrrs-inv-section-title">Stock Ledger</h3>
                <?php
                $ledger_rows = $wpdb->get_results(
                    $wpdb->prepare(
                        "SELECT m.*, i.item_name, u.unit_code, usr.display_name
                         FROM $movement_table m
                         LEFT JOIN $item_table i ON m.inventory_item_id = i.id
                         LEFT JOIN $unit_table u ON i.unit_id = u.id
                         LEFT JOIN {$wpdb->users} usr ON m.created_by = usr.ID
                         WHERE m.restaurant_id = %d
                         ORDER BY m.id DESC LIMIT 100",
                        $restaurant_id
                    )
                );
                ?>
                <div class="qrrs-inv-table-scroll">
                    <table class="qrrs-inv-table">
                        <thead>
                            <tr>
                                <th>Date</th>
                                <th>Item</th>
                                <th>Type</th>
                                <th>In</th>
                                <th>Out</th>
                                <th>Cost</th>
                                <th>Reference</th>
                                <th>By</th>
                                <th>Note</th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php foreach ( $ledger_rows as $row ) : ?>
                            <tr>
                                <td><?php echo esc_html( $row->created_at ); ?></td>
                                <td><span class="qrrs-inv-item-name"><?php echo esc_html( $row->item_name ); ?></span></td>
                                <td><?php echo esc_html( $row->movement_type ); ?></td>
                                <td><span class="<?php echo $row->quantity_in > 0 ? 'qrrs-inv-qty-in' : ''; ?>"><?php echo esc_html( $row->quantity_in > 0 ? $row->quantity_in . ' ' . $row->unit_code : '-' ); ?></span></td>
                                <td><span class="<?php echo $row->quantity_out > 0 ? 'qrrs-inv-qty-out' : ''; ?>"><?php echo esc_html( $row->quantity_out > 0 ? $row->quantity_out . ' ' . $row->unit_code : '-' ); ?></span></td>
                                <td><?php echo esc_html( number_format( (float) $row->total_cost, 4 ) ); ?></td>
                                <td><?php echo esc_html( trim( $row->reference_type . ' #' . $row->reference_id ) ); ?></td>
                                <td><?php echo esc_html( $row->display_name ?: $row->created_by ); ?></td>
                                <td><?php echo esc_html( $row->note ); ?></td>
                            </tr>
                        <?php endforeach; ?>
                        <?php if ( empty( $ledger_rows ) ) : ?>
                            <tr><td colspan="9" class="qrrs-inv-empty-cell">No stock movements yet.</td></tr>
                        <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        <?php endif; ?>
    </div>
</div>

<script>
(function () {
    if (!window.__qrrsModalBound) {
        window.__qrrsModalBound = true;

        document.addEventListener('click', function (e) {
            var openBtn = e.target.closest('[data-qrrs-open-modal]');
            if (openBtn) {
                var targetId = openBtn.getAttribute('data-qrrs-open-modal');
                var modal = document.getElementById(targetId);
                if (modal) {
                    modal.classList.add('is-open');
                    modal.setAttribute('aria-hidden', 'false');
                    var firstInput = modal.querySelector('input:not([type="hidden"]), select, textarea');
                    if (firstInput) {
                        setTimeout(function () { firstInput.focus(); }, 60);
                    }
                }
                return;
            }

            if (e.target.closest('[data-qrrs-close-modal]') || (e.target.classList && e.target.classList.contains('qrrs-inv-modal-backdrop'))) {
                var backdrop = e.target.closest('.qrrs-inv-modal-backdrop') || e.target;
                if (backdrop && backdrop.classList) {
                    backdrop.classList.remove('is-open');
                    backdrop.setAttribute('aria-hidden', 'true');
                }
            }
        });

        document.addEventListener('keydown', function (e) {
            if (e.key === 'Escape') {
                document.querySelectorAll('.qrrs-inv-modal-backdrop.is-open').forEach(function (modal) {
                    modal.classList.remove('is-open');
                    modal.setAttribute('aria-hidden', 'true');
                });
            }
        });
    }

    var costInput     = document.getElementById('qrrs_cost_per_unit');
    var stockInput    = document.getElementById('qrrs_opening_stock');
    var minStockInput = document.getElementById('qrrs_min_stock_level');
    var unitSelect    = document.getElementById('qrrs_unit_id');
    var valPreview    = document.getElementById('qrrs-est-value');
    var alertPreview  = document.getElementById('qrrs-alert-trigger');
    var fallbackStock = <?php echo wp_json_encode( $edit_item ? floatval( $edit_item->current_stock ) : 0 ); ?>;

    function updateItemPreview() {
        var cost    = parseFloat(costInput ? costInput.value : 0) || 0;
        var qty     = stockInput ? (parseFloat(stockInput.value) || 0) : (parseFloat(fallbackStock) || 0);
        var minQty  = parseFloat(minStockInput ? minStockInput.value : 0) || 0;
        var unitCode = '';

        if (unitSelect && unitSelect.selectedOptions.length) {
            var match = unitSelect.selectedOptions[0].textContent.match(/\(([^)]+)\)$/);
            unitCode = match ? ' ' + match[1] : '';
        }

        if (valPreview) {
            valPreview.textContent = '৳' + (cost * qty).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 });
        }
        if (alertPreview) {
            alertPreview.textContent = 'At or below ' + minQty + unitCode;
        }
    }

    [costInput, stockInput, minStockInput, unitSelect].forEach(function (el) {
        if (el) {
            el.addEventListener('input', updateItemPreview);
            el.addEventListener('change', updateItemPreview);
        }
    });
    updateItemPreview();

    var genSkuBtn  = document.getElementById('qrrs-gen-sku-btn');
    var nameInput  = document.getElementById('qrrs_item_name');
    var typeSelect = document.getElementById('qrrs_item_type');
    var skuInput   = document.getElementById('qrrs_sku');

    if (genSkuBtn && skuInput) {
        genSkuBtn.addEventListener('click', function () {
            var rawName = (nameInput ? nameInput.value : '').replace(/[^a-zA-Z0-9]+/g, '-').replace(/^-|-$/g, '').toUpperCase();
            var prefix  = (typeSelect ? typeSelect.value : 'ITEM').slice(0, 3).toUpperCase();
            var part    = rawName ? rawName.slice(0, 8) : 'GEN';
            var rand    = Math.floor(100 + Math.random() * 900);
            skuInput.value = prefix + '-' + part + '-' + rand;
            skuInput.focus();
        });
    }

    var typeHidden = document.getElementById('qrrs_category_type_input');
    document.querySelectorAll('.qrrs-inv-type-card[data-cat-type]').forEach(function (card) {
        card.addEventListener('click', function () {
            var chosen = card.getAttribute('data-cat-type');
            if (typeHidden) {
                typeHidden.value = chosen;
            }
            document.querySelectorAll('.qrrs-inv-type-card[data-cat-type]').forEach(function (c) {
                c.classList.toggle('is-selected', c === card);
            });
        });
    });

    // ---------- Floating Flash Toast ----------
    if (!window.__qrrsToastBound) {
        window.__qrrsToastBound = true;

        function getToastWrap() {
            var wrap = document.querySelector('.qrrs-inv-toast-wrap');
            if (!wrap) {
                wrap = document.createElement('div');
                wrap.className = 'qrrs-inv-toast-wrap';
                wrap.setAttribute('aria-live', 'polite');
                document.body.appendChild(wrap);
            }
            return wrap;
        }

        function dismissToast(el) {
            if (!el || el.dataset.dismissed === '1') return;
            el.dataset.dismissed = '1';
            el.classList.add('is-hiding');
            setTimeout(function () {
                if (el && el.parentNode) el.parentNode.removeChild(el);
            }, 300);
        }

        function initToasts() {
            var wrap = getToastWrap();
            var seenTexts = {};

            document.querySelectorAll('.qrrs-inv-notice, .qrrs-sup-alert').forEach(function (el) {
                if (el.dataset.toastReady === '1') return;

                var cleanText = (el.textContent || '').replace(/\s+/g, ' ').trim();
                if (!cleanText || seenTexts[cleanText]) {
                    if (el.parentNode) el.parentNode.removeChild(el);
                    return;
                }
                seenTexts[cleanText] = true;

                el.dataset.toastReady = '1';
                el.classList.add('qrrs-inv-toast');

                var btn = document.createElement('button');
                btn.type = 'button';
                btn.className = 'qrrs-inv-toast-close';
                btn.setAttribute('aria-label', 'Dismiss');
                btn.innerHTML = '&times;';
                btn.addEventListener('click', function () { dismissToast(el); });
                el.appendChild(btn);

                wrap.appendChild(el);

                var timer = setTimeout(function () { dismissToast(el); }, 3500);
                el.addEventListener('mouseenter', function () { clearTimeout(timer); });
                el.addEventListener('mouseleave', function () {
                    if (el.dataset.dismissed !== '1') {
                        timer = setTimeout(function () { dismissToast(el); }, 1800);
                    }
                });
            });
        }

        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', initToasts);
        } else {
            initToasts();
        }
    }

    var reqForm         = document.getElementById('qrrs-requisition-form');
    var reqTbody        = document.querySelector('#qrrs-req-lines tbody');
    var reqTpl          = document.getElementById('qrrs-req-line-template');
    var reqAddBtn       = document.getElementById('qrrs-req-add-line');
    var reqCountEl      = document.getElementById('qrrs-req-item-count');
    var reqTotalQtyEl   = document.getElementById('qrrs-req-total-qty');
    var reqPrioritySel  = document.getElementById('qrrs_req_priority');
    var reqPriorityEl   = document.getElementById('qrrs-req-priority-badge');
    var reqWarnEl       = document.getElementById('qrrs-req-stock-warning');

    function updateRequisitionSummary() {
        if (!reqTbody) return;

        var selectedCount = 0;
        var totalQty      = 0;
        var seenItems     = {};
        var warnings      = [];

        reqTbody.querySelectorAll('tr').forEach(function (tr) {
            var sel        = tr.querySelector('.qrrs-req-item-select');
            var qtyInput   = tr.querySelector('.qrrs-req-qty-input');
            var infoEl     = tr.querySelector('.qrrs-req-stock-info');
            var itemId     = sel ? sel.value : '';
            var qty        = qtyInput ? (parseFloat(qtyInput.value) || 0) : 0;
            var opt        = sel && sel.selectedIndex >= 0 ? sel.options[sel.selectedIndex] : null;
            var availStock = opt ? (parseFloat(opt.getAttribute('data-stock')) || 0) : 0;
            var unitCode   = opt ? (opt.getAttribute('data-unit') || '') : '';

            if (itemId) {
                selectedCount++;
                if (infoEl) {
                    infoEl.textContent = 'Available stock: ' + availStock + (unitCode ? ' ' + unitCode : '');
                    infoEl.style.color = (qty > availStock) ? '#dc2626' : '';
                }

                if (seenItems[itemId]) {
                    warnings.push('Duplicate item "' + (opt ? opt.textContent.trim() : itemId) + '" in list.');
                }
                seenItems[itemId] = true;

                if (qty > availStock) {
                    warnings.push('Requested qty (' + qty + ') exceeds available stock (' + availStock + ') for ' + (opt ? opt.textContent.trim() : 'item') + '.');
                }
            } else if (infoEl) {
                infoEl.textContent = 'Select an item to view stock';
                infoEl.style.color = '';
            }

            if (qty > 0) {
                totalQty += qty;
            }
        });

        if (reqCountEl) {
            reqCountEl.textContent = String(selectedCount);
        }
        if (reqTotalQtyEl) {
            reqTotalQtyEl.textContent = String(Math.round(totalQty * 10000) / 10000);
        }
        if (reqPrioritySel && reqPriorityEl) {
            var pVal = reqPrioritySel.value || 'normal';
            reqPriorityEl.textContent = pVal.charAt(0).toUpperCase() + pVal.slice(1);
            reqPriorityEl.style.color = ('urgent' === pVal) ? '#dc2626' : '';
        }
        if (reqWarnEl) {
            if (warnings.length) {
                reqWarnEl.textContent = warnings[0];
                reqWarnEl.style.color = '#dc2626';
            } else {
                reqWarnEl.textContent = '';
                reqWarnEl.style.color = '';
            }
        }
    }

    function bindReqRow(tr) {
        var sel      = tr.querySelector('.qrrs-req-item-select');
        var qtyInput = tr.querySelector('.qrrs-req-qty-input');
        var rmBtn    = tr.querySelector('.qrrs-req-remove');

        if (sel) {
            sel.addEventListener('change', updateRequisitionSummary);
        }
        if (qtyInput) {
            qtyInput.addEventListener('input', updateRequisitionSummary);
        }
        if (rmBtn) {
            rmBtn.addEventListener('click', function () {
                if (reqTbody.rows.length > 1) {
                    tr.remove();
                } else {
                    tr.querySelectorAll('input, select').forEach(function (inp) { inp.value = ''; });
                }
                updateRequisitionSummary();
            });
        }
    }

    function addReqLine() {
        if (!reqTbody || !reqTpl) return;
        reqTbody.appendChild(reqTpl.content.cloneNode(true));
        var tr = reqTbody.lastElementChild;
        bindReqRow(tr);
        updateRequisitionSummary();
    }

    if (reqPrioritySel) {
        reqPrioritySel.addEventListener('change', updateRequisitionSummary);
    }

    if (reqAddBtn && reqTbody && reqTpl) {
        reqAddBtn.addEventListener('click', addReqLine);
        if (!reqTbody.rows.length) {
            addReqLine();
        }
    }

    if (reqForm) {
        reqForm.addEventListener('reset', function () {
            setTimeout(updateRequisitionSummary, 20);
        });
    }
})();
</script>