<?php
header('Content-Type: application/json');

$databaseUrl = getenv('DATABASE_URL');
if ($databaseUrl === false || $databaseUrl === '') {
    $databaseUrl = getenv('MYSQL_URL');
}

$connection = $databaseUrl !== false && $databaseUrl !== ''
    ? parse_url($databaseUrl)
    : false;
if (
    !$connection
    || ($connection['scheme'] ?? '') !== 'mysql'
    || empty($connection['host'])
    || !isset($connection['user'], $connection['pass'], $connection['path'])
) {
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Database connection is not configured']);
    exit;
}

$host = $connection['host'];
$port = $connection['port'] ?? 3306;
$database = rawurldecode(ltrim($connection['path'], '/'));
$username = rawurldecode($connection['user']);
$password = rawurldecode($connection['pass']);

$uid = strtoupper(trim($_GET['uid'] ?? ''));
$mysqli = new mysqli($host, $username, $password, $database, $port);
if ($mysqli->connect_error) {
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Database unavailable']);
    exit;
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if (($_GET['action'] ?? '') === 'health') {
    if ($method !== 'GET') {
        http_response_code(405);
        echo json_encode(['success' => false, 'error' => 'Method not allowed']);
        $mysqli->close();
        exit;
    }

    $result = $mysqli->query('SELECT 1');
    if (!$result) {
        http_response_code(500);
        echo json_encode(['success' => false, 'error' => 'Database query failed']);
        $mysqli->close();
        exit;
    }

    $result->free();
    echo json_encode(['success' => true, 'database' => 'connected']);
    $mysqli->close();
    exit;
}

if (($_GET['action'] ?? '') === 'list') {
    if ($method !== 'GET') {
        http_response_code(405);
        echo json_encode(['success' => false, 'error' => 'Method not allowed']);
        $mysqli->close();
        exit;
    }

    $result = $mysqli->query(
        "SELECT member_id, member_name, department, semester
         FROM members
         WHERE membership_type = 'STUDENT'
           AND status = 'ACTIVE'
           AND (rfid_uid IS NULL OR rfid_uid = '')
         ORDER BY member_name"
    );
    if (!$result) {
        http_response_code(500);
        echo json_encode(['success' => false, 'error' => 'Could not load unassigned students']);
        $mysqli->close();
        exit;
    }

    $members = [];
    while ($row = $result->fetch_assoc()) {
        $members[] = $row;
    }
    echo json_encode(['success' => true, 'members' => $members]);
    $mysqli->close();
    exit;
}

if (($_GET['action'] ?? '') === 'students') {
    if ($method !== 'GET') {
        http_response_code(405);
        echo json_encode(['success' => false, 'error' => 'Method not allowed']);
        $mysqli->close();
        exit;
    }

    $search = trim($_GET['q'] ?? '');
    $searchTerm = '%' . $search . '%';
    $statement = $mysqli->prepare(
        "SELECT member_id, member_name, department, semester, rfid_uid
         FROM members
         WHERE membership_type = 'STUDENT' AND status = 'ACTIVE'
           AND (member_name LIKE ? OR department LIKE ? OR rfid_uid LIKE ?)
         ORDER BY member_name
         LIMIT 100"
    );
    if (!$statement) {
        http_response_code(500);
        echo json_encode(['success' => false, 'error' => 'Could not load students']);
        $mysqli->close();
        exit;
    }
    $statement->bind_param('sss', $searchTerm, $searchTerm, $searchTerm);
    if (!$statement->execute()) {
        http_response_code(500);
        echo json_encode(['success' => false, 'error' => 'Could not load students']);
        $statement->close();
        $mysqli->close();
        exit;
    }

    $students = [];
    $result = $statement->get_result();
    while ($row = $result->fetch_assoc()) {
        $students[] = $row;
    }
    echo json_encode(['success' => true, 'students' => $students]);
    $statement->close();
    $mysqli->close();
    exit;
}

if (($_GET['action'] ?? '') === 'attendance') {
    if ($method !== 'GET') {
        http_response_code(405);
        echo json_encode(['success' => false, 'error' => 'Method not allowed']);
        $mysqli->close();
        exit;
    }

    $result = $mysqli->query(
        'SELECT student_name, semester, attendance_date, entry_time, exit_time
         FROM student_attendance
         ORDER BY attendance_date DESC, entry_time DESC
         LIMIT 100'
    );
    if (!$result) {
        http_response_code(500);
        echo json_encode(['success' => false, 'error' => 'Could not load attendance']);
        $mysqli->close();
        exit;
    }

    $attendance = [];
    while ($row = $result->fetch_assoc()) {
        $attendance[] = $row;
    }
    echo json_encode(['success' => true, 'attendance' => $attendance]);
    $mysqli->close();
    exit;
}

if (($_GET['action'] ?? '') === 'set_uid' && $method === 'POST') {
    $memberId = (int) ($_POST['member_id'] ?? 0);
    $cardUid = strtoupper(trim($_POST['uid'] ?? ''));
    if ($memberId <= 0 || $cardUid === '') {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Member or UID missing']);
        exit;
    }

    $check = $mysqli->prepare(
        'SELECT member_id FROM members WHERE UPPER(REPLACE(rfid_uid, ":", "")) = UPPER(REPLACE(?, ":", "")) LIMIT 1'
    );
    $check->bind_param('s', $cardUid);
    $check->execute();
    $existing = $check->get_result()->fetch_assoc();
    $check->close();

    if ($existing) {
        http_response_code(409);
        echo json_encode([
            'success' => false,
            'error' => 'This card is already assigned',
            'member_id' => (int) $existing['member_id'],
        ]);
        exit;
    }

    $update = $mysqli->prepare(
        'UPDATE members SET rfid_uid = ? WHERE member_id = ?'
    );
    $update->bind_param('si', $cardUid, $memberId);
    $update->execute();

    echo json_encode([
        'success' => $update->affected_rows === 1,
        'member_id' => $memberId,
        'uid' => $cardUid,
    ]);
    $update->close();
    $mysqli->close();
    exit;
}

if ($uid === '') {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'Missing UID']);
    exit;
}

