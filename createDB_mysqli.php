<?php
// ─────────────────────────────────────────────────────────
//  FK Club & Event Management — Database Setup
//  Run once at: http://localhost/WebEng_Project/createDB_mysqli.php
// ─────────────────────────────────────────────────────────

$link = mysqli_connect('localhost', 'root', '');
if (!$link) die('Connection failed: ' . mysqli_connect_error());

mysqli_query($link, 'CREATE DATABASE IF NOT EXISTS fkclubandeventmanagement')
    or die(mysqli_error($link));
mysqli_select_db($link, 'fkclubandeventmanagement');
echo "Database ready.<br>";

// ── Tables (all 11 from ERD) ────────────────────────────────────────────────

$tables = [

    // 1. Login — parent table for all users
    "CREATE TABLE IF NOT EXISTS Login (
        UserID   VARCHAR(20)  NOT NULL PRIMARY KEY,
        name     VARCHAR(100) NOT NULL,
        password VARCHAR(255) NOT NULL,
        role     VARCHAR(20)  NOT NULL
    )",

    // 2. Admin — admin profile (Module 1)
    "CREATE TABLE IF NOT EXISTS Admin (
        UserID     VARCHAR(20)  NOT NULL PRIMARY KEY,
        department VARCHAR(100) NOT NULL DEFAULT 'Administration',
        FOREIGN KEY (UserID) REFERENCES Login(UserID) ON DELETE CASCADE
    )",

    // 3. Student — student profile (Module 1)
    //    Studphoto stored as filename in uploads/ (VARCHAR) not raw BLOB,
    //    StudYear stored as text e.g. 'Year 2' (VARCHAR) not DATE,
    //    Phone stored as text to preserve leading zeros (VARCHAR) not INT.
    "CREATE TABLE IF NOT EXISTS Student (
        StudentID   VARCHAR(20)  NOT NULL PRIMARY KEY,
        UserID      VARCHAR(20),
        StudentName VARCHAR(100),
        Programme   VARCHAR(100) NOT NULL DEFAULT '',
        StudYear    VARCHAR(10)  NOT NULL DEFAULT '',
        Email       VARCHAR(100),
        Studphoto   VARCHAR(255),
        Phone       VARCHAR(20),
        status      VARCHAR(20),
        totalPoints INT          NOT NULL DEFAULT 0,
        FOREIGN KEY (UserID) REFERENCES Login(UserID) ON DELETE CASCADE
    )",

    // 4. Club — club master data (Module 1)
    "CREATE TABLE IF NOT EXISTS Club (
        ClubID      VARCHAR(20) NOT NULL PRIMARY KEY,
        ClubName    VARCHAR(50) NOT NULL,
        ClubDesc    TEXT,
        ClubCreated DATE        NOT NULL,
        AdvisorName VARCHAR(50) NOT NULL DEFAULT 'TBA',
        ClubStatus  VARCHAR(50) NOT NULL DEFAULT 'active'
    )",

    // 5. ClubMembership — student ↔ club relationship (Module 1)
    "CREATE TABLE IF NOT EXISTS ClubMembership (
        memberID         VARCHAR(20) NOT NULL PRIMARY KEY,
        userID           VARCHAR(20),
        clubID           VARCHAR(20),
        RegistrationDate DATE        NOT NULL,
        clubRole         VARCHAR(50) NOT NULL DEFAULT 'Member',
        UNIQUE KEY unique_membership (userID, clubID),
        FOREIGN KEY (userID) REFERENCES Login(UserID) ON DELETE CASCADE,
        FOREIGN KEY (clubID) REFERENCES Club(ClubID)  ON DELETE CASCADE
    )",

    // 6. ClubCommitee — admin assigns committee positions directly
    "CREATE TABLE IF NOT EXISTS ClubCommitee (
        committeeID        VARCHAR(20) NOT NULL PRIMARY KEY,
        userID             VARCHAR(20),
        clubID             VARCHAR(20),
        commiteePosition   VARCHAR(50) NOT NULL,
        CommiteeAssignDate DATE        NOT NULL,
        UNIQUE KEY unique_committee (userID, clubID),
        FOREIGN KEY (userID) REFERENCES Login(UserID) ON DELETE CASCADE,
        FOREIGN KEY (clubID) REFERENCES Club(ClubID)  ON DELETE CASCADE
    )",

    // 7. Event — club events (other module)
    "CREATE TABLE IF NOT EXISTS Event (
        eventID         VARCHAR(20)  NOT NULL PRIMARY KEY,
        ClubID          VARCHAR(20),
        eventTitle      VARCHAR(100) NOT NULL,
        eventDesc       TEXT         NOT NULL,
        eventDate       DATE         NOT NULL,
        eventTime       TIME         NOT NULL,
        eventVenue      VARCHAR(100) NOT NULL,
        maxParticipants INT          NOT NULL DEFAULT 0,
        eventStatus     VARCHAR(20)  NOT NULL DEFAULT 'upcoming',
        created_At      DATETIME     NOT NULL,
        FOREIGN KEY (ClubID) REFERENCES Club(ClubID) ON DELETE CASCADE
    )",

    // 8. Registration — event registration (other module)
    "CREATE TABLE IF NOT EXISTS Registration (
        registrationID     VARCHAR(20)  NOT NULL PRIMARY KEY,
        studentID          VARCHAR(20),
        eventID            VARCHAR(20),
        registrationStatus VARCHAR(20)  NOT NULL,
        notes              VARCHAR(200),
        registrationDate   DATETIME     NOT NULL,
        FOREIGN KEY (studentID) REFERENCES Student(StudentID) ON DELETE CASCADE,
        FOREIGN KEY (eventID)   REFERENCES Event(eventID)     ON DELETE CASCADE
    )",

    // 9. WaitingList — event waiting list (other module)
    "CREATE TABLE IF NOT EXISTS WaitingList (
        WaitingListID  VARCHAR(20) NOT NULL PRIMARY KEY,
        registrationID VARCHAR(20),
        position       INT         NOT NULL,
        addedDate      DATETIME    NOT NULL,
        FOREIGN KEY (registrationID) REFERENCES Registration(registrationID) ON DELETE CASCADE
    )",

    // 10. Attendance — event attendance (Module 4)
    "CREATE TABLE IF NOT EXISTS Attendance (
        attendanceID     VARCHAR(20) NOT NULL PRIMARY KEY,
        studentID        VARCHAR(20),
        eventID          VARCHAR(20),
        checkInTime      DATETIME    NOT NULL,
        AttendanceStatus VARCHAR(20) NOT NULL,
        checkInMethod    VARCHAR(30) NOT NULL DEFAULT 'Digital check-in',
        volunteerBonus   TINYINT(1)  NOT NULL DEFAULT 0,
        remarks          VARCHAR(200),
        UNIQUE KEY unique_attendance_student_event (studentID, eventID),
        FOREIGN KEY (studentID) REFERENCES Student(StudentID) ON DELETE CASCADE,
        FOREIGN KEY (eventID)   REFERENCES Event(eventID)     ON DELETE CASCADE
    )",

    // 11. PointLog — points awarded per attendance (Module 4)
    "CREATE TABLE IF NOT EXISTS PointLog (
        logID        VARCHAR(20) NOT NULL PRIMARY KEY,
        studentID    VARCHAR(20),
        attendanceID VARCHAR(20),
        pointsEarn   INT         NOT NULL DEFAULT 0,
        reason       VARCHAR(100) NOT NULL DEFAULT 'Attendance points',
        dateAward    DATETIME    NOT NULL,
        UNIQUE KEY unique_pointlog_attendance (attendanceID),
        FOREIGN KEY (studentID)    REFERENCES Student(StudentID)   ON DELETE CASCADE,
        FOREIGN KEY (attendanceID) REFERENCES Attendance(attendanceID) ON DELETE CASCADE
    )",
];

