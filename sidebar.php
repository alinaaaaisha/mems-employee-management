<?php
// sidebar.php
if (!function_exists('canApproveLeave')) {
    require_once __DIR__ . '/roles.php';

}
// leave_lib.php holds leaveWorkflow(), which pendingLeaveForMe() needs to
// decide whose action an application is waiting on. Only the leave pages
// loaded it before, so on every other page the badge silently counted 0.
if (!function_exists('leaveWorkflow')) {
    require_once __DIR__ . '/leave_lib.php';
}
$user = getCurrentUser();
$unreadMemos = getUnreadMemosCount($user['id'] ?? 0);
$current_page = basename($_SERVER['PHP_SELF']);

// Profile photo for the rail. Opens and closes its own connection: this
// used to borrow $actionConn from the badge counters, which no longer
// exist now that the bell owns notifications.
$sidebarPhoto = '';
if (!empty($user['id'])) {
    try {
        $sbConn = getDBConnection();
        $ps = $sbConn->prepare("SELECT profile_photo FROM users WHERE id = ?");
        $ps->bind_param("i", $user['id']);
        $ps->execute();
        $sidebarPhoto = $ps->get_result()->fetch_assoc()['profile_photo'] ?? '';
        $ps->close();
        $sbConn->close();
    } catch (Throwable $e) {
        // A missing avatar must never take down every page on the system
        $sidebarPhoto = '';
    }
}
?>
<style>
/* ---------------------------------------------------------------------
   Sidebar-local styling.

   These rules live with the markup rather than in a stylesheet because
   the sidebar appears on every page, including ones that do not link
   admin.css. Keeping them here means the rail can never render
   unstyled.
   --------------------------------------------------------------------- */

/* --- logo ---------------------------------------------------------- */
.sidebar { overflow-x: hidden; }

.sidebar .sidebar-header {
    display: flex;
    flex-direction: column;
    align-items: center;
    text-align: center;
    overflow: hidden;
}

.sidebar .sidebar-header .sidebar-logo {
    display: block;
    width: 100%;
    max-width: 100%;
    padding: .25rem 0 .8rem;
    line-height: 0;
}

.sidebar .sidebar-header .sidebar-logo img {
    display: block;
    width: auto;
    max-width: 100%;
    max-height: 58px;
    height: auto;
    margin: 0 auto;
    object-fit: contain;

    /* The rail is a mid-dark taupe, so the dark logo is inverted to
       snow white. Delete these two lines if logoMCTL_Dash.png is
       already white. */
    filter: brightness(0) invert(1);
    opacity: .96;
}
.sidebar .sidebar-header .sidebar-logo:hover img { opacity: 1; }

.sidebar .sidebar-header .sidebar-sub {
    margin-top: .2rem;
    font-size: .7rem;
    letter-spacing: .12em;
    text-transform: uppercase;
    color: rgba(255,250,250,.6);
}

.sidebar-menu a { display: flex; align-items: center; gap: .6rem; }
.sidebar-menu a > span:first-of-type { flex: 1; }

@media (max-width: 900px) {
    .sidebar .sidebar-header .sidebar-logo img { max-height: 34px; }
}

/* ---------------------------------------------------------------------
   MOBILE DRAWER - label visibility

   Lives here rather than in style.css on purpose. This file is included
   by every page and its styles come after the linked stylesheets, so
   these rules win no matter which revision of style.css a given server
   happens to be running. Several old breakpoints (576px, 768px) turned
   the rail into a narrow icon-only strip and hid the menu text; in a
   drawer that is 84% of the screen there is room for words, and an
   unlabelled icon is a guessing game.
   --------------------------------------------------------------------- */
