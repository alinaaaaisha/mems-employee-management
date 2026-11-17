<?php
// manage_memos.php - Admin: publish and manage memos
require_once 'config.php';
require_once 'notify_lib.php';
require_once 'helpers.php';
require_once 'roles.php';
require_once 'mailer.php';

requireMemoPoster();

$admin = getCurrentUser();
$conn  = getDBConnection();

// =====================================================================
// Create / update / delete
// =====================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    if (!verifyCsrf()) {
        setFlash('error', 'Your session expired. Please try again.');
        redirect('manage_memos.php');
    }

    $action = $_POST['action'] ?? '';

    // ---------- delete ----------
    if ($action === 'delete') {
        $memo_id = (int) ($_POST['memo_id'] ?? 0);
        try {
            // memo_read_status rows are removed automatically (ON DELETE CASCADE)
            $stmt = $conn->prepare("DELETE FROM memos WHERE id = ?");
            $stmt->bind_param("i", $memo_id);
            $stmt->execute();
            $deleted = $stmt->affected_rows;
            $stmt->close();

            setFlash(
                $deleted ? 'success' : 'error',
                $deleted ? 'Memo deleted.' : 'Memo not found.'
            );
        } catch (Throwable $e) {
            setFlash('error', 'Could not delete memo: ' . $e->getMessage());
        }
        redirect('manage_memos.php');
    }

    // ---------- create / update ----------
    $memo_id     = (int) ($_POST['memo_id'] ?? 0);
    $title       = trim($_POST['title'] ?? '');
    $content     = trim($_POST['content'] ?? '');
    $target_role = $_POST['target_role'] ?? 'all';
    $priority    = $_POST['priority'] ?? 'normal';
    $target_dept = (int) ($_POST['target_department_id'] ?? 0) ?: null;

    // Expiry. A preset keeps this to one click and prevents typo'd dates
    // like 2062; 'custom' falls through to the date field.
    $expiryChoice = $_POST['expiry_choice'] ?? '1month';
    $expires_on   = null;
    switch ($expiryChoice) {
        case '1week':   $expires_on = date('Y-m-d', strtotime('+1 week'));   break;
        case '1month':  $expires_on = date('Y-m-d', strtotime('+1 month'));  break;
        case '3months': $expires_on = date('Y-m-d', strtotime('+3 months')); break;
        case 'never':   $expires_on = null; break;
        case 'custom':
            $custom = trim($_POST['expires_on'] ?? '');
            $expires_on = ($custom !== '' && strtotime($custom)) ? $custom : null;
            break;
    }



    if (!in_array($target_role, memoTargets(), true))   { $target_role = 'all'; }
    if (!in_array($priority, memoPriorities(), true))   { $priority = 'normal'; }

    if ($title === '' || $content === '') {
        setFlash('error', 'Title and content are both required.');
        redirect('manage_memos.php' . ($memo_id ? '?edit=' . $memo_id : ''));
    }

    try {
        if ($action === 'update' && $memo_id > 0) {
            $stmt = $conn->prepare(
                "UPDATE memos
                    SET title = ?, content = ?, target_role = ?, priority = ?,
                        target_department_id = ?, expires_on = ?
                  WHERE id = ?"
            );
            $stmt->bind_param("ssssisi", $title, $content, $target_role, $priority,
                              $target_dept, $expires_on, $memo_id);
            $stmt->execute();
            $stmt->close();
            setFlash('success', 'Memo updated.');
        } else {
            $stmt = $conn->prepare(
                "INSERT INTO memos (title, content, target_role, priority,
                                    target_department_id, expires_on, created_by)
                 VALUES (?, ?, ?, ?, ?, ?, ?)"
            );
            $stmt->bind_param("ssssisi", $title, $content, $target_role, $priority,
                              $target_dept, $expires_on, $admin['id']);
            $stmt->execute();
            $new_memo_id = $stmt->insert_id;
            $stmt->close();
            $published   = true;
        }
    } catch (Throwable $e) {
        setFlash('error', 'Could not save memo: ' . $e->getMessage());
    }

    // Email runs OUTSIDE the save block, and its own try/catch.
    //
    // Previously a mail failure was caught by the save handler and
    // reported as "Could not save memo" - which was false, the memo had
    // already been written. Two separate operations need two separate
    // outcomes, or the message lies about what happened.
    if (!empty($published)) {
        $mailNote = '';
        try {
            $mailResult = sendMemoNotifications($conn, [
                'id'                   => $new_memo_id,
                'title'                => $title,
                'content'              => $content,
                'priority'             => $priority,
                'target_role'          => $target_role,
                'target_department_id' => $target_dept,
            ], $admin['fullname'], $admin['id']);
            $mailNote = mailResultSummary($mailResult);
        } catch (Throwable $e) {
            $mailNote = 'The memo was published, but email notification failed: '
                      . $e->getMessage();
        }
        setFlash('success', 'Memo published. ' . esc($mailNote));
    }

    redirect('manage_memos.php');
}

