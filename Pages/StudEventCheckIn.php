<?php
// ================================================================
//  StudEventCheckIn.php
//  Module 4 — Student digital event check-in.
//  Students confirm their own attendance on the webpage. Committee
//  can still verify/update status, volunteer bonus and points later.
// ================================================================

session_start();
if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'student') {
    header('Location: login.php');
    exit();
}

require_once 'DB_connection.php';
$userID = $_SESSION['UserID'];

// Student profile and sidebar photo.
$stmt = mysqli_prepare($link, 'SELECT StudentID, StudentName, Email, Programme, StudYear, Phone, totalPoints, Studphoto FROM Student WHERE UserID = ? LIMIT 1');
mysqli_stmt_bind_param($stmt, 's', $userID);
mysqli_stmt_execute($stmt);
$student = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
$sidebarUser = ['Studphoto' => $student['Studphoto'] ?? ''];

if (!$student) {
    die('Student profile not found. Please contact administrator.');
}

$studentID = $student['StudentID'];
$studentName = $student['StudentName'];

function checkin_column_exists(mysqli $link, string $table, string $column): bool
{
    $table = mysqli_real_escape_string($link, $table);
    $column = mysqli_real_escape_string($link, $column);
    $res = mysqli_query($link, "SHOW COLUMNS FROM `$table` LIKE '$column'");
    return $res && mysqli_num_rows($res) > 0;
}

function checkin_index_exists(mysqli $link, string $table, string $index): bool
{
    $table = mysqli_real_escape_string($link, $table);
    $index = mysqli_real_escape_string($link, $index);
    $res = mysqli_query($link, "SHOW INDEX FROM `$table` WHERE Key_name = '$index'");
    return $res && mysqli_num_rows($res) > 0;
}

