<?php
// ================================================================
//  committeeManageEvents.php
//  Module 3 — Create and manage events for committee members.
//  Access: student role only, user must be assigned in ClubCommitee.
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

function next_event_id(mysqli $link): string
{
    $prefix = 'EVT';
    $prefixLen = strlen($prefix) + 1;
    $stmt = mysqli_prepare($link, "SELECT MAX(CAST(SUBSTRING(eventID, $prefixLen) AS UNSIGNED)) AS max_no FROM Event WHERE eventID LIKE CONCAT(?, '%')");
    mysqli_stmt_bind_param($stmt, 's', $prefix);
    mysqli_stmt_execute($stmt);
    $row = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
    $next = ((int)($row['max_no'] ?? 0)) + 1;
    return $prefix . str_pad((string)$next, 4, '0', STR_PAD_LEFT);
}

function user_can_manage_club(mysqli $link, string $userID, string $clubID): bool
{
    $stmt = mysqli_prepare($link, 'SELECT committeeID FROM ClubCommitee WHERE userID = ? AND clubID = ? LIMIT 1');
    mysqli_stmt_bind_param($stmt, 'ss', $userID, $clubID);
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

function event_status_badge(string $status): string
{
    $status = strtolower($status);
    if ($status === 'upcoming') return 'badge-pending';
    if ($status === 'ongoing') return 'badge-active';
    if ($status === 'completed') return 'badge-inactive';
    if ($status === 'cancelled') return 'badge-cancelled';
    return 'badge-inactive';
}

$success = '';
$error = '';
$editEvent = null;
$validStatuses = ['upcoming', 'ongoing', 'completed', 'cancelled'];

// Confirm committee access
$accessStmt = mysqli_prepare($link, 'SELECT COUNT(*) AS total FROM ClubCommitee WHERE userID = ?');
mysqli_stmt_bind_param($accessStmt, 's', $userID);
mysqli_stmt_execute($accessStmt);
$accessRow = mysqli_fetch_assoc(mysqli_stmt_get_result($accessStmt));
$isCommittee = ((int)($accessRow['total'] ?? 0)) > 0;

if (!$isCommittee) {
    $pageTitle  = 'Manage Events';
    $activePage = 'manage_events';
    ?>
    <!DOCTYPE html>
    <html lang="en">
    <head><?php include 'includes/head.php'; ?></head>
    <body>
    <div class="app">
        <?php include 'includes/sidebar_student.php'; ?>
        <main class="main-content">
            <h2>Manage Events</h2>
            <div class="alert alert-danger">Only assigned club committee members can create and manage club events.</div>
            <a href="studDash.php" class="btn btn-primary">Back to Student Dashboard</a>
        </main>
    </div>
    </body>
    </html>
    <?php
    exit();
}

// Delete event
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'delete') {
    $eventID = trim($_POST['event_id'] ?? '');

    if ($eventID === '' || !user_can_manage_event($link, $userID, $eventID)) {
        $error = 'Invalid event selected or you do not have permission to delete it.';
    } else {
        $del = mysqli_prepare($link, 'DELETE FROM Event WHERE eventID = ?');
        mysqli_stmt_bind_param($del, 's', $eventID);
        if (mysqli_stmt_execute($del) && mysqli_stmt_affected_rows($del) > 0) {
            $success = 'Event deleted successfully. Related registrations were also removed.';
        } else {
            $error = 'Unable to delete event. Please try again.';
        }
    }
}

