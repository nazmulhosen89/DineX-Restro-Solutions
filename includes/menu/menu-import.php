<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Bulk import of menu items and recipes from CSV (Settings → Menu import).
 *  - Menu CSV:    category, item_name, price, description, portion_size, prep_time, available, tax_free
 *  - Recipe CSV:  menu_item, ingredient, quantity, unit, wastage_percent
 *  - All or nothing: if any row has a problem, nothing is imported and every problem is listed with its row number.
 *  - Categories are created when missing. A menu item or a recipe that already exists is rejected.
 *  - A recipe ingredient must already exist as a raw material, and the unit must be a known unit code (kg, g, l, ml, pcs).
 */

define( 'QRRS_MI_MAX_BYTES', 2 * 1024 * 1024 );
define( 'QRRS_MI_MAX_ROWS', 500 );

function qrrs_mi_sample( $type ) {
    if ( 'addons' === $type ) {
        return "menu_item,group_name,value_name,size,price\nBeef Delight Pizza,Spice,Less spice,,0\nBeef Delight Pizza,Spice,More spice,,20\nBeef Delight Pizza,Chicken Add-on,Chicken,\"9\"\"\",60\nBeef Delight Pizza,Chicken Add-on,Chicken,\"12\"\"\",80\n";
    }
    if ( 'options' === $type ) {
        return "menu_item,group_name,group_type,is_required,value_name,price,recipe_factor\nChicken Pizza,Size,size,yes,Medium,100,1\nChicken Pizza,Size,size,yes,Large,200,1.5\nChicken Pizza,Extra,addon,no,Extra cheese,50,1\n";
    }
    if ( 'recipes' === $type ) {
        return "menu_item,ingredient,quantity,unit,wastage_percent\nChicken Pizza,Flour,0.2,kg,2\nChicken Pizza,Cheese,0.1,kg,0\nChicken Pizza,Chicken,0.15,kg,3\n";
    }
    // sized menu: one item with a row per size (a size with a quote is written as "9""")
    $desc  = '"Beef Bacon, Mozzarella Cheese, Special Red Tomato Sauce, Onions and Oregano."';
    $desc2 = '"Beef Pepperoni, Mozzarella Cheese, Special Red Tomato Sauce and Oregano."';
    $csv  = "category,item_name,size,price_bdt,description\n";
    $csv .= "Beef Pizza,Beef Delight Pizza,\"9\"\"\",500,$desc\n";
    $csv .= "Beef Pizza,Beef Delight Pizza,\"12\"\"\",600,$desc\n";
    $csv .= "Beef Pizza,Beef Delight Pizza,\"16\"\"\",900,$desc\n";
    $csv .= "Beef Pizza,Beef Pepperoni Pizza,\"9\"\"\",450,$desc2\n";
    $csv .= "Beef Pizza,Beef Pepperoni Pizza,\"12\"\"\",550,$desc2\n";
    $csv .= "Beef Pizza,Beef Pepperoni Pizza,\"16\"\"\",800,$desc2\n";
    $csv .= "Drinks,Cold Drink,,60,Chilled soft drink\n";
    return $csv;
}

/** Reads a CSV upload into rows (header detected, blank lines skipped). */
function qrrs_mi_read_csv( $tmp ) {
    $raw = file_get_contents( $tmp );
    if ( $raw === false ) return [ null, 'Could not read the file.' ];
    $raw = preg_replace( '/^\xEF\xBB\xBF/', '', $raw );
    $lines = preg_split( '/\r\n|\r|\n/', $raw );
    $rows = [];
    $n = 0;
    foreach ( $lines as $i => $line ) {
        if ( trim( $line ) === '' ) continue;
        $cols = str_getcsv( $line );
        $cols = array_map( fn( $v ) => trim( (string) $v ), $cols );
        $rows[] = [ 'line' => $i + 1, 'cols' => $cols ];
        if ( ++$n > QRRS_MI_MAX_ROWS + 1 ) return [ null, 'Too many rows. Split the file into smaller parts (max ' . QRRS_MI_MAX_ROWS . ').' ];
    }
    if ( empty( $rows ) ) return [ null, 'The file is empty.' ];
    $first = strtolower( $rows[0]['cols'][0] ?? '' );
    if ( in_array( $first, [ 'category', 'menu_item' ], true ) ) array_shift( $rows );
    return [ $rows, '' ];
}

/**
 * Sized menu format: category, item_name, size, price_bdt, description.
 * Rows with the same item_name are one item. The lowest size price becomes the item price,
 * and each size is a Size option whose extra amount is (its price - the lowest price).
 * A row without a size is a single-price item.
 */
