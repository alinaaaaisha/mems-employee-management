<?php
// manage_users.php - Admin: employee records
require_once 'config.php';
require_once 'notify_lib.php';
require_once 'helpers.php';
require_once 'password_policy.php';
require_once 'mailer.php';
require_once 'probation_lib.php';
require_once 'roles.php';

requireUserViewer();

$admin = getCurrentUser();

$conn  = getDBConnection();

// Catch anyone whose probation fell due since the last sign-in. Must come
// AFTER the connection is opened - it was placed above it, so $conn was
// still null. Cheap: the function skips out if it has already run today.
$autoConfirmed = runProbationConfirmations($conn);
$probDays      = probationDays($conn);

// =====================================================================
// Actions
// =====================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    if (!verifyCsrf()) {
        setFlash('error', 'Your session expired. Please try again.');
        redirect('manage_users.php');
    }

    // Manager boleh MELIHAT jabatannya, tetapi hanya admin boleh
    // mencipta, memadam, menetapkan peranan atau set semula kata
    // laluan. Disemak di sini, bukan sekadar menyembunyikan butang.
    if (!canManageUsers()) {
        setFlash('error', 'Only admins can modify employee records.');
        redirect('manage_users.php');
    }

    $action  = $_POST['action'] ?? '';

    // Confirm early, revert a mistake, or change the company period.
    // All three are Admin/HR only and all three are logged by the
    // columns they write, so who did what stays answerable.
    if ($action === 'confirm_now') {
        $uid = (int) ($_POST['user_id'] ?? 0);
        if (confirmEmployeeNow($conn, $uid, $admin['id'])) {
            setFlash('success', 'Employee confirmed. The date and your name are recorded against the account.');
        } else {
            setFlash('error', 'That employee is not on probation.');
        }
        redirect('manage_users.php');
    }

    if ($action === 'revert_probation') {
        $uid = (int) ($_POST['user_id'] ?? 0);
        if (revertToProbation($conn, $uid)) {
            setFlash('success', 'Employee returned to probation.');
        } else {
            setFlash('error', 'Could not change that employee.');
        }
        redirect('manage_users.php');
    }

    if ($action === 'set_probation_days') {
        $d = (int) ($_POST['probation_days'] ?? 90);
        if ($d < 1 || $d > 730) {
            setFlash('error', 'Probation length must be between 1 and 730 days.');
        } else {
            $st = $conn->prepare(
                "INSERT INTO settings (setting_key, setting_value, description)
                 VALUES ('probation_days', ?, 'Probation length in days, counted from the join date')
                 ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)"
            );
            $dv = (string) $d;
            $st->bind_param("s", $dv);
            $st->execute();
            $st->close();
            setFlash('success', 'Probation period set to ' . $d . ' days. '
                . 'This moves future due dates; employees already confirmed keep their date.');
        }
        redirect('manage_users.php');
    }

    $user_id = (int) ($_POST['user_id'] ?? 0);

    // -----------------------------------------------------------------
    // Delete
    // -----------------------------------------------------------------
    if ($action === 'delete') {
        try {
            if ($user_id === (int) $admin['id']) {
                throw new Exception('You cannot delete your own account.');
            }

            // Never leave the system without an admin
            $stmt = $conn->prepare("SELECT role, fullname FROM users WHERE id = ?");
            $stmt->bind_param("i", $user_id);
            $stmt->execute();
            $target = $stmt->get_result()->fetch_assoc();
            $stmt->close();

            if (!$target) {
                throw new Exception('User not found.');
            }
            if ($target['role'] === 'admin') {
                $adminCount = (int) $conn->query(
                    "SELECT COUNT(*) AS c FROM users WHERE role = 'admin'"
                )->fetch_assoc()['c'];
                if ($adminCount <= 1) {
                    throw new Exception('This is the only administrator. Promote someone else first.');
                }
            }

            $stmt = $conn->prepare("DELETE FROM users WHERE id = ?");
            $stmt->bind_param("i", $user_id);
            $stmt->execute();
            $stmt->close();

            setFlash('success', esc($target['fullname']) . ' has been deleted.');
        } catch (mysqli_sql_exception $e) {
            // 1451 = row is referenced by a foreign key (memos uses RESTRICT)
            if ($e->getCode() == 1451) {
                setFlash('error', 'This user has published memos. Delete or reassign those memos first, '
                    . 'or set their status to Inactive instead.');
            } else {
                setFlash('error', 'Could not delete user: ' . $e->getMessage());
            }
        } catch (Throwable $e) {
            setFlash('error', $e->getMessage());
        }
        redirect('manage_users.php');
    }

    // -----------------------------------------------------------------
    // Reset password
    // -----------------------------------------------------------------
    if ($action === 'reset_password') {
        try {
            $temp   = generateCompliantPassword();
            $hashed = password_hash($temp, PASSWORD_DEFAULT);

            // Tandakan supaya pekerja diminta menukarnya selepas log masuk
            $stmt = $conn->prepare(
                "UPDATE users
                    SET password = ?, reset_token = NULL, reset_token_expiry = NULL,
                        must_change_password = 1
                  WHERE id = ?"
            );
            $stmt->bind_param("si", $hashed, $user_id);
            $stmt->execute();
            $changed = $stmt->affected_rows;
            $stmt->close();

            if ($changed) {
                // Emailed as well as shown. If the email lands the admin
                // never has to read a password aloud or send it over chat;
                // if it does not, the on-screen copy is the fallback.
                $mailed = 'skipped';
                try {
                    $target = userById($conn, $user_id);
                    if ($target) {
                        $mailed = sendPasswordResetEmail($conn, $target, $temp, $admin['id'], true);
                    }
                } catch (Throwable $e) {
                    $mailed = 'failed';
                }

                setFlash('success', 'Temporary password set: <strong>' . esc($temp)
                    . '</strong> &mdash; ' . ($mailed === 'sent'
                        ? 'it has also been emailed to the employee.'
                        : 'email was not sent, so pass this to the employee directly.')
                    . ' They will be asked to change it on first login. '
                    . 'It will not be shown again.');
            } else {
                setFlash('error', 'User not found.');
            }
        } catch (Throwable $e) {
            setFlash('error', 'Could not reset password: ' . $e->getMessage());
        }
        redirect('manage_users.php');
    }

    // -----------------------------------------------------------------
    // Create / update
    // -----------------------------------------------------------------
    $fullname   = trim($_POST['fullname'] ?? '');
    $email      = trim($_POST['email'] ?? '');
    $department_id = (int) ($_POST['department_id'] ?? 0) ?: null;
    $position   = trim($_POST['position'] ?? '');
    $phone      = trim($_POST['phone'] ?? '');
    $join_date  = $_POST['join_date'] ?? date('Y-m-d');
    $role       = $_POST['role'] ?? 'staff';
    $empStatus  = $_POST['employment_status'] ?? 'active';
    $confStatus = $_POST['confirmation_status'] ?? 'probation';
    $balance    = (int) ($_POST['leave_balance'] ?? 14);
    $ic_number  = preg_replace('/\D/', '', $_POST['ic_number'] ?? '');  // digit sahaja

    if (!in_array($role, allRoles(), true))                   { $role = 'staff'; }
    if (!in_array($empStatus, $confStatus, employmentStatuses(), true))    { $empStatus = 'active'; }
    if (!in_array($confStatus, confirmationStatuses(), true)) { $confStatus = 'probation'; }
    if ($balance < 0)  { $balance = 0; }

    try {
        if ($fullname === '' || $email === '') {
            throw new Exception('Full name and email are required.');
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new Exception('Please enter a valid email address.');
        }

        // Email must be unique (excluding the user being edited)
        $stmt = $conn->prepare("SELECT id FROM users WHERE email = ? AND id <> ?");
        $stmt->bind_param("si", $email, $user_id);
        $stmt->execute();
        if ($stmt->get_result()->num_rows > 0) {
            $stmt->close();
            throw new Exception('That email is already used by another employee.');
        }
        $stmt->close();

        // ---------- update ----------
        if ($action === 'update' && $user_id > 0) {

            // Do not allow the last admin to demote themselves
            if ($role !== 'admin') {
                $stmt = $conn->prepare("SELECT role FROM users WHERE id = ?");
                $stmt->bind_param("i", $user_id);
                $stmt->execute();
                $current = $stmt->get_result()->fetch_assoc();
                $stmt->close();

                if ($current && $current['role'] === 'admin') {
                    $adminCount = (int) $conn->query(
                        "SELECT COUNT(*) AS c FROM users WHERE role = 'admin'"
                    )->fetch_assoc()['c'];
                    if ($adminCount <= 1) {
                        throw new Exception('You cannot demote the only administrator.');
                    }
                }
            }

            $stmt = $conn->prepare(
                "UPDATE users
                    SET fullname = ?, email = ?, department_id = ?, position = ?, phone = ?,
                        join_date = ?, role = ?, employment_status = ?, confirmation_status = ?, leave_balance = ?
                  WHERE id = ?"
            );
            $stmt->bind_param(
                "ssissssssii",
                $fullname, $email, $department_id, $position, $phone,
                $join_date, $role, $empStatus, $confStatus, $balance, $user_id
            );
            $stmt->execute();
            $stmt->close();

            refreshSessionUser($conn, $user_id);
            setFlash('success', esc($fullname) . ' updated.');

        // ---------- create ----------
        } else {
            // Kata laluan permulaan ialah NRIC pekerja (digit sahaja).
            //
            // NOTA: dasar kata laluan TIDAK dikenakan di sini kerana NRIC
            // tidak mengandungi huruf atau simbol. Ini disengajakan - NRIC
            // hanya kata laluan sementara, dan bendera must_change_password
            // memaksa pekerja menukarnya. Dasar penuh tetap berkuat kuasa
            // apabila pekerja menetapkan kata laluan sendiri di profile.php.
            if (strlen($ic_number) < 6) {
                throw new Exception('Please enter a valid NRIC '
                    . '(digits only, e.g. 000629015432).');
            }

            $employee_id = generateEmployeeIdSafe($conn);
            $hashed      = password_hash($ic_number, PASSWORD_DEFAULT);
            $mustChange  = 1;

            $stmt = $conn->prepare(
                "INSERT INTO users
                    (employee_id, fullname, email, password, role, department_id, position,
                     phone, ic_number, join_date, leave_balance, employment_status, confirmation_status,
                     must_change_password)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
            );
            $stmt->bind_param(
                "sssssissssissi",
                $employee_id, $fullname, $email, $hashed, $role, $department_id, $position,
                $phone, $ic_number, $join_date, $balance, $empStatus, $confStatus, $mustChange
            );
            $stmt->execute();
            $stmt->close();

            setFlash('success', esc($fullname) . ' added with employee ID <strong>'
                . esc($employee_id) . '</strong>. Their initial password is their NRIC, '
                . 'and the system will prompt them to change it after their first login.');
        }
    } catch (mysqli_sql_exception $e) {
        // 1062 = duplicate entry on a unique key
        setFlash('error', $e->getCode() == 1062
            ? 'That email or employee ID already exists.'
            : 'Could not save user: ' . $e->getMessage());
    } catch (Throwable $e) {
        setFlash('error', $e->getMessage());
    }

    redirect('manage_users.php');
}

