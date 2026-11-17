<?php
// manage_leaves.php - Admin: review and act on leave applications
require_once 'config.php';
require_once 'helpers.php';
require_once 'roles.php';
require_once 'claims_lib.php';
require_once 'leave_lib.php';
require_once 'mailer.php';

requireLeaveApprover();

$admin = getCurrentUser();
$conn  = getDBConnection();

// =====================================================================
// Handle approve / reject  (POST -> redirect -> GET, so refresh is safe)
// =====================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    if (!verifyCsrf()) {
        setFlash('error', 'Your session expired. Please try again.');
        redirect('manage_leaves.php');
    }

    $leave_id = (int) ($_POST['leave_id'] ?? 0);
    $action   = $_POST['action'] ?? '';
    $remarks  = trim($_POST['admin_remarks'] ?? '');

    if ($leave_id <= 0 || !in_array($action, ['endorse', 'approve', 'reject'], true)) {
        setFlash('error', 'Invalid request.');
        redirect('manage_leaves.php');
    }

    $newStatus = ['endorse' => 'endorsed', 'approve' => 'approved', 'reject' => 'rejected'][$action];

    $conn->begin_transaction();
    try {
        // Lock the row so two admins cannot act on it at the same time
        // leave_types joined here so type_code is available to the
        // mandatory-remarks rule below. FOR UPDATE still locks the
        // application row against a second admin acting at the same time.
        $stmt = $conn->prepare(
            "SELECT la.*, lt.code AS type_code, lt.name AS type_name,
                    u.role AS applicant_role, u.department_id
               FROM leave_applications la
               JOIN users u ON la.user_id = u.id
          LEFT JOIN leave_types lt ON la.leave_type_id = lt.id
              WHERE la.id = ?
                FOR UPDATE"
        );
        $stmt->bind_param("i", $leave_id);
        $stmt->execute();
        $leave = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$leave) {
            throw new Exception('Leave application not found.');
        }

        // Authority is re-checked here, not just when drawing buttons.
        // A hidden button is not a control - POST requests can be forged.
        if ($action === 'endorse') {
            if (!canEndorseLeave($conn, $leave)) {
                throw new Exception((int) $leave['user_id'] === (int) $admin['id']
                    ? 'You cannot endorse your own application.'
                    : 'You are not the endorser for this application.');
            }
        } else {
            if (!canApproveLeaveApplication($conn, $leave)) {
                if ((int) $leave['user_id'] === (int) $admin['id']) {
                    throw new Exception('You cannot decide on your own application.');
                }
                $flow = leaveWorkflow($leave['applicant_role']);
                if ($leave['status'] === 'pending' && $flow['endorser']) {
                    throw new Exception('This application must be endorsed by the '
                        . roleLabel($flow['endorser']) . ' before it can be decided.');
                }
                throw new Exception('Only the ' . roleLabel($flow['approver'])
                    . ' can decide on this application.');
            }
        }

        // Remarks are compulsory for discretionary types and for any rejection
        if ($action === 'reject' && $remarks === '') {
            throw new Exception('Please state the reason for rejection.');
        }
        if (in_array($leave['type_code'] ?? '', ['emergency','special_paid'], true) && $remarks === '') {
            throw new Exception('Remarks are required for this leave type, '
                . 'whether approving or rejecting.');
        }

        // Endorsement and approval write to SEPARATE columns so both
        // decisions survive. Sharing one pair would mean the approver's
        // remarks overwrite the endorser's, losing the audit trail.
        if ($action === 'endorse') {
            $stmt = $conn->prepare(
                "UPDATE leave_applications
                    SET status = 'endorsed', endorsed_by = ?, endorsed_at = NOW(),
                        endorsement_remarks = ?
                  WHERE id = ?"
            );
            $stmt->bind_param("isi", $admin['id'], $remarks, $leave_id);
        } else {
            $stmt = $conn->prepare(
                "UPDATE leave_applications
                    SET status = ?, reviewed_by = ?, reviewed_at = NOW(), admin_remarks = ?
                  WHERE id = ?"
            );
            $stmt->bind_param("sisi", $newStatus, $admin['id'], $remarks, $leave_id);
        }
        $stmt->execute();
        $stmt->close();

        $conn->commit();

        // Recalculate the annual figure for legacy displays
        syncAnnualLeaveBalance($conn, $leave['user_id']);
        refreshSessionUser($conn, $leave['user_id']);

        // Notify AFTER the commit, and outside the transaction. A mail
        // server being slow must never hold a database lock open, and a
        // send failure must never undo a recorded decision.
        $mailNote = '';
        try {
            $leave['remarks']   = $remarks;
            $leave['type_name'] = $leave['type_name'] ?? null;
            $r = sendLeaveNotification($conn, $leave, $newStatus, $admin['id']);
            if ($r['total'] > 0) {
                $mailNote = ' ' . $r['sent'] . ' of ' . $r['total'] . ' notification(s) sent.';
            }
        } catch (Throwable $e) {
            $mailNote = ' The decision was saved, but notification failed.';
        }

        setFlash('success', ($action === 'endorse'
            ? 'Application endorsed and passed to the '
              . roleLabel(leaveApproverRole($leave['applicant_role'])) . '.'
            : 'Leave application ' . $newStatus . '.') . esc($mailNote));
    } catch (Throwable $e) {
        $conn->rollback();
        setFlash('error', $e->getMessage());
    }

    // Keep the current filters when redirecting back
    $qs = $_POST['return_query'] ?? '';
    redirect('manage_leaves.php' . ($qs ? '?' . $qs : ''));
}

