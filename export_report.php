<?php
/**
 * export_report.php - HR report download for Manage Leaves / Manage Claims.
 *
 * POST only:
 *   type    leave | claims
 *   format  pdf | xlsx
 *   ids[]   the rows HR ticked, in the order they appeared on screen
 *
 * The ids are NOT trusted to define what may be seen. Every row is
 * fetched again under the same rules the list page uses, so a forged id
 * for a row HR could not see on screen simply does not come back.
 */
require_once 'config.php';
require_once 'helpers.php';
require_once 'roles.php';
require_once 'leave_lib.php';
require_once 'claims_lib.php';
require_once 'report_lib.php';

requireReportAccess();                       // HR only - see roles.php

$type   = $_POST['type']   ?? '';
$format = $_POST['format'] ?? '';
$back   = ($type === 'claims') ? 'manage_claims.php' : 'manage_leaves.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect($back);
}
if (!verifyCsrf()) {
    setFlash('error', 'Your session expired. Please try again.');
    redirect($back);
}
if (!in_array($type, ['leave', 'claims'], true) || !in_array($format, ['pdf', 'xlsx'], true)) {
    setFlash('error', 'Invalid report request.');
    redirect($back);
}

// Clean the id list: integers only, no duplicates, order kept.
$ids = [];
foreach ((array) ($_POST['ids'] ?? []) as $v) {
    $v = (int) $v;
    if ($v > 0 && !isset($ids[$v])) {
        $ids[$v] = true;
    }
}
$ids = array_keys($ids);

if (!$ids) {
    setFlash('error', 'Tick at least one row to include in the report.');
    redirect($back);
}
if (count($ids) > 5000) {
    setFlash('error', 'That is too many rows for one report. Filter the list first.');
    redirect($back);
}

$conn = getDBConnection();
$me   = getCurrentUser();
$ph   = implode(',', array_fill(0, count($ids), '?'));
$tz   = new DateTimeZone('Asia/Kuala_Lumpur');
$now  = new DateTime('now', $tz);

// =====================================================================
// Fetch
// =====================================================================
if ($type === 'leave') {
    ensureLeaveThreeStageSchema($conn);

    $sql = "SELECT la.*, u.fullname AS emp_name, u.employee_id, u.role AS applicant_role,
                   d.name AS department, lt.name AS type_name,
                   e.fullname AS endorser_name, a.fullname AS acknowledger_name,
                   r.fullname AS reviewer_name, c.fullname AS canceller_name
              FROM leave_applications la
              JOIN users u ON u.id = la.user_id
         LEFT JOIN departments d ON d.id = u.department_id
         LEFT JOIN leave_types lt ON lt.id = la.leave_type_id
         LEFT JOIN users e ON e.id = la.endorsed_by
         LEFT JOIN users a ON a.id = la.acknowledged_by
         LEFT JOIN users r ON r.id = la.reviewed_by
         LEFT JOIN users c ON c.id = la.cancelled_by
             WHERE la.id IN ($ph)";
    $types  = str_repeat('i', count($ids));
    $params = $ids;

    // Same department scope as Manage Leaves (for HR this is "everything",
    // but it keeps the export honest if the permission ever widens).
    list($scopeSql, $scopeTypes, $scopeParams) = departmentScopeClause($conn, 'u.department_id');
    if ($scopeSql !== '') {
        $sql    .= ' AND ' . $scopeSql;
        $types  .= $scopeTypes;
        $params  = array_merge($params, $scopeParams);
    }
    // Keep the on-screen order
    $sql    .= " ORDER BY FIELD(la.id, $ph)";
    $types  .= str_repeat('i', count($ids));
    $params  = array_merge($params, $ids);

} else {
    ensureClaimCancelSchema($conn);

    $sql = "SELECT c.*, u.fullname AS emp_name, u.employee_id, u.role AS applicant_role,
                   d.name AS department,
                   r.fullname AS reviewer_name, p.fullname AS payer_name,
                   x.fullname AS canceller_name
              FROM claims c
              JOIN users u ON u.id = c.user_id
         LEFT JOIN departments d ON d.id = u.department_id
         LEFT JOIN users r ON r.id = c.reviewed_by
         LEFT JOIN users p ON p.id = c.paid_by
         LEFT JOIN users x ON x.id = c.cancelled_by
             WHERE c.id IN ($ph)
               AND u.role IN ('staff','hod','manager')"; // HR's own view in Manage Claims
    $sql    .= " ORDER BY FIELD(c.id, $ph)";
    $types   = str_repeat('i', count($ids) * 2);
    $params  = array_merge($ids, $ids);
}

$stmt = $conn->prepare($sql);
$stmt->bind_param($types, ...$params);
$stmt->execute();
$raw = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();
$conn->close();

if (!$raw) {
    setFlash('error', 'None of the selected rows could be exported.');
    redirect($back);
}

