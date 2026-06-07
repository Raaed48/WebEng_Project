<?php
// ================================================================
//  StudParticipationHistory.php
//  Module 4 — Student views participation history, total points and ranking.
// ================================================================

session_start();
if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'student') {
    header('Location: login.php');
    exit();
}

require_once 'DB_connection.php';
$userID = $_SESSION['UserID'];

// Sidebar profile photo and student details
$stmt = mysqli_prepare($link, 'SELECT StudentID, StudentName, totalPoints, Studphoto FROM Student WHERE UserID = ? LIMIT 1');
mysqli_stmt_bind_param($stmt, 's', $userID);
mysqli_stmt_execute($stmt);
$student = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
$sidebarUser = ['Studphoto' => $student['Studphoto'] ?? ''];

if (!$student) {
    die('Student profile not found. Please contact administrator.');
}

$studentID = $student['StudentID'];
$totalPoints = (int)($student['totalPoints'] ?? 0);

function recognition_status(int $points): string
{
    if ($points < 20) return 'Warning / Reminder to participate more';
    if ($points <= 49) return 'Eligible for participation certificate';
    if ($points <= 79) return 'Eligible for active student award / bonus points';
    return 'Outstanding participant / leadership award priority';
}

function recognition_badge(int $points): string
{
    if ($points < 20) return 'badge-inactive';
    if ($points <= 49) return 'badge-pending';
    return 'badge-active';
}

function attendance_status_label(string $status): string
{
    $status = strtolower($status);
    if ($status === 'present') return 'Present on time';
    if ($status === 'late') return 'Late arrival';
    if ($status === 'absent') return 'Absent without notice';
    return ucfirst($status);
}

function status_badge(string $status): string
{
    $status = strtolower($status);
    if ($status === 'present') return 'badge-active';
    if ($status === 'late') return 'badge-pending';
    if ($status === 'absent') return 'badge-inactive';
    return 'badge-cancelled';
}

// Recalculate current student's total points to keep it accurate.
$recalc = mysqli_prepare($link,
    'UPDATE Student
     SET totalPoints = (SELECT COALESCE(SUM(pointsEarn), 0) FROM PointLog WHERE studentID = ?)
     WHERE StudentID = ?'
);
mysqli_stmt_bind_param($recalc, 'ss', $studentID, $studentID);
mysqli_stmt_execute($recalc);

$stmt = mysqli_prepare($link, 'SELECT totalPoints FROM Student WHERE StudentID = ? LIMIT 1');
mysqli_stmt_bind_param($stmt, 's', $studentID);
mysqli_stmt_execute($stmt);
$row = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
$totalPoints = (int)($row['totalPoints'] ?? 0);

// Ranking: 1 + number of students with more total points.
$rankStmt = mysqli_prepare($link, 'SELECT COUNT(*) + 1 AS rank_no FROM Student WHERE totalPoints > ?');
mysqli_stmt_bind_param($rankStmt, 'i', $totalPoints);
mysqli_stmt_execute($rankStmt);
$rankRow = mysqli_fetch_assoc(mysqli_stmt_get_result($rankStmt));
$rankNo = (int)($rankRow['rank_no'] ?? 1);

$countStmt = mysqli_query($link, 'SELECT COUNT(*) AS total_students FROM Student');
$countRow = mysqli_fetch_assoc($countStmt);
$totalStudents = (int)($countRow['total_students'] ?? 0);

$historyStmt = mysqli_prepare($link,
    "SELECT e.eventTitle, e.eventDate, e.eventTime, e.eventVenue, c.ClubName,
            a.checkInTime, a.AttendanceStatus, COALESCE(a.checkInMethod, 'Digital check-in') AS checkInMethod, COALESCE(a.volunteerBonus, 0) AS volunteerBonus,
            COALESCE(a.remarks, '') AS remarks, COALESCE(pl.pointsEarn, 0) AS pointsEarn,
            COALESCE(pl.reason, '') AS reason
     FROM Attendance a
     JOIN Event e ON e.eventID = a.eventID
     JOIN Club c ON c.ClubID = e.ClubID
     LEFT JOIN PointLog pl ON pl.attendanceID = a.attendanceID
     WHERE a.studentID = ?
     ORDER BY a.checkInTime DESC, e.eventDate DESC"
);
mysqli_stmt_bind_param($historyStmt, 's', $studentID);
mysqli_stmt_execute($historyStmt);
$historyResult = mysqli_stmt_get_result($historyStmt);

