<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Restore (administrator only).
 *  1. Upload a backup file. It is checked, not applied yet.
 *  2. Preview: site, date, number of tables and records.
 *  3. Type RESTORE to confirm.
 *  4. The current data is saved first as a "pre-restore" backup (downloadable).
 *  5. The backup is applied in one transaction. Any error rolls everything back.
 */

function qrrs_private_dir() {
    $up  = wp_upload_dir();
    $dir = trailingslashit( $up['basedir'] ) . 'qrrs-private/backups';
    if ( ! is_dir( $dir ) ) {
        wp_mkdir_p( $dir );
    }
    if ( ! file_exists( $dir . '/.htaccess' ) ) {
        file_put_contents( $dir . '/.htaccess', "Deny from all\nRequire all denied\n" );
    }
    if ( ! file_exists( $dir . '/index.php' ) ) {
        file_put_contents( $dir . '/index.php', "<?php // silence\n" );
    }
    return $dir;
}

/** Full backup as an array (same shape as the export file). */
function qrrs_backup_payload() {
    global $wpdb;
    $tables = [];
    foreach ( qrrs_backup_tables() as $t ) {
        $tables[ $t ] = $wpdb->get_results( "SELECT * FROM `$t`", ARRAY_A );
    }
    return [
        'plugin'     => 'dinex-restro',
        'version'    => defined( 'QRRS_SCHEMA_VERSION' ) ? QRRS_SCHEMA_VERSION : '',
        'created_at' => current_time( 'mysql' ),
        'site'       => home_url(),
        'options'    => qrrs_backup_options(),
        'tables'     => $tables,
    ];
}

/** Validate a decoded backup. Returns an error message or '' when valid. */
function qrrs_backup_validate( $data ) {
    global $wpdb;
    if ( ! is_array( $data ) || ( $data['plugin'] ?? '' ) !== 'dinex-restro' ) {
        return 'This is not a DineX backup file.';
    }
    if ( ! isset( $data['tables'] ) || ! is_array( $data['tables'] ) || empty( $data['tables'] ) ) {
        return 'The backup has no tables.';
    }
    foreach ( array_keys( $data['tables'] ) as $t ) {
        if ( strpos( $t, $wpdb->prefix . 'qrrs_' ) !== 0 ) {
            return 'The backup contains an unexpected table name.';
        }
    }
    return '';
}

/** Apply a validated backup in one transaction. Returns true or an error message. */
function qrrs_restore_apply( $data ) {
    global $wpdb;
    $wpdb->query( 'START TRANSACTION' );
    try {
        foreach ( $data['tables'] as $table => $rows ) {
            $cols = $wpdb->get_col( "SHOW COLUMNS FROM `$table`" );
            if ( empty( $cols ) ) {
                continue;
            }
            if ( false === $wpdb->query( "DELETE FROM `$table`" ) ) {
                throw new Exception( 'Could not clear ' . $table . ': ' . $wpdb->last_error );
            }
            foreach ( (array) $rows as $row ) {
                $clean = array_intersect_key( (array) $row, array_flip( $cols ) );
                if ( empty( $clean ) ) continue;
                if ( false === $wpdb->insert( $table, $clean ) ) {
                    throw new Exception( 'Could not write a row to ' . $table . ': ' . $wpdb->last_error );
                }
            }
        }
        $wpdb->query( 'COMMIT' );
    } catch ( Exception $e ) {
        $wpdb->query( 'ROLLBACK' );
        return $e->getMessage();
    }
    foreach ( (array) ( $data['options'] ?? [] ) as $name => $value ) {
        if ( strpos( $name, 'qrrs_' ) === 0 ) {
            update_option( $name, $value, false );
        }
    }
    return true;
}

