<?php
ini_set('display_errors', 0);
error_reporting(E_ALL);
ini_set('log_errors', 1);
// config.php
date_default_timezone_set('Asia/Manila');

// ── Load credentials from .env ──
// Place .env one level above web root for best security.
// Falls back to same directory if not found above.
function loadEnv($path)
{
    if (!file_exists($path)) return;
    foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        if (str_starts_with(trim($line), '#') || !str_contains($line, '=')) continue;
        [$key, $val] = explode('=', $line, 2);
        $_ENV[trim($key)] = trim($val);
    }
}
loadEnv(__DIR__ . '/../.env');
if (empty($_ENV['DB_HOST'])) {
    $webRootEnv = __DIR__ . '/.env';
    if (file_exists($webRootEnv)) {
        // Bug #3 mitigation: warn in error log that .env is publicly accessible.
        // Move it one directory above the web root for production security.
        error_log("OJT SECURITY WARNING: .env file is inside the web root at {$webRootEnv}. Move it above the web root to prevent public access.");
    }
    loadEnv($webRootEnv);
}

define('DB_HOST', $_ENV['DB_HOST'] ?? '');
define('DB_USER', $_ENV['DB_USER'] ?? '');
define('DB_PASS', $_ENV['DB_PASS'] ?? '');
define('DB_NAME', $_ENV['DB_NAME'] ?? '');

try {
    $pdo = new PDO(
        "mysql:host=" . DB_HOST . ";dbname=" . DB_NAME . ";charset=utf8mb4",
        DB_USER,
        DB_PASS,
        [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]
    );
} catch (PDOException $e) {
    error_log("DB Error: " . $e->getMessage());
    die("A server error occurred. Please try again later.");
}

// ── Session ──
session_start();

// ── Auth helpers ──
function isLoggedIn()
{
    return isset($_SESSION['user_id']);
}
function requireLogin()
{
    if (!isLoggedIn()) {
        header("Location: login.php");
        exit;
    }
}
function getCurrentUser($pdo)
{
    if (!isLoggedIn()) return null;
    static $cachedUser = null;
    static $cachedId   = null;
    if ($cachedUser !== null && $cachedId === $_SESSION['user_id']) return $cachedUser;
    $stmt = $pdo->prepare("SELECT * FROM users WHERE id = ?");
    $stmt->execute([$_SESSION['user_id']]);
    $cachedUser = $stmt->fetch();
    $cachedId   = $_SESSION['user_id'];
    return $cachedUser;
}

// ── CSRF helpers ──
function csrfToken()
{
    if (empty($_SESSION['csrf_token']))
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    return $_SESSION['csrf_token'];
}
function csrfField()
{
    return '<input type="hidden" name="csrf_token" value="' . htmlspecialchars(csrfToken()) . '">';
}
function verifyCsrf()
{
    $token = $_POST['csrf_token'] ?? '';
    if (!hash_equals(csrfToken(), $token)) {
        http_response_code(403);
        die("Invalid CSRF token. Please go back and try again.");
    }
}

// ── Flash message helpers (PRG pattern) ──
function flashSet($type, $message)
{
    $_SESSION['flash'] = ['type' => $type, 'message' => $message];
}
function flashGet()
{
    if (!empty($_SESSION['flash'])) {
        $f = $_SESSION['flash'];
        unset($_SESSION['flash']);
        return $f;
    }
    return null;
}

// ── Visit tracking ──
// Tables/columns already exist (see schema dump) — no CREATE/ALTER at runtime.
// Requires: ALTER TABLE page_visits ADD KEY idx_user_date (user_id, visited_at);
function logVisit($pdo)
{
    if ($_SERVER['REQUEST_METHOD'] !== 'GET') return;
    $user_id = $_SESSION['user_id'] ?? null;
    if (!$user_id) return;                                   // don't log guests; bots inflate this
    $today = date('Y-m-d');
    if (($_SESSION['visit_logged'] ?? '') === $today) return; // zero queries on most loads

    $check = $pdo->prepare("SELECT 1 FROM page_visits WHERE user_id = ? AND visited_at >= ? AND visited_at < ? LIMIT 1");
    $check->execute([$user_id, "$today 00:00:00", date('Y-m-d', strtotime('+1 day')) . " 00:00:00"]);
    if (!$check->fetch()) {
        $u   = getCurrentUser($pdo);
        $now = date('Y-m-d H:i:s');
        $pdo->prepare("INSERT INTO page_visits (user_id, full_name, username, visited_at) VALUES (?,?,?,?)")
            ->execute([$user_id, $u['full_name'] ?? '', $u['username'] ?? '', $now]);
        $pdo->prepare("UPDATE users SET last_seen_at = ? WHERE id = ?")->execute([$now, $user_id]);
    }
    $_SESSION['visit_logged'] = $today;
}

// ── Date validation (real calendar date, within -5y .. +1y) ──
function validLogDate($d)
{
    $dt = DateTime::createFromFormat('Y-m-d', (string)$d);
    if (!$dt || $dt->format('Y-m-d') !== $d) return false;   // rejects 2026-99-99
    return $dt >= new DateTime('-5 years') && $dt <= new DateTime('+1 year');
}

// Auto-log every page load
logVisit($pdo);

// ── Login rate limiting (IP-based, stored in DB) ──
define('LOGIN_MAX_ATTEMPTS',    5);
define('LOGIN_LOCKOUT_SECONDS', 300); // 5 minutes

function _clientIp()
{
    return $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
}

function loginCheckLocked()
{
    global $pdo;
    $ip   = _clientIp();
    $stmt = $pdo->prepare("SELECT attempts, lock_until FROM login_rate_limit WHERE ip = ?");
    $stmt->execute([$ip]);
    $row  = $stmt->fetch();
    if (!$row) return null;
    if ($row['lock_until'] && time() < $row['lock_until']) {
        $remaining = $row['lock_until'] - time();
        return "Too many failed attempts. Try again in {$remaining} second(s).";
    }
    // Lock expired — clean it up
    if ($row['lock_until'] && time() >= $row['lock_until']) {
        $pdo->prepare("DELETE FROM login_rate_limit WHERE ip = ?")->execute([$ip]);
    }
    return null;
}

function loginRecordFailure()
{
    global $pdo;
    $ip  = _clientIp();
    $now = time();
    $pdo->prepare("INSERT INTO login_rate_limit (ip, attempts, lock_until, updated_at)
                   VALUES (?, 1, 0, ?)
                   ON DUPLICATE KEY UPDATE
                     attempts   = attempts + 1,
                     lock_until = IF(attempts + 1 >= ?, ? + ?, lock_until),
                     updated_at = ?")
        ->execute([
            $ip,
            $now,
            LOGIN_MAX_ATTEMPTS,
            $now,
            LOGIN_LOCKOUT_SECONDS,
            $now
        ]);
}

function loginResetAttempts()
{
    global $pdo;
    $pdo->prepare("DELETE FROM login_rate_limit WHERE ip = ?")->execute([_clientIp()]);
}