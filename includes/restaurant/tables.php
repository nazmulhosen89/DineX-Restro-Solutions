<?php
if ( ! defined( 'ABSPATH' ) ) exit;

global $wpdb;
$table_db = $wpdb->prefix . 'qrrs_tables';
$res_db   = $wpdb->prefix . 'qrrs_restaurants';

$active_res_id = function_exists( 'qrrs_inventory_get_active_restaurant_id' )
    ? intval( qrrs_inventory_get_active_restaurant_id() )
    : intval( get_user_meta( get_current_user_id(), 'assigned_restaurant', true ) );

if (!$active_res_id) {
    echo '<div class="tables-empty-notice"><h3>❌ Please select a restaurant from the dashboard first.</h3></div>';
    return;
}

// Add table
if ( isset($_POST['add_table']) ) {
    check_admin_referer( 'qrrs_add_table_' . $active_res_id );
    if ( function_exists( 'qrrs_user_can_use_restaurant' ) && ! qrrs_user_can_use_restaurant( $active_res_id ) ) {
        wp_die( 'You cannot add tables to this restaurant.' );
    }
    if ( ! function_exists( 'qrrs_user_can_menu_at_restaurant' ) || ! qrrs_user_can_menu_at_restaurant( 'tables', $active_res_id )
        || ! function_exists( 'qrrs_user_can_action_at_restaurant' ) || ! qrrs_user_can_action_at_restaurant( 'tables.manage', $active_res_id ) ) {
        wp_die( 'Your role cannot manage tables.' );
    }
    $res_id   = $active_res_id;
    $t_name   = sanitize_text_field($_POST['table_name']);
    $capacity = intval($_POST['capacity']);
    $qr_token = wp_generate_password(12, false);

    $wpdb->insert($table_db, [
        'restaurant_id' => $res_id,
        'table_name'    => $t_name,
        'capacity'      => $capacity,
        'qr_token'      => $qr_token,
        'status'        => 'available'
    ]);
    echo "<div class='qrrs-toast success'>Table '" . esc_html($t_name) . "' added successfully!</div>";
}

// Toggle table status (Active / Inactive)
if ( isset($_GET['action']) && $_GET['action'] == 'toggle_status' && isset($_GET['id']) ) {
    $table_id = intval($_GET['id']);
    check_admin_referer( 'qrrs_toggle_table_' . $table_id );
    if ( function_exists( 'qrrs_user_can_use_restaurant' ) && ! qrrs_user_can_use_restaurant( $active_res_id ) ) {
        wp_die( 'You cannot change tables for this restaurant.' );
    }
    if ( ! function_exists( 'qrrs_user_can_menu_at_restaurant' ) || ! qrrs_user_can_menu_at_restaurant( 'tables', $active_res_id )
        || ! function_exists( 'qrrs_user_can_action_at_restaurant' ) || ! qrrs_user_can_action_at_restaurant( 'tables.manage', $active_res_id ) ) {
        wp_die( 'Your role cannot manage tables.' );
    }
    $current_status = $wpdb->get_var($wpdb->prepare("SELECT status FROM $table_db WHERE id = %d AND restaurant_id = %d", $table_id, $active_res_id));

    $new_status = ($current_status == 'inactive') ? 'available' : 'inactive';

    $wpdb->update($table_db, ['status' => $new_status], ['id' => $table_id, 'restaurant_id' => $active_res_id]);
    echo "<div class='qrrs-toast success'>Table status updated successfully!</div>";
    echo "<script>setTimeout(function(){ window.location.href='?tab=tables'; }, 1000);</script>";
}

$active_res_name = $wpdb->get_var($wpdb->prepare("SELECT restaurant_name FROM $res_db WHERE id = %d", $active_res_id));
?>

<script src="<?php echo esc_url( QRRS_URL . 'assets/vendor/qrcodejs/qrcode.min.js' ); ?>"></script>



