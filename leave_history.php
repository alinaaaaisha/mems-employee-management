<?php
// leave_history.php
require_once 'config.php';
require_once 'notify_lib.php';
require_once 'helpers.php';
require_once 'claims_lib.php';
require_once 'leave_lib.php';
require_once 'mailer.php';

if (!isLoggedIn()) {
    redirect('login.php');
}

$user = getCurrentUser();
$conn = getDBConnection();
ensureLeaveThreeStageSchema($conn);

// =====================================================================
// Cancel own leave  (POST -> redirect -> GET, so refresh is safe)
// =====================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    if (!verifyCsrf()) {
        setFlash('error', 'Your session expired. Please try again.');
        redirect('leave_history.php');
    }

    $leaveId = (int) ($_POST['leave_id'] ?? 0);
    if (($_POST['action'] ?? '') !== 'cancel_leave' || $leaveId <= 0) {
        setFlash('error', 'Invalid request.');
        redirect('leave_history.php');
    }

    $stmt = $conn->prepare(
        "SELECT la.*, u.role AS applicant_role, lt.name AS type_name
           FROM leave_applications la
           JOIN users u ON u.id = la.user_id
      LEFT JOIN leave_types lt ON lt.id = la.leave_type_id
          WHERE la.id = ?"
    );
    $stmt->bind_param("i", $leaveId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    // Every rule is checked again here. The Cancel button being hidden on
    // a row is presentation - a forged POST would not care.
    if (!$row || (int) $row['user_id'] !== (int) $user['id']) {
        // Same message whether it doesn't exist or belongs to someone else,
        // so this form can't be used to probe other people's applications.
        setFlash('error', 'That leave application could not be found.');
    } elseif (in_array($row['status'], ['rejected', 'cancelled'], true)) {
        setFlash('error', 'That application is already ' . $row['status'] . '.');
    } elseif (!canCancelLeave($row, $user)) {
        setFlash('error', 'This leave has already started, so it can no longer be '
            . 'cancelled here. Please contact HR.');
    } else {
        // syncAnnualLeaveBalance() inside this call also refreshes
        // $_SESSION['leave_balance'] for the signed-in user, so no other
        // session helper is needed (and none is loaded on this page).
        cancelLeaveApplication($conn, $row, $user);

        // Confirmation to the employee, with HR and the Director copied -
        // an approved absence that is no longer happening is something
        // HR needs to know about. Never allowed to undo the cancellation.
        try {
            sendLeaveNotification($conn, $row, 'cancelled', $user['id']);
        } catch (Throwable $e) {
        }
        setFlash('success', ($row['type_name'] ?: 'Leave') . ' from '
            . date('d M Y', strtotime($row['start_date'])) . ' has been cancelled'
            . ($row['status'] === 'approved' ? ' and the days returned to your balance.' : '.'));
    }
    redirect('leave_history.php');
}