function qrrs_mi_import_sized_menu( $rid, array $rows ) {
    global $wpdb;
    $cat_t  = $wpdb->prefix . 'qrrs_categories';
    $item_t = $wpdb->prefix . 'qrrs_items';
    $grp_t  = $wpdb->prefix . 'qrrs_menu_option_groups';
    $val_t  = $wpdb->prefix . 'qrrs_menu_option_values';
    $cats = [];
    foreach ( $wpdb->get_results( $wpdb->prepare( "SELECT id, category_name FROM $cat_t WHERE restaurant_id = %d", $rid ) ) as $c ) { $cats[ strtolower( $c->category_name ) ] = (int) $c->id; }
    $existing = [];
    foreach ( $wpdb->get_col( $wpdb->prepare( "SELECT item_name FROM $item_t WHERE restaurant_id = %d", $rid ) ) as $n ) { $existing[ strtolower( trim( $n ) ) ] = true; }
    $errors = []; $items = []; $order = [];
    foreach ( $rows as $r ) {
        $c = $r['cols']; $ln = $r['line'];
        $cat = $c[0] ?? ''; $name = $c[1] ?? ''; $size = $c[2] ?? ''; $price = $c[3] ?? ''; $desc = $c[4] ?? '';
        if ( $cat === '' )  { $errors[] = "Row $ln: category is empty."; continue; }
        if ( $name === '' ) { $errors[] = "Row $ln: item_name is empty."; continue; }
        if ( ! is_numeric( $price ) || (float) $price <= 0 ) { $errors[] = "Row $ln: price must be a number above 0."; continue; }
        $key = strtolower( $name );
        if ( isset( $existing[ $key ] ) ) { $errors[] = "Row $ln: \"$name\" already exists in this restaurant."; continue; }
        if ( ! isset( $items[ $key ] ) ) { $items[ $key ] = [ 'cat' => $cat, 'name' => $name, 'desc' => $desc, 'sizes' => [] ]; $order[] = $key; }
        foreach ( $items[ $key ]['sizes'] as $sz ) {
            if ( strtolower( $sz['label'] ) === strtolower( $size ) ) { $errors[] = "Row $ln: size \"$size\" is repeated for \"$name\"."; continue 2; }
        }
        if ( strtolower( $items[ $key ]['cat'] ) !== strtolower( $cat ) ) { $errors[] = "Row $ln: \"$name\" has a different category in another row."; continue; }
        $items[ $key ]['sizes'][] = [ 'label' => $size, 'price' => round( (float) $price, 2 ) ];
    }
    if ( $errors ) return [ false, $errors ];
    $made = 0; $new_cats = 0; $sized = 0;
    foreach ( $order as $key ) {
        $it = $items[ $key ];
        $ck = strtolower( $it['cat'] );
        if ( ! isset( $cats[ $ck ] ) ) {
            $wpdb->insert( $cat_t, [ 'restaurant_id' => $rid, 'category_name' => substr( $it['cat'], 0, 255 ), 'slug' => sanitize_title( $it['cat'] ), 'image' => '' ] );
            $cats[ $ck ] = (int) $wpdb->insert_id; $new_cats++;
        }
        $base = min( array_column( $it['sizes'], 'price' ) );
        $wpdb->insert( $item_t, [
            'restaurant_id' => $rid, 'category_id' => $cats[ $ck ], 'item_name' => substr( $it['name'], 0, 255 ),
            'price' => $base, 'item_image' => '', 'description' => $it['desc'], 'portion_size' => '', 'prep_time' => '',
            'is_available' => 1, 'is_tax_free' => 0, 'stock_item_id' => 0, 'stock_qty' => 0 ] );
        $iid = (int) $wpdb->insert_id; $made++;
        $sizes = $it['sizes'];
        // a single size with no label is a plain price; more than one size is a Size option
        if ( count( $sizes ) > 1 || ( count( $sizes ) === 1 && $sizes[0]['label'] !== '' ) ) {
            usort( $sizes, fn( $a, $b ) => $a['price'] <=> $b['price'] );
            $wpdb->insert( $grp_t, [ 'restaurant_id' => $rid, 'menu_item_id' => $iid, 'group_name' => 'Size',
                'group_type' => 'size', 'is_required' => 1, 'sort_order' => 0, 'status' => 'active' ] );
            $gid = (int) $wpdb->insert_id; $sized++;
            foreach ( $sizes as $i => $sz ) {
                $wpdb->insert( $val_t, [ 'restaurant_id' => $rid, 'group_id' => $gid, 'menu_item_id' => $iid,
                    'value_name' => substr( $sz['label'] !== '' ? $sz['label'] : 'Regular', 0, 150 ),
                    'price' => round( $sz['price'] - $base, 2 ), 'recipe_factor' => 1, 'sort_order' => $i + 1, 'status' => 'active' ] );
            }
        }
    }
    if ( function_exists( 'qrrs_audit' ) ) qrrs_audit( 'menu_import', 'items', 0, [ 'items' => $made, 'sized' => $sized, 'new_categories' => $new_cats ], $rid );
    return [ true, [ "$made item(s) imported, $sized of them with sizes." . ( $new_cats ? " $new_cats new categor" . ( $new_cats > 1 ? 'ies' : 'y' ) . " created." : '' ) ] ];
}

