<?php
require_once 'config.php';
require_once 'notify_lib.php';
require_once 'helpers.php';
require_once 'roles.php';
require_once 'leave_lib.php';

requireLogin();

$user = getCurrentUser();
$conn = getDBConnection();

$year  = isset($_GET['year']) ? (int)$_GET['year'] : (int)date('Y');
$month = isset($_GET['month']) ? (int)$_GET['month'] : (int)date('n');

if ($month < 1 || $month > 12 || $year < 2020 || $year > 2100) {
    $year = (int)date('Y');
    $month = (int)date('n');
}

$firstDay = sprintf('%04d-%02d-01', $year, $month);
$lastDay  = date('Y-m-t', strtotime($firstDay));

$prev = strtotime('-1 month', strtotime($firstDay));
$next = strtotime('+1 month', strtotime($firstDay));

$role = $user['role'] ?? 'staff';
$scopeLabel = 'My Approved Leave';

$where = ["la.status = 'approved'", "la.start_date <= ?", "la.end_date >= ?"];
$types = 'ss';
$params = [$lastDay, $firstDay];

if ($role === 'staff') {
    $where[] = 'la.user_id = ?';
    $types .= 'i';
    $params[] = (int)$user['id'];
    $scopeLabel = 'My Approved Leave';
} elseif ($role === 'hod') {
    $ids = managedDepartmentIds($conn);
    if (!$ids) {
        $where[] = '1 = 0';
    } else {
        $where[] = 'u.department_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')';
        $types .= str_repeat('i', count($ids));
        foreach ($ids as $id) $params[] = (int)$id;
    }
    $scopeLabel = 'Department Approved Leave';
} else {
    // Manager, Admin/HR and Director use the current MEMS organisation-wide visibility model.
    $scopeLabel = 'Organisation Approved Leave';
}

$sql = "SELECT la.id, la.user_id, la.leave_type, la.start_date, la.end_date,
               la.total_days, u.fullname, u.employee_id, d.name AS department_name
          FROM leave_applications la
          JOIN users u ON u.id = la.user_id
     LEFT JOIN departments d ON d.id = u.department_id
         WHERE " . implode(' AND ', $where) . "
      ORDER BY la.start_date, u.fullname";

$stmt = $conn->prepare($sql);
$stmt->bind_param($types, ...$params);
$stmt->execute();
$leaves = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();

$holidays = [];
try {
    $holidays = publicHolidaysBetween($conn, $firstDay, $lastDay);
} catch (Throwable $e) {
    // Calendar still works if an older MEMS database does not have public_holidays yet.
    $holidays = [];
}
$conn->close();

$typeMeta = [
    'annual'              => ['Annual Leave', 'AL', 'annual'],
    'sick'                => ['Sick Leave', 'SL', 'sick'],
    'medical_certificate' => ['Medical Leave', 'MC', 'medical'],
    'emergency'           => ['Emergency Leave', 'EL', 'emergency'],
    'unpaid'              => ['Unpaid Leave', 'UL', 'unpaid'],
];

$eventsByDate = [];
foreach ($leaves as $leave) {
    $start = max(strtotime($leave['start_date']), strtotime($firstDay));
    $end   = min(strtotime($leave['end_date']), strtotime($lastDay));
    for ($d = $start; $d <= $end; $d = strtotime('+1 day', $d)) {
        $key = date('Y-m-d', $d);
        $eventsByDate[$key][] = $leave;
    }
}

$firstWeekday = (int)date('w', strtotime($firstDay)); // 0 Sun
$daysInMonth = (int)date('t', strtotime($firstDay));
$today = date('Y-m-d');

