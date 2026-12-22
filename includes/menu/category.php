<?php
if ( ! defined( 'ABSPATH' ) ) exit;

global $wpdb;
$cat_table = $wpdb->prefix . 'qrrs_categories';
$res_table = $wpdb->prefix . 'qrrs_restaurants';

// Can this user change menu categories? (role permission "Change items, prices & offers")
$can_menu = ! function_exists( 'qrrs_can' ) || qrrs_can( 'menu.edit' );

/** Resolve the selected outlet for admins and the fixed assignment for staff. */
$active_res_id = function_exists( 'qrrs_inventory_get_active_restaurant_id' )
    ? intval( qrrs_inventory_get_active_restaurant_id() )
    : intval( get_user_meta( get_current_user_id(), 'assigned_restaurant', true ) );

$edit_id   = isset( $_GET['edit_id'] ) ? intval( $_GET['edit_id'] ) : 0;
$edit_data = null;

if ( $edit_id > 0 ) {
    $edit_data = $wpdb->get_row(
        $wpdb->prepare( "SELECT * FROM {$cat_table} WHERE id = %d AND restaurant_id = %d", $edit_id, $active_res_id )
    );
}

if ( ! $active_res_id ) {
    echo '<div class="qrrs-cat-empty-state"><h3>Please select a restaurant from the dashboard first.</h3></div>';
    return;
}

// Fetch active restaurant display name safely
$active_res_row  = $wpdb->get_row(
    $wpdb->prepare( "SELECT * FROM {$res_table} WHERE id = %d LIMIT 1", $active_res_id ),
    ARRAY_A
);
$active_res_name = '';
if ( is_array( $active_res_row ) ) {
    foreach ( [ 'restaurant_name', 'name', 'title', 'property_name' ] as $col ) {
        if ( ! empty( $active_res_row[ $col ] ) ) {
            $active_res_name = (string) $active_res_row[ $col ];
            break;
        }
    }
}
if ( $active_res_name === '' ) {
    $active_res_name = 'Restaurant #' . $active_res_id;
}

$redirect_url = add_query_arg( [ 'tab' => 'categories' ], home_url( '/restaurant-dashboard/' ) );
$notice_html  = '';

/**
 * 2. Handle Actions (Add / Update / Status Toggle)
 */
if ( isset( $_POST['save_category'] ) ) {
    if ( ! $can_menu ) {
        $notice_html = '<div class="qrrs-toast error">Your role cannot change categories.</div>';
    } elseif ( ! isset( $_POST['qrrs_cat_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['qrrs_cat_nonce'] ) ), 'qrrs_save_category' ) ) {
        $notice_html = '<div class="qrrs-toast error">Security check failed. Please refresh and try again.</div>';
    } else {
        $post_edit_id = isset( $_POST['edit_category_id'] ) ? intval( $_POST['edit_category_id'] ) : $edit_id;
        $name         = isset( $_POST['cat_name'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['cat_name'] ) ) ) : '';
        $res_id       = $active_res_id;
        $image        = isset( $_POST['cat_image'] ) ? esc_url_raw( wp_unslash( $_POST['cat_image'] ) ) : '';
        $slug         = sanitize_title( $name );

        if ( $name === '' ) {
            $notice_html = '<div class="qrrs-toast error">Category name is required.</div>';
        } elseif ( $res_id <= 0 || ( function_exists( 'qrrs_user_can_use_restaurant' ) && ! qrrs_user_can_use_restaurant( $res_id ) ) ) {
            $notice_html = '<div class="qrrs-toast error">Invalid restaurant selected.</div>';
        } elseif ( $post_edit_id > 0 && ! $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$cat_table} WHERE id = %d AND restaurant_id = %d", $post_edit_id, $res_id ) ) ) {
            { qrrs_page_notice( 'You cannot edit a category from another restaurant.' ); return; }
        } else {
            $data_array = [
                'restaurant_id' => $res_id,
                'category_name' => $name,
                'slug'          => $slug,
                'image'         => $image,
            ];
            $format = [ '%d', '%s', '%s', '%s' ];

            if ( $post_edit_id > 0 ) {
                $updated = $wpdb->update(
                    $cat_table,
                    $data_array,
                    [ 'id' => $post_edit_id, 'restaurant_id' => $res_id ],
                    $format,
                    [ '%d', '%d' ]
                );
                if ( $updated !== false ) {
                    $notice_html = '<div class="qrrs-toast success">Category updated successfully!</div>';
                    $notice_html .= '<script>setTimeout(function(){ window.location.href = ' . wp_json_encode( $redirect_url ) . '; }, 1100);</script>';
                } else {
                    $notice_html = '<div class="qrrs-toast error">DB Error: ' . esc_html( $wpdb->last_error ) . '</div>';
                }
            } else {
                $data_array['status'] = 'available';
                $format[]             = '%s';
                $inserted             = $wpdb->insert( $cat_table, $data_array, $format );
                if ( $inserted ) {
                    $notice_html = '<div class="qrrs-toast success">Category "' . esc_html( $name ) . '" created successfully!</div>';
                    $notice_html .= '<script>setTimeout(function(){ window.location.href = ' . wp_json_encode( $redirect_url ) . '; }, 1100);</script>';
                } else {
                    $notice_html = '<div class="qrrs-toast error">DB Error: ' . esc_html( $wpdb->last_error ) . '</div>';
                }
            }
        }
    }
}

