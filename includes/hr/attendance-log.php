<?php
if ( ! defined( 'ABSPATH' ) ) exit;

// Load the other HR files from this folder, so they do not depend on the plugin loader
foreach ( [ 'staff-list.php', 'leave-types.php', 'leaves.php', 'salary.php', 'attendance-qr.php' ] as $__hr_file ) {
    if ( file_exists( __DIR__ . '/' . $__hr_file ) ) require_once __DIR__ . '/' . $__hr_file;
}

/**
 * HR: attendance on or off, per restaurant.
 *  - Off: the manager enters attendance by hand.
 *  - On: staff check in and out (mobile app, QR scan or a device). The check-in tools come next.
 */

function qrrs_attendance_enabled( $restaurant_id ) {
    return 'on' === get_option( 'qrrs_attendance_' . intval( $restaurant_id ), 'off' );
}

function qrrs_hr_user_can( $action, $restaurant_id = 0 ) {
    $rid = absint( $restaurant_id );
    if ( ! $rid && function_exists( 'qrrs_inventory_get_active_restaurant_id' ) ) {
        $rid = absint( qrrs_inventory_get_active_restaurant_id() );
    }
    if ( ! $rid || ! function_exists( 'qrrs_user_can_use_restaurant' ) || ! qrrs_user_can_use_restaurant( $rid ) ) return false;
    $has_hr_menu = function_exists( 'qrrs_user_can_menu_at_restaurant' )
        && ( qrrs_user_can_menu_at_restaurant( 'accounts.hr', $rid ) || qrrs_user_can_menu_at_restaurant( 'settings.staff', $rid ) );
    return $has_hr_menu && function_exists( 'qrrs_user_can_action_at_restaurant' )
        && qrrs_user_can_action_at_restaurant( $action, $rid );
}

add_action( 'admin_post_qrrs_attendance_toggle', function () {
    if ( ! is_user_logged_in() ) {
        wp_die( 'Not allowed.' );
    }
    check_admin_referer( 'qrrs_attendance_toggle' );
    $rid  = intval( $_POST['restaurant_id'] ?? 0 );
    if ( ! qrrs_hr_user_can( 'hr.attendance', $rid ) ) wp_die( 'Not allowed.' );
    $mode = ( ( $_POST['mode'] ?? '' ) === 'on' ) ? 'on' : 'off';
    if ( $rid > 0 ) {
        update_option( 'qrrs_attendance_' . $rid, $mode );
        if ( function_exists( 'qrrs_audit' ) ) {
            qrrs_audit( 'attendance_setting', 'restaurant', $rid, [ 'attendance' => $mode ], $rid );
        }
    }
    wp_safe_redirect( add_query_arg( [ 'tab' => 'accounts', 'acc' => 'hr', 'att_status' => 'saved' ], home_url( '/restaurant-dashboard/' ) ) );
    exit;
} );

