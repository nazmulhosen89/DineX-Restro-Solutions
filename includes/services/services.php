<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Services: WhatsApp and SMS/OTP connections, per restaurant.
 *  - The client chooses a provider and pastes the keys. Keys are stored encrypted, never shown in full.
 *  - Only the restaurant admin can change them. Every change is written to the audit log.
 *  - Test sends a message to one number, when the provider's send call is available.
 */

function qrrs_svc_catalog() {
    return [
        'whatsapp' => [
            'label'     => 'WhatsApp (order status)',
            'providers' => [
                'waapi'  => [ 'label' => 'WaAPI (test / small shops)', 'fields' => [ 'instance_id' => 'Instance ID', 'token' => 'API token' ], 'secret' => [ 'token' ], 'testable' => true ],
                'twilio' => [ 'label' => 'Twilio WhatsApp', 'fields' => [ 'account_sid' => 'Account SID', 'auth_token' => 'Auth token', 'from' => 'From (whatsapp:+1...)' ], 'secret' => [ 'auth_token' ], 'testable' => true ],
                'meta'   => [ 'label' => 'Meta WhatsApp Cloud API (official)', 'fields' => [ 'phone_number_id' => 'Phone number ID', 'access_token' => 'Access token' ], 'secret' => [ 'access_token' ], 'testable' => false ],
            ],
        ],
        'payment' => [
            'label'     => 'Online payment (bKash / Nagad / card)',
            'providers' => [
                'bkash'      => [ 'label' => 'bKash', 'fields' => [ 'app_key' => 'App key', 'app_secret' => 'App secret', 'username' => 'Username', 'password' => 'Password' ], 'secret' => [ 'app_secret', 'password' ], 'testable' => false ],
                'nagad'      => [ 'label' => 'Nagad', 'fields' => [ 'merchant_id' => 'Merchant ID', 'public_key' => 'Public key', 'private_key' => 'Private key' ], 'secret' => [ 'private_key' ], 'testable' => false ],
                'sslcommerz' => [ 'label' => 'SSLCommerz (cards & mobile banking)', 'fields' => [ 'store_id' => 'Store ID', 'store_password' => 'Store password' ], 'secret' => [ 'store_password' ], 'testable' => false ],
            ],
        ],
        'sms' => [
            'label'     => 'SMS / OTP',
            'providers' => [
                'twilio' => [ 'label' => 'Twilio SMS', 'fields' => [ 'account_sid' => 'Account SID', 'auth_token' => 'Auth token', 'from' => 'From number (+1...)' ], 'secret' => [ 'auth_token' ], 'testable' => true ],
            ],
        ],
    ];
}

/** Encryption key from the site's own secret (wp-config.php), so the stored keys are not readable as text. */
function qrrs_svc_key() {
    return hash( 'sha256', ( defined( 'AUTH_KEY' ) ? AUTH_KEY : 'qrrs' ) . '|qrrs-services', true );
}

function qrrs_svc_enc( $plain ) {
    if ( $plain === '' ) return '';
    $iv = random_bytes( 16 );
    $c  = openssl_encrypt( $plain, 'aes-256-cbc', qrrs_svc_key(), OPENSSL_RAW_DATA, $iv );
    return base64_encode( $iv . $c );
}

function qrrs_svc_dec( $enc ) {
    if ( $enc === '' ) return '';
    $raw = base64_decode( $enc, true );
    if ( $raw === false || strlen( $raw ) < 17 ) return '';
    $p = openssl_decrypt( substr( $raw, 16 ), 'aes-256-cbc', qrrs_svc_key(), OPENSSL_RAW_DATA, substr( $raw, 0, 16 ) );
    return $p === false ? '' : $p;
}

/** Saved settings of a restaurant: [ 'whatsapp' => [provider, enabled, values], 'sms' => [...] ]. */
function qrrs_svc_get( $restaurant_id ) {
    $all = get_option( 'qrrs_services_' . intval( $restaurant_id ), [] );
    return is_array( $all ) ? $all : [];
}

function qrrs_svc_put( $restaurant_id, array $all ) {
    update_option( 'qrrs_services_' . intval( $restaurant_id ), $all, false );
}