/** Validates and imports the menu CSV. Returns [ ok, messages ]. */
function qrrs_mi_import_menu( $rid, array $rows ) {
    global $wpdb;
    // the sized format: the price is in the 4th column, and the 3rd is the size text (like 9")
    foreach ( $rows as $r ) {
        $c = $r['cols'];
        if ( isset( $c[3] ) && is_numeric( $c[3] ) && isset( $c[2] ) && ! is_numeric( $c[2] ) ) {
            return qrrs_mi_import_sized_menu( $rid, $rows );
        }
    }
    $cat_t  = $wpdb->prefix . 'qrrs_categories';
    $item_t = $wpdb->prefix . 'qrrs_items';
    $cats = [];
    foreach ( $wpdb->get_results( $wpdb->prepare( "SELECT id, category_name FROM $cat_t WHERE restaurant_id = %d", $rid ) ) as $c ) {
        $cats[ strtolower( $c->category_name ) ] = (int) $c->id;
    }
    $existing = [];
    foreach ( $wpdb->get_col( $wpdb->prepare( "SELECT item_name FROM $item_t WHERE restaurant_id = %d", $rid ) ) as $n ) {
        $existing[ strtolower( trim( $n ) ) ] = true;
    }
    $errors = []; $plan = []; $seen = [];
    foreach ( $rows as $r ) {
        $c = $r['cols']; $ln = $r['line'];
        $cat  = $c[0] ?? ''; $name = $c[1] ?? ''; $price = $c[2] ?? '';
        if ( $cat === '' )  { $errors[] = "Row $ln: category is empty."; continue; }
        if ( $name === '' ) { $errors[] = "Row $ln: item_name is empty."; continue; }
        if ( mb_strlen( $name ) > 255 ) { $errors[] = "Row $ln: item_name is too long."; continue; }
        if ( ! is_numeric( $price ) || (float) $price <= 0 ) { $errors[] = "Row $ln: price must be a number above 0."; continue; }
        $key = strtolower( $name );
        if ( isset( $existing[ $key ] ) ) { $errors[] = "Row $ln: \"$name\" already exists in this restaurant."; continue; }
        if ( isset( $seen[ $key ] ) ) { $errors[] = "Row $ln: \"$name\" is repeated in the file."; continue; }
        $seen[ $key ] = true;
        $avail = strtolower( $c[6] ?? 'yes' ) !== 'no' ? 1 : 0;
        $taxf  = strtolower( $c[7] ?? 'no' ) === 'yes' ? 1 : 0;
        $plan[] = [ 'cat' => $cat, 'name' => $name, 'price' => round( (float) $price, 2 ), 'desc' => $c[3] ?? '',
                    'portion' => $c[4] ?? '', 'prep' => $c[5] ?? '', 'avail' => $avail, 'taxf' => $taxf ];
    }
    if ( $errors ) return [ false, $errors ];
    $made = 0; $new_cats = 0;
    foreach ( $plan as $p ) {
        $ck = strtolower( $p['cat'] );
        if ( ! isset( $cats[ $ck ] ) ) {
            $wpdb->insert( $cat_t, [ 'restaurant_id' => $rid, 'category_name' => substr( $p['cat'], 0, 255 ),
                'slug' => sanitize_title( $p['cat'] ), 'image' => '' ] );
            $cats[ $ck ] = (int) $wpdb->insert_id; $new_cats++;
        }
        $wpdb->insert( $item_t, [
            'restaurant_id' => $rid, 'category_id' => $cats[ $ck ], 'item_name' => substr( $p['name'], 0, 255 ),
            'price' => $p['price'], 'item_image' => '', 'description' => $p['desc'], 'portion_size' => substr( $p['portion'], 0, 100 ),
            'prep_time' => substr( $p['prep'], 0, 50 ), 'is_available' => $p['avail'], 'is_tax_free' => $p['taxf'],
            'stock_item_id' => 0, 'stock_qty' => 0 ] );
        $made++;
    }
    if ( function_exists( 'qrrs_audit' ) ) qrrs_audit( 'menu_import', 'items', 0, [ 'items' => $made, 'new_categories' => $new_cats ], $rid );
    return [ true, [ "$made menu item(s) imported." . ( $new_cats ? " $new_cats new categor" . ( $new_cats > 1 ? 'ies' : 'y' ) . " created." : '' ) ] ];
}

