<?php
if ( ! defined( 'ABSPATH' ) ) exit;

global $wpdb;
$active_res_id = isset($active_res_id) ? $active_res_id : (isset($_SESSION['qrrs_active_res_id']) ? $_SESSION['qrrs_active_res_id'] : 0);
if ( ! $active_res_id ) return;

$restaurant  = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->prefix}qrrs_restaurants WHERE id = %d", $active_res_id));
$res_name    = !empty($restaurant->restaurant_name) ? $restaurant->restaurant_name : get_bloginfo('name');
$res_address = !empty($restaurant->address)         ? $restaurant->address         : '';
$res_phone   = !empty($restaurant->phone)           ? $restaurant->phone           : '';
$res_logo    = !empty($restaurant->restaurant_logo) ? $restaurant->restaurant_logo : '';
$res_bin     = !empty($restaurant->bin_number)      ? $restaurant->bin_number      : '';
?>

<div class="report-layout">

    <aside class="rp-aside">
        <h4 class="rp-aside-title">Filter VAT / Service</h4>

        <form id="tax-report-form" class="rp-filter-form">
            <input type="hidden" name="restaurant_id" value="<?php echo $active_res_id; ?>">

            <div class="filter-group">
                <label class="rp-label rp-label-caps">Report Type</label>
                <select name="tax_report_type" id="tax-report-type" class="filter-input">
                    <option value="vat">VAT Calculation</option>
                    <option value="service_charge">Service Charge Calculation</option>
                </select>
            </div>

            <div class="filter-group">
                <label class="rp-label rp-label-caps">Date Range</label>
                <div class="rp-input-wrap">
                    <input type="text" id="tax-date-range" name="date_range" class="filter-input rp-date-input" placeholder="Select dates..." readonly>
                    <span class="rp-input-icon">📅</span>
                </div>
            </div>

            <button type="button" id="generate-tax-report" class="qrrs-btn-primary">Generate Report</button>
        </form>
    </aside>

    <main class="rp-main rp-main-pad">

        <div id="tax-report-action-bar" class="rp-tx-1">
            <h4 id="tax-report-title" class="rp-section-title rp-section-title-lg">VAT Report</h4>
            <div class="rp-toolbar">
                <button onclick="printTaxReport()" class="rp-btn-ghost">
                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="6 9 6 2 18 2 18 9"/><path d="M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2"/><rect x="6" y="14" width="12" height="8"/></svg>Print
                </button>
                <button onclick="exportTaxExcel()" class="rp-btn-excel">Excel</button>
                <button onclick="exportTaxPDF()" class="rp-btn-pdf">PDF</button>
            </div>
        </div>

        <div id="tax-report-result">
            <div class="rp-placeholder">
                <div class="rp-icon-lg">📜</div>
                <h4>Ready to Generate Report</h4>
                <p>Choose your parameters and click the button.</p>
            </div>
        </div>
    </main>
</div>

<script>
var qrrsTaxResInfo = { name:"<?php echo esc_js($res_name); ?>", address:"<?php echo esc_js($res_address); ?>", phone:"<?php echo esc_js($res_phone); ?>", logo:"<?php echo esc_js($res_logo); ?>", bin:"<?php echo esc_js($res_bin); ?>" };
var taxReportTitles = { 'vat':'VAT Calculation Report', 'service_charge':'Service Charge Calculation Report' };

jQuery(document).ready(function($) {
    $("#tax-date-range").flatpickr({ mode:"range", dateFormat:"Y-m-d", defaultDate:["<?php echo date('Y-m-01'); ?>","<?php echo date('Y-m-d'); ?>"] });

    $('#generate-tax-report').on('click', function() {
        var $btn = $(this), reportType = $('#tax-report-type').val();
        $btn.prop('disabled', true).text('Generating...');
        $('#tax-report-title').text(taxReportTitles[reportType] || 'Tax Report');

        $.post(qrrs_vars.ajax_url, { action:'fetch_tax_report', formData:$('#tax-report-form').serialize(), security:qrrs_vars.nonce }, function(response) {
            $btn.prop('disabled', false).text('Generate Report');
            if (response.success && response.data && response.data.data) {
                $('#tax-report-result').html(response.data.data);
                $('#tax-report-action-bar').css('display', 'flex');
            } else {
                $('#tax-report-result').html('<p class="rp-err rp-err-center">No data found.</p>');
            }
        });
    });
});

function buildTaxHeader(dateRange) {
    var info = qrrsTaxResInfo;
    var logoHtml = info.logo ? '<img src="'+info.logo+'" class="rp-tx-2"><br>' : '';
    var binHtml  = info.bin  ? '<p class="rp-note-xs">BIN: '+info.bin+'</p>' : '';
    var title    = document.getElementById('tax-report-title') ? document.getElementById('tax-report-title').textContent : 'Tax Report';
    return '<div class="rp-tx-3">'
        + logoHtml + '<h2 class="rp-tx-4">'+info.name+'</h2>'
        + '<p class="rp-note-sm2">'+info.address+'</p>'
        + '<p class="rp-note-sm2">Phone: '+info.phone+'</p>' + binHtml
        + '<p class="rp-note-strong">'+title.toUpperCase()+' &mdash; '+dateRange+'</p></div>';
}
function buildTaxFooter() {
    return '<div class="rp-tx-5"><p class="rp-note-tight">Thank You for Visiting!</p><p class="rp-note-tight">Software by: Nazmul Hosen</p></div>';
}

