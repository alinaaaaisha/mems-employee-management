<?php
// search.php - System-wide search
require_once 'config.php';
require_once 'helpers.php';
require_once 'roles.php';
require_once 'leave_lib.php';
require_once 'claims_lib.php';

requireLogin();

$user = getCurrentUser();
$conn = getDBConnection();

$q = trim($_GET['q'] ?? '');

/**
 * Split the query into keywords and build an AND condition per column set.
 *
 * A single LIKE '%whole phrase%' only matched when the words appeared
 * together in that exact order, so "aisyah annual" found nothing even
 * though both words were present in the same record. Each keyword is now
 * matched separately and ALL of them must appear somewhere in the given
 * columns - which is what people expect a search box to do.
 *
 * @return array [sql, types, params]
 */
function keywordClause(array $columns, $query)
{
    $words = preg_split('/\s+/', trim($query), -1, PREG_SPLIT_NO_EMPTY);
    if (empty($words)) {
        return ['1 = 1', '', []];
    }

    $groups = [];
    $types  = '';
    $params = [];

    foreach ($words as $w) {
        $ors = [];
        foreach ($columns as $col) {
            $ors[]    = $col . ' LIKE ?';
            $types   .= 's';
            $params[] = '%' . $w . '%';
        }
        $groups[] = '(' . implode(' OR ', $ors) . ')';
    }

    // AND between words, OR between columns: every word must appear,
    // but each may appear in a different column.
    return ['(' . implode(' AND ', $groups) . ')', $types, $params];
}

$like = '%' . $q . '%';   // still used by the single-column memo lookup

$results = [
    'pages'       => [],
    'employees'   => [],
    'leave'       => [],
    'claims'      => [],
    'memos'       => [],
    'departments' => [],
];
$total = 0;

// =====================================================================
// Page shortcuts
//
// Only pages the current role can actually open are offered. Listing a
// page someone cannot enter is worse than not listing it.
// =====================================================================
$pages = [
    ['dashboard.php',           'Dashboard',          'fa-home',              true],
    ['leave_apply.php',         'Apply Leave',        'fa-calendar-plus',     true],
    ['leave_history.php',       'Leave History',      'fa-clock-rotate-left', true],
    ['claims.php',              'My Claims',          'fa-receipt',           true],
    ['memos.php',               'Memos',              'fa-envelope',          true],
    ['profile.php',             'My Profile',         'fa-user',              true],
    ['manage_leaves.php',       'Manage Leaves',      'fa-tasks',             canApproveLeave()],
    ['manage_claims.php',       'Manage Claims',      'fa-money-check-dollar',canManageClaims()],
    ['manage_memos.php',        'Manage Memos',       'fa-edit',              canPostMemos()],
    ['manage_users.php',        'Manage Users',       'fa-users',             canViewUsers()],
    ['manage_departments.php',  'Manage Departments', 'fa-sitemap',           canManageDepartments()],
];

