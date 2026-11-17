<?php
// manage_departments.php - Admin: jabatan dan ketua jabatan
require_once 'config.php';
require_once 'helpers.php';
require_once 'roles.php';

requireDepartmentManager();

$admin = getCurrentUser();
$conn  = getDBConnection();

$divisions = ['Marketing', 'Technical (IT)', 'Technical (R&D)', 'Operation', 'Executive'];

// =====================================================================
// Actions
// =====================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    if (!verifyCsrf()) {
        setFlash('error', 'Your session expired. Please try again.');
        redirect('manage_departments.php');
    }

    $action  = $_POST['action'] ?? '';
    $dept_id = (int) ($_POST['dept_id'] ?? 0);

    // ---------- delete ----------
    if ($action === 'delete') {
        try {
            $stmt = $conn->prepare("SELECT COUNT(*) AS c FROM users WHERE department_id = ?");
            $stmt->bind_param("i", $dept_id);
            $stmt->execute();
            $count = (int) $stmt->get_result()->fetch_assoc()['c'];
            $stmt->close();

            if ($count > 0) {
                throw new Exception('This department still has ' . $count
                    . ' employee(s). Move them to another department first.');
            }

            $stmt = $conn->prepare("DELETE FROM departments WHERE id = ?");
            $stmt->bind_param("i", $dept_id);
            $stmt->execute();
            $stmt->close();

            setFlash('success', 'Department deleted.');
        } catch (Throwable $e) {
            setFlash('error', $e->getMessage());
        }
        redirect('manage_departments.php');
    }

    // ---------- create / update ----------
    $name       = trim($_POST['name'] ?? '');
    $division   = $_POST['division'] ?? 'Operation';
    $manager_id = (int) ($_POST['manager_id'] ?? 0) ?: null;

    if (!in_array($division, $divisions, true)) {
        $division = 'Operation';
    }

    try {
        if ($name === '') {
            throw new Exception('Department name is required.');
        }

        // Ketua jabatan mesti berperanan manager atau admin, jika tidak
        // mereka tidak akan dapat membuka skrin kelulusan cuti langsung.
        if ($manager_id) {
            $stmt = $conn->prepare("SELECT role, fullname FROM users WHERE id = ?");
            $stmt->bind_param("i", $manager_id);
            $stmt->execute();
            $head = $stmt->get_result()->fetch_assoc();
            $stmt->close();

            if (!$head) {
                throw new Exception('The selected employee was not found.');
            }
            if ($head['role'] === 'staff' || $head['role'] === 'director') {
                throw new Exception(esc($head['fullname']) . ' has the '
                    . roleLabel($head['role']) . ' role. Department heads must be '
                    . 'HOD, Manager or Admin. Change their role on the Manage Users '
                    . 'page first.');
            }
        }

        if ($action === 'update' && $dept_id > 0) {
            $stmt = $conn->prepare(
                "UPDATE departments SET name = ?, division = ?, manager_id = ? WHERE id = ?"
            );
            $stmt->bind_param("ssii", $name, $division, $manager_id, $dept_id);
            $stmt->execute();
            $stmt->close();
            setFlash('success', 'Department updated.');
        } else {
            $stmt = $conn->prepare(
                "INSERT INTO departments (name, division, manager_id) VALUES (?, ?, ?)"
            );
            $stmt->bind_param("ssi", $name, $division, $manager_id);
            $stmt->execute();
            $stmt->close();
            setFlash('success', 'Department added.');
        }
    } catch (mysqli_sql_exception $e) {
        setFlash('error', $e->getCode() == 1062
            ? 'A department with that name already exists.'
            : 'Could not save: ' . $e->getMessage());
    } catch (Throwable $e) {
        setFlash('error', $e->getMessage());
    }

    redirect('manage_departments.php');
}

// =====================================================================
// Data
// =====================================================================
$editing = null;
if (isset($_GET['edit'])) {
    $edit_id = (int) $_GET['edit'];
    $stmt = $conn->prepare("SELECT * FROM departments WHERE id = ?");
    $stmt->bind_param("i", $edit_id);
    $stmt->execute();
    $editing = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$editing) {
        setFlash('error', 'That department no longer exists.');
        redirect('manage_departments.php');
    }
}

// Calon ketua jabatan: manager dan admin sahaja
$candidates = $conn->query(
    "SELECT id, fullname, employee_id, role
       FROM users
      WHERE role IN ('hod','manager','admin')
   ORDER BY FIELD(role,'admin','manager','hod'), fullname"
)->fetch_all(MYSQLI_ASSOC);

$fDivision = $_GET['division'] ?? '';
if (!in_array($fDivision, $divisions, true)) {
    $fDivision = '';
}

// Built in two parts rather than by patching a finished string -
// injecting a WHERE clause with str_replace breaks the moment the
// query grows a subquery containing the same keyword.
$deptSql = "SELECT d.*,
            m.fullname AS manager_name,
            m.employee_id AS manager_emp_id,
            (SELECT COUNT(*) FROM users u WHERE u.department_id = d.id) AS staff_count
       FROM departments d
  LEFT JOIN users m ON d.manager_id = m.id";

if ($fDivision !== '') {
    $deptSql .= " WHERE d.division = ?";
}
$deptSql .= " ORDER BY d.division, d.name";

$stmt = $conn->prepare($deptSql);
if ($fDivision !== '') {
    $stmt->bind_param("s", $fDivision);
}
$stmt->execute();
$departments = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();

$unassigned = 0;
foreach ($departments as $d) {
    if (!$d['manager_id'] && $d['staff_count'] > 0) {
        $unassigned++;
    }
}