foreach ($tables as $sql) {
    if (mysqli_query($link, $sql)) {
        echo "Table OK.<br>";
    } else {
        echo 'Error: ' . mysqli_error($link) . '<br>';
    }
}

// ── Helpful constraints for Module 3 ───────────────────────────────────────
// Prevent the same student from creating multiple active registration records
// for the same event. Existing databases are upgraded safely when possible.
$idxCheck = mysqli_query($link, "SHOW INDEX FROM Registration WHERE Key_name = 'unique_student_event'");
if ($idxCheck && mysqli_num_rows($idxCheck) === 0) {
    @mysqli_query($link, 'ALTER TABLE Registration ADD UNIQUE KEY unique_student_event (studentID, eventID)');
}

// ── Safe upgrades for Module 4 attendance and point tracking ───────────────
function setup_column_exists(mysqli $link, string $table, string $column): bool {
    $table = mysqli_real_escape_string($link, $table);
    $column = mysqli_real_escape_string($link, $column);
    $res = mysqli_query($link, "SHOW COLUMNS FROM `$table` LIKE '$column'");
    return $res && mysqli_num_rows($res) > 0;
}
function setup_index_exists(mysqli $link, string $table, string $index): bool {
    $table = mysqli_real_escape_string($link, $table);
    $index = mysqli_real_escape_string($link, $index);
    $res = mysqli_query($link, "SHOW INDEX FROM `$table` WHERE Key_name = '$index'");
    return $res && mysqli_num_rows($res) > 0;
}
if (!setup_column_exists($link, 'Attendance', 'volunteerBonus')) {
    @mysqli_query($link, "ALTER TABLE Attendance ADD volunteerBonus TINYINT(1) NOT NULL DEFAULT 0 AFTER AttendanceStatus");
}
if (!setup_column_exists($link, 'Attendance', 'checkInMethod')) {
    @mysqli_query($link, "ALTER TABLE Attendance ADD checkInMethod VARCHAR(30) NOT NULL DEFAULT 'Digital check-in' AFTER AttendanceStatus");
}
if (!setup_column_exists($link, 'Attendance', 'remarks')) {
    @mysqli_query($link, "ALTER TABLE Attendance ADD remarks VARCHAR(200) NULL AFTER volunteerBonus");
}
if (!setup_index_exists($link, 'Attendance', 'unique_attendance_student_event')) {
    @mysqli_query($link, "ALTER TABLE Attendance ADD UNIQUE KEY unique_attendance_student_event (studentID, eventID)");
}
if (!setup_column_exists($link, 'PointLog', 'reason')) {
    @mysqli_query($link, "ALTER TABLE PointLog ADD reason VARCHAR(100) NOT NULL DEFAULT 'Attendance points' AFTER pointsEarn");
}
if (!setup_index_exists($link, 'PointLog', 'unique_pointlog_attendance')) {
    @mysqli_query($link, "ALTER TABLE PointLog ADD UNIQUE KEY unique_pointlog_attendance (attendanceID)");
}