@media (max-width: 1024px) {
    .sidebar { width: 84% !important; max-width: 300px !important; }

    .sidebar-menu a span,
    .nav-group-toggle span {
        display: inline !important;
        flex: 1 1 auto !important;
        white-space: normal !important;
        overflow: visible !important;
        width: auto !important;
        font-size: .92rem;
    }

    .sidebar-menu a {
        display: flex !important;
        justify-content: flex-start !important;
        align-items: center !important;
        text-align: left !important;
        gap: .75rem !important;
        padding: .72rem .9rem !important;
        min-height: 44px;
    }
    .nav-sub a { padding-left: 2.6rem !important; }

    .sidebar-menu a i,
    .nav-group-toggle > i:first-child {
        flex: 0 0 18px !important;
        width: 18px !important;
        text-align: center !important;
    }

    .sidebar .sidebar-header .sidebar-sub { display: block !important; }
    .sidebar .sidebar-header .sidebar-logo img { max-width: 190px !important; max-height: 48px !important; }
}


/* ---------------------------------------------------------------------
   WIDE TABLES ON PHONES

   A nine-column table cannot fit a 390px screen. Two things here:

   1. Any .table-responsive scrolls sideways, as a safety net for every
      table in the system.
   2. Tables marked .stack-on-mobile stop being tables and become one
      card per row, each cell labelled from its data-label. Reading a
      leave record top to bottom beats dragging a table sideways and
      losing track of which column you are in.
   --------------------------------------------------------------------- */
