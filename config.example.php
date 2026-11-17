<?php
// config.php - Database configuration and helper functions

// Start session
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Database configuration
define('DB_HOST', 'localhost');
define('DB_USER', 'root');
define('DB_PASS', '');
define('DB_NAME', 'memss_db');
define('SITE_URL', 'http://localhost/mems/');
define('APP_NAME', 'Micro-CTL Employee Management System');
define('UPLOAD_PATH', __DIR__ . '/uploads/');

// Create upload directory if not exists
if (!file_exists(UPLOAD_PATH . 'medical/')) {
    mkdir(UPLOAD_PATH . 'medical/', 0777, true);
}

// Database connection function
function getDBConnection() {
    try {
        $conn = new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME);
        if ($conn->connect_error) {
            throw new Exception("Connection failed: " . $conn->connect_error);
        }
        return $conn;
    } catch (Exception $e) {
        die("Database connection error: " . $e->getMessage());
    }
}

// =============================================
// Helper Functions
// =============================================

// Redirect to URL
function redirect($url) {
    header("Location: " . $url);
    exit();
}

// Sanitize input
function sanitizeInput($data) {
    return htmlspecialchars(trim($data), ENT_QUOTES, 'UTF-8');
}

// Check if user is logged in
function isLoggedIn() {
    return isset($_SESSION['user_id']);
}

// Get current user data
function getCurrentUser() {
    if (isLoggedIn()) {
        return [
            'id' => $_SESSION['user_id'],
            'employee_id' => $_SESSION['employee_id'],
            'fullname' => $_SESSION['fullname'],
            'email' => $_SESSION['email'],
            'role' => $_SESSION['role'],
            'department' => $_SESSION['department'] ?? '',
            'department_id' => $_SESSION['department_id'] ?? null,
            'position' => $_SESSION['position'] ?? '',
            'leave_balance' => $_SESSION['leave_balance'] ?? 0
        ];
    }
    return null;
}

// Check if current user is admin
function isAdmin() {
    $user = getCurrentUser();
    return $user && $user['role'] === 'admin';
}

// Check if admin exists in database
function adminExists() {
    $conn = getDBConnection();
    $result = $conn->query("SELECT COUNT(*) as count FROM users WHERE role = 'admin'");
    $count = $result->fetch_assoc()['count'] ?? 0;
    $conn->close();
    return $count > 0;
}

// Get first admin (for memos and reviews)
function getFirstAdmin() {
    $conn = getDBConnection();
    $result = $conn->query("SELECT id FROM users WHERE role = 'admin' LIMIT 1");
    $admin = $result->fetch_assoc();
    $conn->close();
    return $admin ? $admin['id'] : null;
}

// Calculate working days (Monday-Friday)
function calculateWorkingDays($startDate, $endDate) {
    $start = new DateTime($startDate);
    $end = new DateTime($endDate);
    $end->modify('+1 day');
    $interval = new DateInterval('P1D');
    $period = new DatePeriod($start, $interval, $end);
    
    $workingDays = 0;
    foreach ($period as $date) {
        // Exclude weekends (Saturday = 6, Sunday = 7)
        $dayOfWeek = $date->format('N');
        if ($dayOfWeek < 6) {
            $workingDays++;
        }
    }
    return $workingDays;
}

// Format date for display
function formatDate($date, $format = 'M d, Y') {
    return date($format, strtotime($date));
}

// Get user fullname by ID
function getUserName($user_id) {
    $conn = getDBConnection();
    $stmt = $conn->prepare("SELECT fullname FROM users WHERE id = ?");
    $stmt->bind_param("i", $user_id);
    $stmt->execute();
    $result = $stmt->get_result();
    $name = $result->fetch_assoc()['fullname'] ?? 'Unknown';
    $stmt->close();
    $conn->close();
    return $name;
}

// Get leave balance for user
function getLeaveBalance($user_id) {
    $conn = getDBConnection();
    $stmt = $conn->prepare("SELECT leave_balance FROM users WHERE id = ?");
    $stmt->bind_param("i", $user_id);
    $stmt->execute();
    $result = $stmt->get_result();
    $balance = $result->fetch_assoc()['leave_balance'] ?? 0;
    $stmt->close();
    $conn->close();
    return $balance;
}

// Get unread memos count for user
function getUnreadMemosCount($user_id) {
    $conn = getDBConnection();
    $user = getCurrentUser();
    $role = $user['role'] ?? 'staff';
    
    $deptId = $user['department_id'] ?? null;

    // Memo kelihatan jika peranan sepadan DAN (tiada sasaran jabatan
    // ATAU jabatan pengguna sepadan).
    $stmt = $conn->prepare("SELECT COUNT(*) as unread FROM memos m 
                            LEFT JOIN memo_read_status mrs ON m.id = mrs.memo_id AND mrs.user_id = ? 
                            WHERE (m.target_role = 'all' OR m.target_role = ?) 
                            AND (m.target_department_id IS NULL OR m.target_department_id = ?) 
                            AND (m.expires_on IS NULL OR m.expires_on >= CURDATE()) 
                            AND (mrs.id IS NULL OR mrs.is_read = 0)");
    $stmt->bind_param("isi", $user_id, $role, $deptId);
    $stmt->execute();
    $result = $stmt->get_result();
    $count = $result->fetch_assoc()['unread'] ?? 0;
    $stmt->close();
    $conn->close();
    return $count;
}

// Generate employee ID
function generateEmployeeId() {
    $year = date('Y');
    $conn = getDBConnection();
    $result = $conn->query("SELECT COUNT(*) as total FROM users");
    $count = $result->fetch_assoc()['total'] + 1;
    $conn->close();
    return 'EMP' . $year . str_pad($count, 4, '0', STR_PAD_LEFT);
}

// File upload helper
function uploadFile($file, $type = 'medical') {
    if ($file && $file['error'] === 0) {
        $upload_dir = UPLOAD_PATH . $type . '/';
        $filename = time() . '_' . basename($file['name']);
        $target_path = $upload_dir . $filename;
        
        if (move_uploaded_file($file['tmp_name'], $target_path)) {
            return $target_path;
        }
    }
    return null;
}

// Send email (placeholder for actual implementation)
function sendEmail($to, $subject, $message) {
    // In production, implement actual email sending using PHPMailer or similar
    // For demo, just return true
    return true;
}

// =============================================
// Error Reporting (disable in production)
// =============================================
error_reporting(E_ALL);
ini_set('display_errors', 1);
?>