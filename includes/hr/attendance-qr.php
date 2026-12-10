<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * QR attendance.
 *  - The manager's Attendance page shows a QR code. A new QR is made every 55 seconds.
 *  - Each QR is valid for 60 seconds and works once.
 *  - The staff member logs in, opens Attendance and scans the QR with the camera.
 *  - First scan of the day = check in. Second scan = check out. Times are the server's time.
 */

define( 'QRRS_ATT_TTL', 60 );
define( 'QRRS_ATT_PREFIX', 'QRRS-ATT:' );

/** Manager: make a new one-time token for this restaurant. */
add_action( 'wp_ajax_qrrs_att_token', function () {
    check_ajax_referer( 'qr_order_nonce', 'security' );
    if ( ! is_user_logged_in() || ! function_exists( 'qrrs_inventory_can_manage' ) || ! qrrs_inventory_can_manage() ) {
        wp_send_json_error( 'Only a manager can show the attendance QR.' );
    }
    $rid = intval( qrrs_inventory_get_active_restaurant_id() );
    if ( $rid <= 0 ) wp_send_json_error( 'Select a restaurant first.' );
    $ts = time();
    $pc_ms = intval( $_POST['client_ms'] ?? 0 );
    if ( $pc_ms > 0 ) {
        $pc = (int) floor( $pc_ms / 1000 );
        if ( abs( $pc - time() ) > 300 ) {
            wp_send_json_error( 'The clock on this PC is more than 5 minutes off. Fix the PC time, then reload this page.' );
        }
        $ts = $pc;
    }
    $token = wp_generate_password( 24, false, false );
    set_transient( 'qrrs_att_' . $token, [ 'rid' => $rid, 'ts' => $ts ], QRRS_ATT_TTL );
    wp_send_json_success( [ 'token' => $token, 'ttl' => QRRS_ATT_TTL, 'pc_time' => wp_date( 'h:i:s A', $ts, qrrs_att_tz() ) ] );
} );

/** Staff: scan a QR and record check in or check out. */
add_action( 'wp_ajax_qrrs_att_scan', function () {
    check_ajax_referer( 'qr_order_nonce', 'security' );
    if ( ! is_user_logged_in() ) wp_send_json_error( 'Please log in again.' );
    global $wpdb;
    $token   = sanitize_text_field( wp_unslash( $_POST['token'] ?? '' ) );
    $payload = $token ? get_transient( 'qrrs_att_' . $token ) : false;
    if ( ! $payload ) wp_send_json_error( 'This QR has expired. Scan the new QR.' );
    delete_transient( 'qrrs_att_' . $token );
    $rid = is_array( $payload ) ? intval( $payload['rid'] ) : intval( $payload );
    $ts  = is_array( $payload ) && ! empty( $payload['ts'] ) ? (int) $payload['ts'] : time();

    $me = function_exists( 'qrrs_my_staff_row' ) ? qrrs_my_staff_row( $rid ) : null;
    if ( ! $me ) wp_send_json_error( 'Your account is not linked to this restaurant.' );
    if ( ! function_exists( 'qrrs_attendance_enabled' ) || ! qrrs_attendance_enabled( $rid ) ) wp_send_json_error( 'Attendance is not on for this restaurant.' );

    $now   = wp_date( 'Y-m-d H:i:s', $ts, qrrs_att_tz() );
    $today = wp_date( 'Y-m-d', $ts, qrrs_att_tz() );
    $open  = $wpdb->get_row( $wpdb->prepare(
        "SELECT * FROM {$wpdb->prefix}qrrs_attendance WHERE staff_id = %d AND work_date = %s ORDER BY id DESC LIMIT 1", $me->id, $today ) );

    if ( $open && empty( $open->check_out ) ) {
        $wpdb->update( $wpdb->prefix . 'qrrs_attendance', [ 'check_out' => $now, 'source' => 'qr' ], [ 'id' => $open->id ] );
        wp_send_json_success( [ 'msg' => 'Checked out at ' . qrrs_att_date( 'h:i A', $ts ) . '. Have a good rest!' ] );
    }
    if ( $open ) wp_send_json_error( 'You have already checked out today.' );

    $wpdb->insert( $wpdb->prefix . 'qrrs_attendance', [
        'restaurant_id' => $rid, 'staff_id' => $me->id, 'work_date' => $today, 'check_in' => $now, 'source' => 'qr' ] );
    wp_send_json_success( [ 'msg' => 'Checked in at ' . qrrs_att_date( 'h:i A', $ts ) . '.' ] );
} );

