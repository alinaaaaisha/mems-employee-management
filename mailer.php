<?php
/**
 * mailer.php - No-reply notification email for MEMS.
 *
 * Load after config.php and helpers.php.
 *
 * DESIGN
 * Every send attempt is written to email_log BEFORE the outcome
 * matters, so a notification can never fail silently. If SMTP is off or
 * misconfigured the memo still publishes and the log records 'skipped'
 * or 'failed' with the reason - publishing must never be blocked by a
 * mail server being unreachable.
 *
 * SMTP credentials live in the settings table, not in this file, so
 * they can be changed without editing code and are not committed.
 */

if (!defined('DB_NAME')) {
    die('mailer.php must be loaded after config.php');
}

/**
 * PHPMailer is loaded defensively.
 *
 * A missing library must not take down Manage Memos - publishing a memo
 * is the core function, email is the extra. If the folder is absent the
 * page still works and notifications are logged as 'skipped' with the
 * reason, which is far more useful than a fatal error.
 */
define('MEMS_MAILER_LIB',
    is_file(__DIR__ . '/PHPMailer/PHPMailer.php') &&
    is_file(__DIR__ . '/PHPMailer/SMTP.php') &&
    is_file(__DIR__ . '/PHPMailer/Exception.php')
);

if (MEMS_MAILER_LIB) {
    require_once __DIR__ . '/PHPMailer/Exception.php';
    require_once __DIR__ . '/PHPMailer/PHPMailer.php';
    require_once __DIR__ . '/PHPMailer/SMTP.php';
}

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception as MailException;

// =====================================================================
// Settings
// =====================================================================

function mailSettings(mysqli $conn)
{
    static $cache = null;
    if ($cache !== null) {
        return $cache;
    }

    $defaults = [
        'smtp_enabled'    => '0',
        'smtp_host'       => 'smtp.gmail.com',
        'smtp_port'       => '587',
        'smtp_encryption' => 'tls',
        'smtp_username'   => '',
        'smtp_password'   => '',
        'smtp_from_email' => 'noreply@example.com',
        'smtp_from_name'  => 'MEMS No-Reply',
    ];

    $res = $conn->query("SELECT setting_key, setting_value FROM settings WHERE setting_key LIKE 'smtp_%'");
    while ($row = $res->fetch_assoc()) {
        $defaults[$row['setting_key']] = $row['setting_value'];
    }
    return $cache = $defaults;
}

/** SMTP is usable only when switched on AND actually filled in. */
function mailIsConfigured(mysqli $conn)
{
    if (!MEMS_MAILER_LIB) {
        return false;
    }
    $s = mailSettings($conn);
    return $s['smtp_enabled'] === '1'
        && trim($s['smtp_username']) !== ''
        && trim($s['smtp_password']) !== ''
        && trim($s['smtp_host']) !== '';
}

// =====================================================================
// Recipients
// =====================================================================

/**
 * Everyone a memo should reach, following the same visibility rule the
 * Memos page uses: role must match (or 'all'), and if the memo targets
 * a department the recipient must be in it.
 *
 * Inactive and resigned staff are excluded - notifying someone who has
 * left is both pointless and a small data leak.
 */
function memoRecipients(mysqli $conn, $target_role, $target_department_id = null)
{
    $sql = "SELECT id, fullname, email, role
              FROM users
             WHERE email <> ''
               AND employment_status = 'active'";
    $types = '';
    $params = [];

    if ($target_role !== 'all') {
        $sql   .= " AND role = ?";
        $types .= 's';
        $params[] = $target_role;
    }
    if (!empty($target_department_id)) {
        $sql   .= " AND department_id = ?";
        $types .= 'i';
        $params[] = (int) $target_department_id;
    }
    $sql .= " ORDER BY fullname";

    $stmt = $conn->prepare($sql);
    if ($types !== '') {
        $stmt->bind_param($types, ...$params);
    }
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    return $rows;
}

