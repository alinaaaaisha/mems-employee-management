<?php
/**
 * leave_lib.php - Leave types, entitlement and balance calculation.
 *
 * Load after config.php and helpers.php.
 *
 * ENTITLEMENT MODEL
 * Entitlement is derived from length of service (users.join_date),
 * not stored per employee. Three tiers:
 *      under 2 years        -> days_lt2
 *      2 to under 5 years   -> days_2to5
 *      5 years and above    -> days_gte5
 *
 * BALANCE MODEL
 * Balances are CALCULATED, never stored:
 *      remaining = entitlement - approved days this year
 *
 * This is deliberate. A stored counter drifts the moment an approval is
 * reversed, a record is deleted, or two admins act at once. Approved
 * applications are the single source of truth, so the number is always
 * reconstructable and always agrees with the history the employee sees.
 */

if (!defined('DB_NAME')) {
    die('leave_lib.php must be loaded after config.php');
}

// Uses formatDays() and labelize() from helpers.php.
if (!function_exists('formatDays')) {
    require_once __DIR__ . '/helpers.php';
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
// Leave types
// =====================================================================

/** All active leave types, ordered for display. */
function leaveTypeList(mysqli $conn, $activeOnly = true)
{
    static $cache = [];
    $key = $activeOnly ? 'active' : 'all';
    if (isset($cache[$key])) {
        return $cache[$key];
    }

    $sql = "SELECT * FROM leave_types";
    if ($activeOnly) {
        $sql .= " WHERE is_active = 1";
    }
    $sql .= " ORDER BY sort_order, name";

    $rows = [];
    $res = $conn->query($sql);
    while ($row = $res->fetch_assoc()) {
        $rows[(int) $row['id']] = $row;
    }
    return $cache[$key] = $rows;
}

function leaveTypeById(mysqli $conn, $id)
{
    $types = leaveTypeList($conn, false);
    return $types[(int) $id] ?? null;
}

function leaveTypeByCode(mysqli $conn, $code)
{
    foreach (leaveTypeList($conn, false) as $t) {
        if ($t['code'] === $code) {
            return $t;
        }
    }
    return null;
}

// =====================================================================
// Length of service
// =====================================================================

/**
 * Completed years of service. Returns 0 when join_date is missing,
 * which places the employee in the lowest tier rather than crashing.
 */
function serviceYears($join_date)
{
    if (empty($join_date) || $join_date === '0000-00-00') {
        return 0;
    }
    $join = new DateTime($join_date);
    $now  = new DateTime('today');
    if ($join > $now) {
        return 0;                        // future-dated join date
    }
    return (int) $join->diff($now)->y;
}

function serviceTierLabel($years)
{
    if ($years < 2)  { return 'Under 2 years'; }
    if ($years < 5)  { return '2 to under 5 years'; }
    return '5 years and above';
}

// =====================================================================
// Entitlement
// =====================================================================

/**
 * Days granted for this type at this length of service.
 *
 * @return float|null  null means UNLIMITED (no balance check applies)
 */
function leaveEntitlement(array $type, $years)
{
    if ($type['days_lt2'] === null
        && $type['days_2to5'] === null
        && $type['days_gte5'] === null) {
        return null;                     // unlimited / discretionary
    }

    if ($years < 2) {
        $days = $type['days_lt2'];
    } elseif ($years < 5) {
        $days = $type['days_2to5'];
    } else {
        $days = $type['days_gte5'];
    }

    return $days === null ? null : (float) $days;
}

/**
 * Days already approved for this employee and type.
 *
 * Yearly types count the calendar year. Types flagged once_only
 * (Congratulatory) count across the entire employment instead, since
 * "first marriage only" is not an annual allowance.
 */
function leaveUsed(mysqli $conn, $user_id, $type_id, $year, $onceOnly = false)
{
    if ($onceOnly) {
        $stmt = $conn->prepare(
            "SELECT COALESCE(SUM(total_days), 0) AS used
               FROM leave_applications
              WHERE user_id = ? AND leave_type_id = ? AND status = 'approved'"
        );
        $stmt->bind_param("ii", $user_id, $type_id);
    } else {
        $stmt = $conn->prepare(
            "SELECT COALESCE(SUM(total_days), 0) AS used
               FROM leave_applications
              WHERE user_id = ? AND leave_type_id = ?
                AND status = 'approved' AND YEAR(start_date) = ?"
        );
        $stmt->bind_param("iii", $user_id, $type_id, $year);
    }
    $stmt->execute();
    $used = (float) $stmt->get_result()->fetch_assoc()['used'];
    $stmt->close();
    return $used;
}

/**
 * Days submitted but not yet decided.
 *
 * These do NOT reduce the entitlement - only approved days do. They are
 * reported separately so an employee can see that a request is in
 * flight, rather than applying again for days they have already asked
 * for and then being refused at approval time.
 */
function leavePending(mysqli $conn, $user_id, $type_id, $year, $onceOnly = false)
{
    if ($onceOnly) {
        $stmt = $conn->prepare(
            "SELECT COALESCE(SUM(total_days), 0) AS d
               FROM leave_applications
              WHERE user_id = ? AND leave_type_id = ? AND status = 'pending'"
        );
        $stmt->bind_param("ii", $user_id, $type_id);
    } else {
        $stmt = $conn->prepare(
            "SELECT COALESCE(SUM(total_days), 0) AS d
               FROM leave_applications
              WHERE user_id = ? AND leave_type_id = ?
                AND status = 'pending' AND YEAR(start_date) = ?"
        );
        $stmt->bind_param("iii", $user_id, $type_id, $year);
    }
    $stmt->execute();
    $d = (float) $stmt->get_result()->fetch_assoc()['d'];
    $stmt->close();
    return $d;
}

/**
 * Full picture for one employee and one leave type.
 *
 * @return array entitlement|null, used, remaining|null, unlimited
 */
function leaveBalance(mysqli $conn, array $user, array $type, $year = null)
{
    $year  = $year ?: (int) date('Y');
    $years = serviceYears($user['join_date'] ?? null);

    $once        = ((int) $type['once_only'] === 1);
    $entitlement = leaveEntitlement($type, $years);
    $used        = leaveUsed($conn, $user['id'], $type['id'], $year, $once);
    $pending     = leavePending($conn, $user['id'], $type['id'], $year, $once);

    $remaining = ($entitlement === null) ? null : (float) max($entitlement - $used, 0);

    // What the balance becomes if everything in flight is approved.
    $projected = ($entitlement === null) ? null : (float) max($entitlement - $used - $pending, 0);

    return [
        'type'         => $type,
        'year'         => $year,
        'service_years'=> $years,
        'tier'         => serviceTierLabel($years),
        'once_only'    => $once,
        'unlimited'    => ($entitlement === null),
        'entitlement'  => $entitlement,
        'used'         => $used,
        'pending'      => $pending,
        'remaining'    => $remaining,
        'projected'    => $projected,
    ];
}

/** Balances for every active type, for the leave application screen. */
function allLeaveBalances(mysqli $conn, array $user, $year = null)
{
    $out = [];
    foreach (leaveTypeList($conn) as $type) {
        $out[(int) $type['id']] = leaveBalance($conn, $user, $type, $year);
    }
    return $out;
}

// =====================================================================
// Day counting
// =====================================================================

/**
 * Gazetted public holidays as date => name, for a date range.
 *
 * Cached per request. Weekend holidays are returned too - the caller
 * already skips weekends, but the list is used to TELL the employee
 * which dates were excluded, and naming a Saturday holiday would be
 * confusing, so callers filter for display.
 */
function publicHolidaysBetween(mysqli $conn, $start, $end)
{
    static $cache = [];
    $key = $start . '|' . $end;
    if (isset($cache[$key])) {
        return $cache[$key];
    }

    $out = [];
    $stmt = $conn->prepare(
        "SELECT holiday_date, name
           FROM public_holidays
          WHERE is_active = 1 AND holiday_date BETWEEN ? AND ?
       ORDER BY holiday_date"
    );
    $stmt->bind_param("ss", $start, $end);
    $stmt->execute();
    $res = $stmt->get_result();
    while ($row = $res->fetch_assoc()) {
        $out[$row['holiday_date']] = $row['name'];
    }
    $stmt->close();

    return $cache[$key] = $out;
}

/** Every active holiday in a year, for the client-side preview. */
function publicHolidayDates(mysqli $conn, $year)
{
    $out = [];
    $stmt = $conn->prepare(
        "SELECT holiday_date, name FROM public_holidays
          WHERE is_active = 1 AND YEAR(holiday_date) BETWEEN ? AND ?
       ORDER BY holiday_date"
    );
    $next = $year + 1;
    $stmt->bind_param("ii", $year, $next);
    $stmt->execute();
    $res = $stmt->get_result();
    while ($row = $res->fetch_assoc()) {
        $out[$row['holiday_date']] = $row['name'];
    }
    $stmt->close();
    return $out;
}

/**
 * Working days between two dates, excluding weekends AND gazetted
 * public holidays.
 *
 * $holidays is a date => name map. Passing it in rather than querying
 * here keeps this function testable and avoids a query per call.
 */
function workingDaysBetween($start, $end, array $holidays = [])
{
    $s = strtotime($start);
    $e = strtotime($end);
    if ($s === false || $e === false || $e < $s) {
        return 0;
    }
    $days = 0;
    for ($d = $s; $d <= $e; $d = strtotime('+1 day', $d)) {
        $dow = (int) date('N', $d);      // 1 Mon .. 7 Sun
        if ($dow >= 6) {
            continue;                     // weekend
        }
        if (isset($holidays[date('Y-m-d', $d)])) {
            continue;                     // gazetted public holiday
        }
        $days++;
    }
    return $days;
}

/**
 * Days a leave application consumes.
 *
 * A half day is only meaningful for a single date, so morning or
 * afternoon on a multi-day range is treated as a full-day range - the
 * form prevents that combination, and this is the server-side backstop.
 */
function countLeaveDays($start, $end, $portion = 'full', array $holidays = [])
{
    if ($portion !== 'full' && $start === $end) {
        // A half day on a public holiday is still no leave at all
        return isset($holidays[$start]) ? 0.0 : 0.5;
    }
    return (float) workingDaysBetween($start, $end, $holidays);
}

/**
 * Which holidays inside a range actually reduced the count - weekend
 * holidays are omitted because they would not have been counted anyway.
 */
function excludedHolidays($start, $end, array $holidays)
{
    $out = [];
    $s = strtotime($start);
    $e = strtotime($end);
    if ($s === false || $e === false || $e < $s) {
        return $out;
    }
    for ($d = $s; $d <= $e; $d = strtotime('+1 day', $d)) {
        if ((int) date('N', $d) >= 6) {
            continue;
        }
        $key = date('Y-m-d', $d);
        if (isset($holidays[$key])) {
            $out[$key] = $holidays[$key];
        }
    }
    return $out;
}

function dayPortionLabel($portion)
{
    $map = [
        'full'      => 'Full day',
        'morning'   => 'Morning (half day)',
        'afternoon' => 'Afternoon (half day)',
    ];
    return $map[$portion] ?? 'Full day';
}

function dayPortions()
{
    return ['full', 'morning', 'afternoon'];
}

// =====================================================================
// Validation
// =====================================================================

/** How far ahead leave may be booked, in months. */
function leaveAdvanceMonths()
{
    return 3;
}

/**
 * The last date that may currently be booked.
 *
 * A ROLLING window from today, not a calendar-year rule. In September
 * you can book to December; January is four months out and is refused.
 * In November, January is only two months away and is allowed - so
 * nobody is blocked on 31 December from booking 2 January.
 */
function leaveBookingHorizon()
{
    return date('Y-m-d', strtotime('+' . leaveAdvanceMonths() . ' months'));
}

/**
 * Check an application before it is stored.
 *
 * @return string[] error messages; empty means valid
 */
function validateLeaveRequest(mysqli $conn, array $user, array $type,
                              $start, $end, $portion, $days)
{
    $errors = [];

    if ($start === '' || $end === '') {
        $errors[] = 'Please select both a start and an end date.';
        return $errors;
    }
    if (strtotime($start) > strtotime($end)) {
        $errors[] = 'The end date cannot be before the start date.';
        return $errors;
    }

    // Advance-booking limit
    $horizon = leaveBookingHorizon();
    if (strtotime($start) > strtotime($horizon)) {
        $errors[] = 'Leave can only be applied for up to ' . leaveAdvanceMonths()
                  . ' months ahead. The latest date you can book right now is '
                  . date('d M Y', strtotime($horizon)) . '.';
        return $errors;
    }

    if ($portion !== 'full') {
        if (!(int) $type['allows_halfday']) {
            $errors[] = $type['name'] . ' cannot be taken as a half day.';
        }
        if ($start !== $end) {
            $errors[] = 'A half day applies to a single date only.';
        }
    }

    if ($days <= 0) {
        $errors[] = 'The selected dates contain no working days.';
        return $errors;
    }

    $balance = leaveBalance($conn, $user, $type);

    if (!$balance['unlimited']) {
        if ($balance['entitlement'] <= 0) {
            $errors[] = 'You have no entitlement for ' . $type['name'] . '.';
        } elseif ($days > $balance['remaining']) {
            $errors[] = 'This request is ' . formatDays($days) . ' day(s) but only '
                      . formatDays($balance['remaining']) . ' day(s) of '
                      . $type['name'] . ' remain'
                      . ((int) $type['once_only'] === 1 ? '.' : ' for ' . date('Y') . '.');
        }
    }

    return $errors;
}

// =====================================================================
// Keeping the legacy column honest
// =====================================================================

/**
 * Rewrite users.leave_balance with the calculated annual figure.
 *
 * The column is no longer used for any decision, but the dashboard and
 * older screens still display it. Refreshing it after every approval
 * keeps those screens from showing a stale number.
 */
function syncAnnualLeaveBalance(mysqli $conn, $user_id)
{
    $stmt = $conn->prepare("SELECT id, join_date FROM users WHERE id = ?");
    $stmt->bind_param("i", $user_id);
    $stmt->execute();
    $user = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    $annual = leaveTypeByCode($conn, 'annual');
    if (!$user || !$annual) {
        return;
    }

    $balance   = leaveBalance($conn, $user, $annual);
    $remaining = (int) round($balance['remaining'] ?? 0);

    $stmt = $conn->prepare("UPDATE users SET leave_balance = ? WHERE id = ?");
    $stmt->bind_param("ii", $remaining, $user_id);
    $stmt->execute();
    $stmt->close();

    if (isset($_SESSION['user_id']) && (int) $_SESSION['user_id'] === (int) $user_id) {
        $_SESSION['leave_balance'] = $remaining;
    }
}

// =====================================================================
// Display
// =====================================================================

/** Type name for an application row, honouring the custom "other" name. */
function leaveRowLabel(array $row)
{
    if (!empty($row['type_name'])) {
        $label = $row['type_name'];
        if (!empty($row['other_type'])) {
            $label .= ' — ' . $row['other_type'];
        }
        return $label;
    }
    return labelize($row['leave_type'] ?? 'Leave');
}

function formatEntitlement($value)
{
    return $value === null ? 'Unlimited' : formatDays($value) . ' day(s)';
}

// =====================================================================
// Three-stage leave approval workflow
// =====================================================================

/**
 * Workflow roles by applicant. Staff leave uses all three recorded stages:
 * Supported by HOD -> Acknowledged by Manager -> Approved by HR.
 *
 * HR is the final approver for everyone, because leave is an HR record
 * rather than a Director-level decision. The Director is deliberately NOT
 * in the chain: they can see every application, but nothing waits on them,
 * so leave no longer stalls while the Director is travelling or on leave.
 *
 * The single exception is HR's own leave. Nobody approves themselves, so
 * that one goes to the Director - the only role senior to HR on this.
 */
function leaveWorkflow($applicantRole)
{
    $map = [
        'staff'    => ['supporter' => 'hod',     'acknowledger' => 'manager', 'approver' => 'admin'],
        'hod'      => ['supporter' => 'manager', 'acknowledger' => null,      'approver' => 'admin'],
        'manager'  => ['supporter' => null,      'acknowledger' => null,      'approver' => 'admin'],
        'director' => ['supporter' => null,      'acknowledger' => null,      'approver' => 'admin'],
        // HR cannot approve HR. This is the only route to the Director.
        'admin'    => ['supporter' => null,      'acknowledger' => null,      'approver' => 'director'],
    ];
    $flow = $map[$applicantRole] ?? ['supporter'=>null,'acknowledger'=>null,'approver'=>'admin'];
    // Backward-compatible key used by a few older views.
    $flow['endorser'] = $flow['supporter'];
    return $flow;
}
function leaveEndorserRole($applicantRole){ return leaveWorkflow($applicantRole)['supporter']; }
function leaveAcknowledgerRole($applicantRole){ return leaveWorkflow($applicantRole)['acknowledger']; }
function leaveApproverRole($applicantRole){ return leaveWorkflow($applicantRole)['approver']; }

/**
 * Add the workflow audit columns automatically on upgraded installs.
 *
 * Covers the acknowledgement stage and the cancellation stamp. The name
 * is kept because three pages already call it; treat it as "make sure
 * this table has the columns the workflow writes to".
 */
function ensureLeaveThreeStageSchema(mysqli $conn)
{
    static $done=false; if($done) return; $done=true;
    $cols=[]; $r=$conn->query("SHOW COLUMNS FROM leave_applications");
    while($r && ($row=$r->fetch_assoc())) $cols[$row['Field']]=true;
    if(!isset($cols['acknowledged_by'])) $conn->query("ALTER TABLE leave_applications ADD COLUMN acknowledged_by INT UNSIGNED NULL AFTER endorsed_at");
    if(!isset($cols['acknowledged_at'])) $conn->query("ALTER TABLE leave_applications ADD COLUMN acknowledged_at DATETIME NULL AFTER acknowledged_by");
    if(!isset($cols['cancelled_by']))    $conn->query("ALTER TABLE leave_applications ADD COLUMN cancelled_by INT UNSIGNED NULL AFTER reviewed_at");
    if(!isset($cols['cancelled_at']))    $conn->query("ALTER TABLE leave_applications ADD COLUMN cancelled_at DATETIME NULL AFTER cancelled_by");
    // Own column, NOT admin_remarks: cancelling an approved leave must not
    // overwrite what the approver wrote when they approved it.
    if(!isset($cols['cancellation_remarks'])) $conn->query("ALTER TABLE leave_applications ADD COLUMN cancellation_remarks TEXT NULL AFTER cancelled_at");
}

function leaveStage(array $leave)
{
    $flow=leaveWorkflow($leave['applicant_role'] ?? 'staff');
    if(in_array($leave['status'],['approved','rejected','cancelled'],true))
        return ['stage'=>$leave['status'],'waiting'=>null,'label'=>ucfirst($leave['status'])];
    if($flow['supporter'] && empty($leave['endorsed_at']))
        return ['stage'=>'awaiting_support','waiting'=>$flow['supporter'],'label'=>'Awaiting support'];
    if($flow['acknowledger'] && empty($leave['acknowledged_at']))
        return ['stage'=>'awaiting_acknowledgement','waiting'=>$flow['acknowledger'],'label'=>'Awaiting acknowledgement'];
    return ['stage'=>'awaiting_approval','waiting'=>$flow['approver'],'label'=>'Awaiting approval'];
}

function canEndorseLeave(mysqli $conn,array $leave)
{
    $user=getCurrentUser(); if(!$user || !in_array($leave['status'],['pending','endorsed'],true)) return false;
    if((int)$leave['user_id']===(int)$user['id'] || !empty($leave['endorsed_at'])) return false;
    $role=leaveWorkflow($leave['applicant_role']??'staff')['supporter'];
    if(!$role || currentRole()!==$role) return false;
    if($role==='hod'){ $scope=managedDepartmentIds($conn); if($scope!==null && !in_array((int)$leave['department_id'],$scope,true)) return false; }
    return true;
}
function canAcknowledgeLeave(mysqli $conn,array $leave)
{
    $user=getCurrentUser(); if(!$user || (int)$leave['user_id']===(int)$user['id']) return false;
    $flow=leaveWorkflow($leave['applicant_role']??'staff');
    return $flow['acknowledger'] && currentRole()===$flow['acknowledger'] && !empty($leave['endorsed_at']) && empty($leave['acknowledged_at']) && !in_array($leave['status'],['approved','rejected','cancelled'],true);
}
function canApproveLeaveApplication(mysqli $conn,array $leave)
{
    $user=getCurrentUser(); if(!$user || (int)$leave['user_id']===(int)$user['id']) return false;
    if(in_array($leave['status'],['approved','rejected','cancelled'],true)) return false;
    $flow=leaveWorkflow($leave['applicant_role']??'staff');
    if($flow['supporter'] && empty($leave['endorsed_at'])) return false;
    if($flow['acknowledger'] && empty($leave['acknowledged_at'])) return false;
    return currentRole()===$flow['approver'];
}
function canActOnLeaveApplication(mysqli $conn,array $leave){ return canEndorseLeave($conn,$leave)||canAcknowledgeLeave($conn,$leave)||canApproveLeaveApplication($conn,$leave); }

// =====================================================================
// Cancellation
// =====================================================================

/**
 * May this application still be cancelled, and by this person?
 *
 * The gate is the START DATE, not the status. An approved leave that has
 * not begun is still only a plan, and plans change. Once the first day
 * has arrived the record describes something that actually happened, and
 * erasing it would put the leave balance out of step with who was
 * physically absent - so from that morning on it is history, not a
 * booking.
 *
 * Employees cancel their own. HR may cancel on anyone's behalf, because
 * HR is who takes the phone call when someone's plans fall through.
 */
function canCancelLeave(array $leave, ?array $user = null)
{
    $user = $user ?: getCurrentUser();
    if (!$user) {
        return false;
    }
    // Nothing to withdraw from a decision that already went against it,
    // and cancelling twice is not a thing.
    if (in_array($leave['status'], ['rejected', 'cancelled'], true)) {
        return false;
    }
    if (strtotime($leave['start_date']) <= strtotime('today')) {
        return false;
    }
    if ((int) $leave['user_id'] === (int) $user['id']) {
        return true;
    }
    return currentRole() === 'admin';
}

/**
 * Mark an application cancelled.
 *
 * The days come back on their own. The balance is SUM(total_days) over
 * APPROVED rows, and a cancelled row is no longer approved, so nothing
 * is added back by hand - which is the whole reason the balance was
 * never stored as a counter in the first place.
 */
function cancelLeaveApplication(mysqli $conn, array $leave, array $actor, $reason = '')
{
    $leaveId = (int) $leave['id'];
    $actorId = (int) $actor['id'];
    $reason  = trim((string) $reason);

    if ($reason !== '') {
        $stmt = $conn->prepare(
            "UPDATE leave_applications
                SET status = 'cancelled', cancelled_by = ?, cancelled_at = NOW(),
                    cancellation_remarks = ?
              WHERE id = ?"
        );
        $stmt->bind_param("isi", $actorId, $reason, $leaveId);
    } else {
        $stmt = $conn->prepare(
            "UPDATE leave_applications
                SET status = 'cancelled', cancelled_by = ?, cancelled_at = NOW()
              WHERE id = ?"
        );
        $stmt->bind_param("ii", $actorId, $leaveId);
    }
    $stmt->execute();
    $stmt->close();

    syncAnnualLeaveBalance($conn, (int) $leave['user_id']);
}

function leaveStatusBadgeClass($status)
{
    $map = [
        'pending'   => 'pending',
        'endorsed'  => 'endorsed',
        'approved'  => 'approved',
        'rejected'  => 'rejected',
        'cancelled' => 'cancelled',
    ];
    return $map[$status] ?? 'pending';
}

function leaveStatusShort($status)
{
    $map = [
        'pending'   => 'Pending',
        'endorsed'  => 'Endorsed',
        'approved'  => 'Approved',
        'rejected'  => 'Rejected',
        'cancelled' => 'Cancelled',
    ];
    return $map[$status] ?? ucfirst((string) $status);
}
