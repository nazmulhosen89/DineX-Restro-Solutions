<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Happy hour / offers.
 *  - Offer types: percent off, fixed amount off per item, buy X get Y free.
 *  - Days of the week, a time window (can cross midnight), optional date range.
 *  - Applies to all items, or to selected items / sizes.
 *  - The price is worked out on the server when the order is saved, so the browser cannot change it.
 *  - Among the offers that apply, the one giving the biggest discount is used.
 */

$qo_css_rel = 'assets/css/offers-settings-pro.css';
if ( defined( 'QRRS_PLUGIN_DIR' ) && defined( 'QRRS_PLUGIN_URL' ) && file_exists( QRRS_PLUGIN_DIR . $qo_css_rel ) ) {
    wp_enqueue_style(
        'qrrs-offers-settings-pro',
        QRRS_PLUGIN_URL . $qo_css_rel,
        [],
        filemtime( QRRS_PLUGIN_DIR . $qo_css_rel )
    );
}

function qrrs_offers_user_can() {
    return function_exists( 'qrrs_menu_allowed' ) && qrrs_menu_allowed( 'settings.offers' )
        && function_exists( 'qrrs_can' ) && qrrs_can( 'offers.manage' );
}

function qrrs_offer_day_names() {
    return [ 0 => 'Sun', 1 => 'Mon', 2 => 'Tue', 3 => 'Wed', 4 => 'Thu', 5 => 'Fri', 6 => 'Sat' ];
}

/**
 * Unit price after an offer, for a line of $qty units.
 */
function qrrs_offer_unit_price( $type, $amount, $get_qty, $unit, $qty = 1 ) {
    $unit = (float) $unit;
    $qty  = max( 1, (int) $qty );
    if ( 'buyget' === $type ) {
        return round( $unit, 2 );
    }
    if ( 'percent' === $type ) {
        return round( max( 0, $unit - $unit * ( (float) $amount / 100 ) ), 2 );
    }
    return round( max( 0, $unit - min( (float) $amount, $unit ) ), 2 );
}

/** Is this offer active at this moment (site time)? */
function qrrs_offer_is_active_now( $offer, $now_ts = null ) {
    $now_ts = $now_ts ?: time();
    $today  = wp_date( 'Y-m-d', $now_ts );
    if ( ! empty( $offer->date_from ) && $today < $offer->date_from ) return false;
    if ( ! empty( $offer->date_to ) && $today > $offer->date_to ) return false;

    $days_raw = array_filter( array_map( 'trim', explode( ',', (string) $offer->days ) ), 'strlen' );
    $days     = array_filter( array_map( 'intval', $days_raw ), fn( $d ) => $d >= 0 && $d <= 6 );
    if ( ! empty( $days ) && ! in_array( intval( wp_date( 'w', $now_ts ) ), $days, true ) ) return false;

    $now   = wp_date( 'H:i', $now_ts );
    $start = substr( (string) $offer->start_time, 0, 5 );
    $end   = substr( (string) $offer->end_time, 0, 5 );
    if ( '' === $start || '' === $end ) return true;
    if ( $start <= $end ) return $now >= $start && $now < $end;
    return $now >= $start || $now < $end;
}

/** Does this offer apply to the given item and variant/size IDs? */
function qrrs_offer_applies_to_line( $o, $item_id, $size_ids ) {
    $applies = ( 'all' === $o->scope );
    if ( ! $applies ) {
        $ids     = array_filter( array_map( 'intval', explode( ',', (string) $o->item_ids ) ) );
        $applies = in_array( intval( $item_id ), $ids, true );
    }
    if ( ! $applies ) return false;
    $vids = array_filter( array_map( 'intval', explode( ',', (string) $o->variant_ids ) ) );
    if ( empty( $vids ) ) return true;
    return count( array_intersect( $vids, (array) $size_ids ) ) > 0;
}

function qrrs_best_offer_for_item( $rid, $item_id, $base_price, $size_ids = [], $qty = 1 ) {
    global $wpdb;
    $base   = round( (float) $base_price, 2 );
    $offers = $wpdb->get_results( $wpdb->prepare(
        "SELECT * FROM {$wpdb->prefix}qrrs_offers WHERE restaurant_id = %d AND is_active = 1",
        intval( $rid )
    ) );
    $best      = null;
    $best_disc = 0.0;
    foreach ( $offers as $o ) {
        if ( ! qrrs_offer_applies_to_line( $o, $item_id, $size_ids ) || ! qrrs_offer_is_active_now( $o ) ) continue;
        $disc = $base - qrrs_offer_unit_price( $o->offer_type, $o->amount, $o->get_qty, $base, $qty );
        if ( $disc > $best_disc ) {
            $best_disc = $disc;
            $best      = [
                'type'    => $o->offer_type,
                'amount'  => (float) $o->amount,
                'get_qty' => (int) $o->get_qty,
                'name'    => $o->name,
            ];
        }
    }
    return $best;
}

function qrrs_variant_offers_for_item( $rid, $item_id ) {
    global $wpdb;
    $out    = [];
    $offers = $wpdb->get_results( $wpdb->prepare(
        "SELECT * FROM {$wpdb->prefix}qrrs_offers WHERE restaurant_id = %d AND is_active = 1 AND variant_ids <> ''",
        intval( $rid )
    ) );
    foreach ( $offers as $o ) {
        if ( ! qrrs_offer_is_active_now( $o ) ) continue;
        $ids = array_filter( array_map( 'intval', explode( ',', (string) $o->item_ids ) ) );
        if ( 'items' === $o->scope && ! in_array( intval( $item_id ), $ids, true ) ) continue;
        $out[] = [
            'ids'     => array_values( array_filter( array_map( 'intval', explode( ',', (string) $o->variant_ids ) ) ) ),
            'type'    => $o->offer_type,
            'amount'  => (float) $o->amount,
            'get_qty' => (int) $o->get_qty,
            'name'    => $o->name,
        ];
    }
    return $out;
}