<?php $can_manage_tables = function_exists( 'qrrs_user_can_action_at_restaurant' ) && qrrs_user_can_action_at_restaurant( 'tables.manage', $active_res_id ); ?>
<?php if ( $can_manage_tables ) : ?><div class="qrrs-card">
    <div class="card-header">
        <h3><span class="material-icons-outlined">add_circle</span> Add New Table for <?php echo esc_html($active_res_name); ?></h3>
    </div>

    <form method="POST" class="qrrs-form">
        <?php wp_nonce_field( 'qrrs_add_table_' . $active_res_id ); ?>
        <div class="qrrs-form-grid">
            <div class="form-col">
                <label>Current Restaurant</label>
                <input type="text" class="form-input" value="<?php echo esc_attr($active_res_name); ?>" disabled>
                <input type="hidden" name="restaurant_id" value="<?php echo esc_attr($active_res_id); ?>">
            </div>

            <div class="form-col">
                <label>Table Name/Number</label>
                <input type="text" name="table_name" class="form-input" placeholder="e.g. Table 01" required>
            </div>

            <div class="form-col">
                <label>Capacity</label>
                <input type="number" name="capacity" class="form-input" value="4" min="1">
            </div>

            <div class="form-col form-col--submit">
                <button type="submit" name="add_table" class="btn-create-table">
                    <span class="material-icons-outlined">add</span> Create Table
                </button>
            </div>
        </div>
    </form>
</div><?php endif; ?>

<div class="qrrs-card-table">
    <div class="card-header">
        <h3><span class="material-icons-outlined">manage_history</span> Manage Tables (<?php echo esc_html($active_res_name); ?>)</h3>
        <div class="table-header-actions">
            <button type="button" id="print-all-qr" class="btn-print-all-qr">
                🖨️ Print All QR Codes
            </button>
        </div>
    </div>

    <div class="table-toolbar">
        <div class="table-filter-pills" role="tablist" aria-label="Filter tables">
            <button type="button" class="table-filter-pill is-active" data-table-filter="all">All</button>
            <button type="button" class="table-filter-pill" data-table-filter="active">Active</button>
            <button type="button" class="table-filter-pill" data-table-filter="inactive">Inactive</button>
        </div>
        <div class="table-search-box">
            <span class="material-icons-outlined">search</span>
            <input type="text" id="qrrsTableSearch" class="table-search-input" placeholder="Search table or token...">
        </div>
    </div>

    <div class="qrrs-table-scroll">
        <table class="qrrs-table" id="qrrsTablesList">
            <thead>
                <tr>
                    <th>Table Name</th>
                    <th>Capacity</th>
                    <th>Status</th>
                    <th>QR Code</th>
                    <th>QR Token</th>
                    <th class="is-right">Action</th>
                </tr>
            </thead>
            <tbody>
                <?php
                $tables = $wpdb->get_results($wpdb->prepare(
                    "SELECT * FROM $table_db WHERE restaurant_id = %d ORDER BY id DESC",
                    $active_res_id
                ));

                if ($tables):
                    foreach ($tables as $row):
                        $qr_link = home_url('/menu/?token=' . $row->qr_token);
                        $is_inactive = ($row->status === 'inactive');
                        $status_slug = $is_inactive ? 'inactive' : 'active';
                ?>
                <tr class="qrrs-table-row"
                    data-status="<?php echo esc_attr($status_slug); ?>"
                    data-search="<?php echo esc_attr(strtolower($row->table_name . ' ' . $row->qr_token)); ?>">
                    <td><strong class="table-name-cell"><?php echo esc_html($row->table_name); ?></strong></td>
                    <td class="table-capacity-cell"><?php echo intval($row->capacity); ?> Persons</td>

                    <td>
                        <?php if ($is_inactive): ?>
                            <span class="table-status-badge is-inactive">Inactive</span>
                        <?php else: ?>
                            <span class="table-status-badge is-active">Active</span>
                        <?php endif; ?>
                    </td>

                    <td>
                        <button type="button"
                                class="print-qr-btn"
                                data-link="<?php echo esc_url($qr_link); ?>"
                                data-table="<?php echo esc_attr($row->table_name); ?>"
                                data-res="<?php echo esc_attr($active_res_name); ?>">
                            🖨️ Print QR
                        </button>
                    </td>

                    <td>
                        <button type="button"
                                class="table-token-btn"
                                data-token="<?php echo esc_attr($row->qr_token); ?>"
                                title="Click to copy token">
                            <span class="token-text"><?php echo esc_html($row->qr_token); ?></span>
                        </button>
                    </td>

                    <td class="is-right">
                        <?php if ( $can_manage_tables ) : ?>
                        <a href="<?php echo esc_url( wp_nonce_url( add_query_arg( [ 'tab' => 'tables', 'action' => 'toggle_status', 'id' => intval( $row->id ) ], home_url( '/restaurant-dashboard/' ) ), 'qrrs_toggle_table_' . intval( $row->id ) ) ); ?>"
                           class="table-toggle-btn <?php echo $is_inactive ? 'to-active' : 'to-inactive'; ?>">
                            <?php echo $is_inactive ? 'Set Active' : 'Set Inactive'; ?>
                        </a>
                        <?php else : ?><span class="table-status-badge">View only</span><?php endif; ?>
                    </td>
                </tr>
                <?php endforeach; else: ?>
                    <tr><td colspan="6" class="table-empty-row">No tables created yet.</td></tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<div id="print-all-container" class="is-hidden"></div>

