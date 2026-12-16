<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Attendance time: the restaurant's local time (Bangladesh by default), not the server's.
 * A site can filter it with the 'qrrs_attendance_timezone' filter.
 */
function qrrs_att_tz() {
    return new DateTimeZone( apply_filters( 'qrrs_attendance_timezone', 'Asia/Dhaka' ) );
}
function qrrs_att_now() { return wp_date( 'Y-m-d H:i:s', null, qrrs_att_tz() ); }
function qrrs_att_today() { return wp_date( 'Y-m-d', null, qrrs_att_tz() ); }
function qrrs_att_month() { return wp_date( 'Y-m', null, qrrs_att_tz() ); }
function qrrs_att_date( $format, $ts = null ) { return wp_date( $format, $ts, qrrs_att_tz() ); }

/** The staff row of the logged-in user in this restaurant (null if none). */
function qrrs_my_staff_row( $restaurant_id ) {
    global $wpdb;
    return $wpdb->get_row( $wpdb->prepare(
        "SELECT * FROM {$wpdb->prefix}qrrs_staff WHERE user_id = %d AND restaurant_id = %d AND status = 'active' LIMIT 1",
        get_current_user_id(), intval( $restaurant_id ) ) );
}

add_action( 'admin_post_qrrs_att_self', function () {
    if ( ! is_user_logged_in() ) wp_die( 'Please log in.' );
    check_admin_referer( 'qrrs_att_self' );
    global $wpdb;
    $rid  = intval( $_POST['restaurant_id'] ?? 0 );
    $row  = qrrs_my_staff_row( $rid );
    $back = add_query_arg( [ 'tab' => 'attendance' ], home_url( '/restaurant-dashboard/' ) );
    if ( ! $row || ! qrrs_attendance_enabled( $rid ) ) { wp_safe_redirect( add_query_arg( 'at', 'off', $back ) ); exit; }
    $now   = qrrs_att_now();
    $today = qrrs_att_today();
    $open  = $wpdb->get_row( $wpdb->prepare(
        "SELECT * FROM {$wpdb->prefix}qrrs_attendance WHERE staff_id = %d AND work_date = %s ORDER BY id DESC LIMIT 1", $row->id, $today ) );
    if ( ( $_POST['do'] ?? '' ) === 'in' ) {
        if ( $open && empty( $open->check_out ) ) { wp_safe_redirect( add_query_arg( 'at', 'already_in', $back ) ); exit; }
        $wpdb->insert( $wpdb->prefix . 'qrrs_attendance', [
            'restaurant_id' => $rid, 'staff_id' => $row->id, 'work_date' => $today,
            'check_in' => $now, 'source' => 'self' ] );
        wp_safe_redirect( add_query_arg( 'at', 'in', $back ) ); exit;
    }
    if ( $open && empty( $open->check_out ) ) {
        $wpdb->update( $wpdb->prefix . 'qrrs_attendance', [ 'check_out' => $now ], [ 'id' => $open->id ] );
        wp_safe_redirect( add_query_arg( 'at', 'out', $back ) ); exit;
    }
    wp_safe_redirect( add_query_arg( 'at', 'not_in', $back ) ); exit;
} );

add_action( 'admin_post_qrrs_att_manual', function () {
    if ( ! is_user_logged_in() ) wp_die( 'Not allowed.' );
    check_admin_referer( 'qrrs_att_manual' );
    global $wpdb;
    $rid  = intval( $_POST['restaurant_id'] ?? 0 );
    if ( ! function_exists( 'qrrs_hr_user_can' ) || ! qrrs_hr_user_can( 'hr.attendance', $rid ) ) wp_die( 'Not allowed.' );
    $sid  = intval( $_POST['staff_id'] ?? 0 );
    $date = sanitize_text_field( $_POST['work_date'] ?? '' );
    $in   = sanitize_text_field( $_POST['check_in'] ?? '' );
    $out  = sanitize_text_field( $_POST['check_out'] ?? '' );
    $back = add_query_arg( [ 'tab' => 'accounts', 'acc' => 'hr' ], home_url( '/restaurant-dashboard/' ) );
    $ok   = preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) && preg_match( '/^\d{2}:\d{2}$/', $in );
    if ( ! $ok || ! $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}qrrs_staff WHERE id = %d AND restaurant_id = %d", $sid, $rid ) ) ) {
        wp_safe_redirect( add_query_arg( 'at_status', 'bad', $back ) ); exit;
    }
    $wpdb->insert( $wpdb->prefix . 'qrrs_attendance', [
        'restaurant_id' => $rid, 'staff_id' => $sid, 'work_date' => $date,
        'check_in' => $date . ' ' . $in . ':00',
        'check_out' => preg_match( '/^\d{2}:\d{2}$/', $out ) ? $date . ' ' . $out . ':00' : null,
        'source' => 'manual', 'note' => substr( sanitize_text_field( $_POST['note'] ?? '' ), 0, 255 ) ] );
    if ( function_exists( 'qrrs_audit' ) ) qrrs_audit( 'attendance_manual', 'staff', $sid, [ 'date' => $date ], $rid );
    wp_safe_redirect( add_query_arg( 'at_status', 'saved', $back ) ); exit;
} );

