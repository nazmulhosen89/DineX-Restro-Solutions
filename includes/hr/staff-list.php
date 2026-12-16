<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Staff List View (uses shared assets/css/staff-manager-pro.css)
 */

function qrrs_staff_pay_label( $type ) {
    return [
        'daily'      => 'Daily',
        'weekly'     => 'Weekly',
        'half_month' => 'Half month',
        'monthly'    => 'Monthly',
    ][ $type ] ?? 'Monthly';
}

function qrrs_staff_per_day( $type, $amount ) {
    $a = (float) $amount;
    switch ( $type ) {
        case 'daily':      return $a;
        case 'weekly':     return $a / 7;
        case 'half_month': return $a / 15;
        default:           return $a / 30;
    }
}

function qrrs_staff_monthly_est( $type, $amount ) {
    $a = (float) $amount;
    switch ( $type ) {
        case 'daily':      return $a * 30;
        case 'weekly':     return $a * 4;
        case 'half_month': return $a * 2;
        default:           return $a;
    }
}

function qrrs_staff_display_name( $row ) {
    if ( intval( $row->user_id ) > 0 ) {
        $u = get_userdata( intval( $row->user_id ) );
        if ( $u && ! empty( $u->display_name ) ) {
            return wp_unslash( $u->display_name );
        }
    }
    $clean = trim( (string) wp_unslash( $row->full_name ?? '' ) );
    return '' !== $clean ? $clean : 'Staff #' . intval( $row->id );
}

function qrrs_sm_initials( $name ) {
    $clean = trim( (string) $name );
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
    return $init ?: 'ST';
}

add_action( 'admin_post_qrrs_staff_row_remove', function () {
    if ( ! is_user_logged_in() ) {
        wp_die( 'Not allowed.' );
    }
    global $wpdb;
    $id  = intval( $_POST['row_id'] ?? 0 );
    check_admin_referer( 'qrrs_staff_row_remove_' . $id );
    $rid = intval( $_POST['restaurant_id'] ?? 0 );
    if ( ! function_exists( 'qrrs_hr_user_can' ) || ! qrrs_hr_user_can( 'hr.staff', $rid ) ) {
        wp_die( 'You cannot remove staff from this restaurant.' );
    }
    $wpdb->delete( $wpdb->prefix . 'qrrs_staff', [ 'id' => $id, 'restaurant_id' => $rid, 'user_id' => 0 ], [ '%d', '%d', '%d' ] );
    if ( function_exists( 'qrrs_audit' ) ) {
        qrrs_audit( 'staff_removed', 'staff', $id, [], $rid );
    }
    wp_safe_redirect( add_query_arg( [ 'tab' => 'settings', 'set' => 'staff' ], home_url( '/restaurant-dashboard/' ) ) );
    exit;
} );

