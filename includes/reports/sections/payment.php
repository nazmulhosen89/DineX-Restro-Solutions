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
        <h4 class="rp-aside-title">Filter Payment</h4>

        <form id="payment-report-form" class="rp-filter-form">
            <input type="hidden" name="restaurant_id" value="<?php echo $active_res_id; ?>">

            <div class="filter-group">
                <label class="rp-label">Report Type</label>
                <select name="payment_report_type" id="payment-report-type" class="filter-input">
                    <option value="method_breakdown">Cash / Card / Mobile Breakdown</option>
                    <option value="due_unpaid">Due / Unpaid Orders</option>
                </select>
            </div>

            <div class="filter-group">
                <label class="rp-label">Date Range</label>
                <div class="rp-input-wrap">
                    <input type="text" id="payment-date-range" name="date_range" class="filter-input rp-date-input" placeholder="Select dates..." readonly>
                    <span class="rp-input-icon">📅</span>
                </div>
            </div>

            <button type="button" id="generate-payment-report" class="qrrs-btn-primary">Generate Report</button>
        </form>
    </aside>

    <main class="rp-main">
        <div id="payment-report-action-bar" class="rp-pt-27">
            <h4 id="payment-report-title" class="rp-section-title rp-section-title-lg">Payment Report</h4>
            <div class="rp-toolbar">
                <button onclick="printPaymentReport()" class="rp-btn-ghost">
                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="6 9 6 2 18 2 18 9"/><path d="M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2"/><rect x="6" y="14" width="12" height="8"/></svg>Print
                </button>
                <button onclick="exportPaymentExcel()" class="rp-btn-excel">Excel</button>
                <button onclick="exportPaymentPDF()" class="rp-btn-pdf">PDF</button>
            </div>
        </div>

        <div id="payment-report-result">
            <div class="rp-placeholder">
                <div class="rp-icon-lg">💳</div>
                <h4>Ready to Generate Report</h4>
                <p>Choose your parameters and click the button.</p>
            </div>
        </div>
    </main>
</div>

<script>
var qrrsPaymentResInfo = { name:"<?php echo esc_js($res_name); ?>", address:"<?php echo esc_js($res_address); ?>", phone:"<?php echo esc_js($res_phone); ?>", logo:"<?php echo esc_js($res_logo); ?>", bin:"<?php echo esc_js($res_bin); ?>" };
var paymentReportTitles = { 'method_breakdown':'Payment Method Breakdown Report', 'due_unpaid':'Due & Unpaid Orders Report' };

jQuery(document).ready(function($) {
    $("#payment-date-range").flatpickr({ mode:"range", dateFormat:"Y-m-d", defaultDate:["<?php echo date('Y-m-01'); ?>","<?php echo date('Y-m-d'); ?>"] });

    $('#generate-payment-report').on('click', function() {
        var $btn = $(this), reportType = $('#payment-report-type').val();
        $btn.prop('disabled', true).text('Generating...');
        $('#payment-report-title').text(paymentReportTitles[reportType] || 'Payment Report');

        $.post(qrrs_vars.ajax_url, { action:'fetch_payment_report', formData:$('#payment-report-form').serialize(), security:qrrs_vars.nonce }, function(response) {
            $btn.prop('disabled', false).text('Generate Report');
            if (response.success && response.data && response.data.data) {
                $('#payment-report-result').html(response.data.data);
                $('#payment-report-action-bar').css('display', 'flex');
            } else {
                $('#payment-report-result').html('<p class="rp-err rp-err-center">No data found.</p>');
            }
        });
    });
});