// =====================================================================
// Composition
// =====================================================================

function memoEmailSubject(array $memo)
{
    $prefix = strtoupper($memo['priority']) === 'URGENT' ? '[URGENT] ' : '';
    return $prefix . 'MEMS Memo: ' . $memo['title'];
}

function memoEmailBody(array $memo, array $recipient, $authorName)
{
    $title    = htmlspecialchars($memo['title'], ENT_QUOTES, 'UTF-8');
    $content  = nl2br(htmlspecialchars($memo['content'], ENT_QUOTES, 'UTF-8'));
    $name     = htmlspecialchars($recipient['fullname'], ENT_QUOTES, 'UTF-8');
    $author   = htmlspecialchars($authorName, ENT_QUOTES, 'UTF-8');
    $priority = htmlspecialchars(ucfirst($memo['priority']), ENT_QUOTES, 'UTF-8');
    $date     = date('d M Y, g:i a');

    return <<<HTML
<!DOCTYPE html>
<html>
<body style="margin:0;padding:0;background:#FDF8EE;font-family:Arial,Helvetica,sans-serif;">
  <table width="100%" cellpadding="0" cellspacing="0" style="background:#FDF8EE;padding:24px 0;">
    <tr><td align="center">
      <table width="600" cellpadding="0" cellspacing="0"
             style="background:#ffffff;border-radius:12px;overflow:hidden;
                    border:1px solid #EBE1D3;max-width:600px;">
        <tr>
          <td style="background:#8D6E63;padding:20px 28px;color:#ffffff;">
            <div style="font-size:18px;font-weight:bold;">Micro-CTL Automation Sdn. Bhd.</div>
            <div style="font-size:12px;opacity:.85;margin-top:2px;">Employee Management System</div>
          </td>
        </tr>
        <tr>
          <td style="padding:28px;">
            <p style="margin:0 0 14px;color:#1F1B18;font-size:15px;">Dear {$name},</p>
            <p style="margin:0 0 18px;color:#8A7C73;font-size:14px;">
              A new memo has been published on MEMS.
            </p>
            <table width="100%" cellpadding="0" cellspacing="0"
                   style="background:#F7F1E6;border:1px solid #EBE1D3;border-radius:10px;">
              <tr><td style="padding:18px 20px;">
                <div style="font-size:11px;letter-spacing:.05em;text-transform:uppercase;
                            color:#8A7C73;margin-bottom:6px;">Priority: {$priority}</div>
                <div style="font-size:17px;font-weight:bold;color:#1F1B18;margin-bottom:12px;">{$title}</div>
                <div style="font-size:14px;color:#4A423C;line-height:1.6;">{$content}</div>
              </td></tr>
            </table>
            <p style="margin:18px 0 0;color:#8A7C73;font-size:12px;">
              Published by {$author} on {$date}.
            </p>
            <p style="margin:18px 0 0;color:#8A7C73;font-size:14px;">
              Please log in to MEMS to mark this memo as read.
            </p>
          </td>
        </tr>
        <tr>
          <td style="background:#F7F1E6;padding:16px 28px;border-top:1px solid #EBE1D3;
                     color:#8A7C73;font-size:11px;line-height:1.5;">
            This is an automated message from an unmonitored address.
            Please do not reply to this email. For assistance, contact
            your HR &amp; Admin department directly.
          </td>
        </tr>
      </table>
    </td></tr>
  </table>
</body>
</html>
HTML;
}

// =====================================================================
// Sending
// =====================================================================

/**
 * Notify everyone targeted by a memo.
 *
 * Never throws. A mail failure must not roll back a published memo, so
 * problems are recorded in email_log and summarised in the return value.
 *
 * @return array ['sent' => int, 'failed' => int, 'skipped' => int, 'total' => int, 'reason' => string]
 */
