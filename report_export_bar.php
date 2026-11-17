<?php
/**
 * report_export_bar.php - "Generate report" bar for HR on the Manage
 * Leaves and Manage Claims tables.
 *
 * Usage, inside the page:
 *   <?php renderReportBar('leave', count($leaves)); ?>          above the table
 *   <th><?php echo reportSelectAllBox(); ?></th>               header cell
 *   <td><?php echo reportRowBox($row['id']); ?></td>           each row
 *
 * The row checkboxes use the HTML form="" attribute to join the export
 * form from wherever they sit in the table. That matters on Manage
 * Claims, where every row already contains its own approve/reject form:
 * wrapping the table in one big export form would nest forms, which
 * browsers silently break.
 *
 * Only HR sees any of this (canGenerateReports() in roles.php), and
 * export_report.php checks the same rule again on the server.
 */

function reportSelectAllBox()
{
    if (!canGenerateReports()) {
        return '';
    }
    return '<input type="checkbox" class="rpt-all" aria-label="Select all rows" title="Select all rows">';
}

function reportRowBox($id)
{
    if (!canGenerateReports()) {
        return '';
    }
    return '<input type="checkbox" class="rpt-row" name="ids[]" value="' . (int) $id
         . '" form="rptForm" aria-label="Include in report">';
}

function renderReportBar($type, $rowCount)
{
    if (!canGenerateReports() || $rowCount < 1) {
        return;
    }
    $type = ($type === 'claims') ? 'claims' : 'leave';
    ?>
<style>
/* In-page on purpose - same reason as the sidebar styles: this must look
   identical on every copy of the system, whatever its style.css says. */
.rpt-bar{display:flex;align-items:center;justify-content:space-between;gap:.7rem;flex-wrap:wrap;
  margin:.2rem 0 .65rem;padding:.6rem .75rem;border:1px solid #dce7f6;border-radius:12px;background:#f7faff}
.rpt-bar .rpt-left{display:flex;align-items:center;gap:.55rem;flex-wrap:wrap;font-size:.72rem;color:#17376f}
.rpt-bar .rpt-left > i{color:#2468e8}
.rpt-bar .rpt-count{color:#657b9d;font-size:.68rem}
.rpt-bar .rpt-count.has{color:#2468e8;font-weight:800}
.rpt-bar .rpt-link{border:0;background:none;padding:0;color:#2468e8;font:inherit;font-size:.68rem;font-weight:700;cursor:pointer;text-decoration:underline}
.rpt-bar .rpt-right{display:flex;align-items:center;gap:.4rem;flex-wrap:wrap}
.rpt-bar .rpt-fmt{display:inline-flex;align-items:center;gap:.3rem;padding:.38rem .6rem;border:1px solid #dce7f6;border-radius:9px;
  background:#fff;font-size:.68rem;color:#3c4f6e;cursor:pointer;user-select:none}
.rpt-bar .rpt-fmt input{margin:0}
.rpt-bar .rpt-fmt:has(input:checked){border-color:#2468e8;background:#eaf2ff;color:#17376f;font-weight:700}
.rpt-bar .rpt-fmt .fa-file-pdf{color:#d8434f}.rpt-bar .rpt-fmt .fa-file-excel{color:#1f8f55}
.rpt-bar .rpt-go{display:inline-flex;align-items:center;gap:.35rem;padding:.45rem .8rem;border:0;border-radius:9px;
  background:#2468e8;color:#fff;font:inherit;font-size:.7rem;font-weight:800;cursor:pointer}
.rpt-bar .rpt-go[disabled]{background:#b9c8de;cursor:not-allowed}
input.rpt-all,input.rpt-row{width:16px;height:16px;cursor:pointer;accent-color:#2468e8;vertical-align:middle}
tr.rpt-picked td{background:#f1f6ff !important}
@media (max-width:700px){.rpt-bar{align-items:stretch}.rpt-bar .rpt-right{width:100%}.rpt-bar .rpt-go{flex:1;justify-content:center}}
</style>

<form id="rptForm" class="rpt-bar" method="POST" action="export_report.php">
    <?php echo csrfField(); ?>
    <input type="hidden" name="type" value="<?php echo $type; ?>">
    <div class="rpt-left">
        <i class="fas fa-file-export"></i>
        <strong>Generate report</strong>
        <span class="rpt-count">Tick the rows to include</span>
        <button type="button" class="rpt-link" data-rpt="all">Select all <?php echo (int) $rowCount; ?></button>
        <button type="button" class="rpt-link" data-rpt="none" hidden>Clear</button>
    </div>
    <div class="rpt-right">
        <label class="rpt-fmt"><input type="radio" name="format" value="pdf" checked> <i class="fas fa-file-pdf"></i> PDF</label>
        <label class="rpt-fmt"><input type="radio" name="format" value="xlsx"> <i class="fas fa-file-excel"></i> Excel</label>
        <button type="submit" class="rpt-go" disabled><i class="fas fa-download"></i> <span>Download</span></button>
    </div>
</form>

<script>
(function () {
    var form = document.getElementById('rptForm');
    if (!form) { return; }
    var go    = form.querySelector('.rpt-go');
    var goTxt = go.querySelector('span');
    var count = form.querySelector('.rpt-count');
    var clear = form.querySelector('[data-rpt="none"]');
    function rows() { return Array.prototype.slice.call(document.querySelectorAll('input.rpt-row')); }

    function refresh() {
        var all = rows(), n = all.filter(function (b) { return b.checked; }).length;
        all.forEach(function (b) {
            var tr = b.closest('tr');
            if (tr) { tr.classList.toggle('rpt-picked', b.checked); }
        });
        count.textContent = n ? n + ' of ' + all.length + ' row' + (all.length === 1 ? '' : 's') + ' selected'
                              : 'Tick the rows to include';
        count.classList.toggle('has', n > 0);
        go.disabled  = n === 0;
        clear.hidden = n === 0;
        document.querySelectorAll('input.rpt-all').forEach(function (a) {
            a.checked       = n > 0 && n === all.length;
            a.indeterminate = n > 0 && n < all.length;
        });
    }
    function setAll(on) { rows().forEach(function (b) { b.checked = on; }); refresh(); }

    document.addEventListener('change', function (e) {
        if (e.target.matches('input.rpt-all')) { setAll(e.target.checked); }
        else if (e.target.matches('input.rpt-row')) { refresh(); }
    });
    form.querySelector('[data-rpt="all"]').addEventListener('click', function () { setAll(true); });
    clear.addEventListener('click', function () { setAll(false); });

    // A download does not leave the page, so there is no "finished" event
    // to wait for. Show that it is working, then hand the button back.
    form.addEventListener('submit', function (e) {
        if (go.disabled) { e.preventDefault(); return; }
        goTxt.textContent = 'Preparing…';
        setTimeout(function () { goTxt.textContent = 'Download'; }, 3500);
    });
    refresh();
})();
</script>
    <?php
}
