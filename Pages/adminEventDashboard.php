<?php
// ================================================================
//  adminEventDashboard.php
//  Module 3 — Event Management Dashboard for administrators.
//  Shows events by club, participants by event, popular events,
//  waiting list, and monthly activity trends.
// ================================================================

session_start();
if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'admin') {
    header('Location: login.php');
    exit();
}

require_once 'DB_connection.php';

function scalar_value(mysqli $link, string $sql): int
{
    $res = mysqli_query($link, $sql);
    if (!$res) return 0;
    $row = mysqli_fetch_row($res);
    return (int)($row[0] ?? 0);
}

function status_badge_class(string $status): string
{
    $status = strtolower($status);
    if ($status === 'upcoming') return 'badge-pending';
    if ($status === 'ongoing') return 'badge-active';
    if ($status === 'completed') return 'badge-inactive';
    if ($status === 'cancelled') return 'badge-cancelled';
    if ($status === 'confirmed') return 'badge-active';
    if ($status === 'waiting') return 'badge-waiting';
    return 'badge-inactive';
}

$totalEvents = scalar_value($link, 'SELECT COUNT(*) FROM Event');
$upcomingEvents = scalar_value($link, "SELECT COUNT(*) FROM Event WHERE eventStatus = 'upcoming' OR eventDate >= CURDATE()");
$confirmedRegs = scalar_value($link, "SELECT COUNT(*) FROM Registration WHERE registrationStatus = 'confirmed'");
$waitingRegs = scalar_value($link, "SELECT COUNT(*) FROM Registration WHERE registrationStatus = 'waiting'");

$popularEvent = mysqli_fetch_assoc(mysqli_query($link,
    "SELECT e.eventTitle, COUNT(r.registrationID) AS totalRegs
     FROM Event e
     LEFT JOIN Registration r ON r.eventID = e.eventID AND r.registrationStatus IN ('confirmed', 'waiting')
     GROUP BY e.eventID, e.eventTitle
     ORDER BY totalRegs DESC, e.eventTitle ASC
     LIMIT 1"
));

$eventsByClub = mysqli_query($link,
    "SELECT c.ClubName, COUNT(e.eventID) AS totalEvents
     FROM Club c
     LEFT JOIN Event e ON e.ClubID = c.ClubID
     GROUP BY c.ClubID, c.ClubName
     ORDER BY totalEvents DESC, c.ClubName ASC
     LIMIT 10"
);
$maxEventsByClub = max(1, scalar_value($link,
    "SELECT COALESCE(MAX(total_events), 0)
     FROM (
        SELECT COUNT(e.eventID) AS total_events
        FROM Club c
        LEFT JOIN Event e ON e.ClubID = c.ClubID
        GROUP BY c.ClubID
     ) x"
));

$participantsByEvent = mysqli_query($link,
    "SELECT e.eventTitle, c.ClubName, e.eventDate, e.maxParticipants,
            COUNT(CASE WHEN r.registrationStatus = 'confirmed' THEN 1 END) AS confirmedCount,
            COUNT(CASE WHEN r.registrationStatus = 'waiting' THEN 1 END) AS waitingCount
     FROM Event e
     JOIN Club c ON c.ClubID = e.ClubID
     LEFT JOIN Registration r ON r.eventID = e.eventID
     GROUP BY e.eventID, e.eventTitle, c.ClubName, e.eventDate, e.maxParticipants
     ORDER BY confirmedCount DESC, waitingCount DESC, e.eventDate DESC
     LIMIT 10"
);

$monthlyTrends = mysqli_query($link,
    "SELECT DATE_FORMAT(eventDate, '%Y-%m') AS eventMonth, COUNT(*) AS totalEvents
     FROM Event
     GROUP BY DATE_FORMAT(eventDate, '%Y-%m')
     ORDER BY eventMonth ASC
     LIMIT 12"
);
$maxMonthly = max(1, scalar_value($link,
    "SELECT COALESCE(MAX(month_total), 0)
     FROM (
        SELECT COUNT(*) AS month_total
        FROM Event
        GROUP BY DATE_FORMAT(eventDate, '%Y-%m')
     ) x"
));

