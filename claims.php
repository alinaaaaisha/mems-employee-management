<?php
// claims.php - Employee: submit claims and track their status
require_once 'config.php';
require_once 'notify_lib.php';
require_once 'helpers.php';
require_once 'roles.php';
require_once 'claims_lib.php';
require_once 'mailer.php';

requireLogin();

$user = getCurrentUser();
$conn = getDBConnection();
ensureClaimCancelSchema($conn);

$year = (int) ($_GET['year'] ?? date('Y'));
if ($year < 2020 || $year > (int) date('Y') + 1) {
    $year = (int) date('Y');
}

// =====================================================================
// Submit claim baharu
// =====================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    if (!verifyCsrf()) {
        setFlash('error', 'Your session expired. Please try again.');
        redirect('claims.php');
    }

    $action = $_POST['action'] ?? '';

    // ---------- cancel own claim (any time before it is paid) ----------
    if ($action === 'cancel') {
        $claim_id = (int) ($_POST['claim_id'] ?? 0);
        try {
            $stmt = $conn->prepare(
                "SELECT c.*, u.role AS applicant_role
                   FROM claims c JOIN users u ON u.id = c.user_id
                  WHERE c.id = ?"
            );
            $stmt->bind_param("i", $claim_id);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();

            // Ownership and timing re-checked here; the button is only a hint.
            // "Not found" covers someone else's claim too, so this form
            // cannot be used to discover other people's claim ids.
            if (!$row || (int) $row['user_id'] !== (int) $user['id']) {
                throw new Exception('That claim could not be found.');
            }
            if (in_array($row['status'], ['rejected', 'cancelled'], true)) {
                throw new Exception('That claim is already ' . $row['status'] . '.');
            }
            if (!canCancelClaim($row, $user)) {
                throw new Exception('That claim has already been paid and cannot be cancelled.');
            }

            cancelClaim($conn, $row, $user);

            // Tell the reviewer, so an approved claim is not paid out
            // after the employee has withdrawn it.
            try {
                sendClaimNotification($conn, $row, 'cancelled', $user['id']);
            } catch (Throwable $e) {
                // The cancellation is saved; a failed notice is not fatal.
            }

            setFlash('success', 'Claim "' . $row['title'] . '" cancelled.'
                . ($row['status'] === 'approved'
                    ? ' ' . money($row['amount']) . ' is back in your annual balance.'
                    : ''));
        } catch (Throwable $e) {
            setFlash('error', $e->getMessage());
        }
        redirect('claims.php');
    }

    // ---------- submit new ----------
    $claim_date  = $_POST['claim_date'] ?? '';
    $title       = trim($_POST['title'] ?? '');
    $description = trim($_POST['description'] ?? '');
    $amount      = round((float) ($_POST['amount'] ?? 0), 2);
    $receipt     = $_FILES['receipt'] ?? null;

    try {
        if ($title === '' || $claim_date === '' || $amount <= 0) {
            throw new Exception('Please fill in the date, title and claim amount.');
        }
        if (strtotime($claim_date) > time()) {
            throw new Exception('The claim date cannot be in the future.');
        }

        $limit = claimAnnualLimit($conn);

        // Limit fully consumed - refuse before anything is uploaded.
        // Checked server-side, not just by hiding the form.
        $sum = claimSummary($conn, $user['id'], (int) date('Y', strtotime($claim_date)));
        if ($sum['remaining'] <= 0) {
            throw new Exception('You have reached your annual claim limit of '
                . money($limit) . ' for ' . date('Y', strtotime($claim_date))
                . '. No further claims can be submitted this year.');
        }

        if ($amount > $limit) {
            throw new Exception('Amount exceeds the annual limit of ' . money($limit) . '.');
        }

        // Receipt upload
        $receipt_path = null;
        if ($receipt && $receipt['error'] === UPLOAD_ERR_OK) {
            $allowed = ['pdf', 'jpg', 'jpeg', 'png'];
            $ext = strtolower(pathinfo($receipt['name'], PATHINFO_EXTENSION));

            if (!in_array($ext, $allowed, true)) {
                throw new Exception('The receipt must be a PDF, JPG or PNG file.');
            }
            if ($receipt['size'] > 5 * 1024 * 1024) {
                throw new Exception('The receipt must be smaller than 5MB.');
            }

            $dir = 'uploads/receipts/';
            if (!is_dir($dir)) {
                mkdir($dir, 0777, true);
            }
            // Filename is generated here - never trust the user's original name
            $filename = 'rcpt_' . $user['id'] . '_' . time() . '_' . bin2hex(random_bytes(4)) . '.' . $ext;
            if (!move_uploaded_file($receipt['tmp_name'], $dir . $filename)) {
                throw new Exception('Failed to upload the receipt.');
            }
            $receipt_path = $dir . $filename;
        }

        $stmt = $conn->prepare(
            "INSERT INTO claims (user_id, claim_date, title, description, amount, receipt_path)
             VALUES (?, ?, ?, ?, ?, ?)"
        );
        $stmt->bind_param("isssds", $user['id'], $claim_date, $title, $description,
                          $amount, $receipt_path);
        $stmt->execute();
        $new_claim_id = $stmt->insert_id;
        $stmt->close();

        // Tell whoever will actually review it. Admin/HR handle most
        // claims; a claim from Admin/HR goes to the Director instead.
        $mailNote = '';
        try {
            $r = sendClaimNotification($conn, [
                'id'         => $new_claim_id,
                'user_id'    => $user['id'],
                'title'      => $title,
                'amount'     => $amount,
                'claim_date' => $claim_date,
            ], 'submitted', $user['id']);
            if ($r['sent'] > 0) {
                $mailNote = ' The reviewer has been notified by email.';
            }
        } catch (Throwable $e) {
            // The claim is already saved; a failed notice is not fatal.
        }

        setFlash('success', 'Claim of ' . money($amount)
            . ' submitted and is awaiting admin review.' . esc($mailNote));
    } catch (Throwable $e) {
        setFlash('error', $e->getMessage());
    }

    redirect('claims.php');
}

