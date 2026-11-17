<?php
require_once 'config.php';
require_once 'notify_lib.php';
require_once 'helpers.php';
require_once 'roles.php';
require_once 'leave_lib.php';

requireLeaveApprover();

$admin = getCurrentUser();
$conn = getDBConnection();
ensureLeaveThreeStageSchema($conn);
$id = (int)($_GET['id'] ?? 0);

if ($id <= 0) {
    setFlash('error','Leave application not found.');
    redirect('manage_leaves.php');
}

list($scopeSql,$scopeTypes,$scopeParams) = departmentScopeClause($conn,'u.department_id');

$sql = "SELECT la.*, u.fullname emp_name, u.employee_id, u.role applicant_role,
               u.department_id, d.name department, u.position,
               lt.name type_name, lt.code type_code,
               e.fullname endorser_name, a.fullname acknowledger_name, r.fullname reviewer_name,
               c.fullname canceller_name
          FROM leave_applications la
          JOIN users u ON u.id=la.user_id
     LEFT JOIN departments d ON d.id=u.department_id
     LEFT JOIN leave_types lt ON lt.id=la.leave_type_id
     LEFT JOIN users e ON e.id=la.endorsed_by
     LEFT JOIN users a ON a.id=la.acknowledged_by
     LEFT JOIN users r ON r.id=la.reviewed_by
     LEFT JOIN users c ON c.id=la.cancelled_by
         WHERE la.id=?";
$types='i'; $params=[$id];
if($scopeSql!==''){ $sql.=" AND ".$scopeSql; $types.=$scopeTypes; foreach($scopeParams as $p)$params[]=$p; }

$stmt=$conn->prepare($sql); $stmt->bind_param($types,...$params); $stmt->execute();
$leave=$stmt->get_result()->fetch_assoc(); $stmt->close();

if(!$leave){
    setFlash('error','You do not have access to that leave application.');
    redirect('manage_leaves.php');
}

$canEnd=canEndorseLeave($conn,$leave);
$canAck=canAcknowledgeLeave($conn,$leave);
$canApp=canApproveLeaveApplication($conn,$leave);
$isSelf=(int)$leave['user_id']===(int)$admin['id'];
$stage=leaveStage($leave);
$canDecide=$canEnd||$canAck||$canApp;
// HR may cancel on an employee's behalf up to the day before it starts,
// including leave that is already approved. Their OWN leave they cancel
// from Leave History like everyone else - never from the approver side.
$canCancelOther=!$isSelf && currentRole()==='admin' && canCancelLeave($leave,$admin);

/* Smart workforce availability */
$headcount=0; $overlap=[];
if(!empty($leave['department_id'])){
    $s=$conn->prepare("SELECT COUNT(*) total FROM users WHERE department_id=? AND employment_status = 'active'");
    $s->bind_param("i",$leave['department_id']);$s->execute();$headcount=(int)($s->get_result()->fetch_assoc()['total']??0);$s->close();

    $s=$conn->prepare(
        "SELECT DISTINCT u.fullname, COALESCE(lt.name,REPLACE(la.leave_type,'_',' ')) leave_name,
                la.start_date,la.end_date
           FROM leave_applications la
           JOIN users u ON u.id=la.user_id
      LEFT JOIN leave_types lt ON lt.id=la.leave_type_id
          WHERE u.department_id=? AND la.user_id<>? AND la.status='approved'
            AND NOT(la.end_date < ? OR la.start_date > ?)
       ORDER BY la.start_date,u.fullname"
    );
    $s->bind_param("iiss",$leave['department_id'],$leave['user_id'],$leave['start_date'],$leave['end_date']);
    $s->execute();$overlap=$s->get_result()->fetch_all(MYSQLI_ASSOC);$s->close();
}
$away=count($overlap);
$availability=$headcount>0?round((max(0,$headcount-$away)/$headcount)*100):100;
$risk=$availability<60?'high':($availability<80?'medium':'low');

$conn->close();

