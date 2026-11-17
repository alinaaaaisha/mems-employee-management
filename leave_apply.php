<?php
// leave_apply.php - Apply for leave
require_once 'config.php';
require_once 'helpers.php';
require_once 'roles.php';
require_once 'leave_lib.php';

requireLogin();

$user = getCurrentUser();
$conn = getDBConnection();

// Fresh join_date, since entitlement depends on it and the session
// copy may predate an HR correction.
$stmt = $conn->prepare("SELECT id, join_date, leave_balance FROM users WHERE id = ?");
$stmt->bind_param("i", $user['id']);
$stmt->execute();
$me = $stmt->get_result()->fetch_assoc();
$stmt->close();
$user['join_date'] = $me['join_date'] ?? null;

$types    = leaveTypeList($conn);
$holidays = publicHolidayDates($conn, (int) date('Y'));
$balances = allLeaveBalances($conn, $user);
$years    = serviceYears($user['join_date']);

$error   = '';
$success = '';

/** Compact balance map for the client, keyed by leave type id. */
function balanceMap(array $balances)
{
    $out = [];
    foreach ($balances as $id => $b) {
        $out[$id] = [
            'name'      => $b['type']['name'],
            'unlimited' => $b['unlimited'],
            'entitled'  => $b['unlimited'] ? null : (float) $b['entitlement'],
            'used'      => (float) $b['used'],
            'pending'   => (float) $b['pending'],
            'left'      => $b['unlimited'] ? null : (float) $b['remaining'],
            'projected' => $b['unlimited'] ? null : (float) $b['projected'],
            'halfday'   => (int) $b['type']['allows_halfday'] === 1,
            'once'      => (bool) $b['once_only'],
        ];
    }
    return $out;
}

// =====================================================================
// Submit
// =====================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    if (!verifyCsrf()) {
        $error = 'Your session expired. Please try again.';
    } else {
        $type_id    = (int) ($_POST['leave_type_id'] ?? 0);
        $start_date = $_POST['start_date'] ?? '';
        $end_date   = $_POST['end_date'] ?? '';
        $portion    = $_POST['day_portion'] ?? 'full';
        $reason     = trim($_POST['reason'] ?? '');
        $other_type = trim($_POST['other_type'] ?? '');
        $mc         = $_FILES['medical_certificate'] ?? null;

        if (!in_array($portion, dayPortions(), true)) {
            $portion = 'full';
        }

        $type = leaveTypeById($conn, $type_id);

        if (!$type || (int) $type['is_active'] !== 1) {
            $error = 'Please choose a valid leave type.';
        } elseif ($reason === '') {
            $error = 'Please give a reason for your leave.';
        } elseif ($type['code'] === 'special_paid' && $other_type === '') {
            $error = 'Please specify the type of special paid leave requested.';
        } else {
            $rangeHolidays = publicHolidaysBetween($conn, $start_date, $end_date);
                $total_days    = countLeaveDays($start_date, $end_date, $portion, $rangeHolidays);
            $problems   = validateLeaveRequest($conn, $user, $type,
                                               $start_date, $end_date, $portion, $total_days);

            if ($problems) {
                $error = implode(' ', $problems);
            } else {
                try {
                    // Medical certificate upload.
                    // Mandatory for any type flagged requires_mc - checked
                    // server-side, because the "required" attribute on a
                    // file input is trivially bypassed.
                    $medical_path = null;
                    if ((int) $type['requires_mc'] === 1
                        && (!$mc || $mc['error'] !== UPLOAD_ERR_OK)) {
                        throw new Exception($type['name'] . ' requires a medical certificate. '
                            . 'Please attach a PDF or photo of the certificate.');
                    }
                    if ((int) $type['requires_mc'] === 1 && $mc && $mc['error'] === UPLOAD_ERR_OK) {
                        $allowed = ['pdf', 'jpg', 'jpeg', 'png'];
                        $ext = strtolower(pathinfo($mc['name'], PATHINFO_EXTENSION));
                        if (!in_array($ext, $allowed, true)) {
                            throw new Exception('The certificate must be a PDF, JPG or PNG file.');
                        }
                        if ($mc['size'] > 5 * 1024 * 1024) {
                            throw new Exception('The certificate must be smaller than 5MB.');
                        }
                        $dir = 'uploads/medical/';
                        if (!is_dir($dir)) {
                            mkdir($dir, 0777, true);
                        }
                        // Filename is generated, never taken from the upload
                        $filename = 'mc_' . (int) $user['id'] . '_' . time() . '_'
                                  . bin2hex(random_bytes(4)) . '.' . $ext;
                        if (!move_uploaded_file($mc['tmp_name'], $dir . $filename)) {
                            throw new Exception('Failed to upload the certificate.');
                        }
                        $medical_path = $dir . $filename;
                    }

                    $other_value = ($other_type !== '') ? $other_type : null;
                    $legacy      = 'other';   // legacy enum column, kept for old rows

                    $stmt = $conn->prepare(
                        "INSERT INTO leave_applications
                            (user_id, leave_type, leave_type_id, other_type,
                             start_date, end_date, day_portion, total_days,
                             reason, medical_certificate_path)
                         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
                    );
                    $stmt->bind_param(
                        "isissssdss",
                        $user['id'], $legacy, $type_id, $other_value,
                        $start_date, $end_date, $portion, $total_days,
                        $reason, $medical_path
                    );
                    $stmt->execute();
                    $stmt->close();

                    $skipped = excludedHolidays($start_date, $end_date, $rangeHolidays);
                    $success = 'Application submitted: ' . formatDays($total_days)
                             . ' day(s) of ' . esc($type['name'])
                             . ($portion !== 'full' ? ' (' . dayPortionLabel($portion) . ')' : '')
                             . '. It is now awaiting approval.';
                    if ($skipped) {
                        $success .= ' Public holidays not counted: '
                                  . esc(implode(', ', $skipped)) . '.';
                    }

                    // Recalculate so the figures on screen reflect the new row
                    $balances = allLeaveBalances($conn, $user);
                } catch (Throwable $e) {
                    $error = $e->getMessage();
                }
            }
        }
    }
}

