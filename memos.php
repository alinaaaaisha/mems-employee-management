<?php
// memos.php - Staff view: read memos addressed to you
require_once 'config.php';
require_once 'notify_lib.php';
require_once 'helpers.php';
require_once 'roles.php';

requireLogin();

$user   = getCurrentUser();
$conn   = getDBConnection();
$deptId = $user['department_id'] ?? null;

// =====================================================================
// Mark as read
// =====================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    if (!verifyCsrf()) {
        setFlash('error', 'Your session expired. Please try again.');
        redirect('memos.php');
    }

    $action = $_POST['action'] ?? '';

    if ($action === 'mark_read' || $action === 'mark_all_read') {
        try {
            if ($action === 'mark_all_read') {
                // Only memos this user can actually see, and not expired
                $stmt = $conn->prepare(
                    "INSERT INTO memo_read_status (memo_id, user_id, is_read, read_at)
                     SELECT m.id, ?, 1, NOW()
                       FROM memos m
                      WHERE (m.target_role = 'all' OR m.target_role = ?)
                        AND (m.target_department_id IS NULL OR m.target_department_id = ?)
                        AND (m.expires_on IS NULL OR m.expires_on >= CURDATE())
                     ON DUPLICATE KEY UPDATE is_read = 1, read_at = NOW()"
                );
                $stmt->bind_param("isi", $user['id'], $user['role'], $deptId);
                $stmt->execute();
                $stmt->close();
                setFlash('success', 'All memos marked as read.');
            } else {
                $memo_id = (int) ($_POST['memo_id'] ?? 0);
                // UNIQUE(memo_id, user_id) is what makes this an update
                // rather than a duplicate row on every click.
                $stmt = $conn->prepare(
                    "INSERT INTO memo_read_status (memo_id, user_id, is_read, read_at)
                     VALUES (?, ?, 1, NOW())
                     ON DUPLICATE KEY UPDATE is_read = 1, read_at = NOW()"
                );
                $stmt->bind_param("ii", $memo_id, $user['id']);
                $stmt->execute();
                $stmt->close();
            }
        } catch (Throwable $e) {
            setFlash('error', 'Could not update read status: ' . $e->getMessage());
        }
        redirect('memos.php' . (isset($_POST['sort']) ? '?sort=' . urlencode($_POST['sort']) : ''));
    }
}

// =====================================================================
// Sorting
// =====================================================================
$sort = $_GET['sort'] ?? 'latest';
if (!in_array($sort, ['latest', 'urgent', 'unread'], true)) {
    $sort = 'latest';
}

$orderBy = [
    // FIELD() puts urgent first, then high, normal, low - alphabetical
    // ordering would give high, low, normal, urgent, which is meaningless
    'urgent' => "FIELD(m.priority,'urgent','high','normal','low'), m.created_at DESC",
    'unread' => "is_read ASC, m.created_at DESC",
    'latest' => "m.created_at DESC",
][$sort];

// =====================================================================
// Memos addressed to this user, excluding expired ones
// =====================================================================
$stmt = $conn->prepare(
    "SELECT m.*, u.fullname AS author,
            d.name AS target_department,
            COALESCE(mrs.is_read, 0) AS is_read,
            mrs.read_at
       FROM memos m
       JOIN users u ON m.created_by = u.id
  LEFT JOIN departments d ON m.target_department_id = d.id
  LEFT JOIN memo_read_status mrs ON mrs.memo_id = m.id AND mrs.user_id = ?
      WHERE (m.target_role = 'all' OR m.target_role = ?)
        AND (m.target_department_id IS NULL OR m.target_department_id = ?)
        AND (m.expires_on IS NULL OR m.expires_on >= CURDATE())
   ORDER BY " . $orderBy
);
$stmt->bind_param("isi", $user['id'], $user['role'], $deptId);
$stmt->execute();
$memos = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();

$unread = 0;
foreach ($memos as $m) {
    if (!$m['is_read']) { $unread++; }
}

