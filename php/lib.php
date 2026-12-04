<?php
// Shared booking helpers for book.php, slots.php, dashboard.php, cancel.php.
require_once __DIR__ . '/db.php';
date_default_timezone_set('Asia/Manila');

const AUTO_NO_SHOW      = false;  // switch to true once staff can check patients in, or every booking becomes a no-show
const BOOK_DAYS_AHEAD   = 14;
const MIN_LEAD_MIN      = 30;     // a slot must start at least this many minutes from now
const CANCEL_CUTOFF_MIN = 120;    // free cancellation until 2 hours before the slot
const GRACE_MIN         = 15;     // late check-in allowance
const NOSHOW_LIMIT      = 3;
const NOSHOW_BLOCK_DAYS = 30;
const COUNTED = "'booked','checked_in','waiting','in_progress','done'";   // statuses that use up a slot
const ACTIVE  = "'booked','checked_in','waiting','in_progress'";
const EMERGENCY_MSG = 'Your symptoms may be an emergency. Please do not wait for a booking. Call 911 or go to the nearest hospital now.';

function csvHas(?string $csv, int $dow): bool {   // day lists use ISO weekdays: 1=Mon ... 7=Sun
    if ($csv === null || trim($csv) === '') return true;
    return in_array((string) $dow, array_map('trim', explode(',', $csv)), true);
}
function dayNames(?string $csv): string {
    $n = [1 => 'Mon', 2 => 'Tue', 3 => 'Wed', 4 => 'Thu', 5 => 'Fri', 6 => 'Sat', 7 => 'Sun'];
    $o = []; foreach (explode(',', (string) $csv) as $d) if (isset($n[(int) $d])) $o[] = $n[(int) $d];
    return implode(', ', $o);
}
function secs(?string $t): ?int { if (!$t) return null; $p = explode(':', $t); return (int) $p[0] * 3600 + (int) $p[1] * 60; }
function hms(int $s): string { return sprintf('%02d:%02d:00', intdiv($s, 3600), intdiv($s % 3600, 60)); }
function label12(string $t): string { return date('g:i A', strtotime("1970-01-01 $t")); }
function parseDate(string $s): ?DateTimeImmutable {
    $d = DateTimeImmutable::createFromFormat('!Y-m-d', $s);
    return ($d && $d->format('Y-m-d') === $s) ? $d : null;
}