// =====================================================================
// Filters
// =====================================================================
$fStatus = $_GET['status'] ?? '';
$fType   = (int) ($_GET['type'] ?? 0);
$fSearch = trim($_GET['q'] ?? '');

$where  = [];
$params = [];
$types  = '';

if (in_array($fStatus, ['pending','endorsed','approved','rejected','cancelled'], true)) {
    $where[]  = 'la.status = ?';
    $types   .= 's';
    $params[] = $fStatus;
}
// Filter on the type table, not the legacy enum column - every new
// application stores 'other' in that column, so filtering on it would
// return nothing.
if ($fType > 0) {
    $where[]  = 'la.leave_type_id = ?';
    $types   .= 'i';
    $params[] = $fType;
}
if ($fSearch !== '') {
    $where[]  = '(u.fullname LIKE ? OR u.employee_id LIKE ?)';
    $types   .= 'ss';
    $like     = '%' . $fSearch . '%';
    $params[] = $like;
    $params[] = $like;
}

// Manager hanya nampak jabatan yang diketuainya; admin nampak semua.
list($scopeSql, $scopeTypes, $scopeParams) = departmentScopeClause($conn, 'u.department_id');
if ($scopeSql !== '') {
    $where[] = $scopeSql;
    $types  .= $scopeTypes;
    foreach ($scopeParams as $sp) { $params[] = $sp; }
}

$sql = "SELECT la.*,
               u.fullname   AS emp_name,
               u.employee_id,
               u.profile_photo,
               u.department_id,
               d.name       AS department,
               u.leave_balance,
               lt.name      AS type_name,
               lt.code      AS type_code,
               u.role       AS applicant_role,
               e.fullname   AS endorser_name,
               la.endorsed_at,
               la.endorsement_remarks,
               r.fullname   AS reviewer_name
          FROM leave_applications la
          JOIN users u ON la.user_id     = u.id
     LEFT JOIN departments d ON u.department_id = d.id
     LEFT JOIN leave_types lt ON la.leave_type_id = lt.id
     LEFT JOIN users e ON la.endorsed_by = e.id
     LEFT JOIN users r ON la.reviewed_by = r.id";

if ($where) {
    $sql .= ' WHERE ' . implode(' AND ', $where);
}
// Pending first, then newest
$sql .= " ORDER BY FIELD(la.status,'pending','endorsed','approved','rejected','cancelled'),
                   la.created_at DESC";

$stmt = $conn->prepare($sql);
if ($types !== '') {
    $stmt->bind_param($types, ...$params);
}
$stmt->execute();
$leaves = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();

// =====================================================================
// Summary counters (whole table, not just the filtered view)
// =====================================================================
$statSql = "SELECT COUNT(*) AS total,
                   SUM(la.status = 'pending')  AS pending,
                   SUM(la.status = 'endorsed') AS endorsed,
                   SUM(la.status = 'approved') AS approved,
                   SUM(la.status = 'rejected') AS rejected
              FROM leave_applications la
              JOIN users u ON la.user_id = u.id";