@media (max-width: 760px) {

    .table-responsive {
        overflow-x: auto;
        -webkit-overflow-scrolling: touch;
    }

    table.stack-on-mobile,
    table.stack-on-mobile tbody,
    table.stack-on-mobile tr,
    table.stack-on-mobile td {
        display: block;
        width: 100%;
    }
    table.stack-on-mobile thead { display: none; }

    table.stack-on-mobile tbody tr {
        margin-bottom: .85rem;
        padding: .3rem .1rem;
        border: 1px solid #e6ecf3;
        border-radius: 12px;
        background: #fff;
    }
    table.stack-on-mobile tbody tr:hover { background: #fff; }

    table.stack-on-mobile td {
        display: flex;
        justify-content: space-between;
        align-items: flex-start;
        gap: 1rem;
        padding: .5rem .8rem !important;
        border: none !important;
        border-bottom: 1px solid #f2f5f9 !important;
        text-align: right;
    }
    table.stack-on-mobile td:last-child { border-bottom: none !important; }

    /* The column heading travels with the value */
    table.stack-on-mobile td::before {
        content: attr(data-label);
        flex: 0 0 auto;
        text-align: left;
        font-size: .7rem;
        font-weight: 800;
        letter-spacing: .04em;
        text-transform: uppercase;
        color: #8a97ab;
        padding-top: .1rem;
    }
    /* Cells with no label (the expanded trail) stay full width */
    table.stack-on-mobile td:not([data-label]) { display: block; text-align: left; }
    table.stack-on-mobile td:not([data-label])::before { content: none; }

    table.stack-on-mobile td.flow-cell { padding: .6rem !important; }

    /* Claims: the review trail is its own block, never inside the
       step row, and never wider than the card */
    .flow-wrap { overflow-x: auto; }
    .flow-track { padding-left: .2rem; }
    .flow-note { max-width: 100%; }
    .claim-review-btn { width: 100%; justify-content: center; }
}

</style>

<style>
.sidebar{display:flex!important;flex-direction:column!important}
.sidebar-menu{flex:1}
.sidebar-user-card{
 display:flex;align-items:center;gap:.6rem;margin:.8rem .4rem .35rem;padding:.65rem;
 background:#f6f9fe;border:1px solid #e5edf8;border-radius:14px
}
.sidebar-user-card img,.sidebar-user-fallback{
 width:38px;height:38px;border-radius:50%;object-fit:cover;flex:0 0 38px
}
.sidebar-user-fallback{display:grid;place-items:center;background:#e7f1ff;color:#2468e8;font-weight:900}
.sidebar-user-card strong{display:block;font-size:.68rem;color:#20345d;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;max-width:145px}
.sidebar-user-card small{display:block;font-size:.55rem;color:#7b8eac;margin-top:.1rem}
</style>

<button id="sidebarToggle" class="mobile-menu-btn" type="button" aria-label="Open menu"><i class="fas fa-bars"></i></button>
<div id="sidebarOverlay" class="mobile-sidebar-overlay"></div>
<!-- Distinct from the mobile #sidebarToggle above: that one slides the
     rail in as an overlay under 1024px, this one collapses it on the
     desktop layout. Sharing an id meant only the first was ever wired. -->
<button type="button" class="sidebar-toggle" id="railToggle"
        aria-label="Hide or show the menu" aria-expanded="true">
  <i class="fas fa-angle-double-left"></i>
</button>
<nav class="sidebar" id="appSidebar">
<button id="sidebarClose" class="mobile-sidebar-close" type="button" aria-label="Close menu"><i class="fas fa-times"></i></button>
    <div class="sidebar-header">
        <a href="dashboard.php" class="sidebar-logo">
            <img src="logoMCTL.png" alt="Micro-CTL Automation Sendirian Berhad">
        </a>
        <p class="sidebar-sub">Employee Management</p>
    </div>
    <ul class="sidebar-menu">
        <li><a href="dashboard.php" class="<?php echo $current_page === 'dashboard.php' ? 'active' : ''; ?>">
            <i class="fas fa-home"></i> <span>Dashboard</span>
        </a></li>

        <?php
        /* ---------------------------------------------------------------
           Grouped navigation.
           A group opens automatically when the page you are on lives
           inside it, so you never land on a page whose own menu entry is
           hidden. Otherwise the open/closed state is remembered per group.
           --------------------------------------------------------------- */
        $groups = [
            'leave' => [
                'label' => 'Leave', 'icon' => 'fa-calendar-alt',
                'items' => array_filter([
                    ['leave_apply.php',    'Apply Leave',    'fa-calendar-plus',     true],
                    ['leave_history.php',  'Leave History',  'fa-history', true],
                    ['leave_calendar.php', 'Leave Calendar', 'fa-calendar',          true],
                    ['manage_leaves.php',  'Manage Leaves',  'fa-tasks',             canApproveLeave()],
                    ['leave_review.php',   'Leave Review',   'fa-gavel',             false],
                ], fn($i) => $i[3]),
            ],
            'claims' => [
                'label' => 'Claims', 'icon' => 'fa-receipt',
                'items' => array_filter([
                    ['claims.php',        'My Claims',     'fa-file-invoice-dollar', true],
                    ['manage_claims.php', 'Manage Claims', 'fa-money-check-alt',  canManageClaims()],
                ], fn($i) => $i[3]),
            ],
            'memos' => [
                'label' => 'Memos', 'icon' => 'fa-envelope',
                'items' => array_filter([
                    ['memos.php',          'Memos',          'fa-envelope-open-text', true],
                    ['manage_memos.php',   'Manage Memos',   'fa-edit',               canPostMemos()],
                    ['memo_analytics.php', 'Memo Analytics', 'fa-chart-bar',       canPostMemos()],
                ], fn($i) => $i[3]),
            ],
            'admin' => [
                'label' => 'Administration', 'icon' => 'fa-shield-alt',
                'items' => array_filter([
                    ['manage_users.php',       'Manage Users',       'fa-users',   canViewUsers()],
                    ['manage_departments.php', 'Manage Departments', 'fa-sitemap', canManageDepartments()],
                ], fn($i) => $i[3]),
            ],
        ];

        foreach ($groups as $key => $g):
            if (empty($g['items'])) { continue; }
            $pages  = array_column($g['items'], 0);
            $isHere = in_array($current_page, $pages, true);
        ?>
            <li class="nav-group<?php echo $isHere ? ' open' : ''; ?>" data-group="<?php echo $key; ?>">
                <button type="button" class="nav-group-toggle" aria-expanded="<?php echo $isHere ? 'true' : 'false'; ?>">
                    <i class="fas <?php echo $g['icon']; ?>"></i>
                    <span><?php echo $g['label']; ?></span>
                    <i class="fas fa-chevron-down nav-chevron"></i>
                </button>
                <ul class="nav-sub">
                    <?php foreach ($g['items'] as $it): ?>
                        <li><a href="<?php echo $it[0]; ?>" class="<?php echo $current_page === $it[0] ? 'active' : ''; ?>">
                            <i class="fas <?php echo $it[2]; ?>"></i> <span><?php echo $it[1]; ?></span>
                        </a></li>
                    <?php endforeach; ?>
                </ul>
            </li>
        <?php endforeach; ?>

        <li><a href="profile.php" class="<?php echo $current_page === 'profile.php' ? 'active' : ''; ?>">
            <i class="fas fa-user"></i> <span>Profile</span>
        </a></li>
        <li><a href="logout.php" class="<?php echo $current_page === 'logout.php' ? 'active' : ''; ?>">
            <i class="fas fa-sign-out-alt"></i> <span>Logout</span>
        </a></li>
    </ul>

    <div class="sidebar-user-card">
        <?php if ($sidebarPhoto && is_file(__DIR__ . '/' . $sidebarPhoto)): ?>
            <img src="<?php echo htmlspecialchars($sidebarPhoto, ENT_QUOTES, 'UTF-8'); ?>" alt="">
        <?php else: ?>
            <div class="sidebar-user-fallback"><?php echo htmlspecialchars(strtoupper(substr($user['fullname'] ?? 'U',0,1))); ?></div>
        <?php endif; ?>
        <div>
            <strong><?php echo htmlspecialchars($user['fullname'] ?? 'User'); ?></strong>
            <small><?php echo htmlspecialchars(roleLabel($user['role'] ?? 'staff')); ?></small>
        </div>
    </div>
</nav>
<script>
/* MEMS_MOBILE_SIDEBAR_V2 */
(function () {
    const body = document.body;
    const toggle = document.getElementById('sidebarToggle');
    const close = document.getElementById('sidebarClose');
    const overlay = document.getElementById('sidebarOverlay');
    if (!toggle) return;

    function openMenu(){ body.classList.add('mobile-sidebar-open'); }
    function closeMenu(){ body.classList.remove('mobile-sidebar-open'); }

    toggle.addEventListener('click', openMenu);
    if (close) close.addEventListener('click', closeMenu);
    if (overlay) overlay.addEventListener('click', closeMenu);
    document.addEventListener('keydown', e => { if(e.key === 'Escape') closeMenu(); });
    document.querySelectorAll('.sidebar a').forEach(a => a.addEventListener('click', () => {
        if (window.innerWidth <= 1024) closeMenu();
    }));
    window.addEventListener('resize', () => {
        if (window.innerWidth > 1024) closeMenu();
    });
})();
</script>

<?php
/* ---------------------------------------------------------------------
   Sticky header and footer.
   Rendered here because sidebar.php is included by every page, so the
   bars appear system-wide without editing 30 files. They are fixed to
   the viewport, which is why .main-content gains matching padding.
   --------------------------------------------------------------------- */
$__tz  = new DateTimeZone('Asia/Kuala_Lumpur');
$__now = new DateTime('now', $__tz);
?>
<div class="app-topbar">
  <div class="app-topbar-left">
    <i class="fas fa-building"></i>
    <span>Micro-CTL Automation Sdn. Bhd.</span>
  </div>
  <div class="app-topbar-right">
    <i class="far fa-calendar"></i>
    <span id="kl-date"><?php echo $__now->format('l, d F Y'); ?></span>
    <span class="app-topbar-sep">&middot;</span>
    <i class="far fa-clock"></i>
    <span id="kl-time"><?php echo $__now->format('h:i:s A'); ?></span>
    <span class="app-topbar-tz">MYT</span>
  </div>
</div>

<div class="app-footerbar">
  <span>&copy; <?php echo $__now->format('Y'); ?> Micro-CTL Automation Sdn. Bhd. Hakcipta Terpelihara.</span>
  <span class="app-footerbar-right">MEMS &middot; Employee Management System</span>
</div>

<script>
/* Ticks the clock without reloading. Seeded from the server's
   Asia/Kuala_Lumpur time, then advanced locally, so the displayed time
   stays Malaysian even if the viewer's PC is set to another zone. */
(function () {
  // A Unix timestamp is absolute, so reading it back with getUTC*
  // would show UTC, not Malaysian time. Adding the zone offset to the
  // seed makes getUTC* return the KL wall clock instead, which keeps
  // the display correct no matter how the viewer's PC is configured.
  var seed = new Date(<?php echo ($__now->getTimestamp() + $__now->getOffset()) * 1000; ?>);
  var started = Date.now();
  var dEl = document.getElementById('kl-date');
  var tEl = document.getElementById('kl-time');
  if (!dEl || !tEl) { return; }

  var days   = ['Sunday','Monday','Tuesday','Wednesday','Thursday','Friday','Saturday'];
  var months = ['January','February','March','April','May','June','July',
                'August','September','October','November','December'];
  function pad(n) { return n < 10 ? '0' + n : '' + n; }

  function tick() {
    var t = new Date(seed.getTime() + (Date.now() - started));
    // getUTC* because the seed already carries the KL offset
    dEl.textContent = days[t.getUTCDay()] + ', ' + pad(t.getUTCDate()) + ' ' +
                      months[t.getUTCMonth()] + ' ' + t.getUTCFullYear();
    var h = t.getUTCHours(), ap = h >= 12 ? 'PM' : 'AM';
    h = h % 12; if (h === 0) { h = 12; }
    tEl.textContent = pad(h) + ':' + pad(t.getUTCMinutes()) + ':' + pad(t.getUTCSeconds()) + ' ' + ap;
  }
  tick();
  setInterval(tick, 1000);
})();
</script>

<script>
/* ---------------------------------------------------------------------
   Sidebar: collapsible groups and a hide/show toggle.

   Both states are kept in localStorage so they survive navigation. A
   toggle that resets on every page load is worse than no toggle, since
   the user has to re-do it after every click.
   --------------------------------------------------------------------- */
(function () {
  var KEY_HIDDEN = 'mems.sidebar.hidden';
  var KEY_GROUPS = 'mems.sidebar.groups';

  /* --- hide / show --- */
  var toggle = document.getElementById('railToggle');
  function applyHidden(hidden) {
    document.body.classList.toggle('sidebar-hidden', hidden);
    if (toggle) { toggle.setAttribute('aria-expanded', hidden ? 'false' : 'true'); }
  }
  var stored = null;
  try { stored = localStorage.getItem(KEY_HIDDEN); } catch (e) {}
  applyHidden(stored === '1');

  if (toggle) {
    toggle.addEventListener('click', function () {
      var nowHidden = !document.body.classList.contains('sidebar-hidden');
      applyHidden(nowHidden);
      try { localStorage.setItem(KEY_HIDDEN, nowHidden ? '1' : '0'); } catch (e) {}
    });
  }

  /* --- groups --- */
  var openGroups = {};
  try { openGroups = JSON.parse(localStorage.getItem(KEY_GROUPS) || '{}'); } catch (e) {}

  document.querySelectorAll('.nav-group').forEach(function (grp) {
    var key = grp.getAttribute('data-group');
    var btn = grp.querySelector('.nav-group-toggle');

    // A group containing the current page always opens, whatever was
    // stored - otherwise you land on a page you cannot see in the menu.
    if (!grp.classList.contains('open') && openGroups[key]) {
      grp.classList.add('open');
      if (btn) { btn.setAttribute('aria-expanded', 'true'); }
    }

    if (!btn) { return; }
    btn.addEventListener('click', function () {
      var isOpen = grp.classList.toggle('open');
      btn.setAttribute('aria-expanded', isOpen ? 'true' : 'false');
      openGroups[key] = isOpen;
      try { localStorage.setItem(KEY_GROUPS, JSON.stringify(openGroups)); } catch (e) {}
    });
  });
})();
</script>