function ensure_student_checkin_schema(mysqli $link): void
{
    if (!checkin_column_exists($link, 'Attendance', 'volunteerBonus')) {
        @mysqli_query($link, "ALTER TABLE Attendance ADD volunteerBonus TINYINT(1) NOT NULL DEFAULT 0 AFTER AttendanceStatus");
    }
    if (!checkin_column_exists($link, 'Attendance', 'checkInMethod')) {
        @mysqli_query($link, "ALTER TABLE Attendance ADD checkInMethod VARCHAR(30) NOT NULL DEFAULT 'Digital check-in' AFTER AttendanceStatus");
    }
    if (!checkin_column_exists($link, 'Attendance', 'remarks')) {
        @mysqli_query($link, "ALTER TABLE Attendance ADD remarks VARCHAR(200) NULL AFTER volunteerBonus");
    }
    if (!checkin_index_exists($link, 'Attendance', 'unique_attendance_student_event')) {
        @mysqli_query($link, "ALTER TABLE Attendance ADD UNIQUE KEY unique_attendance_student_event (studentID, eventID)");
    }
    if (!checkin_column_exists($link, 'PointLog', 'reason')) {
        @mysqli_query($link, "ALTER TABLE PointLog ADD reason VARCHAR(100) NOT NULL DEFAULT 'Attendance points' AFTER pointsEarn");
    }
    if (!checkin_index_exists($link, 'PointLog', 'unique_pointlog_attendance')) {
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

function calculate_points(string $status): int
{
    if ($status === 'present') return 10;
    if ($status === 'late') return 5;
    if ($status === 'absent') return -10;
    return 0;
}

function attendance_status_label(?string $status): string
{
    $status = strtolower((string)$status);
    if ($status === 'present') return 'Present on time';
    if ($status === 'late') return 'Late arrival';
    if ($status === 'absent') return 'Absent without notice';
    return 'Not marked yet';
}

function status_badge(?string $status): string
{
    $status = strtolower((string)$status);
    if ($status === 'present') return 'badge-active';
    if ($status === 'late') return 'badge-pending';
    if ($status === 'absent') return 'badge-inactive';
    return 'badge-cancelled';
}

ensure_student_checkin_schema($link);

$success = '';
$error = '';
$focusEventID = trim($_GET['event_id'] ?? '');

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'student_check_in') {
    $eventID = trim($_POST['event_id'] ?? '');
    $arrivalStatus = strtolower(trim($_POST['arrival_status'] ?? 'present'));

    if (!in_array($arrivalStatus, ['present', 'late'], true)) {
        $arrivalStatus = 'present';
    }

    $regStmt = mysqli_prepare($link,
        "SELECT r.registrationID, r.registrationStatus,
                e.eventID, e.eventTitle, e.eventDate, e.eventTime, e.eventVenue, e.eventStatus,
                c.ClubName
         FROM Registration r
         JOIN Event e ON e.eventID = r.eventID
         LEFT JOIN Club c ON c.ClubID = e.ClubID
         WHERE r.studentID = ? AND r.eventID = ?
         LIMIT 1"
    );
    mysqli_stmt_bind_param($regStmt, 'ss', $studentID, $eventID);
    mysqli_stmt_execute($regStmt);
    $registration = mysqli_fetch_assoc(mysqli_stmt_get_result($regStmt));

    if (!$registration) {
        $error = 'You are not registered for this event.';
    } elseif (strtolower($registration['registrationStatus']) !== 'confirmed') {
        $error = 'Only confirmed event registrations can be checked in.';
    } elseif (in_array(strtolower($registration['eventStatus']), ['cancelled', 'completed'], true)) {
        $error = 'This event is already completed or cancelled, so check-in is closed.';
    } else {
        $existingStmt = mysqli_prepare($link, 'SELECT attendanceID FROM Attendance WHERE studentID = ? AND eventID = ? LIMIT 1');
        mysqli_stmt_bind_param($existingStmt, 'ss', $studentID, $eventID);
        mysqli_stmt_execute($existingStmt);
        $existing = mysqli_fetch_assoc(mysqli_stmt_get_result($existingStmt));

        if ($existing) {
            $error = 'You have already checked in for this event. The committee can update your status if needed.';
        } else {
            mysqli_begin_transaction($link);
            try {
                $attendanceID = next_custom_id($link, 'Attendance', 'attendanceID', 'ATT', 4);
                $checkInTime = date('Y-m-d H:i:s');
                $method = 'Student digital check-in';
                $volunteerBonus = 0;
                $remarks = 'Student submitted attendance from check-in webpage';
                $points = calculate_points($arrivalStatus);

                $insAtt = mysqli_prepare($link,
                    'INSERT INTO Attendance (attendanceID, studentID, eventID, checkInTime, AttendanceStatus, checkInMethod, volunteerBonus, remarks)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
                );
                mysqli_stmt_bind_param($insAtt, 'ssssssis', $attendanceID, $studentID, $eventID, $checkInTime, $arrivalStatus, $method, $volunteerBonus, $remarks);
                if (!mysqli_stmt_execute($insAtt)) {
                    throw new Exception(mysqli_error($link));
                }

                $logID = next_custom_id($link, 'PointLog', 'logID', 'PNT', 4);
                $reason = $arrivalStatus === 'late' ? 'Student digital check-in: late arrival' : 'Student digital check-in: present on time';
                $insPoint = mysqli_prepare($link,
                    'INSERT INTO PointLog (logID, studentID, attendanceID, pointsEarn, reason, dateAward)
                     VALUES (?, ?, ?, ?, ?, ?)'
                );
                mysqli_stmt_bind_param($insPoint, 'sssiss', $logID, $studentID, $attendanceID, $points, $reason, $checkInTime);
                if (!mysqli_stmt_execute($insPoint)) {
                    throw new Exception(mysqli_error($link));
                }

                $updateTotal = mysqli_prepare($link,
                    'UPDATE Student
                     SET totalPoints = (SELECT COALESCE(SUM(pointsEarn), 0) FROM PointLog WHERE studentID = ?)
                     WHERE StudentID = ?'
                );
                mysqli_stmt_bind_param($updateTotal, 'ss', $studentID, $studentID);
                mysqli_stmt_execute($updateTotal);

                mysqli_commit($link);
                $success = 'Check-in successful. Your attendance was recorded as ' . attendance_status_label($arrivalStatus) . ' and points were updated.';
            } catch (Throwable $ex) {
                mysqli_rollback($link);
                $error = 'Unable to submit check-in. Please try again or ask the committee to record your attendance.';
            }
        }
    }
}

// Summary counts.
$readyStmt = mysqli_prepare($link,
    "SELECT COUNT(*) AS total_ready
     FROM Registration r
     JOIN Event e ON e.eventID = r.eventID
     LEFT JOIN Attendance a ON a.eventID = r.eventID AND a.studentID = r.studentID
     WHERE r.studentID = ?
       AND r.registrationStatus = 'confirmed'
       AND a.attendanceID IS NULL
       AND LOWER(e.eventStatus) NOT IN ('cancelled', 'completed')"
);
mysqli_stmt_bind_param($readyStmt, 's', $studentID);
mysqli_stmt_execute($readyStmt);
$readyRow = mysqli_fetch_assoc(mysqli_stmt_get_result($readyStmt));
$totalReady = (int)($readyRow['total_ready'] ?? 0);

$checkedStmt = mysqli_prepare($link, 'SELECT COUNT(*) AS total_checked FROM Attendance WHERE studentID = ?');
mysqli_stmt_bind_param($checkedStmt, 's', $studentID);
mysqli_stmt_execute($checkedStmt);
$checkedRow = mysqli_fetch_assoc(mysqli_stmt_get_result($checkedStmt));
$totalChecked = (int)($checkedRow['total_checked'] ?? 0);

$pointsStmt = mysqli_prepare($link, 'SELECT totalPoints FROM Student WHERE StudentID = ? LIMIT 1');
mysqli_stmt_bind_param($pointsStmt, 's', $studentID);
mysqli_stmt_execute($pointsStmt);
$pointsRow = mysqli_fetch_assoc(mysqli_stmt_get_result($pointsStmt));
$totalPoints = (int)($pointsRow['totalPoints'] ?? 0);

// Registered confirmed events not yet checked in.
$pendingSql =
    "SELECT r.registrationID, r.registrationDate,
            e.eventID, e.eventTitle, e.eventDesc, e.eventDate, e.eventTime, e.eventVenue, e.eventStatus,
            COALESCE(c.ClubName, 'Unknown Club') AS ClubName
     FROM Registration r
     JOIN Event e ON e.eventID = r.eventID
     LEFT JOIN Club c ON c.ClubID = e.ClubID
     LEFT JOIN Attendance a ON a.eventID = r.eventID AND a.studentID = r.studentID
     WHERE r.studentID = ?
       AND r.registrationStatus = 'confirmed'
       AND a.attendanceID IS NULL
       AND LOWER(e.eventStatus) NOT IN ('cancelled', 'completed')";
$pendingParams = [$studentID];
$pendingTypes = 's';
if ($focusEventID !== '') {
    $pendingSql .= ' AND e.eventID = ?';
    $pendingParams[] = $focusEventID;
    $pendingTypes .= 's';
}
$pendingSql .= ' ORDER BY e.eventDate ASC, e.eventTime ASC';
$pendingStmt = mysqli_prepare($link, $pendingSql);
mysqli_stmt_bind_param($pendingStmt, $pendingTypes, ...$pendingParams);
mysqli_stmt_execute($pendingStmt);
$pendingEvents = mysqli_stmt_get_result($pendingStmt);

// Existing check-in records.
$recordsStmt = mysqli_prepare($link,
    "SELECT a.checkInTime, a.AttendanceStatus, COALESCE(a.checkInMethod, 'Digital check-in') AS checkInMethod,
            COALESCE(a.volunteerBonus, 0) AS volunteerBonus, COALESCE(a.remarks, '') AS remarks,
            COALESCE(pl.pointsEarn, 0) AS pointsEarn, COALESCE(pl.reason, '') AS reason,
            e.eventTitle, e.eventDate, e.eventTime, e.eventVenue,
            COALESCE(c.ClubName, 'Unknown Club') AS ClubName
     FROM Attendance a
     JOIN Event e ON e.eventID = a.eventID
     LEFT JOIN Club c ON c.ClubID = e.ClubID
     LEFT JOIN PointLog pl ON pl.attendanceID = a.attendanceID
     WHERE a.studentID = ?
     ORDER BY a.checkInTime DESC"
);
mysqli_stmt_bind_param($recordsStmt, 's', $studentID);
mysqli_stmt_execute($recordsStmt);
$records = mysqli_stmt_get_result($recordsStmt);

$pageTitle  = 'Student Event Check-In';
$activePage = 'event_check_in';
?>
<!DOCTYPE html>
<html lang="en">
<head><?php include 'includes/head.php'; ?></head>
<body>
<div class="app">
    <?php include 'includes/sidebar_student.php'; ?>

    <main class="main-content">
        <h2>Student Event Check-In</h2>

        <?php if ($success): ?><div class="alert alert-success"><?= htmlspecialchars($success) ?></div><?php endif; ?>
        <?php if ($error): ?><div class="alert alert-danger"><?= htmlspecialchars($error) ?></div><?php endif; ?>

        <div class="alert alert-info">
            Use this page for <strong>digital check-in during the event</strong>. The committee can still verify or update your attendance status from their Manage Attendance page.
        </div>

        <div class="quick-actions">
            <a href="StudEventRegistration.php" class="btn btn-primary btn-sm">Register Event First</a>
            <a href="StudAttendanceDashboard.php" class="btn btn-secondary btn-sm">Attendance Dashboard</a>
            <a href="StudParticipationHistory.php" class="btn btn-secondary btn-sm">Participation History</a>
        </div>

        <div class="stats-grid">
            <div class="stat-card"><div class="stat-number"><?= $totalReady ?></div><div class="stat-label">Ready for Check-In</div></div>
            <div class="stat-card"><div class="stat-number"><?= $totalChecked ?></div><div class="stat-label">Checked-In Events</div></div>
            <div class="stat-card"><div class="stat-number"><?= $totalPoints ?></div><div class="stat-label">Total Points</div></div>
        </div>

        <div class="card">
            <h3>My Details for Attendance Record</h3>
            <div class="detail-grid detail-grid-three">
                <div><strong>Student Name</strong><br><?= htmlspecialchars($studentName) ?></div>
                <div><strong>Matric ID / Student ID</strong><br><?= htmlspecialchars($studentID) ?></div>
                <div><strong>Email</strong><br><?= htmlspecialchars($student['Email'] ?: '-') ?></div>
                <div><strong>Programme</strong><br><?= htmlspecialchars($student['Programme'] ?: '-') ?></div>
                <div><strong>Year</strong><br><?= htmlspecialchars($student['StudYear'] ?: '-') ?></div>
                <div><strong>Phone</strong><br><?= htmlspecialchars($student['Phone'] ?: '-') ?></div>
            </div>
        </div>

        <div class="card">
            <h3>Events Waiting for My Digital Check-In</h3>
            <table>
                <thead>
                    <tr>
                        <th>Event</th>
                        <th>Club</th>
                        <th>Date / Time</th>
                        <th>Venue</th>
                        <th>Attendance Status</th>
                        <th>Action</th>
                    </tr>
                </thead>
                <tbody>
                <?php if ($pendingEvents && mysqli_num_rows($pendingEvents) > 0): ?>
                    <?php while ($ev = mysqli_fetch_assoc($pendingEvents)): ?>
                        <tr>
                            <td><strong><?= htmlspecialchars($ev['eventTitle']) ?></strong><br><small><?= htmlspecialchars($ev['eventDesc'] ?? '') ?></small></td>
                            <td><?= htmlspecialchars($ev['ClubName']) ?></td>
                            <td><?= htmlspecialchars($ev['eventDate']) ?><br><small><?= htmlspecialchars(substr($ev['eventTime'], 0, 5)) ?></small></td>
                            <td><?= htmlspecialchars($ev['eventVenue']) ?></td>
                            <?php $checkInFormID = 'checkin_' . preg_replace('/[^A-Za-z0-9_\-]/', '_', $ev['eventID']); ?>
                            <td>
                                <select name="arrival_status" form="<?= htmlspecialchars($checkInFormID) ?>" class="compact-input">
                                    <option value="present">Present on time (+10)</option>
                                    <option value="late">Late arrival (+5)</option>
                                </select>
                            </td>
                            <td>
                                <form id="<?= htmlspecialchars($checkInFormID) ?>" method="post" action="StudEventCheckIn.php<?= $focusEventID !== '' ? '?event_id=' . urlencode($focusEventID) : '' ?>" class="inline-form">
                                    <input type="hidden" name="action" value="student_check_in">
                                    <input type="hidden" name="event_id" value="<?= htmlspecialchars($ev['eventID']) ?>">
                                    <button type="submit" class="btn btn-success btn-sm" onclick="return confirm('Submit digital check-in for <?= htmlspecialchars(addslashes($ev['eventTitle'])) ?>?')">Check In Now</button>
                                </form>
                            </td>
                        </tr>
                    <?php endwhile; ?>
                <?php else: ?>
                    <tr><td colspan="6" style="text-align:center; color:#999;">No confirmed event is waiting for check-in. Register for an event first, or your attendance may already be recorded.</td></tr>
                <?php endif; ?>
                </tbody>
            </table>
        </div>

        <div class="card">
            <h3>Table A: Attendance Point Rules</h3>
            <table>
                <thead>
                    <tr><th>Total Point</th><th>Enforcement Type</th></tr>
                </thead>
                <tbody>
                    <tr><td>Present on time</td><td>+10 points</td></tr>
                    <tr><td>Late arrival</td><td>+5 points</td></tr>
                    <tr><td>Absent without notice</td><td>-10 points</td></tr>
                    <tr><td>Volunteer/helper in the event</td><td>+5 points</td></tr>
                </tbody>
            </table>
        </div>

        <div class="card">
            <h3>My Check-In / Attendance Records</h3>
            <table>
                <thead>
                    <tr>
                        <th>Student</th>
                        <th>Event</th>
                        <th>Event Date / Time</th>
                        <th>Date & Time of Attendance</th>
                        <th>Status</th>
                        <th>Check-In Method</th>
                        <th>Points</th>
                    </tr>
                </thead>
                <tbody>
                <?php if ($records && mysqli_num_rows($records) > 0): ?>
                    <?php while ($row = mysqli_fetch_assoc($records)): ?>
                        <tr>
                            <td><strong><?= htmlspecialchars($studentName) ?></strong><br><small><?= htmlspecialchars($studentID) ?></small></td>
                            <td><strong><?= htmlspecialchars($row['eventTitle']) ?></strong><br><small><?= htmlspecialchars($row['ClubName']) ?></small></td>
                            <td><?= htmlspecialchars($row['eventDate']) ?><br><small><?= htmlspecialchars(substr($row['eventTime'], 0, 5)) ?> at <?= htmlspecialchars($row['eventVenue']) ?></small></td>
                            <td><?= htmlspecialchars($row['checkInTime']) ?></td>
                            <td><span class="badge <?= status_badge($row['AttendanceStatus']) ?>"><?= htmlspecialchars(attendance_status_label($row['AttendanceStatus'])) ?></span></td>
                            <td>
                                <?= htmlspecialchars($row['checkInMethod']) ?>
                                <?php if ((int)$row['volunteerBonus'] === 1): ?>
                                    <br><span class="badge badge-active">Volunteer +5</span>
                                <?php endif; ?>
                            </td>
                            <td><strong><?= (int)$row['pointsEarn'] ?></strong><br><small><?= htmlspecialchars($row['reason'] ?: '-') ?></small></td>
                        </tr>
                    <?php endwhile; ?>
                <?php else: ?>
                    <tr><td colspan="7" style="text-align:center; color:#999;">No check-in record yet.</td></tr>
                <?php endif; ?>
                </tbody>
            </table>
        </div>
    </main>
</div>
</body>
</html>