<div id="qrModal" class="qr-modal" role="dialog" aria-modal="true" aria-labelledby="modal-res-name">
    <div class="qr-modal-content">
        <button type="button" class="close-modal" aria-label="Close QR modal">&times;</button>
        <div id="printable-qr-area" class="printable-qr-box">
            <h2 id="modal-res-name" class="modal-res-title"></h2>
            <h3 id="modal-table-name" class="modal-table-title"></h3>
            <div class="qr-code-holder">
                <div id="qrcode"></div>
            </div>
            <p class="qr-scan-caption">Scan to View Menu &amp; Order</p>
        </div>
        <button type="button" onclick="printQR()" class="save-btn">Print Now</button>
    </div>
</div>

<script>
jQuery(document).ready(function($) {

    function handleToast() {
        if ($('.qrrs-toast').length > 0) {
            setTimeout(function() {
                $('.qrrs-toast').addClass('toast-fade-out');
                setTimeout(function() {
                    $('.qrrs-toast').remove();
                }, 500);
            }, 3000);
        }
    }
    handleToast();

    // Filter & Search tables
    let currentTableFilter = 'all';

    function applyTableFilters() {
        const query = ($('#qrrsTableSearch').val() || '').toLowerCase().trim();
        let visibleCount = 0;

        $('#qrrsTablesList tbody tr.qrrs-table-row').each(function() {
            const row = $(this);
            const status = row.data('status');
            const haystack = String(row.data('search') || '');
            const matchesStatus = (currentTableFilter === 'all' || status === currentTableFilter);
            const matchesQuery = (!query || haystack.indexOf(query) !== -1);

            if (matchesStatus && matchesQuery) {
                row.removeClass('is-hidden');
                visibleCount++;
            } else {
                row.addClass('is-hidden');
            }
        });

        $('#qrrsTablesList tbody tr.qrrs-no-match-row').remove();
        if ($('#qrrsTablesList tbody tr.qrrs-table-row').length > 0 && visibleCount === 0) {
            $('#qrrsTablesList tbody').append(
                '<tr class="qrrs-no-match-row"><td colspan="6" class="table-empty-row">No matching tables found.</td></tr>'
            );
        }
    }

    $('.table-filter-pill').on('click', function() {
        $('.table-filter-pill').removeClass('is-active');
        $(this).addClass('is-active');
        currentTableFilter = $(this).data('table-filter') || 'all';
        applyTableFilters();
    });

    $('#qrrsTableSearch').on('input', applyTableFilters);

    // Click token to copy
    $(document).on('click', '.table-token-btn', function() {
        const btn = $(this);
        const token = btn.data('token');
        if (!token) return;

        if (navigator.clipboard && navigator.clipboard.writeText) {
            navigator.clipboard.writeText(token);
        }
        const label = btn.find('.token-text');
        const original = label.text();
        btn.addClass('is-copied');
        label.text('Copied!');
        setTimeout(function() {
            btn.removeClass('is-copied');
            label.text(original);
        }, 1200);
    });

    // Print All QR Codes
    $('#print-all-qr').on('click', function() {
        const tables = [];
        $('.print-qr-btn').each(function() {
            tables.push({
                link: $(this).data('link'),
                table: $(this).data('table'),
                res: $(this).data('res')
            });
        });

        if (tables.length === 0) {
            alert('No tables found to print!');
            return;
        }

        const printWindow = window.open('', '_blank');
        printWindow.document.write('<html><head><title>Print All QR</title>');
        printWindow.document.write('<style>@media print { .qr-item { page-break-inside: avoid; margin-bottom: 40px; text-align: center; font-family: sans-serif; float: left; width: 33.33%; padding: 15px; box-sizing: border-box; } img, canvas { max-width: 100%; height: auto; display: block; margin: 10px auto; } }</style>');
        printWindow.document.write('</head><body><div id="all-qr-wrapper"></div></body></html>');
        printWindow.document.close();

        const wrapper = printWindow.document.getElementById('all-qr-wrapper');

        tables.forEach(function(item, index) {
            const itemDiv = printWindow.document.createElement('div');
            itemDiv.className = 'qr-item';
            itemDiv.innerHTML = `
                <h2 style="font-size:16px; margin:0; color:#000;">${item.res}</h2>
                <h3 style="font-size:18px; margin:5px 0; color:#333;">${item.table}</h3>
                <div id="qr-all-${index}"></div>
                <p style="font-size:12px; color:#666; margin:5px 0 0 0;">Scan to Order</p>
            `;
            wrapper.appendChild(itemDiv);

            new QRCode(printWindow.document.getElementById('qr-all-' + index), {
                text: item.link,
                width: 220,
                height: 220
            });
        });

        setTimeout(function() {
            printWindow.print();
            printWindow.close();
        }, 1000);
    });

    // Single QR Modal
    const qrcode = new QRCode(document.getElementById("qrcode"), {
        width: 200,
        height: 200
    });

    function closeQrModal() {
        $('#qrModal').removeClass('is-open');
    }

    $('.print-qr-btn').on('click', function() {
        const link = $(this).data('link');
        const table = $(this).data('table');
        const res = $(this).data('res');

        $('#modal-res-name').text(res);
        $('#modal-table-name').text(table);
        qrcode.clear();
        qrcode.makeCode(link);
        $('#qrModal').addClass('is-open');
    });

    $('.close-modal').on('click', closeQrModal);

    $('#qrModal').on('click', function(e) {
        if (e.target === this) closeQrModal();
    });

    $(document).on('keydown', function(e) {
        if (e.key === 'Escape' && $('#qrModal').hasClass('is-open')) {
            closeQrModal();
        }
    });
});