/** Manager panel: the QR code that staff scan. Shown only to a manager or admin. */
function qrrs_att_manager_qr_render( $restaurant_id ) {
    if ( ! function_exists( 'qrrs_inventory_can_manage' ) || ! qrrs_inventory_can_manage() ) return;
    ?>
    <div class="qrrs-hr-panel qrrs-hr-qr-box">
        <div>
            <div class="qrrs-hr-sec-title">Attendance QR</div>
            <div class="qrrs-hr-qr-desc">Show this on the counter screen. Staff open Attendance on their login and scan it. A new QR comes every minute.</div>
            <div id="att-qr-info" class="qrrs-hr-qr-info">Loading QR…</div>
        </div>
        <div id="att-qr-host" class="qrrs-hr-qr-host"></div>
    </div>
    <script>
    window.qrrsManualLock = function (on) {
        document.querySelectorAll('.att-manual-btn').forEach(function (b) {
            if (on) {
                if (!b.dataset.locked) { b.dataset.prev = b.disabled ? '1' : '0'; b.dataset.locked = '1'; }
                b.disabled = true; b.classList.add('qrrs-hr-btn-disabled'); b.title = 'QR is active. Scan the QR instead.';
            } else if (b.dataset.locked) {
                b.disabled = b.dataset.prev === '1'; b.classList.toggle('qrrs-hr-btn-disabled', b.disabled); b.title = ''; delete b.dataset.locked;
            }
        });
    };
    (function () {
        var cfg = { ajax: <?php echo wp_json_encode( admin_url( 'admin-ajax.php' ) ); ?>, nonce: <?php echo wp_json_encode( wp_create_nonce( 'qr_order_nonce' ) ); ?> };
        var host = document.getElementById('att-qr-host'), info = document.getElementById('att-qr-info');
        function draw(text, done) {
            host.innerHTML = '';
            if (window.QRCode && QRCode.toCanvas) {
                var c = document.createElement('canvas');
                host.appendChild(c);
                QRCode.toCanvas(c, text, { width: 230, margin: 1 }, function (err) { done(err); });
                return;
            }
            var img = new Image();
            img.width = 230; img.height = 230;
            img.onload = function () { done(null); };
            img.onerror = function () { done('No QR picture could be loaded. Check the internet connection.'); };
            img.src = 'https://api.qrserver.com/v1/create-qr-code/?size=230x230&margin=1&data=' + encodeURIComponent(text);
            host.appendChild(img);
        }
        function ensureLib(cb) {
            if (window.QRCode) { cb(); return; }
            var s = document.createElement('script');
            s.src = 'https://unpkg.com/qrcode@1.5.3/build/qrcode.min.js';
            s.onload = cb; s.onerror = cb;
            document.head.appendChild(s);
        }
        function load() {
            fetch(cfg.ajax, { method: 'POST', credentials: 'same-origin', body: new URLSearchParams({ action: 'qrrs_att_token', security: cfg.nonce, client_ms: String(Date.now()) }) })
                .then(function (r) { return r.text().then(function (t) { return { status: r.status, text: t }; }); })
                .then(function (res) {
                    var j = null;
                    try { j = JSON.parse(res.text); } catch (e) {}
                    if (!j) { info.textContent = 'Server did not answer (HTTP ' + res.status + '): ' + res.text.replace(/<[^>]*>/g, ' ').trim().slice(0, 160); setTimeout(load, 8000); return; }
                    if (!j.success) { info.textContent = j.data || 'Could not create the QR.'; setTimeout(load, 8000); return; }
                    draw(<?php echo wp_json_encode( QRRS_ATT_PREFIX ); ?> + j.data.token, function (err) {
                        info.textContent = err ? ('QR could not be drawn: ' + err) : 'Valid for 60 seconds. PC time ' + (j.data.pc_time || '') + '. Refreshing…';
                        if (!err) window.qrrsManualLock(true);
                    });
                    setTimeout(load, 55000);
                })
                .catch(function (e) { info.textContent = 'Browser could not reach the server: ' + (e && e.message ? e.message : e); setTimeout(load, 8000); });
        }
        ensureLib(function () { load(); });
    })();
    </script>
    <script src="https://cdn.jsdelivr.net/npm/qrcode@1.5.3/build/qrcode.min.js"></script>
    <?php
}

