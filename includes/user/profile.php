<?php
if ( ! defined( 'ABSPATH' ) ) exit;

$user_id   = get_current_user_id();
$user_info = get_userdata( $user_id );
if ( ! $user_info ) {
    echo '<p class="qrrs-pf-msg qrrs-pf-msg--error">Profile not found.</p>';
    return;
}

$success_msg = '';
$error_msg   = '';
$logout_url  = '';

/**
 * Photos and NID images must come from this site's media library.
 */
if ( ! function_exists( 'qrrs_pf_is_site_upload' ) ) {
    function qrrs_pf_is_site_upload( $url ) {
        if ( '' === $url ) return true;
        $up = wp_upload_dir();
        return 0 === strpos( $url, $up['baseurl'] ) && false === strpos( $url, '..' );
    }
}

if ( isset( $_POST['update_profile'] ) ) {
    $nonce_ok = isset( $_POST['qrrs_pf_nonce'] ) && wp_verify_nonce( wp_unslash( $_POST['qrrs_pf_nonce'] ), 'qrrs_profile_update' );

    if ( ! $nonce_ok ) {
        $error_msg = 'Your session has expired. Please reload the page and try again.';
    } else {
        $name     = sanitize_text_field( wp_unslash( $_POST['display_name'] ?? '' ) );
        $email    = sanitize_email( wp_unslash( $_POST['user_email'] ?? '' ) );
        $address  = sanitize_textarea_field( wp_unslash( $_POST['staff_address'] ?? '' ) );
        $photo_in = esc_url_raw( wp_unslash( $_POST['staff_photo'] ?? '' ) );
        $nidf_in  = esc_url_raw( wp_unslash( $_POST['nid_front'] ?? '' ) );
        $nidb_in  = esc_url_raw( wp_unslash( $_POST['nid_back'] ?? '' ) );

        // A newly chosen file is uploaded here, checked for type and size, and then used.
        $upload_error = '';
        $pick = function ( $field, $fallback ) use ( &$upload_error ) {
            if ( empty( $_FILES[ $field ]['name'] ) || UPLOAD_ERR_NO_FILE === ( $_FILES[ $field ]['error'] ?? UPLOAD_ERR_NO_FILE ) ) {
                return $fallback;
            }
            if ( UPLOAD_ERR_OK !== $_FILES[ $field ]['error'] ) {
                $upload_error = 'The file could not be uploaded. Please try again.';
                return $fallback;
            }
            if ( $_FILES[ $field ]['size'] > 3 * 1024 * 1024 ) {
                $upload_error = 'Please choose an image smaller than 3 MB.';
                return $fallback;
            }
            $check = wp_check_filetype_and_ext( $_FILES[ $field ]['tmp_name'], $_FILES[ $field ]['name'] );
            $allowed = [ 'image/jpeg', 'image/png', 'image/webp' ];
            if ( empty( $check['type'] ) || ! in_array( $check['type'], $allowed, true ) || false === @getimagesize( $_FILES[ $field ]['tmp_name'] ) ) {
                $upload_error = 'Only JPG, PNG or WebP images are allowed.';
                return $fallback;
            }
            require_once ABSPATH . 'wp-admin/includes/file.php';
            $moved = wp_handle_upload( $_FILES[ $field ], [
                'test_form' => false,
                'mimes'     => [ 'jpg|jpeg|jpe' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp' ],
            ] );
            if ( isset( $moved['error'] ) ) {
                $upload_error = sanitize_text_field( $moved['error'] );
                return $fallback;
            }
            return esc_url_raw( $moved['url'] );
        };
        $photo_in = $pick( 'photo_file', $photo_in );
        $nidf_in  = $pick( 'nid_front_file', $nidf_in );
        $nidb_in  = $pick( 'nid_back_file', $nidb_in );
        $new_pw   = (string) wp_unslash( $_POST['new_password'] ?? '' );
        $conf_pw  = (string) wp_unslash( $_POST['confirm_password'] ?? '' );

        if ( '' !== $upload_error ) {
            $error_msg = $upload_error;
        } elseif ( '' === $name ) {
            $error_msg = 'Please enter your full name.';
        } elseif ( ! is_email( $email ) ) {
            $error_msg = 'Please enter a valid email address.';
        } elseif ( ! qrrs_pf_is_site_upload( $photo_in ) || ! qrrs_pf_is_site_upload( $nidf_in ) || ! qrrs_pf_is_site_upload( $nidb_in ) ) {
            $error_msg = 'Photos and NID images must be uploaded through the media library.';
        } elseif ( '' !== $new_pw && strlen( $new_pw ) < 8 ) {
            $error_msg = 'The new password must be at least 8 characters.';
        } elseif ( '' !== $new_pw && $new_pw !== $conf_pw ) {
            $error_msg = 'The passwords do not match.';
        } else {
            $saved = wp_update_user( [ 'ID' => $user_id, 'display_name' => $name, 'user_email' => $email ] );

            if ( is_wp_error( $saved ) ) {
                $error_msg = $saved->get_error_message();
            } else {
                update_user_meta( $user_id, 'staff_photo', $photo_in );
                update_user_meta( $user_id, 'staff_address', $address );
                update_user_meta( $user_id, 'staff_nid_front', $nidf_in );
                update_user_meta( $user_id, 'staff_nid_back', $nidb_in );

                if ( '' !== $new_pw ) {
                    wp_set_password( $new_pw, $user_id );
                    $success_msg = 'Password updated. You will be taken to the sign-in page.';
                    $logout_url  = wp_logout_url( home_url( '/restaurant-login/' ) );
                } else {
                    $success_msg = 'Your profile has been saved.';
                }
                $user_info = get_userdata( $user_id );
            }
        }
    }
}

$photo      = (string) get_user_meta( $user_id, 'staff_photo', true );
$address    = (string) get_user_meta( $user_id, 'staff_address', true );
$nid_f      = (string) get_user_meta( $user_id, 'staff_nid_front', true );
$nid_b      = (string) get_user_meta( $user_id, 'staff_nid_back', true );
$res_id     = get_user_meta( $user_id, 'assigned_restaurant', true );
$restaurant = function_exists( 'qrrs_get_restaurant' ) ? qrrs_get_restaurant( $res_id ) : null;
// Show the role by its name (Waiter, Restaurant Admin, or a custom role), not its raw key
$role_names = [
    'qr_manager'          => 'Manager',
    'qr_waiter'           => 'Waiter',
    'qr_kitchen'          => 'Kitchen',
    'qr_cashier'          => 'Cashier',
    'qr_restaurant_admin' => 'Restaurant Admin',
    'qr_support'          => 'Support',
];
if ( function_exists( 'qrrs_roles_get' ) && intval( $res_id ) ) {
    foreach ( (array) qrrs_roles_get( intval( $res_id ) ) as $__r ) {
        if ( ! empty( $__r['key'] ) && ! empty( $__r['name'] ) ) $role_names[ $__r['key'] ] = $__r['name'];
    }
}
$role_key   = (string) ( get_user_meta( $user_id, 'qrrs_role_key', true ) ?: ( $user_info->roles[0] ?? '' ) );
$role_label = $role_names[ $role_key ] ?? ucwords( str_replace( [ 'qr_', '_' ], [ '', ' ' ], $role_key ) );
$initial    = mb_strtoupper( mb_substr( $user_info->display_name ?: $user_info->user_login, 0, 1 ) );
?>

<div class="qrrs-pf-wrap">
    <form method="POST" enctype="multipart/form-data" class="qrrs-pf-form" id="qrrs-pf-form">
        <?php wp_nonce_field( 'qrrs_profile_update', 'qrrs_pf_nonce' ); ?>

        <div class="qrrs-pf-grid">

            <aside class="qrrs-pf-side">
                <div class="qrrs-pf-photo-box">
                    <img src="<?php echo esc_url( $photo ); ?>" id="profile-preview" class="qrrs-pf-photo<?php echo $photo ? '' : ' is-hidden'; ?>" alt="">
                    <div id="profile-initial" class="qrrs-pf-initial<?php echo $photo ? ' is-hidden' : ''; ?>"><?php echo esc_html( $initial ); ?></div>
                </div>
                <input type="hidden" name="staff_photo" id="staff_photo_url" value="<?php echo esc_attr( $photo ); ?>">
                <label class="qrrs-pf-btn qrrs-pf-btn--ghost qrrs-pf-pick" for="file-photo">Change photo</label><input type="file" id="file-photo" name="photo_file" accept="image/jpeg,image/png,image/webp" class="is-hidden qrrs-pf-file" data-preview="#profile-preview">

                <div class="qrrs-pf-badges">
                    <?php if ( $role_label ) : ?><span class="qrrs-pf-pill"><?php echo esc_html( $role_label ); ?></span><?php endif; ?>
                    <?php if ( $restaurant ) : ?><span class="qrrs-pf-chip">📍 <?php echo esc_html( $restaurant->restaurant_name ); ?></span><?php endif; ?>
                </div>
            </aside>

            <section class="qrrs-pf-main">
                <header class="qrrs-pf-head">
                    <h3>Personal information</h3>
                    <p>Keep your name, email and address up to date.</p>
                </header>

                <?php if ( $success_msg ) : ?>
                    <div class="qrrs-pf-msg qrrs-pf-msg--ok" role="status"><?php echo esc_html( $success_msg ); ?></div>
                <?php endif; ?>
                <?php if ( $error_msg ) : ?>
                    <div class="qrrs-pf-msg qrrs-pf-msg--error" role="alert"><?php echo esc_html( $error_msg ); ?></div>
                <?php endif; ?>

                <div class="qrrs-pf-row">
                    <div class="qrrs-pf-field">
                        <label class="qrrs-pf-label" for="pf-name">Full name</label>
                        <input type="text" id="pf-name" class="qrrs-pf-input" name="display_name" value="<?php echo esc_attr( $user_info->display_name ); ?>" required maxlength="150">
                    </div>
                    <div class="qrrs-pf-field">
                        <label class="qrrs-pf-label" for="pf-user">Username <span class="qrrs-pf-hint">(read-only)</span></label>
                        <input type="text" id="pf-user" class="qrrs-pf-input is-readonly" value="<?php echo esc_attr( $user_info->user_login ); ?>" readonly>
                    </div>
                </div>

                <div class="qrrs-pf-row">
                    <div class="qrrs-pf-field">
                        <label class="qrrs-pf-label" for="pf-email">Email address</label>
                        <input type="email" id="pf-email" class="qrrs-pf-input" name="user_email" value="<?php echo esc_attr( $user_info->user_email ); ?>" required maxlength="100">
                    </div>
                </div>

                <div class="qrrs-pf-row">
                    <div class="qrrs-pf-field qrrs-pf-field--full">
                        <label class="qrrs-pf-label" for="pf-address">Mailing address</label>
                        <textarea id="pf-address" class="qrrs-pf-input qrrs-pf-textarea" name="staff_address" rows="3" maxlength="500"><?php echo esc_textarea( $address ); ?></textarea>
                    </div>
                </div>

                <div class="qrrs-pf-section-title">National ID</div>
                <div class="qrrs-pf-nid-row">
                    <div class="qrrs-pf-nid">
                        <div class="qrrs-pf-nid-label">NID front side</div>
                        <div class="qrrs-pf-nid-thumb<?php echo $nid_f ? '' : ' is-empty'; ?>"><img src="<?php echo esc_url( $nid_f ); ?>" id="nid-f-preview" alt="NID front" class="<?php echo $nid_f ? '' : 'is-hidden'; ?>"><span class="qrrs-pf-nid-empty<?php echo $nid_f ? ' is-hidden' : ''; ?>">No image</span></div>
                        <input type="hidden" name="nid_front" id="nid_f_url" value="<?php echo esc_attr( $nid_f ); ?>">
                        <div class="qrrs-pf-nid-actions">
                            <label class="qrrs-pf-btn qrrs-pf-btn--ghost qrrs-pf-pick" for="file-nid-f">Update front</label><input type="file" id="file-nid-f" name="nid_front_file" accept="image/jpeg,image/png,image/webp" class="is-hidden qrrs-pf-file" data-preview="#nid-f-preview">
                            <?php if ( $nid_f ) : ?><a href="<?php echo esc_url( $nid_f ); ?>" target="_blank" rel="noopener" class="qrrs-pf-link">View</a><?php endif; ?>
                        </div>
                    </div>

                    <div class="qrrs-pf-nid">
                        <div class="qrrs-pf-nid-label">NID back side</div>
                        <div class="qrrs-pf-nid-thumb<?php echo $nid_b ? '' : ' is-empty'; ?>"><img src="<?php echo esc_url( $nid_b ); ?>" id="nid-b-preview" alt="NID back" class="<?php echo $nid_b ? '' : 'is-hidden'; ?>"><span class="qrrs-pf-nid-empty<?php echo $nid_b ? ' is-hidden' : ''; ?>">No image</span></div>
                        <input type="hidden" name="nid_back" id="nid_b_url" value="<?php echo esc_attr( $nid_b ); ?>">
                        <div class="qrrs-pf-nid-actions">
                            <label class="qrrs-pf-btn qrrs-pf-btn--ghost qrrs-pf-pick" for="file-nid-b">Update back</label><input type="file" id="file-nid-b" name="nid_back_file" accept="image/jpeg,image/png,image/webp" class="is-hidden qrrs-pf-file" data-preview="#nid-b-preview">
                            <?php if ( $nid_b ) : ?><a href="<?php echo esc_url( $nid_b ); ?>" target="_blank" rel="noopener" class="qrrs-pf-link">View</a><?php endif; ?>
                        </div>
                    </div>
                </div>

                <div class="qrrs-pf-section-title">Security and password</div>
                <p class="qrrs-pf-hint-block">Leave these blank to keep your current password. A new password needs at least 8 characters.</p>
                <div class="qrrs-pf-row">
                    <div class="qrrs-pf-field">
                        <label class="qrrs-pf-label" for="pf-pw">New password</label>
                        <input type="password" id="pf-pw" class="qrrs-pf-input" name="new_password" autocomplete="new-password" minlength="8" placeholder="At least 8 characters">
                    </div>
                    <div class="qrrs-pf-field">
                        <label class="qrrs-pf-label" for="pf-pw2">Confirm password</label>
                        <input type="password" id="pf-pw2" class="qrrs-pf-input" name="confirm_password" autocomplete="new-password" minlength="8" placeholder="Type it again">
                    </div>
                </div>

                <div class="qrrs-pf-actions">
                    <button type="submit" name="update_profile" class="qrrs-pf-btn qrrs-pf-btn--primary">Save changes</button>
                </div>
            </section>
        </div>
    </form>
</div>

<script>
jQuery(function ($) {
    // a chosen picture shows at once, and is saved when the form is saved
    $(document).on('change', '.qrrs-pf-file', function () {
        var f = this.files && this.files[0];
        if (!f) return;
        if (!/^image\/(jpeg|png|webp)$/.test(f.type)) {
            alert_msg('Only JPG, PNG or WebP images are allowed.');
            this.value = '';
            return;
        }
        var url = URL.createObjectURL(f), prev = $(this).data('preview');
        if (prev && $(prev).length) {
            $(prev).attr('src', url).removeClass('is-hidden');
            $(prev).closest('.qrrs-pf-nid-thumb').removeClass('is-empty').find('.qrrs-pf-nid-empty').addClass('is-hidden');
        }
        if (this.id === 'file-photo') $('#profile-initial').addClass('is-hidden');
    });
    function alert_msg(t) {
        var box = $('.qrrs-pf-head').after('<div class="qrrs-pf-msg qrrs-pf-msg--error" role="alert">' + t + '</div>');
    }
    // Save shows a busy state, so the guest knows the change is being saved
    $('#qrrs-pf-form').on('submit', function () {
        var $b = $(this).find('[name="update_profile"]');
        $b.prop('disabled', true).addClass('is-busy').text('Saving…');
    });
    <?php if ( $logout_url ) : ?>
    setTimeout(function () { window.location.href = '<?php echo esc_js( $logout_url ); ?>'; }, 1800);
    <?php endif; ?>
});
</script>