<?php
// dashboard.php
require_once 'config.php';
require_once 'notify_lib.php';

if (!isLoggedIn()) {
    redirect('login.php');
}

$user = getCurrentUser();

// Management-only redesign.
// Staff keep the original dashboard below exactly as before.
// Director is also left on the original dashboard because the requested
// redesign is specifically for HOD, Manager and Admin/HR.
if (in_array($user['role'] ?? 'staff', ['hod', 'manager', 'admin'], true)) {
    redirect('management_dashboard.php');
}

$conn = getDBConnection();

// Get pending leave count
$stmt = $conn->prepare("SELECT COUNT(*) as pending FROM leave_applications WHERE user_id = ? AND status = 'pending'");
$stmt->bind_param("i", $user['id']);
$stmt->execute();
$pendingLeaves = $stmt->get_result()->fetch_assoc()['pending'] ?? 0;
$stmt->close();

// Get total leaves taken this year
$year = date('Y');
$stmt = $conn->prepare("SELECT SUM(total_days) as total FROM leave_applications WHERE user_id = ? AND status = 'approved' AND YEAR(start_date) = ?");
$stmt->bind_param("ii", $user['id'], $year);
$stmt->execute();
$leavesTaken = $stmt->get_result()->fetch_assoc()['total'] ?? 0;
$stmt->close();

// Get unread memos
$unreadMemos = getUnreadMemosCount($user['id']);

// Get recent leave applications
$stmt = $conn->prepare("SELECT * FROM leave_applications WHERE user_id = ? ORDER BY created_at DESC LIMIT 5");
$stmt->bind_param("i", $user['id']);
$stmt->execute();
$recentLeaves = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();

// Get recent memos (for admin)
$recentMemos = [];
if (isAdmin()) {
    $result = $conn->query("SELECT m.*, u.fullname as author FROM memos m JOIN users u ON m.created_by = u.id ORDER BY m.created_at DESC LIMIT 5");
    $recentMemos = $result->fetch_all(MYSQLI_ASSOC);
}

// Get total users (for admin)
$totalUsers = 0;
if (isAdmin()) {
    $result = $conn->query("SELECT COUNT(*) as total FROM users");
    $totalUsers = $result->fetch_assoc()['total'] ?? 0;
}