list($sSql, $sTypes, $sParams) = departmentScopeClause($conn, 'u.department_id');
if ($sSql !== '') {
    $statSql .= ' WHERE ' . $sSql;
}
$stmt = $conn->prepare($statSql);
if ($sTypes !== '') {
    $stmt->bind_param($sTypes, ...$sParams);
}
$stmt->execute();
$stats = $stmt->get_result()->fetch_assoc();
$stmt->close();


$filterTypes = leaveTypeList($conn, false);

/* Visual dashboard data for current month */
$calendarMonth = $_GET['month'] ?? date('Y-m');
if (!preg_match('/^\d{4}-\d{2}$/', $calendarMonth)) $calendarMonth = date('Y-m');
$monthStart = $calendarMonth . '-01';
$monthEnd   = date('Y-m-t', strtotime($monthStart));

$monthScopeWhere = '';
$monthScopeTypes = '';
$monthScopeParams = [];
list($mScopeSql, $mScopeTypes, $mScopeParams) = departmentScopeClause($conn, 'u.department_id');
if ($mScopeSql !== '') {
    $monthScopeWhere = ' AND ' . $mScopeSql;
    $monthScopeTypes = $mScopeTypes;
    $monthScopeParams = $mScopeParams;
}

$sqlCal = "SELECT la.start_date, la.end_date, COALESCE(lt.name, REPLACE(la.leave_type,'_',' ')) type_name
             FROM leave_applications la
             JOIN users u ON u.id=la.user_id
        LEFT JOIN leave_types lt ON lt.id=la.leave_type_id
            WHERE la.status='approved'
              AND la.start_date <= ?
              AND la.end_date >= ?" . $monthScopeWhere;
$stmt = $conn->prepare($sqlCal);
$calTypes = 'ss' . $monthScopeTypes;
$calParams = array_merge([$monthEnd,$monthStart],$monthScopeParams);
$stmt->bind_param($calTypes, ...$calParams);
$stmt->execute();
$calendarLeaves = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();

$calendarDots = [];
foreach ($calendarLeaves as $cl) {
    $s = max(strtotime($cl['start_date']), strtotime($monthStart));
    $e = min(strtotime($cl['end_date']), strtotime($monthEnd));
    for ($d=$s; $d<=$e; $d=strtotime('+1 day',$d)) {
        $calendarDots[date('Y-m-d',$d)][] = $cl['type_name'];
    }
}

$todaySql = "SELECT COUNT(DISTINCT la.user_id) total
               FROM leave_applications la JOIN users u ON u.id=la.user_id
              WHERE la.status='approved' AND CURDATE() BETWEEN la.start_date AND la.end_date" . $monthScopeWhere;
$stmt=$conn->prepare($todaySql);
if($monthScopeTypes!=='') $stmt->bind_param($monthScopeTypes,...$monthScopeParams);
$stmt->execute(); $onLeaveToday=(int)($stmt->get_result()->fetch_assoc()['total']??0); $stmt->close();

$approvedMonthSql = "SELECT COUNT(*) total, COALESCE(SUM(la.total_days),0) days
                       FROM leave_applications la JOIN users u ON u.id=la.user_id
                      WHERE la.status='approved'
                        AND la.start_date<=? AND la.end_date>=?" . $monthScopeWhere;
$stmt=$conn->prepare($approvedMonthSql);
$stmt->bind_param($calTypes,...$calParams);
$stmt->execute(); $monthApprovedRow=$stmt->get_result()->fetch_assoc(); $stmt->close();
$approvedThisMonth=(int)($monthApprovedRow['total']??0);
$totalDaysThisMonth=(float)($monthApprovedRow['days']??0);

$totalEmployeeSql="SELECT COUNT(*) total FROM users u WHERE u.employment_status IN ('active','probation')";
if($monthScopeWhere!=='') $totalEmployeeSql .= ' AND '.preg_replace('/^\s*AND\s+/','',$monthScopeWhere);
$stmt=$conn->prepare($totalEmployeeSql);
if($monthScopeTypes!=='') $stmt->bind_param($monthScopeTypes,...$monthScopeParams);
$stmt->execute(); $totalEmployees=(int)($stmt->get_result()->fetch_assoc()['total']??0); $stmt->close();


