<?php
require 'config.php';
requireLogin();
verifyCsrf();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: feedback.php');
    exit;
}

$user    = getCurrentUser($pdo);
$type    = in_array($_POST['feedback_type'] ?? '', ['feedback', 'bug']) ? $_POST['feedback_type'] : 'feedback';
$message = trim($_POST['feedback_message'] ?? '');

if (strlen($message) < 5) {
    flashSet('error', 'Please write at least a few words before submitting.');
    header('Location: feedback.php');
    exit;
}
if (strlen($message) > 2000) {
    flashSet('error', 'Message is too long (max 2000 characters).');
    header('Location: feedback.php');
    exit;
}

_ensureFeedbackTable($pdo);

$pdo->prepare("INSERT INTO feedback (user_id, username, full_name, type, message, submitted_at)
               VALUES (?, ?, ?, ?, ?, ?)")
    ->execute([
        $user['id'],
        $user['username']  ?? '',
        $user['full_name'] ?? '',
        $type,
        $message,
        date('Y-m-d H:i:s'),
    ]);

flashSet('success', $type === 'bug'
    ? 'Report submitted — thanks for the heads-up!'
    : 'Feedback received — appreciate it!');
header('Location: feedback.php');
exit;
