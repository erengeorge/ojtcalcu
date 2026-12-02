<?php
require 'config.php';
requireLogin();

header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['success' => false, 'error' => 'Invalid method']);
    exit;
}

// CSRF check for AJAX — token must be sent as POST field
$token = $_POST['csrf_token'] ?? '';
if (!hash_equals(csrfToken(), $token)) {
    echo json_encode(['success' => false, 'error' => 'Invalid CSRF token']);
    exit;
}

$log_id = intval($_POST['log_id'] ?? 0);
$field  = $_POST['field']  ?? '';
$value  = trim($_POST['value'] ?? '');

if ($log_id <= 0 || !in_array($field, ['hours', 'remarks'])) {
    echo json_encode(['success' => false, 'error' => 'Invalid parameters']);
    exit;
}

$user = getCurrentUser($pdo);

if ($field === 'hours') {
    // Prefer explicit hours_h + hours_m; fall back to parsing decimal $value
    if (isset($_POST['hours_h'])) {
        $hrs = intval($_POST['hours_h']);
        $min = intval($_POST['hours_m'] ?? 0);
    } else {
        // Legacy fallback: parse decimal float (e.g. "8.5" → 8h 30m)
        $float = floatval($value);
        $hrs   = (int) floor($float);
        $min   = (int) round(($float - $hrs) * 60);
    }
    if ($hrs < 0 || $hrs > 24 || $min < 0 || $min > 59) {
        echo json_encode(['success' => false, 'error' => 'Hours must be 0–24, minutes 0–59']);
        exit;
    }
    $computed = round($hrs + ($min / 60), 4);
    $stmt = $pdo->prepare("UPDATE time_logs SET hours = ? WHERE id = ? AND user_id = ?");
    $success = $stmt->execute([$computed, $log_id, $user['id']]);
} else {
    $stmt = $pdo->prepare("UPDATE time_logs SET remarks = ? WHERE id = ? AND user_id = ?");
    $success = $stmt->execute([$value, $log_id, $user['id']]);
}

echo json_encode(['success' => $success, 'error' => $success ? null : 'Database update failed']);
