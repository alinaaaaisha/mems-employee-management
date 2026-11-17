<?php
// manage_claims.php - Admin/Manager: claim approval and payment workflow
require_once 'config.php';
require_once 'helpers.php';
require_once 'roles.php';
require_once 'claims_lib.php';
require_once 'mailer.php';
require_once 'report_export_bar.php';

requireClaimManager();   // admin and manager

$admin = getCurrentUser();
$conn  = getDBConnection();
ensureClaimCancelSchema($conn);

// =====================================================================
// Actions
// =====================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    if (!verifyCsrf()) {
        setFlash('error', 'Your session expired. Please try again.');
        redirect('manage_claims.php');
    }

    $claim_id = (int) ($_POST['claim_id'] ?? 0);
    $action   = $_POST['action'] ?? '';
    $remarks  = trim($_POST['remarks'] ?? '');

    $conn->begin_transaction();
    try {
        $stmt = $conn->prepare(
            "SELECT c.*, u.department_id, u.fullname, u.role AS applicant_role
               FROM claims c JOIN users u ON c.user_id = u.id
              WHERE c.id = ? FOR UPDATE"
        );
        $stmt->bind_param("i", $claim_id);
        $stmt->execute();
        $claim = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$claim) {
            throw new Exception('Claim not found.');
        }

        // Scope and the self-processing ban are re-checked HERE. A hidden
        // button is not a security control.
        // Kelayakan ditentukan oleh peranan PEMOHON, bukan jabatan:
        //   staff / hod / manager -> Admin/HR meluluskan
        //   admin                 -> Director meluluskan
        // Disemak semula di sini, bukan sekadar menyembunyikan butang.
        if (!canActOnClaim($claim)) {
            throw new Exception((int) $claim['user_id'] === (int) $admin['id']
                ? 'You cannot process your own claim.'
                : 'Only ' . roleLabel(claimApproverRole($claim['applicant_role']))
                  . ' can process this claim.');
        }

        $year = (int) date('Y', strtotime($claim['claim_date']));

        switch ($action) {

            // ---- Single-stage approval ----
            // The approver is decided by the applicant's role, checked
            // above by canActOnClaim(). No endorsement step.
            case 'approve':
                if ($claim['status'] !== 'pending') {
                    throw new Exception('Only pending claims can be approved.');
                }

                // THIS is where the RM500 limit is really enforced, because
                // pending claims do not reserve any balance.
                $over = claimWouldExceedLimit($conn, $claim['user_id'],
                                              $claim['amount'], $year, $claim_id);
                if ($over !== false) {
                    throw new Exception('Approving this claim would exceed the annual limit by '
                        . money($over) . '. Reject it or reduce the amount.');
                }

                $stmt = $conn->prepare(
                    "UPDATE claims
                        SET status = 'approved', reviewed_by = ?, reviewed_at = NOW(),
                            admin_remarks = ?
                      WHERE id = ?"
                );
                $stmt->bind_param("isi", $admin['id'], $remarks, $claim_id);
                $stmt->execute();
                $stmt->close();
                $msg = 'Director approval recorded.';
                break;

            // ---- Reject (allowed at any stage before payment) ----
            case 'reject':
                if ($claim['status'] === 'approved' && $claim['payment_status'] === 'successful') {
                    throw new Exception('A claim that has been paid cannot be rejected.');
                }
                if ($remarks === '') {
                    throw new Exception('Please state the reason for rejection.');
                }
                $stmt = $conn->prepare(
                    "UPDATE claims
                        SET status = 'rejected', reviewed_by = ?, reviewed_at = NOW(),
                            admin_remarks = ?
                      WHERE id = ?"
                );
                $stmt->bind_param("isi", $admin['id'], $remarks, $claim_id);
                $stmt->execute();
                $stmt->close();
                $msg = 'Claim rejected.';
                break;

            // ---- Stage 3: record payment ----
            case 'mark_paid':
                if ($claim['status'] !== 'approved') {
                    throw new Exception('Only approved claims can be marked as paid.');
                }
                if ($claim['payment_status'] === 'successful') {
                    throw new Exception('This claim is already marked as paid.');
                }
                $stmt = $conn->prepare(
                    "UPDATE claims
                        SET payment_status = 'successful', paid_at = NOW(),
                            paid_by = ?, payment_remarks = ?
                      WHERE id = ?"
                );
                $stmt->bind_param("isi", $admin['id'], $remarks, $claim_id);
                $stmt->execute();
                $stmt->close();
                $msg = 'Payment recorded. The employee will now see "Successful".';
                break;

            // ---- Cancel on the employee's behalf (any time before payment) ----
            // canActOnClaim() above already confined this to whoever would
            // approve the claim, and ruled out cancelling your own here.
            case 'cancel':
                if (!canCancelClaim($claim, $admin)) {
                    throw new Exception(in_array($claim['status'], ['rejected', 'cancelled'], true)
                        ? 'This claim is already ' . $claim['status'] . '.'
                        : 'A claim that has been paid cannot be cancelled.');
                }
                if ($remarks === '') {
                    throw new Exception('Please give a reason for cancelling. The employee will see it.');
                }
                cancelClaim($conn, $claim, $admin, $remarks);
                $msg = 'Claim cancelled on the employee\'s behalf.'
                     . ($claim['status'] === 'approved'
                        ? ' ' . money($claim['amount']) . ' is back in their annual balance.' : '');
                break;

            default:
                throw new Exception('Invalid action.');
        }

        $conn->commit();

        // Notification runs after the commit, never inside it.
        $mailNote = '';
        $eventMap = ['approve' => 'approved', 'reject' => 'rejected', 'mark_paid' => 'paid',
                     'cancel' => 'cancelled'];
        if (isset($eventMap[$action])) {
            try {
                $claim['remarks'] = $remarks;
                $r = sendClaimNotification($conn, $claim, $eventMap[$action], $admin['id']);
                if ($r['total'] > 0) {
                    $mailNote = ' ' . $r['sent'] . ' of ' . $r['total'] . ' notification(s) sent.';
                }
            } catch (Throwable $e) {
                $mailNote = ' The decision was saved, but notification failed.';
            }
        }

        setFlash('success', $msg . esc($mailNote));

    } catch (Throwable $e) {
        $conn->rollback();
        setFlash('error', $e->getMessage());
    }

    $qs = $_POST['return_query'] ?? '';
    redirect('manage_claims.php' . ($qs ? '?' . $qs : ''));
}

