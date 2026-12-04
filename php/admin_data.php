<?php
// Endpoint for admin dashboard data. Requires role = 'admin'.
require_once __DIR__ . '/lib.php';

$userId = requireLogin();
$pdo = getDb();

// Check if user is admin (role is read from the database, not trusted from the session)
$stmt = $pdo->prepare('SELECT role FROM users WHERE id = ? LIMIT 1');
$stmt->execute([$userId]);
$userRole = $stmt->fetchColumn();

if ($userRole !== 'admin') {
    logEvent('ADMIN_ACCESS_DENIED', null, $userId, 'attempted admin data access');
    jsonOut(['success' => false, 'error' => 'Access denied. Admin privileges required.'], 403);
}

logEvent('ADMIN_VIEWED_DASHBOARD', null, $userId);

$now = new DateTimeImmutable('now');
$today = $now->format('Y-m-d');

// Housekeeping
housekeeping($pdo, $now);

// The date the admin picked (defaults to today). Must be a real Y-m-d date.
$reqDate = (string) ($_GET['date'] ?? '');
$dt = DateTimeImmutable::createFromFormat('Y-m-d', $reqDate);
$viewDate = ($dt && $dt->format('Y-m-d') === $reqDate) ? $reqDate : $today;

// Selected station (default: all stations)
$stationId = isset($_GET['station_id']) && $_GET['station_id'] !== '' ? (int) $_GET['station_id'] : null;

// Get stations list
$stations = $pdo->query('SELECT id, name, active FROM stations ORDER BY name')->fetchAll();

// Station filter, as a prepared-statement parameter
$params = [$viewDate];
$stationWhere = '';
if ($stationId) {
    $stationWhere = ' AND v.station_id = ?';
    $params[] = $stationId;
}

// Stats for the selected date
$statsStmt = $pdo->prepare("SELECT
    COUNT(*) AS total,
    COALESCE(SUM(CASE WHEN v.status = 'booked' THEN 1 ELSE 0 END), 0) AS booked,
    COALESCE(SUM(CASE WHEN v.status = 'checked_in' THEN 1 ELSE 0 END), 0) AS checked_in,
    COALESCE(SUM(CASE WHEN v.status = 'waiting' THEN 1 ELSE 0 END), 0) AS waiting,
    COALESCE(SUM(CASE WHEN v.status = 'in_progress' THEN 1 ELSE 0 END), 0) AS in_progress,
    COALESCE(SUM(CASE WHEN v.status = 'done' THEN 1 ELSE 0 END), 0) AS done,
    COALESCE(SUM(CASE WHEN v.status = 'no_show' THEN 1 ELSE 0 END), 0) AS no_show,
    COALESCE(SUM(CASE WHEN v.status = 'cancelled' THEN 1 ELSE 0 END), 0) AS cancelled
    FROM visits v WHERE v.visit_date = ? $stationWhere");
$statsStmt->execute($params);
$stats = $statsStmt->fetch();

// Patient list for the selected date
$sql = "SELECT v.id, v.booking_code, v.queue_number, v.barangay, v.reason, v.status,
               v.visit_date, v.slot_time, v.priority, v.station_id, v.created_at, v.checked_in_at, v.called_at,
               u.full_name, u.mobile, u.dob, s.name AS service_name, st.name AS station_name
        FROM visits v
        JOIN users u ON u.id = v.user_id
        LEFT JOIN services s ON s.id = v.service_id
        LEFT JOIN stations st ON st.id = v.station_id
        WHERE v.visit_date = ? $stationWhere
        ORDER BY
          CASE v.status
            WHEN 'in_progress' THEN 1
            WHEN 'checked_in' THEN 2
            WHEN 'waiting' THEN 3
            WHEN 'booked' THEN 4
            WHEN 'done' THEN 5
            WHEN 'no_show' THEN 6
            WHEN 'cancelled' THEN 7
          END,
          v.priority ASC,
          COALESCE(v.slot_time, TIME(v.created_at)) ASC,
          v.id ASC";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$patients = $stmt->fetchAll();

foreach ($patients as &$p) {
    $p['reason'] = decReason($p['reason']);
    $p['age'] = $p['dob'] ? (new DateTimeImmutable($p['dob']))->diff($now)->y : null;
}
unset($p);

// Recent security flags
$flags = $pdo->query('SELECT * FROM security_flags ORDER BY created_at DESC LIMIT 10')->fetchAll();

// Services list for walk-in form
$services = $pdo->query('SELECT id, name FROM services ORDER BY name')->fetchAll();

jsonOut([
    'success' => true,
    'today' => $today,
    'date' => $viewDate,
    'stats' => $stats,
    'stations' => $stations,
    'services' => $services,
    'patients' => $patients,
    'flags' => $flags,
    'selected_station' => $stationId
]);
//ksp