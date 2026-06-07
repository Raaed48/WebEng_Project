<?php
// ================================================================
//  committeeManageAttendance.php
//  Module 4 — Committee records attendance and awards points.
// ================================================================

session_start();
if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'student') {
    header('Location: login.php');
    exit();
}

require_once 'DB_connection.php';
$userID = $_SESSION['UserID'];

// Sidebar profile photo
$stmt = mysqli_prepare($link, 'SELECT Studphoto FROM Student WHERE UserID = ?');
mysqli_stmt_bind_param($stmt, 's', $userID);
mysqli_stmt_execute($stmt);
$sidebarUser = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));

function column_exists(mysqli $link, string $table, string $column): bool
{
    $table = mysqli_real_escape_string($link, $table);
    $column = mysqli_real_escape_string($link, $column);
    $res = mysqli_query($link, "SHOW COLUMNS FROM `$table` LIKE '$column'");
    return $res && mysqli_num_rows($res) > 0;
}

function index_exists(mysqli $link, string $table, string $index): bool
{
    $table = mysqli_real_escape_string($link, $table);
    $index = mysqli_real_escape_string($link, $index);
    $res = mysqli_query($link, "SHOW INDEX FROM `$table` WHERE Key_name = '$index'");
    return $res && mysqli_num_rows($res) > 0;
}

function ensure_attendance_schema(mysqli $link): void
{
    if (!column_exists($link, 'Attendance', 'volunteerBonus')) {
        @mysqli_query($link, "ALTER TABLE Attendance ADD volunteerBonus TINYINT(1) NOT NULL DEFAULT 0 AFTER AttendanceStatus");
    }
    if (!column_exists($link, 'Attendance', 'checkInMethod')) {
        @mysqli_query($link, "ALTER TABLE Attendance ADD checkInMethod VARCHAR(30) NOT NULL DEFAULT 'Digital check-in' AFTER AttendanceStatus");
    }
    if (!column_exists($link, 'Attendance', 'remarks')) {
        @mysqli_query($link, "ALTER TABLE Attendance ADD remarks VARCHAR(200) NULL AFTER volunteerBonus");
    }
    if (!index_exists($link, 'Attendance', 'unique_attendance_student_event')) {
        @mysqli_query($link, "ALTER TABLE Attendance ADD UNIQUE KEY unique_attendance_student_event (studentID, eventID)");
    }
    if (!column_exists($link, 'PointLog', 'reason')) {
        @mysqli_query($link, "ALTER TABLE PointLog ADD reason VARCHAR(100) NOT NULL DEFAULT 'Attendance points' AFTER pointsEarn");
    }
    if (!index_exists($link, 'PointLog', 'unique_pointlog_attendance')) {
        @mysqli_query($link, "ALTER TABLE PointLog ADD UNIQUE KEY unique_pointlog_attendance (attendanceID)");
    }
}

function next_custom_id(mysqli $link, string $table, string $column, string $prefix, int $pad = 4): string
{
    $prefixLen = strlen($prefix) + 1;
    $sql = "SELECT MAX(CAST(SUBSTRING($column, $prefixLen) AS UNSIGNED)) AS max_no FROM $table WHERE $column LIKE CONCAT(?, '%')";
    $stmt = mysqli_prepare($link, $sql);
    mysqli_stmt_bind_param($stmt, 's', $prefix);
    mysqli_stmt_execute($stmt);
    $row = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
    $next = ((int)($row['max_no'] ?? 0)) + 1;
    return $prefix . str_pad((string)$next, $pad, '0', STR_PAD_LEFT);
}

function user_is_committee(mysqli $link, string $userID): bool
{
    $stmt = mysqli_prepare($link, 'SELECT committeeID FROM ClubCommitee WHERE userID = ? LIMIT 1');
    mysqli_stmt_bind_param($stmt, 's', $userID);
    mysqli_stmt_execute($stmt);
    mysqli_stmt_store_result($stmt);
    return mysqli_stmt_num_rows($stmt) > 0;
}

