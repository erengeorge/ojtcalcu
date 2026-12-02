<?php
require 'config.php';
requireLogin();
verifyCsrf();

header('Content-Type: application/json');

$user = getCurrentUser($pdo);
if (!$user) {
  echo json_encode(['error' => 'Unauthorized']);
  exit;
}

$action      = trim($_POST['action']      ?? '');
$feature_key = trim($_POST['feature_key'] ?? '');

if (!in_array($action, ['like', 'dislike'], true) || $feature_key === '') {
  echo json_encode(['error' => 'Invalid params']);
  exit;
}

// Verify feature exists
$chkFeat = $pdo->prepare("SELECT id FROM new_feature WHERE feature_key = ?");
$chkFeat->execute([$feature_key]);
if (!$chkFeat->fetch()) {
  echo json_encode(['error' => 'Unknown feature']);
  exit;
}

// Check existing vote for this user
$chk = $pdo->prepare("SELECT vote FROM new_feature_votes WHERE feature_key = ? AND user_id = ?");
$chk->execute([$feature_key, $user['id']]);
$existing = $chk->fetchColumn();

if ($existing === $action) {
  // Same vote again - toggle off
  $pdo->prepare("DELETE FROM new_feature_votes WHERE feature_key = ? AND user_id = ?")
      ->execute([$feature_key, $user['id']]);
  $col = $action === 'like' ? 'likes' : 'dislikes';
  $pdo->prepare("UPDATE new_feature SET {$col} = GREATEST(0, {$col} - 1) WHERE feature_key = ?")
      ->execute([$feature_key]);
  $myVote = null;
} else {
  // Switching or first vote
  if ($existing) {
    $oldCol = $existing === 'like' ? 'likes' : 'dislikes';
    $pdo->prepare("UPDATE new_feature SET {$oldCol} = GREATEST(0, {$oldCol} - 1) WHERE feature_key = ?")
        ->execute([$feature_key]);
  }
  $pdo->prepare("
    INSERT INTO new_feature_votes (feature_key, user_id, vote)
    VALUES (?, ?, ?)
    ON DUPLICATE KEY UPDATE vote = VALUES(vote), voted_at = NOW()
  ")->execute([$feature_key, $user['id'], $action]);
  $col = $action === 'like' ? 'likes' : 'dislikes';
  $pdo->prepare("UPDATE new_feature SET {$col} = {$col} + 1 WHERE feature_key = ?")
      ->execute([$feature_key]);
  $myVote = $action;
}

$row = $pdo->prepare("SELECT likes, dislikes FROM new_feature WHERE feature_key = ?");
$row->execute([$feature_key]);
$counts = $row->fetch();

echo json_encode([
  'likes'    => intval($counts['likes']),
  'dislikes' => intval($counts['dislikes']),
  'my_vote'  => $myVote,
]);