$pageTitle  = 'Participation History';
$activePage = 'participation_history';
?>
<!DOCTYPE html>
<html lang="en">
<head><?php include 'includes/head.php'; ?></head>
<body>
<div class="app">
    <?php include 'includes/sidebar_student.php'; ?>

    <main class="main-content">
        <h2>My Participation & Points</h2>

        <div class="quick-actions">
            <a href="StudAttendanceDashboard.php" class="btn btn-primary btn-sm">Attendance Dashboard</a>
            <a href="StudEventRegistration.php" class="btn btn-secondary btn-sm">Event Registration</a>
            <a href="studDash.php" class="btn btn-secondary btn-sm">Student Dashboard</a>
        </div>

        <div class="stats-grid">
            <div class="stat-card"><div class="stat-number"><?= $totalPoints ?></div><div class="stat-label">Total Points</div></div>
            <div class="stat-card"><div class="stat-number">#<?= $rankNo ?></div><div class="stat-label">Ranking of <?= $totalStudents ?> Students</div></div>
            <div class="stat-card stat-card-wide-label">
                <div class="stat-number stat-number-text"><?= htmlspecialchars(recognition_status($totalPoints)) ?></div>
                <div class="stat-label">Recognition Status</div>
            </div>
        </div>

        <div class="card">
            <h3>Point-Based Evaluation</h3>
            <table>
                <caption>Table B. Point-Based Evaluation</caption>
                <thead>
                    <tr>
                        <th>Total point</th>
                        <th>Student Recognition Enforcement</th>
                    </tr>
                </thead>
                <tbody>
                    <tr><td>Less than 20</td><td><span class="badge badge-inactive">Warning / Reminder to participate more</span></td></tr>
                    <tr><td>20–49</td><td><span class="badge badge-pending">Eligible for participation certificate</span></td></tr>
                    <tr><td>50–79</td><td><span class="badge badge-active">Eligible for active student award / bonus points</span></td></tr>
                    <tr><td>80 and above</td><td><span class="badge badge-active">Outstanding participant; eligible for leadership award / priority in event registration</span></td></tr>
                </tbody>
            </table>
        </div>

        <div class="card">
            <h3>Participation History</h3>
            <table>
                <thead>
                    <tr>
                        <th>Event</th>
                        <th>Club</th>
                        <th>Event Date</th>
                        <th>Date & Time of Attendance</th>
                        <th>Check-in Method</th>
                        <th>Status</th>
                        <th>Volunteer</th>
                        <th>Points</th>
                        <th>Remarks</th>
                    </tr>
                </thead>
                <tbody>
                <?php if ($historyResult && mysqli_num_rows($historyResult) > 0): ?>
                    <?php while ($h = mysqli_fetch_assoc($historyResult)): ?>
                        <tr>
                            <td><strong><?= htmlspecialchars($h['eventTitle']) ?></strong><br><small><?= htmlspecialchars($h['eventVenue']) ?></small></td>
                            <td><?= htmlspecialchars($h['ClubName']) ?></td>
                            <td><?= htmlspecialchars($h['eventDate']) ?> <?= htmlspecialchars(substr($h['eventTime'], 0, 5)) ?></td>
                            <td><?= htmlspecialchars($h['checkInTime']) ?></td>
                            <td><?= htmlspecialchars($h['checkInMethod'] ?? 'Digital check-in') ?></td>
                            <td><span class="badge <?= status_badge($h['AttendanceStatus']) ?>"><?= htmlspecialchars(attendance_status_label($h['AttendanceStatus'])) ?></span></td>
                            <td><?= ((int)$h['volunteerBonus'] === 1) ? '<span class="badge badge-active">Volunteer/helper +5 points</span>' : '-' ?></td>
                            <td><strong><?= (int)$h['pointsEarn'] ?></strong></td>
                            <td><?= htmlspecialchars($h['remarks'] ?: $h['reason'] ?: '-') ?></td>
                        </tr>
                    <?php endwhile; ?>
                <?php else: ?>
                    <tr><td colspan="9" style="text-align:center; color:#999;">No attendance record yet.</td></tr>
                <?php endif; ?>
                </tbody>
            </table>
        </div>
    </main>
</div>
</body>
</html>