/** The self check-in and check-out card, for staff on the Attendance page. */
function qrrs_att_self_render( $restaurant_id ) {
    global $wpdb;
    $rid = intval( $restaurant_id );
    $me  = qrrs_my_staff_row( $rid );
    $st  = sanitize_key( $_GET['at'] ?? '' );
    $msg = [
        'in'         => 'Checked in.',
        'out'        => 'Checked out. Have a good rest!',
        'already_in' => 'You are already checked in.',
        'not_in'     => 'Check in first.',
        'off'        => 'Attendance is not on for this restaurant.',
    ];
    echo '<div class="qrrs-hr-panel qrrs-hr-panel--narrow">';
    echo '<div class="qrrs-hr-sec-title">My attendance</div>';
    if ( isset( $msg[ $st ] ) ) {
        echo '<div class="qrrs-acc-alert success">' . esc_html( $msg[ $st ] ) . '</div>';
    }
    if ( ! $me ) {
        echo '<p class="qrrs-hr-sec-sub">Your account is not linked to a staff record.</p></div>';
        return;
    }
    if ( ! qrrs_attendance_enabled( $rid ) ) {
        echo '<p class="qrrs-hr-sec-sub">Attendance is not on. The manager records it.</p></div>';
        return;
    }
    $today  = qrrs_att_today();
    $open   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}qrrs_attendance WHERE staff_id = %d AND work_date = %s ORDER BY id DESC LIMIT 1", $me->id, $today ) );
    $in_now = $open && empty( $open->check_out );
    echo '<div class="qrrs-hr-sec-sub">Today: ' . esc_html( qrrs_att_date( 'd M Y', time() ) ) . '</div>';
    if ( $open ) {
        echo '<div class="qrrs-hr-footnote">In: <strong>' . esc_html( qrrs_att_date( 'h:i A', strtotime( $open->check_in ) ) ) . '</strong>'
            . ( $open->check_out ? ' · Out: <strong>' . esc_html( qrrs_att_date( 'h:i A', strtotime( $open->check_out ) ) ) . '</strong>' : ' · <span class="qrrs-hr-badge qrrs-hr-badge--ok">working now</span>' )
            . '</div>';
    }
    echo '<div class="qrrs-hr-inline-form">';
    echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="inline-form">';
    echo '<input type="hidden" name="action" value="qrrs_att_self"><input type="hidden" name="restaurant_id" value="' . $rid . '"><input type="hidden" name="do" value="in">';
    wp_nonce_field( 'qrrs_att_self' );
    echo '<button type="submit" class="qrrs-hr-btn-green att-manual-btn' . ( $in_now ? ' qrrs-hr-btn-disabled' : '' ) . '" ' . ( $in_now ? 'disabled' : '' ) . '>Check in</button></form>';
    echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="inline-form">';
    echo '<input type="hidden" name="action" value="qrrs_att_self"><input type="hidden" name="restaurant_id" value="' . $rid . '"><input type="hidden" name="do" value="out">';
    wp_nonce_field( 'qrrs_att_self' );
    echo '<button type="submit" class="qrrs-hr-btn-red att-manual-btn' . ( $in_now ? '' : ' qrrs-hr-btn-disabled' ) . '" ' . ( $in_now ? '' : 'disabled' ) . '>Check out</button></form>';
    echo '</div></div>';
}