/** Is this service ready to send (provider chosen and every field filled)? */
function qrrs_svc_ready( $restaurant_id, $service ) {
    $all = qrrs_svc_get( $restaurant_id );
    $cfg = $all[ $service ] ?? null;
    if ( ! $cfg || empty( $cfg['provider'] ) ) return false;
    $prov = qrrs_svc_catalog()[ $service ]['providers'][ $cfg['provider'] ] ?? null;
    if ( ! $prov ) return false;
    foreach ( array_keys( $prov['fields'] ) as $f ) {
        if ( qrrs_svc_dec( $cfg['values'][ $f ] ?? '' ) === '' ) return false;
    }
    return ! empty( $cfg['enabled'] );
}

add_action( 'admin_post_qrrs_svc_save', function () {
    if ( ! is_user_logged_in() || ! function_exists( 'qrrs_is_full_admin' ) || ! qrrs_is_full_admin() ) wp_die( 'Only the restaurant admin can change services.' );
    check_admin_referer( 'qrrs_svc_save' );
    $rid     = intval( $_POST['restaurant_id'] ?? 0 );
    $service = sanitize_key( $_POST['service'] ?? '' );
    $cat     = qrrs_svc_catalog();
    $back    = add_query_arg( [ 'tab' => 'settings', 'set' => 'services' ], home_url( '/restaurant-dashboard/' ) );
    if ( $rid <= 0 || ! isset( $cat[ $service ] ) ) { wp_safe_redirect( add_query_arg( 'sv', 'bad', $back ) ); exit; }

    $provider = sanitize_key( $_POST['provider'] ?? '' );
    if ( ! isset( $cat[ $service ]['providers'][ $provider ] ) ) { wp_safe_redirect( add_query_arg( 'sv', 'bad', $back ) ); exit; }

    $all  = qrrs_svc_get( $rid );
    $cur  = $all[ $service ] ?? [ 'values' => [] ];
    $vals = is_array( $cur['values'] ?? null ) ? $cur['values'] : [];
    $changed = [];
    // a provider change keeps the values that the new provider also uses
    foreach ( $cat[ $service ]['providers'][ $provider ]['fields'] as $f => $label ) {
        $new = trim( wp_unslash( $_POST[ 'f_' . $f ] ?? '' ) );
        if ( $new !== '' ) { $vals[ $f ] = qrrs_svc_enc( $new ); $changed[] = $f; }
    }
    $all[ $service ] = [
        'provider' => $provider,
        'enabled'  => ! empty( $_POST['enabled'] ) ? 1 : 0,
        'values'   => $vals,
    ];
    qrrs_svc_put( $rid, $all );
    if ( function_exists( 'qrrs_audit' ) ) qrrs_audit( 'service_saved', 'service', 0, [ 'service' => $service, 'provider' => $provider, 'enabled' => $all[ $service ]['enabled'], 'fields_changed' => $changed ], $rid );
    wp_safe_redirect( add_query_arg( 'sv', 'saved', $back ) ); exit;
} );

/** A number in international form (8801…), whether it is stored as 01… or 8801… or +8801…. */
function qrrs_intl_phone( $raw ) {
    $p = preg_replace( '/\D/', '', (string) $raw );
    if ( 0 === strpos( $p, '880' ) ) return $p;
    if ( 0 === strpos( $p, '0' ) ) return '880' . substr( $p, 1 );
    return $p;
}

/** Sends one test message with WaAPI (WhatsApp). The chat id is the number followed by @c.us. */
function qrrs_svc_send_waapi( $rid, $to, $text ) {
    $cfg   = qrrs_svc_get( $rid )['whatsapp'] ?? null;
    $inst  = qrrs_svc_dec( $cfg['values']['instance_id'] ?? '' );
    $token = qrrs_svc_dec( $cfg['values']['token'] ?? '' );
    if ( $inst === '' || $token === '' ) return [ false, 'Fill the WaAPI Instance ID and token first.' ];
    $chat = qrrs_intl_phone( $to ) . '@c.us';
    $url  = 'https://waapi.app/api/v1/instances/' . rawurlencode( $inst ) . '/client/action/send-message';
    $res  = wp_remote_post( $url, [
        'timeout' => 25,
        'headers' => [ 'Authorization' => 'Bearer ' . $token, 'Content-Type' => 'application/json' ],
        'body'    => wp_json_encode( [ 'chatId' => $chat, 'message' => $text ] ),
    ] );
    if ( is_wp_error( $res ) ) return [ false, 'Could not reach WaAPI: ' . $res->get_error_message() ];
    $code = wp_remote_retrieve_response_code( $res );
    $raw  = wp_remote_retrieve_body( $res );
    $j    = json_decode( $raw, true );
    if ( in_array( $code, [ 401, 403 ], true ) ) return [ false, 'WaAPI rejected the token (HTTP ' . $code . '). Check the API token.' ];
    if ( 404 === $code ) return [ false, 'WaAPI could not find this instance (HTTP 404). Check the Instance ID.' ];
    // WaAPI can answer 200 and still not send (for example when the instance is not connected)
    if ( $code >= 200 && $code < 300 && is_array( $j ) && ( $j['status'] ?? '' ) !== 'error' && ( $j['data']['status'] ?? '' ) !== 'error' ) {
        return [ true, 'Test message sent to WhatsApp.' ];
    }
    $why = is_array( $j ) ? ( $j['message'] ?? ( $j['data']['message'] ?? '' ) ) : '';
    return [ false, 'WaAPI did not send the message (HTTP ' . $code . '). ' . ( $why ?: substr( wp_strip_all_tags( $raw ), 0, 160 ) ) . ' If it says the instance is not connected, scan the QR again in WaAPI.' ];
}