function user_can_manage_event(mysqli $link, string $userID, string $eventID): bool
{
    $stmt = mysqli_prepare($link,
        'SELECT e.eventID
         FROM Event e
         JOIN ClubCommitee cc ON cc.clubID = e.ClubID
         WHERE e.eventID = ? AND cc.userID = ?
         LIMIT 1'
    );
    mysqli_stmt_bind_param($stmt, 'ss', $eventID, $userID);
    mysqli_stmt_execute($stmt);
    mysqli_stmt_store_result($stmt);
    return mysqli_stmt_num_rows($stmt) > 0;
}


function student_exists(mysqli $link, string $studentID): ?array
{
    $stmt = mysqli_prepare($link, 'SELECT * FROM Student WHERE StudentID = ? LIMIT 1');
    mysqli_stmt_bind_param($stmt, 's', $studentID);
    mysqli_stmt_execute($stmt);
    $row = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
    return $row ?: null;
}

function login_exists(mysqli $link, string $userID): ?array
{
    $stmt = mysqli_prepare($link, 'SELECT * FROM Login WHERE UserID = ? LIMIT 1');
    mysqli_stmt_bind_param($stmt, 's', $userID);
    mysqli_stmt_execute($stmt);
    $row = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
    return $row ?: null;
}

function registration_exists(mysqli $link, string $studentID, string $eventID): ?array
{
    $stmt = mysqli_prepare($link, 'SELECT * FROM Registration WHERE studentID = ? AND eventID = ? LIMIT 1');
    mysqli_stmt_bind_param($stmt, 'ss', $studentID, $eventID);
    mysqli_stmt_execute($stmt);
    $row = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
    return $row ?: null;
}

function calculate_points(string $status, int $volunteerBonus): int
{
    // Table A from the project instruction:
    // Present on time = +10, Late arrival = +5, Absent without notice = -10, Volunteer/helper = +5.
    $base = 0;
    if ($status === 'present') $base = 10;
    elseif ($status === 'late') $base = 5;
    elseif ($status === 'absent') $base = -10;
    return $base + ($volunteerBonus ? 5 : 0);
}

function attendance_status_label(string $status): string
{
    $status = strtolower($status);
    if ($status === 'present') return 'Present on time';
    if ($status === 'late') return 'Late arrival';
    if ($status === 'absent') return 'Absent without notice';
    return ucfirst($status);
}

function recognition_status(int $points): string
{
    if ($points < 20) return 'Warning / Reminder to participate more';
    if ($points <= 49) return 'Eligible for participation certificate';
    if ($points <= 79) return 'Eligible for active student award / bonus points';
    return 'Outstanding participant / leadership award priority';
}

function status_badge(string $status): string
{
    $status = strtolower($status);
    if ($status === 'present') return 'badge-active';
    if ($status === 'late') return 'badge-pending';
    if ($status === 'absent') return 'badge-inactive';
    return 'badge-cancelled';
}

ensure_attendance_schema($link);

$success = '';
$error = '';
$validStatuses = ['present', 'late', 'absent'];

if (!user_is_committee($link, $userID)) {
    $pageTitle  = 'Manage Attendance';
    $activePage = 'manage_attendance';
    ?>
    <!DOCTYPE html>
    <html lang="en">
    <head><?php include 'includes/head.php'; ?></head>
    <body>
    <div class="app">
        <?php include 'includes/sidebar_student.php'; ?>
        <main class="main-content">
            <h2>Manage Attendance</h2>
            <div class="alert alert-danger">Only assigned club committee members can manage event attendance.</div>
            <a href="studDash.php" class="btn btn-primary">Back to Student Dashboard</a>
        </main>
    </div>
    </body>
    </html>
    <?php
    exit();
}


