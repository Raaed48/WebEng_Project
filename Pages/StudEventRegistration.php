<?php
// ================================================================
//  StudEventRegistration.php
//  Module 3 — Browse events, register, cancel and view history.
//  Access: registered students.
// ================================================================

session_start();
if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'student') {
    header('Location: login.php');
    exit();
}

require_once 'DB_connection.php';
$userID = $_SESSION['UserID'];

// Student + sidebar profile photo
$stmt = mysqli_prepare($link, 'SELECT StudentID, Studphoto FROM Student WHERE UserID = ?');
mysqli_stmt_bind_param($stmt, 's', $userID);
mysqli_stmt_execute($stmt);
$studentRow = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
$sidebarUser = $studentRow ?: ['Studphoto' => null];
$studentID = $studentRow['StudentID'] ?? '';

if ($studentID === '') {
    die('Student profile not found. Please contact the administrator.');
}

function next_prefixed_id(mysqli $link, string $table, string $column, string $prefix, int $pad = 4): string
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

function event_exists_for_registration(mysqli $link, string $eventID): ?array
{
    $stmt = mysqli_prepare($link,
        "SELECT e.eventID, e.eventTitle, e.maxParticipants, e.eventStatus, e.eventDate,
                COUNT(CASE WHEN r.registrationStatus = 'confirmed' THEN 1 END) AS confirmedCount
         FROM Event e
         LEFT JOIN Registration r ON r.eventID = e.eventID
         WHERE e.eventID = ?
         GROUP BY e.eventID, e.eventTitle, e.maxParticipants, e.eventStatus, e.eventDate"
    );
    mysqli_stmt_bind_param($stmt, 's', $eventID);
    mysqli_stmt_execute($stmt);
    $row = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
    if (!$row) return null;

    $status = strtolower($row['eventStatus']);
    if (in_array($status, ['completed', 'cancelled'], true)) {
        return null;
    }

    return $row;
}

function fetch_registration(mysqli $link, string $studentID, string $eventID): ?array
{
    $stmt = mysqli_prepare($link, 'SELECT * FROM Registration WHERE studentID = ? AND eventID = ? LIMIT 1');
    mysqli_stmt_bind_param($stmt, 'ss', $studentID, $eventID);
    mysqli_stmt_execute($stmt);
    $row = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
    return $row ?: null;
}

function add_or_update_waiting_list(mysqli $link, string $registrationID, string $eventID): void
{
    $check = mysqli_prepare($link,
        'SELECT wl.WaitingListID
         FROM WaitingList wl
         JOIN Registration r ON r.registrationID = wl.registrationID
         WHERE wl.registrationID = ? AND r.eventID = ?'
    );
    mysqli_stmt_bind_param($check, 'ss', $registrationID, $eventID);
    mysqli_stmt_execute($check);
    mysqli_stmt_store_result($check);

    if (mysqli_stmt_num_rows($check) > 0) {
        return;
    }

    $posStmt = mysqli_prepare($link,
        "SELECT COALESCE(MAX(wl.position), 0) + 1 AS nextPos
         FROM WaitingList wl
         JOIN Registration r ON r.registrationID = wl.registrationID
         WHERE r.eventID = ? AND r.registrationStatus = 'waiting'"
    );
    mysqli_stmt_bind_param($posStmt, 's', $eventID);
    mysqli_stmt_execute($posStmt);
    $posRow = mysqli_fetch_assoc(mysqli_stmt_get_result($posStmt));
    $position = (int)($posRow['nextPos'] ?? 1);

    $waitingID = next_prefixed_id($link, 'WaitingList', 'WaitingListID', 'WTL', 4);
    $addedDate = date('Y-m-d H:i:s');
    $ins = mysqli_prepare($link,
        'INSERT INTO WaitingList (WaitingListID, registrationID, position, addedDate)
         VALUES (?, ?, ?, ?)'
    );
    mysqli_stmt_bind_param($ins, 'ssis', $waitingID, $registrationID, $position, $addedDate);
    mysqli_stmt_execute($ins);
}

function remove_waiting_list(mysqli $link, string $registrationID): void
{
    $del = mysqli_prepare($link, 'DELETE FROM WaitingList WHERE registrationID = ?');
    mysqli_stmt_bind_param($del, 's', $registrationID);
    mysqli_stmt_execute($del);
}