// ── Seed admin account ──────────────────────────────────────────────────────
$check = mysqli_query($link, "SELECT UserID FROM Login WHERE role = 'admin' LIMIT 1");
if (mysqli_num_rows($check) === 0) {
    $pass = password_hash('admin123', PASSWORD_DEFAULT);
    mysqli_query($link,
        "INSERT INTO Login (UserID, name, password, role)
         VALUES ('ADMIN001', 'Administrator', '$pass', 'admin')"
    );
    mysqli_query($link,
        "INSERT INTO Admin (UserID, department)
         VALUES ('ADMIN001', 'Administration')"
    );
    echo "Admin seeded — User ID: <strong>ADMIN001</strong>, password: <strong>admin123</strong><br>";
}

// ── Seed sample student account ─────────────────────────────────────────────
$checkStud = mysqli_query($link, "SELECT UserID FROM Login WHERE role = 'student' LIMIT 1");
if (mysqli_num_rows($checkStud) === 0) {
    $pass2 = password_hash('student123', PASSWORD_DEFAULT);
    mysqli_query($link,
        "INSERT INTO Login (UserID, name, password, role)
         VALUES ('CA23001', 'Sample Student', '$pass2', 'student')"
    );
    mysqli_query($link,
        "INSERT INTO Student (StudentID, UserID, StudentName, Programme, StudYear, Email, status, totalPoints)
         VALUES ('CA23001', 'CA23001', 'Sample Student', 'Computer Science', 'Year 1', 'student@umpsa.edu.my', 'active', 0)"
    );
    echo "Sample student seeded — User ID: <strong>CA23001</strong>, password: <strong>student123</strong><br>";
}

