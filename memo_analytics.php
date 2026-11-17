<?php
require_once 'config.php';
require_once 'helpers.php';
require_once 'roles.php';

if (!isLoggedIn()) {
    redirect('login.php');
}

if (!isAdmin()) {
    setFlash('error', 'You do not have permission to access Memo Analytics.');
    redirect('dashboard.php');
}
$conn=getDBConnection();
$sql="SELECT m.id,m.title,m.priority,m.created_at,m.target_role,d.name target_department,
             COUNT(DISTINCT mrs.user_id) read_count,
             (SELECT COUNT(*) FROM users u
               WHERE u.employment_status = 'active'
                 AND (m.target_role='all' OR u.role=m.target_role)
                 AND (m.target_department_id IS NULL OR u.department_id=m.target_department_id)) audience
        FROM memos m
   LEFT JOIN departments d ON d.id=m.target_department_id
   LEFT JOIN memo_read_status mrs ON mrs.memo_id=m.id
    GROUP BY m.id
    ORDER BY m.created_at DESC";
$res=$conn->query($sql);$rows=$res?$res->fetch_all(MYSQLI_ASSOC):[];$conn->close();
?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Memo Analytics - MEMS</title>
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0-beta3/css/all.min.css">
<link rel="stylesheet" href="style.css"><link rel="stylesheet" href="admin.css"><link rel="stylesheet" href="ui-polish.css">
<style>
.analytics-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:.75rem}
.memo-stat{padding:1rem}.memo-stat-head{display:flex;justify-content:space-between;gap:.7rem}.memo-stat h3{font-size:.78rem;margin:0;color:#303746}.memo-stat p{font-size:.58rem;color:#949baa;margin:.25rem 0 0}
.percent{font-size:1.15rem;font-weight:850;color:#6657dc}.progress{height:8px;background:#ececf3;border-radius:999px;overflow:hidden;margin:.75rem 0 .45rem}.progress span{display:block;height:100%;background:#6657dc;border-radius:999px}
.read-line{display:flex;justify-content:space-between;font-size:.6rem;color:#737b8c}
@media(max-width:750px){.analytics-grid{grid-template-columns:1fr}}
</style>    <link rel="stylesheet" href="mems-modern.css">
</head><body><div class="app-container"><?php include 'sidebar.php'; ?><main class="main-content"><div class="ui-page">
<header class="ui-page-header"><div><h1>Memo Read Analytics</h1><p>See whether important company announcements are reaching employees.</p></div><a class="ui-btn ui-btn-primary" href="manage_memos.php"><i class="fas fa-plus"></i> Manage Memos</a></header>
<div class="analytics-grid">
<?php if(!$rows): ?><div class="ui-card ui-empty"><i class="fas fa-chart-simple"></i>No memo analytics available yet.</div><?php endif; ?>
<?php foreach($rows as $r): $aud=(int)$r['audience'];$read=(int)$r['read_count'];$pct=$aud?min(100,round($read/$aud*100)):0; ?>
<article class="ui-card memo-stat"><div class="memo-stat-head"><div><h3><?php echo esc($r['title']); ?></h3><p><?php echo formatDate($r['created_at'],'d M Y'); ?> · <?php echo esc(labelize($r['priority'])); ?> priority</p></div><div class="percent"><?php echo $pct; ?>%</div></div>
<div class="progress"><span style="width:<?php echo $pct; ?>%"></span></div>
<div class="read-line"><span><i class="fas fa-check-double"></i> <?php echo $read; ?> read</span><span><?php echo $aud; ?> target employee(s)</span></div></article>
<?php endforeach; ?>
</div></div></main></div></body></html>
