<?php
/**
 * roles.php - Model kebenaran berpusat untuk MEMS.
 *
 * Muatkan selepas config.php dan helpers.php.
 *
 * TIGA PERANAN
 *   staff    - hanya rekod sendiri
 *   manager  - staff + luluskan cuti & memo bagi jabatan yang DIKETUAINYA
 *   admin    - semua jabatan + urus pengguna, peranan dan jabatan
 *
 * Prinsip penting: 'manager' BUKAN admin yang lemah. Ia peranan
 * BERSKOP - penuh kuasa di dalam jabatannya, tiada kuasa di luar.
 * Skop ditentukan oleh departments.manager_id, bukan oleh jabatan
 * pekerja itu sendiri. Ini membolehkan seorang pengarah mengetuai
 * beberapa jabatan sekaligus.
 */

if (!defined('DB_NAME')) {
    die('roles.php must be loaded after config.php');
}

// roles.php calls setFlash(), redirect() and esc(), all of which live in
// helpers.php. It relied on the including page having loaded helpers
// first, which most did - so the missing dependency stayed hidden until
// a page required only config.php and hit "undefined function esc()".
if (!function_exists('esc')) {
    require_once __DIR__ . '/helpers.php';
}

// =====================================================================
// Semakan peranan
// =====================================================================

function currentRole()
{
    $user = getCurrentUser();
    return $user['role'] ?? null;
}

function isManager()
{
    return currentRole() === 'manager';
}

function isHod()
{
    return currentRole() === 'hod';
}

function isDirector()
{
    return currentRole() === 'director';
}

/**
 * Kedudukan peranan untuk perbandingan "lebih tinggi daripada".
 * Perhatikan: ini kedudukan PENGLIHATAN (view), bukan kuasa kelulusan.
 * Admin melihat paling banyak; Director meluluskan paling tinggi.
 */
function roleRank($role)
{
    $rank = ['staff' => 1, 'hod' => 2, 'manager' => 3, 'director' => 4, 'admin' => 5];
    return $rank[$role] ?? 0;
}

function isStaff()
{
    return currentRole() === 'staff';
}

// isAdmin() sudah wujud dalam config.php

// =====================================================================
// Kebenaran
// =====================================================================

/** Boleh membuka skrin kelulusan cuti (skop ditentukan berasingan). */
function canApproveLeave()
{
    // Semua peranan di atas staff mempunyai peranan dalam aliran cuti,
    // sama ada menyokong atau meluluskan.
    return isAdmin() || isManager() || isHod() || isDirector();
}

/** Boleh menerbitkan memo. */
/**
 * Hanya Admin/HR menerbitkan memo. Manager dan HOD tidak lagi boleh -
 * ini perubahan daripada reka bentuk sebelumnya, mengikut spesifikasi.
 */
function canPostMemos()
{
    return isAdmin();
}

/**
 * Can generate reports. HR only - Manager, HOD and Director no longer
 * see the option. Use requireReportAccess() at the top of the report
 * page itself: hiding the button stops nobody who types the URL.
 */
function canGenerateReports()
{
    return isAdmin();
}

/** Boleh melihat senarai pekerja. */
function canViewUsers()
{
    return isAdmin() || isManager() || isHod();
}

/**
 * Boleh mencipta, memadam, menetapkan peranan dan set semula kata
 * laluan. Admin SAHAJA - seorang ketua jabatan tidak sepatutnya
 * boleh menaikkan pangkat sesiapa atau mencipta akaun.
 */
function canManageUsers()
{
    return isAdmin();
}

/** Boleh menyunting senarai jabatan dan melantik ketua jabatan. */
function canManageDepartments()
{
    return isAdmin();
}

// =====================================================================
// Skop jabatan
// =====================================================================

/**
 * Senarai id jabatan yang boleh diuruskan oleh pengguna semasa.
 *
 *   admin   -> semua jabatan
 *   manager -> jabatan yang manager_id-nya ialah dia
 *   staff   -> tiada
 *
 * @return int[]|null  null bermakna "semua" (admin), array bermakna terhad
 */
