<?php
// update-remarks.php — deprecated. Redirects all calls to update-log-field.php.
// Kept for backwards compatibility only; do not add new functionality here.
require 'config.php';
requireLogin();

header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['success' => false, 'error' => 'Invalid request']);
    exit;
}

// Normalize the payload and delegate to the unified handler.
$_POST['field'] = 'remarks';
$_POST['value'] = $_POST['remarks'] ?? '';

require 'update-log-field.php';
