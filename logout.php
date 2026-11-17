<?php
/**
 * logout.php - Sign out, with confirmation.
 *
 * GET  shows a confirmation page.
 * POST performs the sign-out.
 *
 * WHY A PAGE RATHER THAN A POPUP: a browser dialog is dismissed by
 * reflex and is easy to miss on mobile. A page also lets us destroy the
 * session on POST only, so a stray link, a prefetch, or a bookmarked
 * URL cannot sign someone out without a deliberate click.
 */
require_once 'config.php';
require_once 'helpers.php';
require_once 'brand.php';

// Not signed in? Nothing to confirm.
if (!isLoggedIn()) {
    redirect('login.php');
}

$user = getCurrentUser();

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['confirm'] ?? '') === 'yes') {

    if (!verifyCsrf()) {
        setFlash('error', 'Your session expired. Please try again.');
        redirect('logout.php');
    }

    $_SESSION = [];

    // Clear the session cookie as well, or the browser keeps sending a
    // stale identifier that a new session would reuse.
    if (ini_get('session.use_cookies')) {
        $p = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000,
                  $p['path'], $p['domain'], $p['secure'], $p['httponly']);
    }

    session_destroy();
    redirect('login.php?logged_out=1');
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Sign out - MEMS</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0-beta3/css/all.min.css">
    <link rel="stylesheet" href="style.css">
    <style>
    .logout-actions { display: flex; gap: 0.7rem; margin-top: 1.4rem; }
    .logout-actions .btn { width: 100%; }
    .btn-quiet {
        background: #fff;
        color: var(--ink);
        border: 1px solid var(--line);
    }
    .btn-quiet:hover { background: var(--surface-alt); }
    .logout-who {
        padding: 0.9rem 1rem;
        background: var(--surface-alt);
        border: 1px solid var(--line);
        border-radius: 10px;
        text-align: left;
        font-size: 0.9rem;
        color: var(--ink);
    }
    .logout-who span { display: block; font-size: 0.78rem; color: var(--muted); margin-top: 0.2rem; }
    </style>
    <link rel="stylesheet" href="mems-modern.css">
</head>
<body>
<div class="auth-container">
        <?php echo authPanel(); ?>
    <div class="auth-card">
        <?php echo authHeader(); ?>

        <h2>Sign out?</h2>
        <p class="subtitle">You will need to sign in again to continue.</p>

        <div class="logout-who">
            <i class="fas fa-user"></i> <?php echo esc($user['fullname']); ?>
            <span><?php echo esc($user['employee_id']); ?> &middot; <?php echo esc($user['email']); ?></span>
        </div>

        <form method="POST" action="logout.php">
            <?php echo csrfField(); ?>
            <input type="hidden" name="confirm" value="yes">
            <div class="logout-actions">
                <a href="dashboard.php" class="btn btn-quiet">
                    <i class="fas fa-arrow-left"></i> Go back
                </a>
                <button type="submit" class="btn btn-primary">
                    <i class="fas fa-sign-out-alt"></i> Yes, sign out
                </button>
            </div>
        </form>
    </div>
</div>
    <?php echo authFooter(); ?>
</body>
</html>
