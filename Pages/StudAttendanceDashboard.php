<?php
// ================================================================
//  StudAttendanceDashboard.php
//  Module 4 — Student attendance dashboard with points, ranking,
//  recognition status, attendance records and Table A point rules.
// ================================================================

session_start();
if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'student') {
    header('Location: login.php');
    exit();
}

require_once 'DB_connection.php';
$userID = $_SESSION['UserID'];

// Get logged-in student profile and sidebar photo.
$stmt = mysqli_prepare($link, 'SELECT StudentID, StudentName, totalPoints, Studphoto FROM Student WHERE UserID = ? LIMIT 1');
mysqli_stmt_bind_param($stmt, 's', $userID);
mysqli_stmt_execute($stmt);
$student = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
$sidebarUser = ['Studphoto' => $student['Studphoto'] ?? ''];

if (!$student) {
    die('Student profile not found. Please contact administrator.');
}

$studentID = $student['StudentID'];
$studentName = $student['StudentName'];

function recognition_status(int $points): string
{
    if ($points < 20) return 'Warning / Reminder to participate more';
    if ($points <= 49) return 'Eligible for participation certificate';
    if ($points <= 79) return 'Eligible for active student award / bonus points';
    return 'Outstanding participant; eligible for leadership award / priority in event registration';
}

function recognition_badge_class(int $points): string
{
    if ($points < 20) return 'badge-inactive';
    if ($points <= 49) return 'badge-pending';
    return 'badge-active';
}

function attendance_label(?string $status): string
{
    $status = strtolower((string)$status);
    if ($status === 'present') return 'Present on time';
    if ($status === 'late') return 'Late arrival';
    if ($status === 'absent') return 'Absent without notice';
    return 'Not marked yet';
}

function attendance_badge_class(?string $status): string
{
    $status = strtolower((string)$status);
    if ($status === 'present') return 'badge-active';
    if ($status === 'late') return 'badge-pending';
    if ($status === 'absent') return 'badge-inactive';
    return 'badge-cancelled';
}

// Recalculate current student's points from PointLog so the dashboard is always accurate.
$recalc = mysqli_prepare($link,
    'UPDATE Student
     SET totalPoints = (SELECT COALESCE(SUM(pointsEarn), 0) FROM PointLog WHERE studentID = ?)
     WHERE StudentID = ?'
);
mysqli_stmt_bind_param($recalc, 'ss', $studentID, $studentID);
mysqli_stmt_execute($recalc);

$totalStmt = mysqli_prepare($link, 'SELECT totalPoints FROM Student WHERE StudentID = ? LIMIT 1');
mysqli_stmt_bind_param($totalStmt, 's', $studentID);
mysqli_stmt_execute($totalStmt);
$totalRow = mysqli_fetch_assoc(mysqli_stmt_get_result($totalStmt));
$totalPoints = (int)($totalRow['totalPoints'] ?? 0);

// Ranking: 1 + number of students with more points.
$rankStmt = mysqli_prepare($link, 'SELECT COUNT(*) + 1 AS rank_no FROM Student WHERE totalPoints > ?');
mysqli_stmt_bind_param($rankStmt, 'i', $totalPoints);
mysqli_stmt_execute($rankStmt);
$rankRow = mysqli_fetch_assoc(mysqli_stmt_get_result($rankStmt));
$rankNo = (int)($rankRow['rank_no'] ?? 1);

$totalStudentsRow = mysqli_fetch_assoc(mysqli_query($link, 'SELECT COUNT(*) AS total_students FROM Student'));
$totalStudents = (int)($totalStudentsRow['total_students'] ?? 0);

// Registration count.
$registeredStmt = mysqli_prepare($link,
    "SELECT COUNT(*) AS total_registered
     FROM Registration
     WHERE studentID = ? AND registrationStatus IN ('confirmed', 'waiting')"
);
mysqli_stmt_bind_param($registeredStmt, 's', $studentID);
mysqli_stmt_execute($registeredStmt);
$registeredRow = mysqli_stmt_get_result($registeredStmt);
$registeredData = mysqli_fetch_assoc($registeredRow);
$totalRegistered = (int)($registeredData['total_registered'] ?? 0);

