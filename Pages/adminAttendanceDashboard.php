<?php
// ================================================================
//  adminAttendanceDashboard.php
//  Module 4 — Admin participation and attendance dashboard.
// ================================================================

session_start();
if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'admin') {
    header('Location: login.php');
    exit();
}

require_once 'DB_connection.php';

function recognition_status(int $points): string
{
    if ($points < 20) return 'Warning / Reminder';
    if ($points <= 49) return 'Participation certificate';
    if ($points <= 79) return 'Active student award / bonus points';
    return 'Outstanding participant / leadership award priority';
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

$clubFilter = trim($_GET['club_id'] ?? '');
$eventFilter = trim($_GET['event_id'] ?? '');

$clubs = [];
$clubRes = mysqli_query($link, 'SELECT ClubID, ClubName FROM Club ORDER BY ClubName ASC');
while ($row = mysqli_fetch_assoc($clubRes)) { $clubs[] = $row; }

$events = [];
$eventSql = 'SELECT eventID, eventTitle FROM Event';
if ($clubFilter !== '') {
    $safeClub = mysqli_real_escape_string($link, $clubFilter);
    $eventSql .= " WHERE ClubID = '$safeClub'";
}
$eventSql .= ' ORDER BY eventDate DESC, eventTime DESC';
$eventRes = mysqli_query($link, $eventSql);
while ($row = mysqli_fetch_assoc($eventRes)) { $events[] = $row; }

$where = [];
$params = [];
$types = '';
if ($clubFilter !== '') { $where[] = 'e.ClubID = ?'; $params[] = $clubFilter; $types .= 's'; }
if ($eventFilter !== '') { $where[] = 'e.eventID = ?'; $params[] = $eventFilter; $types .= 's'; }
$whereSql = $where ? ('WHERE ' . implode(' AND ', $where)) : '';

function prepare_with_filters(mysqli $link, string $sql, string $types, array $params): mysqli_stmt
{
    $stmt = mysqli_prepare($link, $sql);
    if ($types !== '') {
        if (count($params) === 1) {
            mysqli_stmt_bind_param($stmt, $types, $params[0]);
        } elseif (count($params) === 2) {
            mysqli_stmt_bind_param($stmt, $types, $params[0], $params[1]);
        }
    }
    mysqli_stmt_execute($stmt);
    return $stmt;
}

// Main statistics
$statsSql = "SELECT
        COUNT(DISTINCT e.eventID) AS totalEvents,
        COUNT(DISTINCT CASE WHEN a.attendanceID IS NOT NULL THEN a.eventID END) AS conductedEvents,
        COUNT(DISTINCT r.registrationID) AS totalConfirmed,
        COUNT(DISTINCT a.attendanceID) AS totalAttendance,
        SUM(CASE WHEN a.AttendanceStatus = 'present' THEN 1 ELSE 0 END) AS presentCount,
        SUM(CASE WHEN a.AttendanceStatus = 'late' THEN 1 ELSE 0 END) AS lateCount,
        SUM(CASE WHEN a.AttendanceStatus = 'absent' THEN 1 ELSE 0 END) AS absentCount,
        SUM(CASE WHEN COALESCE(a.volunteerBonus, 0) = 1 THEN 1 ELSE 0 END) AS volunteerCount,
        COALESCE(SUM(pl.pointsEarn), 0) AS totalPoints
    FROM Event e
    LEFT JOIN Registration r ON r.eventID = e.eventID AND r.registrationStatus = 'confirmed'
    LEFT JOIN Attendance a ON a.eventID = e.eventID
    LEFT JOIN PointLog pl ON pl.attendanceID = a.attendanceID
    $whereSql";
$statsStmt = prepare_with_filters($link, $statsSql, $types, $params);
$stats = mysqli_fetch_assoc(mysqli_stmt_get_result($statsStmt));
$totalConfirmed = (int)($stats['totalConfirmed'] ?? 0);
$totalAttendance = (int)($stats['totalAttendance'] ?? 0);
$attended = (int)($stats['presentCount'] ?? 0) + (int)($stats['lateCount'] ?? 0);
$attendanceRate = $totalConfirmed > 0 ? round(($attended / $totalConfirmed) * 100, 1) : 0;

// Event summary report
$eventSummarySql = "SELECT e.eventID, e.eventTitle, e.eventDate, c.ClubName,
        COUNT(DISTINCT r.registrationID) AS registeredCount,
        COUNT(DISTINCT a.attendanceID) AS recordedCount,
        SUM(CASE WHEN a.AttendanceStatus = 'present' THEN 1 ELSE 0 END) AS presentCount,
        SUM(CASE WHEN a.AttendanceStatus = 'late' THEN 1 ELSE 0 END) AS lateCount,
        SUM(CASE WHEN a.AttendanceStatus = 'absent' THEN 1 ELSE 0 END) AS absentCount,
        SUM(CASE WHEN COALESCE(a.volunteerBonus, 0) = 1 THEN 1 ELSE 0 END) AS volunteerCount,
        COALESCE(SUM(pl.pointsEarn), 0) AS pointsAwarded
    FROM Event e
    JOIN Club c ON c.ClubID = e.ClubID
    LEFT JOIN Registration r ON r.eventID = e.eventID AND r.registrationStatus = 'confirmed'
    LEFT JOIN Attendance a ON a.eventID = e.eventID
    LEFT JOIN PointLog pl ON pl.attendanceID = a.attendanceID
    $whereSql
    GROUP BY e.eventID, e.eventTitle, e.eventDate, c.ClubName
    ORDER BY e.eventDate DESC";
$eventSummaryStmt = prepare_with_filters($link, $eventSummarySql, $types, $params);
$eventSummary = mysqli_stmt_get_result($eventSummaryStmt);

// Student participation join report
$studentReportSql = "SELECT s.StudentID, s.StudentName, s.totalPoints, e.eventTitle, c.ClubName,
        a.checkInTime, a.AttendanceStatus, COALESCE(a.checkInMethod, 'Digital check-in') AS checkInMethod, COALESCE(a.volunteerBonus, 0) AS volunteerBonus,
        COALESCE(pl.pointsEarn, 0) AS pointsEarn
    FROM Attendance a
    JOIN Student s ON s.StudentID = a.studentID
    JOIN Event e ON e.eventID = a.eventID
    JOIN Club c ON c.ClubID = e.ClubID
    LEFT JOIN PointLog pl ON pl.attendanceID = a.attendanceID
    $whereSql
    ORDER BY a.checkInTime DESC
    LIMIT 100";
$studentReportStmt = prepare_with_filters($link, $studentReportSql, $types, $params);
$studentReport = mysqli_stmt_get_result($studentReportStmt);

// Top students
$topStudents = mysqli_query($link,
    "SELECT StudentID, StudentName, totalPoints
     FROM Student
     ORDER BY totalPoints DESC, StudentName ASC
     LIMIT 5"
);

// Most active clubs
$topClubsSql = "SELECT c.ClubName, COUNT(DISTINCT a.attendanceID) AS attendanceCount, COALESCE(SUM(pl.pointsEarn), 0) AS pointsAwarded
    FROM Club c
    JOIN Event e ON e.ClubID = c.ClubID
    LEFT JOIN Attendance a ON a.eventID = e.eventID
    LEFT JOIN PointLog pl ON pl.attendanceID = a.attendanceID
    GROUP BY c.ClubID, c.ClubName
    ORDER BY attendanceCount DESC, pointsAwarded DESC
    LIMIT 5";
$topClubs = mysqli_query($link, $topClubsSql);

$pageTitle  = 'Attendance Dashboard';
$activePage = 'attendance_dashboard';
?>
<!DOCTYPE html>
<html lang="en">
<head><?php include 'includes/head.php'; ?></head>
<body>
<div class="app">
    <?php include 'includes/sidebar_admin.php'; ?>

    <main class="main-content">
        <h2>Participation & Attendance Dashboard</h2>

        <div class="quick-actions">
            <a href="adminEventDashboard.php" class="btn btn-secondary btn-sm">Event Dashboard</a>
            <a href="adminDash.php" class="btn btn-secondary btn-sm">Admin Dashboard</a>
        </div>

        <div class="form-card form-card-wide">
            <h3>Filter Dashboard</h3>
            <form method="get" action="adminAttendanceDashboard.php">
                <div class="form-row">
                    <div class="form-group">
                        <label for="club_id">Club</label>
                        <select id="club_id" name="club_id">
                            <option value="">All clubs</option>
                            <?php foreach ($clubs as $club): ?>
                                <option value="<?= htmlspecialchars($club['ClubID']) ?>" <?= $clubFilter === $club['ClubID'] ? 'selected' : '' ?>><?= htmlspecialchars($club['ClubName']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label for="event_id">Event</label>
                        <select id="event_id" name="event_id">
                            <option value="">All events</option>
                            <?php foreach ($events as $ev): ?>
                                <option value="<?= htmlspecialchars($ev['eventID']) ?>" <?= $eventFilter === $ev['eventID'] ? 'selected' : '' ?>><?= htmlspecialchars($ev['eventTitle']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group" style="flex:0 0 auto;">
                        <label>&nbsp;</label>
                        <button type="submit" class="btn btn-primary">Apply Filter</button>
                    </div>
                </div>
            </form>
        </div>

        <div class="stats-grid">
            <div class="stat-card"><div class="stat-number"><?= (int)$stats['conductedEvents'] ?></div><div class="stat-label">Events With Attendance</div></div>
            <div class="stat-card"><div class="stat-number"><?= $totalAttendance ?></div><div class="stat-label">Attendance Records</div></div>
            <div class="stat-card"><div class="stat-number"><?= $attendanceRate ?>%</div><div class="stat-label">Attendance Rate</div></div>
            <div class="stat-card"><div class="stat-number"><?= (int)$stats['volunteerCount'] ?></div><div class="stat-label">Volunteer / Helper Count</div></div>
            <div class="stat-card"><div class="stat-number"><?= (int)$stats['totalPoints'] ?></div><div class="stat-label">Total Points Awarded</div></div>
        </div>

        <div class="dashboard-grid">
            <div class="card">
                <h3>Top Active Students</h3>
                <table>
                    <thead><tr><th>Student</th><th>Total Points</th><th>Recognition</th></tr></thead>
                    <tbody>
                    <?php if ($topStudents && mysqli_num_rows($topStudents) > 0): ?>
                        <?php while ($s = mysqli_fetch_assoc($topStudents)): ?>
                            <tr>
                                <td><strong><?= htmlspecialchars($s['StudentName']) ?></strong><br><small><?= htmlspecialchars($s['StudentID']) ?></small></td>
                                <td><?= (int)$s['totalPoints'] ?></td>
                                <td><?= htmlspecialchars(recognition_status((int)$s['totalPoints'])) ?></td>
                            </tr>
                        <?php endwhile; ?>
                    <?php else: ?>
                        <tr><td colspan="3" style="text-align:center; color:#999;">No students found.</td></tr>
                    <?php endif; ?>
                    </tbody>
                </table>
            </div>

            <div class="card">
                <h3>Most Active Clubs</h3>
                <div class="distribution-list">
                <?php if ($topClubs && mysqli_num_rows($topClubs) > 0): ?>
                    <?php while ($c = mysqli_fetch_assoc($topClubs)): ?>
                        <?php $width = min(100, ((int)$c['attendanceCount'] * 10)); ?>
                        <div class="distribution-item">
                            <div class="distribution-label"><strong><?= htmlspecialchars($c['ClubName']) ?></strong><span><?= (int)$c['attendanceCount'] ?> records</span></div>
                            <div class="distribution-track"><div class="distribution-bar" style="width: <?= $width ?>%;"></div></div>
                            <small><?= (int)$c['pointsAwarded'] ?> points awarded</small>
                        </div>
                    <?php endwhile; ?>
                <?php else: ?>
                    <p class="muted-text">No club attendance data yet.</p>
                <?php endif; ?>
                </div>
            </div>
        </div>

        <div class="card">
            <h3>Report 1: Attendance Summary by Event</h3>
            <table>
                <thead>
                    <tr>
                        <th>Event</th>
                        <th>Club</th>
                        <th>Registered</th>
                        <th>Recorded</th>
                        <th>Present on time</th>
                        <th>Late arrival</th>
                        <th>Absent without notice</th>
                        <th>Volunteer/helper</th>
                        <th>Rate</th>
                        <th>Points</th>
                    </tr>
                </thead>
                <tbody>
                <?php if ($eventSummary && mysqli_num_rows($eventSummary) > 0): ?>
                    <?php while ($ev = mysqli_fetch_assoc($eventSummary)): ?>
                        <?php
                            $registered = (int)$ev['registeredCount'];
                            $presentLate = (int)$ev['presentCount'] + (int)$ev['lateCount'];
                            $rate = $registered > 0 ? round(($presentLate / $registered) * 100, 1) : 0;
                        ?>
                        <tr>
                            <td><strong><?= htmlspecialchars($ev['eventTitle']) ?></strong><br><small><?= htmlspecialchars($ev['eventDate']) ?></small></td>
                            <td><?= htmlspecialchars($ev['ClubName']) ?></td>
                            <td><?= $registered ?></td>
                            <td><?= (int)$ev['recordedCount'] ?></td>
                            <td><?= (int)$ev['presentCount'] ?></td>
                            <td><?= (int)$ev['lateCount'] ?></td>
                            <td><?= (int)$ev['absentCount'] ?></td>
                            <td><?= (int)$ev['volunteerCount'] ?></td>
                            <td><?= $rate ?>%</td>
                            <td><?= (int)$ev['pointsAwarded'] ?></td>
                        </tr>
                    <?php endwhile; ?>
                <?php else: ?>
                    <tr><td colspan="10" style="text-align:center; color:#999;">No event report data yet.</td></tr>
                <?php endif; ?>
                </tbody>
            </table>
        </div>

        <div class="card">
            <h3>Report 2: Student Participation & Points Join Report</h3>
            <table>
                <thead>
                    <tr>
                        <th>Student</th>
                        <th>Event</th>
                        <th>Club</th>
                        <th>Date & Time of Attendance</th>
                        <th>Check-in Method</th>
                        <th>Status</th>
                        <th>Volunteer</th>
                        <th>Event Points</th>
                        <th>Total Points</th>
                        <th>Recognition</th>
                    </tr>
                </thead>
                <tbody>
                <?php if ($studentReport && mysqli_num_rows($studentReport) > 0): ?>
                    <?php while ($r = mysqli_fetch_assoc($studentReport)): ?>
                        <tr>
                            <td><strong><?= htmlspecialchars($r['StudentName']) ?></strong><br><small><?= htmlspecialchars($r['StudentID']) ?></small></td>
                            <td><?= htmlspecialchars($r['eventTitle']) ?></td>
                            <td><?= htmlspecialchars($r['ClubName']) ?></td>
                            <td><?= htmlspecialchars($r['checkInTime']) ?></td>
                            <td><?= htmlspecialchars($r['checkInMethod'] ?? 'Digital check-in') ?></td>
                            <td><span class="badge <?= status_badge($r['AttendanceStatus']) ?>"><?= htmlspecialchars(attendance_status_label($r['AttendanceStatus'])) ?></span></td>
                            <td><?= ((int)$r['volunteerBonus'] === 1) ? '<span class="badge badge-active">+5 points</span>' : '-' ?></td>
                            <td><?= (int)$r['pointsEarn'] ?></td>
                            <td><?= (int)$r['totalPoints'] ?></td>
                            <td><?= htmlspecialchars(recognition_status((int)$r['totalPoints'])) ?></td>
                        </tr>
                    <?php endwhile; ?>
                <?php else: ?>
                    <tr><td colspan="9" style="text-align:center; color:#999;">No student participation records yet.</td></tr>
                <?php endif; ?>
                </tbody>
            </table>
        </div>
    </main>
</div>
</body>
</html>
