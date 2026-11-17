<?php
// reset_password.php
require_once 'config.php';
require_once 'brand.php';
require_once 'password_policy.php';

if (isLoggedIn()) {
    redirect('dashboard.php');
}

$error = '';
$success = '';
$token = $_GET['token'] ?? '';

if (empty($token)) {
    redirect('forgot.php');
}

$conn = getDBConnection();
$stmt = $conn->prepare("SELECT id, email, fullname FROM users WHERE reset_token = ? AND reset_token_expiry > NOW()");
$stmt->bind_param("s", $token);
$stmt->execute();
$result = $stmt->get_result();

if ($result->num_rows !== 1) {
    $error = 'Invalid or expired reset token. Please request a new password reset.';
    $validToken = false;
} else {
    $validToken = true;
    $user = $result->fetch_assoc();
}
$stmt->close();

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $validToken) {
    $newPassword = $_POST['password'] ?? '';
    $confirmPassword = $_POST['confirm_password'] ?? '';
    
    if (empty($newPassword) || empty($confirmPassword)) {
        $error = 'Please fill in both password fields.';
    } elseif (!empty($pwErrors = validatePassword($newPassword))) {
        $error = passwordErrorMessage($pwErrors);
    } elseif ($newPassword !== $confirmPassword) {
        $error = 'Passwords do not match.';
    } else {
        $hashedPassword = password_hash($newPassword, PASSWORD_DEFAULT);
        $stmt = $conn->prepare("UPDATE users SET password = ?, reset_token = NULL, reset_token_expiry = NULL WHERE id = ?");
        $stmt->bind_param("si", $hashedPassword, $user['id']);
        
        if ($stmt->execute()) {
            $success = 'Password has been reset successfully! You can now <a href="login.php" style="color: var(--rail); font-weight: 600;">login</a>.';
            $validToken = false;
        } else {
            $error = 'Failed to reset password. Please try again.';
        }
        $stmt->close();
    }
}
$conn->close();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Reset Password - MEMS</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0-beta3/css/all.min.css">
    <link rel="stylesheet" href="style.css">
    <link rel="stylesheet" href="mems-modern.css">
</head>
<body>
    <div class="auth-container">
        <?php echo authPanel(); ?>
        <div class="auth-card">
            <?php echo authHeader(); ?>
            <h2>Reset Password</h2>
            <p class="subhead">Enter your new password</p>
            
            <?php if ($error): ?>
                <div class="alert alert-error"><?php echo $error; ?></div>
            <?php endif; ?>
            
            <?php if ($success): ?>
                <div class="alert alert-success"><?php echo $success; ?></div>
            <?php endif; ?>
            
            <?php if ($validToken && !$success): ?>
                <form method="POST" action="reset_password.php?token=<?php echo htmlspecialchars($token); ?>">
                    <div class="input-group">
                        <i class="fas fa-lock"></i>
                        <input type="password" name="password" id="rst-password" placeholder="New password" required>
                    </div>
                    <div class="input-group">
                        <i class="fas fa-lock"></i>
                        <input type="password" name="confirm_password" id="rst-confirm" placeholder="Confirm new password" required>
                    </div>
                    <?php echo passwordChecklist('rst-password', 'rst-confirm'); ?>
                    <button type="submit" class="btn btn-primary">
                        <i class="fas fa-key"></i> Reset Password
                    </button>
                </form>
            <?php elseif (!$validToken && !$success): ?>
                <div class="alert alert-error">
                    Invalid or expired reset link. Please <a href="forgot.php" style="color: var(--rail); font-weight: 600;">request a new one</a>.
                </div>
            <?php endif; ?>
            
            <div class="auth-footer" style="justify-content: center; margin-top: 1rem;">
                <a href="login.php">← Back to login</a>
            </div>
        </div>
    </div>
<?php echo passwordPolicyAssets(); ?>
    <?php echo authFooter(); ?>
</body>
</html>