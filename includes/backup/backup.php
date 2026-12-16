<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Backup (administrator only).
 *  - Exports every qrrs_ table and the plugin's settings to one JSON file.
 */

function qrrs_backup_tables() {
    global $wpdb;
    $like = $wpdb->esc_like( $wpdb->prefix . 'qrrs_' ) . '%';
    return $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $like ) );
}

function qrrs_backup_options() {
    global $wpdb;
    $out  = [];
    $rows = $wpdb->get_results( $wpdb->prepare(
        "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE %s",
        $wpdb->esc_like( 'qrrs_' ) . '%'
    ) );
    foreach ( $rows as $r ) {
        $out[ $r->option_name ] = maybe_unserialize( $r->option_value );
    }
    return $out;
}

add_action( 'admin_post_qrrs_backup_export', function () {
    if ( ! is_user_logged_in() || ! function_exists( 'qrrs_is_developer_admin' ) || ! qrrs_is_developer_admin() ) {
        wp_die( 'Only the administrator can download a backup.' );
    }
    check_admin_referer( 'qrrs_backup_export' );
    global $wpdb;
    if ( function_exists( 'qrrs_audit' ) ) {
        qrrs_audit( 'backup_downloaded', 'backup', 0, [], 0 );
    }

    nocache_headers();
    $file = 'dinex-backup-' . current_time( 'Ymd-His' ) . '.json';
    header( 'Content-Type: application/json; charset=utf-8' );
    header( 'Content-Disposition: attachment; filename="' . $file . '"' );

    echo '{"plugin":"dinex-restro","version":' . wp_json_encode( defined( 'QRRS_SCHEMA_VERSION' ) ? QRRS_SCHEMA_VERSION : '' ) . ',';
    echo '"created_at":' . wp_json_encode( current_time( 'mysql' ) ) . ',';
    echo '"site":' . wp_json_encode( home_url() ) . ',';
    echo '"options":' . wp_json_encode( qrrs_backup_options() ) . ',';
    echo '"tables":{';
    $first = true;
    foreach ( qrrs_backup_tables() as $table ) {
        $rows = $wpdb->get_results( "SELECT * FROM `$table`", ARRAY_A );
        echo ( $first ? '' : ',' ) . wp_json_encode( $table ) . ':' . wp_json_encode( $rows );
        $first = false;
    }
    echo '}}';
    exit;
} );

function qrrs_backup_render() {
    if ( ! function_exists( 'qrrs_is_developer_admin' ) || ! qrrs_is_developer_admin() ) {
        echo '<div class="qrrs-bkp-page"><div class="qrrs-bkp-card">Backup is for the administrator only.</div></div>';
        return;
    }
    $tables = qrrs_backup_tables();
    $total  = 0;
    global $wpdb;
    foreach ( $tables as $t ) {
        $total += (int) $wpdb->get_var( "SELECT COUNT(*) FROM `$t`" );
    }
    $url = wp_nonce_url( admin_url( 'admin-post.php?action=qrrs_backup_export' ), 'qrrs_backup_export' );
    ?>
    <div class="qrrs-bkp-card">
        <div class="qrrs-bkp-header">
            <div class="qrrs-bkp-title-wrap">
                <span class="qrrs-bkp-icon-badge">
                    <span class="material-icons-outlined">cloud_download</span>
                </span>
                <div>
                    <h3 class="qrrs-bkp-title">Backup</h3>
                    <p class="qrrs-bkp-desc">Download a full copy of your restaurant data and settings. Keep this file in a safe place.</p>
                </div>
            </div>
        </div>

        <div class="qrrs-bkp-stats">
            <div class="qrrs-bkp-stat">
                <small class="qrrs-bkp-stat-label">Tables</small>
                <strong class="qrrs-bkp-stat-value"><?php echo count( $tables ); ?></strong>
            </div>
            <div class="qrrs-bkp-stat">
                <small class="qrrs-bkp-stat-label">Total records</small>
                <strong class="qrrs-bkp-stat-value"><?php echo number_format_i18n( $total ); ?></strong>
            </div>
        </div>

        <a href="<?php echo esc_url( $url ); ?>" class="qrrs-bkp-btn-primary">
            <span class="material-icons-outlined">download</span>
            <span>Download backup (JSON)</span>
        </a>

        <p class="qrrs-bkp-footnote">Exports all plugin tables and settings into a single JSON snapshot.</p>
    </div>
    <?php
}