// =====================================================================
// Memo being edited (if any)
// =====================================================================
$editing = null;
if (isset($_GET['edit'])) {
    $edit_id = (int) $_GET['edit'];
    $stmt = $conn->prepare("SELECT * FROM memos WHERE id = ?");
    $stmt->bind_param("i", $edit_id);
    $stmt->execute();
    $editing = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$editing) {
        setFlash('error', 'That memo no longer exists.');
        redirect('manage_memos.php');
    }
}

// =====================================================================
// Audience sizes, so we can show "read by X of Y"
// =====================================================================
// Saiz audiens mengikut peranan DAN jabatan, supaya kiraan "dibaca
// X daripada Y" tepat untuk memo yang disasarkan kepada satu jabatan.
$audience = [];
$res = $conn->query(
    "SELECT role, COALESCE(department_id, 0) AS dept, COUNT(*) AS c
       FROM users GROUP BY role, department_id"
);
while ($row = $res->fetch_assoc()) {
    $audience[] = $row;
}

/** Bilangan penerima bagi satu memo. */
function audienceSize(array $audience, $role, $deptId)
{
    $n = 0;
    foreach ($audience as $a) {
        if ($role !== 'all' && $a['role'] !== $role)            { continue; }
        if ($deptId && (int) $a['dept'] !== (int) $deptId)      { continue; }
        $n += (int) $a['c'];
    }
    return $n;
}

$counts = ['all' => 0, 'admin' => 0, 'director' => 0, 'manager' => 0, 'hod' => 0, 'staff' => 0];
foreach (['all','admin','director','manager','hod','staff'] as $r) {
    $counts[$r] = audienceSize($audience, $r, null);
}

// =====================================================================
// Memo list
// =====================================================================
$memoSql = "SELECT m.*,
                   u.fullname AS author,
                   d.name AS target_department,
                   (SELECT COUNT(*) FROM memo_read_status mrs
                     WHERE mrs.memo_id = m.id AND mrs.is_read = 1) AS read_count
              FROM memos m
              JOIN users u ON m.created_by = u.id
         LEFT JOIN departments d ON m.target_department_id = d.id";

list($mSql, $mTypes, $mParams) = departmentScopeClause($conn, 'm.target_department_id');
if ($mSql !== '') { $memoSql .= ' WHERE ' . $mSql; }
$sort = $_GET['sort'] ?? 'latest';
if (!in_array($sort, ['latest','urgent'], true)) { $sort = 'latest'; }
$memoSql .= ($sort === 'urgent')
    ? " ORDER BY FIELD(m.priority,'urgent','high','normal','low'), m.created_at DESC"
    : ' ORDER BY m.created_at DESC';

$stmt = $conn->prepare($memoSql);
if ($mTypes !== '') { $stmt->bind_param($mTypes, ...$mParams); }
$stmt->execute();
$memos = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();

$departments = allDepartments($conn);
$myDepts     = managedDepartmentIds($conn);