function managedDepartmentIds(mysqli $conn)
{
    // Dipanggil sekali bagi setiap baris jadual semasa render, jadi
    // hasilnya disimpan dalam cache statik. Tanpa ini, jadual 50 baris
    // akan menjana 50 query yang sama (masalah N+1).
    static $cache = null;
    if ($cache !== null) {
        return $cache;
    }

    // Admin, Manager dan Director melihat semua jabatan.
    // Hanya HOD terhad kepada jabatan yang diketuainya.
    if (isAdmin() || isManager() || isDirector()) {
        return $cache = null;        // null = tiada had
    }
    if (!isHod()) {
        return $cache = [];          // array kosong = tiada akses
    }

    $user = getCurrentUser();
    $ids  = [];

    $stmt = $conn->prepare("SELECT id FROM departments WHERE manager_id = ?");
    $stmt->bind_param("i", $user['id']);
    $stmt->execute();
    $res = $stmt->get_result();
    while ($row = $res->fetch_assoc()) {
        $ids[] = (int) $row['id'];
    }
    $stmt->close();

    return $cache = $ids;
}

/**
 * Bina serpihan SQL untuk mengehadkan query kepada skop pengguna.
 *
 * @param string $column  contoh 'u.department_id'
 * @return array [sql, types, params] - sql '' bermakna tiada had
 */
function departmentScopeClause(mysqli $conn, $column)
{
    $ids = managedDepartmentIds($conn);

    if ($ids === null) {
        return ['', '', []];                      // admin: semua
    }
    if (empty($ids)) {
        return ['1 = 0', '', []];                 // tiada jabatan: tiada hasil
    }

    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    return [$column . ' IN (' . $placeholders . ')', str_repeat('i', count($ids)), $ids];
}

// =====================================================================
// Pengawal halaman
// =====================================================================

function requireLeaveApprover()
{
    requireLogin();
    if (!canApproveLeave()) {
        setFlash('error', 'You do not have permission to open that page.');
        redirect('dashboard.php');
    }
}

function requireClaimManager()
{
    requireLogin();
    if (!canManageClaims()) {
        setFlash('error', 'You do not have permission to open that page.');
        redirect('dashboard.php');
    }
}

function requireMemoPoster()
{
    requireLogin();
    if (!canPostMemos()) {
        setFlash('error', 'You do not have permission to open that page.');
        redirect('dashboard.php');
    }
}

function requireReportAccess()
{
    requireLogin();
    if (!canGenerateReports()) {
        setFlash('error', 'Reports are available to HR only.');
        redirect('dashboard.php');
    }
}

function requireUserViewer()
{
    requireLogin();
    if (!canViewUsers()) {
        setFlash('error', 'You do not have permission to open that page.');
        redirect('dashboard.php');
    }
}

function requireDepartmentManager()
{
    requireLogin();
    if (!canManageDepartments()) {
        setFlash('error', 'You do not have permission to open that page.');
        redirect('dashboard.php');
    }
}

// =====================================================================
// Bantuan paparan
// =====================================================================

function roleLabel($role)
{
    $map = [
        'staff'    => 'Staff',
        'hod'      => 'HOD',
        'manager'  => 'Manager',
        'admin'    => 'Admin / HR',
        'director' => 'Director',
    ];
    return $map[$role] ?? ucfirst((string) $role);
}

function allRoles()
{
    return ['staff', 'hod', 'manager', 'admin', 'director'];
}

// =====================================================================
// Tuntutan: siapa meluluskan siapa
// =====================================================================

/**
 * Peranan yang berhak meluluskan tuntutan seorang pemohon.
 *
 *   staff / hod / manager  -> Admin / HR
 *   admin                  -> Director
 *
 * Peraturan ini menjaga prinsip "tiada kelulusan sendiri": Admin/HR
 * tidak boleh meluluskan tuntutannya sendiri, jadi ia naik kepada
 * Director.
 */
function claimApproverRole($applicantRole)
{
    return ($applicantRole === 'admin' || $applicantRole === 'director')
        ? 'director'
        : 'admin';
}

/** Bolehkah pengguna semasa memproses tuntutan ini? */
function canActOnClaim(array $claim)
{
    $user = getCurrentUser();
    if (!$user) {
        return false;
    }
    if ((int) $claim['user_id'] === (int) $user['id']) {
        return false;                       // tiada kelulusan sendiri
    }
    return currentRole() === claimApproverRole($claim['applicant_role']);
}

/** Bolehkah pengguna semasa membuka skrin pengurusan tuntutan? */
function canManageClaims()
{
    return isAdmin() || isDirector();
}