$conn->close();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Manage Departments - MEMS</title>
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
                <h1>Manage Departments</h1>
                <span class="greeting">Departments and department heads</span>
            </div>
            <div class="top-bar-right">
                <span class="role-badge admin-badge"><i class="fas fa-user-tie"></i> Admin</span>
                <span class="employee-id"><i class="fas fa-id-badge"></i> <?php echo esc($admin['employee_id']); ?></span>
            </div>
        </header>

        <div class="content-wrapper">
            <?php echo renderFlash(); ?>

            <?php if ($unassigned > 0): ?>
                <div class="alert alert-error">
                    <i class="fas fa-triangle-exclamation"></i>
                    <?php echo $unassigned; ?> department(s) with employees have no head assigned.
                    Leave applications from those departments can only be approved by an admin.
                </div>
            <?php endif; ?>

            <details class="panel-toggle" <?php echo $editing ? 'open' : ''; ?>>
                <summary>
                    <i class="fas fa-<?php echo $editing ? 'pen' : 'plus'; ?>"></i>
                    <?php echo $editing ? 'Editing: ' . esc($editing['name']) : 'Add department'; ?>
                </summary>
                <div class="panel-body">
                    <form method="POST" action="manage_departments.php">
                        <?php echo csrfField(); ?>
                        <input type="hidden" name="action" value="<?php echo $editing ? 'update' : 'create'; ?>">
                        <input type="hidden" name="dept_id" value="<?php echo (int) ($editing['id'] ?? 0); ?>">

                        <div class="form-row">
                            <div class="form-group">
                                <label>Department name *</label>
                                <input type="text" name="name" required maxlength="100"
                                       value="<?php echo esc($editing['name'] ?? ''); ?>">
                            </div>
                            <div class="form-group">
                                <label>Division (director)</label>
                                <select name="division">
                                    <?php foreach ($divisions as $div): ?>
                                        <option value="<?php echo esc($div); ?>"
                                            <?php echo (($editing['division'] ?? 'Operation') === $div) ? 'selected' : ''; ?>>
                                            <?php echo esc($div); ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        </div>

                        <div class="form-group">
                            <label>Department head</label>
                            <select name="manager_id">
                                <option value="">— Not assigned —</option>
                                <?php foreach ($candidates as $c): ?>
                                    <option value="<?php echo (int) $c['id']; ?>"
                                        <?php echo ((int) ($editing['manager_id'] ?? 0) === (int) $c['id']) ? 'selected' : ''; ?>>
                                        <?php echo esc($c['fullname'] . ' (' . $c['employee_id'] . ') — ' . roleLabel($c['role'])); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                            <small>
                                Only employees with the HOD, Manager or Admin role can be appointed.
                                The department head is who approves leave for this department.
                            </small>
                        </div>

                        <div class="action-group">
                            <button type="submit" class="btn btn-primary">
                                <i class="fas fa-floppy-disk"></i>
                                <?php echo $editing ? 'Save changes' : 'Add department'; ?>
                            </button>
                            <?php if ($editing): ?>
                                <a href="manage_departments.php" class="btn btn-ghost">Cancel</a>
                            <?php endif; ?>
                        </div>
                    </form>
                </div>
            </details>

            <form method="GET" action="manage_departments.php" class="filter-bar">
                <div class="filter-item">
                    <label for="f-div">Division</label>
                    <select name="division" id="f-div" onchange="this.form.submit()">
                        <option value="">All divisions</option>
                        <?php foreach ($divisions as $div): ?>
                            <option value="<?php echo esc($div); ?>" <?php echo $fDivision === $div ? 'selected' : ''; ?>>
                                <?php echo esc($div); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="filter-actions">
                    <a href="manage_departments.php" class="btn btn-small btn-ghost">
                        <i class="fas fa-rotate-left"></i> Reset
                    </a>
                </div>
            </form>

            <h3 class="section-title">
                <i class="fas fa-sitemap"></i> Departments (<?php echo count($departments); ?>)
                <?php if ($fDivision !== ''): ?>
                    <span class="muted" style="font-weight:400;">&middot; <?php echo esc($fDivision); ?></span>
                <?php endif; ?>
            </h3>

            <div class="table-responsive">
                <table class="table">
                    <thead>
                        <tr>
                            <th>Department</th>
                            <th>Division</th>
                            <th>Department head</th>
                            <th>Employees</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($departments as $d): ?>
                        <tr>
                            <td><strong><?php echo esc($d['name']); ?></strong></td>
                            <td class="nowrap"><?php echo esc($d['division']); ?></td>
                            <td>
                                <?php if ($d['manager_name']): ?>
                                    <?php echo esc($d['manager_name']); ?><br>
                                    <span class="muted"><?php echo esc($d['manager_emp_id']); ?></span>
                                <?php else: ?>
                                    <span class="muted">
                                        <i class="fas fa-triangle-exclamation"></i> Not assigned
                                    </span>
                                <?php endif; ?>
                            </td>
                            <td class="nowrap"><?php echo (int) $d['staff_count']; ?></td>
                            <td>
                                <div class="action-group">
                                    <a href="manage_departments.php?edit=<?php echo (int) $d['id']; ?>"
                                       class="btn btn-small"><i class="fas fa-pen"></i> Edit</a>
                                    <?php if ((int) $d['staff_count'] === 0): ?>
                                        <form method="POST" action="manage_departments.php"
                                              onsubmit="return confirm('Delete this department?');">
                                            <?php echo csrfField(); ?>
                                            <input type="hidden" name="action" value="delete">
                                            <input type="hidden" name="dept_id" value="<?php echo (int) $d['id']; ?>">
                                            <button type="submit" class="btn btn-small btn-danger">
                                                <i class="fas fa-trash"></i> Delete
                                            </button>
                                        </form>
                                    <?php endif; ?>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </main>
</div>
</body>
</html>