function qrrs_offer_price_for_order_item( $order_id, $item_id, $base_price, $size_ids_csv = '', $qty = 1 ) {
    global $wpdb;
    $base = round( (float) $base_price, 2 );
    $rid  = (int) $wpdb->get_var( $wpdb->prepare( "SELECT restaurant_id FROM {$wpdb->prefix}qrrs_orders WHERE id = %d", intval( $order_id ) ) );
    if ( $rid <= 0 ) return $base;
    $size_ids = array_filter( array_map( 'intval', explode( ',', (string) $size_ids_csv ) ) );
    $best     = qrrs_best_offer_for_item( $rid, $item_id, $base, $size_ids, $qty );
    if ( ! $best ) return $base;
    return qrrs_offer_unit_price( $best['type'], $best['amount'], $best['get_qty'], $base, $qty );
}

add_action( 'admin_post_qrrs_offer_save', function () {
    if ( ! is_user_logged_in() || ! qrrs_offers_user_can() ) wp_die( 'Not allowed.' );
    global $wpdb;
    check_admin_referer( 'qrrs_offer_save' );
    if ( ! qrrs_offers_user_can() ) wp_die( 'Your role cannot change offers.' );

    $rid   = intval( qrrs_inventory_get_active_restaurant_id() );
    $name  = sanitize_text_field( wp_unslash( $_POST['name'] ?? '' ) );
    $type  = in_array( $_POST['offer_type'] ?? '', [ 'fixed', 'buyget' ], true ) ? $_POST['offer_type'] : 'percent';
    $gq    = max( 0, intval( $_POST['get_qty'] ?? 0 ) );
    $fitem = intval( $_POST['free_item_id'] ?? 0 );
    $amt   = round( (float) ( $_POST['amount'] ?? 0 ), 2 );
    $back  = add_query_arg( [ 'tab' => 'settings', 'set' => 'offers' ], home_url( '/restaurant-dashboard/' ) );

    if ( 'buyget' === $type && ( intval( $amt ) < 1 || $gq < 1 ) ) {
        wp_safe_redirect( add_query_arg( 'of_status', 'bad', $back ) );
        exit;
    }

    $days  = array_filter( array_map( 'intval', (array) ( $_POST['days'] ?? [] ) ), fn( $d ) => $d >= 0 && $d <= 6 );
    $start = preg_match( '/^\d{2}:\d{2}$/', $_POST['start_time'] ?? '' ) ? $_POST['start_time'] : '';
    $end   = preg_match( '/^\d{2}:\d{2}$/', $_POST['end_time'] ?? '' ) ? $_POST['end_time'] : '';
    $from  = preg_match( '/^\d{4}-\d{2}-\d{2}$/', $_POST['date_from'] ?? '' ) ? $_POST['date_from'] : null;
    $to    = preg_match( '/^\d{4}-\d{2}-\d{2}$/', $_POST['date_to'] ?? '' ) ? $_POST['date_to'] : null;
    $scope = ( ( $_POST['scope'] ?? '' ) === 'items' ) ? 'items' : 'all';
    $ids   = array_filter( array_map( 'intval', (array) ( $_POST['item_ids'] ?? [] ) ) );
    $vids  = array_filter( array_map( 'intval', (array) ( $_POST['variant_ids'] ?? [] ) ) );

    if ( '' === trim( $name ) || $amt <= 0 || ( 'percent' === $type && $amt > 100 ) ) {
        wp_safe_redirect( add_query_arg( 'of_status', 'bad', $back ) );
        exit;
    }
    if ( 'items' === $scope && empty( $ids ) ) {
        wp_safe_redirect( add_query_arg( 'of_status', 'no_items', $back ) );
        exit;
    }

    $wpdb->insert( $wpdb->prefix . 'qrrs_offers', [
        'restaurant_id' => $rid,
        'name'          => substr( $name, 0, 150 ),
        'offer_type'    => $type,
        'amount'        => $amt,
        'get_qty'       => $gq,
        'free_item_id'  => $fitem,
        'days'          => implode( ',', $days ),
        'start_time'    => $start ?: null,
        'end_time'      => $end ?: null,
        'date_from'     => $from,
        'date_to'       => $to,
        'scope'         => $scope,
        'item_ids'      => implode( ',', $ids ),
        'variant_ids'   => implode( ',', $vids ),
        'is_active'     => 1,
        'created_by'    => get_current_user_id(),
        'created_at'    => current_time( 'mysql' ),
    ] );

    if ( function_exists( 'qrrs_audit' ) ) {
        qrrs_audit( 'offer_added', 'offer', (int) $wpdb->insert_id, [ 'name' => $name, 'type' => $type, 'amount' => $amt ], $rid );
    }
    wp_safe_redirect( add_query_arg( 'of_status', 'saved', $back ) );
    exit;
} );

add_action( 'admin_post_qrrs_offer_delete', function () {
    if ( ! is_user_logged_in() || ! qrrs_offers_user_can() ) wp_die( 'Not allowed.' );
    global $wpdb;
    $id = intval( $_POST['offer_id'] ?? 0 );
    check_admin_referer( 'qrrs_offer_delete_' . $id );
    if ( ! qrrs_offers_user_can() ) wp_die( 'Your role cannot change offers.' );

    $rid = intval( qrrs_inventory_get_active_restaurant_id() );
    $row = $wpdb->get_row( $wpdb->prepare( "SELECT name FROM {$wpdb->prefix}qrrs_offers WHERE id = %d AND restaurant_id = %d", $id, $rid ) );
    if ( $row ) {
        $wpdb->delete( $wpdb->prefix . 'qrrs_offers', [ 'id' => $id ] );
        if ( function_exists( 'qrrs_audit' ) ) {
            qrrs_audit( 'offer_deleted', 'offer', $id, [ 'name' => $row->name ], $rid );
        }
    }
    wp_safe_redirect( add_query_arg( [ 'tab' => 'settings', 'set' => 'offers', 'of_status' => 'deleted' ], home_url( '/restaurant-dashboard/' ) ) );
    exit;
} );