if ($q !== '') {
    foreach ($pages as [$href, $label, $icon, $allowed]) {
        $words = preg_split('/\s+/', $q, -1, PREG_SPLIT_NO_EMPTY);
        $hit = false;
        foreach ($words as $w) { if (stripos($label, $w) !== false) { $hit = true; break; } }
        if ($allowed && $hit) {
            $results['pages'][] = ['href' => $href, 'label' => $label, 'icon' => $icon];
        }
    }

    // =================================================================
    // Employees
    //
    // Staff cannot browse the directory, so they get no results here.
    // A HOD sees only their own department. This mirrors Manage Users
    // exactly - search must not become a way around access control.
    // =================================================================
    if (canViewUsers()) {
        list($kwSql, $kwTypes, $kwParams) = keywordClause(
            ['u.fullname', 'u.email', 'u.employee_id', 'u.position', 'd.name'], $q);
        $where  = [$kwSql];
        $types  = $kwTypes;
        $params = $kwParams;

        list($sc, $st, $sp) = departmentScopeClause($conn, 'u.department_id');
        if ($sc !== '') {
            $where[] = $sc;
            $types  .= $st;
            foreach ($sp as $x) { $params[] = $x; }
        }

        $stmt = $conn->prepare(
            "SELECT u.id, u.employee_id, u.fullname, u.email, u.role, u.position,
                    d.name AS department
               FROM users u
          LEFT JOIN departments d ON u.department_id = d.id
              WHERE " . implode(' AND ', $where) . "
           ORDER BY u.fullname LIMIT 12"
        );
        $stmt->bind_param($types, ...$params);
        $stmt->execute();
        $results['employees'] = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
    }

    // =================================================================
    // Leave applications
    //
    // Staff see only their own. Approvers see what their role allows.
    // =================================================================
    list($kwSql, $kwTypes, $kwParams) = keywordClause(
        ['la.reason', 'lt.name', 'la.other_type', 'u.fullname', 'u.employee_id', 'la.status'], $q);
    $where  = [$kwSql];
    $types  = $kwTypes;
    $params = $kwParams;

    if (!canApproveLeave()) {
        $where[]  = 'la.user_id = ?';
        $types   .= 'i';
        $params[] = $user['id'];
    } else {
        list($sc, $st, $sp) = departmentScopeClause($conn, 'u.department_id');
        if ($sc !== '') {
            $where[] = '(' . $sc . ' OR la.user_id = ?)';
            $types  .= $st . 'i';
            foreach ($sp as $x) { $params[] = $x; }
            $params[] = $user['id'];
        }
    }

    $stmt = $conn->prepare(
        "SELECT la.id, la.start_date, la.end_date, la.total_days, la.status,
                la.reason, la.other_type, la.day_portion,
                lt.name AS type_name, u.fullname AS emp_name
           FROM leave_applications la
           JOIN users u ON la.user_id = u.id
      LEFT JOIN leave_types lt ON la.leave_type_id = lt.id
          WHERE " . implode(' AND ', $where) . "
       ORDER BY la.created_at DESC LIMIT 12"
    );
    $stmt->bind_param($types, ...$params);
    $stmt->execute();
    $results['leave'] = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    // =================================================================
    // Claims
    //
    // Your document restricts claim visibility to the employee and
    // Admin/HR, so this follows exactly that - no departmental view.
    // =================================================================
    list($kwSql, $kwTypes, $kwParams) = keywordClause(
        ['c.title', 'c.description', 'u.fullname', 'u.employee_id', 'c.status'], $q);
    $where  = [$kwSql];
    $types  = $kwTypes;
    $params = $kwParams;

    if (isDirector()) {
        $where[] = "u.role IN ('admin','director')";
    } elseif (!isAdmin()) {
        $where[]  = 'c.user_id = ?';
        $types   .= 'i';
        $params[] = $user['id'];
    }

    $stmt = $conn->prepare(
        "SELECT c.id, c.title, c.amount, c.status, c.payment_status,
                c.claim_date, u.fullname AS emp_name
           FROM claims c
           JOIN users u ON c.user_id = u.id
          WHERE " . implode(' AND ', $where) . "
       ORDER BY c.created_at DESC LIMIT 12"
    );
    $stmt->bind_param($types, ...$params);
    $stmt->execute();
    $results['claims'] = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    // =================================================================
    // Memos - only those addressed to this user
    // =================================================================
    $deptId = $user['department_id'] ?? null;
    list($kwMemo, $kwMemoTypes, $kwMemoParams) = keywordClause(['m.title', 'm.content', 'a.fullname'], $q);
    $stmt = $conn->prepare(
        "SELECT m.id, m.title, m.content, m.priority, m.created_at,
                a.fullname AS author
           FROM memos m
           JOIN users a ON m.created_by = a.id
          WHERE {$kwMemo}
            AND (m.target_role = 'all' OR m.target_role = ?)
            AND (m.target_department_id IS NULL OR m.target_department_id = ?)
       ORDER BY m.created_at DESC LIMIT 12"
    );
    $memoTypes  = $kwMemoTypes . 'si';
    $memoParams = $kwMemoParams;
    $memoParams[] = $user['role'];
    $memoParams[] = $deptId;
    $stmt->bind_param($memoTypes, ...$memoParams);
    $stmt->execute();
    $results['memos'] = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    // =================================================================
    // Departments
    // =================================================================
    if (canViewUsers()) {
        list($kwDept, $kwDeptTypes, $kwDeptParams) = keywordClause(['d.name', 'd.division', 'm.fullname'], $q);
        $stmt = $conn->prepare(
            "SELECT d.id, d.name, d.division, m.fullname AS head,
                    (SELECT COUNT(*) FROM users u WHERE u.department_id = d.id) AS staff_count
               FROM departments d
          LEFT JOIN users m ON d.manager_id = m.id
              WHERE {$kwDept}
           ORDER BY d.name LIMIT 12"
        );
        $stmt->bind_param($kwDeptTypes, ...$kwDeptParams);
        $stmt->execute();
        $results['departments'] = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
    }

    foreach ($results as $set) {
        $total += count($set);
    }
}