// Add a missing participant directly from the attendance page.
// This is useful during an event when the committee needs to key in
// student name, matric ID and contact details before marking attendance.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'add_participant') {
    $eventID = trim($_POST['event_id'] ?? '');
    $studentID = strtoupper(trim($_POST['student_id'] ?? ''));
    $studentName = trim($_POST['student_name'] ?? '');
    $email = trim($_POST['email'] ?? '');
    $programme = trim($_POST['programme'] ?? 'Computer Science');
    $studYear = trim($_POST['stud_year'] ?? 'Year 1');
    $phone = trim($_POST['phone'] ?? '');

    if ($eventID === '' || !user_can_manage_event($link, $userID, $eventID)) {
        $error = 'Invalid event selected or you do not have permission to manage this event.';
    } elseif ($studentID === '' || $studentName === '') {
        $error = 'Please enter at least the matric ID and student name.';
    } elseif ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $error = 'Please enter a valid email address.';
    } else {
        mysqli_begin_transaction($link);
        try {
            $createdLogin = false;
            $existingLogin = login_exists($link, $studentID);
            if ($existingLogin && strtolower($existingLogin['role']) !== 'student') {
                throw new Exception('This matric ID is already used by a non-student account.');
            }

            if ($existingLogin) {
                $updLogin = mysqli_prepare($link, 'UPDATE Login SET name = ?, role = ? WHERE UserID = ?');
                $role = 'student';
                mysqli_stmt_bind_param($updLogin, 'sss', $studentName, $role, $studentID);
                mysqli_stmt_execute($updLogin);
            } else {
                $defaultPassword = password_hash('student123', PASSWORD_DEFAULT);
                $role = 'student';
                $insLogin = mysqli_prepare($link, 'INSERT INTO Login (UserID, name, password, role) VALUES (?, ?, ?, ?)');
                mysqli_stmt_bind_param($insLogin, 'ssss', $studentID, $studentName, $defaultPassword, $role);
                mysqli_stmt_execute($insLogin);
                $createdLogin = true;
            }

            $existingStudent = student_exists($link, $studentID);
            if ($existingStudent) {
                $updStudent = mysqli_prepare($link,
                    "UPDATE Student
                     SET UserID = ?, StudentName = ?, Programme = ?, StudYear = ?, Email = ?, Phone = ?, status = 'active'
                     WHERE StudentID = ?"
                );
                mysqli_stmt_bind_param($updStudent, 'sssssss', $studentID, $studentName, $programme, $studYear, $email, $phone, $studentID);
                mysqli_stmt_execute($updStudent);
            } else {
                $status = 'active';
                $insStudent = mysqli_prepare($link,
                    'INSERT INTO Student (StudentID, UserID, StudentName, Programme, StudYear, Email, Phone, status, totalPoints)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, 0)'
                );
                mysqli_stmt_bind_param($insStudent, 'ssssssss', $studentID, $studentID, $studentName, $programme, $studYear, $email, $phone, $status);
                mysqli_stmt_execute($insStudent);
            }

            $now = date('Y-m-d H:i:s');
            $notes = 'Added by committee during digital check-in';
            $existingReg = registration_exists($link, $studentID, $eventID);
            if ($existingReg) {
                $registrationID = $existingReg['registrationID'];
                $status = 'confirmed';
                $updReg = mysqli_prepare($link,
                    'UPDATE Registration
                     SET registrationStatus = ?, notes = ?, registrationDate = ?
                     WHERE registrationID = ?'
                );
                mysqli_stmt_bind_param($updReg, 'ssss', $status, $notes, $now, $registrationID);
                mysqli_stmt_execute($updReg);
            } else {
                $registrationID = next_custom_id($link, 'Registration', 'registrationID', 'REG', 4);
                $status = 'confirmed';
                $insReg = mysqli_prepare($link,
                    'INSERT INTO Registration (registrationID, studentID, eventID, registrationStatus, notes, registrationDate)
                     VALUES (?, ?, ?, ?, ?, ?)'
                );
                mysqli_stmt_bind_param($insReg, 'ssssss', $registrationID, $studentID, $eventID, $status, $notes, $now);
                mysqli_stmt_execute($insReg);
            }

            mysqli_commit($link);
            $success = 'Participant added to this event successfully. You can now mark attendance for ' . $studentName . '.';
            if ($createdLogin) {
                $success .= ' Default login password: student123';
            }
        } catch (Throwable $e) {
            mysqli_rollback($link);
            $error = 'Unable to add participant. ' . $e->getMessage();
        }
    }
}

