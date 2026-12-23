<?php
/** Adds the minimum-order columns to the menu items table the first time they are needed. */
if ( ! function_exists( 'qrrs_items_ensure_min_columns' ) ) {
    function qrrs_items_ensure_min_columns() {
        static $done = false;
        if ( $done ) return;
        $done = true;
        global $wpdb;
        $t    = $wpdb->prefix . 'qrrs_items';
        $cols = (array) $wpdb->get_col( "SHOW COLUMNS FROM {$t}", 0 );
        if ( ! in_array( 'min_order_qty', $cols, true ) ) {
            $wpdb->query( "ALTER TABLE {$t} ADD COLUMN min_order_qty int NOT NULL DEFAULT 1" );
        }
        if ( ! in_array( 'min_order_note', $cols, true ) ) {
            $wpdb->query( "ALTER TABLE {$t} ADD COLUMN min_order_note varchar(190) NOT NULL DEFAULT ''" );
        }
    }
}
qrrs_items_ensure_min_columns();

if ( ! defined( 'ABSPATH' ) ) exit;

global $wpdb;
$items_table = $wpdb->prefix . 'qrrs_items';
$cat_table   = $wpdb->prefix . 'qrrs_categories';
$res_table   = $wpdb->prefix . 'qrrs_restaurants';

// Items can be changed with the Menu edit action, or by anyone who has the Items tab (same rule as Menu Options).
$can_menu = ! function_exists( 'qrrs_can' )
    || qrrs_can( 'menu.edit' )
    || ( function_exists( 'qrrs_menu_allowed' ) && qrrs_menu_allowed( 'items' ) );

/** Resolve the selected outlet for admins and the fixed assignment for staff. */
$current_res_id = function_exists( 'qrrs_inventory_get_active_restaurant_id' )
    ? intval( qrrs_inventory_get_active_restaurant_id() )
    : intval( get_user_meta( get_current_user_id(), 'assigned_restaurant', true ) );

$edit_id   = isset( $_GET['edit_id'] ) ? intval( $_GET['edit_id'] ) : 0;
$edit_item = ( $edit_id && $current_res_id ) ? $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$items_table} WHERE id = %d AND restaurant_id = %d", $edit_id, $current_res_id ) ) : null;
if ( $edit_id && ! $edit_item && $current_res_id ) { qrrs_page_notice( 'You cannot edit an item from another restaurant.' ); return; }

if ( ! $current_res_id ) {
    echo '<div class="qrrs-itm-empty-state"><h3>Please select a restaurant from the dashboard first.</h3></div>';
    return;
}

$base_url        = add_query_arg( [ 'tab' => 'items' ], home_url( '/restaurant-dashboard/' ) );
$active_res_name = (string) $wpdb->get_var( $wpdb->prepare( "SELECT restaurant_name FROM {$res_table} WHERE id = %d", $current_res_id ) );
if ( $active_res_name === '' ) {
    $active_res_name = 'Restaurant #' . $current_res_id;
}

$inventory_items = function_exists( 'qrrs_inventory_get_items' ) ? qrrs_inventory_get_items( $current_res_id, true ) : [];
$inventory_units = function_exists( 'qrrs_inventory_get_units' ) ? qrrs_inventory_get_units() : [];
$recipe_items    = ( $edit_id && function_exists( 'qrrs_inventory_get_recipe_items' ) ) ? qrrs_inventory_get_recipe_items( $current_res_id, $edit_id ) : [];

$recipe_map = [];
if ( $edit_id > 0 && function_exists( 'qrrs_inventory_get_recipe_items' ) ) {
    $all_res_items = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$items_table} WHERE restaurant_id = %d", $current_res_id ) );
    foreach ( (array) $all_res_items as $itm_id ) {
        $r_rows = qrrs_inventory_get_recipe_items( $current_res_id, intval( $itm_id ) );
        if ( ! empty( $r_rows ) ) {
            $recipe_map[ intval( $itm_id ) ] = $r_rows;
        }
    }
}

