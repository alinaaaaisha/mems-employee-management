<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/roles.php';
requireLogin();

$conn = getDBConnection();
$user = getCurrentUser();
$report = $_GET['report'] ?? 'leave';
$period = $_GET['period'] ?? 'monthly';
$ref = $_GET['ref'] ?? date('Y-m-d');
if (!in_array($report, ['leave','claims'], true)) $report = 'leave';
if (!in_array($period, ['weekly','monthly','yearly'], true)) $period = 'monthly';
try { $dt = new DateTime($ref); } catch (Throwable $e) { $dt = new DateTime(); }

if ($report === 'claims' && !canManageClaims()) { setFlash('error','You do not have permission to generate claim reports.'); redirect('dashboard.php'); }
if ($report === 'leave' && !canApproveLeave()) { setFlash('error','You do not have permission to generate leave reports.'); redirect('dashboard.php'); }

if ($period === 'weekly') {
    $start = clone $dt; $start->modify('monday this week');
    $end = clone $start; $end->modify('+6 days');
    $periodLabel = 'Weekly Report · '.$start->format('d M Y').' - '.$end->format('d M Y');
} elseif ($period === 'yearly') {
    $start = new DateTime($dt->format('Y').'-01-01');
    $end = new DateTime($dt->format('Y').'-12-31');
    $periodLabel = 'Yearly Report · '.$dt->format('Y');
} else {
    $start = new DateTime($dt->format('Y-m-01'));
    $end = clone $start; $end->modify('last day of this month');
    $periodLabel = 'Monthly Report · '.$dt->format('F Y');
}
$from=$start->format('Y-m-d'); $to=$end->format('Y-m-d');
$rows=[];