// =====================================================================
// Filters
// =====================================================================
$fStatus  = $_GET['status'] ?? '';
$fPayment = $_GET['payment'] ?? '';
$fSearch  = trim($_GET['q'] ?? '');
$fYear    = (int) ($_GET['year'] ?? date('Y'));

$where  = ['YEAR(c.claim_date) = ?'];
$types  = 'i';
$params = [$fYear];

if (in_array($fStatus, claimStatuses(), true)) {
    $where[]  = 'c.status = ?';
    $types   .= 's';
    $params[] = $fStatus;
}
if (in_array($fPayment, ['pending', 'successful'], true)) {
    $where[]  = 'c.payment_status = ?';
    $types   .= 's';
    $params[] = $fPayment;
}
if ($fSearch !== '') {
    $where[]  = '(u.fullname LIKE ? OR u.employee_id LIKE ? OR c.title LIKE ?)';
    $types   .= 'sss';
    $like     = '%' . $fSearch . '%';
    $params[] = $like; $params[] = $like; $params[] = $like;
}

// Admin/HR sees claims from staff, HOD and manager.
// Director sees claims from Admin/HR only.
// Visibility follows the same rule as authority - nobody sees claims
// they cannot act on, which is what the spec requires.
if (isDirector()) {
    $where[] = "u.role IN ('admin','director')";
} else {
    $where[] = "u.role IN ('staff','hod','manager')";
}

