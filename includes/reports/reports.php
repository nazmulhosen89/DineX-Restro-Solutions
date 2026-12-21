<?php
// includes/reports/reports.php

if ( ! defined( 'ABSPATH' ) ) exit;

global $wpdb;
$active_res_id = function_exists( 'qrrs_inventory_get_active_restaurant_id' )
    ? intval( qrrs_inventory_get_active_restaurant_id() )
    : intval( get_user_meta( get_current_user_id(), 'assigned_restaurant', true ) );

if ( ! $active_res_id ) {
    echo '<div style="padding: 20px; background: #fff5f5; border-left: 5px solid #ff4d4d; border-radius: 5px; margin-top: 20px;">
            <h3 style="color:#d32f2f; margin-top:0;">⚠️ Access Denied</h3>
            <p>No restaurant is currently assigned to your account. Please contact the administrator.</p>
          </div>';
    return;
}

$active_res_name = get_qrrs_active_restaurant_name();
$is_pro = function_exists( 'qrrs_is_pro' ) ? qrrs_is_pro() : true;
$report_sections = [ 'overview', 'sales', 'orders', 'items', 'kitchen', 'staff', 'payment', 'tax', 'profit' ];
$__report_all = $report_sections;
$visible_report_sections = array_values( array_filter( $report_sections, static function ( $section ) {
    return function_exists( 'qrrs_menu_allowed' ) && qrrs_menu_allowed( 'reports.' . $section );
} ) );
$preferred_report_section = sanitize_key( wp_unslash( $_GET['rs'] ?? ( $is_pro ? 'overview' : 'sales' ) ) );
$default_report_section = in_array( $preferred_report_section, $visible_report_sections, true )
    ? $preferred_report_section
    : ( in_array( ( $is_pro ? 'overview' : 'sales' ), $visible_report_sections, true ) ? ( $is_pro ? 'overview' : 'sales' ) : ( $visible_report_sections[0] ?? '' ) );
$pro_only_sections = [ 'overview', 'orders', 'items', 'kitchen', 'staff', 'payment', 'tax' ];
?>

