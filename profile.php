<?php
// profile.php - Any logged-in user: view and edit their own details
require_once 'config.php';
require_once 'notify_lib.php';
require_once 'helpers.php';
require_once 'password_policy.php';
require_once 'roles.php';

requireLogin();

$sessionUser = getCurrentUser();
$conn        = getDBConnection();

// =====================================================================
// Actions
// =====================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    if (!verifyCsrf()) {
        setFlash('error', 'Your session expired. Please try again.');
        redirect('profile.php');
    }

    $action = $_POST['action'] ?? '';
    $me     = (int) $sessionUser['id'];

    // -----------------------------------------------------------------
    // Update own details
    // -----------------------------------------------------------------
    if ($action === 'update_profile') {
        $fullname     = trim($_POST['fullname'] ?? '');
        $email        = trim($_POST['email'] ?? '');

        try {
            if ($fullname === '' || $email === '') {
                throw new Exception('Full name and email are required.');
            }
            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                throw new Exception('Please enter a valid email address.');
            }

            $stmt = $conn->prepare("SELECT id FROM users WHERE email = ? AND id <> ?");
            $stmt->bind_param("si", $email, $me);
            $stmt->execute();
            if ($stmt->get_result()->num_rows > 0) {
                $stmt->close();
                throw new Exception('That email is already used by another employee.');
            }
            $stmt->close();

            $stmt = $conn->prepare(
                "UPDATE users SET fullname = ?, email = ? WHERE id = ?"
            );
            $stmt->bind_param("ssi", $fullname, $email, $me);
            $stmt->execute();
            $stmt->close();

            refreshSessionUser($conn, $me);
            setFlash('success', 'Your profile has been updated.');
        } catch (mysqli_sql_exception $e) {
            setFlash('error', $e->getCode() == 1062
                ? 'That email is already registered.'
                : 'Could not update profile: ' . $e->getMessage());
        } catch (Throwable $e) {
            setFlash('error', $e->getMessage());
        }

        redirect('profile.php');
    }


    // -----------------------------------------------------------------
    // Upload / replace own profile photo
    // -----------------------------------------------------------------
    if ($action === 'upload_photo') {
        try {
            if (empty($_FILES['profile_photo']) || $_FILES['profile_photo']['error'] !== UPLOAD_ERR_OK) {
                throw new Exception('Please choose a photo to upload.');
            }

            $file = $_FILES['profile_photo'];
            if ((int)$file['size'] > 25 * 1024 * 1024) {
                throw new Exception('Profile photo must be 25 MB or smaller.');
            }

            $finfo = new finfo(FILEINFO_MIME_TYPE);
            $mime  = $finfo->file($file['tmp_name']);
            $allowed = [
                'image/jpeg' => 'jpg',
                'image/png'  => 'png',
                'image/webp' => 'webp'
            ];
            if (!isset($allowed[$mime])) {
                throw new Exception('Only JPG, PNG or WEBP images are allowed.');
            }

            $dir = __DIR__ . '/uploads/profiles/';
            if (!is_dir($dir) && !mkdir($dir, 0775, true)) {
                throw new Exception('Could not create the profile photo folder.');
            }

            $stmt = $conn->prepare("SELECT profile_photo FROM users WHERE id = ?");
            $stmt->bind_param("i", $me);
            $stmt->execute();
            $old = $stmt->get_result()->fetch_assoc()['profile_photo'] ?? '';
            $stmt->close();

            $filename = 'profile_' . $me . '_' . time() . '.' . $allowed[$mime];
            $relative = 'uploads/profiles/' . $filename;
            $target   = __DIR__ . '/' . $relative;

            if (!move_uploaded_file($file['tmp_name'], $target)) {
                throw new Exception('Could not save the uploaded photo.');
            }

            $stmt = $conn->prepare("UPDATE users SET profile_photo = ? WHERE id = ?");
            $stmt->bind_param("si", $relative, $me);
            $stmt->execute();
            $stmt->close();

            if ($old && str_starts_with($old, 'uploads/profiles/')) {
                $oldPath = __DIR__ . '/' . $old;
                if (is_file($oldPath) && realpath($oldPath) !== realpath($target)) {
                    @unlink($oldPath);
                }
            }

            setFlash('success', 'Profile photo updated successfully.');
        } catch (Throwable $e) {
            setFlash('error', $e->getMessage());
        }
        redirect('profile.php');
    }

    // -----------------------------------------------------------------
    // Change password
    // -----------------------------------------------------------------
    if ($action === 'change_password') {
        $current = $_POST['current_password'] ?? '';
        $new     = $_POST['new_password'] ?? '';
        $confirm = $_POST['confirm_password'] ?? '';

        try {
            if ($current === '' || $new === '' || $confirm === '') {
                throw new Exception('Please fill in all three password fields.');
            }
            $pwErrors = validatePassword($new);
            if (!empty($pwErrors)) {
                throw new Exception(passwordErrorMessage($pwErrors));
            }
            if ($new !== $confirm) {
                throw new Exception('New passwords do not match.');
            }

            $stmt = $conn->prepare("SELECT password FROM users WHERE id = ?");
            $stmt->bind_param("i", $me);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();

            if (!$row || !password_verify($current, $row['password'])) {
                throw new Exception('Your current password is incorrect.');
            }
            if (password_verify($new, $row['password'])) {
                throw new Exception('The new password must be different from the current one.');
            }

            $hashed = password_hash($new, PASSWORD_DEFAULT);
            $stmt = $conn->prepare(
                "UPDATE users
                    SET password = ?, reset_token = NULL, reset_token_expiry = NULL,
                        must_change_password = 0
                  WHERE id = ?"
            );
            $stmt->bind_param("si", $hashed, $me);
            $stmt->execute();
            $stmt->close();

            // Amaran tidak lagi diperlukan selepas kata laluan ditukar
            $_SESSION['must_change_password'] = 0;

            setFlash('success', 'Password changed successfully.');
        } catch (Throwable $e) {
            setFlash('error', $e->getMessage());
        }

        redirect('profile.php');
    }

    redirect('profile.php');
}

