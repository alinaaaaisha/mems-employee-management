<?php
// login.php
require_once 'config.php';
require_once 'brand.php';
require_once 'password_policy.php';
require_once 'probation_lib.php';

// Check if any admin exists, if not redirect to register
if (!adminExists()) {
    redirect('register.php?first_user=1');
}

// Redirect if already logged in
if (isLoggedIn()) {
    redirect('dashboard.php');
}

$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $email = sanitizeInput($_POST['email'] ?? '');
    $password = $_POST['password'] ?? '';
    
    if (empty($email) || empty($password)) {
        $error = 'Please fill in all fields.';
    } else {
        $conn = getDBConnection();
        $stmt = $conn->prepare(
                "SELECT u.*, d.name AS department_name
                   FROM users u
              LEFT JOIN departments d ON u.department_id = d.id
                  WHERE u.email = ?"
            );
        $stmt->bind_param("s", $email);
        $stmt->execute();
        $result = $stmt->get_result();
        
        if ($result->num_rows === 1) {
            $user = $result->fetch_assoc();
            
            if (password_verify($password, $user['password'])) {
                $_SESSION['user_id'] = $user['id'];
                $_SESSION['employee_id'] = $user['employee_id'];
                $_SESSION['fullname'] = $user['fullname'];
                $_SESSION['email'] = $user['email'];
                $_SESSION['role'] = $user['role'];
                $_SESSION['department']    = $user['department_name'] ?? '';
                $_SESSION['department_id'] = $user['department_id'];
                $_SESSION['position'] = $user['position'];
                $_SESSION['leave_balance'] = $user['leave_balance'];
                $_SESSION['must_change_password'] = (int)($user['must_change_password'] ?? 0);

                // Pekerja baharu masih guna NRIC sebagai kata laluan.
                // Hantar terus ke profil supaya mereka boleh menukarnya.
                // Convert anyone whose probation fell due. Guarded to once a
                // day inside the function, and it never throws, so a slow or
                // failed check cannot block someone signing in.
                runProbationConfirmations($conn);

                if (!empty($_SESSION['must_change_password'])) {
                    redirect('profile.php');
                }

                redirect('dashboard.php');
            } else {
                $error = 'Invalid email or password.';
            }
        } else {
            $error = 'Invalid email or password.';
        }
        
        $stmt->close();
        $conn->close();
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Login - MEMS</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0-beta3/css/all.min.css">
    <link rel="stylesheet" href="style.css">
    <link rel="stylesheet" href="mems-modern.css">
</head>
<body>
    <div class="auth-container">
        <?php echo authPanel(); ?>
        <div class="auth-card">
            <a class="auth-back" href="index.php">
                <i class="fas fa-arrow-left"></i> Back to main page
            </a>
            <?php echo authHeader(); ?>

            <?php if (isset($_GET['logged_out'])): ?>
                <div class="alert alert-success">
                    <i class="fas fa-circle-check"></i> You have been signed out.
                </div>
            <?php endif; ?>
            <h2>Welcome Back</h2>
            <p class="subhead">Log in to your account</p>
            
            <?php if ($error): ?>
                <div class="alert alert-error"><?php echo $error; ?></div>
            <?php endif; ?>
            
            <form method="POST" action="login.php">
                <div class="input-group">
                    <i class="fas fa-envelope"></i>
                    <input type="email" name="email" placeholder="Email address" value="<?php echo htmlspecialchars($_POST['email'] ?? ''); ?>" required>
                </div>
                <div class="input-group">
                    <i class="fas fa-lock"></i>
                    <input type="password" name="password" placeholder="Password" required>
                </div>
                <button type="submit" class="btn btn-primary">
                    <i class="fas fa-sign-in-alt"></i> Log In
                </button>
                <div class="auth-footer" style="justify-content: center;">
                    <a href="forgot.php">Forgot password?</a>
                </div>
                <p class="auth-return">
                    Need to return to the website? <a href="index.php">Main page</a>
                </p>
            </form>
        </div>
    </div>
<?php echo passwordPolicyAssets(); ?>
    <?php echo authFooter(); ?>

<script>
/* ---------------------------------------------------------------------
   Submit feedback.

   The form still posts normally: the button is only relabelled, never
   disabled, because a disabled submit button is omitted from the POST
   in some browsers and the login would silently fail. Guarded against
   double submission with a flag instead.
   --------------------------------------------------------------------- */
(function () {
  var form = document.querySelector('form[action="login.php"]');
  if (!form) { return; }
  var btn = form.querySelector('button[type="submit"]');
  var sent = false;

  form.addEventListener('submit', function (e) {
    if (sent) { e.preventDefault(); return; }
    // Let the browser's own required-field check run first
    if (typeof form.checkValidity === 'function' && !form.checkValidity()) { return; }
    sent = true;
    if (btn) {
      btn.classList.add('is-busy');
      btn.innerHTML = '<span class="spin"></span> Signing in...';
    }
  });
})();

<?php /* Sign-out is the same movement in reverse, so it feels paired. */ ?>
(function () {
  var reduce = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
  if (reduce) { return; }
  document.querySelectorAll('.auth-back, .auth-return a').forEach(function (a) {
    a.addEventListener('click', function (e) {
      if (e.metaKey || e.ctrlKey || e.shiftKey || e.button !== 0) { return; }
      e.preventDefault();
      var href = a.getAttribute('href');
      document.body.classList.add('auth-leaving');
      var went = false;
      function go() { if (!went) { went = true; window.location.href = href; } }
      setTimeout(go, 260);
      setTimeout(go, 1200);
    });
  });
})();
</script>
</body>
</html>