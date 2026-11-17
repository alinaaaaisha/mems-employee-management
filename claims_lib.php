<?php
/**
 * claims_lib.php - Centralised claim logic.
 *
 * Load after config.php, helpers.php and roles.php.
 *
 * CLAIM WORKFLOW
 *   1. Employee submits                        -> status = pending
 *   2. Admin reviews and sends to director     -> status = endorsed
 *   3. Admin records the director's decision   -> status = approved / rejected
 *   4. Admin records payment                   -> payment_status = successful
 *
 * The director does not use the system. Step 3 is the admin recording a
 * decision that was made outside it.
 */

if (!defined('DB_NAME')) {
    die('claims_lib.php must be loaded after config.php');
}

// The workflow and cancellation checks call currentRole(),
// managedDepartmentIds() and canActOnClaim() from roles.php. Loaded here
// rather than trusted to the page: leave_history.php never required it
// and only worked because sidebar.php happened to load it further down -
// the same pattern that caused the blank-page esc() failures.
if (!function_exists('currentRole')) {
    require_once __DIR__ . '/roles.php';
}

// =====================================================================
// Settings
// =====================================================================

/** Annual claim limit in RM. Read from the settings table. */
function claimAnnualLimit(mysqli $conn)
{
    static $limit = null;
    if ($limit !== null) {
        return $limit;
    }

    $stmt = $conn->prepare("SELECT setting_value FROM settings WHERE setting_key = 'claim_annual_limit'");
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    return $limit = $row ? (float) $row['setting_value'] : 500.00;
}

// =====================================================================
// Claim balance
// =====================================================================

/**
 * Summary of one employee's claims for a calendar year.
 *
 * IMPORTANT: only claims with status 'approved' count against the limit.
 * 'pending' and 'endorsed' claims do NOT reserve any balance - that is a
 * deliberate design choice. The consequence is that claims in progress can
 * total more than the limit, so the real enforcement happens at APPROVAL
 * time, not at submission. See claimWouldExceedLimit().
 */
function claimSummary(mysqli $conn, $user_id, $year = null)
{
    $year = $year ?: (int) date('Y');

    $stmt = $conn->prepare(
        "SELECT
            COALESCE(SUM(CASE WHEN status = 'approved' THEN amount ELSE 0 END), 0) AS used,
            COALESCE(SUM(CASE WHEN status IN ('pending','endorsed') THEN amount ELSE 0 END), 0) AS in_process,
            COALESCE(SUM(CASE WHEN status = 'approved' AND payment_status = 'successful'
                              THEN amount ELSE 0 END), 0) AS paid,
            COUNT(*) AS total_claims,
            SUM(status = 'pending')  AS pending_count,
            SUM(status = 'endorsed') AS endorsed_count,
            SUM(status = 'approved') AS approved_count,
            SUM(status = 'rejected') AS rejected_count
         FROM claims
        WHERE user_id = ? AND YEAR(claim_date) = ?"
    );
    $stmt->bind_param("ii", $user_id, $year);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    $limit = claimAnnualLimit($conn);
    $used  = (float) $row['used'];

    $row['year']      = $year;
    $row['limit']     = $limit;
    $row['used']      = $used;
    $row['remaining'] = (float) max($limit - $used, 0);
    $row['percent']   = $limit > 0 ? min(round($used / $limit * 100), 100) : 0;

    return $row;
}

/**
 * Would approving this claim push the employee over the annual limit?
 *
 * This is the real enforcement point. Called before an admin marks a
 * claim as 'approved'.
 *
 * @return float|false  The overshoot amount if it would exceed, else false
 */
function claimWouldExceedLimit(mysqli $conn, $user_id, $amount, $year, $exclude_claim_id = 0)
{
    $stmt = $conn->prepare(
        "SELECT COALESCE(SUM(amount), 0) AS used
           FROM claims
          WHERE user_id = ? AND YEAR(claim_date) = ?
            AND status = 'approved' AND id <> ?"
    );
    $stmt->bind_param("iii", $user_id, $year, $exclude_claim_id);
    $stmt->execute();
    $used = (float) $stmt->get_result()->fetch_assoc()['used'];
    $stmt->close();

    $limit = claimAnnualLimit($conn);
    $total = $used + (float) $amount;

    return ($total > $limit + 0.001) ? round($total - $limit, 2) : false;
}

// =====================================================================
// Display
// =====================================================================

function claimStatuses()
{
    return ['pending', 'approved', 'rejected', 'cancelled'];
}

function claimStatusLabel($status)
{
    $map = [
        'pending'  => 'Awaiting admin review',
        'approved' => 'Approved',
        'rejected' => 'Rejected',
        'cancelled'=> 'Cancelled',
    ];
    return $map[$status] ?? ucfirst((string) $status);
}

function claimStatusShort($status)
{
    $map = [
        'pending'  => 'Pending',
        'approved' => 'Approved',
        'rejected' => 'Rejected',
        'cancelled'=> 'Cancelled',
    ];
    return $map[$status] ?? ucfirst((string) $status);
}

function paymentStatusLabel($status)
{
    return $status === 'successful' ? 'Paid' : 'Awaiting payment';
}