/** Step 1: upload and check. */
add_action( 'admin_post_qrrs_restore_upload', function () {
    if ( ! is_user_logged_in() || ! function_exists( 'qrrs_is_developer_admin' ) || ! qrrs_is_developer_admin() ) wp_die( 'Only the developer administrator can restore.' );
    check_admin_referer( 'qrrs_restore_upload' );
    $back = add_query_arg( [ 'tab' => 'backup' ], home_url( '/restaurant-dashboard/' ) );
    $f    = $_FILES['backup_file'] ?? null;
    if ( ! $f || UPLOAD_ERR_OK !== (int) $f['error'] ) {
        wp_safe_redirect( add_query_arg( 'restore_status', 'upload_failed', $back ) );
        exit;
    }
    if ( 'json' !== strtolower( pathinfo( $f['name'], PATHINFO_EXTENSION ) ) || (int) $f['size'] > 200 * 1024 * 1024 ) {
        wp_safe_redirect( add_query_arg( 'restore_status', 'bad_file', $back ) );
        exit;
    }
    $data = json_decode( (string) file_get_contents( $f['tmp_name'] ), true );
    $err  = qrrs_backup_validate( $data );
    if ( $err ) {
        set_transient( 'qrrs_restore_error_' . get_current_user_id(), $err, 5 * MINUTE_IN_SECONDS );
        wp_safe_redirect( add_query_arg( 'restore_status', 'invalid', $back ) );
        exit;
    }
    $name = 'pending-' . get_current_user_id() . '-' . time() . '.json';
    move_uploaded_file( $f['tmp_name'], qrrs_private_dir() . '/' . $name ) || copy( $f['tmp_name'], qrrs_private_dir() . '/' . $name );
    set_transient( 'qrrs_restore_pending_' . get_current_user_id(), $name, 30 * MINUTE_IN_SECONDS );
    wp_safe_redirect( add_query_arg( 'restore_status', 'preview', $back ) );
    exit;
} );

/** Step 2: confirm, save current data, apply. */
add_action( 'admin_post_qrrs_restore_run', function () {
    if ( ! is_user_logged_in() || ! function_exists( 'qrrs_is_developer_admin' ) || ! qrrs_is_developer_admin() ) wp_die( 'Only the developer administrator can restore.' );
    check_admin_referer( 'qrrs_restore_run' );
    $uid     = get_current_user_id();
    $back    = add_query_arg( [ 'tab' => 'backup' ], home_url( '/restaurant-dashboard/' ) );
    $name    = get_transient( 'qrrs_restore_pending_' . $uid );
    $confirm = trim( (string) ( $_POST['confirm_text'] ?? '' ) );
    if ( ! $name || 'RESTORE' !== $confirm ) {
        wp_safe_redirect( add_query_arg( 'restore_status', 'not_confirmed', $back ) );
        exit;
    }
    $path = qrrs_private_dir() . '/' . basename( $name );
    $data = is_file( $path ) ? json_decode( (string) file_get_contents( $path ), true ) : null;
    if ( qrrs_backup_validate( $data ) ) {
        wp_safe_redirect( add_query_arg( 'restore_status', 'invalid', $back ) );
        exit;
    }
    $pre = 'pre-restore-' . current_time( 'Ymd-His' ) . '.json';
    file_put_contents( qrrs_private_dir() . '/' . $pre, wp_json_encode( qrrs_backup_payload() ) );
    set_transient( 'qrrs_restore_prefile_' . $uid, $pre, 60 * MINUTE_IN_SECONDS );

    if ( function_exists( 'qrrs_audit' ) ) {
        qrrs_audit( 'restore_run', 'backup', 0, [ 'file' => $name ], 0 );
    }
    $result = qrrs_restore_apply( $data );
    delete_transient( 'qrrs_restore_pending_' . $uid );
    @unlink( $path );
    if ( true !== $result ) {
        set_transient( 'qrrs_restore_error_' . $uid, $result, 5 * MINUTE_IN_SECONDS );
        wp_safe_redirect( add_query_arg( 'restore_status', 'failed', $back ) );
        exit;
    }
    wp_safe_redirect( add_query_arg( 'restore_status', 'done', $back ) );
    exit;
} );

/** Download a pre-restore backup (name checked against the private folder). */
add_action( 'admin_post_qrrs_backup_file', function () {
    if ( ! is_user_logged_in() || ! function_exists( 'qrrs_is_developer_admin' ) || ! qrrs_is_developer_admin() ) wp_die( 'Not allowed.' );
    check_admin_referer( 'qrrs_backup_file' );
    $name = basename( (string) ( $_GET['file'] ?? '' ) );
    $path = qrrs_private_dir() . '/' . $name;
    if ( ! preg_match( '/^pre-restore-[0-9\-]+\.json$/', $name ) || ! is_file( $path ) ) wp_die( 'File not found.' );
    nocache_headers();
    header( 'Content-Type: application/json; charset=utf-8' );
    header( 'Content-Disposition: attachment; filename="' . $name . '"' );
    readfile( $path );
    exit;
} );