// Create / Update event
if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array($_POST['action'] ?? '', ['create', 'update'], true)) {
    $action = $_POST['action'];
    $eventID = trim($_POST['event_id'] ?? '');
    $clubID = trim($_POST['club_id'] ?? '');
    $title = trim($_POST['event_title'] ?? '');
    $desc = trim($_POST['event_desc'] ?? '');
    $date = trim($_POST['event_date'] ?? '');
    $time = trim($_POST['event_time'] ?? '');
    $venue = trim($_POST['event_venue'] ?? '');
    $maxParticipants = (int)($_POST['max_participants'] ?? 0);
    $status = trim($_POST['event_status'] ?? 'upcoming');

    if ($clubID === '' || $title === '' || $desc === '' || $date === '' || $time === '' || $venue === '') {
        $error = 'Please fill in all required event information.';
    } elseif (!user_can_manage_club($link, $userID, $clubID)) {
        $error = 'You can only create events for clubs where you are a committee member.';
    } elseif ($maxParticipants < 1) {
        $error = 'Maximum participants must be at least 1.';
    } elseif (!in_array($status, $validStatuses, true)) {
        $error = 'Invalid event status selected.';
    } else {
        if ($action === 'create') {
            $newID = next_event_id($link);
            $createdAt = date('Y-m-d H:i:s');
            $ins = mysqli_prepare($link,
                'INSERT INTO Event (eventID, ClubID, eventTitle, eventDesc, eventDate, eventTime, eventVenue, maxParticipants, eventStatus, created_At)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            mysqli_stmt_bind_param($ins, 'sssssssiss', $newID, $clubID, $title, $desc, $date, $time, $venue, $maxParticipants, $status, $createdAt);

            if (mysqli_stmt_execute($ins)) {
                $success = 'Event created successfully.';
            } else {
                $error = 'Unable to create event. Please check the details and try again.';
            }
        } else {
            if ($eventID === '' || !user_can_manage_event($link, $userID, $eventID)) {
                $error = 'Invalid event selected or you do not have permission to update it.';
            } else {
                $upd = mysqli_prepare($link,
                    'UPDATE Event
                     SET ClubID = ?, eventTitle = ?, eventDesc = ?, eventDate = ?, eventTime = ?, eventVenue = ?, maxParticipants = ?, eventStatus = ?
                     WHERE eventID = ?'
                );
                mysqli_stmt_bind_param($upd, 'ssssssiss', $clubID, $title, $desc, $date, $time, $venue, $maxParticipants, $status, $eventID);

                if (mysqli_stmt_execute($upd)) {
                    $success = 'Event updated successfully.';
                } else {
                    $error = 'Unable to update event. Please try again.';
                }
            }
        }
    }
}

// Load event for edit
if (isset($_GET['edit'])) {
    $editID = trim($_GET['edit']);
    if (user_can_manage_event($link, $userID, $editID)) {
        $stmt = mysqli_prepare($link, 'SELECT * FROM Event WHERE eventID = ?');
        mysqli_stmt_bind_param($stmt, 's', $editID);
        mysqli_stmt_execute($stmt);
        $editEvent = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
    } else {
        $error = 'You do not have permission to edit that event.';
    }
}

// Clubs managed by current committee member
$clubsStmt = mysqli_prepare($link,
    "SELECT c.ClubID, c.ClubName, c.ClubStatus, cc.commiteePosition
     FROM ClubCommitee cc
     JOIN Club c ON c.ClubID = cc.clubID
     WHERE cc.userID = ?
     ORDER BY c.ClubName ASC"
);
mysqli_stmt_bind_param($clubsStmt, 's', $userID);
mysqli_stmt_execute($clubsStmt);
$managedClubsResult = mysqli_stmt_get_result($clubsStmt);
$managedClubs = [];
while ($club = mysqli_fetch_assoc($managedClubsResult)) {
    $managedClubs[] = $club;
}

// Event list under managed clubs
$eventsStmt = mysqli_prepare($link,
    "SELECT e.eventID, e.eventTitle, e.eventDesc, e.eventDate, e.eventTime, e.eventVenue,
            e.maxParticipants, e.eventStatus, c.ClubName,
            COUNT(DISTINCT CASE WHEN r.registrationStatus = 'confirmed' THEN r.registrationID END) AS confirmedCount,
            COUNT(DISTINCT CASE WHEN r.registrationStatus = 'waiting' THEN r.registrationID END) AS waitingCount
     FROM Event e
     JOIN Club c ON c.ClubID = e.ClubID
     JOIN ClubCommitee cc ON cc.clubID = e.ClubID
     LEFT JOIN Registration r ON r.eventID = e.eventID
     WHERE cc.userID = ?
     GROUP BY e.eventID, e.eventTitle, e.eventDesc, e.eventDate, e.eventTime, e.eventVenue, e.maxParticipants, e.eventStatus, c.ClubName
     ORDER BY e.eventDate DESC, e.eventTime DESC"
);
mysqli_stmt_bind_param($eventsStmt, 's', $userID);
mysqli_stmt_execute($eventsStmt);
$events = mysqli_stmt_get_result($eventsStmt);

$pageTitle  = 'Manage Events';
$activePage = 'manage_events';
?>
<!DOCTYPE html>
<html lang="en">
<head><?php include 'includes/head.php'; ?></head>
<body>
<div class="app">
    <?php include 'includes/sidebar_student.php'; ?>

    <main class="main-content">
        <h2>Manage Events</h2>

        <div class="quick-actions">
            <a href="committeeDash.php" class="btn btn-secondary btn-sm">Committee Dashboard</a>
            <a href="StudEventRegistration.php" class="btn btn-secondary btn-sm">View Student Event Page</a>
        </div>

        <?php if ($success): ?><div class="alert alert-success"><?= htmlspecialchars($success) ?></div><?php endif; ?>
        <?php if ($error): ?><div class="alert alert-danger"><?= htmlspecialchars($error) ?></div><?php endif; ?>

        <div class="form-card form-card-wide">
            <h3><?= $editEvent ? 'Update Event' : 'Create New Event' ?></h3>
            <form method="post" action="committeeManageEvents.php">
                <input type="hidden" name="action" value="<?= $editEvent ? 'update' : 'create' ?>">
                <input type="hidden" name="event_id" value="<?= htmlspecialchars($editEvent['eventID'] ?? '') ?>">

                <?php if ($editEvent): ?>
                    <div class="form-group">
                        <label>Event ID</label>
                        <input type="text" value="<?= htmlspecialchars($editEvent['eventID']) ?>" readonly>
                    </div>
                <?php endif; ?>

                <div class="form-row">
                    <div class="form-group">
                        <label for="club_id">Club</label>
                        <select id="club_id" name="club_id" required>
                            <option value="">-- Select club --</option>
                            <?php foreach ($managedClubs as $club): ?>
                                <?php $selectedClub = $editEvent['ClubID'] ?? ($_POST['club_id'] ?? ''); ?>
                                <option value="<?= htmlspecialchars($club['ClubID']) ?>" <?= $selectedClub === $club['ClubID'] ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($club['ClubName']) ?><?= strtolower($club['ClubStatus']) === 'inactive' ? ' (inactive)' : '' ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label for="event_title">Event Title</label>
                        <input type="text" id="event_title" name="event_title" placeholder="e.g. Coding Workshop"
                               value="<?= htmlspecialchars($editEvent['eventTitle'] ?? ($_POST['event_title'] ?? '')) ?>" required>
                    </div>
                </div>

                <div class="form-group" style="margin-top:18px;">
                    <label for="event_desc">Event Description</label>
                    <textarea id="event_desc" name="event_desc" rows="4" required><?= htmlspecialchars($editEvent['eventDesc'] ?? ($_POST['event_desc'] ?? '')) ?></textarea>
                </div>

                <div class="form-row">
                    <div class="form-group">
                        <label for="event_date">Date</label>
                        <input type="date" id="event_date" name="event_date" value="<?= htmlspecialchars($editEvent['eventDate'] ?? ($_POST['event_date'] ?? '')) ?>" required>
                    </div>
                    <div class="form-group">
                        <label for="event_time">Time</label>
                        <input type="time" id="event_time" name="event_time" value="<?= htmlspecialchars(substr($editEvent['eventTime'] ?? ($_POST['event_time'] ?? ''), 0, 5)) ?>" required>
                    </div>
                </div>

                <div class="form-row" style="margin-top:18px;">
                    <div class="form-group">
                        <label for="event_venue">Venue / Location</label>
                        <input type="text" id="event_venue" name="event_venue" placeholder="e.g. FK Lab 1"
                               value="<?= htmlspecialchars($editEvent['eventVenue'] ?? ($_POST['event_venue'] ?? '')) ?>" required>
                    </div>
                    <div class="form-group">
                        <label for="max_participants">Maximum Participants</label>
                        <input type="number" id="max_participants" name="max_participants" min="1"
                               value="<?= htmlspecialchars($editEvent['maxParticipants'] ?? ($_POST['max_participants'] ?? '30')) ?>" required>
                    </div>
                    <div class="form-group">
                        <label for="event_status">Status</label>
                        <?php $selectedStatus = $editEvent['eventStatus'] ?? ($_POST['event_status'] ?? 'upcoming'); ?>
                        <select id="event_status" name="event_status" required>
                            <?php foreach ($validStatuses as $status): ?>
                                <option value="<?= htmlspecialchars($status) ?>" <?= $selectedStatus === $status ? 'selected' : '' ?>><?= ucfirst($status) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>

                <div class="btn-group">
                    <button type="submit" class="btn btn-primary"><?= $editEvent ? 'Update Event' : 'Create Event' ?></button>
                    <?php if ($editEvent): ?>
                        <a href="committeeManageEvents.php" class="btn btn-secondary">Cancel Edit</a>
                    <?php else: ?>
                        <button type="reset" class="btn btn-secondary">Clear</button>
                    <?php endif; ?>
                </div>
            </form>
        </div>

        <div class="card">
            <h3>My Club Events</h3>
            <table>
                <thead>
                    <tr>
                        <th>Event</th>
                        <th>Club</th>
                        <th>Date / Time</th>
                        <th>Venue</th>
                        <th>Capacity</th>
                        <th>Status</th>
                        <th>Action</th>
                    </tr>
                </thead>
                <tbody>
                <?php if ($events && mysqli_num_rows($events) > 0): ?>
                    <?php while ($ev = mysqli_fetch_assoc($events)): ?>
                        <?php
                            $confirmed = (int)$ev['confirmedCount'];
                            $max = max(1, (int)$ev['maxParticipants']);
                            $percent = min(100, ($confirmed / $max) * 100);
                        ?>
                        <tr>
                            <td>
                                <strong><?= htmlspecialchars($ev['eventTitle']) ?></strong><br>
                                <small><?= htmlspecialchars($ev['eventDesc']) ?></small>
                            </td>
                            <td><?= htmlspecialchars($ev['ClubName']) ?></td>
                            <td><?= htmlspecialchars($ev['eventDate']) ?> <?= htmlspecialchars(substr($ev['eventTime'], 0, 5)) ?></td>
                            <td><?= htmlspecialchars($ev['eventVenue']) ?></td>
                            <td>
                                <?= $confirmed ?> / <?= (int)$ev['maxParticipants'] ?> confirmed<br>
                                <small><?= (int)$ev['waitingCount'] ?> waiting</small>
                                <div class="mini-progress-track"><div class="mini-progress-bar" style="width: <?= $percent ?>%;"></div></div>
                            </td>
                            <td><span class="badge <?= event_status_badge($ev['eventStatus']) ?>"><?= ucfirst($ev['eventStatus']) ?></span></td>
                            <td>
                                <div class="table-actions">
                                    <a href="committeeManageAttendance.php?event_id=<?= urlencode($ev['eventID']) ?>" class="btn btn-success btn-sm">Attendance</a>
                                    <a href="committeeManageEvents.php?edit=<?= urlencode($ev['eventID']) ?>" class="btn btn-primary btn-sm">Edit</a>
                                    <form method="post" action="committeeManageEvents.php" style="display:inline;">
                                        <input type="hidden" name="action" value="delete">
                                        <input type="hidden" name="event_id" value="<?= htmlspecialchars($ev['eventID']) ?>">
                                        <button type="submit" class="btn btn-danger btn-sm"
                                                onclick="return confirm('Delete this event? All related registrations and waiting list records will also be removed.')">
                                            Delete
                                        </button>
                                    </form>
                                </div>
                            </td>
                        </tr>
                    <?php endwhile; ?>
                <?php else: ?>
                    <tr><td colspan="7" style="text-align:center; color:#999;">No events created yet.</td></tr>
                <?php endif; ?>
                </tbody>
            </table>
        </div>
    </main>
</div>
</body>
</html>