function qrrs_staff_list_html( $restaurant_id, $context = 'page' ) {
    global $wpdb;
    $rid  = intval( $restaurant_id );
    $can  = function_exists( 'qrrs_hr_user_can' ) && qrrs_hr_user_can( 'hr.staff', $rid );
    $rows = $wpdb->get_results( $wpdb->prepare(
        "SELECT * FROM {$wpdb->prefix}qrrs_staff WHERE restaurant_id = %d ORDER BY status = 'active' DESC, id ASC",
        $rid
    ) );
    $rows = is_array( $rows ) ? $rows : [];

    $res_name = $wpdb->get_var( $wpdb->prepare(
        "SELECT restaurant_name FROM {$wpdb->prefix}qrrs_restaurants WHERE id = %d",
        $rid
    ) );
    $res_name = $res_name ? wp_unslash( $res_name ) : 'Current Outlet';

    $role_names = [
        'qr_manager' => 'Manager',
        'qr_waiter'  => 'Waiter',
        'qr_kitchen' => 'Kitchen',
        'qr_cashier' => 'Cashier',
    ];
    if ( function_exists( 'qrrs_roles_get' ) ) {
        foreach ( qrrs_roles_get( $rid ) as $__rn ) {
            $role_names[ $__rn['key'] ] = $__rn['name'];
        }
    }

    $total_staff  = count( $rows );
    $active_staff = 0;
    $with_login   = 0;
    $est_payroll  = 0;

    foreach ( $rows as $r ) {
        $is_act = ( 'active' === ( $r->status ?? 'active' ) );
        $has_lg = intval( $r->user_id ) > 0;
        if ( $is_act ) $active_staff++;
        if ( $has_lg ) $with_login++;
        if ( $is_act ) {
            $est_payroll += qrrs_staff_monthly_est( $r->salary_type ?? 'monthly', $r->salary_amount ?? 0 );
        }
    }
    ?>
    <div class="qrrs-sm-wrap is-light-theme" id="qrrs-staff-list-app">
        <div class="qrrs-sm-top">
            <div>
                <h2 class="qrrs-sm-heading">Staff</h2>
                <p class="qrrs-sm-subtitle">Team members for <strong><?php echo esc_html( $res_name ); ?></strong>, with their role, pay and login access.</p>
            </div>

            <?php if ( $can ) : ?>
            <button type="button" class="qrrs-sm-btn qrrs-sm-btn--primary" id="qrrs-open-staff-drawer">
                <span class="material-icons-outlined">add</span>
                <span>Add staff</span>
            </button>
            <?php endif; ?>
        </div>

        <div class="qrrs-sm-stats">
            <div class="qrrs-sm-stat-card">
                <div class="qrrs-sm-stat-num"><?php echo intval( $total_staff ); ?></div>
                <div class="qrrs-sm-stat-label">Total staff</div>
            </div>
            <div class="qrrs-sm-stat-card">
                <div class="qrrs-sm-stat-num"><?php echo intval( $active_staff ); ?></div>
                <div class="qrrs-sm-stat-label">Active</div>
            </div>
            <div class="qrrs-sm-stat-card">
                <div class="qrrs-sm-stat-num"><?php echo intval( $with_login ); ?></div>
                <div class="qrrs-sm-stat-label">With login</div>
            </div>
            <div class="qrrs-sm-stat-card">
                <div class="qrrs-sm-stat-num">৳<?php echo esc_html( number_format( (float) $est_payroll, 0 ) ); ?></div>
                <div class="qrrs-sm-stat-label">Monthly payroll (est.)</div>
            </div>
        </div>

        <div class="qrrs-sm-toolbar">
            <div class="qrrs-sm-search-box">
                <span class="material-icons-outlined qrrs-sm-search-icon">search</span>
                <input
                    type="search"
                    id="qrrs-sm-search"
                    class="qrrs-sm-search-input"
                    placeholder="Search name, phone or role"
                >
            </div>

            <div class="qrrs-sm-filters" role="tablist" aria-label="Filter staff">
                <button type="button" class="qrrs-sm-pill is-active" data-sm-filter="all">All</button>
                <button type="button" class="qrrs-sm-pill" data-sm-filter="active">Active</button>
                <button type="button" class="qrrs-sm-pill" data-sm-filter="inactive">Inactive</button>
                <button type="button" class="qrrs-sm-pill" data-sm-filter="no_login">No login</button>
            </div>
        </div>

        <div class="qrrs-sm-grid" id="qrrs-sm-cards">
            <?php if ( empty( $rows ) ) : ?>
                <div class="qrrs-sm-empty">No staff yet. Click "+ Add staff" to add a team member.</div>
            <?php else : ?>
                <?php foreach ( $rows as $r ) :
                    $name       = qrrs_staff_display_name( $r );
                    $uid        = intval( $r->user_id );
                    $has_login  = $uid > 0;
                    $user_obj   = $has_login ? get_userdata( $uid ) : null;
                    $role_key   = $has_login ? ( get_user_meta( $uid, 'qrrs_role_key', true ) ?: ( $r->staff_role ?? '' ) ) : ( $r->staff_role ?? '' );
                    $role_label = $role_names[ $role_key ] ?? ( $role_names[ $r->staff_role ] ?? ucfirst( str_replace( 'qr_', '', (string) $r->staff_role ) ) );
                    $is_active  = ( 'active' === ( $r->status ?? 'active' ) );
                    $photo_url  = $has_login ? get_user_meta( $uid, 'staff_photo', true ) : '';
                    $pay_amt    = (float) ( $r->salary_amount ?? 0 );
                    $pay_lbl    = qrrs_staff_pay_label( $r->salary_type ?? 'monthly' );
                    $phone_val  = trim( (string) wp_unslash( $r->phone ?? '' ) );
                    $addr_val   = trim( (string) wp_unslash( $r->address ?? '' ) );
                    $login_tag  = $has_login ? ( $user_obj ? '@' . strtoupper( $user_obj->user_login ) : 'HAS LOGIN' ) : 'NO LOGIN';
                    $blob       = strtolower( implode( ' ', [ $name, $role_label, $phone_val, $addr_val, $login_tag ] ) );
                    ?>
                    <article
                        class="qrrs-sm-card"
                        data-status="<?php echo esc_attr( $is_active ? 'active' : 'inactive' ); ?>"
                        data-login="<?php echo esc_attr( $has_login ? 'has_login' : 'no_login' ); ?>"
                        data-search="<?php echo esc_attr( $blob ); ?>"
                    >
                        <div class="qrrs-sm-card-head">
                            <div class="qrrs-sm-user">
                                <div class="qrrs-sm-avatar">
                                    <?php if ( ! empty( $photo_url ) ) : ?>
                                        <img src="<?php echo esc_url( $photo_url ); ?>" alt="<?php echo esc_attr( $name ); ?>">
                                    <?php else : ?>
                                        <span><?php echo esc_html( qrrs_sm_initials( $name ) ); ?></span>
                                    <?php endif; ?>
                                </div>
                                <div>
                                    <h3 class="qrrs-sm-name"><?php echo esc_html( $name ); ?></h3>
                                    <div class="qrrs-sm-role"><?php echo esc_html( $role_label ); ?></div>
                                </div>
                            </div>

                            <span class="qrrs-sm-status-badge <?php echo $is_active ? 'qrrs-sm-status-badge--active' : 'qrrs-sm-status-badge--inactive'; ?>">
                                <?php echo esc_html( $is_active ? 'Active' : 'Inactive' ); ?>
                            </span>
                        </div>

                        <div class="qrrs-sm-details">
                            <div>
                                <div class="qrrs-sm-meta-label">Pay</div>
                                <div class="qrrs-sm-meta-val">৳<?php echo esc_html( number_format( $pay_amt, 0 ) ); ?> · <?php echo esc_html( $pay_lbl ); ?></div>
                            </div>
                            <div>
                                <div class="qrrs-sm-meta-label">Phone</div>
                                <div class="qrrs-sm-meta-val"><?php echo esc_html( '' !== $phone_val ? $phone_val : '—' ); ?></div>
                            </div>
                            <div>
                                <div class="qrrs-sm-meta-label">Login</div>
                                <div class="qrrs-sm-meta-val">
                                    <span class="qrrs-sm-login-chip <?php echo $has_login ? '' : 'qrrs-sm-login-chip--none'; ?>">
                                        <?php echo esc_html( $login_tag ); ?>
                                    </span>
                                </div>
                            </div>
                            <div>
                                <div class="qrrs-sm-meta-label">Address</div>
                                <div class="qrrs-sm-meta-val"><?php echo esc_html( '' !== $addr_val ? $addr_val : '—' ); ?></div>
                            </div>
                        </div>

                        <?php if ( $can ) : ?>
                        <div class="qrrs-sm-card-actions">
                            <?php if ( $has_login ) : ?>
                                <a href="<?php echo esc_url( add_query_arg( [ 'tab' => 'settings', 'set' => 'staff', 'action' => 'edit', 'id' => $uid ], home_url( '/restaurant-dashboard/' ) ) ); ?>" class="qrrs-sm-btn qrrs-sm-btn--edit">
                                    <span class="material-icons-outlined">edit</span> Edit
                                </a>
                                <a href="<?php echo esc_url( wp_nonce_url( add_query_arg( [ 'tab' => 'settings', 'set' => 'staff', 'action' => 'delete', 'id' => $uid ], home_url( '/restaurant-dashboard/' ) ), 'qrrs_delete_staff_' . $uid ) ); ?>" class="qrrs-sm-btn qrrs-sm-btn--danger" onclick="return confirm('Delete this staff member?');">
                                    Remove
                                </a>
                            <?php else : ?>
                                <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" onsubmit="return confirm('Remove this staff member?');" class="qrrs-sm-inline-form">
                                    <input type="hidden" name="action" value="qrrs_staff_row_remove">
                                    <input type="hidden" name="row_id" value="<?php echo intval( $r->id ); ?>">
                                    <input type="hidden" name="restaurant_id" value="<?php echo esc_attr( $rid ); ?>">
                                    <?php wp_nonce_field( 'qrrs_staff_row_remove_' . intval( $r->id ) ); ?>
                                    <button type="submit" class="qrrs-sm-btn qrrs-sm-btn--danger"><span class="material-icons-outlined">delete_outline</span> Remove</button>
                                </form>
                                <span class="qrrs-sm-btn qrrs-sm-btn--muted">No login</span>
                            <?php endif; ?>
                        </div>
                        <?php endif; ?>
                    </article>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>
    </div>

    <script>
    jQuery(function($){
        var activeFilter = 'all';
        function filterStaffCards() {
            var q = ($('#qrrs-sm-search').val() || '').trim().toLowerCase();
            var shown = 0;
            $('#qrrs-sm-cards .qrrs-sm-card').each(function(){
                var $c = $(this);
                var st = $c.attr('data-status') || '';
                var lg = $c.attr('data-login') || '';
                var bl = $c.attr('data-search') || '';
                var okFilter = (activeFilter === 'all')
                    || (activeFilter === 'active' && st === 'active')
                    || (activeFilter === 'inactive' && st === 'inactive')
                    || (activeFilter === 'no_login' && lg === 'no_login');
                var okSearch = !q || bl.indexOf(q) !== -1;
                var visible = okFilter && okSearch;
                $c.toggle(visible);
                if (visible) shown++;
            });
            $('#qrrs-sm-no-match').toggle(shown === 0);
        }
        if ($('#qrrs-sm-cards .qrrs-sm-card').length > 0) {
            $('#qrrs-sm-cards').append('<div class="qrrs-sm-empty" id="qrrs-sm-no-match" style="display:none;">No matching staff found.</div>');
        }
        $(document).on('click', '.qrrs-sm-pill', function(){
            activeFilter = $(this).attr('data-sm-filter') || 'all';
            $('.qrrs-sm-pill').removeClass('is-active');
            $(this).addClass('is-active');
            filterStaffCards();
        });
        $(document).on('input', '#qrrs-sm-search', filterStaffCards);
    });
    </script>
    <?php
}
