<?php
// Lockout + IP block helpers (handout 8.3 and protection 5).
require_once __DIR__ . '/db.php';

// How many failures for this identifier in the last 10 minutes.
function recentFailures(string $identifier): int {
    $s = getDb()->prepare("SELECT COUNT(*) FROM login_attempts WHERE identifier = ? AND attempted_at > DATE_SUB(NOW(), INTERVAL 10 MINUTE)");
    $s->execute([$identifier]);
    return (int) $s->fetchColumn();
}

// IP failures in the last 10 minutes across all usernames.
function ipFailures(string $ip): int {
    $s = getDb()->prepare("SELECT COUNT(*) FROM login_attempts WHERE ip_address = ? AND attempted_at > DATE_SUB(NOW(), INTERVAL 10 MINUTE)");
    $s->execute([$ip]);
    return (int) $s->fetchColumn();
}

// Current lock state for an identifier. Returns ['locked' => bool, 'seconds' => int, 'tier' => int].
// The remaining time is computed by MySQL so PHP/MySQL timezone differences can't distort it.
function lockState(string $identifier): array {
    $s = getDb()->prepare('SELECT tier, TIMESTAMPDIFF(SECOND, NOW(), locked_until) AS secs
                           FROM login_attempts
                           WHERE identifier = ? AND locked_until IS NOT NULL AND locked_until > NOW()
                           ORDER BY locked_until DESC LIMIT 1');
    $s->execute([$identifier]);
    $r = $s->fetch();
    if (!$r) return ['locked' => false, 'seconds' => 0, 'tier' => 0];
    $secs = max(0, (int) $r['secs']);
    return ['locked' => $secs > 0, 'seconds' => $secs, 'tier' => (int) $r['tier']];
}

// Record a failed attempt and apply progressive lockout. Returns the tier reached (0 = none).
// Tier 1 at 3 failures, tier 2 at 6, tier 3 at 9.
function recordFailure(string $identifier, string $ip): int {
    $db = getDb();
    $db->prepare('INSERT INTO login_attempts (identifier, ip_address, attempted_at) VALUES (?,?,NOW())')->execute([$identifier, $ip]);
    $n = recentFailures($identifier);
    $tier = 0;
    if ($n >= 9) $tier = 3;
    elseif ($n >= 6) $tier = 2;
    elseif ($n >= 3) $tier = 1;
    if ($tier > 0) {
        $secs = match ($tier) { 1 => LOCKOUT_TIER_1, 2 => LOCKOUT_TIER_2, default => LOCKOUT_TIER_3 };
        $db->prepare('UPDATE login_attempts SET failed_count = ?, tier = ?, locked_until = DATE_ADD(NOW(), INTERVAL ? SECOND) WHERE identifier = ? ORDER BY id DESC LIMIT 1')
           ->execute([$n, $tier, $secs, $identifier]);
        // Note: the LOCKOUT_TIER_x event is logged by login.php, so it is not logged here (avoids duplicates).
    }
    return $tier;
}

// Clear failures after a successful log-in.
function clearFailures(string $identifier): void {
    getDb()->prepare('DELETE FROM login_attempts WHERE identifier = ?')->execute([$identifier]);
}

// Returns true if this IP has exceeded the threshold in the last window.
function ipBlocked(string $ip): bool {
    $n = ipFailures($ip);
    if ($n < IP_BLOCK_THRESHOLD) return false;
    // Log once per window, not on every blocked request.
    $s = getDb()->prepare("SELECT 1 FROM activity_log WHERE event_type = 'IP_BLOCKED' AND ip_address = ? AND created_at > DATE_SUB(NOW(), INTERVAL " . (int) IP_BLOCK_MINUTES . ' MINUTE) LIMIT 1');
    $s->execute([$ip]);
    if (!$s->fetch()) logEvent('IP_BLOCKED', null, null, 'ip exceeded ' . IP_BLOCK_THRESHOLD . ' failures in 10 min');
    return true;
}