function printQR() {
    const resName = document.getElementById('modal-res-name').textContent;
    const tableName = document.getElementById('modal-table-name').textContent;
    const qrHolder = document.getElementById('qrcode');
    const canvas = qrHolder.querySelector('canvas');
    const img = qrHolder.querySelector('img');
    const qrSrc = canvas ? canvas.toDataURL('image/png') : (img ? img.src : '');

    if (!qrSrc) return;

    const printWindow = window.open('', '_blank', 'width=420,height=520');
    printWindow.document.write(`
        <html>
        <head>
            <title>${tableName} - QR Code</title>
            <style>
                body { font-family: sans-serif; text-align: center; padding: 32px 16px; color: #111; }
                h2 { margin: 0 0 6px; font-size: 20px; }
                h3 { margin: 0 0 18px; font-size: 16px; color: #444; }
                img { width: 220px; height: 220px; display: block; margin: 0 auto 14px; }
                p { margin: 0; font-size: 13px; color: #666; }
            </style>
        </head>
        <body>
            <h2>${resName}</h2>
            <h3>${tableName}</h3>
            <img src="${qrSrc}" alt="QR Code">
            <p>Scan to View Menu &amp; Order</p>
        </body>
        </html>
    `);
    printWindow.document.close();
    printWindow.onload = function() {
        printWindow.focus();
        printWindow.print();
        printWindow.close();
    };
}
</script>