function sendMemoNotifications(mysqli $conn, array $memo, $authorName, $sent_by)
{
    try {
        $recipients = memoRecipients($conn, $memo['target_role'], $memo['target_department_id'] ?? null);
    } catch (Throwable $e) {
        return ['sent' => 0, 'failed' => 0, 'skipped' => 0, 'total' => 0,
                'reason' => 'Could not determine recipients: ' . $e->getMessage()];
    }
    $result = ['sent' => 0, 'failed' => 0, 'skipped' => 0,
               'total' => count($recipients), 'reason' => ''];

    if (empty($recipients)) {
        $result['reason'] = 'No active employees match this memo audience.';
        return $result;
    }

    $configured = mailIsConfigured($conn);
    if (!$configured) {
        $result['reason'] = MEMS_MAILER_LIB
            ? 'SMTP is not configured, so nothing was sent. '
              . 'The intended recipients are recorded in the email log.'
            : 'The PHPMailer folder is missing, so nothing was sent. '
              . 'The intended recipients are recorded in the email log.';
    }

    $subject = memoEmailSubject($memo);
    $s       = mailSettings($conn);

    $mail = null;
    if ($configured) {
        try {
            $mail = new PHPMailer(true);
            $mail->isSMTP();
            $mail->Host       = $s['smtp_host'];
            $mail->Port       = (int) $s['smtp_port'];
            $mail->SMTPAuth   = true;
            $mail->Username   = $s['smtp_username'];
            $mail->Password   = $s['smtp_password'];
            $mail->SMTPSecure = ($s['smtp_encryption'] === 'ssl')
                ? PHPMailer::ENCRYPTION_SMTPS
                : PHPMailer::ENCRYPTION_STARTTLS;
            $mail->CharSet    = 'UTF-8';
            // Keep a slow or unreachable server from hanging the page
            $mail->Timeout    = 10;
            $mail->setFrom($s['smtp_from_email'], $s['smtp_from_name']);
            $mail->isHTML(true);
        } catch (Throwable $e) {
            $configured = false;
            $result['reason'] = 'SMTP setup failed: ' . $e->getMessage();
        }
    }

    // The log table may not exist yet if the migration has not been run.
    // This function promises never to throw, so a missing table degrades
    // to "sent but not logged" rather than taking down memo publishing.
    $log = null;
    try {
        $log = $conn->prepare(
            "INSERT INTO email_log
                (memo_id, recipient_id, recipient, subject, body_preview,
                 status, error_message, sent_by)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)"
        );
    } catch (Throwable $e) {
        $result['reason'] = trim($result['reason'] . ' Email log unavailable ('
            . $e->getMessage() . ') - run mems_s4_email.sql to create it.');
    }

    foreach ($recipients as $r) {
        $status = 'skipped';
        $error  = null;

        if ($configured && $mail) {
            try {
                $mail->clearAddresses();
                $mail->addAddress($r['email'], $r['fullname']);
                $mail->Subject = $subject;
                $mail->Body    = memoEmailBody($memo, $r, $authorName);
                $mail->AltBody = strip_tags($memo['content']);
                $mail->send();
                $status = 'sent';
            } catch (MailException $e) {
                $status = 'failed';
                $error  = substr($mail->ErrorInfo ?: $e->getMessage(), 0, 500);
            } catch (Throwable $e) {
                $status = 'failed';
                $error  = substr($e->getMessage(), 0, 500);
            }
        }

        $result[$status]++;

        if ($log) {
            $preview = substr(strip_tags($memo['content']), 0, 500);
            $memo_id = (int) $memo['id'];
            try {
                $log->bind_param(
                    "iisssssi",
                    $memo_id, $r['id'], $r['email'], $subject, $preview,
                    $status, $error, $sent_by
                );
                $log->execute();
            } catch (Throwable $e) {
                // A logging failure must not abort the remaining sends
            }
        }
    }
    if ($log) {
        $log->close();
    }

    return $result;
}

