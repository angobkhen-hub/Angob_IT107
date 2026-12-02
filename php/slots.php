<?php
// GET php/slots.php?station_id=1&service_id=2&date=2026-11-16  ->  times with how many places are left
require_once __DIR__ . '/lib.php';
requireLogin();
$pdo = getDb(); $now = new DateTimeImmutable('now');
$date = parseDate((string) ($_GET['date'] ?? ''));
$s = $pdo->prepare('SELECT * FROM stations WHERE id = ? AND active = 1'); $s->execute([(int) ($_GET['station_id'] ?? 0)]); $st = $s->fetch();
$s = $pdo->prepare('SELECT * FROM services WHERE id = ?'); $s->execute([(int) ($_GET['service_id'] ?? 0)]); $svc = $s->fetch();
if (!$st || !$svc || !$date) jsonOut(['success' => false, 'error' => 'Choose a station, service and date.'], 422);

$d = $date->format('Y-m-d'); $dow = (int) $date->format('N'); $today = $now->format('Y-m-d');
$closed = function (string $why) { jsonOut(['success' => true, 'open' => false, 'reason' => $why, 'slots' => []]); };
if ($d < $today || $d > $now->modify('+' . BOOK_DAYS_AHEAD . ' days')->format('Y-m-d')) $closed('Pick a date within the next ' . BOOK_DAYS_AHEAD . ' days.');
if (!csvHas($st['open_days'], $dow)) $closed($st['name'] . ' is closed on this day. Open: ' . dayNames($st['open_days']) . '.');
if (!csvHas($svc['days'], $dow)) $closed($svc['name'] . ' is only offered on ' . dayNames($svc['days']) . '.');
$slots = slotList($pdo, $st, $d, $now);
jsonOut(['success' => true, 'open' => (bool) $slots, 'reason' => $slots ? '' : 'No times available on this day.', 'slots' => $slots]);