// Attendance status summary.
$summaryStmt = mysqli_prepare($link,
    "SELECT
        COUNT(*) AS total_marked,
        SUM(CASE WHEN LOWER(AttendanceStatus) = 'present' THEN 1 ELSE 0 END) AS present_count,
        SUM(CASE WHEN LOWER(AttendanceStatus) = 'late' THEN 1 ELSE 0 END) AS late_count,
        SUM(CASE WHEN LOWER(AttendanceStatus) = 'absent' THEN 1 ELSE 0 END) AS absent_count,
        SUM(CASE WHEN volunteerBonus = 1 THEN 1 ELSE 0 END) AS volunteer_count
     FROM Attendance
     WHERE studentID = ?"
);
mysqli_stmt_bind_param($summaryStmt, 's', $studentID);
mysqli_stmt_execute($summaryStmt);
$summaryResult = mysqli_stmt_get_result($summaryStmt);
$summary = mysqli_fetch_assoc($summaryResult) ?: [];
$totalMarked = (int)($summary['total_marked'] ?? 0);
$presentCount = (int)($summary['present_count'] ?? 0);
$lateCount = (int)($summary['late_count'] ?? 0);
$absentCount = (int)($summary['absent_count'] ?? 0);
$volunteerCount = (int)($summary['volunteer_count'] ?? 0);
$attendanceRate = $totalRegistered > 0 ? round((($presentCount + $lateCount) / $totalRegistered) * 100, 1) : 0;

// Upcoming confirmed registrations that committee has not marked yet.
$pendingStmt = mysqli_prepare($link,
    "SELECT e.eventTitle, e.eventDate, e.eventTime, e.eventVenue, c.ClubName, r.registrationStatus
     FROM Registration r
     JOIN Event e ON e.eventID = r.eventID
     JOIN Club c ON c.ClubID = e.ClubID
     LEFT JOIN Attendance a ON a.eventID = r.eventID AND a.studentID = r.studentID
     WHERE r.studentID = ?
       AND r.registrationStatus = 'confirmed'
       AND a.attendanceID IS NULL
       AND LOWER(e.eventStatus) IN ('upcoming', 'ongoing')
     ORDER BY e.eventDate ASC, e.eventTime ASC
     LIMIT 5"
);
mysqli_stmt_bind_param($pendingStmt, 's', $studentID);
mysqli_stmt_execute($pendingStmt);
$pendingEvents = mysqli_stmt_get_result($pendingStmt);

// All registrations joined with attendance and points. This is the student's attendance dashboard table.
$recordStmt = mysqli_prepare($link,
    "SELECT r.registrationStatus, r.registrationDate,
            e.eventTitle, e.eventDate, e.eventTime, e.eventVenue, e.eventStatus,
            c.ClubName,
            a.checkInTime, a.AttendanceStatus, COALESCE(a.checkInMethod, 'Digital check-in') AS checkInMethod, COALESCE(a.volunteerBonus, 0) AS volunteerBonus,
            COALESCE(a.remarks, '') AS remarks,
            COALESCE(pl.pointsEarn, 0) AS pointsEarn,
            COALESCE(pl.reason, '') AS reason
     FROM Registration r
     JOIN Event e ON e.eventID = r.eventID
     JOIN Club c ON c.ClubID = e.ClubID
     LEFT JOIN Attendance a ON a.eventID = r.eventID AND a.studentID = r.studentID
     LEFT JOIN PointLog pl ON pl.attendanceID = a.attendanceID
     WHERE r.studentID = ?
     ORDER BY e.eventDate DESC, e.eventTime DESC"
);
mysqli_stmt_bind_param($recordStmt, 's', $studentID);
mysqli_stmt_execute($recordStmt);
$attendanceRecords = mysqli_stmt_get_result($recordStmt);