/** Validates and imports the recipe CSV. Returns [ ok, messages ]. */
function qrrs_mi_import_recipes( $rid, array $rows ) {
    global $wpdb;
    $item_t = $wpdb->prefix . 'qrrs_items';
    $rec_t  = $wpdb->prefix . 'qrrs_recipes';
    $ri_t   = $wpdb->prefix . 'qrrs_recipe_items';
    $inv_t  = $wpdb->prefix . 'qrrs_inventory_items';
    $unit_t = $wpdb->prefix . 'qrrs_inventory_units';
    $items = []; foreach ( $wpdb->get_results( $wpdb->prepare( "SELECT id, item_name FROM $item_t WHERE restaurant_id = %d", $rid ) ) as $i ) { $items[ strtolower( trim( $i->item_name ) ) ] = (int) $i->id; }
    $has_recipe = []; foreach ( $wpdb->get_col( $wpdb->prepare( "SELECT menu_item_id FROM $rec_t WHERE restaurant_id = %d", $rid ) ) as $mid ) { $has_recipe[ (int) $mid ] = true; }
    $ings = []; foreach ( $wpdb->get_results( $wpdb->prepare( "SELECT id, item_name FROM $inv_t WHERE restaurant_id = %d", $rid ) ) as $g ) { $ings[ strtolower( trim( $g->item_name ) ) ] = (int) $g->id; }
    $units = []; foreach ( $wpdb->get_results( "SELECT id, unit_code FROM $unit_t WHERE status = 'active'" ) as $u ) { $units[ strtolower( $u->unit_code ) ] = (int) $u->id; }
    $errors = []; $groups = [];
    foreach ( $rows as $r ) {
        $c = $r['cols']; $ln = $r['line'];
        $menu = $c[0] ?? ''; $ing = $c[1] ?? ''; $qty = $c[2] ?? ''; $unit = strtolower( $c[3] ?? '' ); $waste = $c[4] ?? '0';
        $mk = strtolower( $menu );
        if ( ! isset( $items[ $mk ] ) ) { $errors[] = "Row $ln: menu item \"$menu\" was not found."; continue; }
        if ( ! isset( $ings[ strtolower( $ing ) ] ) ) { $errors[] = "Row $ln: ingredient \"$ing\" is not a raw material. Add it in Inventory first."; continue; }
        if ( ! isset( $units[ $unit ] ) ) { $errors[] = "Row $ln: unit \"$unit\" is not known (use kg, g, l, ml or pcs)."; continue; }
        if ( ! is_numeric( $qty ) || (float) $qty <= 0 ) { $errors[] = "Row $ln: quantity must be a number above 0."; continue; }
        if ( ! is_numeric( $waste ) || (float) $waste < 0 || (float) $waste > 100 ) { $errors[] = "Row $ln: wastage must be between 0 and 100."; continue; }
        $iid = $items[ $mk ];
        if ( isset( $has_recipe[ $iid ] ) ) { $errors[] = "Row $ln: \"$menu\" already has a recipe."; continue; }
        $groups[ $iid ][] = [ 'inv' => $ings[ strtolower( $ing ) ], 'qty' => (float) $qty, 'unit' => $units[ $unit ], 'waste' => (float) $waste ];
    }
    if ( $errors ) return [ false, $errors ];
    $made = 0; $lines = 0;
    foreach ( $groups as $iid => $list ) {
        $wpdb->insert( $rec_t, [ 'restaurant_id' => $rid, 'menu_item_id' => $iid, 'recipe_name' => 'Standard',
            'serving_qty' => 1, 'status' => 'active', 'created_by' => get_current_user_id(), 'created_at' => current_time( 'mysql' ) ] );
        $recipe_id = (int) $wpdb->insert_id;
        foreach ( $list as $l ) {
            $wpdb->insert( $ri_t, [ 'recipe_id' => $recipe_id, 'inventory_item_id' => $l['inv'], 'quantity_required' => $l['qty'],
                'unit_id' => $l['unit'], 'wastage_percent' => $l['waste'], 'cost_snapshot' => 0 ] );
            $lines++;
        }
        $made++;
    }
    if ( function_exists( 'qrrs_audit' ) ) qrrs_audit( 'recipe_import', 'recipes', 0, [ 'recipes' => $made, 'lines' => $lines ], $rid );
    return [ true, [ "$made recipe(s) imported with $lines ingredient line(s)." ] ];
}

