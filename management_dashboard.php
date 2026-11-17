<?php
require_once 'config.php';
require_once 'notify_lib.php';
require_once 'helpers.php';
require_once 'roles.php';
require_once 'leave_lib.php';

requireLogin();

$user = getCurrentUser();
$role = $user['role'] ?? 'staff';

if (!in_array($role, ['hod','manager','admin'], true)) {
    redirect('dashboard.php');
}

$conn = getDBConnection();

function mdCount(mysqli $conn, string $sql, string $types = '', array $params = []): int
{
    $stmt = $conn->prepare($sql);
    if ($types !== '') {
        $stmt->bind_param($types, ...$params);
    }
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return (int)($row['total'] ?? 0);
}

function mdRows(mysqli $conn, string $sql, string $types = '', array $params = []): array
{
    $stmt = $conn->prepare($sql);
    if ($types !== '') {
        $stmt->bind_param($types, ...$params);
    }
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    return $rows;
}

function mdInitials(string $name): string
{
    $parts = preg_split('/\s+/', trim($name));
    $initials = '';
    foreach (array_slice($parts, 0, 2) as $part) {
        if ($part !== '') {
            $initials .= strtoupper(substr($part, 0, 1));
        }
    }
    return $initials ?: 'U';
}

function mdGreeting(): string
{
    $hour = (int)date('G');
    if ($hour < 12) return 'Good morning';
    if ($hour < 18) return 'Good afternoon';
    return 'Good evening';
}

/*
 * HOD: scope only to departments assigned to them by departments.manager_id.
 * Manager + Admin/HR: organisation-wide summary, matching the current
 * permission model in roles.php.
 */
$scopeIds = managedDepartmentIds($conn);
$isScoped = ($role === 'hod' && is_array($scopeIds));

$scopeWhere = '';
$scopeTypes = '';
$scopeParams = [];

if ($isScoped) {
    if (!$scopeIds) {
        $scopeWhere = ' AND 1 = 0 ';
    } else {
        $scopeWhere = ' AND u.department_id IN (' . implode(',', array_fill(0, count($scopeIds), '?')) . ') ';
        $scopeTypes = str_repeat('i', count($scopeIds));
        $scopeParams = $scopeIds;
    }
}

/* KPI 1: Employees */
if ($isScoped) {
    if (!$scopeIds) {
        $totalEmployees = 0;
    } else {
        $placeholders = implode(',', array_fill(0, count($scopeIds), '?'));
        $totalEmployees = mdCount(
            $conn,
            "SELECT COUNT(*) total
               FROM users
              WHERE employment_status = 'active'
                AND department_id IN ($placeholders)",
            str_repeat('i', count($scopeIds)),
            $scopeIds
        );
    }
} else {
    $totalEmployees = mdCount(
        $conn,
        "SELECT COUNT(*) total
           FROM users
          WHERE employment_status = 'active'"
    );
}

/* KPI 2: Items waiting specifically on this user's leave action */
$pendingLeaveAction = pendingLeaveForMe($conn);

/* KPI 3: employees currently on approved leave */
$todayLeaveSql =
    "SELECT COUNT(DISTINCT la.user_id) total
       FROM leave_applications la
       JOIN users u ON u.id = la.user_id
      WHERE la.status = 'approved'
        AND CURDATE() BETWEEN la.start_date AND la.end_date" . $scopeWhere;

$employeesOnLeave = mdCount($conn, $todayLeaveSql, $scopeTypes, $scopeParams);

/* KPI 4 is role-aware */
if ($role === 'admin') {
    $fourthMetricValue = pendingClaimsForMe($conn);
    $fourthMetricLabel = 'Pending MC Claims';
    $fourthMetricSub = 'Awaiting HR review';
    $fourthMetricIcon = 'fa-file-medical';
    $fourthMetricClass = 'metric-blue';
} else {
    $fourthMetricValue = getUnreadMemosCount((int)$user['id']);
    $fourthMetricLabel = 'Unread Memos';
    $fourthMetricSub = 'Company updates to review';
    $fourthMetricIcon = 'fa-envelope-open-text';
    $fourthMetricClass = 'metric-blue';
}