/** Human-readable summary for the flash message. */
function mailResultSummary(array $r)
{
    if ($r['total'] === 0) {
        return $r['reason'];
    }
    $parts = [];
    if ($r['sent'])    { $parts[] = $r['sent'] . ' email(s) sent'; }
    if ($r['failed'])  { $parts[] = $r['failed'] . ' failed'; }
    if ($r['skipped']) { $parts[] = $r['skipped'] . ' queued (not sent)'; }
    $text = implode(', ', $parts) . ' to ' . $r['total'] . ' recipient(s).';
    return $r['reason'] ? $text . ' ' . $r['reason'] : $text;
}

// =====================================================================
// Shared plumbing for every notification type
// =====================================================================

/** Is a given notification type switched on? */
function notifyEnabled(mysqli $conn, $type)
{
    static $cache = [];
    if (isset($cache[$type])) {
        return $cache[$type];
    }
    $key = 'notify_' . $type;
    $stmt = $conn->prepare("SELECT setting_value FROM settings WHERE setting_key = ?");
    $stmt->bind_param("s", $key);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $cache[$type] = ($row ? $row['setting_value'] === '1' : true);
}

/**
 * Standard MEMS email shell.
 *
 * Every notification uses this frame so they look like one system.
 * $rows is an array of [label, value] shown as a detail table, and
 * $note is optional closing text.
 */
function mailShell($heading, $greetingName, $intro, array $rows = [], $note = '', $accent = '#8D6E63')
{
    $h  = htmlspecialchars($heading, ENT_QUOTES, 'UTF-8');
    $nm = htmlspecialchars($greetingName, ENT_QUOTES, 'UTF-8');
    $in = htmlspecialchars($intro, ENT_QUOTES, 'UTF-8');

    $table = '';
    foreach ($rows as $r) {
        $label = htmlspecialchars($r[0], ENT_QUOTES, 'UTF-8');
        $value = nl2br(htmlspecialchars((string) $r[1], ENT_QUOTES, 'UTF-8'));
        $table .= '<tr>'
                . '<td style="padding:7px 14px 7px 0;color:#8A7C73;font-size:13px;'
                . 'white-space:nowrap;vertical-align:top;">' . $label . '</td>'
                . '<td style="padding:7px 0;color:#1F1B18;font-size:13px;'
                . 'font-weight:bold;vertical-align:top;">' . $value . '</td>'
                . '</tr>';
    }

    $noteHtml = $note === ''
        ? ''
        : '<p style="margin:18px 0 0;color:#4A423C;font-size:14px;line-height:1.6;">'
          . $note . '</p>';

    return <<<HTML
<!DOCTYPE html>
<html>
<body style="margin:0;padding:0;background:#FDF8EE;font-family:Arial,Helvetica,sans-serif;">
  <table width="100%" cellpadding="0" cellspacing="0" style="background:#FDF8EE;padding:24px 0;">
    <tr><td align="center">
      <table width="600" cellpadding="0" cellspacing="0"
             style="background:#FFFFFF;border-radius:12px;overflow:hidden;
                    border:1px solid #EBE1D3;max-width:600px;">
        <tr>
          <td style="background:{$accent};padding:20px 28px;color:#FFFAFA;">
            <div style="font-size:18px;font-weight:bold;">Micro-CTL Automation Sdn. Bhd.</div>
            <div style="font-size:12px;opacity:.85;margin-top:2px;">Employee Management System</div>
          </td>
        </tr>
        <tr>
          <td style="padding:28px;">
            <div style="font-size:19px;font-weight:bold;color:#1F1B18;margin-bottom:14px;">{$h}</div>
            <p style="margin:0 0 12px;color:#1F1B18;font-size:15px;">Dear {$nm},</p>
            <p style="margin:0 0 18px;color:#4A423C;font-size:14px;line-height:1.6;">{$in}</p>
            <table width="100%" cellpadding="0" cellspacing="0"
                   style="background:#F7F1E6;border:1px solid #EBE1D3;border-radius:10px;">
              <tr><td style="padding:16px 20px;">
                <table width="100%" cellpadding="0" cellspacing="0">{$table}</table>
              </td></tr>
            </table>
            {$noteHtml}
            <p style="margin:20px 0 0;color:#4A423C;font-size:14px;">
              Log in to MEMS to see the full record.
            </p>
          </td>
        </tr>
        <tr>
          <td style="background:#F7F1E6;padding:16px 28px;border-top:1px solid #EBE1D3;
                     color:#8A7C73;font-size:11px;line-height:1.5;">
            This is an automated message from an unmonitored address.
            Please do not reply to this email. For assistance, contact
            your HR &amp; Admin department directly.
          </td>
        </tr>
      </table>
    </td></tr>
  </table>
</body>
</html>
HTML;
}