/** Sends one test message with Twilio (SMS or WhatsApp). */
function qrrs_svc_send_twilio( $rid, $service, $to, $text ) {
    $cfg = qrrs_svc_get( $rid )[ $service ] ?? null;
    if ( ! $cfg || ( $cfg['provider'] ?? '' ) !== 'twilio' ) return [ false, 'Twilio is not selected.' ];
    $sid   = qrrs_svc_dec( $cfg['values']['account_sid'] ?? '' );
    $token = qrrs_svc_dec( $cfg['values']['auth_token'] ?? '' );
    $from  = qrrs_svc_dec( $cfg['values']['from'] ?? '' );
    if ( $sid === '' || $token === '' || $from === '' ) return [ false, 'Fill the Twilio keys first.' ];
    $to = '+' . qrrs_intl_phone( $to );
    if ( $service === 'whatsapp' ) { $to = 'whatsapp:' . $to; }
    $res = wp_remote_post( 'https://api.twilio.com/2010-04-01/Accounts/' . rawurlencode( $sid ) . '/Messages.json', [
        'timeout' => 20,
        'headers' => [ 'Authorization' => 'Basic ' . base64_encode( $sid . ':' . $token ) ],
        'body'    => [ 'From' => $from, 'To' => $to, 'Body' => $text ],
    ] );
    if ( is_wp_error( $res ) ) return [ false, 'Could not reach Twilio: ' . $res->get_error_message() ];
    $code = wp_remote_retrieve_response_code( $res );
    if ( $code >= 200 && $code < 300 ) return [ true, 'Test message sent.' ];
    $body = json_decode( wp_remote_retrieve_body( $res ), true );
    return [ false, 'Twilio said: ' . ( $body['message'] ?? ( 'HTTP ' . $code ) ) ];
}

add_action( 'admin_post_qrrs_svc_test', function () {
    if ( ! is_user_logged_in() || ! function_exists( 'qrrs_is_full_admin' ) || ! qrrs_is_full_admin() ) wp_die( 'Not allowed.' );
    check_admin_referer( 'qrrs_svc_test' );
    $rid     = intval( $_POST['restaurant_id'] ?? 0 );
    $service = sanitize_key( $_POST['service'] ?? '' );
    $to      = preg_replace( '/[^0-9+]/', '', (string) ( $_POST['to'] ?? '' ) );
    $back    = add_query_arg( [ 'tab' => 'settings', 'set' => 'services' ], home_url( '/restaurant-dashboard/' ) );
    if ( $to === '' ) { wp_safe_redirect( add_query_arg( [ 'sv' => 'test_bad' ], $back ) ); exit; }
    $cfg = qrrs_svc_get( $rid )[ $service ] ?? null;
    $can = $cfg && ! empty( $cfg['provider'] ) && ( qrrs_svc_catalog()[ $service ]['providers'][ $cfg['provider'] ]['testable'] ?? false );
    if ( ! $can ) { wp_safe_redirect( add_query_arg( [ 'sv' => 'test_na' ], $back ) ); exit; }
    $text = 'DineX test message. Your connection works.';
    list( $ok, $msg ) = ( ( $cfg['provider'] ?? '' ) === 'waapi' )
        ? qrrs_svc_send_waapi( $rid, $to, $text )
        : qrrs_svc_send_twilio( $rid, $service, $to, $text );
    if ( function_exists( 'qrrs_audit' ) ) qrrs_audit( 'service_test', 'service', 0, [ 'service' => $service, 'ok' => $ok ], $rid );
    set_transient( 'qrrs_svc_msg_' . get_current_user_id(), [ $ok, $msg ], 60 );
    wp_safe_redirect( add_query_arg( [ 'sv' => $ok ? 'test_ok' : 'test_fail' ], $back ) ); exit;
} );