// =====================================================================
// Load fresh data
// =====================================================================
$stmt = $conn->prepare(
    "SELECT u.*, d.name AS department, d.division
       FROM users u
  LEFT JOIN departments d ON u.department_id = d.id
      WHERE u.id = ?"
);
$stmt->bind_param("i", $sessionUser['id']);
$stmt->execute();
$me = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$me) {
    // Account deleted while the session was still alive
    session_destroy();
    redirect('login.php');
}

// Personal leave summary
$stmt = $conn->prepare(
    "SELECT COUNT(*) AS total,
            SUM(status = 'pending')  AS pending,
            SUM(status = 'approved') AS approved,
            COALESCE(SUM(CASE WHEN status = 'approved' THEN total_days ELSE 0 END), 0) AS days_taken
       FROM leave_applications
      WHERE user_id = ?"
);
$stmt->bind_param("i", $me['id']);
$stmt->execute();
$leaveStats = $stmt->get_result()->fetch_assoc();
$stmt->close();

$conn->close();

// The user object in the sidebar comes from the session
$user = getCurrentUser();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>My Profile - MEMS</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0-beta3/css/all.min.css">
    <link rel="stylesheet" href="style.css">
    <link rel="stylesheet" href="admin.css">
    <link rel="stylesheet" href="mems-modern.css">

