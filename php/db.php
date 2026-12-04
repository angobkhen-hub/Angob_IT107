<?php
// Bootstrap: loaded first by every endpoint.
date_default_timezone_set('Asia/Manila');

$cfgFile = dirname($_SERVER['DOCUMENT_ROOT']) . '/private/config.php';   // outside the web root
if (!is_file($cfgFile)) { http_response_code(500); header('Content-Type: application/json'); die('{"success":false,"error":"Server is not configured."}'); }
require_once $cfgFile;

const STATIONS = ['Barangay Caloc-an', 'Barangay Marcos', 'Barangay Buhang', 'Barangay Santo Rosario',
'Barangay Santo Niño', 'Barangay Dahican', 'Barangay Poblacion', 'Barangay Lawaan'];

ini_set('display_errors', '0');
ini_set('log_errors', '1');
ini_set('error_log', dirname($cfgFile) . '/error.log');
set_exception_handler(function (Throwable $e) {
    error_log($e->getMessage());
    jsonOut(['success' => false, 'error' => 'Something went wrong. Please try again later.'], 500);
});

header('Content-Type: application/json; charset=utf-8');
header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');

session_set_cookie_params(['path' => '/', 'httponly' => true, 'samesite' => 'Strict']);
session_start();

function getDb(): PDO {
    static $pdo = null;
    if ($pdo === null) {
        $dsn = 'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=' . DB_CHARSET;
        try {
            $pdo = new PDO($dsn, DB_USER, DB_PASS, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
            ]);
            // Keep MySQL NOW() on the same timezone as PHP so expiry and lockout math agree.
            $pdo->exec("SET time_zone = '+08:00'");
        } catch (PDOException $e) {
            error_log('DB connection failed: ' . $e->getMessage());
            jsonOut(['success' => false, 'error' => 'Something went wrong. Please try again later.'], 500);
        }
    }
    return $pdo;
}
function jsonOut(array $data, int $code = 200): void {
    http_response_code($code);
    echo json_encode($data);
    exit;
}
function input(): array { return json_decode(file_get_contents('php://input'), true) ?? []; }
function requireLogin(): string {
    if (empty($_SESSION['user_id'])) jsonOut(['success' => false, 'error' => 'login'], 401);
    return $_SESSION['user_id'];
}
// Append-only activity log (never UPDATE or DELETE this table).
function logEvent(string $type, ?string $username = null, ?string $userId = null, ?string $details = null): void {
    try {
        getDb()->prepare('INSERT INTO activity_log (event_type, username_typed, user_id, ip_address, user_agent, details)
                          VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([$type, $username, $userId, $_SERVER['REMOTE_ADDR'] ?? '',
                       substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 255), $details]);
    } catch (Throwable $e) { error_log('logEvent failed: ' . $e->getMessage()); }
}

// Idle timeout (server-side, 15 minutes). Runs on every request.
if (!empty($_SESSION['user_id'])) {
    $idle = defined('IDLE_TIMEOUT_SEC') ? (int) IDLE_TIMEOUT_SEC : 900;
    if (time() - ($_SESSION['last_activity'] ?? time()) > $idle) {
        $uid = $_SESSION['user_id'];
        session_unset();
        session_destroy();
        session_start();
        session_regenerate_id(true);
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
        logEvent('SESSION_TIMEOUT', null, (string) $uid);
    } elseif (empty($_GET['bg']) || !isset($_SESSION['last_activity'])) {
        // Only real user actions keep the session alive. Background auto-refresh
        // requests (marked ?bg=1 by dashboard.js) must not reset the idle timer.
        $_SESSION['last_activity'] = time();
    }
}

// CSRF: every POST must carry the session's secret token.
if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(32));
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($_SESSION['csrf'], $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '')) {
        logEvent('CSRF_REJECTED');
        jsonOut(['success' => false, 'error' => 'csrf'], 403);
    }
}//lalla