function revInitials($name){
    $parts=preg_split('/\s+/',trim($name));$s='';
    foreach(array_slice($parts,0,2) as $p) if($p!=='')$s.=strtoupper(substr($p,0,1));
    return $s?:'U';
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Review Leave - MEMS</title>
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0-beta3/css/all.min.css">
<link rel="stylesheet" href="style.css"><link rel="stylesheet" href="admin.css"><link rel="stylesheet" href="ui-polish.css">
<style>
.review-grid{display:grid;grid-template-columns:minmax(0,1.25fr) minmax(300px,.75fr);gap:.85rem}
.person-banner{display:flex;align-items:center;gap:.8rem}.person-avatar{width:52px;height:52px;border-radius:50%;display:grid;place-items:center;background:var(--ui-purple-soft);color:var(--ui-purple);font-weight:850}
.person-banner h2{margin:0;font-size:1rem;color:var(--ui-text)}.person-banner p{margin:.18rem 0 0;color:var(--ui-muted);font-size:.64rem}
.detail-grid{display:grid;grid-template-columns:repeat(3,1fr);gap:.55rem;margin-top:.85rem}.detail-box{padding:.7rem;border:1px solid #edf0f4;border-radius:10px}.detail-box span{display:block;font-size:.54rem;color:#9ba2b1}.detail-box strong{display:block;font-size:.68rem;color:#424a5b;margin-top:.13rem}
.reason-box{margin-top:.7rem;padding:.8rem;border-radius:11px;background:#fafbfe;border:1px solid #edf0f4}.reason-box span{font-size:.57rem;color:#969dad}.reason-box p{font-size:.7rem;color:#50596a;line-height:1.55;margin:.3rem 0 0}
.timeline{position:relative;padding-left:25px}.timeline:before{content:"";position:absolute;left:8px;top:8px;bottom:8px;width:2px;background:#e5e8ef}.event{position:relative;padding-bottom:.9rem}.dot{position:absolute;left:-22px;top:3px;width:11px;height:11px;border-radius:50%;background:#cfd4de;box-shadow:0 0 0 4px #f4f5f8}.event.done .dot{background:var(--ui-green);box-shadow:0 0 0 4px var(--ui-green-soft)}.event.current .dot{background:var(--ui-orange);box-shadow:0 0 0 4px var(--ui-orange-soft)}.event strong{display:block;font-size:.68rem;color:#3a4252}.event small{display:block;font-size:.57rem;color:#969dad;margin-top:.1rem}.event p{font-size:.61rem;color:#666f80;margin:.2rem 0 0}
.risk-card{padding:.9rem}.risk-card.low{background:#f3fbf6;border-color:#d7efdf}.risk-card.medium{background:#fffaf0;border-color:#f1e2bd}.risk-card.high{background:#fff3f4;border-color:#f2ced2}.risk-top{display:flex;justify-content:space-between;align-items:center}.risk-top strong{font-size:.75rem}.risk-badge{padding:.25rem .45rem;border-radius:999px;font-size:.56rem;font-weight:850;text-transform:uppercase}.low .risk-badge{background:var(--ui-green-soft);color:#28744d}.medium .risk-badge{background:var(--ui-orange-soft);color:#9e6b19}.high .risk-badge{background:var(--ui-red-soft);color:#a43d47}.availability{font-size:1.65rem;font-weight:800;color:var(--ui-text);margin-top:.6rem}.risk-card p{font-size:.62rem;color:#727a8b;line-height:1.5}
.overlap-list{margin-top:.6rem}.overlap{padding:.55rem 0;border-top:1px solid rgba(0,0,0,.06);font-size:.61rem;color:#5d6575}
/* Self-contained so a stale style.css on another machine cannot hide it.
   Class names are new for the same reason - nothing inherited to clash. */
.mems-confirm{display:none;margin-top:.7rem;padding:.75rem;border:1px solid #cddcf5;border-left:4px solid #2468e8;border-radius:11px;background:#f4f8ff}
.mems-confirm.show{display:block}
.mems-confirm.danger{border-color:#f2ced2;border-left-color:#df4764;background:#fff5f6}
.mems-confirm-text{margin:0 0 .6rem;font-size:.66rem;line-height:1.55;color:#3c4557}
.mems-confirm-actions{display:flex;gap:.45rem;flex-wrap:wrap}
.decision-card{padding:1rem}.decision-card textarea{width:100%;min-height:95px;border:1px solid #dfe3eb;border-radius:10px;padding:.68rem;font:inherit;font-size:.68rem;resize:vertical}.decision-actions{display:flex;gap:.5rem;flex-wrap:wrap;margin-top:.65rem}
@media(max-width:950px){.review-grid{grid-template-columns:1fr}.detail-grid{grid-template-columns:repeat(2,1fr)}}@media(max-width:600px){.detail-grid{grid-template-columns:1fr}}
</style>
    <link rel="stylesheet" href="mems-modern.css">
</head>
<body>
<div class="app-container"><?php include 'sidebar.php'; ?>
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
<div><h1>Leave Approval Details</h1><p>Review the request, employee availability and approval history before deciding.</p></div>
<a class="ui-btn ui-btn-soft" href="manage_leaves.php"><i class="fas fa-arrow-left"></i> Back to requests</a>
</header>

<?php echo renderFlash(); ?>

<div class="review-grid">
<div>
<section class="ui-card ui-card-pad">
    <div class="person-banner">
        <div class="person-avatar"><?php echo esc(revInitials($leave['emp_name'])); ?></div>
        <div><h2><?php echo esc($leave['emp_name']); ?></h2><p><?php echo esc($leave['employee_id']); ?> · <?php echo esc($leave['department'] ?? 'No Department'); ?><?php if($leave['position']): ?> · <?php echo esc($leave['position']); ?><?php endif; ?></p></div>
        <span class="ui-status <?php echo esc($leave['status']); ?>" style="margin-left:auto"><?php echo esc(ucfirst($leave['status'])); ?></span>
    </div>

    <div class="detail-grid">
        <div class="detail-box"><span>Leave Type</span><strong><?php echo esc($leave['type_name'] ?? labelize($leave['leave_type'])); ?></strong></div>
        <div class="detail-box"><span>Start Date</span><strong><?php echo formatDate($leave['start_date'],'d M Y'); ?></strong></div>
        <div class="detail-box"><span>End Date</span><strong><?php echo formatDate($leave['end_date'],'d M Y'); ?></strong></div>
        <div class="detail-box"><span>Total Days</span><strong><?php echo formatDays($leave['total_days']); ?> day(s)</strong></div>
        <div class="detail-box"><span>Duration</span><strong><?php echo labelize($leave['day_portion']); ?></strong></div>
        <div class="detail-box"><span>Submitted</span><strong><?php echo formatDate($leave['created_at'],'d M Y, g:ia'); ?></strong></div>
    </div>

    <div class="reason-box"><span>Reason</span><p><?php echo nl2br(esc($leave['reason'] ?: 'No reason provided.')); ?></p></div>

    <?php if($leave['medical_certificate_path']): ?>
    <div style="margin-top:.7rem"><a class="ui-btn ui-btn-soft" target="_blank" rel="noopener" href="<?php echo esc($leave['medical_certificate_path']); ?>"><i class="fas fa-file-medical"></i> Open medical certificate</a></div>
    <?php endif; ?>
</section>

<section class="ui-card ui-card-pad" style="margin-top:.85rem">
    <div class="ui-section-title"><div><h2>Approval Timeline</h2><p>Trace every stage of this application.</p></div><div class="ui-icon"><i class="fas fa-route"></i></div></div>
    <div class="timeline">
        <div class="event done"><div class="dot"></div><strong>Application submitted</strong><small><?php echo formatDate($leave['created_at'],'d M Y, g:ia'); ?></small></div>

        <?php if($leave['endorsed_at']): ?>
        <div class="event done"><div class="dot"></div><strong>Supported by <?php echo esc($leave['endorser_name'] ?: 'Supporter'); ?></strong><small><?php echo formatDate($leave['endorsed_at'],'d M Y, g:ia'); ?></small></div>
        <?php elseif($stage['waiting'] && $leave['status']==='pending'): ?>
        <div class="event current"><div class="dot"></div><strong>Awaiting <?php echo esc(roleLabel($stage['waiting'])); ?></strong><small>Current workflow stage</small></div>
        <?php else: ?>
        <div class="event"><div class="dot"></div><strong>Support stage</strong><small>Not required / not completed</small></div>
        <?php endif; ?>

        <?php $wf=leaveWorkflow($leave['applicant_role'] ?? 'staff'); if($wf['acknowledger']): ?>
        <?php if(!empty($leave['acknowledged_at'])): ?>
        <div class="event done"><div class="dot"></div><strong>Acknowledged by <?php echo esc($leave['acknowledger_name'] ?: 'Manager'); ?></strong><small><?php echo formatDate($leave['acknowledged_at'],'d M Y, g:ia'); ?></small></div>
        <?php else: ?>
        <div class="event <?php echo $canAck?'current':''; ?>"><div class="dot"></div><strong>Acknowledgement by <?php echo esc(roleLabel($wf['acknowledger'])); ?></strong><small><?php echo $canAck?'Awaiting your acknowledgement':'Awaiting acknowledgement'; ?></small></div>
        <?php endif; endif; ?>
        <?php if($leave['reviewed_at']): ?>
        <div class="event done"><div class="dot"></div><strong><?php echo $leave['status']==='approved'?'Approved':'Rejected'; ?> by <?php echo esc($leave['reviewer_name'] ?: 'Approver'); ?></strong><small><?php echo formatDate($leave['reviewed_at'],'d M Y, g:ia'); ?></small><?php if($leave['status']==='rejected' && $leave['admin_remarks']): ?><p><?php echo esc($leave['admin_remarks']); ?></p><?php endif; ?></div>
        <?php elseif(in_array($leave['status'],['pending','endorsed'],true)): ?>
        <div class="event current"><div class="dot"></div><strong>Final decision pending</strong><small><?php echo $stage['waiting'] ? 'Waiting for '.esc(roleLabel($stage['waiting'])) : 'Awaiting approver'; ?></small></div>
        <?php endif; ?>

        <?php if($leave['status']==='cancelled'): ?>
        <div class="event"><div class="dot"></div><strong>Cancelled<?php
            // Name who did it - the employee themselves, or HR on their behalf.
            if (!empty($leave['canceller_name'])) {
                echo ' by ' . esc((int)($leave['cancelled_by'] ?? 0) === (int)$leave['user_id'] ? $leave['canceller_name'] . ' (applicant)' : $leave['canceller_name'] . ' (HR)');
            }
        ?></strong><?php if(!empty($leave['cancelled_at'])): ?><small><?php echo formatDate($leave['cancelled_at'],'d M Y, g:ia'); ?></small><?php endif; ?><?php if(!empty($leave['cancellation_remarks'])): ?><p><?php echo esc($leave['cancellation_remarks']); ?></p><?php endif; ?></div>
        <?php endif; ?>
    </div>
</section>
</div>

<aside>
<section class="ui-card risk-card <?php echo $risk; ?>">
    <div class="risk-top"><strong>Workforce Availability</strong><span class="risk-badge"><?php echo $risk; ?> risk</span></div>
    <div class="availability"><?php echo $availability; ?>%</div>
    <p><?php echo $away; ?> other employee(s) in the same department already have approved leave overlapping this request.</p>
    <?php if($overlap): ?><div class="overlap-list"><?php foreach(array_slice($overlap,0,5) as $o): ?><div class="overlap"><strong><?php echo esc($o['fullname']); ?></strong> · <?php echo esc($o['leave_name']); ?><br><?php echo formatDate($o['start_date'],'d M'); ?> – <?php echo formatDate($o['end_date'],'d M Y'); ?></div><?php endforeach; ?></div><?php endif; ?>
</section>

<section class="ui-card decision-card" style="margin-top:.85rem">
    <div class="ui-section-title"><div><h2>Your Decision</h2><p>Actions are still validated by the original MEMS backend.</p></div><div class="ui-icon"><i class="fas fa-gavel"></i></div></div>

    <?php if($isSelf): ?>
        <div class="ui-toast-note">You cannot approve or endorse your own leave application.</div>
    <?php elseif(!$canDecide && !$canCancelOther): ?>
        <div class="ui-toast-note">This request is currently with <?php echo $stage['waiting'] ? esc(roleLabel($stage['waiting'])) : 'another approval stage'; ?>.</div>
    <?php else: ?>
    <!-- Posts to manage_leaves.php, which holds the POST handler that
         checks authority, writes the decision and sends notifications.
         This previously pointed at global_search.php, so every endorse
         and approve was submitted to the search page: nothing was saved
         and the user landed on search results. -->
    <form method="POST" action="manage_leaves.php" id="decisionForm"
          data-subject="<?php echo esc($leave['emp_name'] . "'s " . formatDays($leave['total_days']) . ' day(s) of ' . ($leave['type_name'] ?? 'leave')); ?>">
        <?php echo csrfField(); ?>
        <input type="hidden" name="action" id="decisionAction" value="">
        <input type="hidden" name="leave_id" value="<?php echo (int)$leave['id']; ?>">
        <textarea name="admin_remarks" id="remarks" placeholder="<?php echo $canDecide ? 'Reason (required when rejecting or cancelling)' : 'Reason for cancelling (required)'; ?>"></textarea>
        <div class="decision-actions">
            <?php if($canEnd): ?><button type="button" class="ui-btn ui-btn-primary" data-action="endorse" data-label="support"><i class="fas fa-handshake"></i> Support</button><?php endif; ?>
            <?php if($canAck): ?><button type="button" class="ui-btn ui-btn-primary" data-action="acknowledge" data-label="acknowledge"><i class="fas fa-clipboard-check"></i> Acknowledge</button><?php endif; ?>
            <?php if($canApp): ?><button type="button" class="ui-btn ui-btn-success" data-action="approve" data-label="approve"><i class="fas fa-check"></i> Approve</button><?php endif; ?>
            <?php if($canDecide): ?><button type="button" class="ui-btn ui-btn-danger" data-action="reject" data-label="reject"><i class="fas fa-xmark"></i> Reject</button><?php endif; ?>
            <?php if($canCancelOther): ?><button type="button" class="ui-btn ui-btn-soft" data-action="cancel" data-label="cancel"><i class="fas fa-ban"></i> Cancel on employee's behalf</button><?php endif; ?>
        </div>

        <!-- Two-step confirmation, drawn into the page.
             This replaced confirm()/alert(). Those dialogs are suppressed
             outright in some browsers and in the in-app webviews people
             open the site from on their phones, and a suppressed confirm()
             returns false - so the click did nothing, silently, with no
             error to go looking for. A strip in the page cannot be
             suppressed by anything but CSS we control. -->
        <div class="mems-confirm" id="decisionConfirm">
            <p class="mems-confirm-text"></p>
            <div class="mems-confirm-actions">
                <button type="submit" class="ui-btn ui-btn-success" id="decisionYes">Confirm</button>
                <button type="button" class="ui-btn ui-btn-soft" id="decisionNo">Cancel</button>
            </div>
        </div>
    </form>
    <?php endif; ?>
</section>
</aside>
</div>
</div></main></div>
<script>
/* First click names the action and reveals the strip; the strip's own
   submit button sends the form. No browser dialog anywhere, so nothing
   the browser does to dialogs can swallow the click. */
(function () {
    var form = document.getElementById('decisionForm');
    if (!form) { return; }                       // viewer has no decision to make

    var strip   = document.getElementById('decisionConfirm');
    var text    = strip.querySelector('.mems-confirm-text');
    var yes     = document.getElementById('decisionYes');
    var no      = document.getElementById('decisionNo');
    var hidden  = document.getElementById('decisionAction');
    var remarks = document.getElementById('remarks');
    var subject = form.getAttribute('data-subject') || 'this leave application';

    form.querySelectorAll('[data-action]').forEach(function (btn) {
        btn.addEventListener('click', function (ev) {
            ev.preventDefault();
            var act   = btn.getAttribute('data-action');
            var label = btn.getAttribute('data-label') || act;

            strip.classList.remove('danger');

            // Rejecting or cancelling needs a reason - say so in the page,
            // not in an alert() the browser may never show.
            var needsReason = (act === 'reject' || act === 'cancel');
            if (needsReason && remarks.value.trim() === '') {
                hidden.value = '';
                text.innerHTML = '<strong>A reason is required to ' + label + '.</strong> '
                               + 'Write it in the box above, then press the button again.';
                yes.style.display = 'none';
                strip.classList.add('show', 'danger');
                remarks.focus();
                return;
            }

            hidden.value = act;
            text.innerHTML = 'You are about to <strong>' + label + '</strong> '
                           + subject.replace(/</g, '&lt;')
                           + '. This is recorded against your name. Continue?';
            yes.textContent   = 'Yes, ' + label;
            if (act === 'cancel') {
                text.innerHTML += ' The employee will see that HR cancelled it, with your reason'
                                + ' - and if it was approved, the days go back to their balance.';
            }
            yes.className     = 'ui-btn ' + (needsReason ? 'ui-btn-danger' : 'ui-btn-success');
            yes.style.display = '';
            if (needsReason) { strip.classList.add('danger'); }
            strip.classList.add('show');
            strip.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
        });
    });

    no.addEventListener('click', function (ev) {
        ev.preventDefault();
        hidden.value = '';
        strip.classList.remove('show', 'danger');
    });

    // Backstop: the strip's submit must never go out without an action,
    // or manage_leaves.php answers "Invalid request".
    form.addEventListener('submit', function (ev) {
        if (!hidden.value) { ev.preventDefault(); }
        else { yes.disabled = true; yes.textContent = 'Saving…'; }
    });
})();
</script>
</body></html>