// ── Seed sample clubs ───────────────────────────────────────────────────────
$check2 = mysqli_query($link, 'SELECT ClubID FROM Club LIMIT 1');
if (mysqli_num_rows($check2) === 0) {
    $today = date('Y-m-d');
    $clubs = [
        ['CLB001', 'Computer Science Club', 'A club for CS enthusiasts and coders.',       'TBA'],
        ['CLB002', 'Robotics Club',         'Explore robotics, IoT, and automation.',       'TBA'],
        ['CLB003', 'Debate Club',           'Sharpen your public speaking and reasoning.', 'TBA'],
    ];
    foreach ($clubs as [$id, $name, $desc, $advisor]) {
        $id     = mysqli_real_escape_string($link, $id);
        $name   = mysqli_real_escape_string($link, $name);
        $desc   = mysqli_real_escape_string($link, $desc);
        $advisor = mysqli_real_escape_string($link, $advisor);
        mysqli_query($link,
            "INSERT INTO Club (ClubID, ClubName, ClubDesc, ClubCreated, AdvisorName, ClubStatus)
             VALUES ('$id', '$name', '$desc', '$today', '$advisor', 'active')"
        );
    }
    echo 'Sample clubs seeded.<br>';
}



// ── Seed sample committee account for Module 2 and Module 3 ────────────────
$checkCommitteeUser = mysqli_query($link, "SELECT UserID FROM Login WHERE UserID = 'CA23002' LIMIT 1");
if ($checkCommitteeUser && mysqli_num_rows($checkCommitteeUser) === 0) {
    $pass3 = password_hash('committee123', PASSWORD_DEFAULT);
    mysqli_query($link,
        "INSERT INTO Login (UserID, name, password, role)
         VALUES ('CA23002', 'Sample Committee', '$pass3', 'student')"
    );
    mysqli_query($link,
        "INSERT INTO Student (StudentID, UserID, StudentName, Programme, StudYear, Email, status, totalPoints)
         VALUES ('CA23002', 'CA23002', 'Sample Committee', 'Computer Science', 'Year 2', 'committee@umpsa.edu.my', 'active', 0)"
    );
    echo "Sample committee seeded — User ID: <strong>CA23002</strong>, password: <strong>committee123</strong><br>";
}

// Ensure the sample committee is a member and committee of Computer Science Club.
$clubCheck = mysqli_query($link, "SELECT ClubID FROM Club WHERE ClubID = 'CLB001' LIMIT 1");
if ($clubCheck && mysqli_num_rows($clubCheck) > 0) {
    $memberCheck = mysqli_query($link, "SELECT memberID FROM ClubMembership WHERE userID = 'CA23002' AND clubID = 'CLB001' LIMIT 1");
    if ($memberCheck && mysqli_num_rows($memberCheck) === 0) {
        $today = date('Y-m-d');
        mysqli_query($link,
            "INSERT INTO ClubMembership (memberID, userID, clubID, RegistrationDate, clubRole)
             VALUES ('MBRDEMO2', 'CA23002', 'CLB001', '$today', 'President')
             ON DUPLICATE KEY UPDATE clubRole = 'President'"
        );
    }

    $committeeCheck = mysqli_query($link, "SELECT committeeID FROM ClubCommitee WHERE userID = 'CA23002' AND clubID = 'CLB001' LIMIT 1");
    if ($committeeCheck && mysqli_num_rows($committeeCheck) === 0) {
        $today = date('Y-m-d');
        mysqli_query($link,
            "INSERT INTO ClubCommitee (committeeID, userID, clubID, commiteePosition, CommiteeAssignDate)
             VALUES ('CMTDEMO2', 'CA23002', 'CLB001', 'President', '$today')
             ON DUPLICATE KEY UPDATE commiteePosition = 'President'"
        );
    }
}