// --- 2. HANDLE SAVE / UPDATE LOGIC ---
if ( isset( $_POST['save_item_action'] ) ) {
    if ( ! $can_menu ) {
        { qrrs_page_notice( 'Your role cannot change menu items.' ); return; }
    }
    if ( ! isset( $_POST['save_item_nonce_field'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['save_item_nonce_field'] ) ), 'save_item_nonce' ) ) {
        { qrrs_page_notice( 'Security check failed' ); return; }
    }

    $post_edit_id = isset( $_POST['edit_id'] ) ? intval( $_POST['edit_id'] ) : 0;
    $post_res_id  = $current_res_id;
    if ( ! $post_res_id || ( function_exists( 'qrrs_user_can_use_restaurant' ) && ! qrrs_user_can_use_restaurant( $post_res_id ) ) ) {
        { qrrs_page_notice( 'You cannot manage items for this restaurant.' ); return; }
    }
    if ( $post_edit_id > 0 && ! $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$items_table} WHERE id = %d AND restaurant_id = %d", $post_edit_id, $post_res_id ) ) ) {
        { qrrs_page_notice( 'You cannot edit an item from another restaurant.' ); return; }
    }
    $posted_category_id = absint( $_POST['category_id'] ?? 0 );
    if ( $posted_category_id && ! $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$cat_table} WHERE id = %d AND restaurant_id = %d", $posted_category_id, $post_res_id ) ) ) {
        { qrrs_page_notice( 'The selected category does not belong to this restaurant.' ); return; }
    }
    $posted_stock_item_id = ! empty( $_POST['track_stock'] ) ? absint( $_POST['stock_item_id'] ?? 0 ) : 0;
    if ( $posted_stock_item_id && ! $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}qrrs_inventory_items WHERE id = %d AND restaurant_id = %d", $posted_stock_item_id, $post_res_id ) ) ) {
        { qrrs_page_notice( 'The selected stock item does not belong to this restaurant.' ); return; }
    }
    $data         = [
        'restaurant_id' => $post_res_id,
        'category_id'   => $posted_category_id,
        'item_name'     => isset( $_POST['item_name'] ) ? sanitize_text_field( wp_unslash( $_POST['item_name'] ) ) : '',
        'price'         => isset( $_POST['price'] ) ? floatval( $_POST['price'] ) : 0,
        'item_image'    => isset( $_POST['image'] ) ? esc_url_raw( wp_unslash( $_POST['image'] ) ) : '',
        'description'   => isset( $_POST['description'] ) ? sanitize_textarea_field( wp_unslash( $_POST['description'] ) ) : '',
        'portion_size'  => isset( $_POST['portion_size'] ) ? sanitize_text_field( wp_unslash( $_POST['portion_size'] ) ) : '',
        'prep_time'     => isset( $_POST['prep_time'] ) ? sanitize_text_field( wp_unslash( $_POST['prep_time'] ) ) : '',
        'min_order_qty'  => max( 1, intval( $_POST['min_order_qty'] ?? 1 ) ),
        'min_order_note' => sanitize_text_field( wp_unslash( $_POST['min_order_note'] ?? '' ) ),
        'is_available'  => isset( $_POST['is_available'] ) ? 1 : 0,
        'is_tax_free'   => isset( $_POST['is_tax_free'] ) ? 1 : 0,
        'stock_item_id' => $posted_stock_item_id,
        'stock_qty'     => isset( $_POST['track_stock'] ) ? floatval( $_POST['stock_qty'] ?? 0 ) : 0,
    ];

    $saved_item_id = 0;

    if ( $post_edit_id > 0 ) {
        $old_item = $wpdb->get_row( $wpdb->prepare( "SELECT price, restaurant_id FROM {$items_table} WHERE id = %d AND restaurant_id = %d", $post_edit_id, $post_res_id ) );
        $result   = $wpdb->update( $items_table, $data, [ 'id' => $post_edit_id, 'restaurant_id' => $post_res_id ] );
        if ( false !== $result && $old_item && (float) $old_item->price !== (float) $data['price'] && function_exists( 'qrrs_audit' ) ) {
            qrrs_audit( 'item_price_changed', 'menu_item', $post_edit_id, [ 'from' => (float) $old_item->price, 'to' => (float) $data['price'] ], (int) $old_item->restaurant_id );
        }
        $status        = ( $result !== false ) ? 'updated' : 'error';
        $saved_item_id = $post_edit_id;
    } else {
        $result        = $wpdb->insert( $items_table, $data );
        $status        = ( $result !== false ) ? 'inserted' : 'error';
        $saved_item_id = ( $result !== false ) ? $wpdb->insert_id : 0;
    }

    if (
        $saved_item_id
        && function_exists( 'qrrs_inventory_save_menu_item_recipe' )
        && function_exists( 'qrrs_can_use_feature' )
        && qrrs_can_use_feature( 'recipe' )
        && isset( $_POST['recipe_inventory_item_id'] )
        && 'fixed' !== (string) $wpdb->get_var( $wpdb->prepare( "SELECT costing_mode FROM {$wpdb->prefix}qrrs_restaurants WHERE id = %d", intval( $post_res_id ) ) ) // fixed-rate outlets keep no recipes
    ) {
        qrrs_inventory_save_menu_item_recipe(
            $post_res_id,
            $saved_item_id,
            (array) $_POST['recipe_inventory_item_id'],
            isset( $_POST['recipe_quantity'] ) ? (array) $_POST['recipe_quantity'] : [],
            isset( $_POST['recipe_unit_id'] ) ? (array) $_POST['recipe_unit_id'] : [],
            isset( $_POST['recipe_wastage_percent'] ) ? (array) $_POST['recipe_wastage_percent'] : []
        );
    }

    wp_safe_redirect( add_query_arg( 'status', $status, $base_url ) );
    exit;
}

