<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Inventory reports (managers / admins).
 *  1. Stock valuation: current stock x cost, per category.
 *  2. Usage in a period: purchased, used by sales, wasted, per item.
 *  3. Purchases by supplier in a period.
 *  4. Food cost %: recipe cost vs menu price, per menu item.
 */

function qrrs_reports_fmt_qty( $n ) {
    return rtrim( rtrim( number_format( (float) $n, 3, '.', '' ), '0' ), '.' );
}

function qrrs_reports_money( $n ) {
    return '৳' . number_format( (float) $n, 2 );
}

function qrrs_reports_render( $restaurant_id, $can_manage ) {
    global $wpdb;
    if ( ! $can_manage ) {
        echo '<div class="qrrs-inv-empty-state"><h3>Reports are for managers and admins only.</h3></div>';
        return;
    }

    $item_t = $wpdb->prefix . 'qrrs_inventory_items';
    $unit_t = $wpdb->prefix . 'qrrs_inventory_units';
    $cat_t  = $wpdb->prefix . 'qrrs_inventory_categories';
    $led_t  = $wpdb->prefix . 'qrrs_stock_movements';
    $pur_t  = $wpdb->prefix . 'qrrs_purchases';
    $sup_t  = $wpdb->prefix . 'qrrs_suppliers';
    $menu_t = $wpdb->prefix . 'qrrs_items';
    $rec_t  = $wpdb->prefix . 'qrrs_recipes';
    $ri_t   = $wpdb->prefix . 'qrrs_recipe_items';

    $today_iso = current_time( 'Y-m-d' );
    $from      = isset( $_GET['rf'] ) && preg_match( '/^\d{4}-\d{2}-\d{2}$/', $_GET['rf'] ) ? $_GET['rf'] : current_time( 'Y-m' ) . '-01';
    $to        = isset( $_GET['rt'] ) && preg_match( '/^\d{4}-\d{2}-\d{2}$/', $_GET['rt'] ) ? $_GET['rt'] : $today_iso;
    if ( $to < $from ) {
        $to = $from;
    }
    $from_dt = $from . ' 00:00:00';
    $to_dt   = $to . ' 23:59:59';

    // 1. Stock valuation
    $val_rows = $wpdb->get_results( $wpdb->prepare(
        "SELECT COALESCE(c.category_name, 'Uncategorized') AS cat,
                COUNT(*) AS items,
                SUM(GREATEST(i.current_stock, 0) * i.cost_per_unit) AS value,
                SUM(CASE WHEN i.current_stock < 0 THEN 1 ELSE 0 END) AS shortage
         FROM $item_t i LEFT JOIN $cat_t c ON c.id = i.category_id
         WHERE i.restaurant_id = %d AND i.status = 'active'
         GROUP BY cat ORDER BY value DESC",
        $restaurant_id
    ) );
    $val_total = 0;
    foreach ( $val_rows as $v ) {
        $val_total += (float) $v->value;
    }

    // 2. Usage per item
    $usage = $wpdb->get_results( $wpdb->prepare(
        "SELECT i.item_name, i.cost_per_unit, u.unit_code,
                COALESCE(SUM(CASE WHEN m.movement_type = 'purchase' THEN m.quantity_in ELSE 0 END), 0) AS purchased,
                COALESCE(SUM(CASE WHEN m.movement_type = 'sale' THEN m.quantity_out ELSE 0 END), 0)
                  - COALESCE(SUM(CASE WHEN m.movement_type = 'sale_reversal' THEN m.quantity_in ELSE 0 END), 0) AS sold,
                COALESCE(SUM(CASE WHEN m.movement_type = 'wastage' THEN m.quantity_out ELSE 0 END), 0) AS wasted
         FROM $item_t i
         LEFT JOIN $unit_t u ON u.id = i.unit_id
         LEFT JOIN $led_t m ON m.inventory_item_id = i.id AND m.restaurant_id = i.restaurant_id
              AND m.created_at BETWEEN %s AND %s
         WHERE i.restaurant_id = %d AND i.status = 'active'
         GROUP BY i.id, i.item_name, i.cost_per_unit, u.unit_code
         ORDER BY i.item_name ASC",
        $from_dt,
        $to_dt,
        $restaurant_id
    ) );
    $waste_total = 0;
    $sold_total  = 0;
    foreach ( $usage as $u ) {
        $waste_total += (float) $u->wasted * (float) $u->cost_per_unit;
        $sold_total  += (float) $u->sold * (float) $u->cost_per_unit;
    }

    // 3. Purchases by supplier
    $by_supplier = $wpdb->get_results( $wpdb->prepare(
        "SELECT COALESCE(s.supplier_name, 'Unknown') AS supplier, COUNT(p.id) AS bills, SUM(p.total_amount) AS total
         FROM $pur_t p LEFT JOIN $sup_t s ON s.id = p.supplier_id
         WHERE p.restaurant_id = %d AND p.invoice_date BETWEEN %s AND %s
         GROUP BY p.supplier_id, supplier ORDER BY total DESC",
        $restaurant_id,
        $from,
        $to
    ) );
    $pur_total = 0;
    foreach ( $by_supplier as $b ) {
        $pur_total += (float) $b->total;
    }

    // 4. Food cost % per menu item
    $grp_t = $wpdb->prefix . 'qrrs_menu_option_groups';
    $val_t = $wpdb->prefix . 'qrrs_menu_option_values';
    $vr_t  = $wpdb->prefix . 'qrrs_variant_recipes';

    $ing_cost = function ( $ings, $mult ) {
        $c = 0.0;
        foreach ( $ings as $g ) {
            list( $fr, $br ) = qrrs_order_stock_unit( $g->unit_id );
            list( $fi, $bi ) = qrrs_order_stock_unit( $g->item_unit_id );
            if ( $br !== $bi || $fi <= 0 ) {
                continue;
            }
            $c += (float) $g->quantity_required * $mult * ( 1 + (float) $g->wastage_percent / 100 ) * $fr / $fi * (float) $g->cost_per_unit;
        }
        return $c;
    };

    $menus = $wpdb->get_results( $wpdb->prepare(
        "SELECT id, item_name, price FROM $menu_t WHERE restaurant_id = %d ORDER BY item_name ASC",
        $restaurant_id
    ) );

    $rows4 = [];
    foreach ( $menus as $m ) {
        $recipe = $wpdb->get_row( $wpdb->prepare(
            "SELECT id, serving_qty FROM $rec_t WHERE restaurant_id = %d AND menu_item_id = %d AND status = 'active' ORDER BY id DESC LIMIT 1",
            $restaurant_id,
            $m->id
        ) );
        $base_cost = 0.0;
        if ( $recipe ) {
            $serving   = (float) $recipe->serving_qty > 0 ? (float) $recipe->serving_qty : 1.0;
            $base_ings = $wpdb->get_results( $wpdb->prepare(
                "SELECT ri.quantity_required, ri.unit_id, ri.wastage_percent, i.unit_id AS item_unit_id, i.cost_per_unit
                 FROM $ri_t ri JOIN $item_t i ON i.id = ri.inventory_item_id WHERE ri.recipe_id = %d",
                $recipe->id
            ) );
            $base_cost = $ing_cost( $base_ings, 1 / $serving );
        }

        $groups = $wpdb->get_results( $wpdb->prepare(
            "SELECT id, group_name, group_type, is_required FROM $grp_t WHERE restaurant_id = %d AND menu_item_id = %d AND status = 'active' ORDER BY sort_order, id",
            $restaurant_id,
            $m->id
        ) );
        $has_required_size = false;
        foreach ( $groups as $g ) {
            if ( 'size' === $g->group_type && $g->is_required ) {
                $has_required_size = true;
            }
        }

        if ( ! $has_required_size ) {
            $rows4[] = [
                'item'       => $m->item_name,
                'option'     => 'Base',
                'cost'       => $base_cost,
                'price'      => (float) $m->price,
                'has_recipe' => (bool) $recipe,
            ];
        }

        foreach ( $groups as $g ) {
            $values = $wpdb->get_results( $wpdb->prepare(
                "SELECT value_name, price, recipe_factor FROM $val_t WHERE group_id = %d AND status = 'active' ORDER BY sort_order, id",
                $g->id
            ) );
            foreach ( $values as $v ) {
                if ( 'size' === $g->group_type ) {
                    $rows4[] = [
                        'item'       => $m->item_name,
                        'option'     => $v->value_name,
                        'cost'       => $base_cost * (float) $v->recipe_factor,
                        'price'      => (float) $v->price,
                        'has_recipe' => (bool) $recipe,
                    ];
                } else {
                    $vr_ings = $wpdb->get_results( $wpdb->prepare(
                        "SELECT vr.quantity_required, vr.unit_id, vr.wastage_percent, i.unit_id AS item_unit_id, i.cost_per_unit
                         FROM $vr_t vr JOIN $item_t i ON i.id = vr.inventory_item_id
                         WHERE vr.restaurant_id = %d AND vr.menu_item_id = %d AND vr.variant_name = %s",
                        $restaurant_id,
                        $m->id,
                        $v->value_name
                    ) );
                    if ( empty( $vr_ings ) ) {
                        continue;
                    }
                    $rows4[] = [
                        'item'       => $m->item_name,
                        'option'     => '+ ' . $v->value_name . ' (add-on)',
                        'cost'       => $ing_cost( $vr_ings, 1 ),
                        'price'      => (float) $v->price,
                        'has_recipe' => true,
                    ];
                }
            }
        }
    }
    ?>

    <style>
        .qrrs-rep-wrap {
            display: grid;
            gap: 20px;
        }
        .qrrs-rep-filter-row {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 14px;
            flex-wrap: wrap;
        }
        .qrrs-rep-dates {
            display: flex;
            align-items: center;
            gap: 12px;
            flex-wrap: wrap;
        }
        .qrrs-rep-date-item {
            display: inline-flex;
            align-items: center;
            gap: 8px;
        }
        .qrrs-rep-presets {
            display: flex;
            align-items: center;
            gap: 8px;
            flex-wrap: wrap;
            margin-top: 12px;
            padding-top: 12px;
            border-top: 1px solid var(--qrrs-inv-border, #e2e8f0);
        }
        .qrrs-rep-sec-nav {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            flex-wrap: wrap;
        }
        .qrrs-rep-sec-pills {
            display: flex;
            align-items: center;
            gap: 8px;
            flex-wrap: wrap;
        }
        .qrrs-rep-pill-btn {
            height: 34px;
            padding: 0 12px;
            border-radius: 999px;
            border: 1px solid var(--qrrs-inv-border, #cbd5e1);
            background: var(--qrrs-inv-surface-2, #f8fafc);
            color: var(--qrrs-inv-text, #0f172a);
            font-size: 12px;
            font-weight: 700;
            cursor: pointer;
            transition: all .15s ease;
        }
        .qrrs-rep-pill-btn.is-active {
            background: var(--qrrs-inv-accent, #2563eb);
            border-color: var(--qrrs-inv-accent, #2563eb);
            color: #fff;
        }
        .qrrs-rep-card-head {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            flex-wrap: wrap;
            margin-bottom: 12px;
            padding-bottom: 10px;
            border-bottom: 1px solid var(--qrrs-inv-border, #e2e8f0);
        }
        .qrrs-rep-bar-wrap {
            display: flex;
            align-items: center;
            gap: 8px;
            min-width: 140px;
        }
        .qrrs-rep-bar-track {
            flex: 1;
            height: 8px;
            border-radius: 999px;
            overflow: hidden;
            background: var(--qrrs-inv-surface-2, #e2e8f0);
        }
        .qrrs-rep-bar-fill {
            height: 100%;
            border-radius: 999px;
            transition: width .25s ease;
        }
        .qrrs-rep-bar-fill--blue { background: #2563eb; }
        .qrrs-rep-bar-fill--green { background: #10b981; }
        .qrrs-rep-bar-fill--ok { background: #16a34a; }
        .qrrs-rep-bar-fill--warn { background: #d97706; }
        .qrrs-rep-bar-fill--bad { background: #dc2626; }
        .qrrs-rep-kpis {
            display: flex;
            align-items: center;
            gap: 18px;
            flex-wrap: wrap;
            margin-bottom: 14px;
            font-size: 14px;
        }
    </style>

    <div class="qrrs-rep-wrap" id="qrrs-reports-app">
        <div class="qrrs-inv-card">
            <form method="get" id="qrrs-rep-filter-form">
                <input type="hidden" name="tab" value="inventory">
                <input type="hidden" name="inv_section" value="reports">
                <input type="hidden" name="rf" id="qrrs_rf" value="<?php echo esc_attr( $from ); ?>">
                <input type="hidden" name="rt" id="qrrs_rt" value="<?php echo esc_attr( $to ); ?>">

                <div class="qrrs-rep-filter-row">
                    <div class="qrrs-rep-dates">
                        <div class="qrrs-rep-date-item" style="position:relative; min-width:250px;">
                            <label class="qrrs-inv-label" for="qrrs-inv-date-range" style="margin:0;">Date Range:</label>
                            <input
                                type="text"
                                id="qrrs-inv-date-range"
                                class="qrrs-inv-input"
                                readonly
                                placeholder="Select date range..."
                                value="<?php echo esc_attr( $from . ' to ' . $to ); ?>"
                                style="cursor:pointer; padding-right:34px;"
                            >
                            <span class="material-icons-outlined" style="position:absolute; right:10px; font-size:18px; opacity:0.65; pointer-events:none;">calendar_month</span>
                        </div>

                        <button type="submit" class="qrrs-inv-btn qrrs-inv-btn--sm">
                            <span class="material-icons-outlined">filter_alt</span>
                            <span>Show Report</span>
                        </button>
                    </div>
                    <span class="qrrs-inv-muted">Period applies to Usage, Suppliers &amp; Food Cost % (Valuation is live).</span>
                </div>

                <div class="qrrs-rep-presets">
                    <span class="qrrs-inv-muted" style="font-weight:700;">Quick Range:</span>
                    <button type="button" class="qrrs-rep-pill-btn" data-range="this_month">This Month</button>
                    <button type="button" class="qrrs-rep-pill-btn" data-range="last_7">Last 7 Days</button>
                    <button type="button" class="qrrs-rep-pill-btn" data-range="last_30">Last 30 Days</button>
                </div>
            </form>
        </div>

        <div class="qrrs-inv-card">
            <div class="qrrs-rep-sec-nav">
                <div class="qrrs-rep-sec-pills" role="tablist" aria-label="Report Sections">
                    <button type="button" class="qrrs-rep-pill-btn is-active" data-rep-target="all">All Reports</button>
                    <button type="button" class="qrrs-rep-pill-btn" data-rep-target="rep-valuation">1. Valuation</button>
                    <button type="button" class="qrrs-rep-pill-btn" data-rep-target="rep-usage">2. Usage</button>
                    <button type="button" class="qrrs-rep-pill-btn" data-rep-target="rep-suppliers">3. Suppliers</button>
                    <button type="button" class="qrrs-rep-pill-btn" data-rep-target="rep-foodcost">4. Food Cost %</button>
                </div>
                <input type="search" id="qrrs-rep-search" placeholder="Search item, category or supplier..." class="qrrs-inv-input" style="max-width:260px;">
            </div>
        </div>

        <!-- 1. Stock Valuation -->
        <div class="qrrs-inv-card qrrs-rep-section" id="rep-valuation">
            <div class="qrrs-rep-card-head">
                <div>
                    <h3 class="qrrs-inv-section-title" style="margin:0;">1. Stock Valuation <span class="qrrs-inv-muted">(today)</span></h3>
                </div>
                <button type="button" class="qrrs-inv-btn qrrs-inv-btn--secondary qrrs-inv-btn--sm" data-export-csv="tbl-valuation" data-csv-name="stock-valuation.csv">
                    <span class="material-icons-outlined">download</span>
                    <span>CSV</span>
                </button>
            </div>
            <div class="qrrs-rep-kpis">
                <span>Total stock value: <strong><?php echo esc_html( qrrs_reports_money( $val_total ) ); ?></strong></span>
            </div>
            <div class="qrrs-inv-table-scroll">
                <table class="qrrs-inv-table" id="tbl-valuation">
                    <thead>
                        <tr>
                            <th>Category</th>
                            <th>Items</th>
                            <th>Value</th>
                            <th>Visual Share</th>
                            <th>Shortage Items</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ( $val_rows as $v ) :
                        $percentage = $val_total > 0 ? ( (float) $v->value / $val_total ) * 100 : 0;
                        $has_short  = intval( $v->shortage ) > 0;
                        ?>
                        <tr class="qrrs-rep-row">
                            <td><span class="qrrs-inv-item-name"><?php echo esc_html( $v->cat ); ?></span></td>
                            <td><?php echo intval( $v->items ); ?></td>
                            <td><strong><?php echo esc_html( qrrs_reports_money( $v->value ) ); ?></strong></td>
                            <td>
                                <div class="qrrs-rep-bar-wrap">
                                    <div class="qrrs-rep-bar-track">
                                        <div class="qrrs-rep-bar-fill qrrs-rep-bar-fill--blue" style="width:<?php echo esc_attr( min( 100, max( 2, $percentage ) ) ); ?>%;"></div>
                                    </div>
                                    <span class="qrrs-inv-muted"><?php echo esc_html( number_format( $percentage, 1 ) ); ?>%</span>
                                </div>
                            </td>
                            <td>
                                <?php if ( $has_short ) : ?>
                                    <span class="qrrs-inv-pill qrrs-inv-pill--err"><?php echo intval( $v->shortage ); ?></span>
                                <?php else : ?>
                                    0
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    <?php if ( empty( $val_rows ) ) : ?>
                        <tr><td colspan="5" class="qrrs-inv-empty-cell">No items yet.</td></tr>
                    <?php endif; ?>
                    </tbody>
                </table>
            </div>
            <p class="qrrs-inv-muted" style="margin-top:10px; margin-bottom:0;">Shortage (negative) items are counted as zero value.</p>
        </div>

        <!-- 2. Usage per Item -->
        <div class="qrrs-inv-card qrrs-rep-section" id="rep-usage">
            <div class="qrrs-rep-card-head">
                <div>
                    <h3 class="qrrs-inv-section-title" style="margin:0;">2. Usage <span class="qrrs-inv-muted">(<?php echo esc_html( $from ); ?> → <?php echo esc_html( $to ); ?>)</span></h3>
                </div>
                <button type="button" class="qrrs-inv-btn qrrs-inv-btn--secondary qrrs-inv-btn--sm" data-export-csv="tbl-usage" data-csv-name="stock-usage.csv">
                    <span class="material-icons-outlined">download</span>
                    <span>CSV</span>
                </button>
            </div>
            <div class="qrrs-rep-kpis">
                <span>Used by sales: <strong><?php echo esc_html( qrrs_reports_money( $sold_total ) ); ?></strong></span>
                <span>Wasted: <strong style="color:#dc2626;"><?php echo esc_html( qrrs_reports_money( $waste_total ) ); ?></strong></span>
            </div>
            <div class="qrrs-inv-table-scroll">
                <table class="qrrs-inv-table" id="tbl-usage">
                    <thead>
                        <tr>
                            <th>Item</th>
                            <th>Purchased</th>
                            <th>Used (sales)</th>
                            <th>Wasted</th>
                            <th>Used Value</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php
                    $has_usage_rows = false;
                    foreach ( $usage as $u ) :
                        if ( 0.0 === (float) $u->purchased && 0.0 === (float) $u->sold && 0.0 === (float) $u->wasted ) {
                            continue;
                        }
                        $has_usage_rows = true;
                        $unit = $u->unit_code ? ' ' . $u->unit_code : '';
                        ?>
                        <tr class="qrrs-rep-row">
                            <td><span class="qrrs-inv-item-name"><?php echo esc_html( $u->item_name ); ?></span></td>
                            <td><?php echo esc_html( qrrs_reports_fmt_qty( $u->purchased ) . $unit ); ?></td>
                            <td><?php echo esc_html( qrrs_reports_fmt_qty( $u->sold ) . $unit ); ?></td>
                            <td><strong style="color:#dc2626;"><?php echo esc_html( qrrs_reports_fmt_qty( $u->wasted ) . $unit ); ?></strong></td>
                            <td><strong><?php echo esc_html( qrrs_reports_money( (float) $u->sold * (float) $u->cost_per_unit ) ); ?></strong></td>
                        </tr>
                    <?php endforeach; ?>
                    <?php if ( ! $has_usage_rows ) : ?>
                        <tr><td colspan="5" class="qrrs-inv-empty-cell">No movement in this period.</td></tr>
                    <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <!-- 3. Purchases by Supplier -->
        <div class="qrrs-inv-card qrrs-rep-section" id="rep-suppliers">
            <div class="qrrs-rep-card-head">
                <div>
                    <h3 class="qrrs-inv-section-title" style="margin:0;">3. Purchases by Supplier</h3>
                </div>
                <button type="button" class="qrrs-inv-btn qrrs-inv-btn--secondary qrrs-inv-btn--sm" data-export-csv="tbl-suppliers" data-csv-name="purchases-by-supplier.csv">
                    <span class="material-icons-outlined">download</span>
                    <span>CSV</span>
                </button>
            </div>
            <div class="qrrs-rep-kpis">
                <span>Total purchased: <strong><?php echo esc_html( qrrs_reports_money( $pur_total ) ); ?></strong></span>
            </div>
            <div class="qrrs-inv-table-scroll">
                <table class="qrrs-inv-table" id="tbl-suppliers">
                    <thead>
                        <tr>
                            <th>Supplier</th>
                            <th>Bills</th>
                            <th>Total</th>
                            <th>Visual Share</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ( $by_supplier as $b ) :
                        $sup_percentage = $pur_total > 0 ? ( (float) $b->total / $pur_total ) * 100 : 0;
                        ?>
                        <tr class="qrrs-rep-row">
                            <td><span class="qrrs-inv-item-name"><?php echo esc_html( $b->supplier ); ?></span></td>
                            <td><?php echo intval( $b->bills ); ?></td>
                            <td><strong><?php echo esc_html( qrrs_reports_money( $b->total ) ); ?></strong></td>
                            <td>
                                <div class="qrrs-rep-bar-wrap">
                                    <div class="qrrs-rep-bar-track">
                                        <div class="qrrs-rep-bar-fill qrrs-rep-bar-fill--green" style="width:<?php echo esc_attr( min( 100, max( 2, $sup_percentage ) ) ); ?>%;"></div>
                                    </div>
                                    <span class="qrrs-inv-muted"><?php echo esc_html( number_format( $sup_percentage, 1 ) ); ?>%</span>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    <?php if ( empty( $by_supplier ) ) : ?>
                        <tr><td colspan="4" class="qrrs-inv-empty-cell">No purchases in this period.</td></tr>
                    <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <!-- 4. Food Cost % -->
        <div class="qrrs-inv-card qrrs-rep-section" id="rep-foodcost">
            <div class="qrrs-rep-card-head">
                <div>
                    <h3 class="qrrs-inv-section-title" style="margin:0;">4. Food Cost % <span class="qrrs-inv-muted">(today's raw material cost ÷ price)</span></h3>
                </div>
                <button type="button" class="qrrs-inv-btn qrrs-inv-btn--secondary qrrs-inv-btn--sm" data-export-csv="tbl-foodcost" data-csv-name="food-cost-report.csv">
                    <span class="material-icons-outlined">download</span>
                    <span>CSV</span>
                </button>
            </div>
            <div class="qrrs-inv-table-scroll">
                <table class="qrrs-inv-table" id="tbl-foodcost">
                    <thead>
                        <tr>
                            <th>Menu Item</th>
                            <th>Option</th>
                            <th>Cost</th>
                            <th>Price</th>
                            <th>Food Cost Visual %</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ( $rows4 as $r ) :
                        $pct       = $r['price'] > 0 ? ( $r['cost'] / $r['price'] ) * 100 : null;
                        $bar_class = null === $pct ? '' : ( $pct <= 35 ? 'qrrs-rep-bar-fill--ok' : ( $pct <= 50 ? 'qrrs-rep-bar-fill--warn' : 'qrrs-rep-bar-fill--bad' ) );
                        ?>
                        <tr class="qrrs-rep-row">
                            <td><span class="qrrs-inv-item-name"><?php echo esc_html( $r['item'] ); ?></span></td>
                            <td><?php echo esc_html( $r['option'] ); ?></td>
                            <td>
                                <?php if ( $r['has_recipe'] || $r['cost'] > 0 ) : ?>
                                    <?php echo esc_html( qrrs_reports_money( $r['cost'] ) ); ?>
                                <?php else : ?>
                                    <span class="qrrs-inv-muted">no recipe</span>
                                <?php endif; ?>
                            </td>
                            <td><strong><?php echo esc_html( qrrs_reports_money( $r['price'] ) ); ?></strong></td>
                            <td>
                                <?php if ( null !== $pct ) : ?>
                                    <div class="qrrs-rep-bar-wrap">
                                        <div class="qrrs-rep-bar-track">
                                            <div class="qrrs-rep-bar-fill <?php echo esc_attr( $bar_class ); ?>" style="width:<?php echo esc_attr( min( 100, max( 2, $pct ) ) ); ?>%;"></div>
                                        </div>
                                        <strong><?php echo esc_html( number_format( $pct, 1 ) ); ?>%</strong>
                                    </div>
                                <?php else : ?>
                                    <span class="qrrs-inv-muted">—</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    <?php if ( empty( $rows4 ) ) : ?>
                        <tr><td colspan="5" class="qrrs-inv-empty-cell">No menu items yet.</td></tr>
                    <?php endif; ?>
                    </tbody>
                </table>
            </div>
            <p class="qrrs-inv-muted" style="margin-top:10px; margin-bottom:0;">Size rows use the base recipe × the size's factor (250ml = 0.25 etc.) and that size's price. Add-on rows use only the add-on's own ingredients. Green ≤ 35%, amber ≤ 50%, red above 50%.</p>
        </div>
    </div>

<script>
    (function () {
        var app = document.getElementById('qrrs-reports-app');
        if (!app) return;

        var form       = document.getElementById('qrrs-rep-filter-form');
        var rfInput    = document.getElementById('qrrs_rf');
        var rtInput    = document.getElementById('qrrs_rt');
        var rangeInp   = document.getElementById('qrrs-inv-date-range');
        var searchInp  = document.getElementById('qrrs-rep-search');
        var todayIso   = '<?php echo esc_js( $today_iso ); ?>';
        var fpInstance = null;

        function isoDaysAgo(days) {
            var d = new Date(todayIso + 'T00:00:00');
            d.setDate(d.getDate() - days);
            var y = d.getFullYear();
            var m = String(d.getMonth() + 1).padStart(2, '0');
            var day = String(d.getDate()).padStart(2, '0');
            return y + '-' + m + '-' + day;
        }

        function syncHiddenDatesFromRangeText(valText) {
            if (!rfInput || !rtInput || !valText) return;
            var parts = valText.split(/\s+to\s+/i);
            if (parts.length === 2 && parts[0] && parts[1]) {
                rfInput.value = parts[0].trim();
                rtInput.value = parts[1].trim();
            } else if (parts.length === 1 && parts[0]) {
                rfInput.value = parts[0].trim();
                rtInput.value = parts[0].trim();
            }
        }

        function initDateRangePicker() {
            if (!rangeInp || typeof flatpickr === 'undefined') return;
            if (fpInstance) {
                fpInstance.destroy();
            }
            fpInstance = flatpickr(rangeInp, {
                mode: 'range',
                dateFormat: 'Y-m-d',
                maxDate: todayIso,
                defaultDate: [rfInput.value || todayIso, rtInput.value || todayIso],
                onChange: function (selectedDates, dateStr) {
                    if (selectedDates.length === 2) {
                        rfInput.value = flatpickr.formatDate(selectedDates[0], 'Y-m-d');
                        rtInput.value = flatpickr.formatDate(selectedDates[1], 'Y-m-d');
                    } else if (selectedDates.length === 1) {
                        var single = flatpickr.formatDate(selectedDates[0], 'Y-m-d');
                        rfInput.value = single;
                        rtInput.value = single;
                    } else if (dateStr) {
                        syncHiddenDatesFromRangeText(dateStr);
                    }
                }
            });
        }

        function ensureFlatpickrLoaded(cb) {
            if (typeof flatpickr !== 'undefined') {
                cb();
                return;
            }
            if (!document.getElementById('qrrs-fp-css')) {
                var link = document.createElement('link');
                link.id = 'qrrs-fp-css';
                link.rel = 'stylesheet';
                link.href = <?php echo wp_json_encode( QRRS_URL . 'assets/vendor/flatpickr/flatpickr.min.css' ); ?>;
                document.head.appendChild(link);
            }
            var existingScript = document.getElementById('qrrs-fp-js');
            if (existingScript) {
                existingScript.addEventListener('load', cb);
                return;
            }
            var script = document.createElement('script');
            script.id = 'qrrs-fp-js';
            script.src = <?php echo wp_json_encode( QRRS_URL . 'assets/vendor/flatpickr/flatpickr.min.js' ); ?>;
            script.onload = cb;
            document.head.appendChild(script);
        }

        ensureFlatpickrLoaded(initDateRangePicker);

        if (form) {
            form.addEventListener('submit', function () {
                if (rangeInp && rangeInp.value) {
                    syncHiddenDatesFromRangeText(rangeInp.value);
                }
            });
        }

        app.querySelectorAll('[data-range]').forEach(function (btn) {
            btn.addEventListener('click', function () {
                var mode = btn.getAttribute('data-range');
                if (!rfInput || !rtInput || !form) return;
                if ('this_month' === mode) {
                    rfInput.value = todayIso.slice(0, 7) + '-01';
                    rtInput.value = todayIso;
                } else if ('last_7' === mode) {
                    rfInput.value = isoDaysAgo(6);
                    rtInput.value = todayIso;
                } else if ('last_30' === mode) {
                    rfInput.value = isoDaysAgo(29);
                    rtInput.value = todayIso;
                }
                if (fpInstance) {
                    fpInstance.setDate([rfInput.value, rtInput.value], false);
                } else if (rangeInp) {
                    rangeInp.value = rfInput.value + ' to ' + rtInput.value;
                }
                form.submit();
            });
        });

        var secBtns = app.querySelectorAll('[data-rep-target]');
        var secCards = app.querySelectorAll('.qrrs-rep-section');
        secBtns.forEach(function (btn) {
            btn.addEventListener('click', function () {
                var target = btn.getAttribute('data-rep-target');
                secBtns.forEach(function (b) { b.classList.toggle('is-active', b === btn); });
                secCards.forEach(function (card) {
                    if ('all' === target) {
                        card.style.display = '';
                    } else {
                        card.style.display = (card.id === target) ? '' : 'none';
                    }
                });
            });
        });

        if (searchInp) {
            searchInp.addEventListener('input', function () {
                var q = searchInp.value.trim().toLowerCase();
                app.querySelectorAll('tr.qrrs-rep-row').forEach(function (tr) {
                    var txt = (tr.textContent || '').toLowerCase();
                    tr.style.display = (!q || txt.indexOf(q) !== -1) ? '' : 'none';
                });
            });
        }

        app.querySelectorAll('[data-export-csv]').forEach(function (btn) {
            btn.addEventListener('click', function () {
                var tblId = btn.getAttribute('data-export-csv');
                var fname = btn.getAttribute('data-csv-name') || 'report.csv';
                var tbl = document.getElementById(tblId);
                if (!tbl) return;

                var csv = [];
                tbl.querySelectorAll('tr').forEach(function (tr) {
                    if (tr.style.display === 'none') return;
                    var cols = [];
                    tr.querySelectorAll('th, td').forEach(function (cell) {
                        var text = (cell.textContent || '').replace(/\s+/g, ' ').trim();
                        cols.push('"' + text.replace(/"/g, '""') + '"');
                    });
                    if (cols.length) csv.push(cols.join(','));
                });

                var blob = new Blob([csv.join('\n')], { type: 'text/csv;charset=utf-8;' });
                var url = URL.createObjectURL(blob);
                var a = document.createElement('a');
                a.href = url;
                a.download = fname;
                document.body.appendChild(a);
                a.click();
                document.body.removeChild(a);
                URL.revokeObjectURL(url);
            });
        });
    })();
    </script>
    <?php
}