// =====================================================================
// Shape
// =====================================================================
if ($type === 'leave') {
    $columns = [
        ['key' => 'no',         'label' => 'No.',          'type' => 'int',    'pdf' => 2.6, 'xlsx' => 5],
        ['key' => 'emp_name',   'label' => 'Employee',     'type' => 'text',   'pdf' => 11,  'xlsx' => 26],
        ['key' => 'emp_id',     'label' => 'Emp. ID',      'type' => 'text',   'pdf' => 7, 'xlsx' => 11],
        ['key' => 'department', 'label' => 'Department',   'type' => 'text',   'pdf' => 8.5, 'xlsx' => 20],
        ['key' => 'leave_type', 'label' => 'Leave Type',   'type' => 'text',   'pdf' => 8.5, 'xlsx' => 20],
        ['key' => 'start',      'label' => 'From',         'type' => 'date',   'pdf' => 6.5, 'xlsx' => 12],
        ['key' => 'end',        'label' => 'To',           'type' => 'date',   'pdf' => 6.5, 'xlsx' => 12],
        ['key' => 'days',       'label' => 'Days',         'type' => 'number', 'pdf' => 3.6, 'xlsx' => 7],
        ['key' => 'status',     'label' => 'Status',       'type' => 'text',   'pdf' => 9,   'xlsx' => 22],
        ['key' => 'supported',  'label' => 'Supported By', 'type' => 'text',   'pdf' => 8,   'xlsx' => 20],
        ['key' => 'acked',      'label' => 'Acknowledged By','type' => 'text', 'pdf' => 8,   'xlsx' => 20],
        ['key' => 'decided',    'label' => 'Decided By',   'type' => 'text',   'pdf' => 8,   'xlsx' => 20],
        ['key' => 'applied',    'label' => 'Applied On',   'type' => 'date',   'pdf' => 6.5, 'xlsx' => 12],
        ['key' => 'remarks',    'label' => 'Remarks',      'type' => 'text',   'pdf' => 11,  'xlsx' => 36],
    ];

    $rows = [];
    foreach ($raw as $i => $l) {
        $status = leaveStatusShort($l['status']);
        if (in_array($l['status'], ['pending', 'endorsed'], true)) {
            $st = leaveStage($l);
            if ($st['waiting']) {
                $status .= ' - awaiting ' . roleLabel($st['waiting']);
            }
        } elseif ($l['status'] === 'cancelled') {
            $status .= (!empty($l['cancelled_by']) && (int) $l['cancelled_by'] !== (int) $l['user_id'])
                ? ' by HR' : ' by employee';
        }

        $remarks = $l['status'] === 'cancelled'
            ? ($l['cancellation_remarks'] ?? '')
            : ($l['admin_remarks'] ?: ($l['endorsement_remarks'] ?? ''));

        $rows[] = [
            'no'         => $i + 1,
            'emp_name'   => $l['emp_name'],
            'emp_id'     => $l['employee_id'],
            'department' => $l['department'] ?: '-',
            'leave_type' => leaveRowLabel($l)
                            . (($l['day_portion'] ?? 'full') !== 'full' ? ' (' . dayPortionLabel($l['day_portion']) . ')' : ''),
            'start'      => $l['start_date'],
            'end'        => $l['end_date'],
            'days'       => (float) $l['total_days'],
            'status'     => $status,
            'supported'  => $l['endorser_name'] ?? '',
            'acked'      => $l['acknowledger_name'] ?? '',
            'decided'    => $l['reviewer_name'] ?? '',
            'applied'    => substr((string) $l['created_at'], 0, 10),
            'remarks'    => $remarks,
        ];
    }
    // Cancelled and rejected leave was never taken - listed, not counted.
    $totals = ['days' => ['skip_col' => 'status', 'skip' => ['Cancelled', 'Rejected']]];
    $title  = 'Leave Applications Report';
    $sheet  = 'Leave';
    $file   = 'MEMS_Leave_Report_' . $now->format('Y-m-d_Hi');

} else {
    $columns = [
        ['key' => 'no',         'label' => 'No.',         'type' => 'int',   'pdf' => 2.6, 'xlsx' => 5],
        ['key' => 'emp_name',   'label' => 'Employee',    'type' => 'text',  'pdf' => 11,  'xlsx' => 26],
        ['key' => 'emp_id',     'label' => 'Emp. ID',     'type' => 'text',  'pdf' => 7, 'xlsx' => 11],
        ['key' => 'department', 'label' => 'Department',  'type' => 'text',  'pdf' => 8.5, 'xlsx' => 20],
        ['key' => 'title',      'label' => 'Claim',       'type' => 'text',  'pdf' => 12,  'xlsx' => 30],
        ['key' => 'claim_date', 'label' => 'Claim Date',  'type' => 'date',  'pdf' => 6.5, 'xlsx' => 12],
        ['key' => 'amount',     'label' => 'Amount (RM)', 'type' => 'money', 'pdf' => 6.5, 'xlsx' => 13],
        ['key' => 'status',     'label' => 'Status',      'type' => 'text',  'pdf' => 6.5, 'xlsx' => 14],
        ['key' => 'payment',    'label' => 'Payment',     'type' => 'text',  'pdf' => 5.5, 'xlsx' => 12],
        ['key' => 'reviewer',   'label' => 'Reviewed By', 'type' => 'text',  'pdf' => 8,   'xlsx' => 20],
        ['key' => 'reviewed',   'label' => 'Reviewed On', 'type' => 'date',  'pdf' => 6.5, 'xlsx' => 12],
        ['key' => 'paid',       'label' => 'Paid On',     'type' => 'date',  'pdf' => 6.5, 'xlsx' => 12],
        ['key' => 'remarks',    'label' => 'Remarks',     'type' => 'text',  'pdf' => 12,  'xlsx' => 36],
    ];

    $rows = [];
    foreach ($raw as $i => $c) {
        if ($c['status'] === 'approved') {
            $payment = ($c['payment_status'] === 'successful') ? 'Paid' : 'Unpaid';
        } else {
            $payment = '-';
        }
        $remarks = $c['status'] === 'cancelled'
            ? ($c['cancellation_remarks'] ?? '')
            : trim(($c['admin_remarks'] ?? '')
                   . (!empty($c['payment_remarks']) ? ' | Payment: ' . $c['payment_remarks'] : ''), ' |');

        $rows[] = [
            'no'         => $i + 1,
            'emp_name'   => $c['emp_name'],
            'emp_id'     => $c['employee_id'],
            'department' => $c['department'] ?: '-',
            'title'      => $c['title'],
            'claim_date' => $c['claim_date'],
            'amount'     => (float) $c['amount'],
            'status'     => claimStatusShort($c['status']),
            'payment'    => $payment,
            'reviewer'   => $c['reviewer_name'] ?? '',
            'reviewed'   => substr((string) ($c['reviewed_at'] ?? ''), 0, 10),
            'paid'       => substr((string) ($c['paid_at'] ?? ''), 0, 10),
            'remarks'    => $remarks,
        ];
    }
    // Cancelled and rejected claims will never be paid - listed, not counted.
    $totals = ['amount' => ['skip_col' => 'status', 'skip' => ['Cancelled', 'Rejected']]];
    $title  = 'Claims Report';
    $sheet  = 'Claims';
    $file   = 'MEMS_Claims_Report_' . $now->format('Y-m-d_Hi');
}