// --- Status Toast Display ---
if ( isset( $_GET['status'] ) ) {
    if ( $_GET['status'] === 'error' ) {
        echo '<div class="qrrs-toast error">Error: Could not save item.</div>';
    } else {
        $msg = ( $_GET['status'] === 'updated' ) ? 'Item updated!' : ( ( $_GET['status'] === 'inserted' ) ? 'New item added!' : 'Status updated!' );
        echo '<div class="qrrs-toast success">' . esc_html( $msg ) . '</div>';
    }
}

$placeholder_img = 'data:image/svg+xml;utf8,' . rawurlencode(
    '<svg xmlns="http://www.w3.org/2000/svg" width="80" height="80" viewBox="0 0 80 80"><rect width="80" height="80" rx="10" fill="#f97316" fill-opacity="0.14"/><text x="50%" y="52%" dominant-baseline="middle" text-anchor="middle" fill="#ea580c" font-family="Arial,sans-serif" font-size="11" font-weight="700">IMG</text></svg>'
);

$cats = $wpdb->get_results(
    $wpdb->prepare( "SELECT id, category_name FROM {$cat_table} WHERE restaurant_id = %d ORDER BY category_name ASC", $current_res_id )
);

$stock_res_id = ! empty( $edit_item->restaurant_id ) ? intval( $edit_item->restaurant_id ) : intval(
    function_exists( 'qrrs_inventory_get_active_restaurant_id' ) ? qrrs_inventory_get_active_restaurant_id() : $current_res_id
);
if ( ! $stock_res_id ) {
    $stock_res_id = $current_res_id;
}
$stock_rows = $wpdb->get_results(
    $wpdb->prepare( "SELECT id, item_name, status FROM {$wpdb->prefix}qrrs_inventory_items WHERE restaurant_id = %d AND status <> 'deleted' ORDER BY item_name", $stock_res_id )
);

$is_editing      = ( $edit_id > 0 && $edit_item );
$modal_open_init = ( $can_menu && $is_editing ) ? 'is-open' : '';
$modal_title_txt = $is_editing ? 'Edit Menu Item' : 'Add New Menu Item';
$modal_sub_txt   = $is_editing ? 'Update item details & recipe for ' . $active_res_name : 'Create a new menu item for ' . $active_res_name;
$submit_btn_txt  = $is_editing ? 'Update Item' : 'Save Item';

$form_edit_id      = $is_editing ? intval( $edit_item->id ) : 0;
$form_cat_id       = $is_editing ? intval( $edit_item->category_id ) : 0;
$form_item_name    = $is_editing ? (string) $edit_item->item_name : '';
$form_price        = $is_editing ? (string) $edit_item->price : '';
$form_portion      = $is_editing ? (string) $edit_item->portion_size : '';
$form_prep_time    = $is_editing ? (string) $edit_item->prep_time : '';
    $form_min_qty    = $is_editing ? max( 1, intval( $edit_item->min_order_qty ?? 1 ) ) : 1;
    $form_min_note   = $is_editing ? (string) ( $edit_item->min_order_note ?? '' ) : '';
$form_image        = ( $is_editing && ! empty( $edit_item->item_image ) ) ? (string) $edit_item->item_image : '';
$preview_img       = $form_image !== '' ? $form_image : $placeholder_img;
$form_description  = $is_editing ? (string) $edit_item->description : '';
$form_tax_free     = ( $is_editing && ! empty( $edit_item->is_tax_free ) ) ? 'checked' : '';
$form_is_available = ( ! $is_editing || ! isset( $edit_item->is_available ) || intval( $edit_item->is_available ) === 1 ) ? 'checked' : '';
$form_stock_item   = $is_editing ? intval( $edit_item->stock_item_id ?? 0 ) : 0;
$form_stock_qty    = $is_editing ? (string) ( $edit_item->stock_qty ?? 0 ) : '0';
$form_track_stock  = ( $form_stock_item > 0 ) ? 'checked' : '';

$can_recipe      = ! function_exists( 'qrrs_can_use_feature' ) || qrrs_can_use_feature( 'recipe' );

// Fixed-rate outlets do not use recipes: the recipe section is hidden for them.
$__fixed_costing = false;
if ( $current_res_id ) {
    $__cm = (string) $wpdb->get_var( $wpdb->prepare( "SELECT costing_mode FROM {$res_table} WHERE id = %d", $current_res_id ) );
    $__fixed_costing = ( 'fixed' === $__cm );
}
$initial_recipes = ! empty( $recipe_items ) ? $recipe_items : [ null ];

$per_page     = 10;
$current_page = isset( $_GET['paged'] ) ? max( 1, intval( $_GET['paged'] ) ) : 1;
$offset       = ( $current_page - 1 ) * $per_page;
$total_items  = intval( $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$items_table} WHERE restaurant_id = %d", $current_res_id ) ) );