$recentRegistrations = mysqli_query($link,
    "SELECT r.registrationDate, r.registrationStatus, s.StudentName, s.StudentID, e.eventTitle, c.ClubName
     FROM Registration r
     JOIN Student s ON s.StudentID = r.studentID
     JOIN Event e ON e.eventID = r.eventID
     JOIN Club c ON c.ClubID = e.ClubID
     ORDER BY r.registrationDate DESC
     LIMIT 10"
);

$eventStatusSummary = mysqli_query($link,
    "SELECT eventStatus, COUNT(*) AS total
     FROM Event
     GROUP BY eventStatus
     ORDER BY total DESC"
);

$pageTitle  = 'Event Management Dashboard';
$activePage = 'event_dashboard';
?>
<!DOCTYPE html>
<html lang="en">
<head><?php include 'includes/head.php'; ?></head>
<body>
<div class="app">
    <?php include 'includes/sidebar_admin.php'; ?>

    <main class="main-content">
        <h2>Event Management Dashboard</h2>

        <div class="quick-actions">
            <a href="adminDash.php" class="btn btn-secondary btn-sm">Back to Admin Dashboard</a>
            <a href="adminClubManagement.php" class="btn btn-secondary btn-sm">Manage Clubs</a>
        </div>

        <div class="stats-grid">
            <div class="stat-card">
                <div class="stat-number"><?= $totalEvents ?></div>
                <div class="stat-label">Total Events</div>
            </div>
            <div class="stat-card">
                <div class="stat-number"><?= $upcomingEvents ?></div>
                <div class="stat-label">Upcoming / Active Events</div>
            </div>
            <div class="stat-card">
                <div class="stat-number"><?= $confirmedRegs ?></div>
                <div class="stat-label">Confirmed Registrations</div>
            </div>
            <div class="stat-card">
                <div class="stat-number"><?= $waitingRegs ?></div>
                <div class="stat-label">Waiting List</div>
            </div>
            <div class="stat-card stat-card-wide-label">
                <div class="stat-number stat-number-text"><?= htmlspecialchars($popularEvent['eventTitle'] ?? '—') ?></div>
                <div class="stat-label">Most Popular Event (<?= (int)($popularEvent['totalRegs'] ?? 0) ?> registration)</div>
            </div>
        </div>

        <div class="dashboard-grid">
            <div class="card">
                <h3>Number of Events Organized by Each Club</h3>
                <?php if ($eventsByClub && mysqli_num_rows($eventsByClub) > 0): ?>
                    <div class="distribution-list">
                        <?php while ($row = mysqli_fetch_assoc($eventsByClub)): ?>
                            <?php $percent = ((int)$row['totalEvents'] / $maxEventsByClub) * 100; ?>
                            <div class="distribution-item">
                                <div class="distribution-label">
                                    <span><?= htmlspecialchars($row['ClubName']) ?></span>
                                    <strong><?= (int)$row['totalEvents'] ?></strong>
                                </div>
                                <div class="distribution-track"><div class="distribution-bar" style="width: <?= $percent ?>%;"></div></div>
                            </div>
                        <?php endwhile; ?>
                    </div>
                <?php else: ?>
                    <p class="muted-text">No event data available.</p>
                <?php endif; ?>
            </div>

            <div class="card">
                <h3>Event Status Summary</h3>
                <table>
                    <thead>
                        <tr><th>Status</th><th>Total</th></tr>
                    </thead>
                    <tbody>
                    <?php if ($eventStatusSummary && mysqli_num_rows($eventStatusSummary) > 0): ?>
                        <?php while ($row = mysqli_fetch_assoc($eventStatusSummary)): ?>
                            <tr>
                                <td><span class="badge <?= status_badge_class($row['eventStatus']) ?>"><?= ucfirst($row['eventStatus']) ?></span></td>
                                <td><?= (int)$row['total'] ?></td>
                            </tr>
                        <?php endwhile; ?>
                    <?php else: ?>
                        <tr><td colspan="2" style="text-align:center; color:#999;">No events found.</td></tr>
                    <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <div class="card">
            <h3>Participants for Each Event</h3>
            <table>
                <thead>
                    <tr>
                        <th>Event</th>
                        <th>Club</th>
                        <th>Date</th>
                        <th>Confirmed</th>
                        <th>Waiting</th>
                        <th>Capacity Usage</th>
                    </tr>
                </thead>
                <tbody>
                <?php if ($participantsByEvent && mysqli_num_rows($participantsByEvent) > 0): ?>
                    <?php while ($row = mysqli_fetch_assoc($participantsByEvent)): ?>
                        <?php
                            $confirmed = (int)$row['confirmedCount'];
                            $max = max(1, (int)$row['maxParticipants']);
                            $percent = min(100, ($confirmed / $max) * 100);
                        ?>
                        <tr>
                            <td><?= htmlspecialchars($row['eventTitle']) ?></td>
                            <td><?= htmlspecialchars($row['ClubName']) ?></td>
                            <td><?= htmlspecialchars($row['eventDate']) ?></td>
                            <td><?= $confirmed ?></td>
                            <td><?= (int)$row['waitingCount'] ?></td>
                            <td>
                                <?= $confirmed ?> / <?= (int)$row['maxParticipants'] ?>
                                <div class="mini-progress-track"><div class="mini-progress-bar" style="width: <?= $percent ?>%;"></div></div>
                            </td>
                        </tr>
                    <?php endwhile; ?>
                <?php else: ?>
                    <tr><td colspan="6" style="text-align:center; color:#999;">No participants found.</td></tr>
                <?php endif; ?>
                </tbody>
            </table>
        </div>

        <div class="dashboard-grid">
            <div class="card">
                <h3>Monthly Event Activity Trends</h3>
                <?php if ($monthlyTrends && mysqli_num_rows($monthlyTrends) > 0): ?>
                    <div class="distribution-list">
                        <?php while ($row = mysqli_fetch_assoc($monthlyTrends)): ?>
                            <?php $percent = ((int)$row['totalEvents'] / $maxMonthly) * 100; ?>
                            <div class="distribution-item">
                                <div class="distribution-label">
                                    <span><?= htmlspecialchars($row['eventMonth']) ?></span>
                                    <strong><?= (int)$row['totalEvents'] ?></strong>
                                </div>
                                <div class="distribution-track"><div class="distribution-bar" style="width: <?= $percent ?>%;"></div></div>
                            </div>
                        <?php endwhile; ?>
                    </div>
                <?php else: ?>
                    <p class="muted-text">No monthly trend data available.</p>
                <?php endif; ?>
            </div>

            <div class="card">
                <h3>Recent Event Registrations</h3>
                <table>
                    <thead>
                        <tr><th>Student</th><th>Event</th><th>Status</th></tr>
                    </thead>
                    <tbody>
                    <?php if ($recentRegistrations && mysqli_num_rows($recentRegistrations) > 0): ?>
                        <?php while ($row = mysqli_fetch_assoc($recentRegistrations)): ?>
                            <tr>
                                <td>
                                    <strong><?= htmlspecialchars($row['StudentName']) ?></strong><br>
                                    <small><?= htmlspecialchars($row['StudentID']) ?></small>
                                </td>
                                <td><?= htmlspecialchars($row['eventTitle']) ?><br><small><?= htmlspecialchars($row['ClubName']) ?></small></td>
                                <td><span class="badge <?= status_badge_class($row['registrationStatus']) ?>"><?= ucfirst($row['registrationStatus']) ?></span></td>
                            </tr>
                        <?php endwhile; ?>
                    <?php else: ?>
                        <tr><td colspan="3" style="text-align:center; color:#999;">No registration records yet.</td></tr>
                    <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </main>
</div>
</body>
</html>