// =====================================================================
// User being edited
// =====================================================================
$editing = null;
if (isset($_GET['edit'])) {
    $edit_id = (int) $_GET['edit'];
    $stmt = $conn->prepare("SELECT * FROM users WHERE id = ?");
    $stmt->bind_param("i", $edit_id);
    $stmt->execute();
    $editing = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$editing) {
        setFlash('error', 'That employee no longer exists.');
        redirect('manage_users.php');
    }
}

// =====================================================================
// Filters + list
// =====================================================================
$fRole   = $_GET['role'] ?? '';
$fDept   = (int) ($_GET['dept'] ?? 0);
$fSearch = trim($_GET['q'] ?? '');

$where = [];
$params = [];
$types = '';

if (in_array($fRole, allRoles(), true)) {
    $where[]  = 'u.role = ?';
    $types   .= 's';
    $params[] = $fRole;
}
if ($fDept > 0) {
    $where[]  = 'u.department_id = ?';
    $types   .= 'i';
    $params[] = $fDept;
}
if ($fSearch !== '') {
    $where[]  = '(u.fullname LIKE ? OR u.email LIKE ? OR u.employee_id LIKE ?)';
    $types   .= 'sss';
    $like     = '%' . $fSearch . '%';
    $params[] = $like;
    $params[] = $like;
    $params[] = $like;
}

