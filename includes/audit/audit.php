<?php
if ( ! defined( 'ABSPATH' ) ) exit;

function qrrs_audit( $action, $entity = '', $entity_id = 0, $details = [], $restaurant_id = 0 ) {
    global $wpdb;
    $uid  = get_current_user_id();
    $user = $uid ? wp_get_current_user() : null;
    $wpdb->insert( $wpdb->prefix . 'qrrs_audit_log', [
        'restaurant_id' => intval( $restaurant_id ),
        'user_id'       => $uid,
        'user_name'     => $user ? ( $user->display_name ?: $user->user_login ) : 'system',
        'action'        => substr( (string) $action, 0, 60 ),
        'entity'        => substr( (string) $entity, 0, 40 ),
        'entity_id'     => intval( $entity_id ),
        'details'       => wp_json_encode( $details ),
        'ip'            => substr( (string) ( $_SERVER['REMOTE_ADDR'] ?? '' ), 0, 45 ),
        'created_at'    => current_time( 'mysql' ),
    ] );
}

add_action( 'qrrs_order_status_changed', function ( $order_id, $status ) {
    global $wpdb;
    $o   = $wpdb->get_row( $wpdb->prepare( "SELECT restaurant_id, table_name, grand_total FROM {$wpdb->prefix}qrrs_orders WHERE id = %d", intval( $order_id ) ) );
    $rid = $o ? intval( $o->restaurant_id ) : 0;
    qrrs_audit( 'cancelled' === $status ? 'order_cancelled' : 'order_status_changed', 'order', $order_id, [ 'status' => $status, 'table' => $o->table_name ?? '', 'total' => $o->grand_total ?? '' ], $rid );
}, 20, 2 );

function qrrs_audit_action_label( $action ) {
    $map = [
        'order_status_changed'  => 'Order status changed',
        'order_cancelled'       => 'Order cancelled',
        'item_price_changed'    => 'Item price changed',
        'staff_added'           => 'Staff added',
        'staff_updated'         => 'Staff updated',
        'staff_removed'         => 'Staff removed',
        'crm_customer_deleted'  => 'Customer deleted',
        'room_deleted'          => 'Room deleted',
        'online_settings_saved' => 'Online settings saved',
        'backup_downloaded'     => 'Backup downloaded',
        'restore_run'           => 'Restore run',
    ];
    return $map[ $action ] ?? $action;
}