/** Monthly report, and the manual entry form, for the manager. */
function qrrs_att_report_render( $restaurant_id ) {
    global $wpdb;
    $rid   = intval( $restaurant_id );
    $month = preg_match( '/^\d{4}-\d{2}$/', $_GET['att_month'] ?? '' ) ? $_GET['att_month'] : qrrs_att_month();
    $one   = intval( $_GET['att_staff'] ?? 0 );
    if ( $one > 0 ) { qrrs_att_staff_detail( $rid, $one, $month ); return; }

    $from   = $month . '-01';
    $to     = gmdate( 'Y-m-t', strtotime( $from ) );
    $staff  = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}qrrs_staff WHERE restaurant_id = %d AND status = 'active' ORDER BY id", $rid ) );
    $recs   = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}qrrs_attendance WHERE restaurant_id = %d AND work_date BETWEEN %s AND %s", $rid, $from, $to ) );
    $leaves = $wpdb->get_results( $wpdb->prepare( "SELECT staff_id, start_date, end_date FROM {$wpdb->prefix}qrrs_leaves WHERE restaurant_id = %d AND end_date >= %s AND start_date <= %s", $rid, $from, $to ) );
    $by     = [];
    foreach ( $recs as $r ) { $by[ $r->staff_id ][] = $r; }

    // Property / Restaurant name (safe against unknown column names)
    $prop_name = '';
    if ( function_exists( 'qrrs_get_restaurant' ) ) {
        $rest = qrrs_get_restaurant( $rid );
        if ( is_object( $rest ) ) {
            foreach ( [ 'name', 'restaurant_name', 'property_name', 'title', 'business_name' ] as $col ) {
                if ( ! empty( $rest->$col ) ) {
                    $prop_name = (string) $rest->$col;
                    break;
                }
            }
        } elseif ( is_array( $rest ) ) {
            foreach ( [ 'name', 'restaurant_name', 'property_name', 'title', 'business_name' ] as $col ) {
                if ( ! empty( $rest[ $col ] ) ) {
                    $prop_name = (string) $rest[ $col ];
                    break;
                }
            }
        }
    }

    if ( $prop_name === '' ) {
        $row_rest = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}qrrs_restaurants WHERE id = %d LIMIT 1", $rid ), ARRAY_A );
        if ( is_array( $row_rest ) ) {
            foreach ( [ 'name', 'restaurant_name', 'property_name', 'title', 'business_name' ] as $col ) {
                if ( ! empty( $row_rest[ $col ] ) ) {
                    $prop_name = (string) $row_rest[ $col ];
                    break;
                }
            }
        }
    }

    if ( $prop_name === '' ) {
        $prop_name = (string) get_bloginfo( 'name' );
    }
    ?>
    <div class="qrrs-hr-panel">
        <div class="qrrs-hr-sec-head">
            <div>
                <div class="qrrs-hr-sec-title">Attendance report</div>
                <div class="qrrs-hr-sec-sub">Days present, hours worked and leave for the month.</div>
            </div>
            <form method="get" class="qrrs-hr-inline-form">
                <input type="hidden" name="tab" value="accounts"><input type="hidden" name="acc" value="hr">
                <input type="month" name="att_month" value="<?php echo esc_attr( $month ); ?>" class="qrrs-hr-input qrrs-hr-input--auto" aria-label="Attendance month">
                <button type="submit" class="qrrs-hr-btn-dark">Show</button>
            </form>
        </div>

        <div class="qrrs-hr-actions-end">
            <?php if ( function_exists( 'qrrs_export_buttons' ) ) {
                qrrs_export_buttons( 'att-report-table', 'Attendance report', 'Month: ' . $month, 'attendance-' . $month );
            } ?>
            <button type="button" onclick="window.print()" class="qrrs-hr-btn-outline">Print</button>
        </div>

        <div class="qrrs-acc-table-responsive">
            <table id="att-report-table" class="qrrs-acc-table">
                <thead>
                    <tr>
                        <th>Staff</th>
                        <th>Days present</th>
                        <th>Hours</th>
                        <th>Leave days</th>
                        <th class="text-right">Actions</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ( $staff as $s ) :
                    $days = []; $mins = 0;
                    foreach ( $by[ $s->id ] ?? [] as $r ) {
                        $days[ substr( $r->work_date, 0, 10 ) ] = true;
                        if ( $r->check_out ) $mins += max( 0, ( strtotime( $r->check_out ) - strtotime( $r->check_in ) ) / 60 );
                    }
                    $lv = 0;
                    foreach ( $leaves as $l ) {
                        if ( (int) $l->staff_id !== (int) $s->id ) continue;
                        $a = max( strtotime( $l->start_date ), strtotime( $from ) );
                        $b = min( strtotime( $l->end_date ), strtotime( $to ) );
                        if ( $b >= $a ) $lv += (int) ( ( $b - $a ) / DAY_IN_SECONDS ) + 1;
                    }
                    $name    = function_exists( 'qrrs_staff_display_name' ) ? qrrs_staff_display_name( $s ) : ( 'Staff #' . $s->id );
                    $role    = $s->role ?? ( $s->designation ?? ( $s->position ?? ( $s->role_title ?? '—' ) ) );
                    $contact = $s->phone ?? ( $s->mobile ?? ( $s->contact ?? ( $s->email ?? '—' ) ) );
                    ?>
                    <tr>
                        <td class="qrrs-sup-name"><?php echo esc_html( $name ); ?></td>
                        <td><?php echo count( $days ); ?></td>
                        <td><?php echo esc_html( number_format( $mins / 60, 1 ) ); ?> h</td>
                        <td><?php echo intval( $lv ); ?></td>
                        <td class="text-right">
                            <div class="qrrs-hr-act-group">
                                <button type="button" class="qrrs-hr-btn-blue att-act"
                                    data-act="view"
                                    data-id="<?php echo intval( $s->id ); ?>"
                                    data-name="<?php echo esc_attr( $name ); ?>"
                                    data-property="<?php echo esc_attr( $prop_name ); ?>"
                                    data-role="<?php echo esc_attr( $role ); ?>"
                                    data-contact="<?php echo esc_attr( $contact ); ?>"
                                    data-month="<?php echo esc_attr( $month ); ?>">👁 View</button>

                                <button type="button" class="qrrs-hr-btn-green att-act"
                                    data-act="print"
                                    data-id="<?php echo intval( $s->id ); ?>"
                                    data-name="<?php echo esc_attr( $name ); ?>"
                                    data-property="<?php echo esc_attr( $prop_name ); ?>"
                                    data-role="<?php echo esc_attr( $role ); ?>"
                                    data-contact="<?php echo esc_attr( $contact ); ?>"
                                    data-month="<?php echo esc_attr( $month ); ?>">🖨 Print</button>

                                <button type="button" class="qrrs-hr-btn-orange att-act"
                                    data-act="pdf"
                                    data-id="<?php echo intval( $s->id ); ?>"
                                    data-name="<?php echo esc_attr( $name ); ?>"
                                    data-property="<?php echo esc_attr( $prop_name ); ?>"
                                    data-role="<?php echo esc_attr( $role ); ?>"
                                    data-contact="<?php echo esc_attr( $contact ); ?>"
                                    data-month="<?php echo esc_attr( $month ); ?>">📄 PDF</button>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
                <?php if ( empty( $staff ) ) : ?>
                    <tr>
                        <td colspan="5" class="qrrs-acc-empty">
                            <div class="empty-title">No active staff yet</div>
                        </td>
                    </tr>
                <?php endif; ?>
                </tbody>
            </table>
        </div>

        <?php foreach ( $staff as $__s ) : ?>
            <div id="att-detail-<?php echo intval( $__s->id ); ?>" class="qrrs-hide"><?php echo qrrs_att_staff_table_html( $rid, $__s, $month, 'att-tbl-' . intval( $__s->id ) ); ?></div>
        <?php endforeach; ?>

        <script>
        document.addEventListener('click', function (e) {
            var b = e.target.closest('.att-act');
            if (!b) return;
            var meta = {
                id: b.getAttribute('data-id'),
                name: b.getAttribute('data-name') || '',
                property: b.getAttribute('data-property') || '',
                role: b.getAttribute('data-role') || '—',
                contact: b.getAttribute('data-contact') || '—',
                month: b.getAttribute('data-month') || ''
            };
            var act = b.getAttribute('data-act');
            if (act === 'view') attView(meta);
            else if (act === 'print') attPrint(meta);
            else if (act === 'pdf') attPdf(meta);
        });

        function escHtml(str) {
            return String(str || '').replace(/[&<>"']/g, function (m) {
                return ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[m];
            });
        }

        function attMetaCardHtml(meta) {
            return '<div class="print-meta-box">'
                + '<div class="print-meta-top">'
                + '<div><div class="print-doc-title">Staff Attendance Sheet</div><div class="print-sub">Month: ' + escHtml(meta.month) + '</div></div>'
                + '<div class="print-prop">' + escHtml(meta.property) + '</div>'
                + '</div>'
                + '<div class="print-meta-grid">'
                + '<div><strong>Name:</strong> ' + escHtml(meta.name) + '</div>'
                + '<div><strong>Property:</strong> ' + escHtml(meta.property) + '</div>'
                + '<div><strong>Role:</strong> ' + escHtml(meta.role) + '</div>'
                + '<div><strong>Contact:</strong> ' + escHtml(meta.contact) + '</div>'
                + '</div>'
                + '</div>';
        }

        function attView(meta) {
            var src = document.getElementById('att-detail-' + meta.id);
            if (!src) return;
            var bd = document.getElementById('att-modal');
            if (!bd) {
                bd = document.createElement('div');
                bd.id = 'att-modal';
                bd.className = 'qrrs-hr-modal-overlay';
                bd.innerHTML = '<div class="qrrs-hr-modal-card">'
                    + '<button type="button" class="qrrs-hr-modal-close" aria-label="Close">×</button>'
                    + '<div class="qrrs-hr-modal-title"></div>'
                    + '<div class="qrrs-hr-modal-body"></div>'
                    + '</div>';
                document.body.appendChild(bd);
                bd.addEventListener('click', function (e) {
                    if (e.target === bd) bd.classList.remove('is-open');
                });
                bd.querySelector('.qrrs-hr-modal-close').addEventListener('click', function () {
                    bd.classList.remove('is-open');
                });
            }
            bd.querySelector('.qrrs-hr-modal-title').textContent = meta.name + ' · Attendance' + (meta.month ? ' (' + meta.month + ')' : '');
            bd.querySelector('.qrrs-hr-modal-body').innerHTML = src.innerHTML;
            bd.classList.add('is-open');
        }

        function attPrint(meta) {
            var src = document.getElementById('att-detail-' + meta.id);
            if (!src) return;
            var w = window.open('', '_blank');
            if (!w) { alert('Allow pop-ups to print.'); return; }
            var css = ''
                + '@page { size: A4 portrait; margin: 7mm 9mm; }'
                + '* { box-sizing: border-box; page-break-inside: avoid; break-inside: avoid; }'
                + 'html, body { width: 100%; height: auto; margin: 0; padding: 0; font-family: Arial, Helvetica, sans-serif; color: #0f172a; font-size: 9.5px; line-height: 1.2; background: #fff; }'
                + '.print-meta-box { border: 1px solid #cbd5e1; border-radius: 6px; padding: 7px 10px; margin-bottom: 7px; background: #f8fafc; }'
                + '.print-meta-top { display: flex; justify-content: space-between; align-items: center; border-bottom: 1px solid #e2e8f0; padding-bottom: 5px; margin-bottom: 5px; }'
                + '.print-doc-title { font-size: 13px; font-weight: 700; color: #0f172a; }'
                + '.print-sub { font-size: 9.5px; color: #475569; }'
                + '.print-prop { font-size: 11px; font-weight: 700; color: #1e293b; text-align: right; }'
                + '.print-meta-grid { display: grid; grid-template-columns: repeat(2, 1fr); gap: 3px 12px; font-size: 9.5px; color: #1e293b; }'
                + 'table { width: 100%; border-collapse: collapse; font-size: 8.8px; line-height: 1.15; }'
                + 'th, td { border: 1px solid #cbd5e1; padding: 2.2px 6px; text-align: left; }'
                + 'th { background: #f1f5f9; font-weight: 700; color: #0f172a; }'
                + 'tr { height: auto; }'
                + '.qrrs-hr-row-muted td { color: #64748b; }'
                + '.qrrs-hr-totals-row { display: flex; gap: 8px; flex-wrap: wrap; margin-top: 7px; padding-top: 6px; border-top: 1px solid #cbd5e1; font-weight: 700; font-size: 9.5px; }'
                + '.qrrs-hr-totals-row span { background: #f8fafc; border: 1px solid #cbd5e1; padding: 3px 8px; border-radius: 5px; }';

            w.document.write(
                '<!DOCTYPE html><html><head><meta charset="utf-8">'
                + '<title></title>'
                + '<style>' + css + '</style></head><body>'
                + attMetaCardHtml(meta)
                + src.innerHTML
                + '<script>window.onload=function(){ setTimeout(function(){ window.print(); }, 120); };<\/script>'
                + '</body></html>'
            );
            w.document.close();
        }

        function attPdf(meta) {
            if (typeof qrrsExportPDF !== 'function') { alert('PDF tool is loading. Try again in a moment.'); return; }
            var src = document.getElementById('att-tbl-' + meta.id);
            if (!src) return;
            var holder = document.getElementById('att-pdf-holder');
            if (!holder) {
                holder = document.createElement('div');
                holder.id = 'att-pdf-holder';
                holder.className = 'qrrs-hr-pdf-holder';
                document.body.appendChild(holder);
            }
            holder.innerHTML = attMetaCardHtml(meta);
            var copy = src.cloneNode(true);
            copy.id = 'att-pdf-tbl';
            holder.appendChild(copy);
            var sub = meta.property + ' | ' + meta.role + ' | ' + meta.contact + ' | Month: ' + meta.month;
            qrrsExportPDF('att-pdf-tbl', 'Attendance: ' + meta.name, sub, 'attendance-' + String(meta.name).replace(/\s+/g, '-') + '-' + meta.month);
        }
        </script>
    </div>
    <?php
}