// Manager hanya melihat jabatan yang diketuainya
list($scopeSql, $scopeTypes, $scopeParams) = departmentScopeClause($conn, 'u.department_id');
if ($scopeSql !== '') {
    $where[] = $scopeSql;
    $types  .= $scopeTypes;
    foreach ($scopeParams as $sp) { $params[] = $sp; }
}

$sql = "SELECT u.*, d.name AS department, d.division
          FROM users u
     LEFT JOIN departments d ON u.department_id = d.id";
if ($where) {
    $sql .= ' WHERE ' . implode(' AND ', $where);
}
$sql .= " ORDER BY FIELD(u.role,'admin','manager','staff'), u.fullname ASC";

$stmt = $conn->prepare($sql);
if ($types !== '') {
    $stmt->bind_param($types, ...$params);
}
$stmt->execute();
$users = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();

// Department list for the filter dropdown
$departments = allDepartments($conn);

$statSql = "SELECT COUNT(*) AS total,
                   SUM(u.role = 'admin')   AS admins,
                   SUM(u.role = 'manager') AS managers,
                   SUM(u.role = 'staff')   AS staff,
                   SUM(u.employment_status = 'active') AS active
              FROM users u";
list($sSql, $sTypes, $sParams) = departmentScopeClause($conn, 'u.department_id');
if ($sSql !== '') { $statSql .= ' WHERE ' . $sSql; }
$stmt = $conn->prepare($statSql);
if ($sTypes !== '') { $stmt->bind_param($sTypes, ...$sParams); }
$stmt->execute();
$stats = $stmt->get_result()->fetch_assoc();
$stmt->close();