// Sambungan dikekalkan kerana canActOnLeave() diperlukan semasa render
$conn2 = $conn;

// Preserve filters across the approve/reject POST
$returnQuery = http_build_query(array_filter([
    'status' => $fStatus,
    'type'   => $fType,
    'q'      => $fSearch,
]));
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Manage Leaves - MEMS</title>
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0-beta3/css/all.min.css">
<link rel="stylesheet" href="style.css">
<link rel="stylesheet" href="admin.css">
<link rel="stylesheet" href="ui-polish.css">
<link rel="stylesheet" href="mems-modern.css">
<style>
.leave-page{max-width:1480px;margin:0 auto}
.leave-hero{
 background:linear-gradient(115deg,#2e72ed,#62a7fa);border-radius:24px 24px 16px 16px;
 padding:1rem 1.2rem 2.6rem;color:#fff;position:relative;overflow:hidden
}
.leave-hero:after{content:"";position:absolute;width:540px;height:180px;border-radius:50%;background:rgba(255,255,255,.11);right:5%;top:-85px}
.leave-hero .eyebrow{font-size:.6rem;font-weight:900;letter-spacing:.12em;text-transform:uppercase;opacity:.9}
.leave-hero h1{color:#fff;margin:.28rem 0 .15rem;font-size:1.75rem}
.leave-hero p{margin:0;font-size:.73rem;opacity:.9}
.leave-kpis{display:grid;grid-template-columns:repeat(4,1fr);gap:.7rem;margin:-1.65rem .7rem .8rem;position:relative;z-index:2}
.leave-kpi{background:#fff;border:1px solid #e3ecf8;border-radius:17px;padding:.8rem;display:flex;align-items:center;gap:.7rem;box-shadow:0 8px 25px rgba(37,78,135,.08)}
.leave-kpi .ico{width:48px;height:48px;border-radius:14px;display:grid;place-items:center;font-size:1.05rem}
.leave-kpi:nth-child(1) .ico{background:#e9f2ff;color:#2468e8}.leave-kpi:nth-child(2) .ico{background:#e9f9f1;color:#1fa76a}
.leave-kpi:nth-child(3) .ico{background:#f0edff;color:#6c5ce7}.leave-kpi:nth-child(4) .ico{background:#fff0f4;color:#df4764}
.leave-kpi small{display:block;color:#657da4;font-size:.57rem}.leave-kpi strong{display:block;font-size:1.25rem;color:#153568;margin-top:.1rem}.leave-kpi span{display:block;font-size:.52rem;color:#8797b0;margin-top:.13rem}

.leave-layout{display:grid;grid-template-columns:340px minmax(0,1fr);gap:.75rem}
.visual-card{background:#fff;border:1px solid #e5edf8;border-radius:18px;box-shadow:0 8px 28px rgba(37,78,135,.05)}
.calendar-card{padding:.9rem}
.card-head{display:flex;align-items:center;justify-content:space-between;gap:.5rem;margin-bottom:.65rem}
.card-head h2{font-size:.82rem;margin:0;color:#17376f}
.month-nav{display:flex;gap:.3rem;align-items:center}.month-nav a{width:30px;height:30px;display:grid;place-items:center;border:1px solid #dce7f6;border-radius:9px;text-decoration:none;color:#48698f;background:#fff}
.month-title{font-size:.76rem;font-weight:850;color:#17376f;margin-bottom:.55rem}
.calendar-grid{display:grid;grid-template-columns:repeat(7,1fr);gap:.25rem;text-align:center}
.calendar-grid .dow{font-size:.52rem;color:#7489aa;font-weight:800;padding:.3rem 0}
.day{min-height:34px;border-radius:9px;display:flex;flex-direction:column;align-items:center;justify-content:center;font-size:.58rem;color:#27456f;position:relative}
.day.muted{color:#bdc7d5}.day.today{background:#2468e8;color:#fff;box-shadow:0 6px 14px rgba(36,104,232,.22)}
.dot-row{display:flex;gap:2px;position:absolute;bottom:3px}.dot{width:3px;height:3px;border-radius:50%;background:#2468e8}.dot:nth-child(2){background:#17a96b}.dot:nth-child(3){background:#e99820}
.legend{display:flex;flex-wrap:wrap;gap:.5rem .75rem;margin-top:.7rem;padding-top:.65rem;border-top:1px solid #edf2f8;font-size:.5rem;color:#64799c}.legend b{display:inline-block;width:6px;height:6px;border-radius:50%;margin-right:.25rem}
.summary-card{padding:.85rem;margin-top:.7rem}.summary-list{display:grid;gap:.5rem}.summary-row{display:flex;justify-content:space-between;font-size:.58rem;color:#63789a}.summary-row strong{color:#17376f}

.app-card{padding:.85rem;min-width:0}
.app-top{display:flex;align-items:center;justify-content:space-between;gap:.7rem;margin-bottom:.55rem}.app-top h2{margin:0;font-size:.9rem;color:#17376f}
.filters{display:flex;gap:.45rem;align-items:center}.filters input,.filters select{height:36px;font-size:.58rem;padding:.45rem .6rem}.filters input{width:190px}
.tabs{display:flex;gap:.18rem;border-bottom:1px solid #e9eff7;overflow:auto;margin-bottom:.45rem}.tabs a{padding:.55rem .65rem;text-decoration:none;color:#657b9d;font-size:.56rem;font-weight:800;white-space:nowrap;border-bottom:2px solid transparent}.tabs a.active{color:#2468e8;border-bottom-color:#2468e8}
.leave-table{width:100%;font-size:.58rem}.leave-table th{padding:.55rem .45rem;text-align:left}.leave-table td{padding:.58rem .45rem;background:#fff;border-bottom:1px solid #edf2f8;vertical-align:middle}
.emp{display:flex;align-items:center;gap:.5rem;min-width:165px}.emp .mems-avatar,.emp .mems-avatar-fallback{width:40px;height:40px;flex:0 0 40px}.emp strong{display:block;font-size:.62rem;color:#1d3967}.emp small{display:block;color:#7e91ae;font-size:.5rem;margin-top:.08rem}
.type-pill{display:inline-block;padding:.25rem .38rem;border-radius:8px;background:#eaf2ff;color:#2468e8;font-weight:800}.status-pill{display:inline-block;padding:.28rem .43rem;border-radius:999px;font-size:.5rem;font-weight:850}.status-pill.pending{background:#fff3d8;color:#af7415}.status-pill.endorsed{background:#eaf4ff;color:#3772bd}.status-pill.approved{background:#e9f9f1;color:#218454}.status-pill.rejected{background:#ffedf1;color:#b23a54}
.review{display:inline-flex;align-items:center;gap:.25rem;border:1px solid #8bb1ff;border-radius:9px;padding:.38rem .5rem;color:#2468e8;text-decoration:none;font-weight:800;background:#fff}
.empty{text-align:center;padding:2.5rem;color:#8393aa}

@media(max-width:1100px){.leave-kpis{grid-template-columns:repeat(2,1fr)}.leave-layout{grid-template-columns:1fr}.left-col{display:grid;grid-template-columns:1fr 1fr;gap:.7rem}.summary-card{margin-top:0}}
@media(max-width:700px){.leave-kpis{grid-template-columns:1fr 1fr;margin-left:0;margin-right:0}.leave-kpi{padding:.65rem}.leave-layout{display:block}.left-col{display:block}.summary-card{margin-top:.7rem}.app-top{display:block}.filters{margin-top:.6rem;display:grid;grid-template-columns:1fr 1fr}.filters input{width:100%;grid-column:1/-1}.leave-table thead{display:none}.leave-table,.leave-table tbody,.leave-table tr,.leave-table td{display:block;width:100%}.leave-table tr{border:1px solid #e7eef8;border-radius:13px;margin-bottom:.55rem;padding:.55rem}.leave-table td{border:0;padding:.25rem .15rem}.leave-table td[data-label]:before{content:attr(data-label) ": ";color:#8999af;font-size:.5rem;font-weight:800}.leave-hero{padding-bottom:2.2rem}}
</style>
</head>
<body>
<div class="app-container">
<?php include 'sidebar.php'; ?>
<main class="main-content">
<div class="leave-page">
<section class="leave-hero">
  <div class="eyebrow">Leave Management</div>
  <h1>Manage Leaves</h1>
  <p>Review, endorse and take action on employee leave applications.</p>
</section>

<?php echo renderFlash(); ?>

<section class="leave-kpis">
 <div class="leave-kpi"><div class="ico"><i class="fas fa-calendar-clock"></i></div><div><small>Pending Approval</small><strong><?php echo (int)$stats['pending']; ?></strong><span>Requires attention</span></div></div>
 <div class="leave-kpi"><div class="ico"><i class="fas fa-circle-check"></i></div><div><small>Approved This Month</small><strong><?php echo $approvedThisMonth; ?></strong><span>Completed requests</span></div></div>
 <div class="leave-kpi"><div class="ico"><i class="fas fa-users"></i></div><div><small>Employees on Leave Today</small><strong><?php echo $onLeaveToday; ?></strong><span>Current workforce</span></div></div>
 <div class="leave-kpi"><div class="ico"><i class="fas fa-calendar-days"></i></div><div><small>Total Leave This Month</small><strong><?php echo formatDays($totalDaysThisMonth); ?></strong><span>Total approved days</span></div></div>
</section>

<section class="leave-layout">
 <div class="left-col">
  <div class="visual-card calendar-card">
    <div class="card-head"><h2>Leave Calendar</h2>
      <?php
      $prevMonth=date('Y-m',strtotime($monthStart.' -1 month'));
      $nextMonth=date('Y-m',strtotime($monthStart.' +1 month'));
      ?>
      <div class="month-nav"><a href="?month=<?php echo $prevMonth; ?>"><i class="fas fa-chevron-left"></i></a><a href="?month=<?php echo $nextMonth; ?>"><i class="fas fa-chevron-right"></i></a></div>
    </div>
    <div class="month-title"><?php echo date('F Y',strtotime($monthStart)); ?></div>
    <div class="calendar-grid">
      <?php foreach(['Sun','Mon','Tue','Wed','Thu','Fri','Sat'] as $d): ?><div class="dow"><?php echo $d; ?></div><?php endforeach; ?>
      <?php
      $firstDow=(int)date('w',strtotime($monthStart));
      $days=(int)date('t',strtotime($monthStart));
      for($i=0;$i<$firstDow;$i++): ?><div class="day muted"></div><?php endfor;
      for($day=1;$day<=$days;$day++):
        $date=$calendarMonth.'-'.str_pad((string)$day,2,'0',STR_PAD_LEFT);
        $isToday=$date===date('Y-m-d');
      ?>
       <div class="day <?php echo $isToday?'today':''; ?>">
         <?php echo $day; ?>
         <?php if(!empty($calendarDots[$date])): ?><div class="dot-row"><?php foreach(array_slice($calendarDots[$date],0,3) as $x): ?><i class="dot"></i><?php endforeach; ?></div><?php endif; ?>
       </div>
      <?php endfor; ?>
    </div>
    <div class="legend"><span><b style="background:#2468e8"></b>Annual Leave</span><span><b style="background:#17a96b"></b>Medical Leave</span><span><b style="background:#e99820"></b>Other Leave</span></div>
  </div>

  <div class="visual-card summary-card">
    <div class="card-head"><h2>Department Leave Summary</h2></div>
    <div class="summary-list">
      <div class="summary-row"><span>Total Employees</span><strong><?php echo $totalEmployees; ?></strong></div>
      <div class="summary-row"><span>On Leave Today</span><strong><?php echo $onLeaveToday; ?></strong></div>
      <div class="summary-row"><span>Pending Approval</span><strong><?php echo (int)$stats['pending']; ?></strong></div>
      <div class="summary-row"><span>Approved This Month</span><strong><?php echo $approvedThisMonth; ?></strong></div>
      <div class="summary-row"><span>Rejected</span><strong><?php echo (int)$stats['rejected']; ?></strong></div>
    </div>
  </div>
 </div>

 <div class="visual-card app-card">
   <div class="app-top">
     <h2>Leave Applications</h2>
     <form method="GET" class="filters">
       <?php if($fStatus!==''): ?><input type="hidden" name="status" value="<?php echo esc($fStatus); ?>"><?php endif; ?>
       <input type="search" name="q" placeholder="Search employee..." value="<?php echo esc($fSearch); ?>">
       <select name="type"><option value="">All types</option><?php foreach($filterTypes as $t): ?><option value="<?php echo (int)$t['id']; ?>" <?php echo $fType===(int)$t['id']?'selected':''; ?>><?php echo esc($t['name']); ?></option><?php endforeach; ?></select>
       <button class="btn btn-primary" type="submit"><i class="fas fa-filter"></i></button>
     </form>
   </div>
   <?php
   function tabUrl2($st){global $fType,$fSearch,$calendarMonth;$q=['month'=>$calendarMonth];if($st!=='')$q['status']=$st;if($fType)$q['type']=$fType;if($fSearch!=='')$q['q']=$fSearch;return 'manage_leaves.php?'.http_build_query($q);}
   ?>
   <nav class="tabs">
    <a class="<?php echo $fStatus==='pending'?'active':'';?>" href="<?php echo tabUrl2('pending');?>">Pending (<?php echo (int)$stats['pending'];?>)</a>
    <a class="<?php echo $fStatus==='endorsed'?'active':'';?>" href="<?php echo tabUrl2('endorsed');?>">Endorsed (<?php echo (int)$stats['endorsed'];?>)</a>
    <a class="<?php echo $fStatus==='approved'?'active':'';?>" href="<?php echo tabUrl2('approved');?>">Approved (<?php echo (int)$stats['approved'];?>)</a>
    <a class="<?php echo $fStatus==='rejected'?'active':'';?>" href="<?php echo tabUrl2('rejected');?>">Rejected (<?php echo (int)$stats['rejected'];?>)</a>
    <a class="<?php echo $fStatus===''?'active':'';?>" href="<?php echo tabUrl2('');?>">All (<?php echo (int)$stats['total'];?>)</a>
   </nav>

   <?php if(!$leaves): ?><div class="empty"><i class="fas fa-inbox"></i><br>No leave applications found.</div>
   <?php else: ?>
   <div style="overflow:auto">
   <table class="leave-table">
    <thead><tr><th>Employee</th><th>Leave Type</th><th>Duration</th><th>Dates</th><th>Status</th><th>Action</th></tr></thead>
    <tbody>
    <?php foreach($leaves as $leave):
       $parts=preg_split('/\s+/',trim($leave['emp_name']));$initials='';foreach(array_slice($parts,0,2) as $p){if($p!=='')$initials.=strtoupper(substr($p,0,1));}
    ?>
    <tr>
      <td data-label="Employee"><div class="emp">
        <?php if(!empty($leave['profile_photo']) && is_file(__DIR__.'/'.$leave['profile_photo'])): ?>
          <img class="mems-avatar" src="<?php echo esc($leave['profile_photo']); ?>" alt="">
        <?php else: ?><div class="mems-avatar mems-avatar-fallback"><?php echo esc($initials?:'U'); ?></div><?php endif; ?>
        <div><strong><?php echo esc($leave['emp_name']); ?></strong><small><?php echo esc($leave['employee_id']); ?></small><small><?php echo esc($leave['department']?:'No Department'); ?></small></div>
      </div></td>
      <td data-label="Leave Type"><span class="type-pill"><?php echo esc(leaveRowLabel($leave)); ?></span></td>
      <td data-label="Duration"><?php echo formatDays($leave['total_days']); ?> day(s)</td>
      <td data-label="Dates"><?php echo formatDate($leave['start_date'],'d M Y'); ?><?php if($leave['end_date']!==$leave['start_date']): ?><br><small>– <?php echo formatDate($leave['end_date'],'d M Y'); ?></small><?php endif; ?></td>
      <td data-label="Status"><span class="status-pill <?php echo esc($leave['status']); ?>"><?php echo esc(leaveStatusShort($leave['status'])); ?></span></td>
      <td data-label="Action"><a class="review" href="leave_review.php?id=<?php echo (int)$leave['id']; ?>"><i class="far fa-eye"></i> Review</a></td>
    </tr>
    <?php endforeach; ?>
    </tbody>
   </table>
   </div>
   <?php endif; ?>
 </div>
</section>
</div>
</main>
</div>
</body>
</html>