// ── Seed sample events for Module 3 ────────────────────────────────────────
$checkEvents = mysqli_query($link, 'SELECT eventID FROM Event LIMIT 1');
if ($checkEvents && mysqli_num_rows($checkEvents) === 0) {
    $createdAt = date('Y-m-d H:i:s');
    $event1Date = date('Y-m-d', strtotime('+7 days'));
    $event2Date = date('Y-m-d', strtotime('+14 days'));
    $event3Date = date('Y-m-d', strtotime('+21 days'));

    $events = [
        ['EVT0001', 'CLB001', 'AI & Web Bootcamp', 'Hands-on workshop for web development and AI tools.', $event1Date, '09:00:00', 'FK Lab 1', 30, 'upcoming'],
        ['EVT0002', 'CLB002', 'Robotics Mini Challenge', 'Team-based robotics and IoT mini competition.', $event2Date, '14:00:00', 'Robotics Lab', 25, 'upcoming'],
        ['EVT0003', 'CLB003', 'Public Speaking Night', 'Practice speaking skills through friendly debate activities.', $event3Date, '20:00:00', 'Main Hall', 50, 'upcoming'],
    ];

    foreach ($events as [$eventID, $clubID, $title, $desc, $date, $time, $venue, $max, $status]) {
        $eventID = mysqli_real_escape_string($link, $eventID);
        $clubID  = mysqli_real_escape_string($link, $clubID);
        $title   = mysqli_real_escape_string($link, $title);
        $desc    = mysqli_real_escape_string($link, $desc);
        $venue   = mysqli_real_escape_string($link, $venue);
        mysqli_query($link,
            "INSERT INTO Event (eventID, ClubID, eventTitle, eventDesc, eventDate, eventTime, eventVenue, maxParticipants, eventStatus, created_At)
             VALUES ('$eventID', '$clubID', '$title', '$desc', '$date', '$time', '$venue', $max, '$status', '$createdAt')"
        );
    }
    echo 'Sample events seeded.<br>';
}

// ── Seed one sample confirmed registration so Module 4 can be tested quickly ──
$demoRegCheck = mysqli_query($link, "SELECT registrationID FROM Registration WHERE studentID = 'CA23001' AND eventID = 'EVT0001' LIMIT 1");
$demoStudentCheck = mysqli_query($link, "SELECT StudentID FROM Student WHERE StudentID = 'CA23001' LIMIT 1");
$demoEventCheck = mysqli_query($link, "SELECT eventID FROM Event WHERE eventID = 'EVT0001' LIMIT 1");
if ($demoRegCheck && mysqli_num_rows($demoRegCheck) === 0 &&
    $demoStudentCheck && mysqli_num_rows($demoStudentCheck) > 0 &&
    $demoEventCheck && mysqli_num_rows($demoEventCheck) > 0) {
    $now = date('Y-m-d H:i:s');
    @mysqli_query($link,
        "INSERT INTO Registration (registrationID, studentID, eventID, registrationStatus, notes, registrationDate)
         VALUES ('REGDEMO1', 'CA23001', 'EVT0001', 'confirmed', 'Sample registration for attendance testing', '$now')"
    );
    echo 'Sample event registration seeded for attendance testing.<br>';
}

mysqli_close($link);
echo '<br><strong>Setup complete!</strong> ';
echo '<a href="Pages/login.php">Go to Login &rarr;</a>';
?>