/** Restore section on the Backup page. */
function qrrs_restore_render() {
    if ( ! function_exists( 'qrrs_is_developer_admin' ) || ! qrrs_is_developer_admin() ) return;
    $uid    = get_current_user_id();
    $status = sanitize_key( $_GET['restore_status'] ?? '' );
    $msgs   = [
        'upload_failed' => [ 'err', 'Upload failed. Please choose the file again.' ],
        'bad_file'      => [ 'err', 'Please choose a .json backup file.' ],
        'invalid'       => [ 'err', 'This file is not a valid DineX backup.' ],
        'not_confirmed' => [ 'err', 'Restore was not started. You must type RESTORE exactly.' ],
        'failed'        => [ 'err', 'Restore failed. Nothing was changed.' ],
        'done'          => [ 'ok',  'Restore completed. The data is now from the backup.' ],
    ];
    $pre     = get_transient( 'qrrs_restore_prefile_' . $uid );
    $pending = get_transient( 'qrrs_restore_pending_' . $uid );
    ?>
    <div class="qrrs-bkp-card">
        <?php if ( isset( $msgs[ $status ] ) ) :
            [ $k, $txt ] = $msgs[ $status ];
            $cls        = ( 'ok' === $k ) ? 'qrrs-bkp-notice--ok' : 'qrrs-bkp-notice--err';
            $err_detail = get_transient( 'qrrs_restore_error_' . $uid );
            ?>
            <div class="qrrs-bkp-notice <?php echo esc_attr( $cls ); ?>">
                <?php echo esc_html( $txt ); ?>
                <?php if ( $err_detail && in_array( $status, [ 'failed', 'invalid' ], true ) ) : ?>
                    <span class="qrrs-bkp-notice-detail"><?php echo esc_html( $err_detail ); ?></span>
                <?php endif; ?>
            </div>
            <?php delete_transient( 'qrrs_restore_error_' . $uid ); ?>
        <?php endif; ?>

        <div class="qrrs-bkp-header">
            <div class="qrrs-bkp-title-wrap">
                <span class="qrrs-bkp-icon-badge qrrs-bkp-icon-badge--warn">
                    <span class="material-icons-outlined">restore</span>
                </span>
                <div>
                    <h3 class="qrrs-bkp-title">Restore</h3>
                    <p class="qrrs-bkp-desc">Restore replaces the restaurant data with the data in a backup file. Records that are not in the backup stay as they are.</p>
                </div>
            </div>
        </div>

        <?php if ( $pending && is_file( qrrs_private_dir() . '/' . basename( $pending ) ) ) :
            $pdata = json_decode( (string) file_get_contents( qrrs_private_dir() . '/' . basename( $pending ) ), true );
            $rec   = 0;
            foreach ( (array) ( $pdata['tables'] ?? [] ) as $rows ) {
                $rec += count( (array) $rows );
            }
            ?>
            <div class="qrrs-bkp-preview-box">
                <strong class="qrrs-bkp-preview-title">Check before you restore</strong>
                <ul class="qrrs-bkp-preview-list">
                    <li>Backup from: <?php echo esc_html( $pdata['site'] ?? '' ); ?></li>
                    <li>Created: <?php echo esc_html( $pdata['created_at'] ?? '' ); ?></li>
                    <li>Tables: <?php echo count( (array) ( $pdata['tables'] ?? [] ) ); ?>, records: <?php echo number_format_i18n( $rec ); ?></li>
                </ul>
            </div>

            <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
                <input type="hidden" name="action" value="qrrs_restore_run">
                <?php wp_nonce_field( 'qrrs_restore_run' ); ?>
                <div class="qrrs-bkp-field">
                    <label class="qrrs-bkp-label" for="qrrs_restore_confirm">Type RESTORE to confirm</label>
                    <input id="qrrs_restore_confirm" type="text" name="confirm_text" autocomplete="off" required class="qrrs-bkp-input">
                </div>
                <button type="submit" class="qrrs-bkp-btn-danger">
                    <span class="material-icons-outlined">warning</span>
                    <span>Restore now</span>
                </button>
            </form>
        <?php else : ?>
            <form method="post" enctype="multipart/form-data" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
                <input type="hidden" name="action" value="qrrs_restore_upload">
                <?php wp_nonce_field( 'qrrs_restore_upload' ); ?>
                <div class="qrrs-bkp-field">
                    <label class="qrrs-bkp-label" for="qrrs_backup_file">Choose a backup file (.json)</label>
                    <input id="qrrs_backup_file" type="file" name="backup_file" accept=".json,application/json" required class="qrrs-bkp-file-input">
                </div>
                <button type="submit" class="qrrs-bkp-btn-primary">
                    <span class="material-icons-outlined">fact_check</span>
                    <span>Check file</span>
                </button>
            </form>
        <?php endif; ?>

        <?php if ( $pre ) : ?>
            <div class="qrrs-bkp-prefile-bar">
                <span>Data saved before the last restore:</span>
                <a class="qrrs-bkp-link" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=qrrs_backup_file&file=' . rawurlencode( $pre ) ), 'qrrs_backup_file' ) ); ?>">Download pre-restore backup</a>
            </div>
        <?php endif; ?>
    </div>
    <?php
}