<style>
.profile-photo-card{
 display:flex;align-items:center;justify-content:space-between;gap:1rem;background:#fff;
 border:1px solid #e5edf8;border-radius:18px;padding:1rem 1.1rem;margin-bottom:1rem;
 box-shadow:0 8px 28px rgba(37,78,135,.06)
}
.profile-photo-identity{display:flex;align-items:center;gap:1rem}
.profile-photo-identity h2{margin:0;color:#17376f;font-size:1.2rem}
.profile-photo-identity p{margin:.25rem 0;color:#7083a6;font-size:.72rem}
.photo-hint{font-size:.58rem;color:#97a5bb}
.photo-upload-btn{display:inline-flex;align-items:center;gap:.45rem;background:#2468e8;color:white;
 padding:.7rem .9rem;border-radius:12px;font-size:.67rem;font-weight:800;cursor:pointer}
.photo-upload-btn input{display:none}
@media(max-width:650px){.profile-photo-card{display:block}.profile-photo-form{margin-top:.8rem}.profile-photo-identity{align-items:flex-start}}
</style>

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
                <h1>My Profile</h1>
                <span class="greeting"><?php echo esc($me['fullname']); ?></span>
            </div>
            <div class="top-bar-right">
                <span class="role-badge <?php echo $me['role'] === 'admin' ? 'admin-badge' : ''; ?>">
                    <i class="fas fa-user-tie"></i> <?php echo roleLabel($me['role']); ?>
                </span>
                <span class="employee-id"><i class="fas fa-id-badge"></i> <?php echo esc($me['employee_id']); ?></span>
            </div>
        </header>

        <div class="content-wrapper">
            <?php echo renderFlash(); ?>


            <section class="profile-photo-card">
                <div class="profile-photo-identity">
                    <?php if (!empty($me['profile_photo']) && is_file(__DIR__ . '/' . $me['profile_photo'])): ?>
                        <img class="mems-avatar-lg" src="<?php echo esc($me['profile_photo']); ?>" alt="<?php echo esc($me['fullname']); ?>">
                    <?php else: ?>
                        <div class="mems-avatar-lg mems-avatar-fallback"><?php echo esc(strtoupper(substr($me['fullname'],0,1))); ?></div>
                    <?php endif; ?>
                    <div>
                        <h2><?php echo esc($me['fullname']); ?></h2>
                        <p><?php echo esc($me['position'] ?: roleLabel($me['role'])); ?> · <?php echo esc($me['department'] ?: 'No Department'); ?></p>
                        <span class="photo-hint">JPG, PNG or WEBP · maximum 25 MB</span>
                    </div>
                </div>
                <form method="POST" action="profile.php" enctype="multipart/form-data" class="profile-photo-form">
                    <?php echo csrfField(); ?>
                    <input type="hidden" name="action" value="upload_photo">
                    <label class="photo-upload-btn">
                        <i class="fas fa-camera"></i> Choose Photo
                        <input type="file" name="profile_photo" accept="image/jpeg,image/png,image/webp" required onchange="this.form.submit()">
                    </label>
                </form>
            </section>

            <div class="profile-grid">

                <!-- ---------------- employment record (read only) -------- -->
                <div class="dashboard-panel">
                    <h3 class="section-title"><i class="fas fa-id-card"></i> Employment record</h3>
                    <ul class="detail-list">
                        <li><span class="key">Employee ID</span><span class="val"><?php echo esc($me['employee_id']); ?></span></li>
                        <li><span class="key">Department</span><span class="val"><?php echo esc($me['department'] ?: '—'); ?></span></li>
                        <li><span class="key">Position</span><span class="val"><?php echo esc($me['position'] ?: '—'); ?></span></li>
                        <li><span class="key">Role</span><span class="val"><?php echo roleLabel($me['role']); ?></span></li>
                        <li>
                            <span class="key">Status</span>
                            <span class="val">
                                <span class="emp-status <?php echo esc($me['employment_status']); ?>">
                                    <?php echo labelize($me['employment_status']); ?>
                                </span>
                            </span>
                        </li>
                        <li><span class="key">Join date</span><span class="val"><?php echo $me['join_date'] ? formatDate($me['join_date']) : '—'; ?></span></li>
                    </ul>
                    <p class="muted" style="margin-top:1rem;">
                        <i class="fas fa-circle-info"></i>
                        These fields are managed by HR. Contact an administrator if something is wrong.
                    </p>
                </div>

                <!-- ---------------- editable details --------------------- -->
                <div class="dashboard-panel">
                    <h3 class="section-title"><i class="fas fa-user-pen"></i> Personal details</h3>
                    <form method="POST" action="profile.php">
                        <?php echo csrfField(); ?>
                        <input type="hidden" name="action" value="update_profile">

                        <div class="form-group">
                            <label>Full name *</label>
                            <input type="text" name="fullname" required value="<?php echo esc($me['fullname']); ?>">
                        </div>
                        <div class="form-group">
                            <label>Email *</label>
                            <input type="email" name="email" required value="<?php echo esc($me['email']); ?>">
                            <small>You log in with this address.</small>
                        </div>

                        <button type="submit" class="btn btn-primary">
                            <i class="fas fa-floppy-disk"></i> Save details
                        </button>
                    </form>
                </div>

                <!-- ---------------- password ----------------------------- -->
                <div class="dashboard-panel">
                    <h3 class="section-title"><i class="fas fa-lock"></i> Change password</h3>

                    <?php if (!empty($me['must_change_password'])): ?>
                        <div class="alert alert-error" style="margin-bottom:1rem;">
                            <i class="fas fa-triangle-exclamation"></i>
                            Anda masih menggunakan nombor kad pengenalan sebagai kata laluan.
                            Sila tukar kepada kata laluan sendiri sekarang.
                        </div>
                    <?php endif; ?>

                    <form method="POST" action="profile.php">
                        <?php echo csrfField(); ?>
                        <input type="hidden" name="action" value="change_password">

                        <div class="form-group">
                            <label>Current password *</label>
                            <input type="password" name="current_password" required autocomplete="current-password">
                        </div>
                        <div class="form-group">
                            <label>New password *</label>
                            <input type="password" name="new_password" id="pf-password" required
                                   minlength="<?php echo PW_MIN_LENGTH; ?>" autocomplete="new-password">
                        </div>
                        <div class="form-group">
                            <label>Confirm new password *</label>
                            <input type="password" name="confirm_password" id="pf-confirm" required
                                   minlength="<?php echo PW_MIN_LENGTH; ?>" autocomplete="new-password">
                        </div>
                        <?php echo passwordChecklist('pf-password', 'pf-confirm'); ?>

                        <button type="submit" class="btn btn-primary">
                            <i class="fas fa-key"></i> Update password
                        </button>
                    </form>
                </div>

            </div>
        </div>
    </main>
</div>
<?php echo passwordPolicyAssets(); ?>
</body>
</html>