/** Validates and imports size / add-on options (menu_option_groups and menu_option_values). Returns [ ok, messages ]. */
function qrrs_mi_import_options( $rid, array $rows ) {
    global $wpdb;
    $item_t = $wpdb->prefix . 'qrrs_items';
    $grp_t  = $wpdb->prefix . 'qrrs_menu_option_groups';
    $val_t  = $wpdb->prefix . 'qrrs_menu_option_values';
    $items = []; foreach ( $wpdb->get_results( $wpdb->prepare( "SELECT id, item_name FROM $item_t WHERE restaurant_id = %d", $rid ) ) as $i ) { $items[ strtolower( trim( $i->item_name ) ) ] = (int) $i->id; }
    $groups = []; // "itemid|groupname" => group id
    foreach ( $wpdb->get_results( $wpdb->prepare( "SELECT id, menu_item_id, group_name FROM $grp_t WHERE restaurant_id = %d", $rid ) ) as $g ) { $groups[ $g->menu_item_id . '|' . strtolower( trim( $g->group_name ) ) ] = (int) $g->id; }
    $values = []; // "groupid|valuename" => true
    foreach ( $wpdb->get_results( $wpdb->prepare( "SELECT group_id, value_name FROM $val_t WHERE restaurant_id = %d", $rid ) ) as $v ) { $values[ $v->group_id . '|' . strtolower( trim( $v->value_name ) ) ] = true; }
    $errors = []; $plan = []; $seen = [];
    foreach ( $rows as $r ) {
        $c = $r['cols']; $ln = $r['line'];
        $menu = $c[0] ?? ''; $gname = $c[1] ?? ''; $gtype = strtolower( $c[2] ?? 'size' ); $req = strtolower( $c[3] ?? 'no' );
        $vname = $c[4] ?? ''; $price = $c[5] ?? '0'; $factor = $c[6] ?? '1';
        $iid = $items[ strtolower( $menu ) ] ?? 0;
        if ( ! $iid ) { $errors[] = "Row $ln: menu item \"$menu\" was not found."; continue; }
        if ( $gname === '' ) { $errors[] = "Row $ln: group_name is empty."; continue; }
        if ( ! in_array( $gtype, [ 'size', 'addon' ], true ) ) { $errors[] = "Row $ln: group_type must be size or addon."; continue; }
        if ( $vname === '' ) { $errors[] = "Row $ln: value_name is empty."; continue; }
        if ( ! is_numeric( $price ) || (float) $price < 0 ) { $errors[] = "Row $ln: price must be 0 or more (it is added to the item price)."; continue; }
        if ( ! is_numeric( $factor ) || (float) $factor <= 0 ) { $errors[] = "Row $ln: recipe_factor must be above 0 (use 1 for normal)."; continue; }
        $gkey = $iid . '|' . strtolower( $gname );
        $vkey = $gkey . '|' . strtolower( $vname );
        if ( isset( $seen[ $vkey ] ) ) { $errors[] = "Row $ln: \"$vname\" is repeated in the file for $menu / $gname."; continue; }
        $existing_group = $groups[ $gkey ] ?? 0;
        if ( $existing_group && isset( $values[ $existing_group . '|' . strtolower( $vname ) ] ) ) { $errors[] = "Row $ln: \"$vname\" already exists in $gname for $menu."; continue; }
        $seen[ $vkey ] = true;
        $plan[] = [ 'item' => $iid, 'gkey' => $gkey, 'gname' => $gname, 'gtype' => $gtype, 'req' => $req === 'yes' ? 1 : 0,
                    'vname' => $vname, 'price' => round( (float) $price, 2 ), 'factor' => (float) $factor ];
    }
    if ( $errors ) return [ false, $errors ];
    $sort_v = []; $made_g = 0; $made_v = 0;
    foreach ( $plan as $p ) {
        if ( ! isset( $groups[ $p['gkey'] ] ) ) {
            $wpdb->insert( $grp_t, [ 'restaurant_id' => $rid, 'menu_item_id' => $p['item'], 'group_name' => substr( $p['gname'], 0, 150 ),
                'group_type' => $p['gtype'], 'is_required' => $p['req'], 'sort_order' => 0, 'status' => 'active' ] );
            $groups[ $p['gkey'] ] = (int) $wpdb->insert_id; $made_g++;
        }
        $gid = $groups[ $p['gkey'] ];
        $sort_v[ $gid ] = ( $sort_v[ $gid ] ?? 0 ) + 1;
        $wpdb->insert( $val_t, [ 'restaurant_id' => $rid, 'group_id' => $gid, 'menu_item_id' => $p['item'], 'value_name' => substr( $p['vname'], 0, 150 ),
            'price' => $p['price'], 'recipe_factor' => $p['factor'], 'sort_order' => $sort_v[ $gid ], 'status' => 'active' ] );
        $made_v++;
    }
    if ( function_exists( 'qrrs_audit' ) ) qrrs_audit( 'options_import', 'items', 0, [ 'groups' => $made_g, 'values' => $made_v ], $rid );
    return [ true, [ "$made_v option value(s) added, $made_g new group(s) created." ] ];
}