/* Today's leave list */
$leaveTodaySql =
    "SELECT u.fullname, u.employee_id, d.name department_name,
            COALESCE(lt.name, REPLACE(la.leave_type,'_',' ')) leave_name,
            la.start_date, la.end_date
       FROM leave_applications la
       JOIN users u ON u.id = la.user_id
  LEFT JOIN departments d ON d.id = u.department_id
  LEFT JOIN leave_types lt ON lt.id = la.leave_type_id
      WHERE la.status = 'approved'
        AND CURDATE() BETWEEN la.start_date AND la.end_date" . $scopeWhere .
    " ORDER BY u.fullname
      LIMIT 6";

$leaveToday = mdRows($conn, $leaveTodaySql, $scopeTypes, $scopeParams);

/* Recent leave applications visible to management */
$recentSql =
    "SELECT la.id, u.fullname, u.employee_id, u.role applicant_role,
            d.name department_name,
            COALESCE(lt.name, REPLACE(la.leave_type,'_',' ')) leave_name,
            la.start_date, la.end_date, la.total_days, la.status, la.created_at
       FROM leave_applications la
       JOIN users u ON u.id = la.user_id
  LEFT JOIN departments d ON d.id = u.department_id
  LEFT JOIN leave_types lt ON lt.id = la.leave_type_id
      WHERE 1=1" . $scopeWhere .
    " ORDER BY la.created_at DESC
      LIMIT 7";

$recentLeaves = mdRows($conn, $recentSql, $scopeTypes, $scopeParams);

/* Latest memos */
$latestMemos = mdRows(
    $conn,
    "SELECT m.id, m.title, m.priority, m.created_at, u.fullname author
       FROM memos m
       JOIN users u ON u.id = m.created_by
      WHERE m.expires_on IS NULL OR m.expires_on >= CURDATE()
   ORDER BY m.created_at DESC
      LIMIT 4"
);

$totalPendingAction = $pendingLeaveAction + ($role === 'admin' ? $fourthMetricValue : 0);
$leaveRatio = $totalEmployees > 0 ? min(100, round(($employeesOnLeave / $totalEmployees) * 100)) : 0;
$pendingRatio = $totalEmployees > 0 ? min(100, round(($pendingLeaveAction / $totalEmployees) * 100)) : 0;
$fourthRatio = $totalEmployees > 0 ? min(100, round(($fourthMetricValue / $totalEmployees) * 100)) : 0;