// Save attendance for selected event
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save_attendance') {
    $eventID = trim($_POST['event_id'] ?? '');
    $statuses = $_POST['attendance_status'] ?? [];
    $volunteers = $_POST['volunteer_bonus'] ?? [];
    $remarksArr = $_POST['remarks'] ?? [];

    if ($eventID === '' || !user_can_manage_event($link, $userID, $eventID)) {
        $error = 'Invalid event selected or you do not have permission to manage this event.';
    } else {
        mysqli_begin_transaction($link);
        try {
            // Only confirmed registered students can be marked for attendance.
            $participantsStmt = mysqli_prepare($link,
                "SELECT s.StudentID
                 FROM Registration r
                 JOIN Student s ON s.StudentID = r.studentID
                 WHERE r.eventID = ? AND r.registrationStatus = 'confirmed'"
            );
            mysqli_stmt_bind_param($participantsStmt, 's', $eventID);
            mysqli_stmt_execute($participantsStmt);
            $participantsResult = mysqli_stmt_get_result($participantsStmt);

            $savedCount = 0;
            while ($p = mysqli_fetch_assoc($participantsResult)) {
                $studentID = $p['StudentID'];
                $status = strtolower(trim($statuses[$studentID] ?? ''));
                if (!in_array($status, $validStatuses, true)) {
                    continue;
                }

                $volunteerBonus = isset($volunteers[$studentID]) ? 1 : 0;
                $remarks = trim($remarksArr[$studentID] ?? '');
                $points = calculate_points($status, $volunteerBonus);
                $checkInMethod = 'Digital check-in';
                $now = date('Y-m-d H:i:s');

                // Create or update one attendance record per student/event.
                $findAtt = mysqli_prepare($link, 'SELECT attendanceID FROM Attendance WHERE studentID = ? AND eventID = ? LIMIT 1');
                mysqli_stmt_bind_param($findAtt, 'ss', $studentID, $eventID);
                mysqli_stmt_execute($findAtt);
                $existing = mysqli_fetch_assoc(mysqli_stmt_get_result($findAtt));

                if ($existing) {
                    $attendanceID = $existing['attendanceID'];
                    $updAtt = mysqli_prepare($link,
                        'UPDATE Attendance
                         SET checkInTime = ?, AttendanceStatus = ?, checkInMethod = ?, volunteerBonus = ?, remarks = ?
                         WHERE attendanceID = ?'
                    );
                    mysqli_stmt_bind_param($updAtt, 'sssiss', $now, $status, $checkInMethod, $volunteerBonus, $remarks, $attendanceID);
                    mysqli_stmt_execute($updAtt);
                } else {
                    $attendanceID = next_custom_id($link, 'Attendance', 'attendanceID', 'ATT', 4);
                    $insAtt = mysqli_prepare($link,
                        'INSERT INTO Attendance (attendanceID, studentID, eventID, checkInTime, AttendanceStatus, checkInMethod, volunteerBonus, remarks)
                         VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
                    );
                    mysqli_stmt_bind_param($insAtt, 'ssssssis', $attendanceID, $studentID, $eventID, $now, $status, $checkInMethod, $volunteerBonus, $remarks);
                    mysqli_stmt_execute($insAtt);
                }

                // Replace point log for that attendance record, then recalculate total points.
                $delLog = mysqli_prepare($link, 'DELETE FROM PointLog WHERE attendanceID = ?');
                mysqli_stmt_bind_param($delLog, 's', $attendanceID);
                mysqli_stmt_execute($delLog);

                $logID = next_custom_id($link, 'PointLog', 'logID', 'LOG', 4);
                $reason = attendance_status_label($status) . ($volunteerBonus ? ' + Volunteer/helper in the event' : '');
                $insLog = mysqli_prepare($link,
                    'INSERT INTO PointLog (logID, studentID, attendanceID, pointsEarn, reason, dateAward)
                     VALUES (?, ?, ?, ?, ?, ?)'
                );
                mysqli_stmt_bind_param($insLog, 'sssiss', $logID, $studentID, $attendanceID, $points, $reason, $now);
                mysqli_stmt_execute($insLog);

                $recalc = mysqli_prepare($link,
                    'UPDATE Student
                     SET totalPoints = (SELECT COALESCE(SUM(pointsEarn), 0) FROM PointLog WHERE studentID = ?)
                     WHERE StudentID = ?'
                );
                mysqli_stmt_bind_param($recalc, 'ss', $studentID, $studentID);
                mysqli_stmt_execute($recalc);

                $savedCount++;
            }

            mysqli_commit($link);
            $success = "Attendance saved successfully. $savedCount participant record(s) updated.";
        } catch (Throwable $e) {
            mysqli_rollback($link);
            $error = 'Unable to save attendance. Please check the participant list and try again.';
        }
    }
}