/** Staff panel: open the camera and scan the QR. */
function qrrs_att_scanner_render( $restaurant_id ) {
    $rid = intval( $restaurant_id );
    $me  = function_exists( 'qrrs_my_staff_row' ) ? qrrs_my_staff_row( $rid ) : null;
    if ( ! $me || ! function_exists( 'qrrs_attendance_enabled' ) || ! qrrs_attendance_enabled( $rid ) ) return;
    ?>
    <div class="qrrs-hr-panel qrrs-hr-panel--narrow">
        <div class="qrrs-hr-sec-title">Scan the attendance QR</div>
        <div class="qrrs-hr-sec-sub">Point the camera at the QR on the counter screen.</div>
        <button type="button" id="att-scan-btn" class="qrrs-hr-btn-blue">Open camera &amp; scan</button>
        <div id="att-scan-box" class="qrrs-hr-scan-box">
            <video id="att-scan-video" playsinline muted class="qrrs-hr-scan-video"></video>
            <div class="qrrs-hr-scan-stop-wrap"><button type="button" id="att-scan-stop" class="qrrs-hr-btn-outline">Close camera</button></div>
        </div>
        <div id="att-scan-msg" class="qrrs-hr-scan-msg"></div>
    </div>
    <script src="https://cdn.jsdelivr.net/npm/jsqr@1.4.0/dist/jsQR.js"></script>
    <script src="https://unpkg.com/jsqr@1.4.0/dist/jsQR.js"></script>
    <script>
    (function () {
        var cfg = { ajax: <?php echo wp_json_encode( admin_url( 'admin-ajax.php' ) ); ?>, nonce: <?php echo wp_json_encode( wp_create_nonce( 'qr_order_nonce' ) ); ?> };
        var btn = document.getElementById('att-scan-btn'), stop = document.getElementById('att-scan-stop');
        var box = document.getElementById('att-scan-box'), video = document.getElementById('att-scan-video'), msg = document.getElementById('att-scan-msg');
        var stream = null, timer = null, busy = false;
        function say(t, ok) {
            msg.textContent = t;
            msg.className = 'qrrs-hr-scan-msg ' + (ok ? 'qrrs-hr-scan-msg--ok' : 'qrrs-hr-scan-msg--err');
        }
        function close() {
            if (window.qrrsManualLock) window.qrrsManualLock(false);
            if (stream) { stream.getTracks().forEach(function (t) { t.stop(); }); stream = null; }
            if (timer) { clearInterval(timer); timer = null; }
            box.classList.remove('is-open');
        }
        function send(token) {
            fetch(cfg.ajax, { method: 'POST', credentials: 'same-origin', body: new URLSearchParams({ action: 'qrrs_att_scan', token: token, security: cfg.nonce }) })
                .then(function (r) { return r.text(); })
                .then(function (txt) {
                    var j = null; try { j = JSON.parse(txt); } catch (e) {}
                    if (!j) { say('Server did not answer: ' + txt.replace(/<[^>]*>/g, ' ').trim().slice(0, 160), false); busy = false; return; }
                    if (j && j.success) { say(j.data.msg, true); close(); }
                    else { say((j && j.data) ? j.data : 'Scan failed. Try again.', false); busy = false; }
                })
                .catch(function (e) { say('Browser could not reach the server: ' + (e && e.message ? e.message : e), false); busy = false; });
        }
        function start() {
            if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) { say('Camera is not available on this device.', false); return; }
            navigator.mediaDevices.getUserMedia({ video: { facingMode: 'environment' } }).then(function (s) {
                stream = s; box.classList.add('is-open'); video.srcObject = s; video.play();
                if (window.qrrsManualLock) window.qrrsManualLock(true);
                var detector = ('BarcodeDetector' in window) ? new BarcodeDetector({ formats: ['qr_code'] }) : null;
                var canvas = document.createElement('canvas'), ctx = canvas.getContext('2d');
                say('Looking for the QR…', true);
                timer = setInterval(function () {
                    if (busy || video.readyState < 2) return;
                    var pick = function (text) {
                        if (text && text.indexOf('<?php echo QRRS_ATT_PREFIX; ?>') === 0) { busy = true; send(text.substring(<?php echo strlen( QRRS_ATT_PREFIX ); ?>)); }
                    };
                    if (detector) {
                        detector.detect(video).then(function (codes) { if (codes.length) pick(codes[0].rawValue); }).catch(function () {});
                    } else if (window.jsQR) {
                        canvas.width = video.videoWidth; canvas.height = video.videoHeight;
                        ctx.drawImage(video, 0, 0, canvas.width, canvas.height);
                        var img = ctx.getImageData(0, 0, canvas.width, canvas.height);
                        var q = jsQR(img.data, img.width, img.height);
                        if (q) pick(q.data);
                    }
                }, 400);
            }).catch(function () { say('Camera permission is needed to scan.', false); });
        }
        btn.addEventListener('click', start);
        stop.addEventListener('click', close);
    })();
    </script>
    <?php
}