$conn->close();
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Management Dashboard - MEMS</title>
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0-beta3/css/all.min.css">
<link rel="stylesheet" href="style.css">
<style>
:root{--dash:#0e7bbf;--dash2:#17b7c5;--ink:#19324a;--muted:#7e91a5;--line:#e6edf5;--soft:#f5f9fd}
.logo-dash{max-width:1480px;margin:0 auto}
.logo-hero{position:relative;overflow:hidden;background:linear-gradient(125deg,#0874b8,#18b9c8);border-radius:24px;padding:1.35rem 1.45rem;color:#fff;box-shadow:0 15px 40px rgba(16,117,177,.16);margin-bottom:1rem}
.logo-hero:before,.logo-hero:after{content:"";position:absolute;border-radius:50%;background:rgba(255,255,255,.10)}
.logo-hero:before{width:280px;height:280px;right:-80px;top:-140px}.logo-hero:after{width:180px;height:180px;right:150px;bottom:-125px}
.hero-row{position:relative;z-index:1;display:flex;align-items:center;justify-content:space-between;gap:1rem}
.hero-copy h1{margin:0;font-size:1.55rem}.hero-copy p{margin:.35rem 0 0;font-size:.75rem;opacity:.87}
.hero-chip{display:flex;gap:.55rem;align-items:center;background:rgba(255,255,255,.16);border:1px solid rgba(255,255,255,.28);border-radius:14px;padding:.65rem .8rem;font-size:.64rem;backdrop-filter:blur(7px)}
.hero-chip i{font-size:.95rem}

.icon-kpis{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:.8rem;margin-bottom:1rem}
.icon-kpi{background:#fff;border:1px solid var(--line);border-radius:20px;padding:1rem;min-height:140px;display:flex;flex-direction:column;justify-content:space-between;box-shadow:0 8px 24px rgba(44,69,96,.045)}
.icon-kpi-top{display:flex;align-items:center;justify-content:space-between;gap:.5rem}.icon-box{width:46px;height:46px;border-radius:14px;display:grid;place-items:center;font-size:1.1rem}.k1{background:#e8f5ff;color:#0878bd}.k2{background:#ecfbf7;color:#11a676}.k3{background:#eef2ff;color:#5967d8}.k4{background:#fff3e8;color:#e8842d}
.icon-kpi span{font-size:.62rem;color:var(--muted);font-weight:750}.icon-kpi strong{font-size:1.8rem;color:var(--ink);line-height:1;margin-top:.65rem}.icon-kpi small{font-size:.56rem;color:#99a7b5;margin-top:.25rem}

.feature-grid{display:grid;grid-template-columns:1fr 1fr 1fr;gap:.9rem;margin-bottom:1rem}
.feature-card{position:relative;overflow:hidden;background:#fff;border:1px solid var(--line);border-radius:22px;min-height:235px;padding:1rem;text-decoration:none;color:inherit;box-shadow:0 9px 26px rgba(37,66,98,.045);transition:.18s ease}
.feature-card:hover{transform:translateY(-3px);box-shadow:0 14px 34px rgba(37,66,98,.08)}
.feature-top{height:82px;border-radius:16px;display:flex;align-items:center;justify-content:space-between;padding:0 1rem;margin-bottom:.9rem}.feature-top i{font-size:2rem}.feature-top .bubble{width:50px;height:50px;border-radius:15px;display:grid;place-items:center;background:rgba(255,255,255,.85)}
.fc1 .feature-top{background:linear-gradient(135deg,#dff8ff,#dff5fa);color:#128eae}.fc2 .feature-top{background:linear-gradient(135deg,#e9efff,#eef3ff);color:#4e68d7}.fc3 .feature-top{background:linear-gradient(135deg,#e7f8f4,#e7fbfa);color:#13a78f}
.feature-card h3{margin:0;color:var(--ink);font-size:.9rem}.feature-card p{margin:.35rem 0 .8rem;color:var(--muted);font-size:.64rem;line-height:1.5}.feature-link{display:inline-flex;align-items:center;gap:.4rem;font-size:.61rem;font-weight:850;color:#0b79b8}

.bottom-grid{display:grid;grid-template-columns:minmax(0,1.5fr) minmax(285px,.75fr);gap:.9rem}
.dash-panel{background:#fff;border:1px solid var(--line);border-radius:20px;padding:1rem;box-shadow:0 8px 24px rgba(44,69,96,.035)}
.panel-head{display:flex;align-items:center;justify-content:space-between;gap:.7rem;margin-bottom:.7rem}.panel-head h2{margin:0;font-size:.86rem;color:var(--ink)}.panel-head a{font-size:.58rem;color:#0b79b8;text-decoration:none;font-weight:800}
.leave-cards{display:grid;gap:.55rem}.leave-row{display:grid;grid-template-columns:minmax(175px,1.35fr) 1fr 80px 84px;gap:.7rem;align-items:center;padding:.65rem .7rem;border:1px solid #edf2f6;border-radius:13px}.person{display:flex;align-items:center;gap:.55rem}.avatar{width:34px;height:34px;border-radius:50%;background:#eaf6fd;color:#0879bb;display:grid;place-items:center;font-size:.6rem;font-weight:850}.person strong{display:block;font-size:.66rem;color:var(--ink)}.person small{display:block;font-size:.53rem;color:#96a5b3}.leave-meta span{display:block;font-size:.52rem;color:#9aa8b5}.leave-meta strong{display:block;font-size:.61rem;color:#43576a;margin-top:.1rem}.status-chip{display:inline-flex;justify-content:center;padding:.28rem .45rem;border-radius:999px;font-size:.52rem;font-weight:850}.pending{background:#fff3df;color:#a96d16}.endorsed{background:#eef2ff;color:#5265ba}.approved{background:#eaf8f0;color:#2c8154}.rejected{background:#fff0f1;color:#b0444e}
.side-stat{display:flex;align-items:center;justify-content:space-between;padding:.7rem 0;border-bottom:1px solid #eef2f6}.side-stat:last-child{border-bottom:0}.side-main{display:flex;align-items:center;gap:.55rem}.side-icon{width:34px;height:34px;border-radius:11px;background:#eaf6fd;color:#0879bb;display:grid;place-items:center}.side-main strong{display:block;font-size:.64rem;color:var(--ink)}.side-main small{display:block;font-size:.52rem;color:#97a4b2}.side-num{font-size:1rem;font-weight:850;color:#0879bb}

@media(max-width:1150px){.icon-kpis{grid-template-columns:repeat(2,1fr)}.feature-grid{grid-template-columns:repeat(2,1fr)}.bottom-grid{grid-template-columns:1fr}}
@media(max-width:720px){.main-content{padding-left:.75rem!important;padding-right:.75rem!important}.logo-hero{border-radius:18px;padding:1rem}.hero-row{align-items:flex-start;flex-direction:column}.hero-chip{width:100%;justify-content:center}.icon-kpis{grid-template-columns:repeat(2,minmax(0,1fr));gap:.55rem}.icon-kpi{min-height:118px;border-radius:15px;padding:.75rem}.icon-box{width:38px;height:38px}.icon-kpi strong{font-size:1.45rem}.feature-grid{grid-template-columns:1fr;gap:.6rem}.feature-card{min-height:0;border-radius:16px;padding:.75rem;display:grid;grid-template-columns:80px 1fr;column-gap:.75rem}.feature-top{height:78px;margin:0;grid-row:1/4}.feature-card p{margin:.25rem 0 .45rem}.leave-row{grid-template-columns:1fr auto}.leave-row .leave-meta:nth-of-type(2){display:none}.leave-row .leave-meta{grid-column:1/2}.leave-row .status-chip{grid-column:2/3;grid-row:1}.bottom-grid{gap:.6rem}.dash-panel{border-radius:16px;padding:.75rem}}
</style>
    <link rel="stylesheet" href="mems-modern.css">
</head>
<body>
<div class="app-container">
<?php include 'sidebar.php'; ?>
<main class="main-content">

<div class="mems-global-topbar">
  <form class="mems-top-search" method="GET" action="search.php">
    <i class="fas fa-magnifying-glass"></i>
    <input type="search" name="q" placeholder="Search MEMS..." value="<?php echo isset($_GET['q']) ? esc($_GET['q']) : ''; ?>">
    <button class="search-submit" type="submit" aria-label="Search"><i class="fas fa-search"></i></button>
  </form>

  <div class="mems-top-actions">
    <?php echo renderNotificationBell(); ?>

    <a class="mems-top-profile" href="profile.php">
      <?php
        $topPhoto = '';
        $topName  = $user['fullname'] ?? ($admin['fullname'] ?? 'User');
        $topRole  = roleLabel($user['role'] ?? ($admin['role'] ?? 'staff'));
        $topDept  = $user['department'] ?? ($admin['department'] ?? '');
        $topId    = (int)($user['id'] ?? ($admin['id'] ?? 0));
        if ($topId > 0) {
            $tpConn = getDBConnection();
            $tpStmt = $tpConn->prepare("SELECT profile_photo, fullname, role, department_id FROM users WHERE id = ?");
            $tpStmt->bind_param("i", $topId);
            $tpStmt->execute();
            $tpRow = $tpStmt->get_result()->fetch_assoc();
            if ($tpRow) {
                $topPhoto = $tpRow['profile_photo'] ?? '';
                $topName  = $tpRow['fullname'] ?? $topName;
                $topRole  = roleLabel($tpRow['role'] ?? 'staff');
                if (!empty($tpRow['department_id'])) {
                    $dStmt = $tpConn->prepare("SELECT name FROM departments WHERE id = ?");
                    $dStmt->bind_param("i", $tpRow['department_id']);
                    $dStmt->execute();
                    $topDept = $dStmt->get_result()->fetch_assoc()['name'] ?? $topDept;
                    $dStmt->close();
                }
            }
            $tpStmt->close();
            $tpConn->close();
        }
      ?>
      <?php if ($topPhoto && is_file(__DIR__ . '/' . $topPhoto)): ?>
        <img src="<?php echo esc($topPhoto); ?>" alt="">
      <?php else: ?>
        <div class="fallback"><?php echo esc(strtoupper(substr($topName,0,1))); ?></div>
      <?php endif; ?>
      <span class="profile-copy">
        <strong><?php echo esc($topName); ?></strong>
        <small><?php echo esc($topRole . ($topDept ? ' · ' . $topDept : '')); ?></small>
      </span>
      <i class="fas fa-chevron-down"></i>
    </a>
  </div>
</div>

<div class="logo-dash">
    <section class="logo-hero">
        <div class="hero-row">
            <div class="hero-copy">
                <h1><?php echo mdGreeting(); ?>, <?php echo htmlspecialchars($user['fullname']); ?> 👋</h1>
                <p>Here is your management overview for today.</p>
            </div>
            <div class="hero-chip"><i class="fas fa-calendar-day"></i><span><?php echo date('d F Y'); ?> · <?php echo htmlspecialchars(roleLabel($role)); ?></span></div>
        </div>
    </section>

    <section class="icon-kpis">
        <article class="icon-kpi"><div class="icon-kpi-top"><div class="icon-box k1"><i class="fas fa-users"></i></div><span>EMPLOYEES</span></div><strong><?php echo (int)$totalEmployees; ?></strong><small>Active & probation employees</small></article>
        <article class="icon-kpi"><div class="icon-kpi-top"><div class="icon-box k2"><i class="fas fa-clipboard-check"></i></div><span>LEAVE ACTIONS</span></div><strong><?php echo (int)$pendingLeaveAction; ?></strong><small>Requests awaiting your action</small></article>
        <article class="icon-kpi"><div class="icon-kpi-top"><div class="icon-box k3"><i class="fas fa-calendar-check"></i></div><span>ON LEAVE TODAY</span></div><strong><?php echo (int)$employeesOnLeave; ?></strong><small>Approved employees today</small></article>
        <article class="icon-kpi"><div class="icon-kpi-top"><div class="icon-box k4"><i class="fas <?php echo htmlspecialchars($fourthMetricIcon); ?>"></i></div><span><?php echo strtoupper(htmlspecialchars($fourthMetricLabel)); ?></span></div><strong><?php echo (int)$fourthMetricValue; ?></strong><small><?php echo htmlspecialchars($fourthMetricSub); ?></small></article>
    </section>

    <section class="feature-grid">
        <a class="feature-card fc1" href="manage_leaves.php"><div class="feature-top"><div class="bubble"><i class="fas fa-user-check"></i></div><i class="fas fa-arrow-right"></i></div><h3>Leave Management</h3><p>Review, endorse and approve employee leave requests through the role-based workflow.</p><span class="feature-link">Open requests <i class="fas fa-arrow-right"></i></span></a>
        <a class="feature-card fc2" href="leave_calendar.php"><div class="feature-top"><div class="bubble"><i class="fas fa-calendar-days"></i></div><i class="fas fa-arrow-right"></i></div><h3>Team Leave Calendar</h3><p>See approved leave and workforce availability in a clear calendar view.</p><span class="feature-link">View calendar <i class="fas fa-arrow-right"></i></span></a>
        <a class="feature-card fc3" href="<?php echo $role === 'admin' ? 'manage_claims.php' : 'memos.php'; ?>"><div class="feature-top"><div class="bubble"><i class="fas <?php echo $role === 'admin' ? 'fa-file-medical' : 'fa-bullhorn'; ?>"></i></div><i class="fas fa-arrow-right"></i></div><h3><?php echo $role === 'admin' ? 'MC Claims' : 'Company Memos'; ?></h3><p><?php echo $role === 'admin' ? 'Review employee MC claims and track claim progress.' : 'Read the latest announcements and company updates.'; ?></p><span class="feature-link">Open module <i class="fas fa-arrow-right"></i></span></a>
    </section>

    <section class="bottom-grid">
        <div class="dash-panel">
            <div class="panel-head"><h2>Recent Leave Applications</h2><a href="manage_leaves.php">View all <i class="fas fa-arrow-right"></i></a></div>
            <div class="leave-cards">
                <?php if (!$recentLeaves): ?><div style="font-size:.65rem;color:#8b9aaa;padding:.8rem 0">No recent leave applications.</div><?php endif; ?>
                <?php foreach (array_slice($recentLeaves,0,5) as $leave): ?>
                <div class="leave-row">
                    <div class="person"><div class="avatar"><?php echo htmlspecialchars(mdInitials($leave['fullname'])); ?></div><div><strong><?php echo htmlspecialchars($leave['fullname']); ?></strong><small><?php echo htmlspecialchars($leave['department_name'] ?? 'No Department'); ?></small></div></div>
                    <div class="leave-meta"><span>Leave Type</span><strong><?php echo htmlspecialchars($leave['leave_name']); ?></strong></div>
                    <div class="leave-meta"><span>Days</span><strong><?php echo formatDays($leave['total_days']); ?></strong></div>
                    <span class="status-chip <?php echo htmlspecialchars($leave['status']); ?>"><?php echo htmlspecialchars(ucfirst($leave['status'])); ?></span>
                </div>
                <?php endforeach; ?>
            </div>
        </div>
        <aside class="dash-panel">
            <div class="panel-head"><h2>Today at a Glance</h2><a href="leave_calendar.php">Calendar</a></div>
            <div class="side-stat"><div class="side-main"><div class="side-icon"><i class="fas fa-users"></i></div><div><strong>Total Employees</strong><small>Your visible workforce</small></div></div><div class="side-num"><?php echo (int)$totalEmployees; ?></div></div>
            <div class="side-stat"><div class="side-main"><div class="side-icon"><i class="fas fa-plane-departure"></i></div><div><strong>On Leave Today</strong><small>Approved leave</small></div></div><div class="side-num"><?php echo (int)$employeesOnLeave; ?></div></div>
            <div class="side-stat"><div class="side-main"><div class="side-icon"><i class="fas fa-hourglass-half"></i></div><div><strong>Pending Leave</strong><small>Needs your attention</small></div></div><div class="side-num"><?php echo (int)$pendingLeaveAction; ?></div></div>
            <div class="side-stat"><div class="side-main"><div class="side-icon"><i class="fas <?php echo htmlspecialchars($fourthMetricIcon); ?>"></i></div><div><strong><?php echo htmlspecialchars($fourthMetricLabel); ?></strong><small><?php echo htmlspecialchars($fourthMetricSub); ?></small></div></div><div class="side-num"><?php echo (int)$fourthMetricValue; ?></div></div>
        </aside>
    </section>
</div>
</main>
</div>
</body>
</html>