$items = $wpdb->get_results(
    $wpdb->prepare(
        "SELECT i.*, c.category_name AS cat_name
         FROM {$items_table} i
         LEFT JOIN {$cat_table} c ON i.category_id = c.id
         WHERE i.restaurant_id = %d
         ORDER BY i.id DESC LIMIT %d, %d",
        $current_res_id,
        $offset,
        $per_page
    )
);
?>

<div class="qrrs-itm-page">
    <div class="qrrs-itm-card">
        <div class="qrrs-itm-header">
            <div class="qrrs-itm-title-group">
                <h3 class="qrrs-itm-title">
                    <span class="qrrs-itm-title-badge">
                        <span class="material-icons-outlined qrrs-itm-title-icon">restaurant_menu</span>
                    </span>
                    <span>Menu Items for <?php echo esc_html( $active_res_name ); ?></span>
                </h3>
                <p class="qrrs-itm-subtitle">Manage menu dishes, pricing, recipes, and stock deduction.</p>
            </div>

            <?php if ( $can_menu ) : ?>
                <button type="button" class="qrrs-itm-btn-add" id="qrrsOpenAddItemModal">
                    <span class="qrrs-itm-btn-icon">+</span>
                    <span>Add New Item</span>
                </button>
            <?php endif; ?>
        </div>

        <div class="qrrs-itm-table-scroll">
            <table class="qrrs-itm-table">
                <thead>
                    <tr>
                        <th class="qrrs-itm-thumb-col">Image</th>
                        <th>Name</th>
                        <th>Category</th>
                        <th>Price</th>
                        <th>Status</th>
                        <th class="is-right">Action</th>
                    </tr>
                </thead>
                <tbody>
                <?php if ( $items ) :
                    foreach ( $items as $row ) :
                        $img_url     = ! empty( $row->item_image ) ? $row->item_image : $placeholder_img;
                        $is_inactive = ( isset( $row->is_available ) && intval( $row->is_available ) === 0 );
                        $cat_label   = ! empty( $row->cat_name ) ? $row->cat_name : 'Uncategorized';
                        $meta_bits   = array_filter( [
                            ! empty( $row->portion_size ) ? $row->portion_size : '',
                            ! empty( $row->prep_time ) ? $row->prep_time : '',
                        ] );
                        ?>
                        <tr>
                            <td class="qrrs-itm-thumb-col">
                                <img src="<?php echo esc_url( $img_url ); ?>" alt="<?php echo esc_attr( $row->item_name ); ?>" class="qrrs-itm-thumb">
                            </td>
                            <td>
                                <span class="qrrs-itm-name"><?php echo esc_html( $row->item_name ); ?></span>
                                <?php if ( ! empty( $meta_bits ) ) : ?>
                                    <span class="qrrs-itm-meta"><?php echo esc_html( implode( ' • ', $meta_bits ) ); ?></span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <span class="qrrs-itm-cat-pill"><?php echo esc_html( $cat_label ); ?></span>
                            </td>
                            <td>
                                <span class="qrrs-itm-price"><?php echo esc_html( number_format( (float) $row->price, 2 ) ); ?>৳</span>
                            </td>
                            <td>
                                <?php if ( $is_inactive ) : ?>
                                    <span class="qrrs-itm-badge qrrs-itm-badge--unavailable">Unavailable</span>
                                <?php else : ?>
                                    <span class="qrrs-itm-badge qrrs-itm-badge--available">Available</span>
                                <?php endif; ?>
                            </td>
                            <td class="is-right">
                                <?php if ( $can_menu ) : ?>
                                    <button type="button"
                                        class="qrrs-itm-btn-edit qrrs-edit-item-trigger"
                                        data-id="<?php echo intval( $row->id ); ?>"
                                        data-category-id="<?php echo intval( $row->category_id ); ?>"
                                        data-name="<?php echo esc_attr( $row->item_name ); ?>"
                                        data-price="<?php echo esc_attr( $row->price ); ?>"
                                        data-portion="<?php echo esc_attr( $row->portion_size ?? '' ); ?>"
                                        data-prep="<?php echo esc_attr( $row->prep_time ?? '' ); ?>" data-min-qty="<?php echo intval( $row->min_order_qty ?? 1 ); ?>" data-min-note="<?php echo esc_attr( $row->min_order_note ?? '' ); ?>"
                                        data-image="<?php echo esc_attr( $row->item_image ?? '' ); ?>"
                                        data-description="<?php echo esc_attr( $row->description ?? '' ); ?>"
                                        data-tax-free="<?php echo intval( $row->is_tax_free ?? 0 ); ?>"
                                        data-available="<?php echo intval( $row->is_available ?? 1 ); ?>"
                                        data-stock-item="<?php echo intval( $row->stock_item_id ?? 0 ); ?>"
                                        data-stock-qty="<?php echo esc_attr( $row->stock_qty ?? 0 ); ?>">
                                        Edit
                                    </button>
                                <?php else : ?>
                                    <span class="qrrs-itm-meta qrrs-lock" title="Locked for your role">🔒</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach;
                else : ?>
                    <tr>
                        <td colspan="6" class="qrrs-itm-empty-cell">No items found for this restaurant.</td>
                    </tr>
                <?php endif; ?>
                </tbody>
            </table>
        </div>

        <?php if ( $total_items > $per_page ) : ?>
            <div class="qrrs-itm-pagination">
                <?php
                $total_pages = (int) ceil( $total_items / $per_page );
                for ( $i = 1; $i <= $total_pages; $i++ ) :
                    $active_class = ( $i === $current_page ) ? 'is-current' : '';
                    $page_url     = add_query_arg( 'paged', $i, $base_url );
                    ?>
                    <a href="<?php echo esc_url( $page_url ); ?>" class="qrrs-itm-page-link <?php echo esc_attr( $active_class ); ?>"><?php echo intval( $i ); ?></a>
                <?php endfor; ?>
            </div>
        <?php endif; ?>
    </div>

    <?php if ( $can_menu ) : ?>
    <div class="qrrs-itm-modal <?php echo esc_attr( $modal_open_init ); ?>" id="qrrsItemModal" role="dialog" aria-modal="true" aria-labelledby="qrrsItemModalTitle">
        <div class="qrrs-itm-modal-dialog">
            <div class="qrrs-itm-modal-header">
                <div class="qrrs-itm-modal-heading">
                    <span class="qrrs-itm-modal-icon-wrap">
                        <span class="material-icons-outlined qrrs-itm-modal-title-icon" id="qrrsItemModalIcon"><?php echo $is_editing ? 'edit_note' : 'add_circle'; ?></span>
                    </span>
                    <div class="qrrs-itm-modal-titles">
                        <h3 class="qrrs-itm-modal-title" id="qrrsItemModalTitle"><?php echo esc_html( $modal_title_txt ); ?></h3>
                        <p class="qrrs-itm-modal-sub" id="qrrsItemModalSub"><?php echo esc_html( $modal_sub_txt ); ?></p>
                    </div>
                </div>
                <button type="button" class="qrrs-itm-modal-close" id="qrrsCloseItemModal" aria-label="Close modal">×</button>
            </div>

            <form method="POST" action="" class="qrrs-form qrrs-itm-form-shell" id="qrrsItemForm">
                <?php wp_nonce_field( 'save_item_nonce', 'save_item_nonce_field' ); ?>
                <input type="hidden" name="edit_id" id="qrrs_item_edit_id" value="<?php echo intval( $form_edit_id ); ?>">
                <input type="hidden" name="restaurant_id" value="<?php echo intval( $current_res_id ); ?>">

                <div class="qrrs-itm-modal-body">
                    <div class="qrrs-itm-grid-4">
                        <div class="qrrs-itm-field">
                            <label class="qrrs-itm-label">Active Restaurant</label>
                            <input type="text" value="<?php echo esc_attr( $active_res_name ); ?>" disabled class="qrrs-itm-input">
                        </div>

                        <div class="qrrs-itm-field">
                            <label class="qrrs-itm-label" for="qrrs_item_category_id">Category</label>
                            <select name="category_id" id="qrrs_item_category_id" required class="qrrs-itm-select">
                                <option value="">Select Category</option>
                                <?php foreach ( $cats as $cat ) : ?>
                                    <option value="<?php echo intval( $cat->id ); ?>" <?php selected( $form_cat_id, intval( $cat->id ) ); ?>>
                                        <?php echo esc_html( $cat->category_name ); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="qrrs-itm-field">
                            <label class="qrrs-itm-label" for="qrrs_item_name">Item Name</label>
                            <input type="text" name="item_name" id="qrrs_item_name" value="<?php echo esc_attr( $form_item_name ); ?>" placeholder="e.g. Chicken Burger" required class="qrrs-itm-input">
                        </div>

                        <div class="qrrs-itm-field">
                            <label class="qrrs-itm-label" for="qrrs_item_price">Price (৳)</label>
                            <input type="number" step="0.01" name="price" id="qrrs_item_price" value="<?php echo esc_attr( $form_price ); ?>" placeholder="0.00" required class="qrrs-itm-input">
                        </div>
                    </div>

                    <div class="qrrs-itm-grid-3">
                        <div class="qrrs-itm-field">
                            <label class="qrrs-itm-label" for="qrrs_item_portion">Portion Size</label>
                            <input type="text" name="portion_size" id="qrrs_item_portion" placeholder="e.g. 1:2 or 250g" value="<?php echo esc_attr( $form_portion ); ?>" class="qrrs-itm-input">
                        </div>

                        <div class="qrrs-itm-field">
                            <label class="qrrs-itm-label" for="qrrs_item_prep_time">Prep Time</label>
                            <input type="text" name="prep_time" id="qrrs_item_prep_time" placeholder="e.g. 15 min" value="<?php echo esc_attr( $form_prep_time ); ?>" class="qrrs-itm-input">
                        </div>

                        <div class="qrrs-itm-field">
                            <label class="qrrs-itm-label" for="qrrs_item_min_qty">Minimum order (qty)</label>
                            <input type="number" name="min_order_qty" id="qrrs_item_min_qty" min="1" step="1" value="<?php echo intval( $form_min_qty ); ?>" class="qrrs-itm-input">
                        </div>

                        <div class="qrrs-itm-field qrrs-itm-field--wide">
                            <label class="qrrs-itm-label" for="qrrs_item_min_note">Message shown to customer</label>
                            <input type="text" name="min_order_note" id="qrrs_item_min_note" placeholder="e.g. Minimum 4 plates to order" value="<?php echo esc_attr( $form_min_note ); ?>" class="qrrs-itm-input">
                        </div>

                        <div class="qrrs-itm-field">
                            <label class="qrrs-itm-label">Item Image</label>
                            <div class="qrrs-itm-stock-controls">
                                <button type="button" class="qrrs-itm-upload-btn" id="qrrsUploadItemImgBtn" title="Select Item Image">
                                    <img id="preview" src="<?php echo esc_url( $preview_img ); ?>" alt="Item preview">
                                </button>
                                <input type="hidden" name="image" id="img_val" value="<?php echo esc_attr( $form_image ); ?>">
                                <span class="qrrs-itm-upload-hint">Click image to choose</span>
                            </div>
                        </div>
                    </div>

                    <div class="qrrs-itm-field">
                        <label class="qrrs-itm-label" for="qrrs_item_description">Description</label>
                        <textarea name="description" id="qrrs_item_description" rows="2" placeholder="Write a short description about this item..." class="qrrs-itm-textarea"><?php echo esc_textarea( $form_description ); ?></textarea>
                    </div>

                    <?php if ( ! $__fixed_costing ) : ?>
                    <!-- Recipe Section -->
                    <div class="qrrs-itm-section-box">
                        <div class="qrrs-itm-section-top">
                            <div>
                                <h4 class="qrrs-itm-section-title">Recipe / Ingredients</h4>
                                <p class="qrrs-itm-section-desc">Optional. Add raw materials used to prepare this menu item.</p>
                            </div>
                            <button type="button" id="qrrs-add-recipe-row" title="Add Ingredient" class="qrrs-itm-btn-add-row" <?php echo ! $can_recipe ? 'disabled' : ''; ?>>
                                <span class="material-icons-outlined">add</span>
                            </button>
                        </div>

                        <?php if ( ! $can_recipe && function_exists( 'qrrs_render_upgrade_notice' ) ) : ?>
                            <?php qrrs_render_upgrade_notice( 'Recipe Management' ); ?>
                        <?php elseif ( empty( $inventory_items ) ) : ?>
                            <p class="qrrs-itm-warn-text">No inventory items found yet. Add raw materials from Inventory first.</p>
                        <?php else : ?>
                            <div class="qrrs-itm-recipe-scroll">
                                <table class="qrrs-itm-recipe-table" id="qrrs-recipe-table">
                                    <thead>
                                        <tr>
                                            <th>Ingredient</th>
                                            <th>Qty</th>
                                            <th>Unit</th>
                                            <th>Wastage %</th>
                                            <th></th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                    <?php foreach ( $initial_recipes as $recipe_row ) : ?>
                                        <tr>
                                            <td>
                                                <select name="recipe_inventory_item_id[]" class="qrrs-itm-select">
                                                    <option value="">Select ingredient</option>
                                                    <?php foreach ( $inventory_items as $inventory_item ) : ?>
                                                        <option value="<?php echo esc_attr( $inventory_item->id ); ?>" <?php selected( $recipe_row->inventory_item_id ?? 0, $inventory_item->id ); ?>>
                                                            <?php echo esc_html( $inventory_item->item_name ); ?>
                                                        </option>
                                                    <?php endforeach; ?>
                                                </select>
                                            </td>
                                            <td>
                                                <input type="number" step="0.0001" name="recipe_quantity[]" value="<?php echo esc_attr( $recipe_row->quantity_required ?? '' ); ?>" class="qrrs-itm-input">
                                            </td>
                                            <td>
                                                <select name="recipe_unit_id[]" class="qrrs-itm-select">
                                                    <option value="">Unit</option>
                                                    <?php foreach ( $inventory_units as $unit ) : ?>
                                                        <option value="<?php echo esc_attr( $unit->id ); ?>" <?php selected( $recipe_row->unit_id ?? 0, $unit->id ); ?>>
                                                            <?php echo esc_html( $unit->unit_code ); ?>
                                                        </option>
                                                    <?php endforeach; ?>
                                                </select>
                                            </td>
                                            <td>
                                                <input type="number" step="0.01" name="recipe_wastage_percent[]" value="<?php echo esc_attr( $recipe_row->wastage_percent ?? 0 ); ?>" class="qrrs-itm-input">
                                            </td>
                                            <td>
                                                <button type="button" class="qrrs-itm-btn-remove-row qrrs-remove-recipe-row" title="Remove Ingredient">
                                                    <span class="material-icons-outlined">delete_outline</span>
                                                </button>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        <?php endif; ?>
                    </div>
                    <?php endif; ?>

                    <div class="qrrs-itm-flags-row">
                        <label class="qrrs-itm-check-label">
                            <input type="checkbox" name="is_tax_free" id="qrrs_item_tax_free" <?php echo esc_attr( $form_tax_free ); ?> class="qrrs-itm-check-input">
                            <span>Tax Free (Only SD Apply)</span>
                        </label>
                        <label class="qrrs-itm-check-label">
                            <input type="checkbox" name="is_available" id="qrrs_item_is_available" <?php echo esc_attr( $form_is_available ); ?> class="qrrs-itm-check-input">
                            <span>Available in Menu</span>
                        </label>
                    </div>

                    <?php if ( ! $__fixed_costing ) : ?>
                    <div class="qrrs-itm-section-box">
                        <label class="qrrs-itm-check-label" for="track_stock">
                            <input type="checkbox" id="track_stock" name="track_stock" value="1" <?php echo esc_attr( $form_track_stock ); ?> class="qrrs-itm-check-input">
                            <span>Stock থেকে কাটবে (বিক্রিতে inventory item থেকে কমবে)</span>
                        </label>

                        <div class="stock-link-fields qrrs-itm-stock-fields">
                            <label class="qrrs-itm-label" for="qrrs_stock_item_id">Stock item</label>
                            <div class="qrrs-itm-stock-controls">
                                <select name="stock_item_id" id="qrrs_stock_item_id" class="qrrs-itm-select qrrs-itm-stock-select">
                                    <option value="0">— none —</option>
                                    <?php foreach ( $stock_rows as $si ) : ?>
                                        <option value="<?php echo intval( $si->id ); ?>" <?php selected( $form_stock_item, intval( $si->id ) ); ?>>
                                            <?php echo esc_html( $si->item_name ); ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                                <input type="number" step="0.0001" min="0" name="stock_qty" id="qrrs_stock_qty" value="<?php echo esc_attr( $form_stock_qty ); ?>" placeholder="Qty per sale" class="qrrs-itm-input qrrs-itm-stock-qty">
                            </div>
                            <div class="qrrs-itm-stock-note">
                                Stock items found: <?php echo count( $stock_rows ); ?> (restaurant <?php echo intval( $stock_res_id ); ?>)
                            </div>
                        </div>
                    </div>
                    <?php endif; ?>
                </div>

                <div class="qrrs-itm-modal-footer">
                    <button type="button" class="qrrs-itm-btn-cancel" id="qrrsCancelItemModal">Cancel</button>
                    <button type="submit" name="save_item_action" class="qrrs-itm-btn-submit" id="qrrsSubmitItemBtn"><?php echo esc_html( $submit_btn_txt ); ?></button>
                </div>
            </form>
        </div>
    </div>
    <?php endif; ?>