function resequence_waiting_list(mysqli $link, string $eventID): void
{
    $stmt = mysqli_prepare($link,
        "SELECT wl.WaitingListID
         FROM WaitingList wl
         JOIN Registration r ON r.registrationID = wl.registrationID
         WHERE r.eventID = ? AND r.registrationStatus = 'waiting'
         ORDER BY wl.position ASC, wl.addedDate ASC"
    );
    mysqli_stmt_bind_param($stmt, 's', $eventID);
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);
    $position = 1;
    while ($row = mysqli_fetch_assoc($res)) {
        $upd = mysqli_prepare($link, 'UPDATE WaitingList SET position = ? WHERE WaitingListID = ?');
        mysqli_stmt_bind_param($upd, 'is', $position, $row['WaitingListID']);
        mysqli_stmt_execute($upd);
        $position++;
    }
}

function promote_waiting_list(mysqli $link, string $eventID): void
{
    $capacityStmt = mysqli_prepare($link,
        "SELECT e.maxParticipants,
                COUNT(CASE WHEN r.registrationStatus = 'confirmed' THEN 1 END) AS confirmedCount
         FROM Event e
         LEFT JOIN Registration r ON r.eventID = e.eventID
         WHERE e.eventID = ?
         GROUP BY e.eventID, e.maxParticipants"
    );
    mysqli_stmt_bind_param($capacityStmt, 's', $eventID);
    mysqli_stmt_execute($capacityStmt);
    $row = mysqli_fetch_assoc(mysqli_stmt_get_result($capacityStmt));
    if (!$row) return;

    $max = (int)$row['maxParticipants'];
    $confirmed = (int)$row['confirmedCount'];
    if ($max > 0 && $confirmed >= $max) {
        return;
    }

    $nextStmt = mysqli_prepare($link,
        "SELECT wl.WaitingListID, r.registrationID
         FROM WaitingList wl
         JOIN Registration r ON r.registrationID = wl.registrationID
         WHERE r.eventID = ? AND r.registrationStatus = 'waiting'
         ORDER BY wl.position ASC, wl.addedDate ASC
         LIMIT 1"
    );
    mysqli_stmt_bind_param($nextStmt, 's', $eventID);
    mysqli_stmt_execute($nextStmt);
    $next = mysqli_fetch_assoc(mysqli_stmt_get_result($nextStmt));
    if (!$next) return;

    $status = 'confirmed';
    $date = date('Y-m-d H:i:s');
    $upd = mysqli_prepare($link, 'UPDATE Registration SET registrationStatus = ?, registrationDate = ? WHERE registrationID = ?');
    mysqli_stmt_bind_param($upd, 'sss', $status, $date, $next['registrationID']);
    mysqli_stmt_execute($upd);

    $del = mysqli_prepare($link, 'DELETE FROM WaitingList WHERE WaitingListID = ?');
    mysqli_stmt_bind_param($del, 's', $next['WaitingListID']);
    mysqli_stmt_execute($del);

    resequence_waiting_list($link, $eventID);
}

function registration_badge(string $status): string
{
    $status = strtolower($status);
    if ($status === 'confirmed') return 'badge-active';
    if ($status === 'waiting') return 'badge-waiting';
    if ($status === 'cancelled') return 'badge-cancelled';
    return 'badge-inactive';
}

$success = '';
$error = '';