$pageTitle  = 'Student Attendance Dashboard';
$activePage = 'attendance_dashboard';
?>
<!DOCTYPE html>
<html lang="en">
<head><?php include 'includes/head.php'; ?></head>
<body>
<div class="app">
    <?php include 'includes/sidebar_student.php'; ?>

    <main class="main-content">
        <h2>Attendance Dashboard</h2>

        <div class="quick-actions">
            <a href="StudEventRegistration.php" class="btn btn-primary btn-sm">Register Event</a>
            <a href="StudEventCheckIn.php" class="btn btn-success btn-sm">Event Check-In</a>
            <a href="StudParticipationHistory.php" class="btn btn-secondary btn-sm">Participation History</a>
            <a href="studDash.php" class="btn btn-secondary btn-sm">Student Dashboard</a>
        </div>

        <div class="stats-grid">
            <div class="stat-card">
                <div class="stat-number"><?= $totalPoints ?></div>
                <div class="stat-label">Total Points</div>
            </div>
            <div class="stat-card">
                <div class="stat-number">#<?= $rankNo ?></div>
                <div class="stat-label">Ranking of <?= $totalStudents ?> Students</div>
            </div>
            <div class="stat-card">
                <div class="stat-number"><?= $attendanceRate ?>%</div>
                <div class="stat-label">Attendance Rate</div>
            </div>
            <div class="stat-card">
                <div class="stat-number"><?= $totalRegistered ?></div>
                <div class="stat-label">Registered Events</div>
            </div>
            <div class="stat-card stat-card-wide-label">
                <div class="stat-number stat-number-text">
                    <span class="badge <?= recognition_badge_class($totalPoints) ?>"><?= htmlspecialchars(recognition_status($totalPoints)) ?></span>
                </div>
                <div class="stat-label">Current Recognition Status</div>
            </div>
        </div>

        <div class="dashboard-grid">
            <div class="card">
                <h3>My Attendance Summary</h3>
                <div class="distribution-list">
                    <?php
                    $items = [
                        ['Present on time', $presentCount, 'badge-active'],
                        ['Late arrival', $lateCount, 'badge-pending'],
                        ['Absent without notice', $absentCount, 'badge-inactive'],
                        ['Volunteer/helper bonus', $volunteerCount, 'badge-active'],
                    ];
                    $maxCount = max(1, $presentCount, $lateCount, $absentCount, $volunteerCount);
                    foreach ($items as [$label, $count, $badgeClass]):
                        $width = min(100, round(($count / $maxCount) * 100));
                    ?>
                    <div class="distribution-item">
                        <div class="distribution-label">
                            <strong><?= htmlspecialchars($label) ?></strong>
                            <span class="badge <?= $badgeClass ?>"><?= (int)$count ?></span>
                        </div>
                        <div class="distribution-track"><div class="distribution-bar" style="width: <?= $width ?>%;"></div></div>
                    </div>
                    <?php endforeach; ?>
                </div>
            </div>

            <div class="card">
                <h3>Table A. Point Rules</h3>
                <table>
                    <thead>
                        <tr><th>Total point</th><th>Enforcement type</th></tr>
                    </thead>
                    <tbody>
                        <tr><td>Present on time</td><td><strong>+10 points</strong></td></tr>
                        <tr><td>Late arrival</td><td><strong>+5 points</strong></td></tr>
                        <tr><td>Absent without notice</td><td><strong>-10 points</strong></td></tr>
                        <tr><td>Volunteer/helper in the event</td><td><strong>+5 points</strong></td></tr>
                    </tbody>
                </table>
            </div>
        </div>

        <div class="card">
            <h3>Events Waiting for Attendance Check-in</h3>
            <table>
                <thead>
                    <tr>
                        <th>Event</th>
                        <th>Club</th>
                        <th>Date / Time</th>
                        <th>Venue</th>
                        <th>Status</th>
                    </tr>
                </thead>
                <tbody>
                <?php if ($pendingEvents && mysqli_num_rows($pendingEvents) > 0): ?>
                    <?php while ($p = mysqli_fetch_assoc($pendingEvents)): ?>
                        <tr>
                            <td><strong><?= htmlspecialchars($p['eventTitle']) ?></strong></td>
                            <td><?= htmlspecialchars($p['ClubName']) ?></td>
                            <td><?= htmlspecialchars($p['eventDate']) ?> <?= htmlspecialchars(substr($p['eventTime'], 0, 5)) ?></td>
                            <td><?= htmlspecialchars($p['eventVenue']) ?></td>
                            <td><span class="badge badge-pending">Registered / Not marked yet</span></td>
                        </tr>
                    <?php endwhile; ?>
                <?php else: ?>
                    <tr><td colspan="5" style="text-align:center; color:#999;">No pending attendance check-in.</td></tr>
                <?php endif; ?>
                </tbody>
            </table>
        </div>

        <div class="card">
            <h3>Attendance Records & Points</h3>
            <table>
                <thead>
                    <tr>
                        <th>Event</th>
                        <th>Club</th>
                        <th>Event Date</th>
                        <th>Registration</th>
                        <th>Attendance Status</th>
                        <th>Date & Time of Attendance</th>
                        <th>Check-in Method</th>
                        <th>Volunteer</th>
                        <th>Points</th>
                        <th>Remarks</th>
                    </tr>
                </thead>
                <tbody>
                <?php if ($attendanceRecords && mysqli_num_rows($attendanceRecords) > 0): ?>
                    <?php while ($r = mysqli_fetch_assoc($attendanceRecords)): ?>
                        <tr>
                            <td><strong><?= htmlspecialchars($r['eventTitle']) ?></strong><br><small><?= htmlspecialchars($r['eventVenue']) ?></small></td>
                            <td><?= htmlspecialchars($r['ClubName']) ?></td>
                            <td><?= htmlspecialchars($r['eventDate']) ?> <?= htmlspecialchars(substr($r['eventTime'], 0, 5)) ?></td>
                            <td><span class="badge badge-active"><?= htmlspecialchars(ucfirst($r['registrationStatus'])) ?></span></td>
                            <td><span class="badge <?= attendance_badge_class($r['AttendanceStatus']) ?>"><?= htmlspecialchars(attendance_label($r['AttendanceStatus'])) ?></span></td>
                            <td><?= htmlspecialchars($r['checkInTime'] ?: '-') ?></td>
                            <td><?= htmlspecialchars($r['checkInMethod'] ?? 'Digital check-in') ?></td>
                            <td><?= ((int)$r['volunteerBonus'] === 1) ? '<span class="badge badge-active">+5 points</span>' : '-' ?></td>
                            <td><strong><?= (int)$r['pointsEarn'] ?></strong></td>
                            <td><?= htmlspecialchars($r['remarks'] ?: $r['reason'] ?: '-') ?></td>
                        </tr>
                    <?php endwhile; ?>
                <?php else: ?>
                    <tr><td colspan="10" style="text-align:center; color:#999;">No event registration or attendance record yet.</td></tr>
                <?php endif; ?>
                </tbody>
            </table>
        </div>

        <div class="card">
            <h3>Table B. Point-Based Evaluation</h3>
            <table>
                <thead>
                    <tr>
                        <th>Total point</th>
                        <th>Student Recognition Enforcement</th>
                    </tr>
                </thead>
                <tbody>
                    <tr><td>Less than 20</td><td>Warning / Reminder to participate more</td></tr>
                    <tr><td>20–49</td><td>Eligible for participation certificate</td></tr>
                    <tr><td>50–79</td><td>Eligible for active student award / bonus points</td></tr>
                    <tr><td>80 and above</td><td>Outstanding participant; eligible for leadership award / priority in event registration</td></tr>
                </tbody>
            </table>
        </div>
    </main>
</div>
</body>
</html>
