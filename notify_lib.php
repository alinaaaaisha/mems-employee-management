<?php
/**
 * notify_lib.php - the notification bell.
 *
 * Lists only what the signed-in user must ACT on. Not a feed of
 * everything that happened: a bell that shows things you cannot do
 * anything about gets ignored within a week, and then the one item that
 * did matter gets ignored with it.
 *
 * Load after config.php, helpers.php, roles.php and leave_lib.php.
 */

if (!defined('DB_NAME')) {
    die('notify_lib.php must be loaded after config.php');
}
if (!function_exists('esc')) {
    require_once __DIR__ . '/helpers.php';
}
if (!function_exists('leaveWorkflow')) {
    require_once __DIR__ . '/leave_lib.php';
}
if (!function_exists('canApproveLeave')) {
    require_once __DIR__ . '/roles.php';
}

/**
 * Everything awaiting the current user's action.
 *
 * @return array of ['icon','title','meta','href','kind']
 */
function notificationItems(mysqli $conn)
{
    $user = getCurrentUser();
    if (!$user) {
        return [];
    }

    $items = [];
    $role  = currentRole();

    // ---- 1. Your own password, if HR issued you a temporary one ----
    try {
        $stmt = $conn->prepare("SELECT must_change_password FROM users WHERE id = ?");
        $stmt->bind_param("i", $user['id']);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if ($row && (int) $row['must_change_password'] === 1) {
            $items[] = [
                'icon'  => 'fa-key',
                'title' => 'Change your password',
                'meta'  => 'You are still using the temporary password issued to you',
                'href'  => 'profile.php',
                'kind'  => 'urgent',
            ];
        }
    } catch (Throwable $e) {
        // A notification failure must never take down the page it sits on
    }

    // ---- 2. Leave applications waiting on you specifically ----
    if (function_exists('canApproveLeave') && canApproveLeave()) {
        try {
            $scope  = managedDepartmentIds($conn);
            $hideHr = !(currentRole() === 'director' || isAdmin());

            $sql = "SELECT la.id, la.status, la.start_date, la.end_date, la.total_days,
                           u.fullname, u.role AS applicant_role, u.department_id,
                           lt.name AS type_name
                      FROM leave_applications la
                      JOIN users u ON la.user_id = u.id
                 LEFT JOIN leave_types lt ON la.leave_type_id = lt.id
                     WHERE la.status IN ('pending','endorsed')
                       AND la.user_id <> ?";
            if ($hideHr) {
                $sql .= " AND u.role <> 'admin'";
            }
            $sql .= " ORDER BY la.created_at ASC LIMIT 30";

            $stmt = $conn->prepare($sql);
            $stmt->bind_param("i", $user['id']);
            $stmt->execute();
            $res = $stmt->get_result();

            while ($r = $res->fetch_assoc()) {
                $flow = leaveWorkflow($r['applicant_role']);

                // Awaiting endorsement, and you are the endorser
                if ($r['status'] === 'pending' && $flow['endorser'] !== null) {
                    if ($role !== $flow['endorser']) { continue; }
                    if ($role === 'hod' && $scope !== null
                        && !in_array((int) $r['department_id'], $scope, true)) { continue; }
                    $verb = 'needs your endorsement';
                } else {
                    // Awaiting approval, and you are the approver
                    if ($role !== $flow['approver']) { continue; }
                    if ($r['status'] === 'pending' && $flow['endorser'] !== null) { continue; }
                    $verb = 'needs your approval';
                }

                $period = date('d M', strtotime($r['start_date']));
                if ($r['start_date'] !== $r['end_date']) {
                    $period .= ' - ' . date('d M', strtotime($r['end_date']));
                }

                $items[] = [
                    'icon'  => 'fa-calendar-check',
                    'title' => $r['fullname'] . ' ' . $verb,
                    'meta'  => ($r['type_name'] ?? 'Leave') . ' &middot; ' . $period
                             . ' &middot; ' . formatDays($r['total_days']) . ' day(s)',
                    'href'  => 'leave_review.php?id=' . (int) $r['id'],
                    'kind'  => 'leave',
                ];
            }
            $stmt->close();
        } catch (Throwable $e) {
        }
    }

    // ---- 3. Claims waiting on your decision ----
    if (function_exists('canManageClaims') && canManageClaims()) {
        try {
            $sql = isDirector()
                ? "SELECT c.id, c.title, c.amount, u.fullname
                     FROM claims c JOIN users u ON c.user_id = u.id
                    WHERE c.status = 'pending' AND u.role IN ('admin','director')
                      AND c.user_id <> ? ORDER BY c.created_at ASC LIMIT 20"
                : "SELECT c.id, c.title, c.amount, u.fullname
                     FROM claims c JOIN users u ON c.user_id = u.id
                    WHERE c.status = 'pending' AND u.role IN ('staff','hod','manager')
                      AND c.user_id <> ? ORDER BY c.created_at ASC LIMIT 20";
            $stmt = $conn->prepare($sql);
            $stmt->bind_param("i", $user['id']);
            $stmt->execute();
            $res = $stmt->get_result();
            while ($r = $res->fetch_assoc()) {
                $items[] = [
                    'icon'  => 'fa-receipt',
                    'title' => $r['fullname'] . ' submitted a claim',
                    'meta'  => esc($r['title']) . ' &middot; RM ' . number_format((float) $r['amount'], 2),
                    'href'  => 'manage_claims.php',
                    'kind'  => 'claim',
                ];
            }
            $stmt->close();
        } catch (Throwable $e) {
        }
    }

    // ---- 4. Approved claims of yours still awaiting payment record ----
    if (function_exists('canManageClaims') && canManageClaims()) {
        try {
            $stmt = $conn->prepare(
                "SELECT COUNT(*) AS c FROM claims
                  WHERE status = 'approved' AND payment_status = 'pending'"
            );
            $stmt->execute();
            $n = (int) $stmt->get_result()->fetch_assoc()['c'];
            $stmt->close();
            if ($n > 0) {
                $items[] = [
                    'icon'  => 'fa-money-bill-wave',
                    'title' => $n . ' approved claim(s) awaiting payment',
                    'meta'  => 'Record the payment once it has been made',
                    'href'  => 'manage_claims.php?payment=pending',
                    'kind'  => 'claim',
                ];
            }
        } catch (Throwable $e) {
        }
    }

    // ---- 5. Memos you have not read ----
    try {
        $deptId = $user['department_id'] ?? null;
        $stmt = $conn->prepare(
            "SELECT m.id, m.title, m.priority, m.created_at
               FROM memos m
          LEFT JOIN memo_read_status mrs ON mrs.memo_id = m.id AND mrs.user_id = ?
              WHERE (m.target_role = 'all' OR m.target_role = ?)
                AND (m.target_department_id IS NULL OR m.target_department_id = ?)
                AND (m.expires_on IS NULL OR m.expires_on >= CURDATE())
                AND (mrs.id IS NULL OR mrs.is_read = 0)
           ORDER BY FIELD(m.priority,'urgent','high','normal','low'), m.created_at DESC
              LIMIT 20"
        );
        $stmt->bind_param("isi", $user['id'], $user['role'], $deptId);
        $stmt->execute();
        $res = $stmt->get_result();
        while ($r = $res->fetch_assoc()) {
            $items[] = [
                'icon'  => 'fa-envelope-open-text',
                'title' => $r['title'],
                'meta'  => ucfirst($r['priority']) . ' &middot; ' . date('d M Y', strtotime($r['created_at'])),
                'href'  => 'memos.php',
                'kind'  => $r['priority'] === 'urgent' ? 'urgent' : 'memo',
            ];
        }
        $stmt->close();
    } catch (Throwable $e) {
    }

    return $items;
}