function qrrs_offers_render( $rid ) {
    global $wpdb;
    $rid    = intval( $rid );
    $can_manage = qrrs_offers_user_can();
    $offers = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}qrrs_offers WHERE restaurant_id = %d ORDER BY id DESC", $rid ) );
    $offers = is_array( $offers ) ? $offers : [];
    $items  = $wpdb->get_results( $wpdb->prepare( "SELECT id, item_name, price FROM {$wpdb->prefix}qrrs_items WHERE restaurant_id = %d ORDER BY item_name", $rid ) );
    $items  = is_array( $items ) ? $items : [];
    $names  = qrrs_offer_day_names();

    if ( ! function_exists( 'qrrs_offer_status_key' ) ) {
        function qrrs_offer_status_key( $o ) {
            if ( ! intval( $o->is_active ) ) return 'paused';
            $today = wp_date( 'Y-m-d', time() );
            if ( ! empty( $o->date_to ) && $today > $o->date_to ) return 'expired';
            if ( ! empty( $o->date_from ) && $today < $o->date_from ) return 'sched';
            return qrrs_offer_is_active_now( $o ) ? 'live' : 'sched';
        }
        function qrrs_offer_status_label( $k ) {
            return [ 'live' => 'Running now', 'sched' => 'Scheduled', 'paused' => 'Paused', 'expired' => 'Expired' ][ $k ] ?? '';
        }
    }

    $counts   = [ 'all' => count( $offers ), 'live' => 0, 'sched' => 0, 'paused' => 0, 'expired' => 0 ];
    $best_pct = 0;
    foreach ( $offers as $o ) {
        $st = qrrs_offer_status_key( $o );
        $counts[ $st ]++;
        if ( 'live' === $st && 'percent' === $o->offer_type ) {
            $best_pct = max( $best_pct, (float) $o->amount );
        }
    }

    $res_name   = $wpdb->get_var( $wpdb->prepare( "SELECT restaurant_name FROM {$wpdb->prefix}qrrs_restaurants WHERE id = %d", $rid ) );
    $dhaka_time = wp_date( 'H:i', time() );
    $sample_it  = ! empty( $items ) ? $items[0] : (object) [ 'item_name' => 'Signature Dish', 'price' => 250 ];
    $sample_prc = isset( $sample_it->price ) && (float) $sample_it->price > 0 ? (float) $sample_it->price : 250;
    ?>

    <div class="qo-pro-wrap is-light-theme" id="qo-pro-app">
        <div class="qo-hero">
            <div>
                <h2>Offers</h2>
                <p>Happy hour, discounts and buy X get Y deals for <strong><?php echo esc_html( $res_name ? wp_unslash( $res_name ) : 'this outlet' ); ?></strong>. Dhaka time <span id="qo-dhaka-clock"><?php echo esc_html( $dhaka_time ); ?></span></p>
            </div>
            <?php if ( $can_manage ) : ?><button type="button" class="qo-hero-cta" id="qo-open-drawer">+ New offer</button><?php endif; ?>
        </div>

        <section class="qo-stats" aria-label="Summary">
            <div class="qo-stat"><b><?php echo intval( $counts['live'] ); ?></b><span>Running now</span></div>
            <div class="qo-stat"><b><?php echo intval( $counts['sched'] ); ?></b><span>Scheduled</span></div>
            <div class="qo-stat"><b><?php echo intval( $counts['paused'] ); ?></b><span>Paused</span></div>
            <div class="qo-stat"><b><?php echo $best_pct > 0 ? esc_html( rtrim( rtrim( (string) $best_pct, '0' ), '.' ) ) . '%' : '—'; ?></b><span>Biggest discount today</span></div>
        </section>

        <div class="qo-toolbar">
            <div class="qo-search-wrap">
                <input type="search" id="qo-search-input" placeholder="Search offer name or item">
            </div>
            <div class="qo-chips" role="tablist" aria-label="Filter offers">
                <button type="button" class="qo-chip-btn on" data-f="all" role="tab" aria-selected="true">All</button>
                <button type="button" class="qo-chip-btn" data-f="live" role="tab" aria-selected="false">Running now</button>
                <button type="button" class="qo-chip-btn" data-f="sched" role="tab" aria-selected="false">Scheduled</button>
                <button type="button" class="qo-chip-btn" data-f="paused" role="tab" aria-selected="false">Paused</button>
                <button type="button" class="qo-chip-btn" data-f="expired" role="tab" aria-selected="false">Expired</button>
            </div>
        </div>

        <main class="qo-grid" id="qo-offers-grid" aria-live="polite">
            <?php foreach ( $offers as $o ) :
                $st = qrrs_offer_status_key( $o );
                $dl = array_map( fn( $d ) => $names[ intval( $d ) ] ?? '', array_filter( explode( ',', (string) $o->days ), 'strlen' ) );
                if ( 'buyget' === $o->offer_type ) {
                    $badge_num = intval( $o->amount ) . '+' . intval( $o->get_qty );
                    $disc_txt  = 'Buy ' . intval( $o->amount ) . ', get ' . intval( $o->get_qty ) . ' free';
                    $type_lbl  = 'Buy X, get Y free';
                } elseif ( 'percent' === $o->offer_type ) {
                    $clean_amt = rtrim( rtrim( (string) $o->amount, '0' ), '.' );
                    $badge_num = $clean_amt . '%';
                    $disc_txt  = $clean_amt . '% off';
                    $type_lbl  = 'Percent off';
                } else {
                    $clean_amt = rtrim( rtrim( number_format( (float) $o->amount, 2, '.', '' ), '0' ), '.' );
                    $badge_num = '৳' . $clean_amt;
                    $disc_txt  = '৳' . $clean_amt . ' off each';
                    $type_lbl  = 'Fixed amount';
                }
                $item_ids_arr = array_filter( explode( ',', (string) $o->item_ids ) );
                $scope_txt    = 'all' === $o->scope ? 'All items' : count( $item_ids_arr ) . ' item(s)';
                $time_txt     = ( $o->start_time && $o->end_time ) ? substr( $o->start_time, 0, 5 ) . ' – ' . substr( $o->end_time, 0, 5 ) : 'All day';
                ?>
                <article class="qo-card <?php echo 'live' === $st ? 'is-live' : ''; ?> <?php echo 'paused' === $st ? 'is-paused' : ''; ?>"
                         data-status="<?php echo esc_attr( $st ); ?>"
                         data-search="<?php echo esc_attr( mb_strtolower( $o->name . ' ' . $type_lbl . ' ' . $scope_txt ) ); ?>">
                    <div class="qo-card-top">
                        <div style="min-width:0;">
                            <h3><?php echo esc_html( $o->name ); ?></h3>
                            <small><?php echo esc_html( $type_lbl . ' · ' . $scope_txt ); ?></small>
                        </div>
                        <div class="qo-disc"><?php echo esc_html( $badge_num ); ?></div>
                    </div>

                    <div class="qo-tags">
                        <span class="qo-tag"><b><?php echo esc_html( $disc_txt ); ?></b></span>
                        <span class="qo-tag">📅 <?php echo $dl ? esc_html( implode( ' ', $dl ) ) : 'Every day'; ?></span>
                        <span class="qo-tag">🕒 <?php echo esc_html( $time_txt ); ?></span>
                        <?php if ( ! empty( $o->date_from ) || ! empty( $o->date_to ) ) : ?>
                            <span class="qo-tag">🗓 <?php echo esc_html( ( $o->date_from ?: '…' ) . ' → ' . ( $o->date_to ?: 'open' ) ); ?></span>
                        <?php endif; ?>
                    </div>

                    <div class="qo-card-actions">
                        <span class="qo-pill <?php echo esc_attr( $st ); ?>"><?php echo esc_html( qrrs_offer_status_label( $st ) ); ?></span>

                        <?php if ( $can_manage ) : ?><form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-qo-remove style="margin:0 0 0 auto;">
                            <input type="hidden" name="action" value="qrrs_offer_delete">
                            <input type="hidden" name="offer_id" value="<?php echo intval( $o->id ); ?>">
                            <?php wp_nonce_field( 'qrrs_offer_delete_' . intval( $o->id ) ); ?>
                            <button type="submit" class="qo-btn sm danger">Remove</button>
                        </form><?php endif; ?>
                    </div>

                    <?php if ( $can_manage ) : ?>
                    <div class="qo-inline-confirm" data-confirm-for="<?php echo intval( $o->id ); ?>">
                        <span style="flex:1; font-size:12.5px; color:var(--qo-muted);">Remove <strong><?php echo esc_html( $o->name ); ?></strong>?</span>
                        <button type="button" class="qo-btn sm ghost qo-confirm-keep">Keep</button>
                        <button type="button" class="qo-btn sm danger qo-confirm-yes">Confirm remove</button>
                    </div>
                    <?php endif; ?>
                </article>
            <?php endforeach; ?>

            <?php if ( empty( $offers ) ) : ?>
                <div class="qo-empty">No offers yet. Press <strong>+ New offer</strong> to create the first one.</div>
            <?php endif; ?>
            <div class="qo-empty" id="qo-no-match" hidden>No offers match this search or filter.</div>
        </main>

        <?php if ( $can_manage ) : ?>
        <!-- Scrim & Slide-in Drawer -->
        <div class="qo-scrim" id="qo-scrim"></div>
        <aside class="qo-drawer" id="qo-drawer" role="dialog" aria-modal="true" aria-labelledby="qo-drawer-title">
            <div class="qo-drawer-head">
                <h3 id="qo-drawer-title">New offer</h3>
                <button type="button" class="qo-close-x" id="qo-close-drawer" aria-label="Close">×</button>
            </div>

            <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" id="qo-offer-form" class="qo-drawer-body" novalidate>
                <input type="hidden" name="action" value="qrrs_offer_save">
                <?php wp_nonce_field( 'qrrs_offer_save' ); ?>

                <div>
                    <div class="qo-steps" id="qo-steps"><div></div><div></div><div></div><div></div></div>
                    <div class="qo-step-label" id="qo-step-label">Step 1 of 4 · Name and type</div>
                </div>

                <!-- Step 1 -->
                <div class="qo-section" data-step="1">
                    <h4>Name and type</h4>
                    <div class="qo-field" data-field="name">
                        <label for="qo_f_name">Offer name *</label>
                        <input id="qo_f_name" name="name" type="text" maxlength="150" placeholder="e.g. Kabab &amp; Naan Deal" required>
                        <span class="qo-err">Give the offer a name.</span>
                    </div>

                    <div class="qo-types" id="qo-types-group">
                        <label class="qo-type on" data-type="percent">
                            <input type="radio" name="offer_type" value="percent" checked style="display:none;">
                            <div class="ico">％</div>
                            <b>Percent off</b>
                            <span>e.g. 10% off</span>
                        </label>
                        <label class="qo-type" data-type="fixed">
                            <input type="radio" name="offer_type" value="fixed" style="display:none;">
                            <div class="ico">৳</div>
                            <b>Fixed amount</b>
                            <span>e.g. ৳20 off each</span>
                        </label>
                        <label class="qo-type" data-type="buyget">
                            <input type="radio" name="offer_type" value="buyget" style="display:none;">
                            <div class="ico">🎁</div>
                            <b>Buy X, get Y free</b>
                            <span>e.g. buy 2, get 1</span>
                        </label>
                    </div>

                    <div id="qo-amount-box" style="margin-top:12px;">
                        <label for="qo_f_amt" id="qo-amt-label" style="font-size:13px; font-weight:600;">Discount (%)</label>
                        <div class="qo-amount-big" style="margin-top:6px;">
                            <input id="qo_f_amt" name="amount" type="number" min="0.01" step="0.01" placeholder="10">
                            <span id="qo-amt-unit">%</span>
                        </div>
                        <div class="qo-field" data-field="amt" style="margin-top:6px;">
                            <span class="qo-err">Enter an amount above 0 (percent up to 100).</span>
                        </div>
                    </div>

                    <div class="qo-bg-panel" id="qo-buy-box" hidden>
                        <div class="qo-row2">
                            <div class="qo-field" data-field="x">
                                <label for="qo_f_x">Buy (X)</label>
                                <input id="qo_f_x" name="amount" type="number" min="1" step="1" placeholder="2" disabled>
                                <span class="qo-err">At least 1.</span>
                            </div>
                            <div class="qo-field" data-field="y">
                                <label for="qo_f_y">Get free (Y)</label>
                                <input id="qo_f_y" name="get_qty" type="number" min="1" step="1" placeholder="1" disabled>
                                <span class="qo-err">At least 1.</span>
                            </div>
                        </div>
                        <div class="qo-field">
                            <label for="qo_f_free">Free item</label>
                            <select id="qo_f_free" name="free_item_id" disabled>
                                <option value="0">Same item as the purchase</option>
                                <?php foreach ( $items as $it ) : ?>
                                    <option value="<?php echo intval( $it->id ); ?>"><?php echo esc_html( $it->item_name ); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="qo-bg-visual" id="qo-bg-visual" aria-hidden="true"></div>
                        <div class="qo-hint" id="qo-buy-hint">Enter X and Y to see the rule.</div>
                    </div>
                </div>

                <!-- Step 2 -->
                <div class="qo-section" data-step="2">
                    <h4>Which items</h4>
                    <div class="qo-scope" id="qo-scope-group">
                        <label class="on" data-scope="all">
                            <input type="radio" name="scope" value="all" checked style="display:none;">
                            <b>All items</b>
                            <span>Every item on the menu</span>
                        </label>
                        <label data-scope="items">
                            <input type="radio" name="scope" value="items" style="display:none;">
                            <b>Selected items</b>
                            <span>Pick items and sizes</span>
                        </label>
                    </div>

                    <div class="qo-items-box" id="qo-items-box">
                        <div class="qo-field" style="margin-top:12px;">
                            <input id="qo-item-search" type="search" placeholder="Search items...">
                        </div>
                        <div class="qo-item-list" id="qo-item-list">
                            <?php foreach ( $items as $it ) :
                                $vals = [];
                                if ( function_exists( 'qrrs_option_groups_for_item' ) ) {
                                    foreach ( qrrs_option_groups_for_item( $rid, intval( $it->id ) ) as $g ) {
                                        if ( 'size' !== $g->group_type ) continue;
                                        foreach ( (array) $g->values as $v ) $vals[] = $v;
                                    }
                                }
                                ?>
                                <div class="qo-item-entry" data-name="<?php echo esc_attr( mb_strtolower( $it->item_name ) ); ?>" style="display:contents;">
                                    <label class="qo-pick" data-item="<?php echo intval( $it->id ); ?>">
                                        <input type="checkbox" name="item_ids[]" value="<?php echo intval( $it->id ); ?>" style="display:none;">
                                        <span class="qo-dot" aria-hidden="true"></span>
                                        <span><?php echo esc_html( $it->item_name ); ?></span>
                                    </label>
                                    <?php if ( ! empty( $vals ) ) : ?>
                                        <div class="qo-sizes" data-sizes-for="<?php echo intval( $it->id ); ?>">
                                            <small>Only these sizes (none = whole item)</small>
                                            <?php foreach ( $vals as $v ) : ?>
                                                <label class="qo-pick size" data-size="<?php echo intval( $v->id ); ?>">
                                                    <input type="checkbox" name="variant_ids[]" value="<?php echo intval( $v->id ); ?>" style="display:none;">
                                                    <span><?php echo esc_html( $v->value_name ); ?></span>
                                                </label>
                                            <?php endforeach; ?>
                                        </div>
                                    <?php endif; ?>
                                </div>
                            <?php endforeach; ?>
                            <?php if ( empty( $items ) ) : ?>
                                <div class="qo-hint">No items yet.</div>
                            <?php endif; ?>
                        </div>
                        <div class="qo-count-line" id="qo-count-line"></div>
                    </div>
                </div>

                <!-- Step 3 -->
                <div class="qo-section" data-step="3">
                    <h4>When</h4>
                    <label style="font-size:13px; font-weight:600;">Days</label>
                    <div class="qo-days" id="qo-days-group" style="margin-top:8px;">
                        <?php foreach ( $names as $d => $label ) : ?>
                            <label class="qo-day" data-day="<?php echo intval( $d ); ?>">
                                <input type="checkbox" name="days[]" value="<?php echo intval( $d ); ?>" style="display:none;">
                                <span><?php echo esc_html( $label ); ?></span>
                            </label>
                        <?php endforeach; ?>
                    </div>
                    <div class="qo-hint">No day selected means every day.</div>

                    <div class="qo-row2" style="margin-top:12px;">
                        <div class="qo-field">
                            <label for="qo_f_from">From time</label>
                            <input id="qo_f_from" name="start_time" type="time">
                        </div>
                        <div class="qo-field">
                            <label for="qo_f_to">To time</label>
                            <input id="qo_f_to" name="end_time" type="time">
                        </div>
                    </div>
                    <div class="qo-window-note" id="qo-window-note"></div>

                    <div class="qo-row2">
                        <div class="qo-field" data-field="dates">
                            <label for="qo_f_df">From date</label>
                            <input id="qo_f_df" name="date_from" type="date">
                        </div>
                        <div class="qo-field">
                            <label for="qo_f_dt">To date</label>
                            <input id="qo_f_dt" name="date_to" type="date">
                            <span class="qo-err">The end date must be after the start date.</span>
                        </div>
                    </div>
                    <div class="qo-hint">Empty dates mean no date limit.</div>
                </div>

                <!-- Step 4 -->
                <div class="qo-section" data-step="4">
                    <h4>Preview</h4>
                    <div class="qo-preview">
                        <div class="label">Customer menu</div>
                        <div class="qo-menu-item">
                            <div class="qo-menu-thumb">🍽</div>
                            <div style="flex:1; min-width:0;">
                                <div class="nm" id="qo-pv-name"><?php echo esc_html( wp_unslash( $sample_it->item_name ) ); ?></div>
                                <div class="pr">
                                    <s id="qo-pv-old">৳<?php echo esc_html( number_format( $sample_prc, 0 ) ); ?></s>
                                    <span class="now" id="qo-pv-new">৳<?php echo esc_html( number_format( $sample_prc, 0 ) ); ?></span>
                                </div>
                                <div id="qo-pv-badge"></div>
                            </div>
                        </div>
                        <div class="qo-hint">Shows one sample item. Prices are worked out on the server when the order is saved.</div>
                    </div>
                    <div class="qo-summary" id="qo-summary-box" style="margin-top:12px;"></div>
                </div>
            </form>

            <div class="qo-drawer-foot">
                <span class="qo-sum-line" id="qo-foot-note">Step 1 of 4</span>
                <button type="button" class="qo-btn ghost" id="qo-back-btn">Back</button>
                <button type="button" class="qo-btn primary" id="qo-next-btn">Next</button>
                <button type="submit" form="qo-offer-form" class="qo-btn primary" id="qo-submit-btn" style="display:none;">Save offer</button>
            </div>
        </aside>
        <?php endif; ?>
    </div>

    <?php if ( $can_manage ) : ?><script>
    jQuery(function($){
        var DAY = ["Sun", "Mon", "Tue", "Wed", "Thu", "Fri", "Sat"];
        var TYPE_NAME = { percent: "Percent off", fixed: "Fixed amount", buyget: "Buy X, get Y free" };
        var sampleBasePrice = <?php echo json_encode( (float) $sample_prc ); ?>;
        var sampleItemName = <?php echo json_encode( wp_unslash( $sample_it->item_name ) ); ?>;
        var step = 1;
        var filter = "all";

        function parseRgbBrightness(colorStr) {
            if (!colorStr || colorStr === "transparent" || colorStr === "rgba(0, 0, 0, 0)") return null;
            var m = colorStr.match(/rgba?\((\d+),\s*(\d+),\s*(\d+)(?:,\s*([0-9.]+))?\)/i);
            if (!m) return null;
            if (m[4] !== undefined && parseFloat(m[4]) === 0) return null;
            return (parseInt(m[1], 10) * 299 + parseInt(m[2], 10) * 587 + parseInt(m[3], 10) * 114) / 1000;
        }

        function detectDarkMode() {
            var app = document.getElementById("qo-pro-app");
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

        function syncQoTheme() {
            var dark = detectDarkMode();
            $("#qo-pro-app").toggleClass("is-dark-theme", dark).toggleClass("is-light-theme", !dark);
        }

        syncQoTheme();
        $(window).on("load", syncQoTheme);
        $(document).on("click", function(){ setTimeout(syncQoTheme, 60); });

        function currentType() {
            return $("#qo-offer-form input[name='offer_type']:checked").val() || "percent";
        }
        function currentScope() {
            return $("#qo-offer-form input[name='scope']:checked").val() || "all";
        }

        function updateBuyVisual() {
            var x = parseInt($("#qo_f_x").val(), 10) || 0;
            var y = parseInt($("#qo_f_y").val(), 10) || 0;
            var $vis = $("#qo-bg-visual");
            if (x > 0 && y > 0) {
                var cells = "";
                for (var i = 0; i < x; i++) cells += "<i></i>";
                for (var j = 0; j < y; j++) cells += "<i class='free'></i>";
                $vis.html(cells);
                var freeLbl = $("#qo_f_free").val() === "0" ? "the same item" : $("#qo_f_free option:selected").text();
                $("#qo-buy-hint").text("Buy " + x + ", get " + y + " free (" + freeLbl + "). Example: buy " + (x + y) + ", pay for " + x + ".");
            } else {
                $vis.html("");
                $("#qo-buy-hint").text("Enter X and Y to see the rule.");
            }
        }

        function updateWindowNote() {
            var from = $("#qo_f_from").val();
            var to = $("#qo_f_to").val();
            if (from && to && from > to) {
                $("#qo-window-note").text("Runs overnight, from " + from + " until " + to + " the next day.").addClass("show");
            } else {
                $("#qo-window-note").removeClass("show");
            }
        }

        function renderPreview() {
            var t = currentType();
            var sc = currentScope();
            var name = ($("#qo_f_name").val() || "").trim();
            var pickedItems = $("#qo-offer-form input[name='item_ids[]']:checked").map(function(){
                return $(this).closest(".qo-pick").find("span").not(".qo-dot").text().trim();
            }).get();

            var pvItemName = (sc === "items" && pickedItems.length) ? pickedItems[0] : sampleItemName;
            var newPrice = sampleBasePrice;
            var badge = "";

            if (t === "percent") {
                var pct = parseFloat($("#qo_f_amt").val()) || 0;
                if (pct > 0) {
                    newPrice = Math.max(0, sampleBasePrice - (sampleBasePrice * pct / 100));
                    badge = pct + "% off";
                }
            } else if (t === "fixed") {
                var fix = parseFloat($("#qo_f_amt").val()) || 0;
                if (fix > 0) {
                    newPrice = Math.max(0, sampleBasePrice - Math.min(fix, sampleBasePrice));
                    badge = "৳" + fix + " off";
                }
            } else if (t === "buyget") {
                var bx = parseInt($("#qo_f_x").val(), 10) || 0;
                var by = parseInt($("#qo_f_y").val(), 10) || 0;
                if (bx > 0 && by > 0) {
                    badge = "Buy " + bx + " get " + by + " free";
                }
            }

            $("#qo-pv-name").text(pvItemName);
            $("#qo-pv-old").text("৳" + Math.round(sampleBasePrice)).toggle(Boolean(badge && t !== "buyget"));
            $("#qo-pv-new").text("৳" + Math.round(newPrice)).toggle(t !== "buyget");
            $("#qo-pv-badge").html(badge ? "<span class='qo-badge-offer'>" + $("<div>").text(badge).html() + "</span>" : "");

            var days = $("#qo-offer-form input[name='days[]']:checked").map(function(){
                return DAY[parseInt($(this).val(), 10)] || "";
            }).get().filter(Boolean);
            var timeStr = ($("#qo_f_from").val() && $("#qo_f_to").val()) ? ($("#qo_f_from").val() + " – " + $("#qo_f_to").val()) : "all day";
            var scopeStr = sc === "all" ? "all items" : (pickedItems.length ? pickedItems.join(", ") : "selected items");
            $("#qo-summary-box").text((name || "Untitled offer") + ": " + TYPE_NAME[t] + " on " + scopeStr + ", " + (days.length ? days.join(" ") : "every day") + ", " + timeStr + ".");
        }

        function refreshFormState() {
            var t = currentType();
            var isBuy = (t === "buyget");

            $("#qo-types-group .qo-type").each(function(){
                $(this).toggleClass("on", $(this).attr("data-type") === t);
            });
            $("#qo-amt-label").text(t === "fixed" ? "Discount per item (৳)" : "Discount (%)");
            $("#qo-amt-unit").text(t === "fixed" ? "৳" : "%");
            $("#qo-amount-box").toggle(!isBuy);
            $("#qo_f_amt").prop("disabled", isBuy);
            $("#qo-buy-box").prop("hidden", !isBuy);
            $("#qo_f_x, #qo_f_y, #qo_f_free").prop("disabled", !isBuy);

            var sc = currentScope();
            $("#qo-scope-group label").each(function(){
                $(this).toggleClass("on", $(this).attr("data-scope") === sc);
            });
            $("#qo-items-box").toggleClass("show", sc === "items");

            var pickedCount = $("#qo-offer-form input[name='item_ids[]']:checked").length;
            $("#qo-count-line").text(sc === "items" ? (pickedCount ? pickedCount + " item(s) selected" : "Tick the items this offer applies to") : "");

            $("#qo-item-list .qo-item-entry").each(function(){
                var $entry = $(this);
                var $itemCb = $entry.find("input[name='item_ids[]']");
                var isChecked = $itemCb.is(":checked");
                $entry.find(".qo-pick[data-item]").toggleClass("on", isChecked);
                $entry.find(".qo-sizes").toggleClass("show", isChecked);
            });

            $("#qo-item-list .qo-pick.size").each(function(){
                $(this).toggleClass("on", $(this).find("input[name='variant_ids[]']").is(":checked"));
            });

            $("#qo-days-group .qo-day").each(function(){
                $(this).toggleClass("on", $(this).find("input[name='days[]']").is(":checked"));
            });

            updateBuyVisual();
            updateWindowNote();
            renderPreview();
        }

        function setStep(s) {
            step = s;
            var labels = ["Name and type", "Which items", "When", "Preview and save"];
            $("#qo-step-label").text("Step " + step + " of 4 · " + labels[step - 1]);
            $("#qo-foot-note").text("Step " + step + " of 4");
            $("#qo-steps div").each(function(idx){
                $(this).toggleClass("done", idx < step);
            });
            $("#qo-offer-form .qo-section[data-step]").each(function(){
                var active = parseInt($(this).attr("data-step"), 10) === step;
                $(this).css("display", active ? "flex" : "none").css("flex-direction", "column");
            });
            $("#qo-back-btn").css("visibility", step === 1 ? "hidden" : "visible");
            $("#qo-next-btn").toggle(step < 4);
            $("#qo-submit-btn").toggle(step === 4);
            if (step === 4) renderPreview();
        }

        function validateStep(s) {
            var ok = true;
            function markInvalid(key, bad) {
                var $f = $("#qo-offer-form [data-field='" + key + "']");
                $f.toggleClass("invalid", bad);
                if (bad) ok = false;
            }
            if (s === 1) {
                markInvalid("name", !($("#qo_f_name").val() || "").trim());
                if (currentType() !== "buyget") {
                    var a = parseFloat($("#qo_f_amt").val());
                    var max = currentType() === "percent" ? 100 : Infinity;
                    markInvalid("amt", isNaN(a) || a <= 0 || a > max);
                } else {
                    markInvalid("x", !(parseInt($("#qo_f_x").val(), 10) >= 1));
                    markInvalid("y", !(parseInt($("#qo_f_y").val(), 10) >= 1));
                }
            }
            if (s === 2 && currentScope() === "items" && $("#qo-offer-form input[name='item_ids[]']:checked").length < 1) {
                ok = false;
                alert("Pick at least one item.");
            }
            if (s === 3) {
                var df = $("#qo_f_df").val();
                var dt = $("#qo_f_dt").val();
                markInvalid("dates", Boolean(df && dt && dt < df));
            }
            return ok;
        }

        function openDrawer() {
            $("#qo-scrim").addClass("show");
            $("#qo-drawer").addClass("open");
            refreshFormState();
            setStep(1);
            setTimeout(function(){ $("#qo_f_name").trigger("focus"); }, 120);
        }

        function closeDrawer() {
            $("#qo-drawer").removeClass("open");
            $("#qo-scrim").removeClass("show");
        }

        $("#qo-open-drawer").on("click", openDrawer);
        $("#qo-close-drawer, #qo-scrim").on("click", closeDrawer);
        $(document).on("keydown", function(e){
            if (e.key === "Escape" && $("#qo-drawer").hasClass("open")) closeDrawer();
        });

        $("#qo-next-btn").on("click", function(){
            if (!validateStep(step)) return;
            if (step < 4) setStep(step + 1);
        });
        $("#qo-back-btn").on("click", function(){
            if (step > 1) setStep(step - 1);
        });

        $(document).on("change", "#qo-offer-form input, #qo-offer-form select", refreshFormState);
        $(document).on("input", "#qo-offer-form input", function(){
            updateBuyVisual();
            updateWindowNote();
            renderPreview();
        });

        $("#qo-item-search").on("input", function(){
            var q = ($(this).val() || "").trim().toLowerCase();
            $("#qo-item-list .qo-item-entry").each(function(){
                var nm = $(this).attr("data-name") || "";
                var show = !q || nm.indexOf(q) !== -1;
                $(this).find(".qo-pick[data-item], .qo-sizes").toggle(show);
            });
        });

        function applyListFilter() {
            var q = ($("#qo-search-input").val() || "").trim().toLowerCase();
            var shown = 0;
            $("#qo-offers-grid .qo-card").each(function(){
                var st = $(this).attr("data-status") || "";
                var sr = $(this).attr("data-search") || "";
                var okF = (filter === "all" || st === filter);
                var okQ = (!q || sr.indexOf(q) !== -1);
                var show = okF && okQ;
                $(this).toggle(show);
                if (show) shown++;
            });
            $("#qo-no-match").prop("hidden", shown !== 0 || $("#qo-offers-grid .qo-card").length === 0);
        }

        $("#qo-search-input").on("input", applyListFilter);
        $(".qo-chip-btn").on("click", function(){
            filter = $(this).attr("data-f") || "all";
            $(".qo-chip-btn").removeClass("on").attr("aria-selected", "false");
            $(this).addClass("on").attr("aria-selected", "true");
            applyListFilter();
        });

        var pendingDeleteForm = null;
        $(document).on("submit", "form[data-qo-remove]", function(e){
            e.preventDefault();
            pendingDeleteForm = this;
            var $form = $(this);
            var $card = $form.closest(".qo-card");
            $form.closest(".qo-card-actions").hide();
            $card.find(".qo-inline-confirm").addClass("show");
        });

        $(document).on("click", ".qo-confirm-keep", function(){
            var $card = $(this).closest(".qo-card");
            $card.find(".qo-inline-confirm").removeClass("show");
            $card.find(".qo-card-actions").show();
            pendingDeleteForm = null;
        });

        $(document).on("click", ".qo-confirm-yes", function(){
            if (pendingDeleteForm) {
                var f = pendingDeleteForm;
                pendingDeleteForm = null;
                f.submit();
            }
        });
    });
    </script>
    <?php endif; ?>
    <?php
}

