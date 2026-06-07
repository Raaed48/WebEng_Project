<?php
// ================================================================
//  DB_connection.php
//  Shared database connection
//  Usage:
//      require_once 'DB_connection.php';   // gives you: $link
// ================================================================

// Keep mysqli in normal return-value mode. This prevents old databases from
// showing a blank fatal screen while the project performs safe upgrades below.
mysqli_report(MYSQLI_REPORT_OFF);

$link = mysqli_connect("localhost", "root", "", "fkclubandeventmanagement");

if (!$link) {
    die("Database connection failed: " . mysqli_connect_error());
}

// ----------------------------------------------------------------
// Safe database upgrade for Module 4.
// Some students already created the database before the attendance
// feature was added. In that case the Attendance table exists but
// does not have new columns like checkInMethod / volunteerBonus.
// This helper adds the missing fields automatically, so the student
// dashboard and participation history pages work without manual SQL.
// ----------------------------------------------------------------
if (!function_exists('fkcem_table_exists')) {
    function fkcem_table_exists(mysqli $link, string $table): bool
    {
        $tableEsc = mysqli_real_escape_string($link, $table);
        $res = mysqli_query($link, "SHOW TABLES LIKE '$tableEsc'");
        return $res && mysqli_num_rows($res) > 0;
    }
}

if (!function_exists('fkcem_column_exists')) {
    function fkcem_column_exists(mysqli $link, string $table, string $column): bool
    {
        $tableEsc = mysqli_real_escape_string($link, $table);
        $columnEsc = mysqli_real_escape_string($link, $column);
        $res = mysqli_query($link, "SHOW COLUMNS FROM `$tableEsc` LIKE '$columnEsc'");
        return $res && mysqli_num_rows($res) > 0;
    }
}

if (!function_exists('fkcem_index_exists')) {
    function fkcem_index_exists(mysqli $link, string $table, string $index): bool
    {
        $tableEsc = mysqli_real_escape_string($link, $table);
        $indexEsc = mysqli_real_escape_string($link, $index);
        $res = mysqli_query($link, "SHOW INDEX FROM `$tableEsc` WHERE Key_name = '$indexEsc'");
        return $res && mysqli_num_rows($res) > 0;
    }
}

if (!function_exists('fkcem_ensure_module4_schema')) {
    function fkcem_ensure_module4_schema(mysqli $link): void
    {
        // Create Attendance table if the old database does not have it yet.
        if (!fkcem_table_exists($link, 'Attendance')) {
            mysqli_query($link, "CREATE TABLE IF NOT EXISTS Attendance (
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
            )");
        }

        // Upgrade Attendance table if it was created by an earlier version.
        if (fkcem_table_exists($link, 'Attendance')) {
            if (!fkcem_column_exists($link, 'Attendance', 'checkInMethod')) {
                mysqli_query($link, "ALTER TABLE Attendance ADD checkInMethod VARCHAR(30) NOT NULL DEFAULT 'Digital check-in' AFTER AttendanceStatus");
            }
            if (!fkcem_column_exists($link, 'Attendance', 'volunteerBonus')) {
                mysqli_query($link, "ALTER TABLE Attendance ADD volunteerBonus TINYINT(1) NOT NULL DEFAULT 0 AFTER checkInMethod");
            }
            if (!fkcem_column_exists($link, 'Attendance', 'remarks')) {
                mysqli_query($link, "ALTER TABLE Attendance ADD remarks VARCHAR(200) NULL AFTER volunteerBonus");
            }
            if (!fkcem_index_exists($link, 'Attendance', 'unique_attendance_student_event')) {
                mysqli_query($link, "ALTER TABLE Attendance ADD UNIQUE KEY unique_attendance_student_event (studentID, eventID)");
            }
        }

        // Create PointLog table if missing.
        if (!fkcem_table_exists($link, 'PointLog')) {
            mysqli_query($link, "CREATE TABLE IF NOT EXISTS PointLog (
                logID        VARCHAR(20) NOT NULL PRIMARY KEY,
                studentID    VARCHAR(20),
                attendanceID VARCHAR(20),
                pointsEarn   INT          NOT NULL DEFAULT 0,
                reason       VARCHAR(100) NOT NULL DEFAULT 'Attendance points',
                dateAward    DATETIME     NOT NULL,
                UNIQUE KEY unique_pointlog_attendance (attendanceID),
                FOREIGN KEY (studentID)    REFERENCES Student(StudentID)       ON DELETE CASCADE,
                FOREIGN KEY (attendanceID) REFERENCES Attendance(attendanceID) ON DELETE CASCADE
            )");
        }

        // Upgrade PointLog table if it was created by an earlier version.
        if (fkcem_table_exists($link, 'PointLog')) {
            if (!fkcem_column_exists($link, 'PointLog', 'attendanceID')) {
                mysqli_query($link, "ALTER TABLE PointLog ADD attendanceID VARCHAR(20) NULL AFTER studentID");
            }
            if (!fkcem_column_exists($link, 'PointLog', 'reason')) {
                mysqli_query($link, "ALTER TABLE PointLog ADD reason VARCHAR(100) NOT NULL DEFAULT 'Attendance points' AFTER pointsEarn");
            }
            if (!fkcem_index_exists($link, 'PointLog', 'unique_pointlog_attendance')) {
                mysqli_query($link, "ALTER TABLE PointLog ADD UNIQUE KEY unique_pointlog_attendance (attendanceID)");
            }
        }

        // Make sure Student.totalPoints exists for participation ranking.
        if (fkcem_table_exists($link, 'Student') && !fkcem_column_exists($link, 'Student', 'totalPoints')) {
            mysqli_query($link, "ALTER TABLE Student ADD totalPoints INT NOT NULL DEFAULT 0");
        }
    }
}

fkcem_ensure_module4_schema($link);
