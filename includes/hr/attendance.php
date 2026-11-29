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

add_action( 'admin_post_qrrs_attendance_toggle', function () {
    if ( ! is_user_logged_in() || ! function_exists( 'qrrs_inventory_can_manage' ) || ! qrrs_inventory_can_manage() ) {
        wp_die( 'Not allowed.' );
    }
    check_admin_referer( 'qrrs_attendance_toggle' );
    $rid  = intval( $_POST['restaurant_id'] ?? 0 );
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
    $can   = function_exists( 'qrrs_inventory_can_manage' ) && qrrs_inventory_can_manage();
    
    $today = current_time( 'Y-m-d' );

    // ডেটা ক্যালকুলেশন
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

    <!-- স্ট্যাটাস কার্ডগুলো (আইকন ও ইন্টারেক্টিভ ডিজাইনসহ) -->
    <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(180px, 1fr)); gap: 14px; margin-bottom: 20px;">
        
        <!-- Active Staff Card -->
        <div style="background:#fff; border:1px solid #e2e8f0; border-radius:14px; padding:16px; display:flex; align-items:center; gap:14px; box-shadow:0 2px 4px rgba(0,0,0,0.02);">
            <div style="width:44px; height:44px; background:#eff6ff; color:#2563eb; border-radius:10px; display:flex; align-items:center; justify-content:center; font-size:20px;">👥</div>
            <div>
                <div style="font-size:11px; color:#64748b; font-weight:700; text-transform:uppercase;">Active Staff</div>
                <div style="font-size:20px; font-weight:800; color:#0f172a; margin-top:2px;"><?php echo $active_staff_count; ?></div>
            </div>
        </div>

        <!-- Attendance System Card with Toggle Button -->
        <div style="background:#fff; border:1px solid #e2e8f0; border-radius:14px; padding:16px; display:flex; align-items:center; justify-content:space-between; gap:10px; box-shadow:0 2px 4px rgba(0,0,0,0.02); grid-column: span 2;">
            <div style="display:flex; align-items:center; gap:12px;">
                <div style="width:44px; height:44px; background:<?php echo $on ? '#f0fdf4' : '#fef2f2'; ?>; color:<?php echo $on ? '#16a34a' : '#dc2626'; ?>; border-radius:10px; display:flex; align-items:center; justify-content:center; font-size:20px;">⚙️</div>
                <div>
                    <div style="font-size:11px; color:#64748b; font-weight:700; text-transform:uppercase;">Attendance System</div>
                    <div style="font-size:14px; font-weight:800; margin-top:2px; color:<?php echo $on ? '#166534' : '#92400e'; ?>;">
                        <?php echo $on ? '🟢 Online Mode (On)' : '🟠 Manual Mode (Off)'; ?>
                    </div>
                </div>
            </div>
            <?php if ( $can ) : ?>
            <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin:0;">
                <input type="hidden" name="action" value="qrrs_attendance_toggle">
                <input type="hidden" name="restaurant_id" value="<?php echo $rid; ?>">
                <input type="hidden" name="mode" value="<?php echo $on ? 'off' : 'on'; ?>">
                <?php wp_nonce_field( 'qrrs_attendance_toggle' ); ?>
                <button type="submit" style="padding:8px 14px; border:none; border-radius:8px; font-weight:800; font-size:13px; cursor:pointer; color:#fff; background:<?php echo $on ? '#dc2626' : '#16a34a'; ?>; white-space:nowrap;"><?php echo $on ? 'Turn Off' : 'Turn On'; ?></button>
            </form>
            <?php endif; ?>
        </div>

        <!-- Today Attend Card -->
        <div style="background:#fff; border:1px solid #e2e8f0; border-radius:14px; padding:16px; display:flex; align-items:center; gap:14px; box-shadow:0 2px 4px rgba(0,0,0,0.02);">
            <div style="width:44px; height:44px; background:#f0fdf4; color:#16a34a; border-radius:10px; display:flex; align-items:center; justify-content:center; font-size:20px;">✅</div>
            <div>
                <div style="font-size:11px; color:#64748b; font-weight:700; text-transform:uppercase;">Today Attend</div>
                <div style="font-size:20px; font-weight:800; color:#16a34a; margin-top:2px;"><?php echo $today_attend_count; ?></div>
            </div>
        </div>

        <!-- Today Absent Card -->
        <div style="background:#fff; border:1px solid #e2e8f0; border-radius:14px; padding:16px; display:flex; align-items:center; gap:14px; box-shadow:0 2px 4px rgba(0,0,0,0.02);">
            <div style="width:44px; height:44px; background:#fef2f2; color:#dc2626; border-radius:10px; display:flex; align-items:center; justify-content:center; font-size:20px;">❌</div>
            <div>
                <div style="font-size:11px; color:#64748b; font-weight:700; text-transform:uppercase;">Today Absent</div>
                <div style="font-size:20px; font-weight:800; color:#dc2626; margin-top:2px;"><?php echo $today_absent_count; ?></div>
            </div>
        </div>

        <!-- Today Leave Card -->
        <div style="background:#fff; border:1px solid #e2e8f0; border-radius:14px; padding:16px; display:flex; align-items:center; gap:14px; box-shadow:0 2px 4px rgba(0,0,0,0.02);">
            <div style="width:44px; height:44px; background:#fefce8; color:#ca8a04; border-radius:10px; display:flex; align-items:center; justify-content:center; font-size:20px;">🏖️</div>
            <div>
                <div style="font-size:11px; color:#64748b; font-weight:700; text-transform:uppercase;">Today Leave</div>
                <div style="font-size:20px; font-weight:800; color:#ca8a04; margin-top:2px;"><?php echo $today_leave_count; ?></div>
            </div>
        </div>

    </div>

    <?php
    // বাকী HR সেকশনগুলো অ্যাকর্ডিয়ন আকারে সাজানো
    if ( function_exists( 'qrrs_att_manual_render' ) ) { 
        echo '<details style="background:#fff; border:1px solid #e2e8f0; border-radius:14px; padding:16px; margin-bottom:14px;">';
        echo '<summary style="font-size:15px; font-weight:800; color:#0f172a; cursor:pointer;">✍️ Add Attendance by Hand</summary>';
        echo '<div style="margin-top:14px; border-top:1px solid #f1f5f9; padding-top:14px;">';
        qrrs_att_manual_render( $rid ); 
        echo '</div></details>';
    }

    if ( function_exists( 'qrrs_att_report_render' ) ) { 
        echo '<details style="background:#fff; border:1px solid #e2e8f0; border-radius:14px; padding:16px; margin-bottom:14px;" open>';
        echo '<summary style="font-size:15px; font-weight:800; color:#0f172a; cursor:pointer;">📊 Attendance Report</summary>';
        echo '<div style="margin-top:14px; border-top:1px solid #f1f5f9; padding-top:14px;">';
        qrrs_att_report_render( $rid ); 
        echo '</div></details>';
    }

    if ( function_exists( 'qrrs_staff_list_html' ) ) { 
        echo '<details style="background:#fff; border:1px solid #e2e8f0; border-radius:14px; padding:16px; margin-bottom:14px;">';
        echo '<summary style="font-size:15px; font-weight:800; color:#0f172a; cursor:pointer;">👥 Staff List & Roles</summary>';
        echo '<div style="margin-top:14px; border-top:1px solid #f1f5f9; padding-top:14px;">';
        qrrs_staff_list_html( $rid, 'hr' ); 
        echo '</div></details>';
    }

    if ( function_exists( 'qrrs_leave_types_render' ) ) { 
        echo '<details style="background:#fff; border:1px solid #e2e8f0; border-radius:14px; padding:16px; margin-bottom:14px;">';
        echo '<summary style="font-size:15px; font-weight:800; color:#0f172a; cursor:pointer;">📋 Leave Types Settings</summary>';
        echo '<div style="margin-top:14px; border-top:1px solid #f1f5f9; padding-top:14px;">';
        qrrs_leave_types_render( $rid ); 
        echo '</div></details>';
    }

    if ( function_exists( 'qrrs_leaves_render' ) ) { 
        echo '<details style="background:#fff; border:1px solid #e2e8f0; border-radius:14px; padding:16px; margin-bottom:14px;">';
        echo '<summary style="font-size:15px; font-weight:800; color:#0f172a; cursor:pointer;">🏖️ Leave Management</summary>';
        echo '<div style="margin-top:14px; border-top:1px solid #f1f5f9; padding-top:14px;">';
        qrrs_leaves_render( $rid ); 
        echo '</div></details>';
    }

    if ( function_exists( 'qrrs_salary_render' ) ) { 
        echo '<details style="background:#fff; border:1px solid #e2e8f0; border-radius:14px; padding:16px; margin-bottom:14px;">';
        echo '<summary style="font-size:15px; font-weight:800; color:#0f172a; cursor:pointer;">💰 Salary & Payroll</summary>';
        echo '<div style="margin-top:14px; border-top:1px solid #f1f5f9; padding-top:14px;">';
        qrrs_salary_render( $rid ); 
        echo '</div></details>';
    }
}
