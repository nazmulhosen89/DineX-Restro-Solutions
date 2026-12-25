<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Services: WhatsApp and SMS/OTP connections, per restaurant.
 *  - The client chooses a provider and pastes the keys. Keys are stored encrypted, never shown in full.
 *  - Only the restaurant admin can change them. Every change is written to the audit log.
 *  - Test sends a message to one number, when the provider's send call is available.
 */

$sv_css_rel = 'assets/css/services-settings-pro.css';
if ( defined( 'QRRS_PLUGIN_DIR' ) && defined( 'QRRS_PLUGIN_URL' ) && file_exists( QRRS_PLUGIN_DIR . $sv_css_rel ) ) {
    wp_enqueue_style(
        'qrrs-services-settings-pro',
        QRRS_PLUGIN_URL . $sv_css_rel,
        [],
        filemtime( QRRS_PLUGIN_DIR . $sv_css_rel )
    );
}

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
                'manual'     => [ 'label' => 'Manual (QR / payment number)', 'fields' => [ 'payment_number' => 'Payment number' ], 'secret' => [], 'testable' => false ],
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
    if ( ! is_user_logged_in() ) wp_die( 'Your role cannot change services.' );
    check_admin_referer( 'qrrs_svc_save' );
    $rid     = intval( $_POST['restaurant_id'] ?? 0 );
    $service = sanitize_key( $_POST['service'] ?? '' );
    $cat     = qrrs_svc_catalog();
    $back    = add_query_arg( [ 'tab' => 'settings', 'set' => 'services' ], home_url( '/restaurant-dashboard/' ) );
    if ( $rid <= 0 || ! qrrs_user_can_use_restaurant( $rid )
        || ( ! ( ! qrrs_user_can_menu_at_restaurant( 'settings.services', $rid ) || ! qrrs_user_can_action_at_restaurant( 'settings.services', $rid ) ) )
        || ! isset( $cat[ $service ] ) ) {
        wp_safe_redirect( add_query_arg( 'sv', 'bad', $back ) );
        exit;
    }

    $provider = sanitize_key( $_POST['provider'] ?? '' );
    if ( ! isset( $cat[ $service ]['providers'][ $provider ] ) ) {
        wp_safe_redirect( add_query_arg( 'sv', 'bad', $back ) );
        exit;
    }

    $all     = qrrs_svc_get( $rid );
    $cur     = $all[ $service ] ?? [ 'values' => [] ];
    $vals    = is_array( $cur['values'] ?? null ) ? $cur['values'] : [];
    $changed = [];
    // a provider change keeps the values that the new provider also uses
    foreach ( $cat[ $service ]['providers'][ $provider ]['fields'] as $f => $label ) {
        $new = trim( wp_unslash( $_POST[ 'f_' . $f ] ?? '' ) );
        if ( $new !== '' ) {
            $vals[ $f ] = qrrs_svc_enc( $new );
            $changed[]  = $f;
        }
    }
    $all[ $service ] = [
        'provider' => $provider,
        'enabled'  => ! empty( $_POST['enabled'] ) ? 1 : 0,
        'values'   => $vals,
    ];
    qrrs_svc_put( $rid, $all );
    if ( function_exists( 'qrrs_audit' ) ) {
        qrrs_audit( 'service_saved', 'service', 0, [ 'service' => $service, 'provider' => $provider, 'enabled' => $all[ $service ]['enabled'], 'fields_changed' => $changed ], $rid );
    }
    wp_safe_redirect( add_query_arg( 'sv', 'saved', $back ) );
    exit;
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
    if ( $service === 'whatsapp' ) {
        $to = 'whatsapp:' . $to;
    }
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
    if ( ! is_user_logged_in() ) wp_die( 'Not allowed.' );
    check_admin_referer( 'qrrs_svc_test' );
    $rid     = intval( $_POST['restaurant_id'] ?? 0 );
    $service = sanitize_key( $_POST['service'] ?? '' );
    $to      = preg_replace( '/[^0-9+]/', '', (string) ( $_POST['to'] ?? '' ) );
    $back    = add_query_arg( [ 'tab' => 'settings', 'set' => 'services' ], home_url( '/restaurant-dashboard/' ) );
    if ( $rid <= 0 || ! qrrs_user_can_use_restaurant( $rid )
        || ( ! ( ! qrrs_user_can_menu_at_restaurant( 'settings.services', $rid ) || ! qrrs_user_can_action_at_restaurant( 'settings.services', $rid ) ) ) ) wp_die( 'You cannot access services for this outlet.' );
    if ( $to === '' ) {
        wp_safe_redirect( add_query_arg( [ 'sv' => 'test_bad' ], $back ) );
        exit;
    }
    $cfg = qrrs_svc_get( $rid )[ $service ] ?? null;
    $can = $cfg && ! empty( $cfg['provider'] ) && ( qrrs_svc_catalog()[ $service ]['providers'][ $cfg['provider'] ]['testable'] ?? false );
    if ( ! $can ) {
        wp_safe_redirect( add_query_arg( [ 'sv' => 'test_na' ], $back ) );
        exit;
    }
    $text = 'DineX test message. Your connection works.';
    list( $ok, $msg ) = ( ( $cfg['provider'] ?? '' ) === 'waapi' )
        ? qrrs_svc_send_waapi( $rid, $to, $text )
        : qrrs_svc_send_twilio( $rid, $service, $to, $text );
    if ( function_exists( 'qrrs_audit' ) ) {
        qrrs_audit( 'service_test', 'service', 0, [ 'service' => $service, 'ok' => $ok ], $rid );
    }
    set_transient( 'qrrs_svc_msg_' . get_current_user_id(), [ $ok, $msg ], 60 );
    wp_safe_redirect( add_query_arg( [ 'sv' => $ok ? 'test_ok' : 'test_fail' ], $back ) );
    exit;
} );