function printTaxReport() {
    var dateRange = document.getElementById('tax-date-range').value || '';
    var clone = document.getElementById('tax-report-result').cloneNode(true);
    clone.querySelectorAll('canvas, script').forEach(function(el) { el.remove(); });
    var win = window.open('', '_blank');
    win.document.write('<html><head><title>Tax Report</title><style>body{font-family:Arial,sans-serif;padding:20px;color:#000;}table{width:100%;border-collapse:collapse;}th{background:#f8fafc;padding:10px;text-align:left;border-bottom:2px solid #ccc;font-size:12px;}td{padding:9px 10px;border-bottom:1px solid #eee;font-size:12px;vertical-align:middle;}tr:last-child td{border-top:2px solid #2271b1;font-weight:bold;background:#f0f6fb;}@media print{button{display:none;}}</style></head><body>'
        + buildTaxHeader(dateRange) + clone.innerHTML + buildTaxFooter() + '</body></html>');
    win.document.close(); win.focus();
    setTimeout(function() { win.print(); win.close(); }, 600);
}

function exportTaxExcel() {
    var table = document.querySelector('#tax-report-result table');
    if (!table) { alert('Please generate a report first.'); return; }
    if (typeof XLSX === 'undefined') {
        var s = document.createElement('script');
        s.src = '<?php echo esc_url( QRRS_URL . 'assets/vendor/xlsx/xlsx.full.min.js' ); ?>';
        s.onload = function() { doTaxExcel(table); };
        document.head.appendChild(s);
    } else { doTaxExcel(table); }
}
function doTaxExcel(table) {
    var wb = XLSX.utils.book_new();
    var ws = XLSX.utils.table_to_sheet(table);
    XLSX.utils.book_append_sheet(wb, ws, 'Tax Report');
    XLSX.writeFile(wb, 'tax-report-' + new Date().toISOString().slice(0,10) + '.xlsx');
}

function exportTaxPDF() {
    var table = document.querySelector('#tax-report-result table');
    if (!table) { alert('Please generate a report first.'); return; }
    if (typeof window.jspdf === 'undefined') {
        var s1 = document.createElement('script');
        s1.src = '<?php echo esc_url( QRRS_URL . 'assets/vendor/jspdf/jspdf.umd.min.js' ); ?>';
        s1.onload = function() {
            var s2 = document.createElement('script');
            s2.src = '<?php echo esc_url( QRRS_URL . 'assets/vendor/jspdf-autotable/jspdf.plugin.autotable.min.js' ); ?>';
            s2.onload = function() { doTaxPDF(table); };
            document.head.appendChild(s2);
        };
        document.head.appendChild(s1);
    } else { doTaxPDF(table); }
}
function doTaxPDF(table) {
    var dateRange = document.getElementById('tax-date-range').value || '';
    var title = document.getElementById('tax-report-title') ? document.getElementById('tax-report-title').textContent : 'Tax Report';
    var info = qrrsTaxResInfo;
    var { jsPDF } = window.jspdf;
    var doc = new jsPDF({ orientation:'landscape' });
    var pageW = doc.internal.pageSize.getWidth();
    var y = 12;

    if (info.logo) { try { doc.addImage(info.logo, 'PNG', (pageW/2)-12, y, 24, 14); y += 18; } catch(e) { y += 2; } }
    doc.setFontSize(16); doc.setFont(undefined,'bold');
    doc.text(info.name.toUpperCase(), pageW/2, y, {align:'center'}); y += 6;
    doc.setFontSize(9); doc.setFont(undefined,'normal');
    if (info.address) { doc.text(info.address, pageW/2, y, {align:'center'}); y += 5; }
    if (info.phone)   { doc.text('Phone: '+info.phone, pageW/2, y, {align:'center'}); y += 5; }
    if (info.bin)     { doc.text('BIN: '+info.bin, pageW/2, y, {align:'center'}); y += 5; }
    doc.setLineWidth(0.5); doc.line(14, y, pageW-14, y); y += 6;
    doc.setFontSize(12); doc.setFont(undefined,'bold');
    doc.text(title.toUpperCase(), 14, y);
    doc.setFontSize(9); doc.setFont(undefined,'normal');
    doc.text('Period: '+dateRange, 14, y+5);
    doc.text('Generated: '+new Date().toLocaleDateString(), pageW-14, y+5, {align:'right'});
    y += 13;

    doc.autoTable({
        html: table,
        startY: y,
        styles: { fontSize:8, cellPadding:3 },
        headStyles: { fillColor:[30,41,59], textColor:255, fontStyle:'bold' },
        alternateRowStyles: { fillColor:[248,250,252] },
        footStyles: { fillColor:[240,246,251], textColor:[34,113,177], fontStyle:'bold' },
        margin: { left:14, right:14 }
    });

    var fy = doc.lastAutoTable.finalY + 8;
    doc.setLineWidth(0.3); doc.setLineDashPattern([2,2], 0);
    doc.line(14, fy, pageW-14, fy); doc.setLineDashPattern([], 0);
    doc.setFontSize(8);
    doc.text('Thank You for Visiting!', pageW/2, fy+5, {align:'center'});
    doc.text('Software by: Nazmul Hosen', pageW/2, fy+10, {align:'center'});
    doc.save('tax-report-'+new Date().toISOString().slice(0,10)+'.pdf');
}
</script>