/**
 * Add-ons with a price for each size of the item.
 * Columns: menu_item, group_name, value_name, size, price
 *  - size empty = the same price for every size of the item.
 *  - Each add-on value is one option (group_type addon) of the item.
 */
function qrrs_mi_import_addons( $rid, array $rows ) {
    global $wpdb;
    $item_t = $wpdb->prefix . 'qrrs_items';
    $grp_t  = $wpdb->prefix . 'qrrs_menu_option_groups';
    $val_t  = $wpdb->prefix . 'qrrs_menu_option_values';
    $ap_t   = $wpdb->prefix . 'qrrs_addon_size_prices';
    $items = []; foreach ( $wpdb->get_results( $wpdb->prepare( "SELECT id, item_name FROM $item_t WHERE restaurant_id = %d", $rid ) ) as $i ) { $items[ strtolower( trim( $i->item_name ) ) ] = (int) $i->id; }
    $sizes = []; // item id => [ lowercase size label => true ] from the item's Size option
    foreach ( $wpdb->get_results( $wpdb->prepare( "SELECT v.menu_item_id, v.value_name FROM $val_t v INNER JOIN $grp_t g ON g.id = v.group_id WHERE v.restaurant_id = %d AND g.group_type = 'size'", $rid ) ) as $v ) {
        $sizes[ $v->menu_item_id ][ strtolower( trim( $v->value_name ) ) ] = true;
    }
    $groups = []; foreach ( $wpdb->get_results( $wpdb->prepare( "SELECT id, menu_item_id, group_name FROM $grp_t WHERE restaurant_id = %d AND group_type = 'addon'", $rid ) ) as $g ) { $groups[ $g->menu_item_id . '|' . strtolower( trim( $g->group_name ) ) ] = (int) $g->id; }
    $values = []; foreach ( $wpdb->get_results( $wpdb->prepare( "SELECT id, group_id, value_name FROM $val_t WHERE restaurant_id = %d", $rid ) ) as $v ) { $values[ $v->group_id . '|' . strtolower( trim( $v->value_name ) ) ] = (int) $v->id; }
    $errors = []; $plan = [];
    foreach ( $rows as $r ) {
        $c = $r['cols']; $ln = $r['line'];
        $menu = $c[0] ?? ''; $gname = $c[1] ?? ''; $vname = $c[2] ?? ''; $size = $c[3] ?? ''; $price = $c[4] ?? '';
        $iid = $items[ strtolower( $menu ) ] ?? 0;
        if ( ! $iid ) { $errors[] = "Row $ln: menu item \"$menu\" was not found."; continue; }
        if ( $gname === '' || $vname === '' ) { $errors[] = "Row $ln: group_name and value_name are needed."; continue; }
        if ( ! is_numeric( $price ) || (float) $price < 0 ) { $errors[] = "Row $ln: price must be 0 or more."; continue; }
        if ( $size !== '' && ! isset( $sizes[ $iid ][ strtolower( $size ) ] ) ) { $errors[] = "Row $ln: size \"$size\" is not a size of \"$menu\". Import the menu sizes first."; continue; }
        $plan[] = [ 'item' => $iid, 'gname' => $gname, 'vname' => $vname, 'size' => $size, 'price' => round( (float) $price, 2 ), 'line' => $ln ];
    }
    if ( $errors ) return [ false, $errors ];
    $made = 0; $new_vals = 0;
    foreach ( $plan as $p ) {
        $gk = $p['item'] . '|' . strtolower( $p['gname'] );
        if ( ! isset( $groups[ $gk ] ) ) {
            $wpdb->insert( $grp_t, [ 'restaurant_id' => $rid, 'menu_item_id' => $p['item'], 'group_name' => substr( $p['gname'], 0, 150 ),
                'group_type' => 'addon', 'is_required' => 0, 'sort_order' => 0, 'status' => 'active' ] );
            $groups[ $gk ] = (int) $wpdb->insert_id;
        }
        $gid = $groups[ $gk ];
        $vk = $gid . '|' . strtolower( $p['vname'] );
        if ( ! isset( $values[ $vk ] ) ) {
            $wpdb->insert( $val_t, [ 'restaurant_id' => $rid, 'group_id' => $gid, 'menu_item_id' => $p['item'],
                'value_name' => substr( $p['vname'], 0, 150 ), 'price' => 0, 'recipe_factor' => 1, 'sort_order' => 0, 'status' => 'active' ] );
            $values[ $vk ] = (int) $wpdb->insert_id; $new_vals++;
        }
        $vid = $values[ $vk ];
        // the price for this size (or for every size when no size is given)
        $targets = $p['size'] !== '' ? [ $p['size'] ] : array_keys( $sizes[ $p['item'] ] ?? [] );
        if ( $p['size'] === '' && empty( $targets ) ) $targets = [ '' ];
        foreach ( $targets as $t ) {
            $label = $p['size'] !== '' ? $p['size'] : $t;
            $wpdb->delete( $ap_t, [ 'restaurant_id' => $rid, 'value_id' => $vid, 'size_label' => $label ] );
            $wpdb->insert( $ap_t, [ 'restaurant_id' => $rid, 'menu_item_id' => $p['item'], 'value_id' => $vid,
                'size_label' => substr( $label, 0, 150 ), 'price' => $p['price'] ] );
            $made++;
        }
    }
    if ( function_exists( 'qrrs_audit' ) ) qrrs_audit( 'addon_import', 'items', 0, [ 'prices' => $made, 'new_values' => $new_vals ], $rid );
    return [ true, [ "$made add-on price(s) saved, $new_vals new add-on value(s) created." ] ];
}

