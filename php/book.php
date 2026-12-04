<?php
// POST { mode: 'slot'|'queue', station_id, service_id, date, slot_time, reason }
require_once __DIR__ . '/lib.php';
$userId = requireLogin();
$in = input(); $pdo = getDb(); $now = new DateTimeImmutable('now'); $today = $now->format('Y-m-d');
housekeeping($pdo, $now);

$mode = ($in['mode'] ?? 'slot') === 'queue' ? 'queue' : 'slot';
$reason = trim((string) ($in['reason'] ?? ''));
$fail = fn(array $e, int $c = 422) => jsonOut(['success' => false, 'errors' => $e], $c);

if ($reason === '') $fail(['reason' => 'Please tell us the reason for your visit.']);
if (mb_strlen($reason) > 255) $fail(['reason' => 'Please keep the reason under 255 characters.']);
if (isEmergency($reason)) { logEvent('EMERGENCY_FLAG', null, $userId); jsonOut(['success' => false, 'emergency' => true, 'message' => EMERGENCY_MSG], 422); }

$s = $pdo->prepare('SELECT * FROM stations WHERE id = ? AND active = 1'); $s->execute([(int) ($in['station_id'] ?? 0)]); $st = $s->fetch();
$s = $pdo->prepare('SELECT * FROM services WHERE id = ?'); $s->execute([(int) ($in['service_id'] ?? 0)]); $svc = $s->fetch();
if (!$st) $fail(['barangay' => 'Choose a health station.']);
if (!$svc) $fail(['general' => 'Choose a service.']);

if ($until = noShowBlockUntil($pdo, $userId, $now))
    $fail(['general' => 'Booking is paused until ' . date('M j, Y', strtotime($until)) . ' because of missed appointments. You can still walk in to the station.'], 403);

$slotTime = null;
if ($mode === 'queue') {
    $date = $today;
    $t = $now->format('H:i:s');
    if (!(int) $st['active'] || !csvHas($st['open_days'], (int) $now->format('N')) || $t < $st['open_time'] || $t >= $st['close_time'])
        $fail(['general' => $st['name'] . ' is not open for walk-ins right now. Book a time slot instead.']);
} else {
    $d = parseDate((string) ($in['date'] ?? ''));
    if (!$d) $fail(['general' => 'Choose a date.']);
    $date = $d->format('Y-m-d');
    if ($date < $today || $date > $now->modify('+' . BOOK_DAYS_AHEAD . ' days')->format('Y-m-d')) $fail(['general' => 'Pick a date within the next ' . BOOK_DAYS_AHEAD . ' days.']);
    $slotTime = preg_match('/^\d{2}:\d{2}$/', (string) ($in['slot_time'] ?? '')) ? $in['slot_time'] . ':00' : '';
    if (!in_array($slotTime, generateSlots($st, $date), true)) $fail(['general' => 'That time is not available. Pick another slot.']);
    if (new DateTimeImmutable("$date $slotTime") < $now->modify('+' . MIN_LEAD_MIN . ' minutes')) $fail(['general' => 'That time has passed or is too soon. Pick a later slot.']);
}
if (!csvHas($svc['days'], (int) (new DateTimeImmutable($date))->format('N'))) $fail(['general' => $svc['name'] . ' is only offered on ' . dayNames($svc['days']) . '.']);

$u = $pdo->prepare('SELECT dob FROM users WHERE id = ?'); $u->execute([$userId]); $dob = $u->fetchColumn() ?: null;

try {
    $pdo->beginTransaction();
    $pdo->prepare('SELECT id FROM stations WHERE id = ? FOR UPDATE')->execute([$st['id']]);   // serialises bookings per station

    $q = $pdo->prepare('SELECT id FROM visits WHERE user_id = ? AND service_id = ? AND visit_date >= ? AND status IN (' . ACTIVE . ') LIMIT 1');
    $q->execute([$userId, $svc['id'], $today]);
    if ($q->fetch()) { $pdo->rollBack(); $fail(['general' => 'You already have an active ' . $svc['name'] . ' booking. Cancel it first to book another.'], 409); }

    if ($slotTime) {
        $q = $pdo->prepare('SELECT COUNT(*) FROM visits WHERE station_id = ? AND visit_date = ? AND slot_time = ? AND status IN (' . COUNTED . ')');
        $q->execute([$st['id'], $date, $slotTime]);
        if ((int) $q->fetchColumn() >= (int) $st['slot_capacity']) { $pdo->rollBack(); $fail(['general' => 'Sorry, that slot just filled up. Pick another time.'], 409); }
    }
    $q = $pdo->prepare('SELECT COALESCE(MAX(queue_number), 0) + 1 FROM visits WHERE station_id = ? AND visit_date = ?');
    $q->execute([$st['id'], $date]); $qn = (int) $q->fetchColumn();

    $pdo->prepare('INSERT INTO visits (user_id, barangay, station_id, service_id, reason, queue_number, visit_date, slot_time, priority, status)
                   VALUES (?,?,?,?,?,?,?,?,?,?)')
        ->execute([$userId, $st['name'], $st['id'], $svc['id'], encReason($reason), $qn, $date, $slotTime, priorityFor($dob, $now), $slotTime ? 'booked' : 'waiting']);
    $id = (int) $pdo->lastInsertId();
    $code = sprintf('MQ-%s-%04d', date('md', strtotime($date)), $id);
    $pdo->prepare('UPDATE visits SET booking_code = ? WHERE id = ?')->execute([$code, $id]);
    $pdo->commit();
    logEvent('VISIT_BOOKED', null, $userId, "visit $id $code");
} catch (PDOException $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    error_log('Booking failed: ' . $e->getMessage());
    $fail(['general' => "We couldn't book your visit. Please try again."], 500);
}

$msg = $slotTime
    ? "Booked: {$svc['name']} at {$st['name']}, " . date('D, M j', strtotime($date)) . ' at ' . label12($slotTime) . ". Your code is $code. Check in 15 minutes before your slot."
    : "You're in today's queue at {$st['name']}. Your number is #$qn. Code: $code.";
jsonOut(['success' => true, 'message' => $msg, 'code' => $code]);
//kakak