function qrrs_hr_render( $restaurant_id ) {
    global $wpdb;
    $rid   = intval( $restaurant_id );
    $on    = qrrs_attendance_enabled( $rid );
    $can   = qrrs_hr_user_can( 'hr.attendance', $rid );
    $today = current_time( 'Y-m-d' );

    $active_staff_count = (int) $wpdb->get_var( $wpdb->prepare(
        "SELECT COUNT(*) FROM {$wpdb->prefix}qrrs_staff WHERE restaurant_id = %d AND status = 'active'", $rid
    ) );
    $today_attend_count = (int) $wpdb->get_var( $wpdb->prepare(
        "SELECT COUNT(DISTINCT staff_id) FROM {$wpdb->prefix}qrrs_attendance WHERE restaurant_id = %d AND work_date = %s", $rid, $today
    ) );
    $today_leave_count = (int) $wpdb->get_var( $wpdb->prepare(
        "SELECT COUNT(*) FROM {$wpdb->prefix}qrrs_leaves WHERE restaurant_id = %d AND start_date <= %s AND end_date >= %s", $rid, $today, $today
    ) );
    $today_absent_count = max( 0, $active_staff_count - ( $today_attend_count + $today_leave_count ) );
    ?>
    <?php echo function_exists( 'qrrs_hide_forms_script' ) ? qrrs_hide_forms_script() : ''; ?>

    <div class="qrrs-hr-wrap">
        <div class="qrrs-hr-kpi-grid">
            <div class="qrrs-hr-kpi-card">
                <div class="qrrs-hr-kpi-left">
                    <div class="qrrs-hr-kpi-icon qrrs-hr-kpi-icon--staff">👥</div>
                    <div>
                        <div class="qrrs-hr-kpi-label">Active Staff</div>
                        <div class="qrrs-hr-kpi-val"><?php echo intval( $active_staff_count ); ?></div>
                    </div>
                </div>
            </div>

            <div class="qrrs-hr-kpi-card qrrs-hr-kpi--wide">
                <div class="qrrs-hr-kpi-left">
                    <div class="qrrs-hr-kpi-icon <?php echo $on ? 'qrrs-hr-kpi-icon--on' : 'qrrs-hr-kpi-icon--off'; ?>">⚙️</div>
                    <div>
                        <div class="qrrs-hr-kpi-label">Attendance System</div>
                        <div class="qrrs-hr-mode-text <?php echo $on ? 'qrrs-hr-mode-text--on' : 'qrrs-hr-mode-text--off'; ?>">
                            <?php echo $on ? '🟢 Online Mode (On)' : '🟠 Manual Mode (Off)'; ?>
                        </div>
                    </div>
                </div>
                <?php if ( $can ) : ?>
                <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="inline-form">
                    <input type="hidden" name="action" value="qrrs_attendance_toggle">
                    <input type="hidden" name="restaurant_id" value="<?php echo $rid; ?>">
                    <input type="hidden" name="mode" value="<?php echo $on ? 'off' : 'on'; ?>">
                    <?php wp_nonce_field( 'qrrs_attendance_toggle' ); ?>
                    <button type="submit" class="qrrs-hr-toggle-btn <?php echo $on ? 'qrrs-hr-toggle-btn--stop' : 'qrrs-hr-toggle-btn--start'; ?>">
                        <?php echo $on ? 'Turn Off' : 'Turn On'; ?>
                    </button>
                </form>
                <?php endif; ?>
            </div>

            <div class="qrrs-hr-kpi-card">
                <div class="qrrs-hr-kpi-left">
                    <div class="qrrs-hr-kpi-icon qrrs-hr-kpi-icon--attend">✅</div>
                    <div>
                        <div class="qrrs-hr-kpi-label">Today Attend</div>
                        <div class="qrrs-hr-kpi-val qrrs-hr-kpi-val--ok"><?php echo intval( $today_attend_count ); ?></div>
                    </div>
                </div>
            </div>

            <div class="qrrs-hr-kpi-card">
                <div class="qrrs-hr-kpi-left">
                    <div class="qrrs-hr-kpi-icon qrrs-hr-kpi-icon--absent">❌</div>
                    <div>
                        <div class="qrrs-hr-kpi-label">Today Absent</div>
                        <div class="qrrs-hr-kpi-val qrrs-hr-kpi-val--err"><?php echo intval( $today_absent_count ); ?></div>
                    </div>
                </div>
            </div>

            <div class="qrrs-hr-kpi-card">
                <div class="qrrs-hr-kpi-left">
                    <div class="qrrs-hr-kpi-icon qrrs-hr-kpi-icon--leave">🏖️</div>
                    <div>
                        <div class="qrrs-hr-kpi-label">Today Leave</div>
                        <div class="qrrs-hr-kpi-val qrrs-hr-kpi-val--warn"><?php echo intval( $today_leave_count ); ?></div>
                    </div>
                </div>
            </div>
        </div>

        <?php
        $sections = [
            [ 'fn' => 'qrrs_att_manual_render', 'title' => '✍️ Add Attendance by Hand', 'hint' => 'Manual entry', 'open' => false, 'args' => [ $rid ] ],
            [ 'fn' => 'qrrs_att_report_render', 'title' => '📊 Attendance Report', 'hint' => 'Monthly summary', 'open' => true, 'args' => [ $rid ] ],
            [ 'fn' => 'qrrs_staff_list_html', 'title' => '👥 Staff List & Roles', 'hint' => 'Team & pay', 'open' => false, 'args' => [ $rid, 'hr' ] ],
            [ 'fn' => 'qrrs_leave_types_render', 'title' => '📋 Leave Types Settings', 'hint' => 'Policies', 'open' => false, 'args' => [ $rid ] ],
            [ 'fn' => 'qrrs_leaves_render', 'title' => '🏖️ Leave Management', 'hint' => 'Today & 7 days', 'open' => false, 'args' => [ $rid ] ],
            [ 'fn' => 'qrrs_salary_render', 'title' => '💰 Salary & Payroll', 'hint' => 'Pay cycles', 'open' => false, 'args' => [ $rid ] ],
        ];
        foreach ( $sections as $sec ) {
            if ( function_exists( $sec['fn'] ) ) {
                echo '<details class="qrrs-hr-details"' . ( $sec['open'] ? ' open' : '' ) . '>';
                echo '<summary class="qrrs-hr-summary">';
                echo '<span class="qrrs-hr-summary-left">' . esc_html( $sec['title'] ) . '</span>';
                echo '<span class="qrrs-hr-summary-right"><span class="qrrs-hr-summary-hint">' . esc_html( $sec['hint'] ) . '</span><span class="qrrs-hr-chevron" aria-hidden="true">⌄</span></span>';
                echo '</summary>';
                echo '<div class="qrrs-hr-details-body">';
                call_user_func_array( $sec['fn'], $sec['args'] );
                echo '</div></details>';
            }
        }
        ?>
    </div>
    <?php
}