$conn->close();
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Memos - MEMS</title>
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0-beta3/css/all.min.css">
<link rel="stylesheet" href="style.css">
<link rel="stylesheet" href="admin.css">
<link rel="stylesheet" href="ui-polish.css">
<style>
.memo-layout{display:grid;grid-template-columns:270px minmax(0,1fr);gap:.9rem}
.memo-summary{padding:1rem;position:sticky;top:1rem;align-self:start}
.memo-summary .big-number{font-size:2rem;font-weight:750;color:var(--ui-text);line-height:1}
.memo-summary .label{font-size:.66rem;color:var(--ui-muted);margin-top:.25rem}
.memo-summary-block{padding:.85rem 0;border-bottom:1px solid #eef0f4}.memo-summary-block:last-child{border-bottom:0}
.memo-filter-links{display:grid;gap:.38rem;margin-top:.55rem}
.memo-filter-links a{padding:.58rem .65rem;border-radius:9px;color:#666e7f;text-decoration:none;font-size:.68rem;font-weight:700}
.memo-filter-links a.active,.memo-filter-links a:hover{background:var(--ui-purple-soft);color:var(--ui-purple)}
.memo-list{display:grid;gap:.72rem}
.memo-item{padding:1rem;position:relative;overflow:hidden}
.memo-item::before{content:"";position:absolute;left:0;top:0;bottom:0;width:4px;background:#dfe3eb}
.memo-item.unread::before{background:var(--ui-purple)}.memo-item.urgent::before{background:var(--ui-red)}.memo-item.high::before{background:var(--ui-orange)}
.memo-item-top{display:flex;align-items:flex-start;justify-content:space-between;gap:.8rem}
.memo-item h3{margin:0;font-size:.9rem;color:var(--ui-text)}
.memo-meta{display:flex;flex-wrap:wrap;gap:.7rem;margin-top:.45rem;color:var(--ui-muted);font-size:.61rem}
.memo-content{margin-top:.8rem;color:#5c6474;font-size:.72rem;line-height:1.65;white-space:pre-wrap}
.memo-actions{display:flex;justify-content:space-between;align-items:center;gap:.7rem;margin-top:.85rem;padding-top:.7rem;border-top:1px solid #eef0f4}
.priority-tag{padding:.25rem .45rem;border-radius:999px;font-size:.57rem;font-weight:850;text-transform:uppercase}
.priority-tag.low,.priority-tag.normal{background:#f2f3f6;color:#687080}.priority-tag.high{background:var(--ui-orange-soft);color:#a96f13}.priority-tag.urgent{background:var(--ui-red-soft);color:#ac404b}
.read-state{font-size:.61rem;color:var(--ui-muted)}
.new-label{display:inline-flex;align-items:center;gap:.3rem;color:var(--ui-purple);font-size:.58rem;font-weight:850;margin-left:.35rem}
@media(max-width:900px){.memo-layout{grid-template-columns:1fr}.memo-summary{position:static}.memo-filter-links{grid-template-columns:repeat(3,1fr)}}
</style>
    <link rel="stylesheet" href="mems-modern.css">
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

<div class="ui-page">
    <header class="ui-page-header">
        <div>
            <h1>Company Memos</h1>
            <p>Important updates and announcements sent to your role or department.</p>
        </div>
        <span class="ui-chip"><i class="fas fa-envelope"></i> <?php echo $unread; ?> unread</span>
    </header>

    <?php echo renderFlash(); ?>

    <div class="memo-layout">
        <aside class="ui-card memo-summary">
            <div class="memo-summary-block">
                <div class="big-number"><?php echo count($memos); ?></div>
                <div class="label">Active memos visible to you</div>
            </div>

            <div class="memo-summary-block">
                <strong style="font-size:.72rem;color:var(--ui-text)">Inbox view</strong>
                <div class="memo-filter-links">
                    <a href="memos.php?sort=latest" class="<?php echo $sort==='latest'?'active':''; ?>"><i class="fas fa-clock"></i> Latest</a>
                    <a href="memos.php?sort=unread" class="<?php echo $sort==='unread'?'active':''; ?>"><i class="fas fa-envelope"></i> Unread</a>
                    <a href="memos.php?sort=urgent" class="<?php echo $sort==='urgent'?'active':''; ?>"><i class="fas fa-triangle-exclamation"></i> Priority</a>
                </div>
            </div>

            <?php if ($unread > 0): ?>
            <div class="memo-summary-block">
                <form method="POST" action="memos.php">
                    <?php echo csrfField(); ?>
                    <input type="hidden" name="action" value="mark_all_read">
                    <input type="hidden" name="sort" value="<?php echo esc($sort); ?>">
                    <button class="ui-btn ui-btn-soft" style="width:100%" type="submit"><i class="fas fa-check-double"></i> Mark all read</button>
                </form>
            </div>
            <?php endif; ?>

            <div class="ui-toast-note">
                <i class="fas fa-circle-info"></i>
                Urgent and high-priority memos are highlighted so important notices are easier to spot.
            </div>
        </aside>

        <section class="memo-list">
            <?php if (empty($memos)): ?>
                <div class="ui-card ui-empty"><i class="fas fa-envelope-open"></i>No active memos for you right now.</div>
            <?php endif; ?>

            <?php foreach ($memos as $m): ?>
                <?php
                    $classes = [];
                    if (!$m['is_read']) $classes[]='unread';
                    if (in_array($m['priority'],['urgent','high'],true)) $classes[]=$m['priority'];
                ?>
                <article class="ui-card memo-item <?php echo implode(' ',$classes); ?>">
                    <div class="memo-item-top">
                        <div>
                            <h3>
                                <?php echo esc($m['title']); ?>
                                <?php if (!$m['is_read']): ?><span class="new-label"><i class="fas fa-circle"></i> NEW</span><?php endif; ?>
                            </h3>
                            <div class="memo-meta">
                                <span><i class="fas fa-user-tie"></i> <?php echo esc($m['author']); ?></span>
                                <span><i class="far fa-calendar"></i> <?php echo formatDate($m['created_at'],'d M Y, g:ia'); ?></span>
                                <?php if ($m['target_department']): ?><span><i class="fas fa-sitemap"></i> <?php echo esc($m['target_department']); ?></span><?php endif; ?>
                                <?php if ($m['expires_on']): ?><span><i class="fas fa-hourglass-end"></i> Until <?php echo formatDate($m['expires_on'],'d M Y'); ?></span><?php endif; ?>
                            </div>
                        </div>
                        <span class="priority-tag <?php echo esc($m['priority']); ?>"><?php echo labelize($m['priority']); ?></span>
                    </div>

                    <div class="memo-content"><?php echo esc($m['content']); ?></div>

                    <?php if ($m['attachment_path']): ?>
                        <div style="margin-top:.65rem"><a class="ui-btn ui-btn-soft" target="_blank" rel="noopener" href="<?php echo esc($m['attachment_path']); ?>"><i class="fas fa-paperclip"></i> Open attachment</a></div>
                    <?php endif; ?>

                    <div class="memo-actions">
                        <span class="read-state">
                            <?php echo $m['is_read'] ? '<i class="fas fa-check-double"></i> Read' : '<i class="far fa-envelope"></i> Not read yet'; ?>
                        </span>
                        <?php if (!$m['is_read']): ?>
                        <form method="POST" action="memos.php">
                            <?php echo csrfField(); ?>
                            <input type="hidden" name="action" value="mark_read">
                            <input type="hidden" name="memo_id" value="<?php echo (int)$m['id']; ?>">
                            <input type="hidden" name="sort" value="<?php echo esc($sort); ?>">
                            <button class="ui-btn ui-btn-primary" type="submit"><i class="fas fa-check"></i> Acknowledge / Mark read</button>
                        </form>
                        <?php endif; ?>
                    </div>
                </article>
            <?php endforeach; ?>
        </section>
    </div>
</div>
</main>
</div>
</body>
</html>