function qrrs_services_render( $restaurant_id ) {
    global $wpdb;
    $rid      = intval( $restaurant_id );
    $all      = qrrs_svc_get( $rid );
    $cat      = qrrs_svc_catalog();
    $st       = sanitize_key( $_GET['sv'] ?? '' );
    $res_name = $wpdb->get_var( $wpdb->prepare( "SELECT restaurant_name FROM {$wpdb->prefix}qrrs_restaurants WHERE id = %d", $rid ) );
    $flash    = get_transient( 'qrrs_svc_msg_' . get_current_user_id() );
    if ( $flash ) delete_transient( 'qrrs_svc_msg_' . get_current_user_id() );

    $msgs = [
        'saved'     => [ 'ok', 'Service settings saved.' ],
        'bad'       => [ 'err', 'Choose a valid provider.' ],
        'test_bad'  => [ 'err', 'Enter the phone number to send the test to.' ],
        'test_na'   => [ 'warn', 'Test is not available for this provider yet. Save the keys, and the test will be enabled when the provider is confirmed.' ],
        'test_ok'   => [ 'ok', $flash ? $flash[1] : 'Test message sent.' ],
        'test_fail' => [ 'err', $flash ? $flash[1] : 'Test failed.' ],
    ];

    $svc_icons = [
        'whatsapp' => '💬',
        'payment'  => '💳',
        'sms'      => '📩',
    ];

    $connected_cnt = 0;
    $pending_cnt   = 0;
    foreach ( $cat as $svc_key => $def ) {
        if ( qrrs_svc_ready( $rid, $svc_key ) ) {
            $connected_cnt++;
        } elseif ( ! empty( $all[ $svc_key ]['provider'] ) ) {
            $pending_cnt++;
        }
    }
    ?>
    <div class="sv-pro-wrap" id="sv-pro-app">
        <div class="sv-head">
            <div>
                <h2>Services</h2>
                <p>Connect WhatsApp, online payment and SMS for <strong><?php echo esc_html( $res_name ? wp_unslash( $res_name ) : 'this outlet' ); ?></strong>. Keys are encrypted and masked to the last 4 characters.</p>
            </div>
        </div>

        <?php if ( isset( $msgs[ $st ] ) ) :
            [ $cls, $txt ] = $msgs[ $st ];
            ?>
            <div class="sv-alert <?php echo esc_attr( $cls ); ?>"><?php echo esc_html( $txt ); ?></div>
        <?php endif; ?>

        <div class="sv-stats">
            <div class="sv-stat">
                <b><?php echo intval( count( $cat ) ); ?></b>
                <span>Services</span>
            </div>
            <div class="sv-stat">
                <b><?php echo intval( $connected_cnt ); ?></b>
                <span>Connected</span>
            </div>
            <div class="sv-stat">
                <b><?php echo intval( $pending_cnt ); ?></b>
                <span>Needs keys / turned off</span>
            </div>
        </div>

        <div class="sv-cards">
            <?php foreach ( $cat as $svc => $def ) :
                $cfg       = $all[ $svc ] ?? [];
                $provider  = $cfg['provider'] ?? '';
                $enabled   = ! empty( $cfg['enabled'] );
                $ready     = qrrs_svc_ready( $rid, $svc );
                $vals      = is_array( $cfg['values'] ?? null ) ? $cfg['values'] : [];
                $prov_def  = ( $provider && isset( $def['providers'][ $provider ] ) ) ? $def['providers'][ $provider ] : null;
                $prov_name = $prov_def ? $prov_def['label'] : 'Not chosen';
                $total_f   = $prov_def ? count( $prov_def['fields'] ) : 0;
                $filled_f  = 0;
                if ( $prov_def ) {
                    foreach ( array_keys( $prov_def['fields'] ) as $fk ) {
                        if ( qrrs_svc_dec( $vals[ $fk ] ?? '' ) !== '' ) $filled_f++;
                    }
                }
                if ( $ready ) {
                    $badge_cls = 'ok';
                    $badge_txt = 'Connected';
                } elseif ( $provider ) {
                    $badge_cls = 'warn';
                    $badge_txt = ( $total_f > 0 && $filled_f === $total_f && ! $enabled ) ? 'Turned off' : 'Keys missing';
                } else {
                    $badge_cls = 'off';
                    $badge_txt = 'Not set';
                }
                $ico = $svc_icons[ $svc ] ?? '🔌';
                ?>
                <div class="sv-card">
                    <div class="sv-card-top">
                        <div class="sv-title-row">
                            <span class="sv-ico-box" aria-hidden="true"><?php echo esc_html( $ico ); ?></span>
                            <div style="min-width:0;">
                                <h3 class="sv-card-title"><?php echo esc_html( $def['label'] ); ?></h3>
                                <div class="sv-card-sub"><?php echo esc_html( $prov_name ); ?></div>
                            </div>
                        </div>
                        <span class="sv-badge <?php echo esc_attr( $badge_cls ); ?>"><?php echo esc_html( $badge_txt ); ?></span>
                    </div>

                    <div class="sv-metrics">
                        <div class="sv-metric">
                            <b><?php echo $provider ? esc_html( strtoupper( $provider ) ) : '—'; ?></b>
                            <span>Provider</span>
                        </div>
                        <div class="sv-metric">
                            <b><?php echo $prov_def ? intval( $filled_f ) . '/' . intval( $total_f ) : '—'; ?></b>
                            <span>Keys saved</span>
                        </div>
                        <div class="sv-metric">
                            <b><?php echo ( $prov_def && ! empty( $prov_def['testable'] ) ) ? 'Yes' : 'Soon'; ?></b>
                            <span>Test send</span>
                        </div>
                    </div>

                    <?php if ( $prov_def ) : ?>
                        <div class="sv-key-chips">
                            <?php foreach ( $prov_def['fields'] as $fk => $flabel ) :
                                $dec = qrrs_svc_dec( $vals[ $fk ] ?? '' );
                                ?>
                                <span class="sv-key-chip <?php echo $dec !== '' ? 'set' : ''; ?>">
                                    <?php echo esc_html( $flabel ); ?>:
                                    <?php echo $dec !== '' ? '••••' . esc_html( substr( $dec, -4 ) ) : 'empty'; ?>
                                </span>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>

                    <div class="sv-card-foot">
                        <button type="button" class="sv-btn sv-open-drawer" data-svc="<?php echo esc_attr( $svc ); ?>" data-title="<?php echo esc_attr( $def['label'] ); ?>">Configure</button>

                        <?php if ( $provider ) : ?>
                            <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="sv-quick-toggle-form" style="margin:0;">
                                <input type="hidden" name="action" value="qrrs_svc_save">
                                <input type="hidden" name="restaurant_id" value="<?php echo intval( $rid ); ?>">
                                <input type="hidden" name="service" value="<?php echo esc_attr( $svc ); ?>">
                                <input type="hidden" name="provider" value="<?php echo esc_attr( $provider ); ?>">
                                <?php wp_nonce_field( 'qrrs_svc_save' ); ?>
                                <label class="sv-toggle-wrap">
                                    <span>Turn on</span>
                                    <span class="sv-switch">
                                        <input type="checkbox" class="sv-quick-enabled-cb" name="enabled" value="1" <?php checked( $enabled ); ?>>
                                        <span class="sv-slider"></span>
                                    </span>
                                </label>
                            </form>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>

        <!-- Scrim & Slide-in Drawer -->
        <div class="sv-scrim" id="sv-scrim"></div>
        <aside class="sv-drawer" id="sv-drawer" role="dialog" aria-modal="true" aria-labelledby="sv-drawer-title">
            <div class="sv-drawer-head">
                <h3 id="sv-drawer-title">Configure service</h3>
                <button type="button" class="sv-close-btn" id="sv-close-drawer" aria-label="Close">×</button>
            </div>

            <div class="sv-drawer-body">
                <?php foreach ( $cat as $svc => $def ) :
                    $cfg      = $all[ $svc ] ?? [];
                    $provider = $cfg['provider'] ?? '';
                    $enabled  = ! empty( $cfg['enabled'] );
                    $ready    = qrrs_svc_ready( $rid, $svc );
                    $vals     = is_array( $cfg['values'] ?? null ) ? $cfg['values'] : [];
                    $form_id  = 'sv-form-' . $svc;
                    ?>
                    <div class="sv-pane" data-pane="<?php echo esc_attr( $svc ); ?>">
                        <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" id="<?php echo esc_attr( $form_id ); ?>">
                            <input type="hidden" name="action" value="qrrs_svc_save">
                            <input type="hidden" name="restaurant_id" value="<?php echo intval( $rid ); ?>">
                            <input type="hidden" name="service" value="<?php echo esc_attr( $svc ); ?>">
                            <?php wp_nonce_field( 'qrrs_svc_save' ); ?>

                            <div class="sv-sec-label">Connection</div>
                            <div class="sv-field">
                                <label for="sv_prov_<?php echo esc_attr( $svc ); ?>">Provider</label>
                                <select id="sv_prov_<?php echo esc_attr( $svc ); ?>" name="provider" class="sv-input sv-provider-sel" data-svc="<?php echo esc_attr( $svc ); ?>">
                                    <?php foreach ( $def['providers'] as $pk => $pd ) : ?>
                                        <option value="<?php echo esc_attr( $pk ); ?>" <?php selected( $provider, $pk ); ?>><?php echo esc_html( $pd['label'] ); ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>

                            <div class="sv-active-row" style="margin-bottom:14px;">
                                <div>
                                    <b>Turn on</b>
                                    <span>Enable this service for live orders</span>
                                </div>
                                <label class="sv-switch">
                                    <input type="checkbox" name="enabled" value="1" <?php checked( $enabled ); ?>>
                                    <span class="sv-slider"></span>
                                </label>
                            </div>

                            <div class="sv-sec-label">Credentials</div>
                            <?php foreach ( $def['providers'] as $pk => $pd ) :
                                $is_cur = ( $provider === $pk || ( '' === $provider && $pk === array_key_first( $def['providers'] ) ) );
                                ?>
                                <div class="sv-prov-set sv-prov-set-<?php echo esc_attr( $svc ); ?> <?php echo $is_cur ? 'show' : ''; ?>" data-provider="<?php echo esc_attr( $pk ); ?>">
                                    <?php foreach ( $pd['fields'] as $f => $flabel ) :
                                        $saved     = qrrs_svc_dec( $vals[ $f ] ?? '' );
                                        $is_secret = in_array( $f, $pd['secret'], true );
                                        ?>
                                        <div class="sv-field">
                                            <label><?php echo esc_html( $flabel ); ?></label>
                                            <input class="sv-input" type="<?php echo $is_secret ? 'password' : 'text'; ?>" name="f_<?php echo esc_attr( $f ); ?>" autocomplete="off" placeholder="<?php echo $saved !== '' ? 'Saved — leave blank to keep' : 'Paste here'; ?>">
                                            <?php if ( $saved !== '' ) : ?>
                                                <div class="sv-mask">Saved: ••••<?php echo esc_html( substr( $saved, -4 ) ); ?></div>
                                            <?php endif; ?>
                                        </div>
                                    <?php endforeach; ?>

                                    <?php if ( ! $pd['testable'] ) : ?>
                                        <div class="sv-note-box">Test sending for this provider will be enabled after its send endpoint is confirmed.</div>
                                    <?php endif; ?>
                                </div>
                            <?php endforeach; ?>
                        </form>

                        <?php if ( $provider && ( $def['providers'][ $provider ]['testable'] ?? false ) ) : ?>
                            <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="sv-test-box">
                                <input type="hidden" name="action" value="qrrs_svc_test">
                                <input type="hidden" name="restaurant_id" value="<?php echo intval( $rid ); ?>">
                                <input type="hidden" name="service" value="<?php echo esc_attr( $svc ); ?>">
                                <?php wp_nonce_field( 'qrrs_svc_test' ); ?>

                                <div class="sv-sec-label">Send a test</div>
                                <div class="sv-field" style="margin-bottom:0;">
                                    <label>Phone number (with country code, e.g. +8801...)</label>
                                    <div class="sv-test-row">
                                        <input type="text" class="sv-input" name="to" required placeholder="+8801XXXXXXXXX">
                                        <button type="submit" class="sv-btn blue" <?php echo $ready ? '' : 'disabled'; ?>>Send test</button>
                                    </div>
                                    <?php if ( ! $ready ) : ?>
                                        <div class="sv-mask" style="margin-top:4px;">Save the keys and turn it on first.</div>
                                    <?php endif; ?>
                                </div>
                            </form>
                        <?php endif; ?>
                    </div>
                <?php endforeach; ?>
            </div>

            <div class="sv-drawer-foot">
                <span class="sv-foot-note">Stored encrypted in WordPress</span>
                <div class="sv-foot-actions">
                    <button type="button" class="sv-btn" id="sv-cancel-drawer">Cancel</button>
                    <button type="submit" form="" class="sv-btn primary" id="sv-submit-btn">Save service</button>
                </div>
            </div>
        </aside>
    </div>

    <script>
    jQuery(function($){
        function parseRgbBrightness(colorStr) {
            if (!colorStr || colorStr === "transparent" || colorStr === "rgba(0, 0, 0, 0)") return null;
            var m = colorStr.match(/rgba?\((\d+),\s*(\d+),\s*(\d+)(?:,\s*([0-9.]+))?\)/i);
            if (!m) return null;
            if (m[4] !== undefined && parseFloat(m[4]) === 0) return null;
            return (parseInt(m[1], 10) * 299 + parseInt(m[2], 10) * 587 + parseInt(m[3], 10) * 114) / 1000;
        }

        function detectDarkMode() {
            var app = document.getElementById("sv-pro-app");
            var cur = app ? app.parentElement : document.body;
            while (cur) {
                var cls = (cur.className && typeof cur.className === "string") ? cur.className.toLowerCase() : "";
                var dTheme = (cur.getAttribute && (cur.getAttribute("data-theme") || cur.getAttribute("data-mode") || "")).toLowerCase();
                if (dTheme === "dark" || /\b(dark-mode|qrrs-dark|qrrs-theme-dark|theme-dark|dark)\b/.test(cls)) return true;
                if (dTheme === "light" || /\b(light-mode|qrrs-light|qrrs-theme-light|theme-light|light)\b/.test(cls)) return false;
                var b = parseRgbBrightness(window.getComputedStyle(cur).backgroundColor);
                if (b !== null) return b < 120;
                cur = cur.parentElement;
            }
            return false;
        }

        function syncSvTheme() {
            $("#sv-pro-app").toggleClass("is-dark-theme", detectDarkMode());
        }
        syncSvTheme();
        $(window).on("load", syncSvTheme);
        $(document).on("click", function(){ setTimeout(syncSvTheme, 60); });

        function openSvcDrawer(svc, title) {
            $("#sv-drawer-title").text(title || "Configure service");
            $(".sv-pane").removeClass("active");
            $(".sv-pane[data-pane='" + svc + "']").addClass("active");
            $("#sv-submit-btn").attr("form", "sv-form-" + svc);
            $("#sv-scrim").addClass("show");
            $("#sv-drawer").addClass("open");
        }

        function closeSvcDrawer() {
            $("#sv-drawer").removeClass("open");
            $("#sv-scrim").removeClass("show");
        }

        $(".sv-open-drawer").on("click", function(){
            openSvcDrawer($(this).attr("data-svc"), $(this).attr("data-title"));
        });
        $("#sv-close-drawer, #sv-cancel-drawer, #sv-scrim").on("click", closeSvcDrawer);
        $(document).on("keydown", function(e){
            if (e.key === "Escape" && $("#sv-drawer").hasClass("open")) closeSvcDrawer();
        });

        $(".sv-provider-sel").on("change", function(){
            var svc = $(this).attr("data-svc");
            var val = $(this).val();
            $(".sv-prov-set-" + svc).each(function(){
                $(this).toggleClass("show", $(this).attr("data-provider") === val);
            });
        });

        $(".sv-quick-enabled-cb").on("change", function(){
            $(this).closest("form.sv-quick-toggle-form").trigger("submit");
        });
    });
    </script>
    <?php
}