// Register for event
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'register') {
    $eventID = trim($_POST['event_id'] ?? '');
    $notes = trim($_POST['notes'] ?? '');
    $event = event_exists_for_registration($link, $eventID);

    if (!$event) {
        $error = 'This event is no longer available for registration.';
    } else {
        $existing = fetch_registration($link, $studentID, $eventID);
        if ($existing && in_array(strtolower($existing['registrationStatus']), ['confirmed', 'waiting'], true)) {
            $error = 'You have already registered for this event.';
        } else {
            $max = (int)$event['maxParticipants'];
            $confirmed = (int)$event['confirmedCount'];
            $newStatus = ($max > 0 && $confirmed >= $max) ? 'waiting' : 'confirmed';
            $now = date('Y-m-d H:i:s');

            if ($existing) {
                $registrationID = $existing['registrationID'];
                $upd = mysqli_prepare($link,
                    'UPDATE Registration
                     SET registrationStatus = ?, notes = ?, registrationDate = ?
                     WHERE registrationID = ?'
                );
                mysqli_stmt_bind_param($upd, 'ssss', $newStatus, $notes, $now, $registrationID);
                $ok = mysqli_stmt_execute($upd);
            } else {
                $registrationID = next_prefixed_id($link, 'Registration', 'registrationID', 'REG', 4);
                $ins = mysqli_prepare($link,
                    'INSERT INTO Registration (registrationID, studentID, eventID, registrationStatus, notes, registrationDate)
                     VALUES (?, ?, ?, ?, ?, ?)'
                );
                mysqli_stmt_bind_param($ins, 'ssssss', $registrationID, $studentID, $eventID, $newStatus, $notes, $now);
                $ok = mysqli_stmt_execute($ins);
            }

            if ($ok) {
                if ($newStatus === 'waiting') {
                    add_or_update_waiting_list($link, $registrationID, $eventID);
                    $success = 'Event is full. You have been added to the waiting list.';
                } else {
                    remove_waiting_list($link, $registrationID);
                    $success = 'Registration successful.';
                }
            } else {
                $error = 'Unable to register for this event. Please try again.';
            }
        }
    }
}

// Cancel registration
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'cancel') {
    $registrationID = trim($_POST['registration_id'] ?? '');

    $stmt = mysqli_prepare($link, 'SELECT registrationID, eventID, registrationStatus FROM Registration WHERE registrationID = ? AND studentID = ? LIMIT 1');
    mysqli_stmt_bind_param($stmt, 'ss', $registrationID, $studentID);
    mysqli_stmt_execute($stmt);
    $row = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));

    if (!$row) {
        $error = 'Invalid registration selected.';
    } elseif (strtolower($row['registrationStatus']) === 'cancelled') {
        $error = 'This registration is already cancelled.';
    } else {
        $status = 'cancelled';
        $upd = mysqli_prepare($link, 'UPDATE Registration SET registrationStatus = ? WHERE registrationID = ?');
        mysqli_stmt_bind_param($upd, 'ss', $status, $registrationID);
        if (mysqli_stmt_execute($upd)) {
            remove_waiting_list($link, $registrationID);
            promote_waiting_list($link, $row['eventID']);
            $success = 'Registration cancelled successfully.';
        } else {
            $error = 'Unable to cancel registration. Please try again.';
        }
    }
}

// Update registration notes
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'update_notes') {
    $registrationID = trim($_POST['registration_id'] ?? '');
    $notes = trim($_POST['notes'] ?? '');

    $stmt = mysqli_prepare($link,
        "UPDATE Registration
         SET notes = ?
         WHERE registrationID = ? AND studentID = ? AND registrationStatus IN ('confirmed', 'waiting')"
    );
    mysqli_stmt_bind_param($stmt, 'sss', $notes, $registrationID, $studentID);
    if (mysqli_stmt_execute($stmt) && mysqli_stmt_affected_rows($stmt) >= 0) {
        $success = 'Registration details updated successfully.';
    } else {
        $error = 'Unable to update registration details.';
    }
}

$search = trim($_GET['search'] ?? '');
$where = "WHERE LOWER(e.eventStatus) NOT IN ('completed', 'cancelled')";
$params = [$studentID];
$types = 's';

if ($search !== '') {
    $where .= " AND (e.eventTitle LIKE ? OR c.ClubName LIKE ? OR e.eventVenue LIKE ?)";
    $keyword = '%' . $search . '%';
    $params[] = $keyword;
    $params[] = $keyword;
    $params[] = $keyword;
    $types .= 'sss';
}