function qrrs_buyget_for_item( $rid, $item_id, $size_ids = [] ) {
    global $wpdb;
    $offers = $wpdb->get_results( $wpdb->prepare(
        "SELECT * FROM {$wpdb->prefix}qrrs_offers WHERE restaurant_id = %d AND is_active = 1 AND offer_type = 'buyget' ORDER BY id DESC",
        intval( $rid )
    ) );
    foreach ( $offers as $o ) {
        if ( ! qrrs_offer_applies_to_line( $o, $item_id, $size_ids ) || ! qrrs_offer_is_active_now( $o ) ) continue;
        $fid   = intval( $o->free_item_id ) > 0 ? intval( $o->free_item_id ) : intval( $item_id );
        $fname = $wpdb->get_var( $wpdb->prepare( "SELECT item_name FROM {$wpdb->prefix}qrrs_items WHERE id = %d", $fid ) );
        if ( ! $fname ) continue;
        return [
            'name'         => $o->name,
            'amount'       => (int) $o->amount,
            'get_qty'      => (int) $o->get_qty,
            'free_item_id' => $fid,
            'free_name'    => $fname,
        ];
    }
    return null;
}

function qrrs_offer_names_for_item( $rid, $item_id ) {
    global $wpdb;
    $names  = [];
    $offers = $wpdb->get_results( $wpdb->prepare(
        "SELECT * FROM {$wpdb->prefix}qrrs_offers WHERE restaurant_id = %d AND is_active = 1 AND (variant_ids IS NULL OR variant_ids = '') ORDER BY id",
        intval( $rid )
    ) );
    foreach ( $offers as $o ) {
        if ( ! qrrs_offer_applies_to_line( $o, $item_id, [] ) || ! qrrs_offer_is_active_now( $o ) ) continue;
        $names[] = $o->name;
    }
    return array_values( array_unique( $names ) );
}
