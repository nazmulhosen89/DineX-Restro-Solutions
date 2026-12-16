<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * HR: leave types per restaurant (set by the admin or manager).
 * Each type has a name, paid or unpaid, and the days allowed per year.
 */

function qrrs_leave_types_get( $restaurant_id ) {
    $list = get_option( 'qrrs_leave_types_' . intval( $restaurant_id ), [] );
    return is_array( $list ) ? $list : [];
}

function qrrs_leave_types_put( $restaurant_id, array $list ) {
    update_option( 'qrrs_leave_types_' . intval( $restaurant_id ), array_values( $list ) );
}

add_action( 'admin_post_qrrs_leave_type_save', function () {
    if ( ! is_user_logged_in() ) wp_die( 'Not allowed.' );
    check_admin_referer( 'qrrs_leave_type_save' );
    $rid  = intval( $_POST['restaurant_id'] ?? 0 );
    if ( ! function_exists( 'qrrs_hr_user_can' ) || ! qrrs_hr_user_can( 'hr.leave', $rid ) ) wp_die( 'Not allowed.' );
    $name = sanitize_text_field( wp_unslash( $_POST['name'] ?? '' ) );
    $days = max( 0, min( 365, intval( $_POST['days'] ?? 0 ) ) );
    $paid = ! empty( $_POST['paid'] ) ? 1 : 0;
    $back = add_query_arg( [ 'tab' => 'accounts', 'acc' => 'hr' ], home_url( '/restaurant-dashboard/' ) );
    if ( $rid <= 0 || '' === trim( $name ) ) {
        wp_safe_redirect( add_query_arg( 'lv_status', 'bad', $back ) ); exit;
    }
    $list = qrrs_leave_types_get( $rid );
    $item = [ 'id' => substr( md5( uniqid( '', true ) ), 0, 8 ), 'name' => substr( $name, 0, 80 ), 'days' => $days, 'paid' => $paid ];
    $list[] = $item;
    qrrs_leave_types_put( $rid, $list );
    if ( function_exists( 'qrrs_audit' ) ) qrrs_audit( 'leave_type_added', 'leave_type', 0, $item, $rid );
    wp_safe_redirect( add_query_arg( 'lv_status', 'saved', $back ) ); exit;
} );

add_action( 'admin_post_qrrs_leave_type_delete', function () {
    if ( ! is_user_logged_in() ) wp_die( 'Not allowed.' );
    $rid = intval( $_POST['restaurant_id'] ?? 0 );
    if ( ! function_exists( 'qrrs_hr_user_can' ) || ! qrrs_hr_user_can( 'hr.leave', $rid ) ) wp_die( 'Not allowed.' );
    $id  = sanitize_key( $_POST['leave_id'] ?? '' );
    check_admin_referer( 'qrrs_leave_type_delete_' . $id );
    $list = qrrs_leave_types_get( $rid );
    $gone = null;
    $list = array_values( array_filter( $list, function ( $t ) use ( $id, &$gone ) {
        if ( $t['id'] === $id ) { $gone = $t; return false; }
        return true;
    } ) );
    qrrs_leave_types_put( $rid, $list );
    if ( $gone && function_exists( 'qrrs_audit' ) ) qrrs_audit( 'leave_type_deleted', 'leave_type', 0, $gone, $rid );
    wp_safe_redirect( add_query_arg( [ 'tab' => 'accounts', 'acc' => 'hr', 'lv_status' => 'deleted' ], home_url( '/restaurant-dashboard/' ) ) ); exit;
} );

function qrrs_leave_types_render( $restaurant_id ) {
    $rid  = intval( $restaurant_id );
    $list = qrrs_leave_types_get( $rid );
    $can  = function_exists( 'qrrs_hr_user_can' ) && qrrs_hr_user_can( 'hr.leave', $rid );
    $st   = sanitize_key( $_GET['lv_status'] ?? '' );
    $msgs = [
        'saved'   => [ 'success', 'Leave type saved.' ],
        'deleted' => [ 'success', 'Leave type removed.' ],
        'bad'     => [ 'error', 'Enter a name for the leave type.' ],
    ];
    ?>
    <div class="qrrs-hr-panel">
        <div class="qrrs-hr-sec-title">Leave types</div>
        <div class="qrrs-hr-sec-sub">Set the leave types and the days allowed per year. Paid leave is not deducted from salary; unpaid leave is.</div>

        <?php if ( isset( $msgs[ $st ] ) ) : [ $type_cls, $txt ] = $msgs[ $st ]; ?>
            <div class="qrrs-acc-alert <?php echo esc_attr( $type_cls ); ?>"><?php echo esc_html( $txt ); ?></div>
        <?php endif; ?>

        <?php if ( empty( $list ) ) : ?>
            <div class="qrrs-hr-empty-box">No leave types yet. Add the first one below.</div>
        <?php else : ?>
            <div class="qrrs-acc-table-responsive">
                <table class="qrrs-acc-table">
                    <thead>
                        <tr>
                            <th>Leave type</th>
                            <th>Days per year</th>
                            <th>Paid / unpaid</th>
                            <th class="text-right">Action</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ( $list as $t ) : ?>
                        <tr>
                            <td class="qrrs-sup-name"><?php echo esc_html( $t['name'] ); ?></td>
                            <td><?php echo intval( $t['days'] ); ?> days</td>
                            <td>
                                <?php if ( $t['paid'] ) : ?>
                                    <span class="qrrs-hr-badge qrrs-hr-badge--ok">Paid</span>
                                <?php else : ?>
                                    <span class="qrrs-hr-badge qrrs-hr-badge--warn">Unpaid (salary deducted)</span>
                                <?php endif; ?>
                            </td>
                            <td class="text-right">
                                <?php if ( $can ) : ?>
                                <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" onsubmit="return confirm('Remove this leave type?');" class="inline-form">
                                    <input type="hidden" name="action" value="qrrs_leave_type_delete">
                                    <input type="hidden" name="restaurant_id" value="<?php echo $rid; ?>">
                                    <input type="hidden" name="leave_id" value="<?php echo esc_attr( $t['id'] ); ?>">
                                    <?php wp_nonce_field( 'qrrs_leave_type_delete_' . $t['id'] ); ?>
                                    <button type="submit" class="qrrs-hr-link-remove">Remove</button>
                                </form>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>

        <?php if ( $can ) : ?>
        <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="qrrs-hr-form-grid">
            <input type="hidden" name="action" value="qrrs_leave_type_save">
            <input type="hidden" name="restaurant_id" value="<?php echo $rid; ?>">
            <?php wp_nonce_field( 'qrrs_leave_type_save' ); ?>
            <label class="qrrs-hr-label">Leave type name
                <input type="text" name="name" required maxlength="80" placeholder="e.g. Casual, Sick, Annual" class="qrrs-hr-input">
            </label>
            <label class="qrrs-hr-label">Days per year
                <input type="number" name="days" min="0" max="365" value="0" class="qrrs-hr-input">
            </label>
            <label class="qrrs-hr-checkbox-label">
                <input type="checkbox" name="paid" value="1" checked> Paid leave
            </label>
            <div><button type="submit" class="qrrs-hr-btn-green">Add leave type</button></div>
        </form>
        <?php endif; ?>
    </div>
    <?php
}