// Managed events for this committee
$eventsStmt = mysqli_prepare($link,
    "SELECT e.eventID, e.eventTitle, e.eventDate, e.eventTime, e.eventVenue, e.eventStatus, c.ClubName,
            COUNT(DISTINCT CASE WHEN r.registrationStatus = 'confirmed' THEN r.registrationID END) AS confirmedCount,
            COUNT(DISTINCT a.attendanceID) AS recordedCount
     FROM Event e
     JOIN Club c ON c.ClubID = e.ClubID
     JOIN ClubCommitee cc ON cc.clubID = e.ClubID
     LEFT JOIN Registration r ON r.eventID = e.eventID
     LEFT JOIN Attendance a ON a.eventID = e.eventID
     WHERE cc.userID = ?
     GROUP BY e.eventID, e.eventTitle, e.eventDate, e.eventTime, e.eventVenue, e.eventStatus, c.ClubName
     ORDER BY e.eventDate DESC, e.eventTime DESC"
);
mysqli_stmt_bind_param($eventsStmt, 's', $userID);
mysqli_stmt_execute($eventsStmt);
$managedEvents = [];
$eventsResult = mysqli_stmt_get_result($eventsStmt);
while ($ev = mysqli_fetch_assoc($eventsResult)) {
    $managedEvents[] = $ev;
}

$selectedEventID = trim($_GET['event_id'] ?? ($_POST['event_id'] ?? ''));
if ($selectedEventID === '' && count($managedEvents) > 0) {
    $selectedEventID = $managedEvents[0]['eventID'];
}
if ($selectedEventID !== '' && !user_can_manage_event($link, $userID, $selectedEventID)) {
    $selectedEventID = '';
    $error = $error ?: 'You do not have permission to manage the selected event.';
}

$selectedEvent = null;
foreach ($managedEvents as $ev) {
    if ($ev['eventID'] === $selectedEventID) {
        $selectedEvent = $ev;
        break;
    }
}

$participants = [];
$summary = ['registered' => 0, 'recorded' => 0, 'present' => 0, 'late' => 0, 'absent' => 0, 'volunteer' => 0, 'points' => 0];

if ($selectedEventID !== '') {
    $participantsStmt = mysqli_prepare($link,
        "SELECT s.StudentID, s.StudentName, s.Email, r.registrationID, r.registrationDate, r.notes,
                a.attendanceID, a.checkInTime, a.AttendanceStatus, COALESCE(a.checkInMethod, 'Digital check-in') AS checkInMethod,
                COALESCE(a.volunteerBonus, 0) AS volunteerBonus, COALESCE(a.remarks, '') AS remarks, COALESCE(pl.pointsEarn, 0) AS pointsEarn
         FROM Registration r
         JOIN Student s ON s.StudentID = r.studentID
         LEFT JOIN Attendance a ON a.studentID = s.StudentID AND a.eventID = r.eventID
         LEFT JOIN PointLog pl ON pl.attendanceID = a.attendanceID
         WHERE r.eventID = ? AND r.registrationStatus = 'confirmed'
         ORDER BY s.StudentName ASC"
    );
    mysqli_stmt_bind_param($participantsStmt, 's', $selectedEventID);
    mysqli_stmt_execute($participantsStmt);
    $participantsResult = mysqli_stmt_get_result($participantsStmt);
    while ($p = mysqli_fetch_assoc($participantsResult)) {
        $participants[] = $p;
        $summary['registered']++;
        if (!empty($p['attendanceID'])) {
            $summary['recorded']++;
            $st = strtolower($p['AttendanceStatus']);
            if (isset($summary[$st])) $summary[$st]++;
            if ((int)$p['volunteerBonus'] === 1) $summary['volunteer']++;
            $summary['points'] += (int)$p['pointsEarn'];
        }
    }
}