// How many rows actually count toward the total, for an honest label
$counted = 0;
foreach ($rows as $r) {
    if (stripos($r['status'], 'Cancelled') !== 0 && stripos($r['status'], 'Rejected') !== 0) { $counted++; }
}
$excluded   = count($rows) - $counted;
$totalLabel = 'Total (' . count($rows) . ' record' . (count($rows) === 1 ? '' : 's')
            . ($excluded ? ', excl. ' . $excluded . ' cancelled/rejected' : '') . ')';

$meta = [
    'total_label'    => $totalLabel,
    'title'          => $title,
    'sheet'          => $sheet,
    'subtitle'       => 'Micro-CTL Automation Sdn. Bhd. - MEMS',
    'generated_line' => count($rows) . ' record(s) - generated by ' . ($me['fullname'] ?? 'HR')
                        . ' on ' . $now->format('d M Y, g:i A') . ' (MYT)',
    'footer'         => 'MEMS - Micro-CTL Employee Management System - Confidential',
];

// =====================================================================
// Write
// =====================================================================
if ($format === 'xlsx') {
    memsSendDownload(
        memsBuildXlsx($meta, $columns, $rows, $totals),
        $file . '.xlsx',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'
    );
}

// PDF: every value becomes display text first
$display = [];
foreach ($rows as $row) {
    $display[] = reportDisplayRow($columns, $row);
}
$totalRow = [];
foreach ($columns as $i => $col) {
    if ($i === 0) {
        $totalRow[$col['key']] = '';
    } elseif (!empty($totals[$col['key']])) {
        $sum = memsReportTotal($rows, $col['key'], is_array($totals[$col['key']]) ? $totals[$col['key']] : []);
        $totalRow[$col['key']] = $col['type'] === 'money'
            ? number_format($sum, 2)
            : rtrim(rtrim(number_format($sum, 1, '.', ''), '0'), '.');
    } else {
        $totalRow[$col['key']] = '';
    }
}
$totalRow[$columns[1]['key']] = $totalLabel;

$pdf = (new MemsPdfTable($meta, $columns))->build($display, $totalRow);
memsSendDownload($pdf, $file . '.pdf', 'application/pdf');

// ---------------------------------------------------------------------

/** Format one typed row as the strings the PDF prints. */
function reportDisplayRow(array $columns, array $row)
{
    $out = [];
    foreach ($columns as $col) {
        $v = $row[$col['key']] ?? '';
        switch ($col['type']) {
            case 'date':
                $out[$col['key']] = ($v && strpos($v, '0000') !== 0) ? date('d M Y', strtotime($v)) : '';
                break;
            case 'money':
                $out[$col['key']] = number_format((float) $v, 2);
                break;
            case 'number':
                $out[$col['key']] = rtrim(rtrim(number_format((float) $v, 1, '.', ''), '0'), '.');
                break;
            default:
                $out[$col['key']] = (string) $v;
        }
    }
    return $out;
}