function calInitials($name) {
    $parts = preg_split('/\s+/', trim($name));
    $s = '';
    foreach (array_slice($parts, 0, 2) as $p) if ($p !== '') $s .= strtoupper(substr($p,0,1));
    return $s ?: 'U';
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Leave Calendar - MEMS</title>
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0-beta3/css/all.min.css">
<link rel="stylesheet" href="style.css">
<style>
.calendar-shell{max-width:1500px;margin:0 auto}
.calendar-heading{display:flex;justify-content:space-between;align-items:flex-end;gap:1rem;margin-bottom:1rem}
.calendar-heading h1{margin:0;color:#202636;font-size:1.45rem}
.calendar-heading p{margin:.25rem 0 0;color:#8d95a5;font-size:.78rem}
.scope-pill{background:#fff;border:1px solid #e5e8ef;border-radius:999px;padding:.55rem .8rem;font-size:.68rem;color:#60687a;font-weight:750}
.calendar-card{background:#fff;border:1px solid #e6e9ef;border-radius:18px;overflow:hidden;box-shadow:0 8px 26px rgba(30,37,65,.035)}
.calendar-toolbar{padding:1rem 1.05rem;display:flex;align-items:center;justify-content:space-between;gap:1rem;border-bottom:1px solid #edf0f4}
.month-nav{display:flex;align-items:center;gap:.7rem}
.month-nav h2{margin:0;min-width:150px;text-align:center;font-size:1rem;color:#252b39}
.nav-btn{width:34px;height:34px;display:grid;place-items:center;border:1px solid #e2e5ec;border-radius:9px;color:#626a7b;text-decoration:none;background:#fff}
.nav-btn:hover{border-color:#cbc5ff;color:#6555d9}
.today-btn{padding:.48rem .7rem;border-radius:9px;background:#f1efff;color:#6555d9;text-decoration:none;font-size:.66rem;font-weight:800}
.legend{display:flex;flex-wrap:wrap;gap:.65rem 1rem;justify-content:flex-end}
.legend span{font-size:.62rem;color:#656d7d;display:flex;align-items:center;gap:.35rem}
.legend i{width:9px;height:9px;border-radius:50%;display:inline-block}
.l-annual{background:#7f9ff1}.l-sick{background:#f0bd62}.l-medical{background:#69c2c5}.l-emergency{background:#f28c91}.l-unpaid{background:#aa91ed}.l-holiday{background:#e995ce}

.weekdays,.calendar-grid{display:grid;grid-template-columns:repeat(7,minmax(0,1fr))}
.weekdays div{padding:.7rem;text-align:center;font-size:.64rem;font-weight:850;color:#555d6d;border-right:1px solid #edf0f4}
.weekdays div:last-child{border-right:0}
.day{min-height:145px;border-top:1px solid #edf0f4;border-right:1px solid #edf0f4;padding:.48rem;position:relative;background:#fff;overflow:hidden}
.day:nth-child(7n){border-right:0}.day.muted{background:#fafbfc}.day.today{box-shadow:inset 0 0 0 2px #6b5add}
.day-number{font-size:.68rem;color:#343a48;margin-bottom:.42rem;display:flex;align-items:center;justify-content:space-between}
.day-number .today-dot{background:#6b5add;color:#fff;border-radius:999px;padding:.18rem .38rem;font-size:.56rem}
.holiday{background:#fff0fa;color:#a34d83;border-radius:6px;padding:.28rem .35rem;font-size:.56rem;margin-bottom:.28rem;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.event{display:block;text-decoration:none;border-radius:5px;padding:.3rem .36rem;margin-bottom:.24rem;font-size:.57rem;color:#252b37;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;cursor:pointer;border-left:3px solid transparent}
.event.annual{background:#e9efff;border-color:#7697ec}.event.sick{background:#fff3d9;border-color:#eeb453}.event.medical{background:#e4f7f7;border-color:#58b8bc}.event.emergency{background:#ffebec;border-color:#ee7c82}.event.unpaid{background:#f0ebff;border-color:#9d82e9}
.more{font-size:.57rem;color:#6555d9;font-weight:800;padding:.2rem .1rem;cursor:pointer}
.empty-month{padding:1.5rem;text-align:center;color:#9aa1af;font-size:.72rem}
.calendar-note{padding:.7rem 1rem;background:#fafbfe;border-top:1px solid #edf0f4;color:#8d94a4;font-size:.61rem}

/* detail modal */
.modal-backdrop{position:fixed;inset:0;background:rgba(21,25,36,.42);display:none;align-items:center;justify-content:center;padding:1rem;z-index:9999}
.modal-backdrop.open{display:flex}.modal{width:min(430px,100%);background:#fff;border-radius:17px;padding:1.05rem;box-shadow:0 25px 70px rgba(0,0,0,.2)}
.modal-head{display:flex;justify-content:space-between;align-items:center;margin-bottom:.9rem}.modal-head h3{margin:0;font-size:.95rem;color:#252b39}
.modal-close{border:0;background:#f2f3f6;width:31px;height:31px;border-radius:50%;cursor:pointer;color:#656c7c}
.detail-person{display:flex;align-items:center;gap:.65rem;padding:.75rem;background:#faf9ff;border:1px solid #ece9ff;border-radius:12px;margin-bottom:.75rem}
.detail-avatar{width:40px;height:40px;border-radius:50%;display:grid;place-items:center;background:#ebe7ff;color:#6555d9;font-weight:850;font-size:.7rem}
.detail-person strong{display:block;font-size:.78rem;color:#2f3544}.detail-person small{font-size:.61rem;color:#939aaa}
.detail-grid{display:grid;grid-template-columns:1fr 1fr;gap:.55rem}.detail-box{border:1px solid #eceef3;border-radius:10px;padding:.65rem}
.detail-box span{display:block;color:#9aa1b0;font-size:.55rem;margin-bottom:.15rem}.detail-box strong{font-size:.68rem;color:#3c4352}
@media(max-width:1000px){.calendar-toolbar{align-items:flex-start;flex-direction:column}.legend{justify-content:flex-start}.day{min-height:125px}}
@media(max-width:720px){.calendar-card{overflow:auto}.weekdays,.calendar-grid{min-width:850px}.calendar-heading{align-items:flex-start;flex-direction:column}}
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

<div class="calendar-shell">
    <header class="calendar-heading">
        <div>
            <h1>Leave Calendar</h1>
            <p>View approved leave and plan around employee availability.</p>
        </div>
        <div class="scope-pill"><i class="fas fa-eye"></i> <?php echo htmlspecialchars($scopeLabel); ?></div>
    </header>

    <section class="calendar-card">
        <div class="calendar-toolbar">
            <div class="month-nav">
                <a class="nav-btn" href="?year=<?php echo date('Y',$prev); ?>&month=<?php echo date('n',$prev); ?>"><i class="fas fa-chevron-left"></i></a>
                <h2><?php echo date('F Y', strtotime($firstDay)); ?></h2>
                <a class="nav-btn" href="?year=<?php echo date('Y',$next); ?>&month=<?php echo date('n',$next); ?>"><i class="fas fa-chevron-right"></i></a>
                <a class="today-btn" href="leave_calendar.php">Today</a>
            </div>
            <div class="legend">
                <span><i class="l-annual"></i> Annual</span>
                <span><i class="l-sick"></i> Sick</span>
                <span><i class="l-medical"></i> Medical / MC</span>
                <span><i class="l-emergency"></i> Emergency</span>
                <span><i class="l-unpaid"></i> Unpaid</span>
                <span><i class="l-holiday"></i> Public Holiday</span>
            </div>
        </div>

        <div class="weekdays">
            <div>SUN</div><div>MON</div><div>TUE</div><div>WED</div><div>THU</div><div>FRI</div><div>SAT</div>
        </div>

        <div class="calendar-grid">
        <?php
        for ($i=0; $i<$firstWeekday; $i++) echo '<div class="day muted"></div>';

        for ($day=1; $day<=$daysInMonth; $day++):
            $date = sprintf('%04d-%02d-%02d',$year,$month,$day);
            $events = $eventsByDate[$date] ?? [];
            $visible = array_slice($events,0,3);
            $more = max(0,count($events)-3);
        ?>
            <div class="day <?php echo $date===$today ? 'today' : ''; ?>">
                <div class="day-number">
                    <span><?php echo $day; ?></span>
                    <?php if ($date===$today): ?><span class="today-dot">Today</span><?php endif; ?>
                </div>

                <?php if (isset($holidays[$date])): ?>
                    <div class="holiday" title="<?php echo htmlspecialchars($holidays[$date]); ?>"><i class="fas fa-star"></i> <?php echo htmlspecialchars($holidays[$date]); ?></div>
                <?php endif; ?>

                <?php foreach($visible as $ev):
                    $meta = $typeMeta[$ev['leave_type']] ?? [ucfirst($ev['leave_type']),'LV','annual'];
                    $displayName = $role === 'staff' ? 'You' : $ev['fullname'];
                    $payload = htmlspecialchars(json_encode([
                        'name'=>$displayName,
                        'employee_id'=>$ev['employee_id'],
                        'department'=>$ev['department_name'] ?: 'No Department',
                        'type'=>$meta[0],
                        'code'=>$meta[1],
                        'start'=>date('d M Y',strtotime($ev['start_date'])),
                        'end'=>date('d M Y',strtotime($ev['end_date'])),
                        'days'=>(string)$ev['total_days'],
                        'initials'=>calInitials($ev['fullname'])
                    ]), ENT_QUOTES, 'UTF-8');
                ?>
                    <a class="event <?php echo $meta[2]; ?>" data-leave="<?php echo $payload; ?>">
                        • <?php echo htmlspecialchars($displayName); ?> / <?php echo $meta[1]; ?>
                    </a>
                <?php endforeach; ?>

                <?php if ($more>0): ?>
                    <div class="more" data-date="<?php echo $date; ?>">+<?php echo $more; ?> more</div>
                <?php endif; ?>
            </div>
        <?php endfor;

        $used = $firstWeekday + $daysInMonth;
        $tail = (7 - ($used % 7)) % 7;
        for ($i=0; $i<$tail; $i++) echo '<div class="day muted"></div>';
        ?>
        </div>

        <div class="calendar-note">
            <i class="fas fa-circle-info"></i>
            Only approved leave is shown. Click a leave entry to view its details.
            <?php if ($role === 'staff'): ?> Other employees' leave is hidden from staff accounts.<?php endif; ?>
        </div>
    </section>
</div>
</main>
</div>

<div class="modal-backdrop" id="leaveModal">
    <div class="modal">
        <div class="modal-head"><h3>Leave Details</h3><button class="modal-close" type="button" id="closeModal"><i class="fas fa-times"></i></button></div>
        <div class="detail-person">
            <div class="detail-avatar" id="mInitials">U</div>
            <div><strong id="mName">Employee</strong><small id="mEmployee"></small></div>
        </div>
        <div class="detail-grid">
            <div class="detail-box"><span>Leave Type</span><strong id="mType"></strong></div>
            <div class="detail-box"><span>Department</span><strong id="mDepartment"></strong></div>
            <div class="detail-box"><span>Start Date</span><strong id="mStart"></strong></div>
            <div class="detail-box"><span>End Date</span><strong id="mEnd"></strong></div>
            <div class="detail-box"><span>Total Days</span><strong id="mDays"></strong></div>
            <div class="detail-box"><span>Status</span><strong>Approved</strong></div>
        </div>
    </div>
</div>

<script>
const modal = document.getElementById('leaveModal');
document.querySelectorAll('[data-leave]').forEach(el => {
    el.addEventListener('click', () => {
        const d = JSON.parse(el.dataset.leave);
        document.getElementById('mInitials').textContent = d.initials;
        document.getElementById('mName').textContent = d.name;
        document.getElementById('mEmployee').textContent = d.employee_id || '';
        document.getElementById('mType').textContent = d.type;
        document.getElementById('mDepartment').textContent = d.department;
        document.getElementById('mStart').textContent = d.start;
        document.getElementById('mEnd').textContent = d.end;
        document.getElementById('mDays').textContent = d.days;
        modal.classList.add('open');
    });
});
document.getElementById('closeModal').onclick = () => modal.classList.remove('open');
modal.addEventListener('click', e => { if(e.target === modal) modal.classList.remove('open'); });
document.addEventListener('keydown', e => { if(e.key === 'Escape') modal.classList.remove('open'); });
</script>
</body>
</html>
