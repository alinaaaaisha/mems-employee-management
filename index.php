<?php
/**
 * index.php - public landing page.
 *
 * The first thing anyone hitting localhost/MEMS/ sees. Deliberately
 * public: it carries no employee data, so it needs no session. If the
 * visitor is already signed in the call to action changes rather than
 * redirecting, so a shared link never bounces someone unexpectedly.
 */
require_once 'config.php';
require_once 'helpers.php';   // esc() lives here - index.php called it without loading it
require_once 'brand.php';

$signedIn = isLoggedIn();
$year     = (new DateTime('now', new DateTimeZone('Asia/Kuala_Lumpur')))->format('Y');

$logo    = BRAND_LOGO;
$hasLogo = $logo !== '' && is_file(__DIR__ . '/' . $logo);

// Optional showcase image on the right. Same is_file guard used
// everywhere else: a missing file falls back rather than breaking.
$shot    = 'landing-preview.png';
$hasShot = is_file(__DIR__ . '/' . $shot);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>MEMS - Micro-CTL Automation Sdn. Bhd.</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0-beta3/css/all.min.css">
    <link rel="stylesheet" href="style.css">
    <link rel="stylesheet" href="landing.css">
</head>
<body class="landing-body">

<div class="landing-stage">
  <div class="landing-card">

    <section class="landing-copy">
      <?php if ($hasLogo): ?>
        <img class="landing-logo" src="<?php echo esc($logo); ?>" alt="<?php echo esc(BRAND_ALT); ?>">
      <?php else: ?>
        <div class="landing-logo-text">Micro-CTL Automation</div>
      <?php endif; ?>

      <p class="landing-eyebrow">Employee Management System</p>

      <h1 class="landing-title">People.<br>Process.<br>Progress.</h1>

      <p class="landing-sub">
        One secure workplace for employee leave applications, medical
        certificate claims and company memos.
      </p>

      <div class="landing-actions">
        <?php if ($signedIn): ?>
          <a class="landing-btn" href="dashboard.php">
            <i class="fas fa-gauge-high"></i> Go to Dashboard
          </a>
          <a class="landing-btn ghost" href="logout.php">Sign out</a>
        <?php else: ?>
          <a class="landing-btn" href="login.php">
            <i class="fas fa-right-to-bracket"></i> Log In to MEMS
          </a>
        <?php endif; ?>
      </div>

      <ul class="landing-points">
        <li><i class="fas fa-calendar-check"></i> Leave applications with a clear approval chain</li>
        <li><i class="fas fa-file-medical"></i> Medical certificate and expense claims</li>
        <li><i class="fas fa-bullhorn"></i> Company memos delivered to the right people</li>
      </ul>

      <p class="landing-copyright">
        &copy; <?php echo $year; ?> Micro-CTL Automation Sdn. Bhd. Hakcipta Terpelihara.
      </p>
    </section>

    <section class="landing-visual">
      <?php if ($hasShot): ?>
        <img src="<?php echo esc($shot); ?>" alt="A preview of the MEMS dashboard">
      <?php else: ?>
        <div class="landing-visual-placeholder">
          <div class="lv-chrome"><span></span><span></span><span></span></div>
          <div class="lv-body">
            <div class="lv-rail"></div>
            <div class="lv-main">
              <div class="lv-bar"></div>
              <div class="lv-tiles"><i></i><i></i><i></i></div>
              <div class="lv-block"></div>
              <div class="lv-block short"></div>
            </div>
          </div>
          <p class="lv-note">
            Add <code>landing-preview.png</code> to the MEMS folder to show a
            real screenshot here.
          </p>
        </div>
      <?php endif; ?>
    </section>

  </div>
</div>


<script>
/* ---------------------------------------------------------------------
   Plays the exit before following the link.

   Navigation is never blocked on the animation finishing: a timer
   fires the redirect regardless, so a dropped animation event or a
   browser that ignores transitionend can't strand someone on the
   landing page.
   --------------------------------------------------------------------- */
(function () {
  var reduce = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;

  document.querySelectorAll('.landing-btn[href$="login.php"], .landing-btn[href$="dashboard.php"]')
    .forEach(function (btn) {
      btn.addEventListener('click', function (e) {
        if (reduce || e.metaKey || e.ctrlKey || e.shiftKey || e.button !== 0) { return; }
        e.preventDefault();
        var href = btn.getAttribute('href');

        btn.classList.add('is-busy');
        btn.innerHTML = '<span class="spin"></span> Opening...';
        document.body.classList.add('lp-leaving');

        var went = false;
        function go() { if (!went) { went = true; window.location.href = href; } }
        setTimeout(go, 280);      // matches the exit transition
        setTimeout(go, 1200);     // hard fallback, whatever happens
      });
    });
})();
</script>
</body>
</html>