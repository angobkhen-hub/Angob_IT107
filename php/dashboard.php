<?php
require_once __DIR__ . '/lib.php';
$userId = requireLogin();
$pdo = getDb(); $now = new DateTimeImmutable('now'); $today = $now->format('Y-m-d');
housekeeping($pdo, $now);

$s = $pdo->prepare('SELECT v.id, v.station_id, v.barangay, v.reason, v.queue_number, v.visit_date, v.slot_time, v.status, v.priority,
                           v.booking_code, sv.name AS service, COALESCE(v.slot_time, TIME(v.created_at)) AS eff
                    FROM visits v LEFT JOIN services sv ON sv.id = v.service_id
                    WHERE v.user_id = ? ORDER BY v.visit_date DESC, eff DESC, v.id DESC LIMIT 50');
$s->execute([$userId]);
$visits = $s->fetchAll();
$active = [];
foreach ($visits as &$v) {
    $v['reason'] = decReason($v['reason']);
    $v['can_cancel'] = canCancel($v, $now);
    if (in_array($v['status'], ['booked', 'checked_in', 'waiting', 'in_progress'], true) && $v['visit_date'] >= $today) $active[] = $v;
}
unset($v);
usort($active, fn($a, $b) => [$a['visit_date'], $a['eff']] <=> [$b['visit_date'], $b['eff']]);
$a = $active[0] ?? null;

$ahead = null;   // people served before this patient; only once they are checked in or queued today
if ($a && $a['visit_date'] === $today && in_array($a['status'], ['checked_in', 'waiting', 'in_progress'], true)) {
    if ($a['status'] === 'in_progress') $ahead = 0;
    else {
        $q = $pdo->prepare("SELECT COUNT(*) FROM visits WHERE station_id = ? AND visit_date = ? AND id <> ? AND status IN ('checked_in','waiting','in_progress')
            AND (status = 'in_progress' OR priority < ? OR (priority = ? AND (COALESCE(slot_time, TIME(created_at)) < ?
                 OR (COALESCE(slot_time, TIME(created_at)) = ? AND id < ?))))");
        $q->execute([$a['station_id'], $today, $a['id'], $a['priority'], $a['priority'], $a['eff'], $a['eff'], $a['id']]);
        $ahead = (int) $q->fetchColumn();
    }
}

$stations = $pdo->query('SELECT id, name, open_days, open_time, close_time FROM stations WHERE active = 1 ORDER BY name')->fetchAll();
$services = $pdo->query('SELECT id, name, days FROM services ORDER BY name')->fetchAll();
$c = $pdo->prepare("SELECT barangay, COUNT(*) FROM visits WHERE visit_date = ? AND status IN ('checked_in','waiting','in_progress') GROUP BY barangay");
$c->execute([$today]);

jsonOut(['success' => true, 'fullName' => $_SESSION['full_name'] ?? '', 'today' => $today, 'maxDays' => BOOK_DAYS_AHEAD,
         'stations' => $stations, 'services' => $services, 'counts' => $c->fetchAll(PDO::FETCH_KEY_PAIR),
         'visits' => $visits, 'active' => $a, 'ahead' => $ahead, 'blockedUntil' => noShowBlockUntil($pdo, $userId, $now)]);//kakka