$sql = "SELECT c.*, u.fullname AS emp_name, u.employee_id, u.department_id,
               u.role AS applicant_role, d.name AS department,
               r.fullname AS reviewer_name, p.fullname AS payer_name,
               x.fullname AS canceller_name
          FROM claims c
          JOIN users u ON c.user_id = u.id
     LEFT JOIN departments d ON u.department_id = d.id
     LEFT JOIN users r ON c.reviewed_by  = r.id
     LEFT JOIN users p ON c.paid_by      = p.id
     LEFT JOIN users x ON c.cancelled_by = x.id
         WHERE " . implode(' AND ', $where) . "
      ORDER BY c.created_at DESC, c.id DESC";

$stmt = $conn->prepare($sql);
$stmt->bind_param($types, ...$params);
$stmt->execute();
$claims = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();

// Summary
$statSql = "SELECT
        SUM(c.status = 'pending')  AS pending,
        
        SUM(c.status = 'approved' AND c.payment_status = 'pending') AS awaiting_payment,
        COALESCE(SUM(CASE WHEN c.status='approved' THEN c.amount ELSE 0 END),0) AS approved_total
      FROM claims c JOIN users u ON c.user_id = u.id
     WHERE YEAR(c.claim_date) = ?";
$sTypes = 'i'; $sParams = [$fYear];
$statSql .= isDirector()
    ? " AND u.role IN ('admin','director')"
    : " AND u.role IN ('staff','hod','manager')";
$stmt = $conn->prepare($statSql);
$stmt->bind_param($sTypes, ...$sParams);
$stmt->execute();
$stats = $stmt->get_result()->fetch_assoc();
$stmt->close();

$limit = claimAnnualLimit($conn);

// Each applicant's balance, shown while deciding
$balances = [];
foreach ($claims as $c) {
    if (!isset($balances[$c['user_id']])) {
        $balances[$c['user_id']] = claimSummary($conn, $c['user_id'], $fYear);
    }
}

$returnQuery = http_build_query(array_filter([
    'status'  => $fStatus,
    'payment' => $fPayment,
    'q'       => $fSearch,
    'year'    => $fYear,
]));

$conn2 = $conn;   // kept open for checks during render
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Manage Claims - MEMS</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0-beta3/css/all.min.css">
    <link rel="stylesheet" href="style.css">
    <link rel="stylesheet" href="admin.css">
<link rel="stylesheet" href="ui-polish.css">