$conn->close();
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Dashboard - MEMS</title>
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0-beta3/css/all.min.css">
<link rel="stylesheet" href="style.css">
<style>
:root{--blue:#0878ba;--cyan:#18b8c4;--ink:#19324a;--muted:#8193a4;--line:#e5edf4}
.staff-shell{max-width:1450px;margin:0 auto}.staff-hero{background:linear-gradient(125deg,#0874b8,#19bac7);border-radius:24px;padding:1.3rem 1.4rem;color:#fff;margin-bottom:1rem;position:relative;overflow:hidden;box-shadow:0 15px 38px rgba(15,117,177,.15)}.staff-hero:after{content:"";position:absolute;width:250px;height:250px;border-radius:50%;right:-80px;top:-120px;background:rgba(255,255,255,.1)}.staff-hero h1{margin:0;font-size:1.5rem;position:relative;z-index:1}.staff-hero p{margin:.3rem 0 0;font-size:.72rem;opacity:.88;position:relative;z-index:1}
.staff-kpis{display:grid;grid-template-columns:repeat(4,1fr);gap:.8rem;margin-bottom:1rem}.staff-kpi{background:#fff;border:1px solid var(--line);border-radius:20px;padding:1rem;min-height:130px;box-shadow:0 8px 22px rgba(43,69,96,.04)}.staff-kpi i{width:44px;height:44px;border-radius:14px;display:grid;place-items:center;font-size:1rem;margin-bottom:.7rem}.a{background:#e7f5ff;color:#0878ba}.b{background:#fff4e8;color:#e98b2f}.c{background:#eaf9f1;color:#25a36d}.d{background:#eef1ff;color:#5969d6}.staff-kpi strong{font-size:1.65rem;color:var(--ink);display:block;line-height:1}.staff-kpi span{display:block;font-size:.6rem;color:var(--muted);font-weight:750;margin-top:.35rem}
.staff-features{display:grid;grid-template-columns:repeat(3,1fr);gap:.9rem;margin-bottom:1rem}.staff-feature{background:#fff;border:1px solid var(--line);border-radius:22px;padding:1rem;text-decoration:none;color:inherit;box-shadow:0 9px 25px rgba(43,69,96,.04);transition:.18s}.staff-feature:hover{transform:translateY(-3px)}.feature-art{height:92px;border-radius:16px;display:flex;align-items:center;justify-content:center;margin-bottom:.8rem}.f1{background:linear-gradient(135deg,#dff8ff,#e6fbfc);color:#1197ae}.f2{background:linear-gradient(135deg,#edf1ff,#e8efff);color:#5869d7}.f3{background:linear-gradient(135deg,#e8f9f3,#e8fbfa);color:#16a48c}.feature-art i{font-size:2.25rem}.staff-feature h3{margin:0;font-size:.88rem;color:var(--ink)}.staff-feature p{font-size:.62rem;line-height:1.5;color:var(--muted);margin:.3rem 0 .6rem}.staff-feature span{font-size:.58rem;color:#0878ba;font-weight:850}
.staff-bottom{display:grid;grid-template-columns:1.4fr .75fr;gap:.9rem}.staff-panel{background:#fff;border:1px solid var(--line);border-radius:20px;padding:1rem}.staff-panel h2{margin:0 0 .7rem;font-size:.84rem;color:var(--ink)}.leave-list{display:grid;gap:.55rem}.leave-card{display:grid;grid-template-columns:1fr 1fr 80px;gap:.7rem;align-items:center;border:1px solid #edf2f6;border-radius:13px;padding:.7rem}.leave-card span{display:block;font-size:.51rem;color:#9aa8b5}.leave-card strong{display:block;font-size:.62rem;color:#43586b;margin-top:.1rem}.status{display:inline-flex!important;justify-content:center;padding:.28rem .45rem;border-radius:999px;font-size:.52rem!important;font-weight:850}.pending{background:#fff3df;color:#a96d16}.approved{background:#eaf8f0;color:#2b7e51}.rejected{background:#fff0f1;color:#b0444e}.info-box{display:flex;align-items:center;gap:.7rem;padding:.75rem 0;border-bottom:1px solid #eef2f6}.info-box:last-child{border-bottom:0}.info-ico{width:38px;height:38px;border-radius:12px;background:#eaf6fd;color:#0878ba;display:grid;place-items:center}.info-box strong{display:block;font-size:.64rem;color:var(--ink)}.info-box small{display:block;font-size:.52rem;color:#94a2b1}.info-box b{margin-left:auto;font-size:1rem;color:#0878ba}
@media(max-width:1000px){.staff-kpis{grid-template-columns:repeat(2,1fr)}.staff-features{grid-template-columns:repeat(2,1fr)}.staff-bottom{grid-template-columns:1fr}}@media(max-width:600px){.main-content{padding-left:.75rem!important;padding-right:.75rem!important}.staff-hero{border-radius:18px;padding:1rem}.staff-hero h1{font-size:1.2rem}.staff-kpis{grid-template-columns:repeat(2,minmax(0,1fr));gap:.55rem}.staff-kpi{min-height:112px;border-radius:15px;padding:.75rem}.staff-kpi i{width:36px;height:36px;margin-bottom:.5rem}.staff-kpi strong{font-size:1.35rem}.staff-features{grid-template-columns:1fr;gap:.6rem}.staff-feature{display:grid;grid-template-columns:78px 1fr;column-gap:.7rem;padding:.75rem;border-radius:16px}.feature-art{height:76px;grid-row:1/4;margin:0}.feature-art i{font-size:1.65rem}.staff-feature p{margin:.2rem 0 .4rem}.staff-panel{border-radius:16px;padding:.75rem}.leave-card{grid-template-columns:1fr auto}.leave-card>div:nth-child(2){grid-column:1/2}.leave-card .status{grid-column:2/3;grid-row:1}}
</style>
    <link rel="stylesheet" href="mems-modern.css">
</head>
<body><div class="app-container"><?php include 'sidebar.php'; ?><main class="main-content">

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
<div class="staff-shell">
<section class="staff-hero"><h1>Welcome back, <?php echo htmlspecialchars($user['fullname']); ?> 👋</h1><p>Your leave, claims and company updates in one place.</p></section>
<section class="staff-kpis">
<article class="staff-kpi"><i class="fas fa-calendar-days a"></i><strong><?php echo htmlspecialchars($user['leave_balance']); ?></strong><span>Leave Balance</span></article>
<article class="staff-kpi"><i class="fas fa-hourglass-half b"></i><strong><?php echo (int)$pendingLeaves; ?></strong><span>Pending Requests</span></article>
<article class="staff-kpi"><i class="fas fa-calendar-check c"></i><strong><?php echo htmlspecialchars($leavesTaken); ?></strong><span>Days Taken in <?php echo $year; ?></span></article>
<article class="staff-kpi"><i class="fas fa-bullhorn d"></i><strong><?php echo (int)$unreadMemos; ?></strong><span>Unread Memos</span></article>
</section>
<section class="staff-features">
<a class="staff-feature" href="leave_apply.php"><div class="feature-art f1"><i class="fas fa-calendar-plus"></i></div><h3>Apply Leave</h3><p>Submit a new leave request and follow your approval status.</p><span>Start application →</span></a>
<a class="staff-feature" href="claims.php"><div class="feature-art f2"><i class="fas fa-file-medical"></i></div><h3>MC & Claims</h3><p>Submit your medical certificate claim and track its progress.</p><span>Open claims →</span></a>
<a class="staff-feature" href="memos.php"><div class="feature-art f3"><i class="fas fa-bullhorn"></i></div><h3>Company Memos</h3><p>Read the latest announcements shared by Admin/HR.</p><span>Read memos →</span></a>
</section>
<section class="staff-bottom"><div class="staff-panel"><h2>Recent Leave Applications</h2><div class="leave-list">
<?php if(!$recentLeaves): ?><div style="font-size:.65rem;color:#8b9aaa;padding:.8rem 0">No leave applications yet.</div><?php endif; ?>
<?php foreach($recentLeaves as $leave): ?><div class="leave-card"><div><span>Leave Type</span><strong><?php echo htmlspecialchars(str_replace('_',' ',ucfirst($leave['leave_type']))); ?></strong></div><div><span>Dates</span><strong><?php echo formatDate($leave['start_date']); ?><?php if($leave['end_date']!==$leave['start_date']): ?> – <?php echo formatDate($leave['end_date']); ?><?php endif; ?></strong></div><span class="status <?php echo htmlspecialchars($leave['status']); ?>"><?php echo htmlspecialchars(ucfirst($leave['status'])); ?></span></div><?php endforeach; ?>
</div></div><aside class="staff-panel"><h2>Quick Overview</h2><div class="info-box"><div class="info-ico"><i class="fas fa-id-badge"></i></div><div><strong><?php echo htmlspecialchars($user['employee_id']); ?></strong><small>Employee ID</small></div></div><div class="info-box"><div class="info-ico"><i class="fas fa-calendar"></i></div><div><strong>Leave Calendar</strong><small>View approved leave dates</small></div><b><a href="leave_calendar.php" style="color:inherit;text-decoration:none">→</a></b></div><div class="info-box"><div class="info-ico"><i class="fas fa-history"></i></div><div><strong>Leave History</strong><small>Track all your applications</small></div><b><a href="leave_history.php" style="color:inherit;text-decoration:none">→</a></b></div></aside></section>
</div></main></div></body></html>