// =====================================================================
// Data
// =====================================================================
$summary = claimSummary($conn, $user['id'], $year);

$stmt = $conn->prepare(
    "SELECT c.*, r.fullname AS reviewer_name, p.fullname AS payer_name,
            x.fullname AS canceller_name
       FROM claims c
  LEFT JOIN users r ON c.reviewed_by  = r.id
  LEFT JOIN users p ON c.paid_by      = p.id
  LEFT JOIN users x ON c.cancelled_by = x.id
      WHERE c.user_id = ? AND YEAR(c.claim_date) = ?
   ORDER BY c.created_at DESC"
);
$stmt->bind_param("ii", $user['id'], $year);
$stmt->execute();
$claims = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();

$years = [];
$res = $conn->query("SELECT DISTINCT YEAR(claim_date) AS y FROM claims WHERE user_id = "
    . (int) $user['id'] . " ORDER BY y DESC");
while ($row = $res->fetch_assoc()) {
    $years[] = (int) $row['y'];
}
if (!in_array((int) date('Y'), $years, true)) {
    array_unshift($years, (int) date('Y'));
}

$conn->close();
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>My Claims - MEMS</title>
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0-beta3/css/all.min.css">
<link rel="stylesheet" href="style.css">
<link rel="stylesheet" href="admin.css">
<link rel="stylesheet" href="ui-polish.css">
<style>
.claim-kpis{display:grid;grid-template-columns:repeat(4,1fr);gap:.75rem;margin-bottom:.85rem}
.claim-kpi{padding:.95rem;position:relative;overflow:hidden}
.claim-kpi .icon{width:38px;height:38px;border-radius:11px;display:grid;place-items:center;background:var(--ui-purple-soft);color:var(--ui-purple)}
.claim-kpi strong{display:block;margin-top:.85rem;font-size:1.35rem;color:var(--ui-text)}
.claim-kpi span{display:block;font-size:.61rem;color:var(--ui-muted);margin-top:.18rem}
.claim-layout{display:grid;grid-template-columns:360px minmax(0,1fr);gap:.85rem;align-items:start}
.claim-form-card{padding:1rem;position:sticky;top:1rem}
.claim-form-card label{display:block;font-size:.65rem;font-weight:800;color:#505869;margin-bottom:.32rem}
.claim-form-card input,.claim-form-card textarea,.claim-form-card select{width:100%;border:1px solid #dfe3eb;border-radius:9px;padding:.62rem .68rem;font:inherit;font-size:.69rem;outline:none;background:#fff}
.claim-form-card input:focus,.claim-form-card textarea:focus{border-color:#887ce4;box-shadow:0 0 0 3px rgba(102,87,220,.08)}
.claim-form-card .group{margin-bottom:.72rem}
.upload-box{border:1.5px dashed #cfd4df;border-radius:11px;padding:.75rem;background:#fbfcfe;text-align:center}
.upload-box i{display:block;color:var(--ui-purple);font-size:1.15rem;margin-bottom:.35rem}
.limit-meter{padding:.82rem;background:#faf9ff;border:1px solid #ebe8ff;border-radius:12px;margin-bottom:.8rem}
.limit-meter-head{display:flex;justify-content:space-between;gap:.6rem;font-size:.63rem;color:#697184}
.limit-bar{height:7px;border-radius:999px;background:#e8e7f1;overflow:hidden;margin-top:.5rem}.limit-bar span{display:block;height:100%;background:var(--ui-purple)}
.claim-history{display:grid;gap:.7rem}
.claim-card{padding:.95rem}
.claim-top{display:flex;justify-content:space-between;align-items:flex-start;gap:.75rem}
.claim-title{display:flex;gap:.65rem}.claim-icon{width:37px;height:37px;border-radius:11px;display:grid;place-items:center;background:var(--ui-blue-soft);color:var(--ui-blue)}
.claim-title strong{display:block;color:var(--ui-text);font-size:.77rem}.claim-title small{display:block;color:var(--ui-muted);font-size:.59rem;margin-top:.14rem}
.claim-amount{font-size:1rem;font-weight:800;color:var(--ui-text);white-space:nowrap}
.claim-info{display:grid;grid-template-columns:repeat(3,1fr);gap:.5rem;margin-top:.75rem}
.info-box{padding:.55rem .6rem;border:1px solid #edf0f4;border-radius:9px}.info-box span{display:block;font-size:.53rem;color:#9aa1b0}.info-box strong{display:block;font-size:.63rem;color:#465064;margin-top:.12rem}
.claim-timeline{display:flex;align-items:center;margin-top:.75rem;padding-top:.7rem;border-top:1px solid #eef0f4}
.step{display:flex;align-items:center;gap:.28rem;font-size:.57rem;color:#9aa1b0}.step i{width:19px;height:19px;border-radius:50%;display:grid;place-items:center;background:#eef0f4;font-size:.5rem}.step.done{color:#2d7650}.step.done i{background:var(--ui-green-soft);color:var(--ui-green)}.step.current{color:#a87012}.step.current i{background:var(--ui-orange-soft);color:var(--ui-orange)}.line{height:2px;flex:1;background:#edf0f4;margin:0 .32rem}
.claim-foot{display:flex;justify-content:space-between;align-items:center;gap:.7rem;margin-top:.7rem}
.mems-confirm{display:none;margin-top:.7rem;padding:.75rem;border:1px solid #f2ced2;border-left:4px solid #df4764;border-radius:11px;background:#fff5f6}
.mems-confirm.show{display:block}
.mems-confirm-text{margin:0 0 .6rem;font-size:.66rem;line-height:1.55;color:#3c4557}
.mems-confirm-actions{display:flex;gap:.45rem;flex-wrap:wrap}
.year-filter{display:flex;align-items:center;gap:.45rem}.year-filter select{border:1px solid var(--ui-line);border-radius:9px;padding:.45rem .55rem;font-size:.66rem}
@media(max-width:1050px){.claim-layout{grid-template-columns:1fr}.claim-form-card{position:static}.claim-kpis{grid-template-columns:repeat(2,1fr)}}
@media(max-width:650px){.claim-kpis,.claim-info{grid-template-columns:1fr}.claim-timeline{overflow:auto}.claim-layout{display:block}.claim-history{margin-top:.8rem}}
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
        <div><h1>Medical & Expense Claims</h1><p>Submit supporting documents and follow each claim from review to payment.</p></div>
        <form method="GET" class="year-filter">
            <label style="font-size:.63rem;color:var(--ui-muted)">Year</label>
            <select name="year" onchange="this.form.submit()">
                <?php foreach ($years as $y): ?><option value="<?php echo $y; ?>" <?php echo $y===$year?'selected':''; ?>><?php echo $y; ?></option><?php endforeach; ?>
            </select>
        </form>
    </header>

    <?php echo renderFlash(); ?>

    <section class="claim-kpis">
        <div class="ui-card claim-kpi"><div class="icon"><i class="fas fa-wallet"></i></div><strong><?php echo money($summary['remaining']); ?></strong><span>Remaining annual claim balance</span></div>
        <div class="ui-card claim-kpi"><div class="icon" style="background:var(--ui-green-soft);color:var(--ui-green)"><i class="fas fa-circle-check"></i></div><strong><?php echo money($summary['used']); ?></strong><span>Approved this year</span></div>
        <div class="ui-card claim-kpi"><div class="icon" style="background:var(--ui-orange-soft);color:var(--ui-orange)"><i class="fas fa-hourglass-half"></i></div><strong><?php echo money($summary['in_process']); ?></strong><span>Currently in process</span></div>
        <div class="ui-card claim-kpi"><div class="icon" style="background:var(--ui-blue-soft);color:var(--ui-blue)"><i class="fas fa-money-bill-wave"></i></div><strong><?php echo money($summary['paid']); ?></strong><span>Successfully paid</span></div>
    </section>

    <div class="claim-layout">
        <aside class="ui-card claim-form-card">
            <div class="ui-section-title">
                <div><h2>New Claim</h2><p>Attach a receipt when available.</p></div>
                <div class="ui-icon"><i class="fas fa-plus"></i></div>
            </div>

            <div class="limit-meter">
                <div class="limit-meter-head"><span>Annual limit used</span><strong><?php echo money($summary['used']); ?> / <?php echo money($summary['limit']); ?></strong></div>
                <div class="limit-bar"><span style="width:<?php echo (int)$summary['percent']; ?>%"></span></div>
            </div>

            <?php if ($summary['remaining'] <= 0): ?>
                <div class="ui-toast-note"><i class="fas fa-ban"></i> Your annual claim limit has been fully used for <?php echo $year; ?>.</div>
            <?php else: ?>
            <form method="POST" action="claims.php" enctype="multipart/form-data">
                <?php echo csrfField(); ?><input type="hidden" name="action" value="create">
                <div class="group"><label>Expense date *</label><input type="date" name="claim_date" required max="<?php echo date('Y-m-d'); ?>" value="<?php echo date('Y-m-d'); ?>"></div>
                <div class="group"><label>Claim title *</label><input type="text" name="title" required maxlength="150" placeholder="e.g. Clinic consultation"></div>
                <div class="group"><label>Amount (RM) *</label><input type="number" name="amount" required min="0.01" step="0.01" max="<?php echo $summary['limit']; ?>" placeholder="0.00"></div>
                <div class="group"><label>Description</label><textarea name="description" rows="3" placeholder="Briefly explain the expense..."></textarea></div>
                <div class="group">
                    <label>Receipt / Supporting document</label>
                    <div class="upload-box"><i class="fas fa-cloud-arrow-up"></i><span style="font-size:.63rem;color:#737b8d">PDF, JPG or PNG · max 5MB</span><input style="margin-top:.45rem" type="file" name="receipt" accept=".pdf,.jpg,.jpeg,.png"></div>
                </div>
                <button class="ui-btn ui-btn-primary" style="width:100%" type="submit"><i class="fas fa-paper-plane"></i> Submit claim</button>
            </form>
            <?php endif; ?>
        </aside>

        <section>
            <div class="ui-section-title" style="border:0;padding:.15rem 0 .55rem;margin:0">
                <div><h2>Claim History</h2><p><?php echo count($claims); ?> record(s) in <?php echo $year; ?></p></div>
            </div>

            <div class="claim-history">
            <?php if (!$claims): ?><div class="ui-card ui-empty"><i class="fas fa-receipt"></i>No claims for <?php echo $year; ?>.</div><?php endif; ?>

            <?php foreach ($claims as $c): ?>
                <?php
                    $approvalDone = in_array($c['status'],['approved','rejected'],true)
                                 || ($c['status'] === 'cancelled' && !empty($c['reviewed_at']));
                    $paidDone = $c['status']==='approved' && $c['payment_status']==='successful';
                ?>
                <article class="ui-card claim-card">
                    <div class="claim-top">
                        <div class="claim-title">
                            <div class="claim-icon"><i class="fas fa-file-invoice-dollar"></i></div>
                            <div><strong><?php echo esc($c['title']); ?></strong><small><?php echo formatDate($c['claim_date'],'d M Y'); ?> · Claim #<?php echo (int)$c['id']; ?></small></div>
                        </div>
                        <div class="claim-amount"><?php echo money($c['amount']); ?></div>
                    </div>

                    <div class="claim-info">
                        <div class="info-box"><span>Approval</span><strong><span class="ui-status <?php echo esc($c['status']); ?>"><?php echo claimStatusShort($c['status']); ?></span></strong></div>
                        <div class="info-box"><span>Payment</span><strong><?php echo $c['status']==='approved' ? ($paidDone?'Successful':'Pending') : ($c['status']==='cancelled' ? 'Not payable' : '—'); ?></strong></div>
                        <div class="info-box"><span>Receipt</span><strong><?php if($c['receipt_path']): ?><a target="_blank" rel="noopener" href="<?php echo esc($c['receipt_path']); ?>">View file</a><?php else: ?>Not attached<?php endif; ?></strong></div>
                    </div>

                    <div class="claim-timeline">
                        <div class="step done"><i class="fas fa-check"></i> Submitted</div><div class="line"></div>
                        <div class="step <?php echo $approvalDone?'done':'current'; ?>"><i class="fas <?php echo $approvalDone?'fa-check':'fa-clock'; ?>"></i> Review</div><div class="line"></div>
                        <div class="step <?php echo $paidDone?'done':($c['status']==='approved'?'current':''); ?>"><i class="fas <?php echo $paidDone?'fa-check':'fa-wallet'; ?>"></i> Payment</div>
                    </div>


                    <button type="button" class="flow-btn claim-review-btn"
                            data-flow="claimflow-<?php echo (int) $c['id']; ?>"
                            aria-expanded="false">
                        <i class="fas fa-route"></i> Review
                    </button>

                    <div class="flow-wrap" id="claimflow-<?php echo (int) $c['id']; ?>" hidden>
                        <?php
                            /* Built from the columns the claim workflow writes, so
                               the trail can never disagree with the decision. */
                            $steps = [[
                                'state' => 'done',
                                'title' => 'Claim submitted',
                                'who'   => 'You',
                                'when'  => $c['created_at'] ?? null,
                                'note'  => $c['description'] ?? '',
                            ]];
                            $isCancelled = $c['status'] === 'cancelled';
                            // A cancelled claim may or may not have been approved
                            // first; reviewed_at says which, not the status.
                            if (!$isCancelled || !empty($c['reviewed_at'])) {
                                $steps[] = [
                                    'state' => ($c['status'] === 'approved' || ($isCancelled && !empty($c['reviewed_at']))) ? 'done'
                                             : ($c['status'] === 'rejected' ? 'stopped' : 'waiting'),
                                    'title' => $c['status'] === 'rejected' ? 'Rejected' : 'Approval',
                                    'who'   => $c['reviewer_name'] ?: 'Awaiting review',
                                    'when'  => $c['reviewed_at'] ?? null,
                                    'note'  => $c['admin_remarks'] ?? '',
                                ];
                            }
                            if ($isCancelled) {
                                $byYou = empty($c['cancelled_by']) || (int) $c['cancelled_by'] === (int) $user['id'];
                                $steps[] = [
                                    'state' => 'stopped',
                                    'title' => 'Cancelled',
                                    'who'   => $byYou ? 'By you' : 'By ' . ($c['canceller_name'] ?: 'HR'),
                                    'when'  => $c['cancelled_at'] ?? null,
                                    'note'  => $byYou ? '' : ($c['cancellation_remarks'] ?? ''),
                                ];
                            } elseif ($c['status'] !== 'rejected') {
                                $steps[] = [
                                    'state' => ($c['payment_status'] === 'successful') ? 'done' : 'waiting',
                                    'title' => 'Payment',
                                    'who'   => $c['payer_name'] ?: 'Awaiting payment',
                                    'when'  => $c['paid_at'] ?? null,
                                    'note'  => $c['payment_remarks'] ?? '',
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
                                            <span class="flow-when"><?php echo date('d M Y, g:ia', strtotime($st['when'])); ?></span>
                                        <?php endif; ?>
                                        <?php if (!empty($st['note'])): ?>
                                            <span class="flow-note"><?php echo esc($st['note']); ?></span>
                                        <?php endif; ?>
                                    </div>
                                </li>
                            <?php endforeach; ?>
                        </ol>
                    </div>


                    <?php if ($c['admin_remarks'] || $c['payment_remarks']): ?>
                    <div class="ui-toast-note" style="margin-top:.7rem">
                        <?php if($c['admin_remarks']): ?><strong>Review note:</strong> <?php echo esc($c['admin_remarks']); ?><?php endif; ?>
                        <?php if($c['payment_remarks']): ?><br><strong>Payment note:</strong> <?php echo esc($c['payment_remarks']); ?><?php endif; ?>
                    </div>
                    <?php endif; ?>

                    <div class="claim-foot">
                        <span style="font-size:.59rem;color:var(--ui-muted)">Submitted <?php echo formatDate($c['created_at'],'d M Y, g:ia'); ?></span>
                        <?php if (canCancelClaim($c, $user)): ?>
                        <button type="button" class="ui-btn ui-btn-soft cancel-open"
                                data-target="cancel-<?php echo (int)$c['id']; ?>">
                            <i class="fas fa-ban"></i> Cancel
                        </button>
                        <?php endif; ?>
                    </div>

                    <?php if (canCancelClaim($c, $user)): ?>
                    <!-- In-page confirmation instead of confirm(). A blocked
                         browser dialog returns "No", which made this button
                         silently do nothing on some phones. -->
                    <form method="POST" action="claims.php" class="mems-confirm" id="cancel-<?php echo (int)$c['id']; ?>">
                        <?php echo csrfField(); ?>
                        <input type="hidden" name="action" value="cancel">
                        <input type="hidden" name="claim_id" value="<?php echo (int)$c['id']; ?>">
                        <p class="mems-confirm-text">
                            Cancel <strong><?php echo esc($c['title']); ?></strong> (<?php echo money($c['amount']); ?>)?
                            <?php if ($c['status'] === 'approved'): ?>
                                It is already approved but not yet paid. Cancelling stops the payment
                                and returns <?php echo money($c['amount']); ?> to your annual balance.
                            <?php else: ?>
                                It will be withdrawn before review.
                            <?php endif; ?>
                            This cannot be undone; you would need to submit it again.
                        </p>
                        <div class="mems-confirm-actions">
                            <button type="submit" class="ui-btn ui-btn-danger">Yes, cancel it</button>
                            <button type="button" class="ui-btn ui-btn-soft cancel-close">Keep it</button>
                        </div>
                    </form>
                    <?php endif; ?>
                </article>
            <?php endforeach; ?>
            </div>
        </section>
    </div>
</div>
</main>
</div>

<script>
/* Same expand behaviour as Leave History, so the two pages behave
   identically. Inline rather than a modal: the trail is short and
   keeping it in place means the card stays the single thing to read. */
(function () {
  document.querySelectorAll('.flow-btn').forEach(function (btn) {
    btn.addEventListener('click', function () {
      var box = document.getElementById(btn.getAttribute('data-flow'));
      if (!box) { return; }
      var open = box.hidden;
      box.hidden = !open;
      btn.setAttribute('aria-expanded', open ? 'true' : 'false');
      btn.classList.toggle('open', open);
    });
  });
})();

/* Cancel: first click reveals the strip; "Yes, cancel it" submits. */
(function () {
  document.querySelectorAll('.cancel-open').forEach(function (btn) {
    btn.addEventListener('click', function () {
      var strip = document.getElementById(btn.getAttribute('data-target'));
      if (!strip) { return; }
      document.querySelectorAll('.mems-confirm.show').forEach(function (s) {
        if (s !== strip) { s.classList.remove('show'); }
      });
      strip.classList.toggle('show');
      if (strip.classList.contains('show')) {
        strip.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
      }
    });
  });
  document.querySelectorAll('.mems-confirm').forEach(function (form) {
    var close = form.querySelector('.cancel-close');
    if (close) { close.addEventListener('click', function () { form.classList.remove('show'); }); }
    form.addEventListener('submit', function () {
      var yes = form.querySelector('button[type="submit"]');
      if (yes) { yes.disabled = true; yes.textContent = 'Cancelling…'; }
    });
  });
})();
</script>
</body>
</html>