$conn->close();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Manage Memos - MEMS</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0-beta3/css/all.min.css">
    <link rel="stylesheet" href="style.css">
    <link rel="stylesheet" href="admin.css">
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

        <header class="top-bar">
            <div class="top-bar-left">
                <h1>Manage Memos</h1>
                <span class="greeting">Publish announcements to staff</span>
            </div>
            <div class="top-bar-right">
                <span class="role-badge <?php echo isAdmin() ? 'admin-badge' : ''; ?>">
                    <i class="fas fa-user-tie"></i> <?php echo roleLabel($admin['role']); ?>
                </span>
                <span class="employee-id"><i class="fas fa-id-badge"></i> <?php echo esc($admin['employee_id']); ?></span>
            </div>
        </header>

        <div class="content-wrapper">
            <?php echo renderFlash(); ?>

            <details class="panel-toggle" <?php echo $editing ? 'open' : ''; ?>>
                <summary>
                    <i class="fas fa-<?php echo $editing ? 'pen' : 'plus'; ?>"></i>
                    <?php echo $editing ? 'Editing memo #' . (int) $editing['id'] : 'New memo'; ?>
                </summary>
                <div class="panel-body">
                    <form method="POST" action="manage_memos.php">
                        <?php echo csrfField(); ?>
                        <input type="hidden" name="action" value="<?php echo $editing ? 'update' : 'create'; ?>">
                        <?php if ($editing): ?>
                            <input type="hidden" name="memo_id" value="<?php echo (int) $editing['id']; ?>">
                        <?php endif; ?>

                        <div class="form-group">
                            <label>Title *</label>
                            <input type="text" name="title" maxlength="200" required
                                   value="<?php echo esc($editing['title'] ?? ''); ?>"
                                   placeholder="e.g. Public Holiday - Hari Kebangsaan">
                        </div>

                        <div class="form-group">
                            <label>Content *</label>
                            <textarea name="content" rows="6" required
                                      placeholder="Write the announcement here..."><?php echo esc($editing['content'] ?? ''); ?></textarea>
                        </div>

                        <div class="form-row">
                            <div class="form-group">
                                <label>Audience</label>
                                <select name="target_role">
                                    <?php foreach (memoTargets() as $t): ?>
                                        <option value="<?php echo $t; ?>"
                                            <?php echo (($editing['target_role'] ?? 'all') === $t) ? 'selected' : ''; ?>>
                                            <?php echo $t === 'all' ? 'Everyone' : labelize($t) . ' only'; ?>
                                            (<?php echo (int) $counts[$t]; ?>)
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="form-group">
                                <label>Target department</label>
                                <select name="target_department_id">
                                    <?php if (isAdmin()): ?>
                                        <option value="">All departments</option>
                                    <?php endif; ?>
                                    <?php foreach ($departments as $d): ?>
                                        <?php if (isAdmin() || in_array((int) $d['id'], $myDepts, true)): ?>
                                            <option value="<?php echo (int) $d['id']; ?>"
                                                <?php echo ((int) ($editing['target_department_id'] ?? 0) === (int) $d['id']) ? 'selected' : ''; ?>>
                                                <?php echo esc($d['name']); ?>
                                            </option>
                                        <?php endif; ?>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="form-group">
                                <label>Show until</label>
                                <select name="expiry_choice" id="expiryChoice">
                                    <?php $exp = $editing['expires_on'] ?? null; ?>
                                    <option value="1week">1 week</option>
                                    <option value="1month" <?php echo (!$editing) ? 'selected' : ''; ?>>1 month</option>
                                    <option value="3months">3 months</option>
                                    <option value="never" <?php echo ($editing && !$exp) ? 'selected' : ''; ?>>No expiry</option>
                                    <option value="custom" <?php echo ($editing && $exp) ? 'selected' : ''; ?>>Custom date...</option>
                                </select>
                                <small>Expired memos disappear from the staff Memos page but are kept here.</small>
                            </div>
                            <div class="form-group" id="customExpiryBox" style="display:none;">
                                <label>End date</label>
                                <input type="date" name="expires_on" id="customExpiry"
                                       min="<?php echo date('Y-m-d'); ?>"
                                       value="<?php echo esc($exp ?? ''); ?>">
                            </div>
                            <div class="form-group">
                                <label>Priority</label>
                                <select name="priority">
                                    <?php foreach (memoPriorities() as $p): ?>
                                        <option value="<?php echo $p; ?>"
                                            <?php echo (($editing['priority'] ?? 'normal') === $p) ? 'selected' : ''; ?>>
                                            <?php echo labelize($p); ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        </div>

                        <div class="action-group">
                            <button type="submit" class="btn btn-primary">
                                <i class="fas fa-paper-plane"></i>
                                <?php echo $editing ? 'Save changes' : 'Publish memo'; ?>
                            </button>
                            <?php if ($editing): ?>
                                <a href="manage_memos.php" class="btn btn-ghost">Cancel</a>
                            <?php endif; ?>
                        </div>
                    </form>
                </div>
            </details>

            <form method="GET" action="manage_memos.php" class="filter-bar">
                <div class="filter-item">
                    <label for="f-sort">Sort by</label>
                    <select name="sort" id="f-sort" onchange="this.form.submit()">
                        <option value="latest" <?php echo $sort === 'latest' ? 'selected' : ''; ?>>Latest first</option>
                        <option value="urgent" <?php echo $sort === 'urgent' ? 'selected' : ''; ?>>Most urgent first</option>
                    </select>
                </div>
            </form>

            <h3 class="section-title"><i class="fas fa-list"></i> Published memos (<?php echo count($memos); ?>)</h3>

            <?php if (empty($memos)): ?>
                <div class="empty-state">
                    <i class="fas fa-envelope-open-text"></i>
                    <p>No memos yet. Publish your first one above.</p>
                </div>
            <?php else: ?>
                <div class="table-responsive">
                    <table class="table">
                        <thead>
                            <tr>
                                <th>Title</th>
                                <th>Audience</th>
                                <th>Department</th>
                                <th>Priority</th>
                                <th>Read</th>
                                <th>Author</th>
                                <th>Published</th>
                                <th>Shown until</th>
                                <th>Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($memos as $memo): ?>
                            <?php
                                $audienceCount = audienceSize($audience, $memo['target_role'],
                                                              $memo['target_department_id']);
                                $read     = (int) $memo['read_count'];
                                $pct      = $audienceCount > 0 ? round($read / $audienceCount * 100) : 0;
                            ?>
                            <tr>
                                <td>
                                    <strong><?php echo esc($memo['title']); ?></strong><br>
                                    <span class="muted"><?php echo esc(truncate($memo["content"], 80)); ?></span>
                                </td>
                                <td class="nowrap">
                                    <?php echo $memo['target_role'] === 'all'
                                        ? 'Everyone'
                                        : roleLabel($memo['target_role']) . ' only'; ?>
                                </td>
                                <td class="nowrap">
                                    <?php echo $memo['target_department']
                                        ? esc($memo['target_department'])
                                        : '<span class="muted">All</span>'; ?>
                                </td>
                                <td>
                                    <span class="priority-badge <?php echo esc($memo['priority']); ?>">
                                        <?php echo labelize($memo['priority']); ?>
                                    </span>
                                </td>
                                <td>
                                    <span class="read-meter">
                                        <?php echo $read; ?> / <?php echo $audienceCount; ?>
                                        <span class="bar"><span style="width:<?php echo $pct; ?>%"></span></span>
                                    </span>
                                </td>
                                <td><?php echo esc($memo['author']); ?></td>
                                <td class="nowrap"><?php echo formatDate($memo['created_at'], 'M d, Y g:ia'); ?></td>
                                <td class="nowrap">
                                    <?php if (!$memo['expires_on']): ?>
                                        <span class="muted">No expiry</span>
                                    <?php elseif ($memo['expires_on'] < date('Y-m-d')): ?>
                                        <span class="claim-badge rejected">Expired</span><br>
                                        <span class="muted"><?php echo formatDate($memo['expires_on']); ?></span>
                                    <?php else: ?>
                                        <?php echo formatDate($memo['expires_on']); ?>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <div class="action-group">
                                        <a href="manage_memos.php?edit=<?php echo (int) $memo['id']; ?>"
                                           class="btn btn-small"><i class="fas fa-pen"></i> Edit</a>
                                        <form method="POST" action="manage_memos.php"
                                              onsubmit="return confirm('Delete this memo? Read receipts will be removed too.');">
                                            <?php echo csrfField(); ?>
                                            <input type="hidden" name="action" value="delete">
                                            <input type="hidden" name="memo_id" value="<?php echo (int) $memo['id']; ?>">
                                            <button type="submit" class="btn btn-small btn-danger">
                                                <i class="fas fa-trash"></i> Delete
                                            </button>
                                        </form>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    </main>
</div>
<script>
(function () {
    var sel = document.getElementById('expiryChoice');
    var box = document.getElementById('customExpiryBox');
    if (!sel || !box) { return; }
    function sync() { box.style.display = (sel.value === 'custom') ? 'block' : 'none'; }
    sel.addEventListener('change', sync);
    sync();
})();
</script>
</body>
</html>