/**
 * Send one email and log the attempt.
 *
 * Never throws — a notification failure must not roll back the action
 * that triggered it. Returns 'sent', 'failed' or 'skipped'.
 */
function mailSend(mysqli $conn, array $to, $subject, $body,
                  $relatedType = 'other', $relatedId = null, $event = null, $sentBy = null)
{
    $status = 'skipped';
    $error  = null;

    if (empty($to['email'])) {
        return 'skipped';
    }

    if (mailIsConfigured($conn)) {
        try {
            $s = mailSettings($conn);
            $mail = new PHPMailer(true);
            $mail->isSMTP();
            $mail->Host       = $s['smtp_host'];
            $mail->Port       = (int) $s['smtp_port'];
            $mail->SMTPAuth   = true;
            $mail->Username   = $s['smtp_username'];
            $mail->Password   = $s['smtp_password'];
            $mail->SMTPSecure = ($s['smtp_encryption'] === 'ssl')
                ? PHPMailer::ENCRYPTION_SMTPS
                : PHPMailer::ENCRYPTION_STARTTLS;
            $mail->CharSet = 'UTF-8';
            $mail->Timeout = 10;
            $mail->setFrom($s['smtp_from_email'], $s['smtp_from_name']);
            $mail->isHTML(true);
            $mail->addAddress($to['email'], $to['fullname'] ?? '');
            $mail->Subject = $subject;
            $mail->Body    = $body;
            $mail->AltBody = trim(strip_tags($body));
            $mail->send();
            $status = 'sent';
        } catch (Throwable $e) {
            $status = 'failed';
            $error  = substr($e->getMessage(), 0, 500);
        }
    }

    // Log regardless of outcome
    try {
        $stmt = $conn->prepare(
            "INSERT INTO email_log
                (memo_id, recipient_id, recipient, subject, body_preview,
                 status, error_message, sent_by, related_type, related_id, event)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
        );
        $memoId  = ($relatedType === 'memo') ? $relatedId : null;
        $preview = substr(trim(strip_tags($body)), 0, 500);
        $rid     = $to['id'] ?? null;
        $stmt->bind_param(
            "iisssssisis",
            $memoId, $rid, $to['email'], $subject, $preview,
            $status, $error, $sentBy, $relatedType, $relatedId, $event
        );
        $stmt->execute();
        $stmt->close();
    } catch (Throwable $e) {
        // A logging failure must not abort the caller
    }

    return $status;
}

/** Everyone with the Admin/HR role, for copy-in notifications. */
function adminRecipients(mysqli $conn)
{
    $rows = [];
    $res = $conn->query(
        "SELECT id, fullname, email FROM users
          WHERE role = 'admin' AND email <> ''
            AND employment_status = 'active'"
    );
    while ($row = $res->fetch_assoc()) {
        $rows[] = $row;
    }
    return $rows;
}

/**
 * Every active Director, for copy-in on final leave outcomes. The
 * Director is no longer in the leave approval chain (HR approves), but
 * still sees every outcome.
 */