// All slot start times ('HH:MM:SS') a station offers on a date, lunch break removed.
function generateSlots(array $st, string $date): array {
    $dow = (int) (new DateTimeImmutable($date))->format('N');
    if (!(int) $st['active'] || !csvHas($st['open_days'], $dow)) return [];
    $step = max(5, (int) $st['slot_minutes']) * 60;
    $open = secs($st['open_time']); $close = secs($st['close_time']);
    $ls = secs($st['lunch_start']); $le = secs($st['lunch_end']);
    $out = [];
    for ($t = $open; $t + $step <= $close; $t += $step) {
        if ($ls !== null && $le !== null && $t < $le && $t + $step > $ls) continue;
        $out[] = hms($t);
    }
    return $out;
}
function slotList(PDO $pdo, array $st, string $date, DateTimeImmutable $now): array {
    $times = generateSlots($st, $date);
    if (!$times) return [];
    $q = $pdo->prepare('SELECT slot_time, COUNT(*) FROM visits WHERE station_id = ? AND visit_date = ? AND slot_time IS NOT NULL
                        AND status IN (' . COUNTED . ') GROUP BY slot_time');
    $q->execute([$st['id'], $date]);
    $taken = $q->fetchAll(PDO::FETCH_KEY_PAIR);
    $cap = (int) $st['slot_capacity']; $limit = $now->modify('+' . MIN_LEAD_MIN . ' minutes'); $out = [];
    foreach ($times as $t) {
        $n = (int) ($taken[$t] ?? 0);
        $status = new DateTimeImmutable("$date $t") < $limit ? 'past' : ($n >= $cap ? 'full' : 'open');
        $out[] = ['time' => substr($t, 0, 5), 'label' => label12($t), 'taken' => $n, 'capacity' => $cap, 'status' => $status];
    }
    return $out;
}

// --- Privacy: reasons for visit are health data, so they are encrypted (AES-256-GCM) with ENC_KEY. ---
function encKey(): ?string {
    if (!defined('ENC_KEY') || !preg_match('/^[0-9a-f]{64}$/i', ENC_KEY) || ENC_KEY === str_repeat('0', 64)) return null;
    return hex2bin(ENC_KEY);
}
function encReason(string $t): string {
    $k = encKey();
    if ($k === null) { error_log('ENC_KEY not set: storing reason unencrypted'); return $t; }
    $iv = random_bytes(12); $tag = '';
    $c = openssl_encrypt($t, 'aes-256-gcm', $k, OPENSSL_RAW_DATA, $iv, $tag);
    return 'enc:' . base64_encode($iv . $tag . $c);
}
function decReason(string $s): string {
    if (strncmp($s, 'enc:', 4) !== 0) return $s;   // older rows were saved as plain text
    $k = encKey(); $raw = base64_decode(substr($s, 4), true);
    if ($k === null || $raw === false || strlen($raw) < 28) return '[unreadable]';
    $p = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', $k, OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
    return $p === false ? '[unreadable]' : $p;
}

// Keyword check only. The system never diagnoses; it just tells the patient to seek emergency care.
function isEmergency(string $t): bool {
    return (bool) preg_match('/chest\s*pain|difficulty\s*breathing|trouble\s*breathing|hard\s*to\s*breathe|can.?t\s*breathe|shortness\s*of\s*breath|heavy\s*bleeding|severe\s*bleeding|bleeding\s*heavily|unconscious|passed\s*out|seizure|convulsion|stroke|overdose|poison|suicid|hirap\s*huminga|sakit\s*sa\s*dibdib|matinding\s*pagdurugo|dumudugo|nawalan\s*ng\s*malay|nahimatay/i', $t);
}

// 2 = senior (60+) or infant (under 1). Emergency (1) and PWD/pregnant (2) are set by staff at check-in.
function priorityFor(?string $dob, DateTimeImmutable $now): int {
    if (!$dob) return 3;
    $age = (int) (new DateTimeImmutable($dob))->diff($now)->y;
    return ($age >= 60 || $age < 1) ? 2 : 3;
}

// End date of the booking block if the patient has 3+ no-shows in the last 90 days, else null.
function noShowBlockUntil(PDO $pdo, string $userId, DateTimeImmutable $now): ?string {
    $q = $pdo->prepare("SELECT COUNT(*) AS c, MAX(visit_date) AS last FROM visits WHERE user_id = ? AND status = 'no_show' AND visit_date >= ?");
    $q->execute([$userId, $now->modify('-90 days')->format('Y-m-d')]);
    $r = $q->fetch();
    if ((int) $r['c'] < NOSHOW_LIMIT) return null;
    $until = (new DateTimeImmutable($r['last']))->modify('+' . NOSHOW_BLOCK_DAYS . ' days');
    return $until >= $now->setTime(0, 0) ? $until->format('Y-m-d') : null;
}

function canCancel(array $v, DateTimeImmutable $now): bool {
    if (in_array($v['status'], ['waiting', 'checked_in'], true)) return true;
    if ($v['status'] !== 'booked' || !$v['slot_time']) return false;
    return (new DateTimeImmutable($v['visit_date'] . ' ' . $v['slot_time']))->getTimestamp() - $now->getTimestamp() >= CANCEL_CUTOFF_MIN * 60;
}

// Tidies yesterday's leftovers. Runs on every dashboard load.
function housekeeping(PDO $pdo, DateTimeImmutable $now): void {
    $today = $now->format('Y-m-d');
    $pdo->prepare("UPDATE visits SET status = 'cancelled' WHERE status IN ('waiting','checked_in') AND visit_date < ?")->execute([$today]);
    if (AUTO_NO_SHOW) {
        $pdo->prepare("UPDATE visits SET status = 'no_show' WHERE status = 'booked'
                       AND (visit_date < ? OR (visit_date = ? AND ADDTIME(slot_time, SEC_TO_TIME(?)) < ?))")
            ->execute([$today, $today, GRACE_MIN * 60, $now->format('H:i:s')]);
    }
}//lalla