add_action( 'admin_post_qrrs_menu_import', function () {
    if ( ! is_user_logged_in() ) wp_die( 'Please log in.' );
    check_admin_referer( 'qrrs_menu_import' );
    $rid  = intval( $_POST['restaurant_id'] ?? 0 );
    $type = in_array( $_POST['import_type'] ?? '', [ 'menu', 'recipes', 'options', 'addons' ], true ) ? $_POST['import_type'] : 'menu';
    $back = add_query_arg( [ 'tab' => 'settings', 'set' => 'menu-import' ], home_url( '/restaurant-dashboard/' ) );
    $allowed = function_exists( 'qrrs_is_full_admin' ) && qrrs_is_full_admin() ? true : ( function_exists( 'qrrs_can' ) && qrrs_can( 'menu.edit' ) );
    if ( $rid <= 0 || ! $allowed ) wp_die( 'Your role cannot import the menu.' );
    $file = $_FILES['csv_file'] ?? null;
    if ( ! $file || empty( $file['tmp_name'] ) || $file['error'] !== UPLOAD_ERR_OK ) {
        set_transient( 'qrrs_mi_msg_' . get_current_user_id(), [ false, [ 'Please choose a CSV file.' ] ], 120 );
        wp_safe_redirect( add_query_arg( 'mi', $type, $back ) ); exit;
    }
    if ( $file['size'] > QRRS_MI_MAX_BYTES || strtolower( pathinfo( $file['name'], PATHINFO_EXTENSION ) ) !== 'csv' ) {
        set_transient( 'qrrs_mi_msg_' . get_current_user_id(), [ false, [ 'The file must be a .csv file under 2 MB.' ] ], 120 );
        wp_safe_redirect( add_query_arg( 'mi', $type, $back ) ); exit;
    }
    list( $rows, $err ) = qrrs_mi_read_csv( $file['tmp_name'] );
    if ( $rows === null ) { $res = [ false, [ $err ] ]; }
    else {
        if ( 'recipes' === $type )      $res = qrrs_mi_import_recipes( $rid, $rows );
        elseif ( 'options' === $type )  $res = qrrs_mi_import_options( $rid, $rows );
        elseif ( 'addons' === $type )   $res = qrrs_mi_import_addons( $rid, $rows );
        else                            $res = qrrs_mi_import_menu( $rid, $rows );
    }
    set_transient( 'qrrs_mi_msg_' . get_current_user_id(), $res, 120 );
    wp_safe_redirect( add_query_arg( 'mi', $type, $back ) ); exit;
} );