function qrrs_services_render( $restaurant_id ) {
    $rid  = intval( $restaurant_id );
    $all  = qrrs_svc_get( $rid );
    $cat  = qrrs_svc_catalog();
    $st   = sanitize_key( $_GET['sv'] ?? '' );
    $flash = get_transient( 'qrrs_svc_msg_' . get_current_user_id() );
    if ( $flash ) delete_transient( 'qrrs_svc_msg_' . get_current_user_id() );
    $msgs = [
        'saved'     => [ '#dcfce7', '#166534', 'Saved.' ],
        'bad'       => [ '#fee2e2', '#991b1b', 'Choose a valid provider.' ],
        'test_bad'  => [ '#fee2e2', '#991b1b', 'Enter the phone number to send the test to.' ],
        'test_na'   => [ '#fff7ed', '#9a3412', 'Test is not available for this provider yet. Save the keys, and the test will be enabled when the provider is confirmed.' ],
        'test_ok'   => [ '#dcfce7', '#166534', $flash ? $flash[1] : 'Test message sent.' ],
        'test_fail' => [ '#fee2e2', '#991b1b', $flash ? $flash[1] : 'Test failed.' ],
    ];
    $inp = 'padding:10px 12px; border:1px solid #cbd5e1; border-radius:10px; font-size:14px; width:100%; box-sizing:border-box;';
    ?>
    <style>
    .sv-card{background:#fff;border:1px solid #e2e8f0;border-radius:16px;padding:20px;margin-bottom:14px;}
    .sv-badge{font-size:11px;font-weight:800;padding:4px 10px;border-radius:999px;}
    .sv-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:12px;margin-top:12px;}
    .sv-field label{display:block;font-size:12px;font-weight:700;color:#334155;margin-bottom:5px;}
    .sv-set{display:none;}
    .sv-set.show{display:block;}
    .sv-mask{font-size:12px;color:#64748b;margin-top:4px;}
    </style>

    <div style="font-size:16px; font-weight:800; color:#0f172a; margin-bottom:4px;">Services</div>
    <div style="font-size:13px; color:#64748b; margin-bottom:14px;">Connect WhatsApp and SMS. Paste the keys from your provider. The keys are stored encrypted and shown only as the last 4 characters.</div>

    <?php if ( isset( $msgs[ $st ] ) ) : [ $bg, $fg, $txt ] = $msgs[ $st ]; ?>
        <div style="background:<?php echo $bg; ?>; color:<?php echo $fg; ?>; padding:10px 14px; border-radius:10px; margin-bottom:12px; font-size:14px;"><?php echo esc_html( $txt ); ?></div>
    <?php endif; ?>

    <?php foreach ( $cat as $svc => $def ) :
        $cfg      = $all[ $svc ] ?? [];
        $provider = $cfg['provider'] ?? '';
        $enabled  = ! empty( $cfg['enabled'] );
        $ready    = qrrs_svc_ready( $rid, $svc );
        $vals     = $cfg['values'] ?? [];
        ?>
        <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="sv-card">
            <input type="hidden" name="action" value="qrrs_svc_save">
            <input type="hidden" name="restaurant_id" value="<?php echo $rid; ?>">
            <input type="hidden" name="service" value="<?php echo esc_attr( $svc ); ?>">
            <?php wp_nonce_field( 'qrrs_svc_save' ); ?>

            <div style="display:flex; align-items:center; justify-content:space-between; gap:12px; flex-wrap:wrap;">
                <div style="font-size:15px; font-weight:800; color:#0f172a;"><?php echo esc_html( $def['label'] ); ?></div>
                <div>
                    <?php if ( $ready ) : ?><span class="sv-badge" style="background:#dcfce7;color:#166534;">Connected</span>
                    <?php elseif ( $provider ) : ?><span class="sv-badge" style="background:#fef3c7;color:#92400e;">Keys missing</span>
                    <?php else : ?><span class="sv-badge" style="background:#f1f5f9;color:#475569;">Not set</span><?php endif; ?>
                </div>
            </div>

            <div class="sv-grid">
                <div class="sv-field"><label>Provider</label>
                    <select name="provider" class="sv-provider" data-svc="<?php echo esc_attr( $svc ); ?>" style="<?php echo $inp; ?>">
                        <?php foreach ( $def['providers'] as $pk => $pd ) : ?>
                            <option value="<?php echo esc_attr( $pk ); ?>" <?php selected( $provider, $pk ); ?>><?php echo esc_html( $pd['label'] ); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="sv-field" style="display:flex; align-items:end;">
                    <label style="display:flex; align-items:center; gap:8px; font-size:14px; font-weight:700; color:#0f172a; margin:0;">
                        <input type="checkbox" name="enabled" value="1" <?php checked( $enabled ); ?>> Turn on
                    </label>
                </div>
            </div>

            <?php foreach ( $def['providers'] as $pk => $pd ) : ?>
                <div class="sv-set sv-set-<?php echo esc_attr( $svc ); ?> <?php echo $provider === $pk || ( $provider === '' && $pk === array_key_first( $def['providers'] ) ) ? 'show' : ''; ?>" data-provider="<?php echo esc_attr( $pk ); ?>">
                    <div class="sv-grid">
                        <?php foreach ( $pd['fields'] as $f => $flabel ) :
                            $saved = qrrs_svc_dec( $vals[ $f ] ?? '' );
                            $is_secret = in_array( $f, $pd['secret'], true ); ?>
                            <div class="sv-field">
                                <label><?php echo esc_html( $flabel ); ?></label>
                                <input type="<?php echo $is_secret ? 'password' : 'text'; ?>" name="f_<?php echo esc_attr( $f ); ?>" autocomplete="off" placeholder="<?php echo $saved !== '' ? 'Saved — leave blank to keep' : 'Paste here'; ?>" style="<?php echo $inp; ?>">
                                <?php if ( $saved !== '' ) : ?><div class="sv-mask">Saved: ••••<?php echo esc_html( substr( $saved, -4 ) ); ?></div><?php endif; ?>
                            </div>
                        <?php endforeach; ?>
                    </div>
                    <?php if ( ! $pd['testable'] ) : ?>
                        <div style="margin-top:10px; font-size:12px; color:#9a3412;">Test sending for this provider will be enabled after its send endpoint is confirmed.</div>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>

            <div style="margin-top:14px;"><button type="submit" style="padding:10px 18px; border:none; border-radius:10px; background:#16a34a; color:#fff; font-weight:800; cursor:pointer;">Save <?php echo esc_html( $def['label'] ); ?></button></div>
        </form>

        <?php if ( $provider && ( $def['providers'][ $provider ]['testable'] ?? false ) ) : ?>
        <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="sv-card" style="background:#f8fafc;">
            <input type="hidden" name="action" value="qrrs_svc_test">
            <input type="hidden" name="restaurant_id" value="<?php echo $rid; ?>">
            <input type="hidden" name="service" value="<?php echo esc_attr( $svc ); ?>">
            <?php wp_nonce_field( 'qrrs_svc_test' ); ?>
            <div style="font-size:14px; font-weight:800; color:#0f172a;">Send a test</div>
            <div class="sv-grid" style="grid-template-columns:1fr auto;">
                <div class="sv-field"><label>Phone number (with country code, e.g. +8801...)</label>
                    <input type="text" name="to" required placeholder="+8801XXXXXXXXX" style="<?php echo $inp; ?>"></div>
                <div style="display:flex; align-items:end;"><button type="submit" <?php echo $ready ? '' : 'disabled'; ?> style="padding:10px 18px; border:none; border-radius:10px; background:#2563eb; color:#fff; font-weight:800; cursor:pointer; opacity:<?php echo $ready ? '1' : '.4'; ?>;">Send test</button></div>
            </div>
            <?php if ( ! $ready ) : ?><div style="margin-top:8px; font-size:12px; color:#64748b;">Save the keys and turn it on first.</div><?php endif; ?>
        </form>
        <?php endif; ?>
    <?php endforeach; ?>

    <script>
    (function () {
        document.querySelectorAll('.sv-provider').forEach(function (sel) {
            var svc = sel.getAttribute('data-svc');
            function show() {
                document.querySelectorAll('.sv-set-' + svc).forEach(function (box) {
                    box.classList.toggle('show', box.getAttribute('data-provider') === sel.value);
                });
            }
            sel.addEventListener('change', show);
            show();
        });
    })();
    </script>
    <?php
}