$conn->close();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Manage Users - MEMS</title>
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
                <h1>Manage Users</h1>
                <span class="greeting">Employee records and access</span>
            </div>
            <div class="top-bar-right">
                <span class="role-badge admin-badge"><i class="fas fa-user-tie"></i> Admin</span>
                <span class="employee-id"><i class="fas fa-id-badge"></i> <?php echo esc($admin['employee_id']); ?></span>
            </div>
        </header>

        <div class="stats-grid">
            <div class="stat-card">
                <div class="stat-icon" style="background:#e6f2ec;"><i class="fas fa-users" style="color:#1f5b3c;"></i></div>
                <div class="stat-content">
                    <div class="stat-value"><?php echo (int) $stats['total']; ?></div>
                    <div class="stat-label">Total employees</div>
                </div>
            </div>
            <div class="stat-card">
                <div class="stat-icon" style="background:var(--olive-soft);"><i class="fas fa-user-check" style="color:var(--olive);"></i></div>
                <div class="stat-content">
                    <div class="stat-value"><?php echo (int) $stats['active']; ?></div>
                    <div class="stat-label">Active</div>
                </div>
            </div>
            <div class="stat-card">
                <div class="stat-icon" style="background:#cce5ff;"><i class="fas fa-user-shield" style="color:#004085;"></i></div>
                <div class="stat-content">
                    <div class="stat-value"><?php echo (int) $stats['admins']; ?></div>
                    <div class="stat-label">Administrators</div>
                </div>
            </div>
            <div class="stat-card">
                <div class="stat-icon" style="background:var(--warn-soft);"><i class="fas fa-user" style="color:var(--warn);"></i></div>
                <div class="stat-content">
                    <div class="stat-value"><?php echo (int) $stats['managers']; ?></div>
                    <div class="stat-label">Managers</div>
                </div>
            </div>
        </div>

        <div class="content-wrapper">
            <?php echo renderFlash(); ?>

            <?php if (!canManageUsers()): ?>
                <div class="alert" style="background:var(--info-soft);color:var(--rail-dark);margin-bottom:1.5rem;">
                    <i class="fas fa-circle-info"></i>
                    You are viewing employees in the departments you head. Only admins
                    can add, edit or delete employee records.
                </div>
            <?php else: ?>
            <details class="panel-toggle" <?php echo $editing ? 'open' : ''; ?>>
                <summary>
                    <i class="fas fa-<?php echo $editing ? 'pen' : 'user-plus'; ?>"></i>
                    <?php echo $editing ? 'Editing ' . esc($editing['fullname']) : 'Add employee'; ?>
                </summary>
                <div class="panel-body">
                    <form method="POST" action="manage_users.php">
                        <?php echo csrfField(); ?>
                        <input type="hidden" name="action" value="<?php echo $editing ? 'update' : 'create'; ?>">
                        <input type="hidden" name="user_id" value="<?php echo (int) ($editing['id'] ?? 0); ?>">

                        <div class="form-row">
                            <div class="form-group">
                                <label>Full name *</label>
                                <input type="text" name="fullname" required
                                       value="<?php echo esc($editing['fullname'] ?? ''); ?>">
                            </div>
                            <div class="form-group">
                                <label>Email *</label>
                                <input type="email" name="email" required
                                       value="<?php echo esc($editing['email'] ?? ''); ?>">
                            </div>
                        </div>

                        <?php if (!$editing): ?>
                            <div class="form-group">
                                <label>NRIC (initial password) *</label>
                                <input type="text" name="ic_number" required
                                       inputmode="numeric" pattern="[0-9]{6,14}"
                                       placeholder="000629015432 (digits only, no dashes)">
                                <small>
                                    This NRIC becomes the employee's initial password. After their first
                                    login, the system will prompt them to replace it with their own
                                    password that meets the security policy.
                                </small>
                            </div>
                        <?php endif; ?>

                        <div class="form-row">
                            <div class="form-group">
                                <label>Department</label>
                                <select name="department_id">
                                    <option value="">— None —</option>
                                    <?php foreach ($departments as $d): ?>
                                        <option value="<?php echo (int) $d['id']; ?>"
                                            <?php echo ((int) ($editing['department_id'] ?? 0) === (int) $d['id']) ? 'selected' : ''; ?>>
                                            <?php echo esc($d['division'] . ' — ' . $d['name']); ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="form-group">
                                <label>Position</label>
                                <input type="text" name="position"
                                       value="<?php echo esc($editing['position'] ?? ''); ?>">
                            </div>
                        </div>

                        <div class="form-row">
                            <div class="form-group">
                                <label>Phone</label>
                                <input type="text" name="phone"
                                       value="<?php echo esc($editing['phone'] ?? ''); ?>"
                                       placeholder="+60...">
                            </div>
                            <div class="form-group">
                                <label>Join date</label>
                                <input type="date" name="join_date"
                                       value="<?php echo esc($editing['join_date'] ?? date('Y-m-d')); ?>">
                            </div>
                        </div>

                        <div class="form-row">
                            <div class="form-group">
                                <label>Role</label>
                                <select name="role">
                                    <?php foreach (allRoles() as $r): ?>
                                        <option value="<?php echo $r; ?>"
                                            <?php echo (($editing['role'] ?? 'staff') === $r) ? 'selected' : ''; ?>>
                                            <?php echo roleLabel($r); ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                                <small>
                                    A HOD approves leave for the departments they head.
                                    Assign department heads on the Manage Departments page.
                                </small>
                            </div>
                            <div class="form-group">
                                <label>Employment status</label>
                                <select name="employment_status">
                                    <?php foreach (employmentStatuses() as $s): ?>
                                        <option value="<?php echo $s; ?>"
                                            <?php echo (($editing['employment_status'] ?? 'active') === $s) ? 'selected' : ''; ?>>
                                            <?php echo labelize($s); ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="form-group">
                                <label>Confirmation</label>
                                <select name="confirmation_status">
                                    <?php foreach (confirmationStatuses() as $cs): ?>
                                        <option value="<?php echo $cs; ?>"
                                            <?php echo (($editing['confirmation_status'] ?? 'probation') === $cs) ? 'selected' : ''; ?>>
                                            <?php echo labelize($cs); ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                                <small>Probation or confirmed. Separate from whether they are currently active.</small>
                            </div>
                        </div>

                        <div class="form-group">
                            <label>Leave balance (days)</label>
                            <input type="number" name="leave_balance" min="0" max="365"
                                   value="<?php echo (int) ($editing['leave_balance'] ?? 14); ?>">
                        </div>

                        <div class="action-group">
                            <button type="submit" class="btn btn-primary">
                                <i class="fas fa-floppy-disk"></i>
                                <?php echo $editing ? 'Save changes' : 'Add employee'; ?>
                            </button>
                            <?php if ($editing): ?>
                                <a href="manage_users.php" class="btn btn-ghost">Cancel</a>
                            <?php endif; ?>
                        </div>
                    </form>
                </div>
            </details>
            <?php endif; ?>

            <form method="GET" action="manage_users.php" class="filter-bar">
                <div class="filter-item">
                    <label for="f-role">Role</label>
                    <select name="role" id="f-role">
                        <option value="">All roles</option>
                        <?php foreach (allRoles() as $r): ?>
                            <option value="<?php echo $r; ?>" <?php echo $fRole === $r ? 'selected' : ''; ?>>
                                <?php echo roleLabel($r); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="filter-item">
                    <label for="f-dept">Department</label>
                    <select name="dept" id="f-dept">
                        <option value="">All departments</option>
                        <?php foreach ($departments as $d): ?>
                            <option value="<?php echo (int) $d['id']; ?>" <?php echo $fDept === (int) $d['id'] ? 'selected' : ''; ?>>
                                <?php echo esc($d['name']); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="filter-item">
                    <label for="f-q">Search</label>
                    <input type="text" name="q" id="f-q" placeholder="Name, email or ID"
                           value="<?php echo esc($fSearch); ?>">
                </div>
                <div class="filter-actions">
                    <button type="submit" class="btn btn-small"><i class="fas fa-filter"></i> Apply</button>
                    <a href="manage_users.php" class="btn btn-small btn-ghost"><i class="fas fa-rotate-left"></i> Reset</a>
                </div>
            </form>

            <?php if (empty($users)): ?>
                <div class="empty-state">
                    <i class="fas fa-users-slash"></i>
                    <p>No employees match these filters.</p>
                </div>
            <?php else: ?>
                <div class="prob-panel">
                <div class="prob-panel-copy">
                    <strong>Probation period: <?php echo (int) $probDays; ?> days</strong>
                    <span>
                        Counted from each employee's join date. Confirmation happens
                        automatically on the due date &mdash; the check runs when
                        someone signs in, and records the date they became due rather
                        than the day it ran.
                        <?php if ($autoConfirmed > 0): ?>
                            <em><?php echo (int) $autoConfirmed; ?> employee(s) confirmed just now.</em>
                        <?php endif; ?>
                    </span>
                </div>
                <form method="POST" action="manage_users.php" class="prob-panel-form">
                    <?php echo csrfField(); ?>
                    <input type="hidden" name="action" value="set_probation_days">
                    <label for="probDays">Days</label>
                    <input type="number" id="probDays" name="probation_days" min="1" max="730"
                           value="<?php echo (int) $probDays; ?>">
                    <button type="submit" class="btn btn-small">Save</button>
                </form>
            </div>

            <div class="table-responsive">
                    <table class="table">
                        <thead>
                            <tr>
                                <th>Employee</th>
                                <th>Department</th>
                                <th>Role</th>
                                <th>Status</th>
                                <th>Leave</th>
                                <th>Joined</th>
                                <th>Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($users as $u): ?>
                            <tr>
                                <td>
                                    <div class="staff-cell">
                                        <?php
                                            // Same is_file() guard the dashboard uses: a path stored in
                                            // the database does not guarantee the file is still on disk,
                                            // and a broken <img> looks worse than initials.
                                            $ph = $u['profile_photo'] ?? '';
                                            $hasPhoto = $ph !== '' && is_file(__DIR__ . '/' . $ph);
                                        ?>
                                        <?php if ($hasPhoto): ?>
                                            <img class="staff-avatar" src="<?php echo esc($ph); ?>"
                                                 alt="<?php echo esc($u['fullname']); ?>">
                                        <?php else: ?>
                                            <span class="staff-avatar fallback">
                                                <?php echo esc(strtoupper(substr($u['fullname'], 0, 1))); ?>
                                            </span>
                                        <?php endif; ?>
                                        <span class="staff-copy">
                                            <strong><?php echo esc($u['fullname']); ?></strong>
                                            <?php if ((int) $u['id'] === (int) $admin['id']): ?>
                                                <span class="muted">(you)</span>
                                            <?php endif; ?>
                                            <br>
                                            <span class="muted"><?php echo esc($u['employee_id']); ?> &middot; <?php echo esc($u['email']); ?></span>
                                        </span>
                                    </div>
                                </td>
                                <td>
                                    <?php echo esc($u['department'] ?: '—'); ?><br>
                                    <span class="muted"><?php echo esc($u['position'] ?: ''); ?></span>
                                </td>
                                <td><span class="role-pill <?php echo esc($u['role']); ?>"><?php echo roleLabel($u['role']); ?></span></td>
                                <td class="nowrap">
                                    <span class="emp-status <?php echo esc($u['employment_status']); ?>">
                                        <?php echo labelize($u['employment_status']); ?>
                                    </span><br>
                                    <span class="conf-status <?php echo esc($u['confirmation_status'] ?? 'probation'); ?>">
                                        <?php echo labelize($u['confirmation_status'] ?? 'probation'); ?>
                                    </span>
                                    <?php
                                        $cs   = $u['confirmation_status'] ?? 'probation';
                                        $left = probationDaysLeft($u['join_date'] ?? null, $probDays);
                                        $due  = probationDueDate($u['join_date'] ?? null, $probDays);
                                    ?>
                                    <?php if ($cs === 'probation'): ?>
                                        <span class="prob-note <?php echo ($left !== null && $left <= 0) ? 'due' : ''; ?>">
                                            <?php if ($left === null): ?>
                                                No join date &mdash; will not auto-confirm
                                            <?php elseif ($left <= 0): ?>
                                                Due <?php echo formatDate($due); ?>
                                            <?php else: ?>
                                                <?php echo $left; ?> day(s) left &middot; <?php echo formatDate($due); ?>
                                            <?php endif; ?>
                                        </span>
                                        <form method="POST" action="manage_users.php" class="prob-form">
                                            <?php echo csrfField(); ?>
                                            <input type="hidden" name="action" value="confirm_now">
                                            <input type="hidden" name="user_id" value="<?php echo (int) $u['id']; ?>">
                                            <button type="submit" class="prob-btn">Confirm now</button>
                                        </form>
                                    <?php elseif (!empty($u['confirmed_on'])): ?>
                                        <span class="prob-note">
                                            <?php echo formatDate($u['confirmed_on']); ?>
                                            <?php echo empty($u['confirmed_by']) ? '(automatic)' : '(by HR)'; ?>
                                        </span>
                                    <?php endif; ?>
                                </td>
                                <td class="nowrap">
                                    <?php echo (int) $u['leave_balance']; ?> days
                                    <?php if (!empty($u['must_change_password'])): ?>
                                        <br><span class="muted" title="Still using NRIC as password">
                                            <i class="fas fa-triangle-exclamation"></i> Initial password
                                        </span>
                                    <?php endif; ?>
                                </td>
                                <td class="nowrap"><?php echo $u['join_date'] ? formatDate($u['join_date']) : '—'; ?></td>
                                <td>
                                    <?php if (!canManageUsers()): ?>
                                        <span class="muted">—</span>
                                    <?php else: ?>
                                    <div class="action-group">
                                        <a href="manage_users.php?edit=<?php echo (int) $u['id']; ?>"
                                           class="btn btn-small"><i class="fas fa-pen"></i> Edit</a>

                                        <form method="POST" action="manage_users.php"
                                              onsubmit="return confirm('Reset this employee\'s password? A temporary password will be shown once.');">
                                            <?php echo csrfField(); ?>
                                            <input type="hidden" name="action" value="reset_password">
                                            <input type="hidden" name="user_id" value="<?php echo (int) $u['id']; ?>">
                                            <button type="submit" class="btn btn-small btn-ghost">
                                                <i class="fas fa-key"></i> Reset
                                            </button>
                                        </form>

                                        <?php if ((int) $u['id'] !== (int) $admin['id']): ?>
                                            <form method="POST" action="manage_users.php"
                                                  onsubmit="return confirm('Delete this employee? Their leave applications will be deleted too. This cannot be undone.');">
                                                <?php echo csrfField(); ?>
                                                <input type="hidden" name="action" value="delete">
                                                <input type="hidden" name="user_id" value="<?php echo (int) $u['id']; ?>">
                                                <button type="submit" class="btn btn-small btn-danger">
                                                    <i class="fas fa-trash"></i> Delete
                                                </button>
                                            </form>
                                        <?php endif; ?>
                                    </div>
                                    <?php endif; ?>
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
<?php echo passwordPolicyAssets(); ?>
</body>
</html>