// Get all leave applications
$stmt = $conn->prepare("SELECT la.*, lt.name AS type_name, lt.code AS type_code, u.role AS applicant_role, e.fullname AS endorser_name, a.fullname AS acknowledger_name, r.fullname AS reviewer_name, c.fullname AS canceller_name FROM leave_applications la JOIN users u ON la.user_id = u.id LEFT JOIN leave_types lt ON la.leave_type_id = lt.id LEFT JOIN users e ON la.endorsed_by = e.id LEFT JOIN users a ON la.acknowledged_by = a.id LEFT JOIN users r ON la.reviewed_by = r.id LEFT JOIN users c ON la.cancelled_by = c.id WHERE la.user_id = ? ORDER BY la.created_at DESC");
$stmt->bind_param("i", $user['id']);
$stmt->execute();
$leaves = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();
$conn->close();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Leave History - MEMS</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0-beta3/css/all.min.css">
    <link rel="stylesheet" href="style.css">
    <link rel="stylesheet" href="mems-modern.css">
    <style>
    /* Cancel control. Kept in-page, not in style.css, so it behaves the
       same on localhost, Hostinger and every teammate's copy. */
    .cancel-form{display:inline-block;margin-left:.35rem;vertical-align:top;white-space:normal}
    .flow-btn.cancel-btn{color:#b23a54;border-color:#f2c4cd}
    .flow-btn.cancel-btn:hover{background:#fff0f3}
    .mems-confirm{display:none;margin-top:.5rem;padding:.65rem .7rem;max-width:300px;
        border:1px solid #f2ced2;border-left:4px solid #df4764;border-radius:10px;background:#fff5f6;text-align:left}
    .mems-confirm.show{display:block}
    .mems-confirm-text{margin:0 0 .55rem;font-size:.8rem;line-height:1.5;color:#3c4557}
    .mems-confirm-actions{display:flex;gap:.4rem;flex-wrap:wrap}
    @media (max-width:768px){
        .cancel-form{display:block;margin:.45rem 0 0}
        .mems-confirm{max-width:none}
    }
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
                    <h1>Leave History</h1>
                    <span class="greeting">All your leave applications</span>
                </div>
                <div class="top-bar-right">
                    <span class="role-badge <?php echo $user['role'] === 'admin' ? 'admin-badge' : ''; ?>">
                        <i class="fas fa-user-tie"></i> <?php echo ucfirst($user['role']); ?>
                    </span>
                </div>
            </header>

            <div class="content-wrapper">
                <?php echo renderFlash(); ?>
                <?php if (empty($leaves)): ?>
                    <div class="empty-state">
                        <i class="fas fa-calendar-alt"></i>
                        <p>No leave applications found.</p>
                        <a href="leave_apply.php" class="btn btn-primary" style="width: auto; padding: 0.5rem 1.5rem; margin-top: 1rem;">
                            <i class="fas fa-plus"></i> Apply for Leave
                        </a>
                    </div>
                <?php else: ?>
                    <div class="table-responsive">
                    <table class="table stack-on-mobile">
                        <thead>
                            <tr>
                                <th>Type</th>
                                <th>Start Date</th>
                                <th>End Date</th>
                                <th>Days</th>
                                <th>Reason</th>
                                <th>Status</th>
                                <th>Applied On</th>
                                <th>Remarks</th>
                                <th>Review</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($leaves as $leave): ?>
                                <tr>
                                    <td data-label="Type"><span class="leave-type <?php echo esc($leave['type_code'] ?? $leave['leave_type']); ?>"><?php echo esc(leaveRowLabel($leave)); ?></span></td>
                                    <td data-label="Start Date"><?php echo date('M d, Y', strtotime($leave['start_date'])); ?></td>
                                    <td data-label="End Date"><?php echo date('M d, Y', strtotime($leave['end_date'])); ?></td>
                                    <td data-label="Days"><?php echo formatDays($leave['total_days']); ?><?php if (($leave['day_portion'] ?? 'full') !== 'full'): ?><br><span class="halfday-tag"><?php echo esc(dayPortionLabel($leave['day_portion'])); ?></span><?php endif; ?></td>
                                    <td data-label="Reason"><?php echo htmlspecialchars(substr($leave['reason'] ?? '', 0, 30)) . (strlen($leave['reason'] ?? '') > 30 ? '...' : ''); ?></td>
                                    <td data-label="Status"><span class="status-badge <?php echo esc(leaveStatusBadgeClass($leave['status'])); ?>"><?php echo esc(leaveStatusShort($leave['status'])); ?></span>
                                        <?php $st = leaveStage($leave); ?>
                                        <?php if ($st['waiting']): ?>
                                            <br><span class="muted">with <?php echo esc(roleLabel($st['waiting'])); ?></span>
                                        <?php endif; ?>
                                        <?php if (!empty($leave['endorser_name'])): ?>
                                            <br><span class="muted">Supported by <?php echo esc($leave['endorser_name']); ?></span>
                                        <?php endif; ?></td>
                                    <td data-label="Applied On"><?php echo date('M d, Y', strtotime($leave['created_at'])); ?></td>
                                    <td data-label="Remarks">
                                        <?php if (($leave['status'] ?? '') === 'rejected' && !empty($leave['admin_remarks'])): ?>
                                            <div class="muted">
                                                <i class="fas fa-circle-xmark"></i>
                                                <strong><?php echo esc($leave['reviewer_name'] ?: 'Reviewer'); ?>:</strong>
                                                <?php echo esc($leave['admin_remarks']); ?>
                                            </div>
                                        <?php elseif (($leave['status'] ?? '') === 'cancelled'): ?>
                                            <div class="muted">
                                                <i class="fas fa-ban"></i>
                                                <?php if ((int) ($leave['cancelled_by'] ?? 0) === (int) $user['id'] || empty($leave['cancelled_by'])): ?>
                                                    Cancelled by you
                                                <?php else: ?>
                                                    <strong>Cancelled by <?php echo esc($leave['canceller_name'] ?: 'HR'); ?> (HR)<?php echo !empty($leave['cancellation_remarks']) ? ':' : ''; ?></strong>
                                                    <?php echo esc($leave['cancellation_remarks'] ?? ''); ?>
                                                <?php endif; ?>
                                            </div>
                                        <?php else: ?>
                                            <span class="muted">&mdash;</span>
                                        <?php endif; ?>
                                    </td>
                                    <td data-label="Review" class="nowrap">
                                        <button type="button" class="flow-btn"
                                                data-flow="flow-<?php echo (int) $leave['id']; ?>"
                                                aria-expanded="false">
                                            <i class="fas fa-route"></i> Review
                                        </button>
                                        <?php if (canCancelLeave($leave, $user)): ?>
                                        <form method="POST" action="leave_history.php" class="cancel-form">
                                            <?php echo csrfField(); ?>
                                            <input type="hidden" name="action" value="cancel_leave">
                                            <input type="hidden" name="leave_id" value="<?php echo (int) $leave['id']; ?>">
                                            <button type="button" class="flow-btn cancel-btn" data-cancel-open>
                                                <i class="fas fa-ban"></i> Cancel
                                            </button>
                                            <div class="mems-confirm">
                                                <p class="mems-confirm-text">
                                                    Cancel your <strong><?php echo esc(leaveRowLabel($leave)); ?></strong>
                                                    from <?php echo date('d M Y', strtotime($leave['start_date'])); ?>?
                                                    <?php if ($leave['status'] === 'approved'): ?>
                                                        It is already approved &mdash; the <?php echo formatDays($leave['total_days']); ?> day(s) will go back to your balance.
                                                    <?php else: ?>
                                                        It will be withdrawn from the approval queue.
                                                    <?php endif; ?>
                                                    This cannot be undone; you would need to apply again.
                                                </p>
                                                <div class="mems-confirm-actions">
                                                    <button type="submit" class="btn btn-small btn-danger">Yes, cancel it</button>
                                                    <button type="button" class="btn btn-small btn-ghost" data-cancel-close>Keep it</button>
                                                </div>
                                            </div>
                                        </form>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                                <tr class="flow-row" id="flow-<?php echo (int) $leave['id']; ?>" hidden>
                                    <td class="flow-cell" colspan="9">
                                        <?php
                                            /* The trail is assembled from the columns the
                                               workflow already writes, so it can never
                                               disagree with the recorded decision. */
                                            $flow  = leaveWorkflow($leave['applicant_role'] ?? 'staff');
                                            $steps = [];
                                            $steps[] = [
                                                'state' => 'done',
                                                'title' => 'Application submitted',
                                                'who'   => 'You',
                                                'when'  => $leave['created_at'],
                                                'note'  => $leave['reason'] ?? '',
                                            ];
                                            if ($flow['endorser'] !== null) {
                                                $steps[] = [
                                                    'state' => !empty($leave['endorsed_at']) ? 'done'
                                                             : ($leave['status'] === 'rejected' ? 'stopped' : 'waiting'),
                                                    'title' => 'Supported by ' . roleLabel($flow['supporter']),
                                                    'who'   => $leave['endorser_name'] ?: 'Awaiting ' . roleLabel($flow['supporter']),
                                                    'when'  => $leave['endorsed_at'] ?? null,
                                                    'note'  => '',
                                                ];
                                            }
                                            if (!empty($flow['acknowledger'])) {
                                                $steps[] = [
                                                    'state' => !empty($leave['acknowledged_at']) ? 'done' : ($leave['status'] === 'rejected' ? 'stopped' : 'waiting'),
                                                    'title' => 'Acknowledged by ' . roleLabel($flow['acknowledger']),
                                                    'who'   => $leave['acknowledger_name'] ?: 'Awaiting ' . roleLabel($flow['acknowledger']),
                                                    'when'  => $leave['acknowledged_at'] ?? null,
                                                    'note'  => '',
                                                ];
                                            }
                                            // An approved leave that was later cancelled still WAS
                                            // approved - reviewed_at is set and rejected leave can't
                                            // be cancelled - so the stamp decides, not the status.
                                            $wasApproved = $leave['status'] === 'approved'
                                                        || ($leave['status'] === 'cancelled' && !empty($leave['reviewed_at']));
                                            $decided = $wasApproved || $leave['status'] === 'rejected';
                                            $steps[] = [
                                                'state' => $decided ? ($wasApproved ? 'done' : 'stopped') : 'waiting',
                                                'title' => ($leave['status'] === 'rejected' ? 'Rejected by ' : 'Approved by ') . roleLabel($flow['approver']),
                                                'who'   => $leave['reviewer_name'] ?: 'Awaiting ' . roleLabel($flow['approver']),
                                                'when'  => $leave['reviewed_at'] ?? null,
                                                'note'  => (($leave['status'] ?? '') === 'rejected' ? ($leave['admin_remarks'] ?? '') : ''),
                                            ];

                                            // A cancelled application stops where it was. Stages it
                                            // never reached are dropped rather than left "waiting",
                                            // because nothing is waiting any more.
                                            if ($leave['status'] === 'cancelled') {
                                                $steps = array_values(array_filter($steps, function ($s) {
                                                    return !empty($s['when']);
                                                }));
                                                $byYou = empty($leave['cancelled_by'])
                                                      || (int) $leave['cancelled_by'] === (int) $user['id'];
                                                $steps[] = [
                                                    'state' => 'stopped',
                                                    'title' => 'Cancelled',
                                                    'who'   => $byYou ? 'By you' : 'By ' . ($leave['canceller_name'] ?: 'HR') . ' (HR)',
                                                    'when'  => $leave['cancelled_at'] ?? null,
                                                    'note'  => $byYou ? '' : ($leave['cancellation_remarks'] ?? ''),
                                                ];
                                            }
                                        ?>
                                        <ol class="flow-track">
                                            <?php foreach ($steps as $st): ?>
                                                <li class="flow-step <?php echo $st['state']; ?>">
                                                    <span class="flow-dot"></span>
                                                    <div class="flow-copy">
                                                        <strong><?php echo esc($st['title']); ?></strong>
                                                        <span class="flow-who"><?php echo esc($st['who']); ?></span>
                                                        <?php if (!empty($st['when'])): ?>
                                                            <span class="flow-when">
                                                                <?php echo date('d M Y, g:ia', strtotime($st['when'])); ?>
                                                            </span>
                                                        <?php endif; ?>
                                                        <?php if (!empty($st['note'])): ?>
                                                            <span class="flow-note"><?php echo esc($st['note']); ?></span>
                                                        <?php endif; ?>
                                                    </div>
                                                </li>
                                            <?php endforeach; ?>
                                        </ol>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                    </div>
                <?php endif; ?>
            </div>
        </main>
    </div>
</body>
</html>
<script>
/* Expands the approval trail for one application. Plain rows rather than
   a modal: the trail is short, and keeping it inline means the table
   stays the single place to look. */
(function () {
  document.querySelectorAll('.flow-btn').forEach(function (btn) {
    btn.addEventListener('click', function () {
      var row = document.getElementById(btn.getAttribute('data-flow'));
      if (!row) { return; }
      var open = row.hidden;
      row.hidden = !open;
      btn.setAttribute('aria-expanded', open ? 'true' : 'false');
      btn.classList.toggle('open', open);
    });
  });
})();

/* Cancel: first click opens the strip, "Yes, cancel it" submits,
   "Keep it" closes. No confirm() - see leave_review.php for why. */
(function () {
  document.querySelectorAll('.cancel-form').forEach(function (form) {
    var strip = form.querySelector('.mems-confirm');
    var open  = form.querySelector('[data-cancel-open]');
    var close = form.querySelector('[data-cancel-close]');
    if (!strip || !open) { return; }
    open.addEventListener('click', function () {
      document.querySelectorAll('.cancel-form .mems-confirm.show').forEach(function (s) {
        if (s !== strip) { s.classList.remove('show'); }   // one open at a time
      });
      strip.classList.toggle('show');
    });
    if (close) {
      close.addEventListener('click', function () { strip.classList.remove('show'); });
    }
    form.addEventListener('submit', function () {
      var yes = form.querySelector('button[type="submit"]');
      if (yes) { yes.disabled = true; yes.textContent = 'Cancelling…'; }
    });
  });
})();
</script>