function directorRecipients(mysqli $conn)
{
    $rows = [];
    $res = $conn->query(
        "SELECT id, fullname, email FROM users
          WHERE role = 'director' AND email <> ''
            AND employment_status = 'active'"
    );
    while ($row = $res->fetch_assoc()) {
        $rows[] = $row;
    }
    return $rows;
}

function userById(mysqli $conn, $id)
{
    if (!$id) { return null; }
    $stmt = $conn->prepare("SELECT id, fullname, email, role FROM users WHERE id = ?");
    $stmt->bind_param("i", $id);
    $stmt->execute();
    $u = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $u;
}

// =====================================================================
// Leave notifications
// =====================================================================

/**
 * Notify on a leave decision.
 *
 * Recipients, per the agreed rule:
 *   - the applicant, always
 *   - the person who acted (their own record of the decision)
 *   - every Admin/HR account, copied in for record-keeping
 *
 * Duplicates are removed, and nobody is emailed twice if they happen to
 * fill two of those roles.
 *
 * @return array counts by status
 */
function sendLeaveNotification(mysqli $conn, array $leave, $event, $actorId)
{
    $out = ['sent' => 0, 'failed' => 0, 'skipped' => 0, 'total' => 0, 'reason' => ''];
    if (!notifyEnabled($conn, 'leave')) {
        $out['reason'] = 'Leave notifications are switched off.';
        return $out;
    }

    try {
        $applicant = userById($conn, $leave['user_id']);
        $actor     = userById($conn, $actorId);
        if (!$applicant) {
            $out['reason'] = 'Applicant not found.';
            return $out;
        }

        $verb = ['endorsed' => 'endorsed', 'approved' => 'approved', 'rejected' => 'rejected',
                 'cancelled' => 'cancelled'][$event] ?? $event;
        $accent = ($event === 'rejected') ? '#B4443A'
                : (($event === 'approved') ? '#5F6F52'
                : (($event === 'cancelled') ? '#8A7C73' : '#8D6E63'));
        $selfCancel = ($event === 'cancelled' && (int) $actorId === (int) $leave['user_id']);

        $typeName = $leave['type_name'] ?? 'Leave';
        $period   = date('d M Y', strtotime($leave['start_date']));
        if ($leave['start_date'] !== $leave['end_date']) {
            $period .= ' to ' . date('d M Y', strtotime($leave['end_date']));
        }

        $rows = [
            ['Leave type', $typeName],
            ['Period',     $period],
            ['Days',       rtrim(rtrim(number_format((float) $leave['total_days'], 1, '.', ''), '0'), '.')],
            ['Status',     ucfirst($event)],
            [$event === 'cancelled' ? 'Cancelled by' : 'Decided by', $actor['fullname'] ?? 'MEMS'],
        ];
        if (!empty($leave['remarks'])) {
            $rows[] = ['Remarks', $leave['remarks']];
        }

        // Applicant
        $subject = 'Your leave application has been ' . $verb;
        if ($event === 'endorsed') {
            $intro = 'Your leave application has been supported and passed to the next approver.';
        } elseif ($selfCancel) {
            $intro = 'This confirms that you cancelled your leave application.'
                   . ' If it had been approved, the days are back in your balance.';
        } elseif ($event === 'cancelled') {
            $intro = 'HR has cancelled your leave application on your behalf.'
                   . ' If it had been approved, the days are back in your balance.';
        } else {
            $intro = 'A decision has been made on your leave application.';
        }
        $body = mailShell('Leave ' . ucfirst($verb), $applicant['fullname'], $intro, $rows, '', $accent);
        $recipients = [[$applicant, $subject, $body]];

        // The person who acted
        if ($actor && (int) $actor['id'] !== (int) $applicant['id']) {
            $b = mailShell('Decision recorded', $actor['fullname'],
                'This confirms the decision you recorded on ' . $applicant['fullname'] . "'s leave application.",
                $rows, '', $accent);
            $recipients[] = [$actor, 'Decision recorded: ' . $applicant['fullname'], $b];
        }

        // Director copy, on final outcomes only. Supported/acknowledged
        // hand-offs are internal steps and would bury the ones that matter.
        if (in_array($event, ['approved', 'rejected', 'cancelled'], true)) {
            foreach (directorRecipients($conn) as $dir) {
                if ((int) $dir['id'] === (int) $applicant['id']) { continue; }
                if ($actor && (int) $dir['id'] === (int) $actor['id']) { continue; }
                $b = mailShell('Leave ' . ucfirst($verb) . ' — for your information', $dir['fullname'],
                    $applicant['fullname'] . "'s leave application has been " . $verb . '.',
                    $rows, '', $accent);
                $recipients[] = [$dir, 'Leave ' . $verb . ': ' . $applicant['fullname'], $b];
            }
        }

        // Admin/HR copy
        foreach (adminRecipients($conn) as $adm) {
            if ((int) $adm['id'] === (int) $applicant['id']) { continue; }
            if ($actor && (int) $adm['id'] === (int) $actor['id']) { continue; }
            $b = mailShell('Leave ' . ucfirst($verb) . ' — for your records', $adm['fullname'],
                $applicant['fullname'] . "'s leave application has been " . $verb . '.',
                $rows, '', $accent);
            $recipients[] = [$adm, 'Leave ' . $verb . ': ' . $applicant['fullname'], $b];
        }

        $seen = [];
        foreach ($recipients as $r) {
            $key = strtolower($r[0]['email']);
            if (isset($seen[$key])) { continue; }
            $seen[$key] = true;
            $st = mailSend($conn, $r[0], $r[1], $r[2], 'leave', $leave['id'], $event, $actorId);
            $out[$st]++;
            $out['total']++;
        }
    } catch (Throwable $e) {
        $out['reason'] = 'Notification error: ' . $e->getMessage();
    }
    return $out;
}