<style>
/* MEMS_CLAIM_POLISH_MARKER */
body{background:#f6f8fc}
.main-content .top-bar{background:transparent;border:0;padding-left:0;padding-right:0}
.main-content .content-wrapper{background:#fff;border:1px solid #e8ebf2;border-radius:17px;box-shadow:0 7px 24px rgba(35,42,73,.035)}
.main-content .stats-grid .stat-card{border:1px solid #e8ebf2;border-radius:15px;box-shadow:none}
.main-content .filter-bar{background:#fafbfe;border:1px solid #eceef3;border-radius:12px;padding:.75rem}
.main-content .table-responsive{border:1px solid #eceef3;border-radius:12px;overflow:auto}
.main-content .table th{background:#fafbfe;color:#7e8697;font-size:.68rem}
.main-content .table td{vertical-align:middle}
.review-toggle summary{border-radius:9px}
</style>

    <link rel="stylesheet" href="mems-modern.css">
</head>
<body>
<div class="app-container">
    <?php include 'sidebar.php'; ?>

    <main class="main-content">
        <header class="top-bar">
            <div class="top-bar-left">
                <h1>Manage Claims</h1>
                <span class="greeting">
                    <?php echo isAdmin() ? 'All departments' : 'Only departments you head'; ?>
                    &middot; <?php echo money($limit); ?> limit per year
                </span>
            </div>
            <div class="top-bar-right">
                <span class="role-badge <?php echo isAdmin() ? 'admin-badge' : ''; ?>">
                    <i class="fas fa-user-tie"></i> <?php echo roleLabel($admin['role']); ?>
                </span>
            </div>
        </header>

        <div class="stats-grid">
            <div class="stat-card">
                <div class="stat-icon" style="background:var(--warn-soft);"><i class="fas fa-inbox" style="color:var(--warn);"></i></div>
                <div class="stat-content">
                    <div class="stat-value"><?php echo (int) $stats['pending']; ?></div>
                    <div class="stat-label">Awaiting review</div>
                </div>
            </div>
            <div class="stat-card">
                <div class="stat-icon" style="background:var(--info-soft);"><i class="fas fa-user-shield" style="color:var(--rail-dark);"></i></div>
                <div class="stat-content">
                    <div class="stat-value"><?php echo (int) $stats['pending']; ?></div>
                    <div class="stat-label">Awaiting your decision</div>
                </div>
            </div>
            <div class="stat-card">
                <div class="stat-icon" style="background:var(--danger-soft);"><i class="fas fa-money-check" style="color:var(--danger);"></i></div>
                <div class="stat-content">
                    <div class="stat-value"><?php echo (int) $stats['awaiting_payment']; ?></div>
                    <div class="stat-label">Unpaid</div>
                </div>
            </div>
            <div class="stat-card">
                <div class="stat-icon" style="background:var(--olive-soft);"><i class="fas fa-coins" style="color:var(--olive);"></i></div>
                <div class="stat-content">
                    <div class="stat-value"><?php echo money($stats['approved_total']); ?></div>
                    <div class="stat-label">Approved <?php echo $fYear; ?></div>
                </div>
            </div>
        </div>

        <div class="content-wrapper">
            <?php echo renderFlash(); ?>

            <form method="GET" action="manage_claims.php" class="filter-bar">
                <div class="filter-item">
                    <label for="f-year">Year</label>
                    <input type="number" name="year" id="f-year" min="2020" max="<?php echo date('Y') + 1; ?>"
                           value="<?php echo $fYear; ?>">
                </div>
                <div class="filter-item">
                    <label for="f-status">Status</label>
                    <select name="status" id="f-status">
                        <option value="">All statuses</option>
                        <?php foreach (claimStatuses() as $st): ?>
                            <option value="<?php echo $st; ?>" <?php echo $fStatus === $st ? 'selected' : ''; ?>>
                                <?php echo claimStatusShort($st); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="filter-item">
                    <label for="f-pay">Payment</label>
                    <select name="payment" id="f-pay">
                        <option value="">All</option>
                        <option value="pending"    <?php echo $fPayment === 'pending' ? 'selected' : ''; ?>>Pending</option>
                        <option value="successful" <?php echo $fPayment === 'successful' ? 'selected' : ''; ?>>Successful</option>
                    </select>
                </div>
                <div class="filter-item">
                    <label for="f-q">Search</label>
                    <input type="text" name="q" id="f-q" placeholder="Name, ID or title"
                           value="<?php echo esc($fSearch); ?>">
                </div>
                <div class="filter-actions">
                    <button type="submit" class="btn btn-small"><i class="fas fa-filter"></i> Filter</button>
                    <a href="manage_claims.php" class="btn btn-small btn-ghost"><i class="fas fa-rotate-left"></i> Reset</a>
                </div>
            </form>

            <?php if (empty($claims)): ?>
                <div class="empty-state">
                    <i class="fas fa-receipt"></i>
                    <p>No claims match these filters.</p>
                </div>
            <?php else: ?>
                <?php $canExport = canGenerateReports(); renderReportBar('claims', count($claims)); ?>
                <div class="table-responsive">
                    <table class="table">
                        <thead>
                            <tr>
                                <?php if ($canExport): ?><th style="width:28px"><?php echo reportSelectAllBox(); ?></th><?php endif; ?>
                                <th>Employee</th>
                                <th>Claim</th>
                                <th>Amount</th>
                                <th>Receipt</th>
                                <th>Status</th>
                                <th>Payment</th>
                                <th>Action</th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($claims as $c): ?>
                            <?php
                                $bal    = $balances[$c['user_id']];
                                $isSelf = ((int) $c['user_id'] === (int) $admin['id']);
                            ?>
                            <tr>
                                <?php if ($canExport): ?><td><?php echo reportRowBox($c['id']); ?></td><?php endif; ?>
                                <td>
                                    <strong><?php echo esc($c['emp_name']); ?></strong><br>
                                    <span class="muted"><?php echo esc($c['employee_id']); ?>
                                        <?php if ($c['department']): ?>
                                            &middot; <?php echo esc($c['department']); ?>
                                        <?php endif; ?>
                                    </span><br>
                                    <span class="muted">Balance: <?php echo money($bal['remaining']); ?></span>
                                </td>
                                <td>
                                    <strong><?php echo esc($c['title']); ?></strong><br>
                                    <span class="muted"><?php echo formatDate($c['claim_date']); ?></span>
                                    <?php if ($c['description']): ?>
                                        <br><span class="muted"><?php echo esc(truncate($c['description'], 60)); ?></span>
                                    <?php endif; ?>
                                </td>
                                <td class="nowrap"><strong><?php echo money($c['amount']); ?></strong></td>
                                <td>
                                    <?php if ($c['receipt_path']): ?>
                                        <a href="<?php echo esc($c['receipt_path']); ?>" target="_blank" rel="noopener">
                                            <i class="fas fa-file-invoice"></i> View
                                        </a>
                                    <?php else: ?>
                                        <span class="muted">None</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <span class="claim-badge <?php echo claimStatusClass($c['status']); ?>">
                                        <?php echo claimStatusShort($c['status']); ?>
                                    </span>
                                    <?php if ($c['admin_remarks']): ?>
                                        <br><span class="muted"><i class="fas fa-user-tie"></i>
                                            <?php echo esc(truncate($c['admin_remarks'], 40)); ?></span>
                                    <?php endif; ?>
                                    <?php if ($c['director_remarks']): ?>
                                        <br><span class="muted"><i class="fas fa-user-shield"></i>
                                            <?php echo esc(truncate($c['director_remarks'], 40)); ?></span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if ($c['status'] === 'approved'): ?>
                                        <span class="claim-badge <?php echo $c['payment_status'] === 'successful' ? 'paid' : 'unpaid'; ?>">
                                            <?php echo $c['payment_status'] === 'successful' ? 'Successful' : 'Pending'; ?>
                                        </span>
                                        <?php if ($c['payer_name']): ?>
                                            <br><span class="muted">by <?php echo esc($c['payer_name']); ?></span>
                                        <?php endif; ?>
                                    <?php else: ?>
                                        <span class="muted">—</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if ($isSelf): ?>
                                        <span class="muted">Own claim</span>
                                    <?php elseif ($c['status'] === 'cancelled'): ?>
                                        <span class="muted">Cancelled<?php echo !empty($c['canceller_name']) ? ' by ' . esc($c['canceller_name']) : ''; ?></span>
                                        <?php if (!empty($c['cancellation_remarks'])): ?>
                                            <br><span class="muted"><?php echo esc(truncate($c['cancellation_remarks'], 40)); ?></span>
                                        <?php endif; ?>
                                    <?php elseif ($c['status'] === 'rejected'
                                                  || ($c['status'] === 'approved' && $c['payment_status'] === 'successful')): ?>
                                        <span class="muted">Completed</span>
                                    <?php else: ?>
                                        <details class="review-toggle">
                                            <summary><i class="fas fa-gavel"></i> Process</summary>
                                            <div class="review-panel">
                                                <form method="POST" action="manage_claims.php"
                                                      data-confirm-form
                                                      data-subject="<?php echo esc($c['emp_name'] . '\'s ' . money($c['amount']) . ' claim (' . $c['title'] . ')'); ?>">
                                                    <?php echo csrfField(); ?>
                                                    <input type="hidden" name="action" value="">
                                                    <input type="hidden" name="claim_id" value="<?php echo (int) $c['id']; ?>">
                                                    <input type="hidden" name="return_query" value="<?php echo esc($returnQuery); ?>">

                                                    <?php if ($c['status'] === 'pending'): ?>
                                                        <textarea name="remarks" placeholder="Decision remarks (required)" required></textarea>
                                                        <div class="action-group">
                                                            <button type="button" data-action="approve" data-label="approve" class="btn btn-small btn-success">
                                                                <i class="fas fa-check"></i> Approve
                                                            </button>
                                                            <button type="button" data-action="reject" data-label="reject" class="btn btn-small btn-danger">
                                                                <i class="fas fa-xmark"></i> Reject
                                                            </button>
                                                            <button type="button" data-action="cancel" data-label="cancel on the employee's behalf" class="btn btn-small btn-ghost">
                                                                <i class="fas fa-ban"></i> Cancel
                                                            </button>
                                                        </div>
                                                        <p class="muted" style="margin-top:0.5rem;">
                                                            Balance left: <?php echo money($bal['remaining']); ?>.
                                                            Approving <?php echo money($c['amount']); ?> beyond that
                                                            balance will be blocked.
                                                        </p>

                                                    <?php else: ?>
                                                        <textarea name="remarks" placeholder="Payment reference, or the reason if cancelling"></textarea>
                                                        <div class="action-group">
                                                            <button type="button" data-action="mark_paid" data-label="mark as paid" class="btn btn-small btn-success">
                                                                <i class="fas fa-money-bill-wave"></i> Mark as paid
                                                            </button>
                                                            <button type="button" data-action="cancel" data-label="cancel on the employee's behalf" class="btn btn-small btn-ghost">
                                                                <i class="fas fa-ban"></i> Cancel
                                                            </button>
                                                        </div>
                                                        <p class="muted" style="margin-top:0.5rem;">
                                                            The employee will see the status change to "Successful".
                                                        </p>
                                                    <?php endif; ?>

                                                    <!-- One confirm strip for ALL actions in this form.
                                                         Previously it sat inside the "pending" branch only,
                                                         which left "Mark as paid" as a dead button: the
                                                         trigger set the action but nothing could submit. -->
                                                    <div class="confirm-strip">
                                                        <p class="confirm-text"></p>
                                                        <div class="confirm-actions">
                                                            <button type="submit" data-confirm-yes class="btn btn-small btn-success">Confirm</button>
                                                            <button type="button" data-confirm-no class="btn btn-small btn-ghost">Cancel</button>
                                                        </div>
                                                    </div>
                                                </form>
                                            </div>
                                        </details>
                                    <?php endif; ?>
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

<script>
/* ---------------------------------------------------------------------
   Two-step confirmation.

   The first click on a decision button does NOT submit - it reveals a
   strip naming the employee and the action. The second click submits.
   Chosen over confirm() because browser dialogs get dismissed by
   reflex, which is exactly the mis-click this is meant to catch.

   The button's name/value still has to reach the server, so the choice
   is copied into a hidden field before submitting.
   --------------------------------------------------------------------- */
(function () {
    document.querySelectorAll('form[data-confirm-form]').forEach(function (form) {
        var strip  = form.querySelector('.confirm-strip');
        var text   = form.querySelector('.confirm-text');
        var yes    = form.querySelector('[data-confirm-yes]');
        var no     = form.querySelector('[data-confirm-no]');
        var hidden = form.querySelector('input[name="action"]');
        if (!strip || !yes || !hidden) { return; }

        form.querySelectorAll('[data-action]').forEach(function (btn) {
            btn.addEventListener('click', function (ev) {
                ev.preventDefault();

                var act   = btn.getAttribute('data-action');
                var label = btn.getAttribute('data-label') || act;
                var who   = form.getAttribute('data-subject') || 'this request';

                // Remarks required to reject or cancel - check before confirming
                var ta = form.querySelector('textarea');
                if ((act === 'reject' || act === 'cancel') && ta && ta.value.trim() === '') {
                    ta.focus();
                    text.innerHTML = '<strong>A reason is required to ' +
                                     (act === 'cancel' ? 'cancel' : 'reject') + '.</strong> ' +
                                     'Please write remarks first.';
                    strip.classList.add('show');
                    yes.style.display = 'none';
                    return;
                }
                yes.style.display = '';

                hidden.value = act;
                text.innerHTML = 'You are about to <strong>' + label + '</strong> ' + who +
                                 '. This is recorded against your name and cannot be undone ' +
                                 'from this screen. Continue?';
                yes.textContent = 'Yes, ' + label;
                strip.classList.add('show');
            });
        });

        if (no) {
            no.addEventListener('click', function (ev) {
                ev.preventDefault();
                strip.classList.remove('show');
                hidden.value = '';
            });
        }
    });
})();
</script>
</body>
</html>