if ($report === 'claims') {
    $where=['c.claim_date BETWEEN ? AND ?']; $types='ss'; $params=[$from,$to];
    if (isDirector()) $where[]="u.role IN ('admin','director')"; else $where[]="u.role IN ('staff','hod','manager')";
    $sql="SELECT c.*,u.fullname emp_name,u.employee_id,u.role applicant_role,d.name department,r.fullname reviewer_name,p.fullname payer_name
          FROM claims c JOIN users u ON c.user_id=u.id
          LEFT JOIN departments d ON u.department_id=d.id
          LEFT JOIN users r ON c.reviewed_by=r.id LEFT JOIN users p ON c.paid_by=p.id
          WHERE ".implode(' AND ',$where)." ORDER BY c.claim_date ASC,c.id ASC";
    $st=$conn->prepare($sql); $st->bind_param($types,...$params); $st->execute(); $rows=$st->get_result()->fetch_all(MYSQLI_ASSOC); $st->close();
} else {
    $where=['la.start_date <= ? AND la.end_date >= ?']; $types='ss'; $params=[$to,$from];
    if (!(isDirector() || isAdmin())) $where[]="u.role <> 'admin'";
    [$scopeSql,$scopeTypes,$scopeParams]=departmentScopeClause($conn,'u.department_id');
    if ($scopeSql!=='') { $where[]=$scopeSql; $types.=$scopeTypes; foreach($scopeParams as $v)$params[]=$v; }
    $sql="SELECT la.*,u.fullname emp_name,u.employee_id,u.role applicant_role,d.name department,
                 COALESCE(lt.name,REPLACE(la.leave_type,'_',' ')) type_name,e.fullname endorser_name,r.fullname reviewer_name
          FROM leave_applications la JOIN users u ON la.user_id=u.id
          LEFT JOIN departments d ON u.department_id=d.id LEFT JOIN leave_types lt ON la.leave_type_id=lt.id
          LEFT JOIN users e ON la.endorsed_by=e.id LEFT JOIN users r ON la.reviewed_by=r.id
          WHERE ".implode(' AND ',$where)." ORDER BY la.start_date ASC,la.id ASC";
    $st=$conn->prepare($sql); $st->bind_param($types,...$params); $st->execute(); $rows=$st->get_result()->fetch_all(MYSQLI_ASSOC); $st->close();
}
function h($v){return htmlspecialchars((string)$v,ENT_QUOTES,'UTF-8');}
function money2($v){return 'RM '.number_format((float)$v,2);}
$generated=date('d M Y, h:i A');
?>
<!doctype html><html><head><meta charset="utf-8"><link rel="preconnect" href="https://fonts.googleapis.com"><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin><link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet"><title><?php echo $report==='claims'?'MC Claims':'Leave'; ?> Report - MEMS</title>
<style>
@page{size:A4 landscape;margin:12mm}*{box-sizing:border-box}body{font-family:'Plus Jakarta Sans',Arial,sans-serif;color:#18233a;margin:0;background:#f4f6fb}.screenbar{max-width:1180px;margin:18px auto 0;background:#fff;padding:14px 16px;border-radius:12px;box-shadow:0 4px 18px #0001;display:flex;gap:10px;align-items:end;flex-wrap:wrap}.screenbar label{font-size:12px;font-weight:700;display:block;margin-bottom:5px}.screenbar select,.screenbar input{padding:9px;border:1px solid #ccd3df;border-radius:8px}.btn{border:0;border-radius:8px;padding:10px 14px;font-weight:700;cursor:pointer;text-decoration:none;display:inline-block}.primary{background:#6757e8;color:white}.secondary{background:#edf0f7;color:#24324c}.sheet{max-width:1180px;margin:14px auto;background:#fff;padding:28px;box-shadow:0 4px 20px #0001}.head{display:flex;justify-content:space-between;gap:20px;border-bottom:3px solid #6757e8;padding-bottom:14px;margin-bottom:18px}.brand h1{font-size:20px;margin:0 0 5px}.brand h2{font-size:15px;margin:0;color:#6757e8}.meta{text-align:right;font-size:11px;line-height:1.6}.summary{display:flex;gap:10px;margin:14px 0}.card{border:1px solid #dfe4ee;border-radius:9px;padding:10px 13px;min-width:130px}.card small{display:block;color:#68758c}.card strong{font-size:18px}table{width:100%;border-collapse:collapse;font-size:10px}th{background:#ebe8ff;text-align:left;padding:8px;border:1px solid #cfd5e1}td{padding:7px;border:1px solid #d9dee8;vertical-align:top}.status{text-transform:capitalize;font-weight:700}.foot{margin-top:16px;font-size:9px;color:#718096;display:flex;justify-content:space-between}@media print{body{background:#fff}.screenbar{display:none}.sheet{margin:0;max-width:none;padding:0;box-shadow:none}.no-print{display:none}}
</style></head><body>
<div class="screenbar">
<form method="get" style="display:flex;gap:10px;align-items:end;flex-wrap:wrap">
<div><label>Report</label><select name="report"><option value="leave" <?php echo $report==='leave'?'selected':''; ?>>Leave Management</option><?php if(canManageClaims()): ?><option value="claims" <?php echo $report==='claims'?'selected':''; ?>>MC Claims</option><?php endif; ?></select></div>
<div><label>Period</label><select name="period"><option value="weekly" <?php echo $period==='weekly'?'selected':''; ?>>Weekly</option><option value="monthly" <?php echo $period==='monthly'?'selected':''; ?>>Monthly</option><option value="yearly" <?php echo $period==='yearly'?'selected':''; ?>>Yearly</option></select></div>
<div><label>Reference date</label><input type="date" name="ref" value="<?php echo h($dt->format('Y-m-d')); ?>"></div>
<button class="btn primary" type="submit">View Report</button>
</form>
<button class="btn primary" onclick="window.print()">Generate / Save PDF</button>
<a class="btn secondary" href="<?php echo $report==='claims'?'manage_claims.php':'manage_leaves.php'; ?>">Back</a>
</div>
<div class="sheet">
<div class="head"><div class="brand"><h1>MICRO-CTL AUTOMATION SDN. BHD.</h1><h2>MCTL Employee Management System (MEMS)</h2><div style="margin-top:8px;font-size:13px;font-weight:700"><?php echo $report==='claims'?'MC Claims Management Report':'Leave Management Report'; ?></div></div><div class="meta"><b><?php echo h($periodLabel); ?></b><br>Period: <?php echo h($start->format('d M Y')); ?> - <?php echo h($end->format('d M Y')); ?><br>Generated by: <?php echo h($user['fullname']); ?><br><?php echo h($generated); ?></div></div>
<?php if($report==='claims'):
$total=count($rows);$pending=0;$approved=0;$rejected=0;$sum=0;foreach($rows as $r){if($r['status']==='pending')$pending++;if($r['status']==='approved'){$approved++;$sum+=(float)$r['amount'];}if($r['status']==='rejected')$rejected++;} ?>
<div class="summary"><div class="card"><small>Total Claims</small><strong><?php echo $total; ?></strong></div><div class="card"><small>Pending</small><strong><?php echo $pending; ?></strong></div><div class="card"><small>Approved</small><strong><?php echo $approved; ?></strong></div><div class="card"><small>Rejected</small><strong><?php echo $rejected; ?></strong></div><div class="card"><small>Approved Amount</small><strong><?php echo money2($sum); ?></strong></div></div>
<table><thead><tr><th>No.</th><th>Employee</th><th>Department</th><th>Claim Date</th><th>Claim</th><th>Amount</th><th>Status</th><th>Payment</th><th>Reviewed By</th></tr></thead><tbody><?php if(!$rows): ?><tr><td colspan="9" style="text-align:center">No claim records found for this period.</td></tr><?php endif; ?><?php foreach($rows as $i=>$r): ?><tr><td><?php echo $i+1; ?></td><td><b><?php echo h($r['emp_name']); ?></b><br><?php echo h($r['employee_id']); ?></td><td><?php echo h($r['department'] ?: '-'); ?></td><td><?php echo h(date('d M Y',strtotime($r['claim_date']))); ?></td><td><?php echo h($r['title']); ?></td><td><?php echo money2($r['amount']); ?></td><td class="status"><?php echo h($r['status']); ?></td><td class="status"><?php echo h($r['payment_status']); ?></td><td><?php echo h($r['reviewer_name'] ?: '-'); ?></td></tr><?php endforeach; ?></tbody></table>
<?php else:
$total=count($rows);$pending=0;$approved=0;$rejected=0;$days=0;foreach($rows as $r){if($r['status']==='pending'||$r['status']==='endorsed')$pending++;if($r['status']==='approved'){$approved++;$days+=(float)$r['total_days'];}if($r['status']==='rejected')$rejected++;} ?>
<div class="summary"><div class="card"><small>Total Applications</small><strong><?php echo $total; ?></strong></div><div class="card"><small>Pending / Endorsed</small><strong><?php echo $pending; ?></strong></div><div class="card"><small>Approved</small><strong><?php echo $approved; ?></strong></div><div class="card"><small>Rejected</small><strong><?php echo $rejected; ?></strong></div><div class="card"><small>Approved Days</small><strong><?php echo rtrim(rtrim(number_format($days,1), '0'), '.'); ?></strong></div></div>
<table><thead><tr><th>No.</th><th>Employee</th><th>Department</th><th>Leave Type</th><th>Start</th><th>End</th><th>Days</th><th>Status</th><th>Endorsed By</th><th>Reviewed By</th></tr></thead><tbody><?php if(!$rows): ?><tr><td colspan="10" style="text-align:center">No leave records found for this period.</td></tr><?php endif; ?><?php foreach($rows as $i=>$r): ?><tr><td><?php echo $i+1; ?></td><td><b><?php echo h($r['emp_name']); ?></b><br><?php echo h($r['employee_id']); ?></td><td><?php echo h($r['department'] ?: '-'); ?></td><td><?php echo h($r['type_name']); ?></td><td><?php echo h(date('d M Y',strtotime($r['start_date']))); ?></td><td><?php echo h(date('d M Y',strtotime($r['end_date']))); ?></td><td><?php echo h($r['total_days']); ?></td><td class="status"><?php echo h($r['status']); ?></td><td><?php echo h($r['endorser_name'] ?: '-'); ?></td><td><?php echo h($r['reviewer_name'] ?: '-'); ?></td></tr><?php endforeach; ?></tbody></table>
<?php endif; ?>
<div class="foot"><span>Confidential - Internal Use Only</span><span>Generated from MCTL Employee Management System (MEMS)</span></div>
</div></body></html>