/** Manager's manual entry (used when attendance is off, or for a missed day). */
function qrrs_att_manual_render( $restaurant_id ) {
    $rid   = intval( $restaurant_id );
    $staff = qrrs_staff_list_for_pick( $rid );
    $st    = sanitize_key( $_GET['at_status'] ?? '' );
    ?>
    <div class="qrrs-hr-panel">
        <div class="qrrs-hr-sec-title">Add attendance by hand</div>
        <div class="qrrs-hr-sec-sub">For a missed day, or when attendance is off.</div>
        <?php if ( $st === 'saved' ) : ?>
            <div class="qrrs-acc-alert success">Attendance saved.</div>
        <?php endif; ?>
        <?php if ( $st === 'bad' ) : ?>
            <div class="qrrs-acc-alert error">Check the staff, the date and the check-in time.</div>
        <?php endif; ?>
        <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="qrrs-hr-form-grid">
            <input type="hidden" name="action" value="qrrs_att_manual">
            <input type="hidden" name="restaurant_id" value="<?php echo $rid; ?>">
            <?php wp_nonce_field( 'qrrs_att_manual' ); ?>
            <label class="qrrs-hr-label">Staff
                <select name="staff_id" required class="qrrs-hr-input">
                    <?php foreach ( $staff as $s ) : ?><option value="<?php echo intval( $s->id ); ?>"><?php echo esc_html( $s->label ); ?></option><?php endforeach; ?>
                </select>
            </label>
            <label class="qrrs-hr-label">Date
                <input type="date" name="work_date" required value="<?php echo esc_attr( qrrs_att_today() ); ?>" class="qrrs-hr-input">
            </label>
            <label class="qrrs-hr-label">Check in
                <input type="time" name="check_in" required class="qrrs-hr-input">
            </label>
            <label class="qrrs-hr-label">Check out
                <input type="time" name="check_out" class="qrrs-hr-input">
            </label>
            <label class="qrrs-hr-label">Note
                <input type="text" name="note" maxlength="255" class="qrrs-hr-input">
            </label>
            <div><button type="submit" class="qrrs-hr-btn-green">Save</button></div>
        </form>
    </div>
    <?php
}