// Active / Inactive toggle (no delete)
if ( isset( $_GET['action'] ) && $_GET['action'] === 'toggle_status' && isset( $_GET['id'] ) ) {
    if ( ! $can_menu ) {
        $notice_html = '<div class="qrrs-toast error">Your role cannot change categories.</div>';
    } elseif ( ! isset( $_GET['_wpnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ), 'qrrs_toggle_cat_' . intval( $_GET['id'] ) ) ) {
        $notice_html = '<div class="qrrs-toast error">Invalid or expired action link.</div>';
    } else {
        $cat_id         = intval( $_GET['id'] );
        $current_status = $wpdb->get_var(
            $wpdb->prepare( "SELECT status FROM {$cat_table} WHERE id = %d AND restaurant_id = %d", $cat_id, $active_res_id )
        );
        if ( $current_status !== null ) {
            $new_status = ( $current_status === 'inactive' ) ? 'available' : 'inactive';
            $wpdb->update(
                $cat_table,
                [ 'status' => $new_status ],
                [ 'id' => $cat_id, 'restaurant_id' => $active_res_id ],
                [ '%s' ],
                [ '%d', '%d' ]
            );
            $notice_html = '<div class="qrrs-toast success">Category status updated successfully!</div>';
            $notice_html .= '<script>setTimeout(function(){ window.location.href = ' . wp_json_encode( $redirect_url ) . '; }, 900);</script>';
        }
    }
}

$placeholder_img = 'data:image/svg+xml;utf8,' . rawurlencode(
    '<svg xmlns="http://www.w3.org/2000/svg" width="80" height="80" viewBox="0 0 80 80"><rect width="80" height="80" rx="10" fill="#f97316" fill-opacity="0.14"/><text x="50%" y="52%" dominant-baseline="middle" text-anchor="middle" fill="#ea580c" font-family="Arial,sans-serif" font-size="11" font-weight="700">IMG</text></svg>'
);

$is_editing      = ( $edit_id > 0 && $edit_data );
$modal_open_init = ( $can_menu && $is_editing ) ? 'is-open' : '';
$modal_title_txt = $is_editing ? 'Edit Category' : 'Add New Category';
$modal_sub_txt   = $is_editing ? 'Update category details for ' . $active_res_name : 'Create a new menu category for ' . $active_res_name;
$submit_btn_txt  = $is_editing ? 'Update Category' : 'Save Category';
$form_edit_id    = $is_editing ? intval( $edit_data->id ) : 0;
$form_cat_name   = $is_editing ? (string) $edit_data->category_name : '';
$form_cat_image  = ( $is_editing && ! empty( $edit_data->image ) ) ? (string) $edit_data->image : '';
$preview_img     = $form_cat_image !== '' ? $form_cat_image : $placeholder_img;
$preview_label   = $form_cat_name !== '' ? $form_cat_name : 'New Category Preview';

$categories = $wpdb->get_results(
    $wpdb->prepare(
        "SELECT * FROM {$cat_table} WHERE restaurant_id = %d ORDER BY id DESC",
        $active_res_id
    )
);
?>

<div class="qrrs-cat-page">
    <?php echo $notice_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>

    <div class="qrrs-cat-card">
        <div class="qrrs-cat-header">
            <div class="qrrs-cat-title-group">
                <h3 class="qrrs-cat-title">
                    <span class="qrrs-cat-title-badge">
                        <span class="material-icons-outlined qrrs-cat-title-icon">folder</span>
                    </span>
                    <span>Categories for <?php echo esc_html( $active_res_name ); ?></span>
                </h3>
                <p class="qrrs-cat-subtitle">Organize menu categories, thumbnails, and active status.</p>
            </div>

            <?php if ( $can_menu ) : ?>
                <button type="button" class="qrrs-cat-btn-add" id="qrrsOpenAddCategoryModal">
                    <span class="qrrs-cat-btn-icon">+</span>
                    <span>Add New Category</span>
                </button>
            <?php endif; ?>
        </div>

        <div class="qrrs-cat-table-scroll">
            <table class="qrrs-cat-table">
                <thead>
                    <tr>
                        <th class="qrrs-cat-thumb-col">Image</th>
                        <th>Category Name</th>
                        <th>Status</th>
                        <th class="is-right">Action</th>
                    </tr>
                </thead>
                <tbody>
                <?php if ( $categories ) :
                    foreach ( $categories as $row ) :
                        $img_url     = ! empty( $row->image ) ? $row->image : $placeholder_img;
                        $is_inactive = ( isset( $row->status ) && $row->status === 'inactive' );
                        $raw_toggle  = add_query_arg(
                            [
                                'tab'    => 'categories',
                                'action' => 'toggle_status',
                                'id'     => intval( $row->id ),
                            ],
                            home_url( '/restaurant-dashboard/' )
                        );
                        $toggle_link = wp_nonce_url( $raw_toggle, 'qrrs_toggle_cat_' . intval( $row->id ) );
                        ?>
                        <tr>
                            <td class="qrrs-cat-thumb-col">
                                <img src="<?php echo esc_url( $img_url ); ?>" alt="<?php echo esc_attr( $row->category_name ); ?>" class="qrrs-cat-thumb">
                            </td>
                            <td>
                                <span class="qrrs-cat-name"><?php echo esc_html( $row->category_name ); ?></span>
                            </td>
                            <td>
                                <?php if ( $is_inactive ) : ?>
                                    <span class="qrrs-cat-badge qrrs-cat-badge--inactive">Inactive</span>
                                <?php else : ?>
                                    <span class="qrrs-cat-badge qrrs-cat-badge--active">Active</span>
                                <?php endif; ?>
                            </td>
                            <td class="is-right">
                                <?php if ( $can_menu ) : ?>
                                    <div class="qrrs-cat-actions">
                                        <button type="button"
                                            class="qrrs-cat-btn-edit qrrs-edit-cat-trigger"
                                            data-id="<?php echo intval( $row->id ); ?>"
                                            data-name="<?php echo esc_attr( $row->category_name ); ?>"
                                            data-image="<?php echo esc_attr( $row->image ?? '' ); ?>">
                                            Edit
                                        </button>
                                        <a href="<?php echo esc_url( $toggle_link ); ?>"
                                           class="<?php echo $is_inactive ? 'qrrs-cat-btn-toggle--on' : 'qrrs-cat-btn-toggle--off'; ?>">
                                            <?php echo $is_inactive ? 'Set Active' : 'Set Inactive'; ?>
                                        </a>
                                    </div>
                                <?php else : ?>
                                    <span class="qrrs-cat-view-only qrrs-lock" title="Locked for your role">🔒</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach;
                else : ?>
                    <tr>
                        <td colspan="4" class="qrrs-cat-empty-cell">No categories found for this restaurant.</td>
                    </tr>
                <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>

    <?php if ( $can_menu ) : ?>
    <div class="qrrs-cat-modal <?php echo esc_attr( $modal_open_init ); ?>" id="qrrsCategoryModal" role="dialog" aria-modal="true" aria-labelledby="qrrsCategoryModalTitle">
        <div class="qrrs-cat-modal-dialog">
            <div class="qrrs-cat-modal-header">
                <div class="qrrs-cat-modal-heading">
                    <span class="qrrs-cat-modal-icon-wrap">
                        <span class="material-icons-outlined qrrs-cat-modal-title-icon" id="qrrsCategoryModalIcon"><?php echo $is_editing ? 'edit_note' : 'create_new_folder'; ?></span>
                    </span>
                    <div class="qrrs-cat-modal-titles">
                        <h3 class="qrrs-cat-modal-title" id="qrrsCategoryModalTitle"><?php echo esc_html( $modal_title_txt ); ?></h3>
                        <p class="qrrs-cat-modal-sub" id="qrrsCategoryModalSub"><?php echo esc_html( $modal_sub_txt ); ?></p>
                    </div>
                </div>
                <button type="button" class="qrrs-cat-modal-close" id="qrrsCloseCategoryModal" aria-label="Close modal">×</button>
            </div>

            <form method="POST" class="qrrs-form" id="qrrsCategoryForm">
                <?php wp_nonce_field( 'qrrs_save_category', 'qrrs_cat_nonce' ); ?>
                <input type="hidden" name="edit_category_id" id="qrrs_edit_category_id" value="<?php echo intval( $form_edit_id ); ?>">
                <input type="hidden" name="restaurant_id" value="<?php echo intval( $active_res_id ); ?>">

                <div class="qrrs-cat-modal-body">
                    <div class="qrrs-cat-form-stack">
                        <div class="qrrs-cat-field">
                            <label class="qrrs-cat-label">Target Restaurant</label>
                            <input type="text" value="<?php echo esc_attr( $active_res_name ); ?>" disabled class="qrrs-cat-input">
                        </div>

                        <div class="qrrs-cat-field">
                            <label class="qrrs-cat-label" for="qrrs_cat_name">Category Name</label>
                            <input id="qrrs_cat_name" type="text" name="cat_name" required
                                value="<?php echo esc_attr( $form_cat_name ); ?>"
                                placeholder="e.g. Woodfired Pizza, Burgers, Drinks" class="qrrs-cat-input">
                        </div>

                        <div class="qrrs-cat-field">
                            <label class="qrrs-cat-label">Category Image</label>
                            <div class="qrrs-cat-drop-card">
                                <button type="button" class="qrrs-cat-img-upload-btn" id="qrrsUploadCatImgBtn" title="Click to choose image">
                                    <img src="<?php echo esc_url( $preview_img ); ?>" id="cat-img-preview" alt="Category preview">
                                </button>
                                <input type="hidden" name="cat_image" id="cat_image_url" value="<?php echo esc_attr( $form_cat_image ); ?>">
                                <div class="qrrs-cat-upload-meta">
                                    <span class="qrrs-cat-upload-title">Upload or pick from Media Library</span>
                                    <span class="qrrs-cat-upload-hint">Square images look best on menu grids.</span>
                                    <div class="qrrs-cat-upload-btns">
                                        <button type="button" class="qrrs-cat-btn-pick" id="qrrsPickCatImgAction">Choose Image</button>
                                        <button type="button" class="qrrs-cat-btn-clear" id="qrrsClearCatImgBtn">Remove</button>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <div class="qrrs-cat-live-preview">
                            <div class="qrrs-cat-live-left">
                                <img src="<?php echo esc_url( $preview_img ); ?>" id="qrrsLivePreviewImg" alt="" class="qrrs-cat-live-avatar">
                                <span class="qrrs-cat-live-name" id="qrrsLivePreviewName"><?php echo esc_html( $preview_label ); ?></span>
                            </div>
                            <span class="qrrs-cat-live-tag">Live Preview</span>
                        </div>
                    </div>
                </div>

                <div class="qrrs-cat-modal-footer">
                    <button type="button" class="qrrs-cat-btn-cancel" id="qrrsCancelCategoryModal">Cancel</button>
                    <button type="submit" name="save_category" class="qrrs-cat-btn-submit" id="qrrsSubmitCategoryBtn"><?php echo esc_html( $submit_btn_txt ); ?></button>
                </div>
            </form>
        </div>
    </div>
    <?php endif; ?>
</div>

<script>
jQuery(document).ready(function($) {
    var placeholderImg = <?php echo wp_json_encode( $placeholder_img ); ?>;
    var resName = <?php echo wp_json_encode( $active_res_name ); ?>;
    var $modal = $('#qrrsCategoryModal');

    function syncLivePreview() {
        var val = $.trim($('#qrrs_cat_name').val());
        var imgSrc = $('#cat-img-preview').attr('src') || placeholderImg;
        $('#qrrsLivePreviewName').text(val !== '' ? val : 'New Category Preview');
        $('#qrrsLivePreviewImg').attr('src', imgSrc);
    }

    function openAddModal() {
        $('#qrrs_edit_category_id').val('0');
        $('#qrrs_cat_name').val('');
        $('#cat_image_url').val('');
        $('#cat-img-preview').attr('src', placeholderImg);
        $('#qrrsCategoryModalIcon').text('create_new_folder');
        $('#qrrsCategoryModalTitle').text('Add New Category');
        $('#qrrsCategoryModalSub').text('Create a new menu category for ' + resName);
        $('#qrrsSubmitCategoryBtn').text('Save Category');
        syncLivePreview();
        $modal.addClass('is-open');
        setTimeout(function() { $('#qrrs_cat_name').trigger('focus'); }, 60);
    }

    function openEditModal(id, name, image) {
        $('#qrrs_edit_category_id').val(id || '0');
        $('#qrrs_cat_name').val(name || '');
        $('#cat_image_url').val(image || '');
        $('#cat-img-preview').attr('src', image ? image : placeholderImg);
        $('#qrrsCategoryModalIcon').text('edit_note');
        $('#qrrsCategoryModalTitle').text('Edit Category');
        $('#qrrsCategoryModalSub').text('Update category details for ' + resName);
        $('#qrrsSubmitCategoryBtn').text('Update Category');
        syncLivePreview();
        $modal.addClass('is-open');
        setTimeout(function() { $('#qrrs_cat_name').trigger('focus'); }, 60);
    }

    function closeModal() {
        $modal.removeClass('is-open');
    }

    $('#qrrs_cat_name').on('input', syncLivePreview);

    $('#qrrsOpenAddCategoryModal').on('click', function(e) {
        e.preventDefault();
        openAddModal();
    });

    $(document).on('click', '.qrrs-edit-cat-trigger', function(e) {
        e.preventDefault();
        var $btn = $(this);
        openEditModal($btn.data('id'), $btn.data('name'), $btn.data('image'));
    });

    $('#qrrsCloseCategoryModal, #qrrsCancelCategoryModal').on('click', function(e) {
        e.preventDefault();
        closeModal();
    });

    $modal.on('click', function(e) {
        if ($(e.target).is($modal)) {
            closeModal();
        }
    });

    $(document).on('keydown', function(e) {
        if (e.key === 'Escape' && $modal.hasClass('is-open')) {
            closeModal();
        }
    });

    if ($('.qrrs-toast').length > 0) {
        setTimeout(function() {
            $('.qrrs-toast').addClass('toast-fade-out');
            setTimeout(function() { $('.qrrs-toast').remove(); }, 500);
        }, 3000);
    }

    $('#qrrsUploadCatImgBtn, #qrrsPickCatImgAction').on('click', function(e) {
        e.preventDefault();
        if (typeof wp === 'undefined' || !wp.media) {
            return;
        }
        var uploader = wp.media({
            title: 'Select Category Image',
            multiple: false
        }).on('select', function() {
            var attachment = uploader.state().get('selection').first().toJSON();
            $('#cat_image_url').val(attachment.url);
            $('#cat-img-preview').attr('src', attachment.url);
            syncLivePreview();
        }).open();
    });

    $('#qrrsClearCatImgBtn').on('click', function(e) {
        e.preventDefault();
        $('#cat_image_url').val('');
        $('#cat-img-preview').attr('src', placeholderImg);
        syncLivePreview();
    });
});
</script>