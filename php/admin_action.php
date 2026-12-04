<?php
// Staff/admin actions: check_in, call_next, mark_done, mark_no_show, cancel, walk_in.
require_once __DIR__ . '/lib.php';

$userId = requireLogin();
$pdo = getDb();

$stmt = $pdo->prepare('SELECT role FROM users WHERE id = ? LIMIT 1');
$stmt->execute([$userId]);
if ($stmt->fetchColumn() !== 'admin') {
    logEvent('ADMIN_ACCESS_DENIED', null, $userId, 'attempted admin action');
    jsonOut(['success' => false, 'error' => 'Access denied. Admin privileges required.'], 403);
}

$in = input();
$action = (string) ($in['action'] ?? '');
$now = new DateTimeImmutable('now');
$today = $now->format('Y-m-d');

function loadVisit(PDO $pdo, string $userId, int $visitId): ?array {
    $s = $pdo->prepare('SELECT id, status, visit_date, slot_time, priority, station_id, queue_number, user_id
                        FROM visits WHERE id = ?');
    $s->execute([$visitId]);
    return $s->fetch() ?: null;
}

$fail = fn(string $msg, int $code = 422) => jsonOut(['success' => false, 'error' => $msg], $code);

switch ($action) {
    case 'check_in':
        $v = loadVisit($pdo, $userId, (int) ($in['id'] ?? 0));
        if (!$v) $fail('Visit not found.', 404);
        if (!in_array($v['status'], ['booked', 'waiting'], true)) $fail('Only booked or waiting patients can check in.');
        $pdo->prepare("UPDATE visits SET status = 'checked_in', checked_in_at = NOW() WHERE id = ?")->execute([$v['id']]);
        logEvent('VISIT_CHECKED_IN', null, $v['user_id'], "visit {$v['id']}");
        jsonOut(['success' => true, 'message' => 'Patient checked in.']);

    case 'call_next':
        // Pick the highest-priority waiting/checked-in patient for a station today.
        $stationId = (int) ($in['station_id'] ?? 0);
        if (!$stationId) $fail('Choose a station.');

        // Only one patient can be "in progress" per station at a time.
        $busy = $pdo->prepare("SELECT id FROM visits WHERE station_id = ? AND visit_date = ? AND status = 'in_progress' LIMIT 1");
        $busy->execute([$stationId, $today]);
        if ($busy->fetch()) $fail('Another patient is already being served at this station. Mark them done first.');

        $next = $pdo->prepare("SELECT id, user_id FROM visits
            WHERE station_id = ? AND visit_date = ? AND status IN ('checked_in','waiting')
            ORDER BY priority ASC, COALESCE(slot_time, TIME(created_at)) ASC, id ASC
            LIMIT 1");
        $next->execute([$stationId, $today]);
        $row = $next->fetch();
        if (!$row) $fail('No patients waiting at this station.');

        $pdo->prepare("UPDATE visits SET status = 'in_progress', called_at = NOW() WHERE id = ?")->execute([$row['id']]);
        logEvent('VISIT_CALLED', null, $row['user_id'], "visit {$row['id']}");
        jsonOut(['success' => true, 'message' => 'Next patient called.', 'visit_id' => (int) $row['id']]);

    case 'mark_done':
        $v = loadVisit($pdo, $userId, (int) ($in['id'] ?? 0));
        if (!$v) $fail('Visit not found.', 404);
        if (!in_array($v['status'], ['in_progress', 'checked_in', 'waiting'], true)) $fail('This visit cannot be marked done.');
        $pdo->prepare("UPDATE visits SET status = 'done', completed_at = NOW() WHERE id = ?")->execute([$v['id']]);
        logEvent('VISIT_DONE', null, $v['user_id'], "visit {$v['id']}");
        jsonOut(['success' => true, 'message' => 'Visit marked done.']);

    case 'mark_no_show':
        $v = loadVisit($pdo, $userId, (int) ($in['id'] ?? 0));
        if (!$v) $fail('Visit not found.', 404);
        if (!in_array($v['status'], ['booked', 'checked_in', 'waiting'], true)) $fail('This visit cannot be marked as no-show.');
        $pdo->prepare("UPDATE visits SET status = 'no_show' WHERE id = ?")->execute([$v['id']]);
        logEvent('VISIT_NO_SHOW', null, $v['user_id'], "visit {$v['id']}");
        jsonOut(['success' => true, 'message' => 'Marked as no-show.']);

    case 'cancel':
        $v = loadVisit($pdo, $userId, (int) ($in['id'] ?? 0));
        if (!$v) $fail('Visit not found.', 404);
        if (!in_array($v['status'], ['booked', 'checked_in', 'waiting'], true)) $fail('This visit cannot be cancelled.');
        $pdo->prepare("UPDATE visits SET status = 'cancelled' WHERE id = ?")->execute([$v['id']]);
        logEvent('VISIT_CANCELLED_BY_STAFF', null, $v['user_id'], "visit {$v['id']}");
        jsonOut(['success' => true, 'message' => 'Visit cancelled.']);

    case 'walk_in':
        // Register a walk-in patient who has no account yet — look up by ID number.
        $patientId = trim((string) ($in['patient_id'] ?? ''));
        $reason = trim((string) ($in['reason'] ?? ''));
        $stationId = (int) ($in['station_id'] ?? 0);
        $serviceId = (int) ($in['service_id'] ?? 0);

        if ($patientId === '') $fail('Enter the patient ID number (xxxx-xxxx).');
        if ($reason === '') $fail('Enter the reason for the visit.');
        if (!$stationId) $fail('Choose a station.');

        $u = $pdo->prepare('SELECT id, dob FROM users WHERE id = ? LIMIT 1');
        $u->execute([$patientId]);
        $patient = $u->fetch();
        if (!$patient) $fail('No registered patient with that ID number. Ask them to register first.');

        $st = $pdo->prepare('SELECT * FROM stations WHERE id = ? AND active = 1');
        $st->execute([$stationId]);
        $station = $st->fetch();
        if (!$station) $fail('Station not found.');

        // Opening hours check
        $t = $now->format('H:i:s');
        if (!csvHas($station['open_days'], (int) $now->format('N')) || $t < $station['open_time'] || $t >= $station['close_time'])
            $fail($station['name'] . ' is closed right now.');

        if (isEmergency($reason)) {
            logEvent('EMERGENCY_FLAG', null, $patient['id'], 'walk-in');
            jsonOut(['success' => false, 'emergency' => true, 'message' => EMERGENCY_MSG], 422);
        }

        $pdo->beginTransaction();
        try {
            $q = $pdo->prepare('SELECT COALESCE(MAX(queue_number), 0) + 1 FROM visits WHERE station_id = ? AND visit_date = ?');
            $q->execute([$stationId, $today]);
            $qn = (int) $q->fetchColumn();

            $pdo->prepare('INSERT INTO visits (user_id, barangay, station_id, service_id, reason, queue_number, visit_date, priority, status, checked_in_at)
                           VALUES (?,?,?,?,?,?,?,?,?, NOW())')
                ->execute([$patient['id'], $station['name'], $stationId, $serviceId ?: null, encReason($reason),
                           $qn, $today, priorityFor($patient['dob'], $now), 'checked_in']);
            $id = (int) $pdo->lastInsertId();
            $code = sprintf('MQ-%s-%04d', date('md'), $id);
            $pdo->prepare('UPDATE visits SET booking_code = ? WHERE id = ?')->execute([$code, $id]);
            $pdo->commit();
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            error_log('Walk-in failed: ' . $e->getMessage());
            $fail('Could not register the walk-in. Try again.', 500);
        }
        logEvent('WALK_IN_REGISTERED', null, $patient['id'], "visit $id $code");
        jsonOut(['success' => true, 'message' => "Walk-in registered. Number #$qn, code $code."]);

    default:
        $fail('Unknown action.', 400);
}
//hahah