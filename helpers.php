<?php
/**
 * helpers.php - Shared helpers for MEMS admin pages.
 *
 * Load AFTER config.php:
 *     require_once 'config.php';
 *     require_once 'helpers.php';
 *
 * Nothing in here changes existing behaviour; it only adds functions.
 */

if (!defined('DB_NAME')) {
    die('helpers.php must be loaded after config.php');
}

// =====================================================================
// Output escaping
// =====================================================================

/** Escape a value for safe HTML output. Use on EVERY echoed DB value. */
function esc($value)
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

// =====================================================================
// CSRF protection
// =====================================================================

function csrfToken()
{
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

/** Drop this inside every POST form. */
function csrfField()
{
    return '<input type="hidden" name="csrf_token" value="' . esc(csrfToken()) . '">';
}

function verifyCsrf()
{
    $token = $_POST['csrf_token'] ?? '';
    return is_string($token)
        && !empty($_SESSION['csrf_token'])
        && hash_equals($_SESSION['csrf_token'], $token);
}

// =====================================================================
// Flash messages (survive a redirect)
// =====================================================================

function setFlash($type, $message)
{
    $_SESSION['flash'] = ['type' => $type, 'message' => $message];
}

function renderFlash()
{
    if (empty($_SESSION['flash'])) {
        return '';
    }
    $flash = $_SESSION['flash'];
    unset($_SESSION['flash']);

    $class = ($flash['type'] === 'success') ? 'alert-success' : 'alert-error';
    $icon  = ($flash['type'] === 'success') ? 'fa-circle-check' : 'fa-circle-exclamation';

    return '<div class="alert ' . $class . '"><i class="fas ' . $icon . '"></i> '
        . $flash['message'] . '</div>';
}

// =====================================================================
// Access guards
// =====================================================================

function requireLogin()
{
    if (!isLoggedIn()) {
        redirect('login.php');
    }
}

function requireAdmin()
{
    requireLogin();
    if (!isAdmin()) {
        setFlash('error', 'You do not have permission to open that page.');
        redirect('dashboard.php');
    }
}

// =====================================================================
// Session refresh
// =====================================================================

/**
 * Re-read a user row and, if it is the logged-in user, refresh the
 * session values that getCurrentUser() reads from.
 * Call this after any UPDATE to the users table.
 */
function refreshSessionUser(mysqli $conn, $user_id)
{
    $stmt = $conn->prepare(
        "SELECT u.*, d.name AS department_name
           FROM users u
      LEFT JOIN departments d ON u.department_id = d.id
          WHERE u.id = ?"
    );
    $stmt->bind_param("i", $user_id);
    $stmt->execute();
    $user = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if ($user && isset($_SESSION['user_id']) && (int) $_SESSION['user_id'] === (int) $user_id) {
        $_SESSION['employee_id']   = $user['employee_id'];
        $_SESSION['fullname']      = $user['fullname'];
        $_SESSION['email']         = $user['email'];
        $_SESSION['role']          = $user['role'];
        $_SESSION['department']    = $user['department_name'] ?? '';
        $_SESSION['department_id'] = $user['department_id'];
        $_SESSION['position']      = $user['position'];
        $_SESSION['leave_balance'] = $user['leave_balance'];
    }
    return $user;
}

// =====================================================================
// Small display helpers
// =====================================================================

/** 3.0 -> "3", 0.5 -> "0.5" */
function formatDays($days)
{
    $days = (float) $days;
    return rtrim(rtrim(number_format($days, 1, '.', ''), '0'), '.') ?: '0';
}

/** "medical_certificate" -> "Medical Certificate" */
function labelize($value)
{
    return ucwords(str_replace('_', ' ', (string) $value));
}

function money($amount)
{
    return 'RM ' . number_format((float) $amount, 2);
}

/** Shorten text for table cells. Falls back if mbstring is not enabled. */
function truncate($text, $limit = 60)
{
    $text = (string) $text;
    if (function_exists('mb_strimwidth')) {
        return mb_strimwidth($text, 0, $limit, '...');
    }
    return strlen($text) > $limit ? substr($text, 0, $limit - 3) . '...' : $text;
}

/**
 * Collision-proof replacement for generateEmployeeId() in config.php.
 *
 * The original counts rows and adds 1, so deleting an employee makes the
 * next registration reuse an ID that already exists and hit the UNIQUE
 * key. This one reads the highest ID issued this year instead.
 */
function generateEmployeeIdSafe(mysqli $conn)
{
    $prefix = 'EMP' . date('Y');

    $stmt = $conn->prepare(
        "SELECT employee_id FROM users
          WHERE employee_id LIKE CONCAT(?, '%')
       ORDER BY employee_id DESC
          LIMIT 1"
    );
    $stmt->bind_param("s", $prefix);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    $next = $row ? ((int) substr($row['employee_id'], strlen($prefix)) + 1) : 1;

    return $prefix . str_pad((string) $next, 4, '0', STR_PAD_LEFT);
}

/** Options used across the admin pages. */
/**
 * LEGACY: the old fixed enum values, used only by the Manage Leaves
 * filter dropdown. The live list now comes from the database via
 * leaveTypeList() in leave_lib.php - do not confuse the two.
 */
function leaveTypes()
{
    return ['annual', 'sick', 'medical_certificate', 'emergency', 'unpaid'];
}

function leaveStatuses()
{
    return ['pending', 'approved', 'rejected', 'cancelled'];
}

function memoPriorities()
{
    return ['low', 'normal', 'high', 'urgent'];
}

function memoTargets()
{
    return ['all', 'admin', 'director', 'manager', 'hod', 'staff'];
}

/**
 * Whether someone is currently working.
 *
 * 'probation' used to live here too, which conflated two separate
 * facts: an employee on probation is still active. Probation now lives
 * in confirmationStatuses() so the two can vary independently.
 */
function employmentStatuses()
{
    return ['active', 'inactive', 'resigned'];
}

/** Where an employee is in their term of employment. */
function confirmationStatuses()
{
    return ['probation', 'confirmed'];
}