/**
 * The bell, its badge and its dropdown.
 *
 * Opens its own connection: the pages that show the bell close theirs at
 * different points, and a notification panel is not worth making every
 * page rearrange its database handling.
 */
function renderNotificationBell()
{
    try {
        $conn  = getDBConnection();
        $items = notificationItems($conn);
        $conn->close();
    } catch (Throwable $e) {
        $items = [];
    }

    $count = count($items);
    $badge = $count > 0
        ? '<span class="bell-badge">' . ($count > 9 ? '9+' : $count) . '</span>'
        : '';

    $rows = '';
    if ($count === 0) {
        $rows = '<div class="bell-empty">'
              . '<i class="fas fa-check-circle"></i>'
              . '<p>Nothing needs your attention.</p>'
              . '</div>';
    } else {
        foreach ($items as $it) {
            $rows .= '<a class="bell-item ' . esc($it['kind']) . '" href="' . esc($it['href']) . '">'
                   . '<span class="bell-item-icon"><i class="fas ' . esc($it['icon']) . '"></i></span>'
                   . '<span class="bell-item-copy">'
                   . '<strong>' . esc($it['title']) . '</strong>'
                   . '<span>' . $it['meta'] . '</span>'
                   . '</span>'
                   . '</a>';
        }
    }

    $label = $count === 1 ? '1 item needs your attention'
                          : $count . ' items need your attention';
    if ($count === 0) { $label = 'Notifications'; }

    return <<<HTML
<div class="bell-wrap">
  <button type="button" class="mems-top-alert" id="bellBtn"
          aria-label="{$label}" aria-expanded="false">
    <i class="fas fa-bell"></i>
    {$badge}
  </button>
  <div class="bell-panel" id="bellPanel" hidden>
    <div class="bell-head">
      <strong>Needs your attention</strong>
      <span>{$count}</span>
    </div>
    <div class="bell-list">{$rows}</div>
  </div>
</div>
<script>
(function () {
  var btn = document.getElementById('bellBtn');
  var panel = document.getElementById('bellPanel');
  if (!btn || !panel) { return; }

  function close() { panel.hidden = true; btn.setAttribute('aria-expanded', 'false'); }
  function open()  { panel.hidden = false; btn.setAttribute('aria-expanded', 'true'); }

  btn.addEventListener('click', function (e) {
    e.stopPropagation();
    panel.hidden ? open() : close();
  });
  // Clicking anywhere else, or pressing Escape, dismisses it
  document.addEventListener('click', function (e) {
    if (!panel.hidden && !panel.contains(e.target)) { close(); }
  });
  document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape') { close(); }
  });
})();
</script>
HTML;
}