// =====================================================================
// Claim notifications
// =====================================================================

/**
 * Notify on a claim event.
 *
 *   submitted -> Admin/HR are told there is something to review
 *   approved / rejected / paid -> the claimant is told the outcome
 */
function sendClaimNotification(mysqli $conn, array $claim, $event, $actorId = null)
{
    $out = ['sent' => 0, 'failed' => 0, 'skipped' => 0, 'total' => 0, 'reason' => ''];
    if (!notifyEnabled($conn, 'claim')) {
        $out['reason'] = 'Claim notifications are switched off.';
        return $out;
    }

    try {
        $claimant = userById($conn, $claim['user_id']);
        if (!$claimant) {
            $out['reason'] = 'Claimant not found.';
            return $out;
        }

        $amount = 'RM ' . number_format((float) $claim['amount'], 2);
        $rows = [
            ['Claim',  $claim['title']],
            ['Amount', $amount],
            ['Date',   date('d M Y', strtotime($claim['claim_date']))],
        ];
        if (!empty($claim['remarks'])) {
            $rows[] = ['Remarks', $claim['remarks']];
        }

        $recipients = [];

        $selfCancel = ($event === 'cancelled' && (int) $actorId === (int) $claimant['id']);

        if ($event === 'submitted' || $selfCancel) {
            // Admin/HR handle Staff, HOD and Manager claims; the Director
            // handles Admin/HR's own. Notify whoever will actually act.
            $isAdminClaim = in_array($claimant['role'], ['admin', 'director'], true);
            $sql = $isAdminClaim
                ? "SELECT id, fullname, email FROM users WHERE role = 'director' AND email <> ''"
                : "SELECT id, fullname, email FROM users WHERE role = 'admin' AND email <> ''";
            $res = $conn->query($sql);
            while ($r = $res->fetch_assoc()) {
                if ((int) $r['id'] === (int) $claimant['id']) { continue; }
                if ($selfCancel) {
                    // The reviewer must hear about this: an approved claim
                    // that was withdrawn must not be paid out.
                    $b = mailShell('Claim withdrawn by employee', $r['fullname'],
                        $claimant['fullname'] . ' has cancelled this expense claim. '
                        . 'No further action is needed, and it must not be paid.',
                        array_merge([['Submitted by', $claimant['fullname']]], $rows),
                        '', '#8A7C73');
                    $recipients[] = [$r, 'Claim withdrawn: ' . $claimant['fullname'], $b];
                } else {
                    $b = mailShell('New claim awaiting review', $r['fullname'],
                        $claimant['fullname'] . ' has submitted an expense claim for review.',
                        array_merge([['Submitted by', $claimant['fullname']]], $rows),
                        '', '#8D6E63');
                    $recipients[] = [$r, 'New claim to review: ' . $claimant['fullname'], $b];
                }
            }
        } else {
            $labels = ['approved' => 'approved', 'rejected' => 'rejected', 'paid' => 'paid',
                       'cancelled' => 'cancelled'];
            $verb   = $labels[$event] ?? $event;
            $accent = ($event === 'rejected') ? '#B4443A'
                    : (($event === 'cancelled') ? '#8A7C73' : '#5F6F52');

            $rows[] = ['Status', ucfirst($verb)];

            $note = '';
            if ($event === 'approved') {
                $note = 'Your claim has been approved. Payment will follow, and you '
                      . 'will receive a further email once it has been made.';
            } elseif ($event === 'paid') {
                $note = 'Payment for this claim has been recorded as successful.';
            } elseif ($event === 'cancelled') {
                $note = 'This claim was cancelled on your behalf and will not be paid. '
                      . 'If it had been approved, the amount is back in your annual balance.';
            }

            $b = mailShell('Claim ' . ucfirst($verb), $claimant['fullname'],
                'There is an update on your expense claim.', $rows, $note, $accent);
            $recipients[] = [$claimant, 'Your claim has been ' . $verb, $b];
        }

        $seen = [];
        foreach ($recipients as $r) {
            $key = strtolower($r[0]['email']);
            if (isset($seen[$key])) { continue; }
            $seen[$key] = true;
            $st = mailSend($conn, $r[0], $r[1], $r[2], 'claim', $claim['id'], $event, $actorId);
            $out[$st]++;
            $out['total']++;
        }
    } catch (Throwable $e) {
        $out['reason'] = 'Notification error: ' . $e->getMessage();
    }
    return $out;
}