<div class="qrrs-reports-wrapper">
    <!-- <div class="reports-header" style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 25px;">
        <h2 style="margin:0;">Reports Dashboard</h2>
        <div class="active-res-label" style="background: #e8f5e9; color: #2e7d32; padding: 6px 15px; border-radius: 50px; font-weight: 600; border: 1px solid #c8e6c9; font-size: 14px;">
            📍 Active: <?php echo esc_html($active_res_name); ?>
        </div>
    </div> -->

    <!-- Navigation Cards -->
    <!-- <div class="report-nav-grid">
        <div class="report-card active" data-target="overview">
            <div class="card-icon">📊</div>
            <div class="card-info"><h3>Overview</h3><p>Today's Summary</p></div>
        </div>
        <div class="report-card" data-target="sales">
            <div class="card-icon">💰</div>
            <div class="card-info"><h3>Sales Report</h3><p>Revenue & Growth</p></div>
        </div>
        <div class="report-card" data-target="orders">
            <div class="card-icon">🛒</div>
            <div class="card-info"><h3>Order Report</h3><p>Statistics</p></div>
        </div>
        <div class="report-card" data-target="items">
            <div class="card-icon">🍔</div>
            <div class="card-info"><h3>Item Performance</h3><p>Best Sellers</p></div>
        </div>
        <div class="report-card" data-target="staff">
            <div class="card-icon">👥</div>
            <div class="card-info"><h3>Staff Report</h3><p>Employee Activity</p></div>
        </div>
        <div class="report-card" data-target="payment">
            <div class="card-icon">💳</div>
            <div class="card-info"><h3>Payment Report</h3><p>Method Types</p></div>
        </div>
    </div> -->

    <div class="report-nav-grid">
        <?php if ( in_array( 'overview', $__report_all, true ) ) : ?><div class="report-card <?php echo in_array( 'overview', $visible_report_sections, true ) ? '' : 'is-locked'; ?> <?php echo $default_report_section === 'overview' ? 'active' : ''; ?> <?php echo ! $is_pro ? 'qrrs-pro-locked' : ''; ?>" data-target="overview">
            <div class="card-icon">📊</div>
            <div class="card-info"><h3>Overview <?php echo ! $is_pro ? '<span class="qrrs-pro-badge">Pro</span>' : ''; ?></h3><p>Summary of all</p></div>
        </div><?php endif; ?>
        <?php if ( in_array( 'sales', $__report_all, true ) ) : ?><div class="report-card <?php echo in_array( 'sales', $visible_report_sections, true ) ? '' : 'is-locked'; ?> <?php echo $default_report_section === 'sales' ? 'active' : ''; ?>" data-target="sales">
            <div class="card-icon">💰</div>
            <div class="card-info"><h3>Sales Report</h3><p><?php echo $is_pro ? 'Income & Revenue' : 'Last 30 days'; ?></p></div>
        </div><?php endif; ?>
        <?php if ( in_array( 'orders', $__report_all, true ) ) : ?><div class="report-card <?php echo in_array( 'orders', $visible_report_sections, true ) ? '' : 'is-locked'; ?> <?php echo ! $is_pro ? 'qrrs-pro-locked' : ''; ?>" data-target="orders">
            <div class="card-icon">🛒</div>
            <div class="card-info"><h3>Order Report <?php echo ! $is_pro ? '<span class="qrrs-pro-badge">Pro</span>' : ''; ?></h3><p>Order Statistics</p></div>
        </div><?php endif; ?>
        <?php if ( in_array( 'items', $__report_all, true ) ) : ?><div class="report-card <?php echo in_array( 'items', $visible_report_sections, true ) ? '' : 'is-locked'; ?>" data-target="items">
            <div class="card-icon">🍔</div>
            <div class="card-info"><h3>Item Performance</h3><p>Best Sellers</p></div>
        </div><?php endif; ?>
        <?php if ( in_array( 'kitchen', $__report_all, true ) ) : ?><div class="report-card <?php echo in_array( 'kitchen', $visible_report_sections, true ) ? '' : 'is-locked'; ?> <?php echo ! $is_pro ? 'qrrs-pro-locked' : ''; ?>" data-target="kitchen">
            <div class="card-icon">🍳</div>
            <div class="card-info"><h3>Kitchen/KOT <?php echo ! $is_pro ? '<span class="qrrs-pro-badge">Pro</span>' : ''; ?></h3><p>Prep Time & Efficiency</p></div>
        </div><?php endif; ?>
        <?php if ( in_array( 'staff', $__report_all, true ) ) : ?><div class="report-card <?php echo in_array( 'staff', $visible_report_sections, true ) ? '' : 'is-locked'; ?> <?php echo ! $is_pro ? 'qrrs-pro-locked' : ''; ?>" data-target="staff">
            <div class="card-icon">👥</div>
            <div class="card-info"><h3>Staff Report <?php echo ! $is_pro ? '<span class="qrrs-pro-badge">Pro</span>' : ''; ?></h3><p>Performance tracking</p></div>
        </div><?php endif; ?>
        <?php if ( in_array( 'payment', $__report_all, true ) ) : ?><div class="report-card <?php echo in_array( 'payment', $visible_report_sections, true ) ? '' : 'is-locked'; ?> <?php echo ! $is_pro ? 'qrrs-pro-locked' : ''; ?>" data-target="payment">
            <div class="card-icon">💳</div>
            <div class="card-info"><h3>Payment Report <?php echo ! $is_pro ? '<span class="qrrs-pro-badge">Pro</span>' : ''; ?></h3><p>Method Breakdown</p></div>
        </div><?php endif; ?>
        <?php if ( in_array( 'profit', $__report_all, true ) ) : ?><div class="report-card <?php echo in_array( 'profit', $visible_report_sections, true ) ? '' : 'is-locked'; ?> <?php echo 'profit' === $default_report_section ? 'active' : ''; ?>" data-target="profit">
            <div class="card-icon">📒</div>
            <div class="card-info"><h3>Profit &amp; Loss</h3><p>Expenses, gross and net profit</p></div>
        </div><?php endif; ?>
        <?php if ( in_array( 'tax', $__report_all, true ) ) : ?><div class="report-card <?php echo in_array( 'tax', $visible_report_sections, true ) ? '' : 'is-locked'; ?> <?php echo ! $is_pro ? 'qrrs-pro-locked' : ''; ?>" data-target="tax">
            <div class="card-icon">📜</div>
            <div class="card-info"><h3>VAT/Service <?php echo ! $is_pro ? '<span class="qrrs-pro-badge">Pro</span>' : ''; ?></h3><p>Tax & Charges</p></div>
        </div><?php endif; ?>
    </div>

    <hr class="section-divider" style="margin: 20px 0; border: 0; border-top: 1px solid #eee;">

    <!-- Dynamic Content Area -->
    <div class="report-content-area">
        <?php 
        $sections = $visible_report_sections;

        foreach ($sections as $section) {
            $class = ($section === $default_report_section) ? 'active' : '';
            echo '<div id="section-' . $section . '" class="report-tab-content ' . $class . '">';

            if ( ! $is_pro && in_array( $section, $pro_only_sections, true ) ) {
                qrrs_render_upgrade_notice( ucfirst( $section ) . ' Report' );
            } else {
                $file_path = QRRS_PATH . 'includes/reports/sections/' . $section . '.php';
                if ( file_exists($file_path) ) {
                    include $file_path;
                } else {
                    echo "<p style='color:#999;'>Coming Soon: " . ucfirst($section) . " Module</p>";
                }
            }
            
            echo '</div>';
        }
        ?>
    </div>
</div>

<style>
.report-card.qrrs-pro-locked {
    opacity: 0.72;
    position: relative;
}
.qrrs-pro-badge {
    display: inline-block;
    margin-left: 6px;
    padding: 2px 6px;
    border-radius: 999px;
    background: #fff7ed;
    color: #c2410c;
    border: 1px solid #fed7aa;
    font-size: 10px;
    font-weight: 800;
    vertical-align: middle;
}
</style>

<script>
jQuery(document).ready(function($) {
    $('.report-card').on('click', function() {
        var target = $(this).data('target');
        
        $('.report-card').removeClass('active');
        $(this).addClass('active');
        
        $('.report-tab-content').removeClass('active');
        $('#section-' + target).addClass('active');
    });
});
</script>