/** Senarai jabatan untuk dropdown. */
function allDepartments(mysqli $conn)
{
    $rows = [];
    $res = $conn->query(
        "SELECT d.*, m.fullname AS manager_name
           FROM departments d
      LEFT JOIN users m ON d.manager_id = m.id
       ORDER BY d.division, d.name"
    );
    while ($row = $res->fetch_assoc()) {
        $rows[] = $row;
    }
    return $rows;
}

/**
 * Bolehkah pengguna semasa bertindak ke atas permohonan cuti ini?
 *
 * Dua peraturan penting:
 *   1. TIADA kelulusan sendiri - walaupun admin. Ini melindungi jejak
 *      audit; seorang ketua tidak boleh meluluskan cutinya sendiri.
 *   2. Manager terhad kepada jabatan yang diketuainya sahaja.
 *
 * Kesan sampingan yang berguna: apabila seorang ketua jabatan memohon
 * cuti, permohonannya jatuh di luar skopnya sendiri, jadi ia naik
 * secara automatik kepada admin.
 */
function canActOnLeave(mysqli $conn, array $leave)
{
    $user = getCurrentUser();
    if (!$user) {
        return false;
    }

    if ((int) $leave['user_id'] === (int) $user['id']) {
        return false;                            // tiada kelulusan sendiri
    }

    if (isAdmin()) {
        return true;
    }
    if (!isManager()) {
        return false;
    }

    $ids = managedDepartmentIds($conn);
    return in_array((int) $leave['department_id'], $ids, true);
}

// =====================================================================
// Sidebar action counters
// =====================================================================

/**
 * How many leave applications are waiting on THIS user specifically.
 *
 * Not "how many are pending" - a HOD does not need to see that a
 * manager has ten decisions outstanding. The badge is only useful if it
 * means "you have work to do".
 */
function pendingLeaveForMe(mysqli $conn)
{
    $user = getCurrentUser();
    if (!$user) {
        return 0;
    }
    // leave_lib.php defines leaveWorkflow() and leaveStage(). Load it
    // rather than giving up: returning 0 here made the badge vanish on
    // every page that had not already included it, which looked like the
    // count was simply zero instead of unavailable.
    if (!function_exists('leaveStage')) {
        require_once __DIR__ . '/leave_lib.php';
    }
    // The query below reads acknowledged_at; make sure it exists on
    // databases that have not opened a leave page since the upgrade.
    ensureLeaveThreeStageSchema($conn);

    $role = currentRole();
    $sql  = "SELECT la.status, la.endorsed_at, la.acknowledged_at,
                    u.role AS applicant_role, u.department_id, la.user_id
               FROM leave_applications la
               JOIN users u ON la.user_id = u.id
              WHERE la.status IN ('pending','endorsed')";
    $res  = $conn->query($sql);

    $scope = managedDepartmentIds($conn);
    $count = 0;

    // Asks leaveStage() whose turn it is, rather than re-deriving it from
    // the status. The earlier version assumed two stages (pending ->
    // endorser, otherwise -> approver), so once the Manager's
    // acknowledgement stage existed, the Manager never saw a count and
    // HR was counted for applications that were not yet theirs to decide.
    while ($row = $res->fetch_assoc()) {
        if ((int) $row['user_id'] === (int) $user['id']) {
            continue;                                  // never your own
        }
        $stage = leaveStage($row);
        if ($stage['waiting'] !== $role) {
            continue;
        }
        // A HOD only supports leave in the departments they head.
        if ($role === 'hod' && $scope !== null
            && !in_array((int) $row['department_id'], $scope, true)) {
            continue;
        }
        $count++;
    }
    return $count;
}

/** How many claims are waiting on THIS user's decision. */
function pendingClaimsForMe(mysqli $conn)
{
    if (!canManageClaims()) {
        return 0;
    }
    $user = getCurrentUser();

    $sql = isDirector()
        ? "SELECT COUNT(*) AS c FROM claims c JOIN users u ON c.user_id = u.id
            WHERE c.status = 'pending' AND u.role IN ('admin','director') AND c.user_id <> ?"
        : "SELECT COUNT(*) AS c FROM claims c JOIN users u ON c.user_id = u.id
            WHERE c.status = 'pending' AND u.role IN ('staff','hod','manager') AND c.user_id <> ?";

    $stmt = $conn->prepare($sql);
    $stmt->bind_param("i", $user['id']);
    $stmt->execute();
    $c = (int) $stmt->get_result()->fetch_assoc()['c'];
    $stmt->close();
    return $c;
}