/** Active staff for a dropdown, with a readable label. */
function qrrs_staff_list_for_pick( $restaurant_id ) {
    global $wpdb;
    $rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}qrrs_staff WHERE restaurant_id = %d AND status = 'active' ORDER BY id", intval( $restaurant_id ) ) );
    foreach ( $rows as $r ) {
        $r->label = function_exists( 'qrrs_staff_display_name' ) ? qrrs_staff_display_name( $r ) : ( 'Staff #' . $r->id );
    }
    return $rows;
}

/** One staff member, every day of the month: check in, check out, hours, source and leave. */
function qrrs_att_staff_detail( $restaurant_id, $staff_id, $month ) {
    global $wpdb;
    $rid  = intval( $restaurant_id );
    $row  = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}qrrs_staff WHERE id = %d AND restaurant_id = %d", intval( $staff_id ), $rid ) );
    $back = add_query_arg( [ 'tab' => 'accounts', 'acc' => 'hr', 'att_month' => $month ], home_url( '/restaurant-dashboard/' ) );
    if ( ! $row ) { echo '<p>Staff not found. <a href="' . esc_url( $back ) . '">Back</a></p>'; return; }
    $name   = function_exists( 'qrrs_staff_display_name' ) ? qrrs_staff_display_name( $row ) : ( 'Staff #' . $row->id );
    $from   = $month . '-01';
    $to     = gmdate( 'Y-m-t', strtotime( $from ) );
    $recs   = $wpdb->get_results( $wpdb->prepare(
        "SELECT * FROM {$wpdb->prefix}qrrs_attendance WHERE staff_id = %d AND work_date BETWEEN %s AND %s ORDER BY check_in ASC", intval( $row->id ), $from, $to ) );
    $leaves = $wpdb->get_results( $wpdb->prepare(
        "SELECT leave_type_id, start_date, end_date FROM {$wpdb->prefix}qrrs_leaves WHERE staff_id = %d AND end_date >= %s AND start_date <= %s", intval( $row->id ), $from, $to ) );
    $types  = [];
    foreach ( qrrs_leave_types_get( $rid ) as $t ) { $types[ $t['id'] ] = $t['name']; }
    $by     = [];
    foreach ( $recs as $r ) { $by[ substr( $r->work_date, 0, 10 ) ][] = $r; }
    $src    = [ 'qr' => 'QR', 'self' => 'Self', 'manual' => 'Manual' ];
    $total_min = 0; $days_present = 0; $leave_days = 0;
    ?>
    <div class="qrrs-hr-panel">
        <div class="qrrs-hr-sec-head">
            <div>
                <div class="qrrs-hr-sec-title"><?php echo esc_html( $name ); ?></div>
                <div class="qrrs-hr-sec-sub">Attendance for <?php echo esc_html( $month ); ?></div>
            </div>
            <a href="<?php echo esc_url( $back ); ?>" class="qrrs-hr-btn-outline">← Back to report</a>
        </div>
        <?php
        if ( function_exists( 'qrrs_export_buttons' ) ) {
            qrrs_export_buttons( 'att-staff-table', 'Attendance: ' . $name, 'Month: ' . $month, 'attendance-' . sanitize_title( $name ) . '-' . $month );
        }
        ?>
        <div class="qrrs-hr-actions-end">
            <button type="button" onclick="window.print()" class="qrrs-hr-btn-outline">Print</button>
        </div>
        <div class="qrrs-acc-table-responsive">
            <table id="att-staff-table" class="qrrs-acc-table">
                <thead>
                    <tr>
                        <th>Date</th>
                        <th>Check in</th>
                        <th>Check out</th>
                        <th>Hours</th>
                        <th>Source</th>
                        <th>Leave</th>
                    </tr>
                </thead>
                <tbody>
                <?php
                $days = (int) gmdate( 't', strtotime( $from ) );
                for ( $d = 1; $d <= $days; $d++ ) :
                    $date = $month . '-' . str_pad( $d, 2, '0', STR_PAD_LEFT );
                    $dayrecs = $by[ $date ] ?? [];
                    $leave_name = '';
                    foreach ( $leaves as $l ) {
                        if ( $date >= $l->start_date && $date <= $l->end_date ) { $leave_name = $types[ $l->leave_type_id ] ?? $l->leave_type_id; $leave_days++; break; }
                    }
                    if ( ! empty( $dayrecs ) ) $days_present++;
                    if ( empty( $dayrecs ) ) : ?>
                    <tr class="qrrs-hr-row-muted">
                        <td><?php echo esc_html( qrrs_att_date( 'd M (D)', strtotime( $date ) ) ); ?></td>
                        <td>—</td><td>—</td><td>—</td><td>—</td>
                        <td><?php echo $leave_name !== '' ? esc_html( $leave_name ) : '—'; ?></td>
                    </tr>
                    <?php else : foreach ( $dayrecs as $r ) :
                        $mins = $r->check_out ? max( 0, ( strtotime( $r->check_out ) - strtotime( $r->check_in ) ) / 60 ) : 0;
                        $total_min += $mins; ?>
                    <tr>
                        <td><?php echo esc_html( qrrs_att_date( 'd M (D)', strtotime( $date ) ) ); ?></td>
                        <td><?php echo esc_html( qrrs_att_date( 'h:i A', strtotime( $r->check_in ) ) ); ?></td>
                        <td><?php echo $r->check_out ? esc_html( qrrs_att_date( 'h:i A', strtotime( $r->check_out ) ) ) : '<span class="qrrs-hr-badge qrrs-hr-badge--ok">working</span>'; ?></td>
                        <td><?php echo esc_html( number_format( $mins / 60, 2 ) ); ?></td>
                        <td><?php echo esc_html( $src[ $r->source ] ?? $r->source ); ?></td>
                        <td><?php echo $leave_name !== '' ? esc_html( $leave_name ) : '—'; ?></td>
                    </tr>
                    <?php endforeach; endif;
                endfor; ?>
                </tbody>
            </table>
        </div>
        <div class="qrrs-hr-totals-row">
            <span>Days present: <?php echo intval( $days_present ); ?></span>
            <span>Total hours: <?php echo esc_html( number_format( $total_min / 60, 2 ) ); ?></span>
            <span>Leave days: <?php echo intval( $leave_days ); ?></span>
        </div>
    </div>
    <?php
}

