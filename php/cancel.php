<?php
require_once __DIR__ . '/lib.php';
$userId = requireLogin();
$id = (int) (input()['id'] ?? 0);
$pdo = getDb(); $now = new DateTimeImmutable('now');
$s = $pdo->prepare('SELECT id, status, visit_date, slot_time FROM visits WHERE id = ? AND user_id = ?');
$s->execute([$id, $userId]); $v = $s->fetch();
if (!$v || !in_array($v['status'], ['booked', 'waiting', 'checked_in'], true))
    jsonOut(['success' => false, 'message' => 'This visit can no longer be cancelled.']);
if (!canCancel($v, $now))
    jsonOut(['success' => false, 'message' => 'Free cancellation ended 2 hours before your slot. Please contact the station.']);
$u = $pdo->prepare("UPDATE visits SET status = 'cancelled' WHERE id = ? AND user_id = ? AND status = ?");
$u->execute([$id, $userId, $v['status']]);
if ($u->rowCount()) logEvent('VISIT_CANCELLED', null, $userId, "visit $id");
jsonOut(['success' => $u->rowCount() > 0, 'message' => $u->rowCount() ? 'Visit cancelled.' : 'Could not cancel.']);
//jall