/** Audit page with dynamic pagination & per-page selection */
function qrrs_audit_render( $restaurant_id ) {
    global $wpdb;
    if ( ( ! function_exists( 'qrrs_menu_allowed' ) || ! qrrs_menu_allowed( 'audit' ) )
        || ( function_exists( 'qrrs_user_can_use_restaurant' ) && ! qrrs_user_can_use_restaurant( $restaurant_id ) ) ) {
        echo '<div class="qrrs-aud-page"><div class="qrrs-aud-card qrrs-aud-empty-cell"><div class="qrrs-aud-empty-title">Restricted Access</div><p class="qrrs-aud-subtitle">Your role does not have audit log access.</p></div></div>';
        return;
    }

    $rid      = intval( $restaurant_id );
    $from     = sanitize_text_field( wp_unslash( $_GET['aud_from'] ?? '' ) );
    $to       = sanitize_text_field( wp_unslash( $_GET['aud_to'] ?? '' ) );
    $action   = sanitize_key( wp_unslash( $_GET['aud_action'] ?? '' ) );
    $per_page = sanitize_text_field( wp_unslash( $_GET['aud_per_page'] ?? '25' ) );
    $paged    = max( 1, intval( $_GET['aud_page'] ?? 1 ) );

    $where = [ $wpdb->prepare( 'restaurant_id = %d', $rid ) ];
    if ( preg_match( '/^\d{4}-\d{2}-\d{2}$/', $from ) ) $where[] = $wpdb->prepare( 'created_at >= %s', $from . ' 00:00:00' );
    if ( preg_match( '/^\d{4}-\d{2}-\d{2}$/', $to ) )   $where[] = $wpdb->prepare( 'created_at <= %s', $to . ' 23:59:59' );
    if ( $action )                                       $where[] = $wpdb->prepare( 'action = %s', $action );

    $where_sql  = implode( ' AND ', $where );
    $total_rows = intval( $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}qrrs_audit_log WHERE {$where_sql}" ) );

    if ( 'all' === $per_page ) {
        $limit_sql   = '';
        $total_pages = 1;
    } else {
        $limit_num = intval( $per_page );
        if ( ! in_array( $limit_num, [ 25, 50, 100, 150 ], true ) ) {
            $limit_num = 25;
            $per_page  = '25';
        }
        $offset      = ( $paged - 1 ) * $limit_num;
        $limit_sql   = $wpdb->prepare( ' LIMIT %d OFFSET %d', $limit_num, $offset );
        $total_pages = max( 1, (int) ceil( $total_rows / $limit_num ) );
    }

    $rows    = $wpdb->get_results( "SELECT * FROM {$wpdb->prefix}qrrs_audit_log WHERE {$where_sql} ORDER BY id DESC {$limit_sql}" );
    $actions = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT action FROM {$wpdb->prefix}qrrs_audit_log WHERE restaurant_id = %d", $rid ) );

    $base_params = [
        'tab'          => 'audit',
        'aud_from'     => $from,
        'aud_to'       => $to,
        'aud_action'   => $action,
        'aud_per_page' => $per_page,
    ];
    $base      = add_query_arg( $base_params, home_url( '/restaurant-dashboard/' ) );
    $reset_url = add_query_arg( [ 'tab' => 'audit' ], home_url( '/restaurant-dashboard/' ) );
    ?>
    <div class="qrrs-aud-page">
        <div class="qrrs-aud-card">
            <div class="qrrs-aud-header">
                <div class="qrrs-aud-title-group">
                    <h3 class="qrrs-aud-title">
                        <span class="qrrs-aud-title-badge">
                            <span class="material-icons-outlined qrrs-aud-title-icon">verified_user</span>
                        </span>
                        <span>Audit Log</span>
                    </h3>
                    <p class="qrrs-aud-subtitle">Track security actions, user activities, and system changes.</p>
                </div>

                <span class="qrrs-aud-count-pill">Total Records: <?php echo intval( $total_rows ); ?></span>
            </div>

            <form method="get" class="qrrs-aud-filter-box">
                <input type="hidden" name="tab" value="audit">
                <input type="hidden" name="aud_page" value="1">

                <div class="qrrs-aud-filter-grid">
                    <div class="qrrs-aud-field">
                        <label class="qrrs-aud-label" for="qrrs_aud_from">From Date</label>
                        <input id="qrrs_aud_from" type="date" name="aud_from" value="<?php echo esc_attr( $from ); ?>" class="qrrs-aud-input">
                    </div>

                    <div class="qrrs-aud-field">
                        <label class="qrrs-aud-label" for="qrrs_aud_to">To Date</label>
                        <input id="qrrs_aud_to" type="date" name="aud_to" value="<?php echo esc_attr( $to ); ?>" class="qrrs-aud-input">
                    </div>

                    <div class="qrrs-aud-field">
                        <label class="qrrs-aud-label" for="qrrs_aud_action">Action Type</label>
                        <select id="qrrs_aud_action" name="aud_action" class="qrrs-aud-select">
                            <option value="">All Actions</option>
                            <?php foreach ( $actions as $a ) : ?>
                                <option value="<?php echo esc_attr( $a ); ?>" <?php selected( $action, $a ); ?>>
                                    <?php echo esc_html( qrrs_audit_action_label( $a ) ); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="qrrs-aud-field">
                        <label class="qrrs-aud-label" for="qrrs_aud_per_page">Rows per page</label>
                        <select id="qrrs_aud_per_page" name="aud_per_page" class="qrrs-aud-select">
                            <?php foreach ( [ '25', '50', '100', '150', 'all' ] as $val ) : ?>
                                <option value="<?php echo esc_attr( $val ); ?>" <?php selected( $per_page, $val ); ?>>
                                    <?php echo 'all' === $val ? 'All' : esc_html( $val ); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="qrrs-aud-filter-actions">
                        <button type="submit" class="qrrs-aud-btn-filter">Filter</button>
                        <a href="<?php echo esc_url( $reset_url ); ?>" class="qrrs-aud-btn-reset">Reset</a>
                    </div>
                </div>
            </form>

            <div class="qrrs-aud-table-scroll">
                <table class="qrrs-aud-table">
                    <thead>
                        <tr>
                            <th>Timestamp</th>
                            <th>User / Actor</th>
                            <th>Action Type</th>
                            <th>Target Entity</th>
                            <th>Details &amp; Context</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php if ( ! empty( $rows ) ) :
                        foreach ( $rows as $r ) :
                            $d          = json_decode( (string) $r->details, true ) ?: [];
                            $action_raw = (string) $r->action;
                            $badge_cls  = 'qrrs-aud-badge--default';
                            if ( false !== strpos( $action_raw, 'cancelled' ) || false !== strpos( $action_raw, 'deleted' ) ) {
                                $badge_cls = 'qrrs-aud-badge--danger';
                            } elseif ( false !== strpos( $action_raw, 'added' ) ) {
                                $badge_cls = 'qrrs-aud-badge--success';
                            } elseif ( false !== strpos( $action_raw, 'updated' ) ) {
                                $badge_cls = 'qrrs-aud-badge--warning';
                            }
                            $initial = strtoupper( substr( (string) $r->user_name, 0, 1 ) );
                            $ts      = strtotime( (string) $r->created_at );
                            ?>
                            <tr>
                                <td>
                                    <div class="qrrs-aud-time-main"><?php echo esc_html( $ts ? date_i18n( 'M j, Y', $ts ) : $r->created_at ); ?></div>
                                    <div class="qrrs-aud-time-sub"><?php echo esc_html( $ts ? date_i18n( 'h:i:s A', $ts ) : '' ); ?></div>
                                </td>
                                <td>
                                    <div class="qrrs-aud-user-wrap">
                                        <span class="qrrs-aud-avatar"><?php echo esc_html( $initial ?: 'S' ); ?></span>
                                        <span class="qrrs-aud-user-name"><?php echo esc_html( $r->user_name ); ?></span>
                                    </div>
                                </td>
                                <td>
                                    <span class="qrrs-aud-badge <?php echo esc_attr( $badge_cls ); ?>">
                                        <?php echo esc_html( qrrs_audit_action_label( $r->action ) ); ?>
                                    </span>
                                </td>
                                <td>
                                    <?php if ( ! empty( $r->entity ) ) : ?>
                                        <code class="qrrs-aud-code"><?php echo esc_html( ucfirst( $r->entity ) . ' #' . intval( $r->entity_id ) ); ?></code>
                                    <?php else : ?>
                                        <span class="qrrs-aud-muted">—</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if ( ! empty( $d ) && is_array( $d ) ) : ?>
                                        <div class="qrrs-aud-pills">
                                            <?php foreach ( $d as $k => $v ) :
                                                $val_str = is_scalar( $v ) ? (string) $v : wp_json_encode( $v );
                                                ?>
                                                <span class="qrrs-aud-pill"><strong><?php echo esc_html( $k ); ?>:</strong> <?php echo esc_html( $val_str ); ?></span>
                                            <?php endforeach; ?>
                                        </div>
                                    <?php else : ?>
                                        <span class="qrrs-aud-muted">No metadata</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach;
                    else : ?>
                        <tr>
                            <td colspan="5" class="qrrs-aud-empty-cell">
                                <div class="qrrs-aud-empty-title">No audit trail entries found</div>
                                <div class="qrrs-aud-subtitle">Try adjusting your date range or action filters.</div>
                            </td>
                        </tr>
                    <?php endif; ?>
                    </tbody>
                </table>
            </div>

            <?php if ( $total_pages > 1 ) : ?>
                <div class="qrrs-aud-pagination">
                    <span class="qrrs-aud-page-info">Page <?php echo intval( $paged ); ?> of <?php echo intval( $total_pages ); ?></span>
                    <div class="qrrs-aud-page-links">
                        <?php if ( $paged > 1 ) : ?>
                            <a href="<?php echo esc_url( add_query_arg( [ 'aud_page' => $paged - 1 ], $base ) ); ?>" class="qrrs-aud-page-btn">Previous</a>
                        <?php endif; ?>

                        <?php for ( $i = max( 1, $paged - 2 ); $i <= min( $total_pages, $paged + 2 ); $i++ ) :
                            $active_cls = ( $i === $paged ) ? 'is-active' : '';
                            ?>
                            <a href="<?php echo esc_url( add_query_arg( [ 'aud_page' => $i ], $base ) ); ?>" class="qrrs-aud-page-btn <?php echo esc_attr( $active_cls ); ?>"><?php echo intval( $i ); ?></a>
                        <?php endfor; ?>

                        <?php if ( $paged < $total_pages ) : ?>
                            <a href="<?php echo esc_url( add_query_arg( [ 'aud_page' => $paged + 1 ], $base ) ); ?>" class="qrrs-aud-page-btn">Next</a>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endif; ?>
        </div>
    </div>
    <?php
}