/** The month table and totals for one staff member, as HTML (used in the popup, print and PDF). */
function qrrs_att_staff_table_html( $restaurant_id, $row, $month, $table_id ) {
    global $wpdb;
    $rid  = intval( $restaurant_id );
    $from = $month . '-01';
    $to   = gmdate( 'Y-m-t', strtotime( $from ) );
    $recs = $wpdb->get_results( $wpdb->prepare(
        "SELECT * FROM {$wpdb->prefix}qrrs_attendance WHERE staff_id = %d AND work_date BETWEEN %s AND %s ORDER BY check_in ASC", intval( $row->id ), $from, $to ) );
    $leaves = $wpdb->get_results( $wpdb->prepare(
        "SELECT leave_type_id, start_date, end_date FROM {$wpdb->prefix}qrrs_leaves WHERE staff_id = %d AND end_date >= %s AND start_date <= %s", intval( $row->id ), $from, $to ) );
    $types = [];
    foreach ( qrrs_leave_types_get( $rid ) as $t ) { $types[ $t['id'] ] = $t['name']; }
    $by = [];
    foreach ( $recs as $r ) { $by[ substr( $r->work_date, 0, 10 ) ][] = $r; }
    $src = [ 'qr' => 'QR', 'self' => 'Self', 'manual' => 'Manual' ];
    $total_min = 0; $days_present = 0; $leave_days = 0;
    ob_start();
    ?>
    <table id="<?php echo esc_attr( $table_id ); ?>" class="qrrs-acc-table">
        <thead>
            <tr>
                <th>Date</th>
                <th>Check in</th>
                <th>Check out</th>
                <th>Hours</th>
                <th>Source</th>
                <th>Leave</th>
            </tr>
        </thead>
        <tbody>
        <?php
        $days = (int) gmdate( 't', strtotime( $from ) );
        for ( $d = 1; $d <= $days; $d++ ) :
            $date = $month . '-' . str_pad( $d, 2, '0', STR_PAD_LEFT );
            $dayrecs = $by[ $date ] ?? [];
            $leave_name = '';
            foreach ( $leaves as $l ) {
                if ( $date >= $l->start_date && $date <= $l->end_date ) { $leave_name = $types[ $l->leave_type_id ] ?? $l->leave_type_id; $leave_days++; break; }
            }
            if ( ! empty( $dayrecs ) ) $days_present++;
            if ( empty( $dayrecs ) ) : ?>
            <tr class="qrrs-hr-row-muted">
                <td><?php echo esc_html( qrrs_att_date( 'd M (D)', strtotime( $date ) ) ); ?></td>
                <td>—</td><td>—</td><td>—</td><td>—</td>
                <td><?php echo $leave_name !== '' ? esc_html( $leave_name ) : '—'; ?></td>
            </tr>
            <?php else : foreach ( $dayrecs as $r ) :
                $mins = $r->check_out ? max( 0, ( strtotime( $r->check_out ) - strtotime( $r->check_in ) ) / 60 ) : 0;
                $total_min += $mins; ?>
            <tr>
                <td><?php echo esc_html( qrrs_att_date( 'd M (D)', strtotime( $date ) ) ); ?></td>
                <td><?php echo esc_html( qrrs_att_date( 'h:i A', strtotime( $r->check_in ) ) ); ?></td>
                <td><?php echo $r->check_out ? esc_html( qrrs_att_date( 'h:i A', strtotime( $r->check_out ) ) ) : 'working'; ?></td>
                <td><?php echo esc_html( number_format( $mins / 60, 2 ) ); ?></td>
                <td><?php echo esc_html( $src[ $r->source ] ?? $r->source ); ?></td>
                <td><?php echo $leave_name !== '' ? esc_html( $leave_name ) : '—'; ?></td>
            </tr>
            <?php endforeach; endif;
        endfor; ?>
        </tbody>
    </table>
    <div class="qrrs-hr-totals-row">
        <span>Days present: <?php echo intval( $days_present ); ?></span>
        <span>Total hours: <?php echo esc_html( number_format( $total_min / 60, 2 ) ); ?></span>
        <span>Leave days: <?php echo intval( $leave_days ); ?></span>
    </div>
    <?php
    return ob_get_clean();
}
