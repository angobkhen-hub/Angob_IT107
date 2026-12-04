<?php
// Admin-only security activity for the last 7 days (read from activity_log). Requires role = 'admin'.
require_once __DIR__ . '/lib.php';

$userId = requireLogin();
$pdo = getDb();

// Role is read from the database, same check as admin_data.php.
$stmt = $pdo->prepare('SELECT role FROM users WHERE id = ? LIMIT 1');
$stmt->execute([$userId]);
if ($stmt->fetchColumn() !== 'admin') {
    logEvent('ADMIN_ACCESS_DENIED', null, $userId, 'attempted admin security data access');
    jsonOut(['success' => false, 'error' => 'Access denied. Admin privileges required.'], 403);
}

// Find the date column of activity_log (taken from a fixed list, never from the request).
$cols = $pdo->query('SHOW COLUMNS FROM activity_log')->fetchAll(PDO::FETCH_COLUMN);
$col = null;
foreach (['created_at', 'logged_at', 'event_time', 'occurred_at', 'timestamp', 'created'] as $c) {
    if (in_array($c, $cols, true)) { $col = $c; break; }
}
if (!$col) jsonOut(['success' => false, 'error' => 'activity_log has no date column I recognise.'], 500);

$rows = $pdo->query("SELECT DATE(`$col`) AS d, event_type, COUNT(*) AS n
                     FROM activity_log
                     WHERE `$col` >= DATE_SUB(CURDATE(), INTERVAL 6 DAY)
                     GROUP BY d, event_type")->fetchAll();

// Sort raw event names into groups for the chart.
function secGroup(string $t): ?string {
    if (preg_match('/^LOCKOUT/', $t)) return 'lockout';
    if (preg_match('/IP_BLOCK/', $t)) return 'ipblock';
    if (preg_match('/^OTP_(FAILED|EXPIRED|CANCEL)/', $t)) return 'code';
    if (preg_match('/LOGIN.*(FAIL|BAD|INVALID|WRONG)|(FAIL|BAD|INVALID|WRONG).*LOGIN/', $t)) return 'failed';
    if (preg_match('/REGISTER|SIGNUP|ACCOUNT_CREATED/', $t)) return 'register';
    if (preg_match('/LOGIN.*(SUCCESS|OK)|LOGGED_IN|LOGIN_COMPLETE/', $t)) return 'login';
    return null;
}

$days = [];
for ($i = 6; $i >= 0; $i--) $days[] = date('Y-m-d', strtotime("-$i day"));
$series = [];
foreach (['failed', 'lockout', 'ipblock', 'code', 'register', 'login'] as $g) $series[$g] = array_fill_keys($days, 0);
$types = [];
foreach ($rows as $r) {
    $n = (int) $r['n'];
    $types[$r['event_type']] = ($types[$r['event_type']] ?? 0) + $n;
    $g = secGroup($r['event_type']);
    if ($g && isset($series[$g][$r['d']])) $series[$g][$r['d']] += $n;
}
arsort($types);

jsonOut(['success' => true, 'days' => $days, 'series' => array_map('array_values', $series), 'types' => array_slice($types, 0, 14, true)]);
//jaja