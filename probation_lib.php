<?php
/**
 * probation_lib.php - probation tracking and automatic confirmation.
 *
 * Probation converts to confirmed once an employee has served the
 * company probation period, counted from their join date.
 *
 * There is no scheduler on XAMPP, so the conversion is checked when
 * someone signs in and when Admin/HR opens Manage Users. A once-a-day
 * guard keeps that cheap.
 *
 * The important detail: an employee is stamped with the date they
 * BECAME due, not the date the check happened to run. A week with no
 * logins therefore does not push anyone's confirmation date later.
 *
 * Load after config.php and helpers.php.
 */

if (!defined('DB_NAME')) {
    die('probation_lib.php must be loaded after config.php');
}
if (!function_exists('esc')) {
    require_once __DIR__ . '/helpers.php';
}

/** Company probation length in days. */
function probationDays(mysqli $conn)
{
    static $cached = null;
    if ($cached !== null) {
        return $cached;
    }
    $days = 90;
    try {
        $stmt = $conn->prepare("SELECT setting_value FROM settings WHERE setting_key = 'probation_days'");
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if ($row && (int) $row['setting_value'] > 0) {
            $days = (int) $row['setting_value'];
        }
    } catch (Throwable $e) {
    }
    return $cached = $days;
}

/** Is automatic conversion switched on? */
function probationAutoConfirm(mysqli $conn)
{
    try {
        $stmt = $conn->prepare("SELECT setting_value FROM settings WHERE setting_key = 'probation_auto_confirm'");
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        return !$row || $row['setting_value'] === '1';
    } catch (Throwable $e) {
        return false;
    }
}

/**
 * The date an employee's probation ends.
 *
 * @return string|null Y-m-d, or null when no join date is on record
 */
function probationDueDate($joinDate, $days)
{
    if (empty($joinDate) || $joinDate === '0000-00-00') {
        return null;
    }
    $ts = strtotime($joinDate);
    if ($ts === false) {
        return null;
    }
    return date('Y-m-d', strtotime('+' . (int) $days . ' days', $ts));
}

/**
 * Days remaining on probation. Negative means already due.
 *
 * @return int|null null when there is no join date to count from
 */
function probationDaysLeft($joinDate, $days)
{
    $due = probationDueDate($joinDate, $days);
    if ($due === null) {
        return null;
    }
    $today = new DateTime('today', new DateTimeZone('Asia/Kuala_Lumpur'));
    $dueDt = new DateTime($due, new DateTimeZone('Asia/Kuala_Lumpur'));
    return (int) $today->diff($dueDt)->format('%r%a');
}

/**
 * Convert everyone whose probation has fallen due.
 *
 * Runs at most once per calendar day. Safe to call from anywhere; it
 * never throws and never blocks the page that called it.
 *
 * @param bool $force skip the once-a-day guard
 * @return int how many employees were converted
 */
function runProbationConfirmations(mysqli $conn, $force = false)
{
    try {
        if (!probationAutoConfirm($conn)) {
            return 0;
        }

        $today = (new DateTime('now', new DateTimeZone('Asia/Kuala_Lumpur')))->format('Y-m-d');

        if (!$force) {
            $stmt = $conn->prepare("SELECT setting_value FROM settings WHERE setting_key = 'probation_last_run'");
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            if ($row && $row['setting_value'] === $today) {
                return 0;   // already checked today
            }
        }

        $days = probationDays($conn);

        // Stamp confirmed_on with the date they became due, not today.
        // confirmed_by stays NULL, which is what marks this as automatic.
        $stmt = $conn->prepare(
            "UPDATE users
                SET confirmation_status = 'confirmed',
                    confirmed_on = DATE_ADD(join_date, INTERVAL ? DAY),
                    confirmed_by = NULL
              WHERE confirmation_status = 'probation'
                AND join_date IS NOT NULL
                AND join_date <> '0000-00-00'
                AND DATE_ADD(join_date, INTERVAL ? DAY) <= ?
                AND employment_status IN ('active')"
        );
        $stmt->bind_param("iis", $days, $days, $today);
        $stmt->execute();
        $changed = $stmt->affected_rows;
        $stmt->close();

        // Record the run whether or not anyone converted
        $stmt = $conn->prepare(
            "INSERT INTO settings (setting_key, setting_value, description)
             VALUES ('probation_last_run', ?, 'Date the automatic check last ran')
             ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)"
        );
        $stmt->bind_param("s", $today);
        $stmt->execute();
        $stmt->close();

        return (int) $changed;
    } catch (Throwable $e) {
        // Confirmation is a background concern; it must never break a login
        return 0;
    }
}

/**
 * Confirm one employee immediately, by hand.
 *
 * Used when HR issues a confirmation letter early. confirmed_by is set,
 * which is how the record distinguishes this from an automatic
 * conversion.
 */
function confirmEmployeeNow(mysqli $conn, $userId, $adminId)
{
    $today = (new DateTime('now', new DateTimeZone('Asia/Kuala_Lumpur')))->format('Y-m-d');
    $stmt = $conn->prepare(
        "UPDATE users
            SET confirmation_status = 'confirmed',
                confirmed_on = ?,
                confirmed_by = ?
          WHERE id = ? AND confirmation_status = 'probation'"
    );
    $stmt->bind_param("sii", $today, $adminId, $userId);
    $stmt->execute();
    $ok = $stmt->affected_rows > 0;
    $stmt->close();
    return $ok;
}

/**
 * Put an employee back on probation.
 *
 * Needed when someone is confirmed in error, and when a new hire is
 * recorded with the wrong join date.
 */
function revertToProbation(mysqli $conn, $userId)
{
    $stmt = $conn->prepare(
        "UPDATE users
            SET confirmation_status = 'probation',
                confirmed_on = NULL,
                confirmed_by = NULL
          WHERE id = ?"
    );
    $stmt->bind_param("i", $userId);
    $stmt->execute();
    $ok = $stmt->affected_rows > 0;
    $stmt->close();
    return $ok;
}

/** A short human description of where someone stands. */
function probationLabel(array $user, $days)
{
    if (($user['confirmation_status'] ?? 'probation') === 'confirmed') {
        if (!empty($user['confirmed_on'])) {
            return 'Confirmed ' . date('d M Y', strtotime($user['confirmed_on']));
        }
        return 'Confirmed';
    }

    $left = probationDaysLeft($user['join_date'] ?? null, $days);
    if ($left === null) {
        return 'On probation (no join date on record)';
    }
    if ($left < 0) {
        return 'Due for confirmation';
    }
    if ($left === 0) {
        return 'Due today';
    }
    return $left . ' day(s) of probation left';
}
