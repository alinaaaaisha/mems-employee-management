<?php
// manage_users.php - Admin: employee records
require_once 'config.php';
require_once 'helpers.php';
require_once 'password_policy.php';
require_once 'mailer.php';
require_once 'roles.php';

requireUserViewer();

$admin = getCurrentUser();
$conn  = getDBConnection();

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
    $balance    = (int) ($_POST['leave_balance'] ?? 14);
    $ic_number  = preg_replace('/\D/', '', $_POST['ic_number'] ?? '');  // digit sahaja

    if (!in_array($role, allRoles(), true))                   { $role = 'staff'; }
    if (!in_array($empStatus, employmentStatuses(), true))    { $empStatus = 'active'; }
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
                        join_date = ?, role = ?, employment_status = ?, leave_balance = ?
                  WHERE id = ?"
            );
            $stmt->bind_param(
                "ssissssiii",
                $fullname, $email, $department_id, $position, $phone,
                $join_date, $role, $empStatus, $balance, $user_id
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
                     phone, ic_number, join_date, leave_balance, employment_status,
                     must_change_password)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
            );
            $stmt->bind_param(
                "sssssissssisi",
                $employee_id, $fullname, $email, $hashed, $role, $department_id, $position,
                $phone, $ic_number, $join_date, $balance, $empStatus, $mustChange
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
                                    <strong><?php echo esc($u['fullname']); ?></strong>
                                    <?php if ((int) $u['id'] === (int) $admin['id']): ?>
                                        <span class="muted">(you)</span>
                                    <?php endif; ?>
                                    <br>
                                    <span class="muted"><?php echo esc($u['employee_id']); ?> &middot; <?php echo esc($u['email']); ?></span>
                                </td>
                                <td>
                                    <?php echo esc($u['department'] ?: '—'); ?><br>
                                    <span class="muted"><?php echo esc($u['position'] ?: ''); ?></span>
                                </td>
                                <td><span class="role-pill <?php echo esc($u['role']); ?>"><?php echo roleLabel($u['role']); ?></span></td>
                                <td><span class="emp-status <?php echo esc($u['employment_status']); ?>"><?php echo labelize($u['employment_status']); ?></span></td>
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