$pageTitle  = 'Manage Attendance';
$activePage = 'manage_attendance';
?>
<!DOCTYPE html>
<html lang="en">
<head><?php include 'includes/head.php'; ?></head>
<body>
<div class="app">
    <?php include 'includes/sidebar_student.php'; ?>

    <main class="main-content">
        <h2>Manage Event Attendance</h2>
        <div class="alert alert-info">
            Need to add a student manually? Use the <strong>Add Participant for Attendance</strong> section below. It includes Matric ID, Student Name, Email, Programme, Year and Phone.
        </div>

        <div class="quick-actions">
            <a href="committeeDash.php" class="btn btn-secondary btn-sm">Committee Dashboard</a>
            <a href="committeeManageEvents.php" class="btn btn-secondary btn-sm">Manage Events</a>
            <a href="StudParticipationHistory.php" class="btn btn-secondary btn-sm">My Points History</a>
        </div>

        <?php if ($success): ?><div class="alert alert-success"><?= htmlspecialchars($success) ?></div><?php endif; ?>
        <?php if ($error): ?><div class="alert alert-danger"><?= htmlspecialchars($error) ?></div><?php endif; ?>

        <div class="card">
            <h3>Manage Event Attendance</h3>
            <p class="muted-text">
                During the event, committee members record the attendance of registered participants using digital check-in. Each attendance record includes the student name and ID, event name, date and time of attendance, attendance status, and automatic points based on Table A.
            </p>
            <table style="margin-top:14px;">
                <caption>Table A. The enforcement according to accumulated point</caption>
                <thead>
                    <tr>
                        <th>Total point</th>
                        <th>Enforcement type</th>
                    </tr>
                </thead>
                <tbody>
                    <tr><td>Present on time</td><td><span class="badge badge-active">+10 points</span></td></tr>
                    <tr><td>Late arrival</td><td><span class="badge badge-pending">+5 points</span></td></tr>
                    <tr><td>Absent without notice</td><td><span class="badge badge-inactive">-10 points</span></td></tr>
                    <tr><td>Volunteer/helper in the event</td><td><span class="badge badge-active">+5 points</span></td></tr>
                </tbody>
            </table>
        </div>

        <div class="form-card form-card-wide">
            <h3>Select Event</h3>
            <form method="get" action="committeeManageAttendance.php">
                <div class="form-row">
                    <div class="form-group">
                        <label for="event_id">Event</label>
                        <select id="event_id" name="event_id" required>
                            <?php if (count($managedEvents) === 0): ?>
                                <option value="">No managed events found</option>
                            <?php endif; ?>
                            <?php foreach ($managedEvents as $ev): ?>
                                <option value="<?= htmlspecialchars($ev['eventID']) ?>" <?= $selectedEventID === $ev['eventID'] ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($ev['eventTitle']) ?> — <?= htmlspecialchars($ev['ClubName']) ?> (<?= htmlspecialchars($ev['eventDate']) ?>)
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group" style="flex:0 0 auto;">
                        <label>&nbsp;</label>
                        <button type="submit" class="btn btn-primary">Load Attendance</button>
                    </div>
                </div>
            </form>
        </div>

        <?php if (count($managedEvents) > 0): ?>
            <div class="form-card form-card-wide" id="add-participant-attendance" style="border:2px solid #1f4e85; margin-top:18px;">
                <h3>+ Add Participant for Attendance</h3>
                <p class="muted-text">
                    Use this section during the event if a student is not shown in the attendance list. The committee can key in the student's details first, then mark the attendance status and give points.
                </p>
                <form method="post" action="committeeManageAttendance.php#add-participant-attendance">
                    <input type="hidden" name="action" value="add_participant">
                    <div class="form-row">
                        <div class="form-group">
                            <label for="add_event_id">Event <span style="color:#c0392b;">*</span></label>
                            <select id="add_event_id" name="event_id" required>
                                <?php foreach ($managedEvents as $ev): ?>
                                    <option value="<?= htmlspecialchars($ev['eventID']) ?>" <?= $selectedEventID === $ev['eventID'] ? 'selected' : '' ?>>
                                        <?= htmlspecialchars($ev['eventTitle']) ?> — <?= htmlspecialchars($ev['ClubName']) ?> (<?= htmlspecialchars($ev['eventDate']) ?>)
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="form-group">
                            <label for="student_id">Matric ID / Student ID <span style="color:#c0392b;">*</span></label>
                            <input type="text" id="student_id" name="student_id" placeholder="Example: CA23001" required>
                        </div>
                        <div class="form-group">
                            <label for="student_name">Student Name <span style="color:#c0392b;">*</span></label>
                            <input type="text" id="student_name" name="student_name" placeholder="Enter full name" required>
                        </div>
                    </div>

                    <div class="form-row">
                        <div class="form-group">
                            <label for="email">Email</label>
                            <input type="email" id="email" name="email" placeholder="student@umpsa.edu.my">
                        </div>
                        <div class="form-group">
                            <label for="programme">Programme</label>
                            <input type="text" id="programme" name="programme" placeholder="Example: Computer Science" value="Computer Science">
                        </div>
                        <div class="form-group">
                            <label for="stud_year">Year</label>
                            <select id="stud_year" name="stud_year">
                                <option value="Year 1">Year 1</option>
                                <option value="Year 2">Year 2</option>
                                <option value="Year 3">Year 3</option>
                                <option value="Year 4">Year 4</option>
                                <option value="Postgraduate">Postgraduate</option>
                            </select>
                        </div>
                    </div>

                    <div class="form-row">
                        <div class="form-group">
                            <label for="phone">Phone</label>
                            <input type="text" id="phone" name="phone" placeholder="Optional phone number">
                        </div>
                        <div class="form-group" style="flex:2;">
                            <label>After Add</label>
                            <p class="muted-text" style="margin-top:10px;">The student will be added as a confirmed participant for the selected event. Then mark Present / Late / Absent in the attendance table below and save points.</p>
                        </div>
                    </div>

                    <div class="btn-group">
                        <button type="submit" class="btn btn-primary">Add Participant for Attendance</button>
                    </div>
                </form>
            </div>
        <?php else: ?>
            <div class="alert alert-info">No event is available for your committee account. Create an event first before adding attendance participants.</div>
        <?php endif; ?>

        <?php if ($selectedEvent): ?>
            <div class="stats-grid">
                <div class="stat-card"><div class="stat-number"><?= (int)$summary['registered'] ?></div><div class="stat-label">Confirmed Participants</div></div>
                <div class="stat-card"><div class="stat-number"><?= (int)$summary['recorded'] ?></div><div class="stat-label">Attendance Recorded</div></div>
                <div class="stat-card"><div class="stat-number"><?= (int)$summary['present'] ?></div><div class="stat-label">Present on Time</div></div>
                <div class="stat-card"><div class="stat-number"><?= (int)$summary['late'] ?></div><div class="stat-label">Late Arrival</div></div>
                <div class="stat-card"><div class="stat-number"><?= (int)$summary['absent'] ?></div><div class="stat-label">Absent Without Notice</div></div>
                <div class="stat-card"><div class="stat-number"><?= (int)$summary['points'] ?></div><div class="stat-label">Points Awarded</div></div>
            </div>

            <div class="card">
                <div class="card-header-row">
                    <div>
                        <h3>Attendance Event: <?= htmlspecialchars($selectedEvent['eventTitle']) ?></h3>
                        <p class="muted-text">
                            <?= htmlspecialchars($selectedEvent['ClubName']) ?> •
                            <?= htmlspecialchars($selectedEvent['eventDate']) ?> <?= htmlspecialchars(substr($selectedEvent['eventTime'], 0, 5)) ?> •
                            <?= htmlspecialchars($selectedEvent['eventVenue']) ?>
                        </p>
                    </div>
                    <span class="badge badge-pending"><?= ucfirst(htmlspecialchars($selectedEvent['eventStatus'])) ?></span>
                </div>

                <div class="stats-grid" style="grid-template-columns: repeat(auto-fit, minmax(180px, 1fr)); margin-top:14px;">
                    <div class="stat-card"><div class="stat-label">Event Name</div><div style="font-weight:700;"><?= htmlspecialchars($selectedEvent['eventTitle']) ?></div></div>
                    <div class="stat-card"><div class="stat-label">Event Date / Time</div><div style="font-weight:700;"><?= htmlspecialchars($selectedEvent['eventDate']) ?> <?= htmlspecialchars(substr($selectedEvent['eventTime'], 0, 5)) ?></div></div>
                    <div class="stat-card"><div class="stat-label">Check-in Method</div><div style="font-weight:700;">Digital check-in</div></div>
                    <div class="stat-card"><div class="stat-label">Venue</div><div style="font-weight:700;"><?= htmlspecialchars($selectedEvent['eventVenue']) ?></div></div>
                </div>


                <?php if (count($participants) > 0): ?>
                    <form method="post" action="committeeManageAttendance.php?event_id=<?= urlencode($selectedEventID) ?>">
                        <input type="hidden" name="action" value="save_attendance">
                        <input type="hidden" name="event_id" value="<?= htmlspecialchars($selectedEventID) ?>">
                        <table>
                            <thead>
                                <tr>
                                    <th>Student Name / ID</th>
                                    <th>Event Name</th>
                                    <th>Event Date / Time</th>
                                    <th>Date & Time of Attendance</th>
                                    <th>Attendance Status</th>
                                    <th>Volunteer/helper</th>
                                    <th>Remarks</th>
                                    <th>Auto Points</th>
                                </tr>
                            </thead>
                            <tbody>
                            <?php foreach ($participants as $p): ?>
                                <?php
                                    $currentStatus = strtolower($p['AttendanceStatus'] ?? 'present');
                                    if (!in_array($currentStatus, $validStatuses, true)) $currentStatus = 'present';
                                ?>
                                <tr>
                                    <td>
                                        <strong><?= htmlspecialchars($p['StudentName']) ?></strong><br>
                                        <small><?= htmlspecialchars($p['StudentID']) ?></small><br>
                                        <small><?= htmlspecialchars($p['Email'] ?? '-') ?></small>
                                    </td>
                                    <td><?= htmlspecialchars($selectedEvent['eventTitle']) ?></td>
                                    <td><?= htmlspecialchars($selectedEvent['eventDate']) ?><br><small><?= htmlspecialchars(substr($selectedEvent['eventTime'], 0, 5)) ?> at <?= htmlspecialchars($selectedEvent['eventVenue']) ?></small></td>
                                    <td>
                                        <?php if (!empty($p['attendanceID'])): ?>
                                            <?= htmlspecialchars($p['checkInTime']) ?><br>
                                            <span class="badge badge-pending"><?= htmlspecialchars($p['checkInMethod'] ?: 'Digital check-in') ?></span>
                                        <?php else: ?>
                                            <span class="muted-text">Will be recorded when saved</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <select name="attendance_status[<?= htmlspecialchars($p['StudentID']) ?>]" class="compact-input">
                                            <option value="present" <?= $currentStatus === 'present' ? 'selected' : '' ?>>Present on time (+10)</option>
                                            <option value="late" <?= $currentStatus === 'late' ? 'selected' : '' ?>>Late arrival (+5)</option>
                                            <option value="absent" <?= $currentStatus === 'absent' ? 'selected' : '' ?>>Absent without notice (-10)</option>
                                        </select>
                                        <?php if (!empty($p['attendanceID'])): ?>
                                            <br><span class="badge <?= status_badge($currentStatus) ?>"><?= htmlspecialchars(attendance_status_label($currentStatus)) ?></span>
                                        <?php endif; ?>
                                    </td>
                                    <td style="text-align:center;">
                                        <input type="checkbox" name="volunteer_bonus[<?= htmlspecialchars($p['StudentID']) ?>]" value="1" <?= ((int)$p['volunteerBonus'] === 1) ? 'checked' : '' ?>>
                                        <small>+5 points</small>
                                    </td>
                                    <td>
                                        <input type="text" class="compact-input" name="remarks[<?= htmlspecialchars($p['StudentID']) ?>]" value="<?= htmlspecialchars($p['remarks'] ?? '') ?>" placeholder="Optional note">
                                    </td>
                                    <td><strong><?= (int)$p['pointsEarn'] ?></strong></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                        <div class="btn-group">
                            <button type="submit" class="btn btn-primary">Save Digital Check-in & Points</button>
                            <button type="reset" class="btn btn-secondary">Reset Changes</button>
                        </div>
                    </form>
                <?php else: ?>
                    <div class="alert alert-info">No confirmed participants found for this event yet. Students must register first before the committee can give attendance points.</div>
                <?php endif; ?>
            </div>
        <?php else: ?>
            <div class="alert alert-info">No event selected. Create an event first, then ask students to register.</div>
        <?php endif; ?>
    </main>
</div>
</body>
</html>