$eventSql = "SELECT e.eventID, e.eventTitle, e.eventDesc, e.eventDate, e.eventTime, e.eventVenue, e.maxParticipants, e.eventStatus,
                    COALESCE(c.ClubName, 'Unknown Club') AS ClubName,
                    COUNT(CASE WHEN r.registrationStatus = 'confirmed' THEN 1 END) AS confirmedCount,
                    COUNT(CASE WHEN r.registrationStatus = 'waiting' THEN 1 END) AS waitingCount,
                    MAX(CASE WHEN myr.studentID IS NOT NULL THEN myr.registrationStatus ELSE NULL END) AS myStatus
             FROM Event e
             LEFT JOIN Club c ON c.ClubID = e.ClubID
             LEFT JOIN Registration r ON r.eventID = e.eventID
             LEFT JOIN Registration myr ON myr.eventID = e.eventID AND myr.studentID = ?
             $where
             GROUP BY e.eventID, e.eventTitle, e.eventDesc, e.eventDate, e.eventTime, e.eventVenue, e.maxParticipants, e.eventStatus, c.ClubName
             ORDER BY
                CASE WHEN e.eventDate >= CURDATE() THEN 0 ELSE 1 END,
                e.eventDate ASC, e.eventTime ASC";

$eventsStmt = mysqli_prepare($link, $eventSql);
mysqli_stmt_bind_param($eventsStmt, $types, ...$params);
mysqli_stmt_execute($eventsStmt);
$events = mysqli_stmt_get_result($eventsStmt);

$historyStmt = mysqli_prepare($link,
    "SELECT r.registrationID, r.registrationStatus, r.notes, r.registrationDate,
            wl.position AS waitingPosition,
            e.eventID, e.eventTitle, e.eventDate, e.eventTime, e.eventVenue,
            COALESCE(c.ClubName, 'Unknown Club') AS ClubName
     FROM Registration r
     JOIN Event e ON e.eventID = r.eventID
     LEFT JOIN Club c ON c.ClubID = e.ClubID
     LEFT JOIN WaitingList wl ON wl.registrationID = r.registrationID
     WHERE r.studentID = ?
     ORDER BY r.registrationDate DESC"
);
mysqli_stmt_bind_param($historyStmt, 's', $studentID);
mysqli_stmt_execute($historyStmt);
$history = mysqli_stmt_get_result($historyStmt);