$conn->close();
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Apply Leave - MEMS</title>
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0-beta3/css/all.min.css">
<link rel="stylesheet" href="style.css">
<link rel="stylesheet" href="admin.css">
<style>
/* ============================================================
   MEMS Leave Apply - Premium HRMS layout
   Inspired by the user's reference image, while keeping MEMS
   branding and all original PHP/backend behaviour.
   ============================================================ */
.leave-page-shell{max-width:1500px;margin:0 auto}
.leave-hero{
    display:flex;justify-content:space-between;align-items:center;gap:1rem;
    margin-bottom:1rem;padding:1.1rem 1.25rem;background:#fff;
    border:1px solid #e8ebf4;border-radius:18px;box-shadow:0 8px 28px rgba(35,45,85,.05)
}
.leave-hero h1{font-family:var(--sans);font-size:1.55rem;font-weight:750}
.leave-hero p{margin:.2rem 0 0;color:#7b8193;font-size:.86rem}
.leave-hero-meta{display:flex;gap:.6rem;flex-wrap:wrap}
.hero-pill{padding:.48rem .78rem;border:1px solid #e5e8f2;border-radius:999px;background:#fafbff;font-size:.76rem;color:#555d75;font-weight:650}

.leave-workspace{display:grid;grid-template-columns:330px minmax(0,1fr);gap:1rem;align-items:start}
.leave-type-panel,.leave-apply-panel{
    background:#fff;border:1px solid #e7eaf2;border-radius:18px;box-shadow:0 8px 28px rgba(35,45,85,.045)
}
.leave-type-panel{padding:1rem;position:sticky;top:1rem}
.panel-kicker{font-size:.72rem;letter-spacing:.08em;text-transform:uppercase;color:#9ba1b2;font-weight:800;margin-bottom:.2rem}
.panel-heading{font-size:1.05rem;font-weight:750;margin-bottom:.9rem;color:#202536}
.leave-type-list{display:grid;gap:.7rem;max-height:660px;overflow:auto;padding-right:.15rem}
.leave-type-card{
    position:relative;border:1px solid #e6e9f1;background:#fff;border-radius:14px;padding:.85rem .9rem;
    cursor:pointer;transition:.18s ease
}
.leave-type-card:hover{border-color:#cfc9ff;box-shadow:0 6px 18px rgba(98,83,215,.08);transform:translateY(-1px)}
.leave-type-card.selected{border:1.5px solid #6b5ce7;box-shadow:0 8px 22px rgba(98,83,215,.12);background:#fdfcff}
.leave-type-card .select-check{
    position:absolute;right:.8rem;top:.8rem;width:22px;height:22px;border-radius:50%;
    background:#18a66a;color:#fff;display:none;place-items:center;font-size:.7rem
}
.leave-type-card.selected .select-check{display:grid}
.leave-type-name{font-weight:750;color:#2b3040;padding-right:2rem}
.leave-balance-row{display:grid;grid-template-columns:1fr 1fr;gap:.5rem;margin-top:.75rem}
.balance-box{background:#f8f9fc;border-radius:10px;padding:.55rem .6rem}
.balance-box span{display:block;font-size:.68rem;color:#9aa0b0;margin-top:.05rem}
.balance-box strong{font-size:1.05rem;font-weight:700;color:#3c4355}
.balance-box.available strong{color:#3867d6}

.leave-apply-panel{padding:1rem 1.05rem 1.1rem}
.calendar-head{
    display:flex;justify-content:space-between;align-items:center;padding:.25rem .15rem .85rem;
    border-bottom:1px solid #eceef4;margin-bottom:.9rem
}
.calendar-head h2{font-size:1.05rem;font-weight:750}
.calendar-legend{display:flex;gap:.8rem;flex-wrap:wrap;font-size:.72rem;color:#6f7688}
.legend-dot{display:inline-block;width:8px;height:8px;border-radius:50%;margin-right:.3rem}
.legend-dot.weekend{background:#c7cad2}.legend-dot.holiday{background:#65baf3}.legend-dot.selected{background:#6b5ce7}

.calendar-toolbar{display:flex;align-items:center;justify-content:space-between;gap:1rem;margin:.25rem 0 .7rem}
.month-nav{border:1px solid #e5e8f0;background:#fff;color:#646b7c;border-radius:10px;width:36px;height:36px;cursor:pointer}
.month-nav:hover{background:#f6f5ff;color:#5f50d4}
.calendar-grid-wrap{display:grid;grid-template-columns:1fr 1fr;gap:1rem}
.month-card{border:1px solid #eceef4;border-radius:14px;padding:.85rem}
.month-title{text-align:center;font-weight:750;margin-bottom:.6rem;color:#292e3e}
.weekdays,.month-days{display:grid;grid-template-columns:repeat(7,1fr);gap:.22rem}
.weekday{text-align:center;font-size:.67rem;color:#9aa0b0;font-weight:750;padding:.25rem 0}
.day-btn{
    aspect-ratio:1/1;border:0;background:transparent;border-radius:50%;font:inherit;
    font-size:.76rem;color:#353b4c;cursor:pointer;position:relative
}
.day-btn:hover:not(:disabled){background:#f1efff;color:#594bcf}
.day-btn:disabled{cursor:default;color:#c5c8d0}
.day-btn.weekend{color:#b7bbc6}
.day-btn.holiday{background:#e6f4ff;color:#2583c7}
.day-btn.range{background:#efedff;border-radius:8px;color:#5147ba}
.day-btn.start,.day-btn.end{background:#6556da!important;color:white!important;border-radius:50%;box-shadow:0 4px 10px rgba(101,86,218,.28)}
.day-btn.today::after{content:"";width:4px;height:4px;background:#6556da;border-radius:50%;position:absolute;bottom:3px;left:50%;transform:translateX(-50%)}

.date-summary{
    display:flex;align-items:center;justify-content:space-between;gap:.8rem;flex-wrap:wrap;
    margin:.9rem 0;padding:.75rem .85rem;background:#fafaff;border:1px solid #eceaff;border-radius:12px
}
.date-chip{display:flex;align-items:center;gap:.45rem;font-size:.8rem;color:#596075}
.date-chip strong{color:#252a39}
.clear-dates{border:0;background:transparent;color:#6556da;font-size:.77rem;font-weight:750;cursor:pointer}

.form-divider{height:1px;background:#eceef4;margin:1rem 0}
.leave-form-grid{display:grid;grid-template-columns:1fr 1fr;gap:.9rem}
.form-block{margin-bottom:.9rem}
.form-block.full{grid-column:1/-1}
.form-block label{display:block;font-size:.76rem;font-weight:750;color:#4b5265;margin-bottom:.4rem}
.form-block input,.form-block textarea,.form-block select{
    width:100%;border:1px solid #dfe3ec;border-radius:10px;background:#fff;padding:.72rem .78rem;
    font-family:inherit;font-size:.82rem;color:#252b3a;outline:none;transition:.15s
}
.form-block input:focus,.form-block textarea:focus,.form-block select:focus{border-color:#7b6ee5;box-shadow:0 0 0 3px rgba(123,110,229,.10)}
.form-block textarea{min-height:105px;resize:vertical}
.upload-zone{
    border:1.5px dashed #cfd4e2;border-radius:12px;padding:1rem;text-align:center;background:#fbfcff;cursor:pointer
}
.upload-zone i{color:#6556da;font-size:1.25rem;margin-bottom:.35rem}
.upload-zone p{margin:.1rem 0;font-size:.79rem;color:#565e72}
.upload-zone small{color:#9aa0b0}
.upload-zone input{margin-top:.6rem;padding:.5rem;background:white}

.info-banner{display:none;align-items:flex-start;gap:.55rem;background:#f2f8ff;border:1px solid #d9eaff;color:#3f5877;border-radius:10px;padding:.7rem .8rem;font-size:.78rem;margin-bottom:.9rem}
.form-actions{display:flex;justify-content:flex-end;gap:.65rem;margin-top:.3rem}
.btn-ghost{border:1px solid #dfe3ec;background:white;color:#5c6375;padding:.7rem 1rem;border-radius:10px;font-weight:700;text-decoration:none}
.btn-submit{border:0;background:#6556da;color:white;padding:.72rem 1.15rem;border-radius:10px;font-weight:750;cursor:pointer;box-shadow:0 7px 16px rgba(101,86,218,.19)}
.btn-submit:hover{background:#594bcf}

.mini-note{font-size:.72rem;color:#9299aa;margin:.35rem 0 0}
.custom-alert{display:flex;gap:.55rem;align-items:flex-start;padding:.75rem .85rem;border-radius:12px;margin-bottom:.8rem;font-size:.8rem}
.custom-alert.error{background:#fff1f2;border:1px solid #ffd5d9;color:#a43d49}
.custom-alert.success{background:#effbf5;border:1px solid #ccefdc;color:#24724b}

@media(max-width:1050px){.leave-workspace{grid-template-columns:1fr}.leave-type-panel{position:static}.leave-type-list{grid-template-columns:repeat(2,1fr);max-height:none}}
@media(max-width:760px){.calendar-grid-wrap,.leave-form-grid{grid-template-columns:1fr}.month-card:nth-child(2){display:none}.leave-type-list{grid-template-columns:1fr}.leave-hero{align-items:flex-start;flex-direction:column}.main-content{padding:1rem}.leave-apply-panel{padding:.8rem}.calendar-legend{display:none}}
</style>
    <link rel="stylesheet" href="mems-modern.css">
</head>
<body>
<div class="app-container">
<?php include 'sidebar.php'; ?>
<main class="main-content">
<div class="leave-page-shell">

    <div class="leave-hero">
        <div>
            <h1>Leave Management</h1>
            <p>Plan your leave, review your balance and submit a request in one place.</p>
        </div>
        <div class="leave-hero-meta">
            <span class="hero-pill"><i class="fas fa-id-badge"></i> <?php echo esc($user['employee_id']); ?></span>
            <span class="hero-pill"><i class="fas fa-briefcase"></i> <?php echo $years; ?> year(s) service</span>
        </div>
    </div>

    <?php if ($error): ?>
        <div class="custom-alert error"><i class="fas fa-circle-exclamation"></i><div><?php echo esc($error); ?></div></div>
    <?php endif; ?>
    <?php if ($success): ?>
        <div class="custom-alert success"><i class="fas fa-circle-check"></i><div><?php echo $success; ?></div></div>
    <?php endif; ?>

    <form method="POST" action="leave_apply.php" enctype="multipart/form-data" id="leaveForm">
    <?php echo csrfField(); ?>
    <input type="hidden" name="leave_type_id" id="leaveType" value="">
    <input type="hidden" name="start_date" id="startDate" value="">
    <input type="hidden" name="end_date" id="endDate" value="">

    <div class="leave-workspace">
        <aside class="leave-type-panel">
            <div class="panel-kicker">Your entitlement</div>
            <div class="panel-heading">Choose leave type</div>

            <div class="leave-type-list">
            <?php foreach ($types as $t): ?>
                <?php if ($t['code'] === 'awol') { continue; } ?>
                <?php $b = $balances[(int)$t['id']]; ?>
                <div class="leave-type-card"
                     tabindex="0"
                     role="button"
                     data-id="<?php echo (int)$t['id']; ?>"
                     data-name="<?php echo esc($t['name']); ?>"
                     data-halfday="<?php echo (int)$t['allows_halfday']; ?>"
                     data-mc="<?php echo (int)$t['requires_mc']; ?>"
                     data-custom="<?php echo $t['code'] === 'special_paid' ? 1 : 0; ?>"
                     data-unlimited="<?php echo $b['unlimited'] ? 1 : 0; ?>"
                     data-entitled="<?php echo $b['unlimited'] ? 0 : (float)$b['entitlement']; ?>"
                     data-used="<?php echo (float)$b['used']; ?>"
                     data-pending="<?php echo (float)$b['pending']; ?>"
                     data-remaining="<?php echo $b['unlimited'] ? 0 : (float)$b['remaining']; ?>">
                    <span class="select-check"><i class="fas fa-check"></i></span>
                    <div class="leave-type-name"><?php echo esc($t['name']); ?></div>
                    <div class="leave-balance-row">
                        <div class="balance-box">
                            <strong><?php echo formatDays($b['used']); ?></strong>
                            <span>Consumed</span>
                        </div>
                        <div class="balance-box available">
                            <strong><?php echo $b['unlimited'] ? '∞' : formatDays($b['remaining']); ?></strong>
                            <span>Available</span>
                        </div>
                    </div>
                </div>
            <?php endforeach; ?>
            </div>

            <p class="mini-note"><i class="fas fa-circle-info"></i> <?php echo esc(serviceTierLabel($years)); ?> entitlement tier.</p>
        </aside>

        <section class="leave-apply-panel">
            <div class="calendar-head">
                <h2>Leave Days</h2>
                <div class="calendar-legend">
                    <span><i class="legend-dot weekend"></i>Week-Offs</span>
                    <span><i class="legend-dot holiday"></i>Holidays</span>
                    <span><i class="legend-dot selected"></i>Selected</span>
                </div>
            </div>

            <div class="calendar-toolbar">
                <button class="month-nav" type="button" id="prevMonth"><i class="fas fa-chevron-left"></i></button>
                <div style="font-size:.78rem;color:#858b9b">Select a start date, then an end date</div>
                <button class="month-nav" type="button" id="nextMonth"><i class="fas fa-chevron-right"></i></button>
            </div>

            <div class="calendar-grid-wrap">
                <div class="month-card">
                    <div class="month-title" id="monthTitleA"></div>
                    <div class="weekdays">
                        <div class="weekday">S</div><div class="weekday">M</div><div class="weekday">T</div>
                        <div class="weekday">W</div><div class="weekday">T</div><div class="weekday">F</div><div class="weekday">S</div>
                    </div>
                    <div class="month-days" id="monthA"></div>
                </div>
                <div class="month-card">
                    <div class="month-title" id="monthTitleB"></div>
                    <div class="weekdays">
                        <div class="weekday">S</div><div class="weekday">M</div><div class="weekday">T</div>
                        <div class="weekday">W</div><div class="weekday">T</div><div class="weekday">F</div><div class="weekday">S</div>
                    </div>
                    <div class="month-days" id="monthB"></div>
                </div>
            </div>

            <div class="date-summary">
                <div class="date-chip"><i class="far fa-calendar"></i><span>From <strong id="startLabel">Not selected</strong></span></div>
                <div class="date-chip"><i class="fas fa-arrow-right"></i></div>
                <div class="date-chip"><i class="far fa-calendar-check"></i><span>To <strong id="endLabel">Not selected</strong></span></div>
                <button type="button" class="clear-dates" id="clearDates">Clear</button>
            </div>

            <div class="info-banner" id="dayPreview">
                <i class="fas fa-circle-info"></i><span id="dayPreviewText"></span>
            </div>

            <div class="form-divider"></div>

            <div class="leave-form-grid">
                <div class="form-block" id="portionBox" style="display:none">
                    <label>Duration</label>
                    <select name="day_portion" id="dayPortion">
                        <option value="full">Full day</option>
                        <option value="morning">First half / Morning (0.5)</option>
                        <option value="afternoon">Second half / Afternoon (0.5)</option>
                    </select>
                    <div class="mini-note">Half-day is available only for a single selected day.</div>
                </div>

                <div class="form-block" id="customBox" style="display:none">
                    <label>Specify leave type *</label>
                    <input type="text" name="other_type" id="customType" maxlength="100" placeholder="e.g. Study Leave">
                </div>

                <div class="form-block full">
                    <label>Reason *</label>
                    <textarea name="reason" required placeholder="Enter reason for your leave..."></textarea>
                </div>

                <div class="form-block full" id="medicalUpload" style="display:none">
                    <label>Upload Medical Certificate *</label>
                    <label class="upload-zone">
                        <i class="fas fa-cloud-arrow-up"></i>
                        <p>Click to choose your MC / supporting document</p>
                        <small>PDF, JPG or PNG · Maximum 5MB</small>
                        <input type="file" name="medical_certificate" id="mcFile" accept=".pdf,.jpg,.jpeg,.png">
                    </label>
                </div>
            </div>

            <div class="form-actions">
                <a class="btn-ghost" href="leave_history.php">View Requests</a>
                <button class="btn-submit" type="submit"><i class="fas fa-paper-plane"></i> Submit Application</button>
            </div>
        </section>
    </div>
    </form>
</div>
</main>
</div>

<script>
var PUBLIC_HOLIDAYS = <?php echo json_encode($holidays, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
var BOOKING_HORIZON = <?php echo json_encode(leaveBookingHorizon()); ?>;

(function(){
    var cards=[].slice.call(document.querySelectorAll('.leave-type-card'));
    var leaveType=document.getElementById('leaveType');
    var startInput=document.getElementById('startDate');
    var endInput=document.getElementById('endDate');
    var startLabel=document.getElementById('startLabel');
    var endLabel=document.getElementById('endLabel');
    var portionBox=document.getElementById('portionBox');
    var portion=document.getElementById('dayPortion');
    var customBox=document.getElementById('customBox');
    var customInput=document.getElementById('customType');
    var mcBox=document.getElementById('medicalUpload');
    var mcFile=document.getElementById('mcFile');
    var preview=document.getElementById('dayPreview');
    var previewText=document.getElementById('dayPreviewText');

    var today=new Date(); today.setHours(0,0,0,0);
    var horizon=new Date(BOOKING_HORIZON+'T00:00:00');
    var cursor=new Date(today.getFullYear(),today.getMonth(),1);
    var selectedStart=null,selectedEnd=null,selectedCard=null;

    function isoDate(d){
        return d.getFullYear()+'-'+String(d.getMonth()+1).padStart(2,'0')+'-'+String(d.getDate()).padStart(2,'0');
    }
    function pretty(v){
        if(!v)return 'Not selected';
        return new Date(v+'T00:00:00').toLocaleDateString('en-MY',{day:'2-digit',month:'short',year:'numeric'});
    }
    function workingDays(a,b){
        if(!a||!b)return {days:0,skipped:[]};
        var s=new Date(a+'T00:00:00'),e=new Date(b+'T00:00:00'),n=0,sk=[];
        for(var d=new Date(s);d<=e;d.setDate(d.getDate()+1)){
            var w=d.getDay(),key=isoDate(d);
            if(w===0||w===6)continue;
            if(PUBLIC_HOLIDAYS[key]){sk.push(PUBLIC_HOLIDAYS[key]);continue;}
            n++;
        }
        return {days:n,skipped:sk};
    }
    function syncOptions(){
        if(!selectedCard){
            portionBox.style.display=customBox.style.display=mcBox.style.display='none';
            return;
        }
        var same=selectedStart&&selectedEnd&&isoDate(selectedStart)===isoDate(selectedEnd);
        var half=selectedCard.dataset.halfday==='1';
        var custom=selectedCard.dataset.custom==='1';
        var needsMc=selectedCard.dataset.mc==='1';
        portionBox.style.display=(half&&same)?'block':'none';
        if(!(half&&same))portion.value='full';
        customBox.style.display=custom?'block':'none';
        customInput.required=custom;
        mcBox.style.display=needsMc?'block':'none';
        mcFile.required=needsMc;
        updatePreview();
    }
    function updatePreview(){
        if(!selectedStart||!selectedEnd){preview.style.display='none';return;}
        var s=isoDate(selectedStart),e=isoDate(selectedEnd),calc=workingDays(s,e);
        var days=calc.days;
        if(portion.value!=='full'&&s===e&&!PUBLIC_HOLIDAYS[s]) days=.5;
        var msg=days+' working day(s) will be deducted.';
        if(calc.skipped.length)msg+=' Holiday(s) not counted: '+calc.skipped.join(', ')+'.';
        if(selectedCard&&selectedCard.dataset.unlimited!=='1'){
            var left=parseFloat(selectedCard.dataset.remaining||'0');
            msg+=' Current available balance: '+left+' day(s).';
            if(days>left) msg+=' This request exceeds your current balance.';
        }
        previewText.textContent=msg;preview.style.display='flex';
    }
    function selectCard(card){
        cards.forEach(function(c){c.classList.remove('selected')});
        card.classList.add('selected');selectedCard=card;leaveType.value=card.dataset.id;syncOptions();
    }
    cards.forEach(function(card){
        card.addEventListener('click',function(){selectCard(card)});
        card.addEventListener('keydown',function(e){if(e.key==='Enter'||e.key===' '){e.preventDefault();selectCard(card)}})
    });

    function renderMonth(container,titleEl,base){
        container.innerHTML='';
        titleEl.textContent=base.toLocaleDateString('en-MY',{month:'long',year:'numeric'});
        var first=new Date(base.getFullYear(),base.getMonth(),1);
        var last=new Date(base.getFullYear(),base.getMonth()+1,0);
        for(var i=0;i<first.getDay();i++){var x=document.createElement('button');x.type='button';x.className='day-btn';x.disabled=true;container.appendChild(x)}
        for(var day=1;day<=last.getDate();day++){
            (function(){
                var d=new Date(base.getFullYear(),base.getMonth(),day);d.setHours(0,0,0,0);
                var key=isoDate(d),btn=document.createElement('button');btn.type='button';btn.className='day-btn';btn.textContent=day;
                if(d.getDay()===0||d.getDay()===6)btn.classList.add('weekend');
                if(PUBLIC_HOLIDAYS[key]){btn.classList.add('holiday');btn.title=PUBLIC_HOLIDAYS[key]}
                if(isoDate(d)===isoDate(today))btn.classList.add('today');
                if(d<today||d>horizon){btn.disabled=true}
                if(selectedStart&&key===isoDate(selectedStart))btn.classList.add('start');
                if(selectedEnd&&key===isoDate(selectedEnd))btn.classList.add('end');
                if(selectedStart&&selectedEnd&&d>selectedStart&&d<selectedEnd)btn.classList.add('range');
                btn.addEventListener('click',function(){
                    if(!selectedStart||selectedEnd){
                        selectedStart=new Date(d);selectedEnd=null;
                    }else if(d<selectedStart){
                        selectedStart=new Date(d);selectedEnd=null;
                    }else{
                        selectedEnd=new Date(d);
                    }
                    startInput.value=selectedStart?isoDate(selectedStart):'';
                    endInput.value=selectedEnd?isoDate(selectedEnd):'';
                    startLabel.textContent=pretty(startInput.value);
                    endLabel.textContent=pretty(endInput.value);
                    renderCalendars();syncOptions();
                });
                container.appendChild(btn);
            })();
        }
    }
    function renderCalendars(){
        renderMonth(document.getElementById('monthA'),document.getElementById('monthTitleA'),cursor);
        var next=new Date(cursor.getFullYear(),cursor.getMonth()+1,1);
        renderMonth(document.getElementById('monthB'),document.getElementById('monthTitleB'),next);
    }
    document.getElementById('prevMonth').addEventListener('click',function(){cursor=new Date(cursor.getFullYear(),cursor.getMonth()-1,1);renderCalendars()});
    document.getElementById('nextMonth').addEventListener('click',function(){cursor=new Date(cursor.getFullYear(),cursor.getMonth()+1,1);renderCalendars()});
    document.getElementById('clearDates').addEventListener('click',function(){
        selectedStart=selectedEnd=null;startInput.value=endInput.value='';startLabel.textContent=endLabel.textContent='Not selected';renderCalendars();syncOptions();
    });
    portion.addEventListener('change',updatePreview);

    document.getElementById('leaveForm').addEventListener('submit',function(e){
        if(!leaveType.value){e.preventDefault();alert('Please select a leave type.');return}
        if(!startInput.value||!endInput.value){e.preventDefault();alert('Please select your leave start and end dates.');return}
    });

    renderCalendars();
})();
</script>
</body>
</html>