$stmt = $mysqli->prepare(
    'SELECT member_id, member_name, semester
     FROM members
     WHERE membership_type = "STUDENT"
       AND status = "ACTIVE"
       AND UPPER(REPLACE(rfid_uid, ":", "")) = UPPER(REPLACE(?, ":", ""))
     LIMIT 1'
);
$stmt->bind_param('s', $uid);
$stmt->execute();
$result = $stmt->get_result();
$student = $result->fetch_assoc();

if (!$student) {
    http_response_code(404);
    echo json_encode(['success' => false, 'error' => 'Student not found']);
} else {
    $studentId = (int) $student['member_id'];
    $studentName = $student['member_name'];
    $semester = (int) ($student['semester'] ?? 0);

    $attendanceStmt = $mysqli->prepare(
        'SELECT attendance_id, entry_time, exit_time
         FROM student_attendance
         WHERE member_id = ? AND attendance_date = CURDATE()
         LIMIT 1'
    );
    $attendanceStmt->bind_param('i', $studentId);
    $attendanceStmt->execute();
    $attendance = $attendanceStmt->get_result()->fetch_assoc();
    $attendanceStmt->close();

    $attendanceType = 'ENTRY';
    if (!$attendance) {
        $entryStmt = $mysqli->prepare(
            'INSERT INTO student_attendance
             (member_id, student_name, semester, attendance_date, entry_time)
             VALUES (?, ?, ?, CURDATE(), NOW())'
        );
        $studentName = $student['member_name'];
        $semester = (int) ($student['semester'] ?? 0);
        $entryStmt->bind_param('isi', $studentId, $studentName, $semester);
        $entryStmt->execute();
        $entryStmt->close();
    } elseif (!empty($attendance['entry_time']) && empty($attendance['exit_time'])) {
        $attendanceType = 'EXIT';
        $exitStmt = $mysqli->prepare(
            'UPDATE student_attendance
             SET exit_time = NOW(), updated_at = NOW()
             WHERE attendance_id = ?'
        );
        $attendanceId = (int) $attendance['attendance_id'];
        $exitStmt->bind_param('i', $attendanceId);
        $exitStmt->execute();
        $exitStmt->close();
    } else {
        $attendanceType = 'EXIT_DONE';
    }

    $logStmt = $mysqli->prepare(
        'INSERT INTO member_scan_logs (member_id, rfid_uid, scanned_at) VALUES (?, ?, NOW())'
    );
    $logStmt->bind_param('is', $studentId, $uid);
    $logStmt->execute();
    $logStmt->close();

    echo json_encode([
        'success' => true,
        'name' => $student['member_name'],
        'semester' => $student['semester'],
        'attendance' => $attendanceType,
    ]);
}

$stmt->close();
$mysqli->close();