</div>

<script>
jQuery(document).ready(function($) {
    var placeholderImg = <?php echo wp_json_encode( $placeholder_img ); ?>;
    var resName        = <?php echo wp_json_encode( $active_res_name ); ?>;
    var recipeMap      = <?php echo wp_json_encode( $recipe_map ); ?>;
    var $modal         = $('#qrrsItemModal');

    function toggleStockFields() {
        var checked = $('#track_stock').is(':checked');
        $('.stock-link-fields').toggle(checked);
    }

    function resetRecipeRows(rowsData) {
        var $tbody = $('#qrrs-recipe-table tbody');
        if (!$tbody.length) return;
        var $template = $tbody.find('tr:first').clone();
        $tbody.empty();

        if (Array.isArray(rowsData) && rowsData.length > 0) {
            rowsData.forEach(function(r) {
                var $row = $template.clone();
                $row.find('select[name="recipe_inventory_item_id[]"]').val(r.inventory_item_id || '');
                $row.find('input[name="recipe_quantity[]"]').val(r.quantity_required || '');
                $row.find('select[name="recipe_unit_id[]"]').val(r.unit_id || '');
                $row.find('input[name="recipe_wastage_percent[]"]').val(r.wastage_percent !== undefined ? r.wastage_percent : '0');
                $tbody.append($row);
            });
        } else {
            $template.find('select').val('');
            $template.find('input').val('');
            $template.find('input[name="recipe_wastage_percent[]"]').val('0');
            $tbody.append($template);
        }
    }

    function openAddModal() {
        $('#qrrs_item_edit_id').val('0');
        $('#qrrs_item_category_id').val('');
        $('#qrrs_item_name').val('');
        $('#qrrs_item_price').val('');
        $('#qrrs_item_portion').val('');
        $('#qrrs_item_prep_time').val('');
        $('#qrrs_item_min_qty').val(1);
        $('#qrrs_item_min_note').val('');
        $('#img_val').val('');
        $('#preview').attr('src', placeholderImg);
        $('#qrrs_item_description').val('');
        $('#qrrs_item_tax_free').prop('checked', false);
        $('#qrrs_item_is_available').prop('checked', true);
        $('#qrrs_stock_item_id').val('0');
        $('#qrrs_stock_qty').val('0');
        $('#track_stock').prop('checked', false);
        toggleStockFields();
        resetRecipeRows(null);

        $('#qrrsItemModalIcon').text('add_circle');
        $('#qrrsItemModalTitle').text('Add New Menu Item');
        $('#qrrsItemModalSub').text('Create a new menu item for ' + resName);
        $('#qrrsSubmitItemBtn').text('Save Item');

        $modal.addClass('is-open');
        setTimeout(function() { $('#qrrs_item_category_id').trigger('focus'); }, 60);
    }

    function openEditModal($btn) {
        var id = String($btn.data('id') || '0');
        var img = $btn.data('image') || '';

        $('#qrrs_item_edit_id').val(id);
        $('#qrrs_item_category_id').val(String($btn.data('category-id') || ''));
        $('#qrrs_item_name').val($btn.data('name') || '');
        $('#qrrs_item_price').val($btn.data('price') || '');
        $('#qrrs_item_portion').val($btn.data('portion') || '');
        $('#qrrs_item_prep_time').val($btn.data('prep') || '');
    $('#qrrs_item_min_qty').val($btn.data('minQty') || 1);
    $('#qrrs_item_min_note').val($btn.data('minNote') || '');
        $('#img_val').val(img);
        $('#preview').attr('src', img ? img : placeholderImg);
        $('#qrrs_item_description').val($btn.data('description') || '');
        $('#qrrs_item_tax_free').prop('checked', parseInt($btn.data('tax-free') || 0, 10) === 1);
        $('#qrrs_item_is_available').prop('checked', parseInt($btn.data('available') ?? 1, 10) === 1);

        var stockItem = parseInt($btn.data('stock-item') || 0, 10);
        $('#qrrs_stock_item_id').val(String(stockItem));
        $('#qrrs_stock_qty').val($btn.data('stock-qty') ?? '0');
        $('#track_stock').prop('checked', stockItem > 0);
        toggleStockFields();
        resetRecipeRows(recipeMap[id] || null);

        $('#qrrsItemModalIcon').text('edit_note');
        $('#qrrsItemModalTitle').text('Edit Menu Item');
        $('#qrrsItemModalSub').text('Update item details & recipe for ' + resName);
        $('#qrrsSubmitItemBtn').text('Update Item');

        $modal.addClass('is-open');
        setTimeout(function() { $('#qrrs_item_name').trigger('focus'); }, 60);
    }

    function closeModal() {
        $modal.removeClass('is-open');
    }

    toggleStockFields();

    $('#track_stock').on('change', toggleStockFields);

    $('#qrrsOpenAddItemModal').on('click', function(e) {
        e.preventDefault();
        openAddModal();
    });

    $(document).on('click', '.qrrs-edit-item-trigger', function(e) {
        e.preventDefault();
        openEditModal($(this));
    });

    $('#qrrsCloseItemModal, #qrrsCancelItemModal').on('click', function(e) {
        e.preventDefault();
        closeModal();
    });

    $modal.on('click', function(e) {
        if ($(e.target).is($modal)) {
            closeModal();
        }
    });

    $(document).on('keydown', function(e) {
        if (e.key === 'Escape' && $modal.hasClass('is-open')) {
            closeModal();
        }
    });

    if ($('.qrrs-toast').length > 0) {
        setTimeout(function() {
            $('.qrrs-toast').addClass('toast-fade-out');
            setTimeout(function() { $('.qrrs-toast').remove(); }, 500);
        }, 3000);
    }

    $('#qrrsUploadItemImgBtn').on('click', function(e) {
        e.preventDefault();
        if (typeof wp === 'undefined' || !wp.media) {
            return;
        }
        var uploader = wp.media({
            title: 'Select Item Image',
            button: { text: 'Use this Image' },
            multiple: false
        }).on('select', function() {
            var file = uploader.state().get('selection').first().toJSON();
            $('#img_val').val(file.url);
            $('#preview').attr('src', file.url);
        }).open();
    });

    $('#qrrs-add-recipe-row').on('click', function() {
        var $tbody = $('#qrrs-recipe-table tbody');
        var $row   = $tbody.find('tr:first').clone();
        $row.find('select').val('');
        $row.find('input').val('');
        $row.find('input[name="recipe_wastage_percent[]"]').val('0');
        $tbody.append($row);
    });

    $(document).on('click', '.qrrs-remove-recipe-row', function() {
        var $tbody = $('#qrrs-recipe-table tbody');
        if ($tbody.find('tr').length > 1) {
            $(this).closest('tr').remove();
        } else {
            $(this).closest('tr').find('select').val('');
            $(this).closest('tr').find('input').val('');
            $(this).closest('tr').find('input[name="recipe_wastage_percent[]"]').val('0');
        }
    });
});
</script>