function qrrs_menu_import_render( $restaurant_id ) {
    $rid = intval( $restaurant_id );
    $msg = get_transient( 'qrrs_mi_msg_' . get_current_user_id() );
    if ( $msg ) delete_transient( 'qrrs_mi_msg_' . get_current_user_id() );
    $inp = 'padding:10px 12px; border:1px solid #cbd5e1; border-radius:10px; font-size:14px; width:100%; box-sizing:border-box; background:#fff;';
    ?>
    <div style="font-size:16px; font-weight:800; color:#0f172a; margin-bottom:4px;">Menu &amp; recipe import</div>
    <div style="font-size:13px; color:#64748b; margin-bottom:14px;">Upload a CSV to add many menu items, or the recipes for them, at once. Download the sample, fill it, then upload. If one row has a problem, nothing is imported and the rows with problems are listed.</div>

    <?php if ( $msg ) : [ $ok, $lines ] = $msg; ?>
        <div style="background:<?php echo $ok ? '#dcfce7' : '#fee2e2'; ?>; color:<?php echo $ok ? '#166534' : '#991b1b'; ?>; padding:12px 14px; border-radius:12px; margin-bottom:14px; max-width:820px;">
            <div style="font-weight:800; margin-bottom:4px;"><?php echo $ok ? 'Import done' : 'Import stopped. Nothing was imported.'; ?></div>
            <?php foreach ( $lines as $l ) : ?><div style="font-size:13px;"><?php echo esc_html( $l ); ?></div><?php endforeach; ?>
        </div>
    <?php endif; ?>

    <?php foreach ( [ 'menu' => [ 'Menu items', 'category, item_name, size, price_bdt, description', 'One item can have many rows, one per size (9", 12", 16"). The lowest price becomes the item price and the sizes become a Size option. Leave size empty for a single price. Categories are created when missing.' ],
                      'recipes' => [ 'Recipes', 'menu_item, ingredient, quantity, unit, wastage_percent', 'The menu item and the ingredient must already exist. Units: kg, g, l, ml, pcs. One recipe per menu item.' ],
                      'addons' => [ 'Add-on prices by size', 'menu_item, group_name, value_name, size, price', 'Price of an add-on for one size (size must be a size of the item). Leave size empty for the same price for every size. Example: Spice / Less spice (empty size = 0), Chicken / 9" = 60.' ],
                      'options' => [ 'Sizes & add-ons', 'menu_item, group_name, group_type, is_required, value_name, price, recipe_factor', 'group_type: size or addon. price is ADDED to the item price (Medium +100 on a 300 item = 400). Many rows make one group (for example Size: Medium, Large).' ] ] as $key => $def ) :
        $sample = qrrs_mi_sample( $key ); ?>
        <div style="background:#fff; border:1px solid #e2e8f0; border-radius:16px; padding:18px; max-width:820px; margin-bottom:14px;">
            <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px;">
                <div style="font-size:15px; font-weight:800; color:#0f172a;"><?php echo esc_html( $def[0] ); ?></div>
                <a download="<?php echo esc_attr( $key ); ?>-sample.csv" href="data:text/csv;charset=utf-8,<?php echo rawurlencode( $sample ); ?>" style="padding:8px 14px; border-radius:10px; background:#eff6ff; color:#1d4ed8; font-weight:700; text-decoration:none; font-size:13px;">⬇ Download sample</a>
            </div>
            <div style="font-size:12px; color:#475569; margin:8px 0 4px;"><b>Columns:</b> <?php echo esc_html( $def[1] ); ?></div>
            <div style="font-size:12px; color:#64748b; margin-bottom:12px;"><?php echo esc_html( $def[2] ); ?></div>
            <form method="post" enctype="multipart/form-data" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:flex; gap:10px; align-items:end; flex-wrap:wrap; margin:0;">
                <input type="hidden" name="action" value="qrrs_menu_import">
                <input type="hidden" name="restaurant_id" value="<?php echo $rid; ?>">
                <input type="hidden" name="import_type" value="<?php echo esc_attr( $key ); ?>">
                <?php wp_nonce_field( 'qrrs_menu_import' ); ?>
                <div style="flex:1; min-width:240px;"><input type="file" name="csv_file" accept=".csv,text/csv" required style="<?php echo $inp; ?>"></div>
                <button type="submit" style="padding:11px 20px; border:none; border-radius:10px; background:#16a34a; color:#fff; font-weight:800; cursor:pointer;">Upload &amp; import</button>
            </form>
        </div>
    <?php endforeach; ?>
    <?php
}