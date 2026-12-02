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

// ── Feedback table ──
function _ensureFeedbackTable($pdo)
{
    $pdo->exec("CREATE TABLE IF NOT EXISTS feedback (
        id           INT UNSIGNED  NOT NULL AUTO_INCREMENT,
        user_id      INT           NOT NULL,
        username     VARCHAR(100)  NOT NULL DEFAULT '',
        full_name    VARCHAR(150)  NOT NULL DEFAULT '',
        type         ENUM('feedback','bug') NOT NULL DEFAULT 'feedback',
        message      TEXT          NOT NULL,
        submitted_at DATETIME      NOT NULL,
        PRIMARY KEY (id),
        INDEX idx_user (user_id),
        INDEX idx_date (submitted_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

// ── Visit tracking ──
function _ensureVisitsTable($pdo)
{
    $pdo->exec("CREATE TABLE IF NOT EXISTS page_visits (
        id         INT UNSIGNED    NOT NULL AUTO_INCREMENT,
        user_id    INT             NULL,
        full_name  VARCHAR(150)    NOT NULL DEFAULT '',
        username   VARCHAR(100)    NOT NULL DEFAULT '',
        visited_at DATETIME        NOT NULL,
        PRIMARY KEY (id),
        INDEX idx_date (visited_at),
        INDEX idx_user (user_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    // Drop page column if it exists from a previous version
    try {
        $pdo->exec("ALTER TABLE page_visits DROP COLUMN page");
    } catch (Exception $e) {
    }
}

function logVisit($pdo)
{
    if ($_SERVER['REQUEST_METHOD'] !== 'GET') return;
    _ensureVisitsTable($pdo);

    $user_id = $_SESSION['user_id'] ?? null;
    $now     = date('Y-m-d H:i:s');
    $today   = date('Y-m-d');

    if ($user_id) {
        // Check if already logged today
        $check = $pdo->prepare("SELECT id FROM page_visits WHERE user_id = ? AND DATE(visited_at) = ?");
        $check->execute([$user_id, $today]);
        if ($check->fetch()) return; // already has a row today, stop

        $u = getCurrentUser($pdo);
        $pdo->prepare("INSERT INTO page_visits (user_id, full_name, username, visited_at) VALUES (?, ?, ?, ?)")
            ->execute([$user_id, $u['full_name'] ?? '', $u['username'] ?? '', $now]);

        $pdo->prepare("UPDATE users SET last_seen_at = ? WHERE id = ?")
            ->execute([$now, $user_id]);
    } else {
        // Guest: check if already logged today
        $check = $pdo->prepare("SELECT id FROM page_visits WHERE user_id IS NULL AND DATE(visited_at) = ?");
        $check->execute([$today]);
        if ($check->fetch()) return; // already has a guest row today, stop

        $pdo->prepare("INSERT INTO page_visits (user_id, full_name, username, visited_at) VALUES (NULL, 'Guest', 'guest', ?)")
            ->execute([$now]);
    }
}

// Auto-log every page load
logVisit($pdo);

// ── Login rate limiting (IP-based, stored in DB) ──
define('LOGIN_MAX_ATTEMPTS',    5);
define('LOGIN_LOCKOUT_SECONDS', 300); // 5 minutes

// Auto-create the rate-limit table if it doesn't exist yet.
function _ensureRateLimitTable($pdo)
{
    $pdo->exec("CREATE TABLE IF NOT EXISTS login_rate_limit (
        ip         VARCHAR(45)  NOT NULL,
        attempts   INT          NOT NULL DEFAULT 0,
        lock_until INT          NOT NULL DEFAULT 0,
        updated_at INT          NOT NULL DEFAULT 0,
        PRIMARY KEY (ip)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

function _clientIp()
{
    return $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
}

function loginCheckLocked()
{
    global $pdo;
    _ensureRateLimitTable($pdo);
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
    _ensureRateLimitTable($pdo);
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
    _ensureRateLimitTable($pdo);
    $pdo->prepare("DELETE FROM login_rate_limit WHERE ip = ?")->execute([_clientIp()]);
}