$conn->close();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Search - MEMS</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0-beta3/css/all.min.css">
    <link rel="stylesheet" href="style.css">
    <link rel="stylesheet" href="admin.css">
    <style>
    .search-hero { margin-bottom: 1.5rem; }
    .search-hero form { display: flex; gap: 0.6rem; }
    .search-hero input[type="search"] {
        flex: 1;
        padding: 0.85rem 1.1rem;
        border: 1px solid var(--line);
        border-radius: 10px;
        font-size: 1rem;
        font-family: inherit;
    }
    .search-hero input[type="search"]:focus {
        outline: none;
        border-color: var(--rail);
        box-shadow: 0 0 0 3px rgba(47,107,255,.12);
    }
    .res-group { margin-bottom: 1.75rem; }
    .res-head {
        display: flex; align-items: center; gap: 0.5rem;
        font-size: 0.75rem; font-weight: 700; letter-spacing: .05em;
        text-transform: uppercase; color: var(--muted); margin-bottom: 0.6rem;
    }
    .res-count {
        background: var(--line); color: var(--muted); border-radius: 999px;
        padding: 0.1rem 0.5rem; font-size: 0.7rem;
    }
    .res-list { list-style: none; margin: 0; padding: 0;
        border: 1px solid var(--line); border-radius: 12px; overflow: hidden; background: #fff; }
    .res-list li { border-bottom: 1px solid var(--line-soft); }
    .res-list li:last-child { border-bottom: none; }
    .res-list a, .res-item {
        display: flex; align-items: flex-start; gap: 0.8rem;
        padding: 0.8rem 1rem; text-decoration: none; color: inherit;
    }
    .res-list a:hover { background: var(--surface-alt); }
    .res-ico {
        width: 30px; height: 30px; border-radius: 8px; flex-shrink: 0;
        display: flex; align-items: center; justify-content: center;
        background: var(--info-soft); color: var(--rail-dark); font-size: 0.8rem;
    }
    .res-body { flex: 1; min-width: 0; }
    .res-title { font-weight: 600; color: var(--ink); font-size: 0.92rem; }
    .res-meta  { font-size: 0.78rem; color: var(--muted); margin-top: 0.15rem; }
    mark { background: var(--warn-soft); color: inherit; padding: 0 2px; border-radius: 2px; }
    </style>
    <link rel="stylesheet" href="mems-modern.css">
</head>
<body>
<div class="app-container">
    <?php include 'sidebar.php'; ?>

    <main class="main-content">
        <header class="top-bar">
            <div class="top-bar-left">
                <h1>Search</h1>
                <span class="greeting">
                    <?php echo $q === '' ? 'Find anything in the system'
                        : $total . ' result(s) for "' . esc($q) . '"'; ?>
                </span>
            </div>
            <div class="top-bar-right">
                <span class="employee-id"><i class="fas fa-id-badge"></i> <?php echo esc($user['employee_id']); ?></span>
            </div>
        </header>

        <div class="content-wrapper">
            <div class="search-hero">
                <form method="GET" action="search.php">
                    <input type="search" name="q" autofocus
                           placeholder="Search employees, leave, claims, memos, departments..."
                           value="<?php echo esc($q); ?>">
                    <button type="submit" class="btn btn-primary" style="width:auto;">
                        <i class="fas fa-magnifying-glass"></i> Search
                    </button>
                </form>
            </div>

            <?php if ($q === ''): ?>
                <div class="empty-state">
                    <i class="fas fa-magnifying-glass"></i>
                    <p>Type a name, employee ID, leave reason, claim title or memo subject.</p>
                    <p class="muted">You will only see records you are permitted to view.</p>
                </div>

            <?php elseif ($total === 0): ?>
                <div class="empty-state">
                    <i class="fas fa-circle-question"></i>
                    <p>Nothing found for "<?php echo esc($q); ?>".</p>
                    <p class="muted">Try a shorter term, or check the spelling.</p>
                </div>

            <?php else: ?>

                <?php if ($results['pages']): ?>
                <div class="res-group">
                    <div class="res-head"><i class="fas fa-compass"></i> Go to
                        <span class="res-count"><?php echo count($results['pages']); ?></span></div>
                    <ul class="res-list">
                        <?php foreach ($results['pages'] as $p): ?>
                            <li><a href="<?php echo esc($p['href']); ?>">
                                <span class="res-ico"><i class="fas <?php echo esc($p['icon']); ?>"></i></span>
                                <span class="res-body"><span class="res-title"><?php echo esc($p['label']); ?></span>
                                    <span class="res-meta">Open page</span></span>
                            </a></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
                <?php endif; ?>

                <?php if ($results['employees']): ?>
                <div class="res-group">
                    <div class="res-head"><i class="fas fa-users"></i> Employees
                        <span class="res-count"><?php echo count($results['employees']); ?></span></div>
                    <ul class="res-list">
                        <?php foreach ($results['employees'] as $e): ?>
                            <li><a href="manage_users.php?edit=<?php echo (int) $e['id']; ?>">
                                <span class="res-ico"><i class="fas fa-user"></i></span>
                                <span class="res-body">
                                    <span class="res-title"><?php echo esc($e['fullname']); ?></span>
                                    <span class="res-meta">
                                        <?php echo esc($e['employee_id']); ?>
                                        &middot; <?php echo esc(roleLabel($e['role'])); ?>
                                        <?php if ($e['department']): ?>&middot; <?php echo esc($e['department']); ?><?php endif; ?>
                                        <?php if ($e['position']): ?>&middot; <?php echo esc($e['position']); ?><?php endif; ?>
                                    </span>
                                </span>
                            </a></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
                <?php endif; ?>

                <?php if ($results['leave']): ?>
                <div class="res-group">
                    <div class="res-head"><i class="fas fa-calendar-days"></i> Leave applications
                        <span class="res-count"><?php echo count($results['leave']); ?></span></div>
                    <ul class="res-list">
                        <?php foreach ($results['leave'] as $l): ?>
                            <li><a href="<?php echo canApproveLeave() ? 'manage_leaves.php' : 'leave_history.php'; ?>">
                                <span class="res-ico"><i class="fas fa-calendar-day"></i></span>
                                <span class="res-body">
                                    <span class="res-title">
                                        <?php echo esc($l['type_name'] ?? 'Leave'); ?>
                                        &mdash; <?php echo esc($l['emp_name']); ?>
                                    </span>
                                    <span class="res-meta">
                                        <?php echo formatDate($l['start_date']); ?>
                                        to <?php echo formatDate($l['end_date']); ?>
                                        &middot; <?php echo formatDays($l['total_days']); ?> day(s)
                                        &middot; <?php echo esc(ucfirst($l['status'])); ?>
                                        <?php if ($l['reason']): ?>
                                            &middot; <?php echo esc(truncate($l['reason'], 50)); ?>
                                        <?php endif; ?>
                                    </span>
                                </span>
                            </a></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
                <?php endif; ?>

                <?php if ($results['claims']): ?>
                <div class="res-group">
                    <div class="res-head"><i class="fas fa-receipt"></i> Claims
                        <span class="res-count"><?php echo count($results['claims']); ?></span></div>
                    <ul class="res-list">
                        <?php foreach ($results['claims'] as $c): ?>
                            <li><a href="<?php echo canManageClaims() ? 'manage_claims.php' : 'claims.php'; ?>">
                                <span class="res-ico"><i class="fas fa-file-invoice-dollar"></i></span>
                                <span class="res-body">
                                    <span class="res-title"><?php echo esc($c['title']); ?></span>
                                    <span class="res-meta">
                                        <?php echo esc($c['emp_name']); ?>
                                        &middot; <?php echo money($c['amount']); ?>
                                        &middot; <?php echo esc(ucfirst($c['status'])); ?>
                                        &middot; <?php echo formatDate($c['claim_date']); ?>
                                    </span>
                                </span>
                            </a></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
                <?php endif; ?>

                <?php if ($results['memos']): ?>
                <div class="res-group">
                    <div class="res-head"><i class="fas fa-envelope-open-text"></i> Memos
                        <span class="res-count"><?php echo count($results['memos']); ?></span></div>
                    <ul class="res-list">
                        <?php foreach ($results['memos'] as $m): ?>
                            <li><a href="memos.php">
                                <span class="res-ico"><i class="fas fa-envelope"></i></span>
                                <span class="res-body">
                                    <span class="res-title"><?php echo esc($m['title']); ?></span>
                                    <span class="res-meta">
                                        <?php echo esc($m['author']); ?>
                                        &middot; <?php echo formatDate($m['created_at']); ?>
                                        &middot; <?php echo esc(truncate($m['content'], 60)); ?>
                                    </span>
                                </span>
                            </a></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
                <?php endif; ?>

                <?php if ($results['departments']): ?>
                <div class="res-group">
                    <div class="res-head"><i class="fas fa-sitemap"></i> Departments
                        <span class="res-count"><?php echo count($results['departments']); ?></span></div>
                    <ul class="res-list">
                        <?php foreach ($results['departments'] as $d): ?>
                            <li><a href="<?php echo canManageDepartments()
                                ? 'manage_departments.php?edit=' . (int) $d['id'] : 'manage_users.php'; ?>">
                                <span class="res-ico"><i class="fas fa-building"></i></span>
                                <span class="res-body">
                                    <span class="res-title"><?php echo esc($d['name']); ?></span>
                                    <span class="res-meta">
                                        <?php echo esc($d['division']); ?>
                                        &middot; head: <?php echo esc($d['head'] ?: 'not assigned'); ?>
                                        &middot; <?php echo (int) $d['staff_count']; ?> employee(s)
                                    </span>
                                </span>
                            </a></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
                <?php endif; ?>

            <?php endif; ?>
        </div>
    </main>
</div>
</body>
</html>