$pageTitle  = 'Event Registration';
$activePage = 'event_registration';
?>
<!DOCTYPE html>
<html lang="en">
<head><?php include 'includes/head.php'; ?></head>
<body>
<div class="app">
    <?php include 'includes/sidebar_student.php'; ?>

    <main class="main-content">
        <h2>Event Registration</h2>

        <?php if ($success): ?><div class="alert alert-success"><?= htmlspecialchars($success) ?></div><?php endif; ?>
        <?php if ($error): ?><div class="alert alert-danger"><?= htmlspecialchars($error) ?></div><?php endif; ?>

        <form method="get" action="StudEventRegistration.php">
            <div class="search-bar">
                <input type="text" name="search" placeholder="Search event title, club or venue" value="<?= htmlspecialchars($search) ?>">
                <button type="submit" class="btn btn-primary">Search</button>
                <?php if ($search !== ''): ?><a href="StudEventRegistration.php" class="btn btn-secondary">Reset</a><?php endif; ?>
            </div>
        </form>

        <div class="card">
            <h3>Available Events</h3>
            <table>
                <thead>
                    <tr>
                        <th>Event</th>
                        <th>Club</th>
                        <th>Date / Time</th>
                        <th>Venue</th>
                        <th>Capacity</th>
                        <th>My Status</th>
                        <th>Action</th>
                    </tr>
                </thead>
                <tbody>
                <?php if ($events && mysqli_num_rows($events) > 0): ?>
                    <?php while ($ev = mysqli_fetch_assoc($events)): ?>
                        <?php
                            $confirmed = (int)$ev['confirmedCount'];
                            $max = max(1, (int)$ev['maxParticipants']);
                            $remaining = max(0, $max - $confirmed);
                            $isFull = $remaining <= 0;
                            $myStatus = strtolower((string)($ev['myStatus'] ?? ''));
                            $canRegister = $myStatus === '' || $myStatus === 'cancelled';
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
                                <small><?= $isFull ? 'Full — waiting list open' : $remaining . ' slot(s) left' ?></small>
                                <div class="mini-progress-track"><div class="mini-progress-bar" style="width: <?= $percent ?>%;"></div></div>
                            </td>
                            <td>
                                <?php if ($myStatus !== ''): ?>
                                    <span class="badge <?= registration_badge($myStatus) ?>"><?= ucfirst($myStatus) ?></span>
                                <?php else: ?>
                                    <span class="muted-text">Not registered</span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php if ($canRegister): ?>
                                    <form method="post" action="StudEventRegistration.php" class="inline-form">
                                        <input type="hidden" name="action" value="register">
                                        <input type="hidden" name="event_id" value="<?= htmlspecialchars($ev['eventID']) ?>">
                                        <input type="text" name="notes" placeholder="Notes (optional)" class="compact-input">
                                        <button type="submit" class="btn btn-primary btn-sm"
                                                onclick="return confirm('Confirm registration for <?= htmlspecialchars(addslashes($ev['eventTitle'])) ?>?')">
                                            <?= $isFull ? 'Join Waiting List' : 'Register' ?>
                                        </button>
                                    </form>
                                <?php else: ?>
                                    <span class="muted-text">Already submitted</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endwhile; ?>
                <?php else: ?>
                    <tr><td colspan="7" style="text-align:center; color:#999;">No available events found. Please make sure the event status is not completed/cancelled.</td></tr>
                <?php endif; ?>
                </tbody>
            </table>
        </div>

        <div class="card">
            <h3>My Registration History</h3>
            <table>
                <thead>
                    <tr>
                        <th>Event</th>
                        <th>Club</th>
                        <th>Date / Time</th>
                        <th>Registration</th>
                        <th>Notes / Details</th>
                        <th>Action</th>
                    </tr>
                </thead>
                <tbody>
                <?php if ($history && mysqli_num_rows($history) > 0): ?>
                    <?php while ($row = mysqli_fetch_assoc($history)): ?>
                        <?php $status = strtolower($row['registrationStatus']); ?>
                        <tr>
                            <td><?= htmlspecialchars($row['eventTitle']) ?></td>
                            <td><?= htmlspecialchars($row['ClubName']) ?></td>
                            <td><?= htmlspecialchars($row['eventDate']) ?> <?= htmlspecialchars(substr($row['eventTime'], 0, 5)) ?><br><small><?= htmlspecialchars($row['eventVenue']) ?></small></td>
                            <td>
                                <span class="badge <?= registration_badge($status) ?>"><?= ucfirst($status) ?></span><br>
                                <small><?= htmlspecialchars($row['registrationDate']) ?></small>
                                <?php if ($status === 'waiting' && $row['waitingPosition']): ?>
                                    <br><small>Waiting position: <?= (int)$row['waitingPosition'] ?></small>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php if (in_array($status, ['confirmed', 'waiting'], true)): ?>
                                    <form method="post" action="StudEventRegistration.php" class="inline-form">
                                        <input type="hidden" name="action" value="update_notes">
                                        <input type="hidden" name="registration_id" value="<?= htmlspecialchars($row['registrationID']) ?>">
                                        <input type="text" name="notes" value="<?= htmlspecialchars($row['notes'] ?? '') ?>" class="compact-input" placeholder="Update notes">
                                        <button type="submit" class="btn btn-secondary btn-sm">Update</button>
                                    </form>
                                <?php else: ?>
                                    <?= htmlspecialchars($row['notes'] ?: '—') ?>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php if (in_array($status, ['confirmed', 'waiting'], true)): ?>
                                    <?php if ($status === 'confirmed'): ?>
                                        <a href="StudEventCheckIn.php?event_id=<?= urlencode($row['eventID']) ?>" class="btn btn-success btn-sm">Check In</a>
                                    <?php endif; ?>
                                    <form method="post" action="StudEventRegistration.php" style="display:inline;">
                                        <input type="hidden" name="action" value="cancel">
                                        <input type="hidden" name="registration_id" value="<?= htmlspecialchars($row['registrationID']) ?>">
                                        <button type="submit" class="btn btn-danger btn-sm" onclick="return confirm('Cancel this event registration?')">Cancel</button>
                                    </form>
                                <?php else: ?>
                                    <span class="muted-text">No action</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endwhile; ?>
                <?php else: ?>
                    <tr><td colspan="6" style="text-align:center; color:#999;">No registration history yet.</td></tr>
                <?php endif; ?>
                </tbody>
            </table>
        </div>
    </main>
</div>
</body>
</html>