function buildPaymentHeader(dateRange) {
    var info = qrrsPaymentResInfo;
    var logoHtml = info.logo ? '<img src="'+info.logo+'" class="rp-pt-28"><br>' : '';
    var binHtml  = info.bin  ? '<p class="rp-pt-29">BIN: '+info.bin+'</p>' : '';
    var title    = document.getElementById('payment-report-title') ? document.getElementById('payment-report-title').textContent : 'Payment Report';
    return '<div class="rp-pt-30">'
        + logoHtml + '<h2 class="rp-pt-31">'+info.name+'</h2>'
        + '<p class="rp-pt-32">'+info.address+'</p>'
        + '<p class="rp-pt-32">Phone: '+info.phone+'</p>' + binHtml
        + '<p class="rp-pt-33">'+title.toUpperCase()+' &mdash; '+dateRange+'</p></div>';
}
function buildPaymentFooter() {
    return '<div class="rp-pt-34"><p class="rp-pt-35">Thank You for Visiting!</p><p class="rp-pt-36">Software by: Nazmul Hosen</p></div>';
}
function printPaymentReport() {
    var dateRange = document.getElementById('payment-date-range').value || '';
    var clone = document.getElementById('payment-report-result').cloneNode(true);
    clone.querySelectorAll('canvas, script').forEach(function(el) { el.remove(); });
    var win = window.open('', '_blank');
    win.document.write('<html><head><title>Payment Report</title><style>body{font-family:Arial,sans-serif;padding:20px;color:#000;}table{width:100%;border-collapse:collapse;}th{background:#f8fafc;padding:10px;text-align:left;border-bottom:2px solid #ccc;font-size:12px;}td{padding:9px 10px;border-bottom:1px solid #eee;font-size:12px;vertical-align:middle;}tr:last-child td{border-top:2px solid #2271b1;font-weight:bold;background:#f0f6fb;}@media print{button{display:none;}}</style></head><body>'+buildPaymentHeader(dateRange)+clone.innerHTML+buildPaymentFooter()+'</body></html>');
    win.document.close(); win.focus();
    setTimeout(function() { win.print(); win.close(); }, 600);
}
function exportPaymentExcel() {
    var table = document.querySelector('#payment-report-result table');
    if (!table) { alert('Please generate a report first.'); return; }
    if (typeof XLSX === 'undefined') {
        var s = document.createElement('script'); s.src = '<?php echo esc_url( QRRS_URL . 'assets/vendor/xlsx/xlsx.full.min.js' ); ?>';
        s.onload = function() { doPaymentExcel(table); }; document.head.appendChild(s);
    } else { doPaymentExcel(table); }
}
function doPaymentExcel(table) {
    var wb = XLSX.utils.book_new(); var ws = XLSX.utils.table_to_sheet(table);
    XLSX.utils.book_append_sheet(wb, ws, 'Payment Report');
    XLSX.writeFile(wb, 'payment-report-' + new Date().toISOString().slice(0,10) + '.xlsx');
}
function exportPaymentPDF() {
    var table = document.querySelector('#payment-report-result table');
    if (!table) { alert('Please generate a report first.'); return; }
    if (typeof window.jspdf === 'undefined') {
        var s1 = document.createElement('script'); s1.src = '<?php echo esc_url( QRRS_URL . 'assets/vendor/jspdf/jspdf.umd.min.js' ); ?>';
        s1.onload = function() { var s2 = document.createElement('script'); s2.src = '<?php echo esc_url( QRRS_URL . 'assets/vendor/jspdf-autotable/jspdf.plugin.autotable.min.js' ); ?>'; s2.onload = function() { doPaymentPDF(table); }; document.head.appendChild(s2); };
        document.head.appendChild(s1);
    } else { doPaymentPDF(table); }
}
function doPaymentPDF(table) {
    var dateRange = document.getElementById('payment-date-range').value || '';
    var title = document.getElementById('payment-report-title') ? document.getElementById('payment-report-title').textContent : 'Payment Report';
    var info = qrrsPaymentResInfo;
    var { jsPDF } = window.jspdf; var doc = new jsPDF({ orientation:'landscape' }); var pageW = doc.internal.pageSize.getWidth(); var y = 12;
    if (info.logo) { try { doc.addImage(info.logo, 'PNG', (pageW/2)-12, y, 24, 14); y += 18; } catch(e) { y += 2; } }
    doc.setFontSize(16); doc.setFont(undefined,'bold'); doc.text(info.name.toUpperCase(), pageW/2, y, {align:'center'}); y += 6;
    doc.setFontSize(9); doc.setFont(undefined,'normal');
    if (info.address) { doc.text(info.address, pageW/2, y, {align:'center'}); y += 5; }
    if (info.phone)   { doc.text('Phone: '+info.phone, pageW/2, y, {align:'center'}); y += 5; }
    if (info.bin)     { doc.text('BIN: '+info.bin, pageW/2, y, {align:'center'}); y += 5; }
    doc.setLineWidth(0.5); doc.line(14, y, pageW-14, y); y += 6;
    doc.setFontSize(12); doc.setFont(undefined,'bold'); doc.text(title.toUpperCase(), 14, y);
    doc.setFontSize(9); doc.setFont(undefined,'normal');
    doc.text('Period: '+dateRange, 14, y+5); doc.text('Generated: '+new Date().toLocaleDateString(), pageW-14, y+5, {align:'right'}); y += 13;
    doc.autoTable({ html:table, startY:y, styles:{fontSize:8, cellPadding:3}, headStyles:{fillColor:[30,41,59], textColor:255, fontStyle:'bold'}, alternateRowStyles:{fillColor:[248,250,252]}, footStyles:{fillColor:[240,246,251], textColor:[34,113,177], fontStyle:'bold'}, margin:{left:14, right:14} });
    var fy = doc.lastAutoTable.finalY + 8;
    doc.setLineWidth(0.3); doc.setLineDashPattern([2,2], 0); doc.line(14, fy, pageW-14, fy); doc.setLineDashPattern([], 0);
    doc.setFontSize(8); doc.text('Thank You for Visiting!', pageW/2, fy+5, {align:'center'}); doc.text('Software by: Nazmul Hosen', pageW/2, fy+10, {align:'center'});
    doc.save('payment-report-'+new Date().toISOString().slice(0,10)+'.pdf');
}
</script>