/** CSS badge class for a claim status. */
function claimStatusClass($status)
{
    $map = [
        'pending'  => 'pending',
        'approved' => 'approved',
        'rejected' => 'rejected',
        'cancelled'=> 'cancelled',
    ];
    return $map[$status] ?? 'pending';
}

// =====================================================================
// Cancellation
// =====================================================================

/**
 * Make sure claims can hold a cancellation.
 *
 * claims.status is an ENUM, and 'cancelled' was never one of its values.
 * Rather than hard-coding a full ALTER that assumes the current list (and
 * silently drops any value added on another copy of the database), this
 * reads the live definition and appends 'cancelled' to whatever is there.
 * Runs once per request and does nothing once the column is up to date.
 */
function ensureClaimCancelSchema(mysqli $conn)
{
    static $done = false;
    if ($done) { return; }
    $done = true;

    $cols = [];
    $res  = $conn->query("SHOW COLUMNS FROM claims");
    while ($res && ($row = $res->fetch_assoc())) {
        $cols[$row['Field']] = $row;
    }

    $st = $cols['status'] ?? null;
    if ($st && stripos($st['Type'], 'enum(') === 0 && stripos($st['Type'], "'cancelled'") === false) {
        $type    = substr($st['Type'], 0, -1) . ",'cancelled')";
        $null    = ($st['Null'] === 'YES') ? 'NULL' : 'NOT NULL';
        $default = ($st['Default'] !== null)
            ? " DEFAULT '" . $conn->real_escape_string($st['Default']) . "'"
            : '';
        $conn->query("ALTER TABLE claims MODIFY status {$type} {$null}{$default}");
    }

    if (!isset($cols['cancelled_by'])) {
        $conn->query("ALTER TABLE claims ADD COLUMN cancelled_by INT UNSIGNED NULL");
    }
    if (!isset($cols['cancelled_at'])) {
        $conn->query("ALTER TABLE claims ADD COLUMN cancelled_at DATETIME NULL");
    }
    if (!isset($cols['cancellation_remarks'])) {
        $conn->query("ALTER TABLE claims ADD COLUMN cancellation_remarks TEXT NULL");
    }
}

/**
 * May this claim still be cancelled, and by this person?
 *
 * The line is PAYMENT, the claims equivalent of a leave's start date.
 * Until the money has gone out, an approved claim is still only a
 * promise and can be withdrawn - which also frees that amount back into
 * the annual limit, since only approved claims count against it. Once
 * paid, the record describes money that actually moved and stays as is.
 *
 * The claimant can cancel their own. The person who would approve it
 * (HR, or the Director for HR's own claims) can cancel on their behalf.
 */
function canCancelClaim(array $claim, ?array $user = null)
{
    $user = $user ?: getCurrentUser();
    if (!$user) {
        return false;
    }
    if (in_array($claim['status'], ['rejected', 'cancelled'], true)) {
        return false;
    }
    if (($claim['payment_status'] ?? '') === 'successful') {
        return false;
    }
    if ((int) $claim['user_id'] === (int) $user['id']) {
        return true;
    }
    return !empty($claim['applicant_role']) && canActOnClaim($claim);
}

/**
 * Mark a claim cancelled. Nothing is deleted: the receipt, the amount
 * and any earlier decision all stay on record. The previous version of
 * claims.php ran DELETE here, which erased the claim and left its receipt
 * file orphaned in uploads/receipts/.
 */
function cancelClaim(mysqli $conn, array $claim, array $actor, $reason = '')
{
    $claimId = (int) $claim['id'];
    $actorId = (int) $actor['id'];
    $reason  = trim((string) $reason);

    $stmt = $conn->prepare(
        "UPDATE claims
            SET status = 'cancelled', cancelled_by = ?, cancelled_at = NOW(),
                cancellation_remarks = ?
          WHERE id = ?"
    );
    $stmt->bind_param("isi", $actorId, $reason, $claimId);
    $stmt->execute();
    $ok = $stmt->affected_rows > 0;
    $stmt->close();
    return $ok;
}

// =====================================================================
// Leave types
// =====================================================================

/** Leave types an applicant can choose from. */
function selectableLeaveTypes()
{
    return [
        'annual'              => 'Annual Leave',
        'emergency'           => 'Emergency Leave',
        'sick'                => 'Sick Leave',
        'medical_certificate' => 'Sick Leave with MC',
        'unpaid'              => 'Unpaid Leave',
        'other'               => 'Other — please specify',
    ];
}

/**
 * Display name for a leave type. For 'other', show the custom name the
 * applicant typed in.
 */
function leaveTypeLabel(array $leave)
{
    if ($leave['leave_type'] === 'other') {
        $custom = trim((string) ($leave['other_type'] ?? ''));
        return $custom !== '' ? $custom . ' (Other)' : 'Other';
    }
    return labelize($leave['leave_type']);
}

/**
 * Leave types that REQUIRE remarks when an admin or manager decides.
 * Emergency leave is granted or refused at discretion, so the reason must
 * be recorded for the audit trail.
 */
function leaveTypesRequiringRemarks()
{
    return ['emergency', 'other'];
}

function leaveRequiresRemarks($leave_type)
{
    return in_array($leave_type, leaveTypesRequiringRemarks(), true);
}
