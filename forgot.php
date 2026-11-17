<?php
// forgot.php
require_once 'config.php';
require_once 'brand.php';
require_once 'password_policy.php';
require_once 'mailer.php';

if (isLoggedIn()) {
    redirect('dashboard.php');
}

/** Minutes before the same account can be sent another temporary password. */
const RESET_COOLDOWN_MINUTES = 10;

/**
 * Adds users.password_reset_requested_at on first use, the same way the
 * leave pages upgrade their own table - no SQL file to forget to run.
 */
function ensurePasswordResetColumn(mysqli $conn)
{
    $r = $conn->query("SHOW COLUMNS FROM users LIKE 'password_reset_requested_at'");
    if ($r && $r->num_rows === 0) {
        $conn->query("ALTER TABLE users ADD COLUMN password_reset_requested_at DATETIME NULL");
    }
}

function resetRequestedRecently(array $user)
{
    if (empty($user['password_reset_requested_at'])) {
        return false;
    }
    return strtotime($user['password_reset_requested_at'])
         > time() - RESET_COOLDOWN_MINUTES * 60;
}

/**
 * Record a reset request for an address no account uses.
 *
 * Written straight into email_log rather than through mailSend(), because
 * mailSend() would try to DELIVER to the address - emailing a stranger
 * "no account found" is exactly the leak the on-screen message avoids.
 *
 * Uses status 'skipped' and event 'reset', values mailSend() already
 * writes, so this works whatever the column types are. The error_message
 * is what tells these rows apart from real resets.
 */
function logUnknownResetAttempt(mysqli $conn, $email)
{
    try {
        $ip      = substr($_SERVER['REMOTE_ADDR'] ?? 'unknown', 0, 45);
        $subject = 'Password reset: no matching account';
        $preview = '';
        $status  = 'skipped';
        $error   = 'No MEMS account uses this address. Requested from IP ' . $ip . '.';
        $type    = 'password';
        $event   = 'reset';
        $none    = null;

        $stmt = $conn->prepare(
            "INSERT INTO email_log
                (memo_id, recipient_id, recipient, subject, body_preview,
                 status, error_message, sent_by, related_type, related_id, event)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
        );
        $stmt->bind_param(
            "iisssssisis",
            $none, $none, $email, $subject, $preview,
            $status, $error, $none, $type, $none, $event
        );
        $stmt->execute();
        $stmt->close();
    } catch (Throwable $e) {
        // Logging must never change what the visitor sees - an error here
        // would itself reveal that the address was unknown.
    }
}

$error = '';
$success = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $email = sanitizeInput($_POST['email'] ?? '');
    
    if (empty($email)) {
        $error = 'Please enter your email address.';
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $error = 'Please enter a valid email address.';
    } else {
        $conn = getDBConnection();
        ensurePasswordResetColumn($conn);

        $stmt = $conn->prepare(
            "SELECT id, fullname, email, password_reset_requested_at
               FROM users WHERE email = ?"
        );
        $stmt->bind_param("s", $email);
        $stmt->execute();
        $result = $stmt->get_result();
        $user = $result->fetch_assoc();
        $stmt->close();

        // The same message is shown whether or not the address exists.
        //
        // The previous version replied "No account found with this email
        // address", which let anyone test addresses one by one to learn
        // who works here. It also PRINTED the reset link on screen, so
        // knowing a colleague's email address was enough to take over
        // their account. Both are fixed here.
        // Worded to be true in all three outcomes (sent now, sent within
        // the cooldown, unknown address) so none of them can be told apart.
        $success = 'If that email address is registered, a temporary password '
                 . 'has been sent to it. Please check your inbox and spam folder. '
                 . 'Only one is sent every ' . RESET_COOLDOWN_MINUTES . ' minutes, '
                 . 'so if you asked recently, use the one you already received.';

        if (!$user) {
            // Unregistered address. The screen says nothing different, but
            // HR gets a record: who typed what, from where, and when. A
            // single miss is usually a typo; a run of misses from one IP
            // is someone guessing addresses.
            logUnknownResetAttempt($conn, $email);

        } elseif (resetRequestedRecently($user)) {
            // Cooldown. Every request REPLACES the account password, so
            // without this anyone who knows a colleague's email could keep
            // pressing the button and lock them out indefinitely - each
            // press invalidating the temporary password sent a minute
            // before. The earlier email is still valid; nothing is changed.

        } else {
            // A temporary password rather than a link: it works even when
            // the machine reading the email cannot reach this server.
            $temp   = generateCompliantPassword();
            $hashed = password_hash($temp, PASSWORD_DEFAULT);

            $stmt = $conn->prepare(
                "UPDATE users
                    SET password = ?, must_change_password = 1,
                        reset_token = NULL, reset_token_expiry = NULL,
                        password_reset_requested_at = NOW()
                  WHERE id = ?"
            );
            $stmt->bind_param("si", $hashed, $user['id']);
            $stmt->execute();
            $stmt->close();

            // Never blocks the response, and never reveals the outcome -
            // reporting "email failed" would confirm the address exists.
            sendPasswordResetEmail($conn, $user, $temp, null, false);
        }

        $conn->close();
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Forgot Password - MEMS</title>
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
            <p class="subhead">We'll email you a temporary password</p>
            
            <?php if ($error): ?>
                <div class="alert alert-error"><?php echo $error; ?></div>
            <?php endif; ?>
            
            <?php if ($success): ?>
                <div class="alert alert-success"><?php echo $success; ?></div>
            <?php endif; ?>
            
            <form method="POST" action="forgot.php">
                <div class="input-group">
                    <i class="fas fa-envelope"></i>
                    <input type="email" name="email" placeholder="Your email address" value="<?php echo htmlspecialchars($_POST['email'] ?? ''); ?>" required>
                </div>
                <button type="submit" class="btn btn-primary">
                    <i class="fas fa-paper-plane"></i> Send Temporary Password
                </button>
                <div class="auth-footer">
                    <a href="login.php">← Back to login</a>
                </div>
            </form>
        </div>
    </div>
    <?php echo authFooter(); ?>
</body>
</html>