// =====================================================================
// Password reset
// =====================================================================

/**
 * Email a temporary password.
 *
 * The password is passed in already generated and already hashed into
 * the users table by the caller. It is NEVER read back from the
 * database — a hash cannot be reversed, which is the point.
 *
 * @return string 'sent', 'failed' or 'skipped'
 */
function sendPasswordResetEmail(mysqli $conn, array $user, $tempPassword, $actorId = null, $byAdmin = false)
{
    if (!notifyEnabled($conn, 'password')) {
        return 'skipped';
    }

    $intro = $byAdmin
        ? 'An administrator has reset your MEMS password. Use the temporary password below to sign in.'
        : 'A password reset was requested for your MEMS account. Use the temporary password below to sign in.';

    $rows = [
        ['Employee',           $user['fullname']],
        ['Email',              $user['email']],
        ['Temporary password', $tempPassword],
    ];

    $note = '<strong>Change this password as soon as you sign in.</strong> '
          . 'MEMS will prompt you to set your own. If you did not expect this email, '
          . 'contact your HR &amp; Admin department immediately — someone may have '
          . 'requested a reset on your account.';

    $body = mailShell('Temporary password', $user['fullname'], $intro, $rows, $note, '#B4443A');

    return mailSend($conn, $user, 'Your MEMS temporary password',
                    $body, 'password', $user['id'], 'reset', $actorId);
}
