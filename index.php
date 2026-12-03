<?php
require 'config.php';
requireLogin();

$user = getCurrentUser($pdo);
if (!$user) {
  die("Session error. Please log in again.");
}

$required = floatval($user['required_hours'] ?? 0);
$work_weekends = intval($user['work_weekends'] ?? 0); // 0 = skip weekends, 1 = counts weekends
$cal_view = $user['cal_view'] ?? 'scroll'; // scroll | paged | heatmap
// Allow URL override for quick view switching (doesn't save to DB)
if (isset($_GET['view']) && in_array($_GET['view'], ['scroll', 'paged', 'heatmap'])) {
  $cal_view = $_GET['view'];
}

$today = date('Y-m-d');

// Check for a pending clock-in today (time_in set, no time_out)
$stmt_today = $pdo->prepare("SELECT id, time_in, time_out, lunch_start, lunch_end FROM time_logs WHERE user_id = ? AND log_date = ?");
$stmt_today->execute([$user['id'], $today]);
$today_log = $stmt_today->fetch();
$today_pending = $today_log && !empty($today_log['time_in']) && empty($today_log['time_out']);

// Check for a forgotten clock-out from a PREVIOUS day (still unclosed)
$stmt_prev_pending = $pdo->prepare("
    SELECT id, log_date, time_in, time_out, lunch_start, lunch_end
    FROM time_logs
    WHERE user_id = ? AND log_date < ?
      AND time_in IS NOT NULL AND time_in != ''
      AND (time_out IS NULL OR time_out = '')
    ORDER BY log_date DESC LIMIT 1
");
$stmt_prev_pending->execute([$user['id'], $today]);
$prev_pending_log = $stmt_prev_pending->fetch() ?: null;

// Progress: count ALL hours (including future pre-logged) for the progress bar
$stmt_total = $pdo->prepare("SELECT COALESCE(SUM(hours), 0) AS total FROM time_logs WHERE user_id = ?");
$stmt_total->execute([$user['id']]);
$total = floatval($stmt_total->fetch()['total'] ?? 0);
$remaining = max(0, $required - $total);

$progress_pct = $required > 0 ? min(100, round(($total / $required) * 100, 1)) : 0;

// Estimation: only count past/today hours so future pre-logged days don't skew the average
$stmt_avg = $pdo->prepare("
    SELECT COUNT(*) AS logged_days, COALESCE(SUM(hours), 0) AS total_hours
    FROM time_logs WHERE user_id = ? AND hours > 0 AND log_date <= ?
");
$stmt_avg->execute([$user['id'], $today]);
$avg_row = $stmt_avg->fetch();
$logged_days = intval($avg_row['logged_days'] ?? 0);
$total_logged_hours = floatval($avg_row['total_hours'] ?? 0);

// Hours actually earned so far (past + today only) - used for estimation
$stmt_earned = $pdo->prepare("SELECT COALESCE(SUM(hours), 0) AS earned FROM time_logs WHERE user_id = ? AND log_date <= ?");
$stmt_earned->execute([$user['id'], $today]);
$earned_so_far = floatval($stmt_earned->fetch()['earned'] ?? 0);

// Fetch ALL future pre-logged dates: hours=0 are absences, hours>0 are already covered
$stmt_future_logs = $pdo->prepare("
    SELECT log_date, hours FROM time_logs
    WHERE user_id = ? AND log_date > ?
    ORDER BY log_date ASC
");
$stmt_future_logs->execute([$user['id'], $today]);
$future_logs = $stmt_future_logs->fetchAll();

$future_absent_dates  = [];
$future_logged_dates  = []; // already pre-logged - skip in day-walk
$future_logged_hours  = 0;  // hours already locked in for future days

foreach ($future_logs as $fl) {
  if (floatval($fl['hours']) > 0) {
    $future_logged_hours += floatval($fl['hours']);
    $future_logged_dates[$fl['log_date']] = true;
  } else {
    $future_absent_dates[] = $fl['log_date'];
  }
}

$future_absent_set = array_flip($future_absent_dates); // for O(1) lookup

// Subtract future pre-logged hours so they aren't counted twice
$remaining_for_estimate = max(0, $required - $earned_so_far - $future_logged_hours);

if ($remaining <= 0) {
  // User has completed all hours - always show this regardless of logged days
  $estimate_date   = "Completed! 🎉";
  $estimate_detail = "All hours fulfilled";
  $days_counter    = null;
} elseif ($logged_days >= 3 && $total_logged_hours > 0) {
  $avg_daily = $total_logged_hours / $logged_days;

  // Walk forward day by day, skipping weekends (unless user works weekends),
  // pre-logged absences, and already pre-logged days
  $work_days_needed  = (int) ceil($remaining_for_estimate / $avg_daily);
  $cursor            = new DateTime($today);
  $work_days_counted = 0;
  $max_iterations    = 1000; // safety cap
  $i = 0;
  while ($work_days_counted < $work_days_needed && $i < $max_iterations) {
    $cursor->modify('+1 day'); // advance first, then check
    $dow = (int) $cursor->format('N'); // 1=Mon … 7=Sun
    // Skip Sat/Sun unless user works weekends
    if (!$work_weekends && ($dow === 6 || $dow === 7)) {
      $i++;
      continue;
    }
    $ds = $cursor->format('Y-m-d');
    // Skip pre-logged absences and already pre-logged days
    if (!isset($future_absent_set[$ds]) && !isset($future_logged_dates[$ds])) {
      $work_days_counted++;
    }
    $i++;
  }
  $estimated_completion = $cursor->format('Y-m-d');
  $estimate_date   = $cursor->format('F j, Y');
  $estimate_detail = "Based on avg " . number_format($avg_daily, 1) . " hrs/day over $logged_days day" . ($logged_days !== 1 ? 's' : '');
  if ($future_logged_hours > 0) {
    $estimate_detail .= " (+" . number_format($future_logged_hours, 1) . " hrs pre-logged)";
  }
  if (!empty($future_absent_dates)) {
    $estimate_detail .= " (skipping " . count($future_absent_dates) . " pre-logged no dut" . (count($future_absent_dates) !== 1 ? 'ies' : 'y') . ")";
  }
  // Work days still needed - already accounts for weekend setting and absences
  $days_counter = $work_days_needed;
} else {
  $estimate_date   = "-";
  $estimate_detail = "Need at least 3 logged days to estimate";
  $days_counter    = null;
}

// Default start = first day of the month of the user's earliest log (or current month if none)
// Default end   = last day of whichever month is later: latest log month or current month
if (isset($_GET['start'], $_GET['end'])) {
  $start_date = $_GET['start'];
  $end_date   = $_GET['end'];
} else {
  // Find earliest and latest log dates for this user
  $stmt_range = $pdo->prepare("SELECT MIN(log_date) AS earliest, MAX(log_date) AS latest FROM time_logs WHERE user_id = ?");
  $stmt_range->execute([$user['id']]);
  $log_range = $stmt_range->fetch();
  $earliest_log = $log_range['earliest'] ?? null;
  $latest_log   = $log_range['latest']   ?? null;

  // Start = first day of the month of the earliest log, else first day of current month
  $start_date = $earliest_log
    ? date('Y-m-01', strtotime($earliest_log))
    : date('Y-m-01');

  // End = last day of whichever month is later: latest log month or current month
  if ($latest_log) {
    $latest_month_end  = date('Y-m-t', strtotime($latest_log));
    $current_month_end = date('Y-m-t');
    $end_date = max($latest_month_end, $current_month_end);
  } else {
    $end_date = date('Y-m-t');
  }
}

// Toast message from log/edit redirects



// Format hours: 8.5 → "8h 30m", 8.0 → "8h", 0.5 → "30m"
function friendlyHours($hours)
{
  $h = floor($hours);
  $m = round(($hours - $h) * 60);
  if ($h > 0 && $m > 0) return "{$h}h {$m}m";
  if ($h > 0)           return "{$h}h";
  if ($m > 0)           return "{$m}m";
  return "0h";
}

$logs = [];
$stmt = $pdo->prepare("
      SELECT * FROM time_logs
      WHERE user_id = ? AND log_date >= ? AND log_date <= ?
      ORDER BY log_date DESC
  ");
$stmt->execute([$user['id'], $start_date, $end_date]);
$logs = $stmt->fetchAll();

// ── Handle bulk edit (moved here to allow header() redirects before HTML output) ──
$bulk_edited_count = 0;
if (isset($_POST['bulk_edit_submit'])) {
  verifyCsrf();
  $edit_ids        = array_filter(array_map('intval', $_POST['edit_ids']     ?? []));
  $insert_dates    = array_filter(array_map('trim',   $_POST['insert_dates'] ?? []));
  $new_hours_raw   = $_POST['bulk_hours']   ?? '';
  $new_minutes_raw = $_POST['bulk_minutes'] ?? '';
  $new_remarks     = isset($_POST['bulk_remarks']) ? trim($_POST['bulk_remarks']) : null;
  $update_hours    = ($new_hours_raw !== '' || $new_minutes_raw !== '');
  $update_remarks  = isset($_POST['bulk_remarks_apply']);

  $h = max(0, min(24, intval($new_hours_raw)));
  $m = max(0, min(59, intval($new_minutes_raw)));
  $computed_hours  = $update_hours ? round($h + ($m / 60), 4) : 0;

  if ($update_hours || $update_remarks) {
    if ($edit_ids) {
      $placeholders = implode(',', array_fill(0, count($edit_ids), '?'));
      $sets = [];
      $params = [];
      if ($update_hours) {
        $sets[] = "hours = ?";
        $params[] = $computed_hours;
      }
      if ($update_remarks) {
        $sets[] = "remarks = ?";
        $params[] = $new_remarks;
      }
      if ($sets) {
        $params = array_merge($params, $edit_ids, [$user['id']]);
        $upd = $pdo->prepare("UPDATE time_logs SET " . implode(', ', $sets) . " WHERE id IN ($placeholders) AND user_id = ?");
        $upd->execute($params);
        $bulk_edited_count += $upd->rowCount();
      }
    }
    if ($insert_dates) {
      $ins = $pdo->prepare("INSERT IGNORE INTO time_logs (user_id, log_date, hours, remarks) VALUES (?, ?, ?, ?)");
      foreach ($insert_dates as $idate) {
        if (!validLogDate($idate)) continue;
        $ins->execute([$user['id'], $idate, $computed_hours, $update_remarks ? $new_remarks : '']);
        $bulk_edited_count += $ins->rowCount();
      }
    }
    if ($bulk_edited_count > 0) {
      flashSet('success', "Updated $bulk_edited_count log" . ($bulk_edited_count > 1 ? 's' : '') . " successfully.");
      $scroll = intval($_POST['scroll_pos'] ?? 0);
      header("Location: index.php?start=" . urlencode($start_date) . "&end=" . urlencode($end_date) . "&scroll=" . $scroll);
      exit;
    }
  }
}

// ── Handle deletion (moved here to allow header() redirects before HTML output) ──
$deleted_count = 0;
if (!empty($_POST['delete_ids']) && isset($_POST['delete_submit'])) {
  verifyCsrf();
  $ids = array_filter(array_map('intval', $_POST['delete_ids']));
  if ($ids) {
    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $params = array_merge($ids, [$user['id']]);
    $del = $pdo->prepare("DELETE FROM time_logs WHERE id IN ($placeholders) AND user_id = ?");
    $del->execute($params);
    $deleted_count = $del->rowCount();
    flashSet('success', "Deleted $deleted_count log" . ($deleted_count > 1 ? 's' : '') . ".");
    $scroll = intval($_POST['scroll_pos'] ?? 0);
    header("Location: index.php?start=" . urlencode($start_date) . "&end=" . urlencode($end_date) . "&scroll=" . $scroll);
    exit;
  }
}
?>
<!DOCTYPE html>
<html lang="en">

<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>OJT Calcu - Dashboard</title>
  <link rel="stylesheet" href="styles1.css?v=1.4">
  <link rel="stylesheet" href="loading.css?v=1.4">
  <link rel="icon" type="image/png" href="apple-touch-icon-1.png">
  <link rel="apple-touch-icon" sizes="180x180" href="apple-touch-icon-1.png">
  <script>
    (function() {
      var t = localStorage.getItem('ojt-theme');
      if (t) document.documentElement.setAttribute('data-theme', t);
    })();
  </script>
</head>

<body>

  <!-- ── Circle loader ── -->
  <div id="ojt-loader">
    <div class="ojt-circle-wrap">
      <svg class="ojt-ring-svg" viewBox="0 0 80 80" fill="none" xmlns="http://www.w3.org/2000/svg">
        <circle class="ojt-ring-track" cx="40" cy="40" r="30" />
        <circle class="ojt-ring-arc" cx="40" cy="40" r="30" />
      </svg>
      <div class="ojt-circle-icon">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
          <rect x="3" y="4" width="18" height="18" rx="2" ry="2" />
          <line x1="16" y1="2" x2="16" y2="6" />
          <line x1="8" y1="2" x2="8" y2="6" />
          <line x1="3" y1="10" x2="21" y2="10" />
          <line x1="12" y1="14" x2="12" y2="17" />
          <line x1="10.5" y1="17" x2="13.5" y2="17" />
        </svg>
      </div>
    </div>
    <div class="ojt-loader-label">
      <div class="ojt-loader-title">OJT Calcu</div>
      <div class="ojt-loader-status" id="ojt-loader-status">Loading your logs…</div>
    </div>
  </div>
  <script>
    (function() {
      var msgs = ['Loading your logs…', 'Fetching progress…', 'Calculating estimate…', 'Almost ready…'];
      var i = 0,
        el = document.getElementById('ojt-loader-status');
      var iv = setInterval(function() {
        i = (i + 1) % msgs.length;
        el.style.opacity = 0;
        setTimeout(function() {
          el.textContent = msgs[i];
          el.style.opacity = 1;
        }, 220);
      }, 700);
      document.addEventListener('DOMContentLoaded', function() {
        clearInterval(iv);
        setTimeout(function() {
          document.getElementById('ojt-loader').classList.add('hidden');
        }, 80);
      });
      document.addEventListener('click', function(e) {
        var a = e.target.closest('a[href]');
        if (!a) return;
        var href = a.getAttribute('href') || '';
        if (href.startsWith('#') || href.startsWith('javascript') || a.target === '_blank') return;
        document.getElementById('ojt-page-bar').classList.add('active');
      });
    })();
  </script>

  <?php include 'toast.php'; ?>
  <?php include 'whats-new-modal.php'; ?>
  <?php include 'tutorial-modal.php'; ?>

  <!-- ══════════════════════════════════════
     TOP NAVBAR
     ══════════════════════════════════════ -->
  <header id="ojt-nav">
    <div id="ojt-nav-inner">

      <!-- Brand: avatar + name only, no app title -->
      <a href="index.php" class="ojt-nav-brand">
        <div class="ojt-nav-avatar-wrap">
          <div class="ojt-nav-avatar"><?= strtoupper(substr($user['full_name'] ?? 'U', 0, 1)) ?></div>
          <svg class="ojt-nav-avatar-ring" viewBox="0 0 36 36" fill="none" xmlns="http://www.w3.org/2000/svg">
            <circle cx="18" cy="18" r="16" stroke-width="2.5" class="ojt-avatar-ring-track" />
            <circle cx="18" cy="18" r="16" stroke-width="2.5" class="ojt-avatar-ring-fill"
              style="stroke-dasharray: <?= round(2 * M_PI * 16, 2) ?>; stroke-dashoffset: <?= round(2 * M_PI * 16 * (1 - $progress_pct / 100), 2) ?>" />
          </svg>
        </div>
        <div class="ojt-nav-brand-text">
          <span class="ojt-nav-brand-user"><?= htmlspecialchars($user['full_name'] ?? 'Trainee') ?></span>
          <span class="ojt-nav-brand-app"><?= htmlspecialchars($user['full_name'] ?? 'Trainee') ?></span>
          <span class="ojt-nav-brand-progress-label"><?= $progress_pct ?>% complete</span>
        </div>
      </a>

      <!-- Desktop links -->
      <nav class="ojt-nav-links" aria-label="Main navigation">
        <!-- Pill icon group -->
        <div class="ojt-nav-icon-group">
          <a href="#" class="ojt-nav-icon-btn" onclick="openTutorial();return false;" data-tip="Tour">
            <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
              <circle cx="12" cy="12" r="10" />
              <path d="M9.09 9a3 3 0 0 1 5.83 1c0 2-3 3-3 3" />
              <line x1="12" y1="17" x2="12.01" y2="17" />
            </svg>
          </a>
          <a href="#" class="ojt-nav-icon-btn ojt-nav-icon-btn-star" onclick="wnReopen();return false;" data-tip="What's New">
            <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
              <polygon points="12 2 15.09 8.26 22 9.27 17 14.14 18.18 21.02 12 17.77 5.82 21.02 7 14.14 2 9.27 8.91 8.26 12 2" />
            </svg>
          </a>
          <a href="settings.php" class="ojt-nav-icon-btn" data-tip="Settings">
            <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
              <circle cx="12" cy="12" r="3" />
              <path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 0 1-2.83 2.83l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-4 0v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 0 1-2.83-2.83l.06-.06A1.65 1.65 0 0 0 4.68 15a1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1 0-4h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 0 1 2.83-2.83l.06.06A1.65 1.65 0 0 0 9 4.68a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 4 0v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 0 1 2.83 2.83l-.06.06A1.65 1.65 0 0 0 19.4 9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 0 1 0 4h-.09a1.65 1.65 0 0 0-1.51 1z" />
            </svg>
          </a>
          <span class="ojt-nav-icon-sep"></span>
          <a href="logout.php" class="ojt-nav-icon-btn ojt-nav-icon-btn-logout" data-tip="Logout">
            <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
              <path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4" />
              <polyline points="16 17 21 12 16 7" />
              <line x1="21" y1="12" x2="9" y2="12" />
            </svg>
          </a>
        </div>
        <!-- Primary CTA -->
        <a href="log-hours.php" class="ojt-nav-log">
          <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round">
            <line x1="12" y1="5" x2="12" y2="19" />
            <line x1="5" y1="12" x2="19" y2="12" />
          </svg>
          Log Hours
        </a>
      </nav>

      <!-- Mobile: right-side actions -->
      <div class="ojt-nav-mobile-right">
        <a href="log-hours.php" class="ojt-nav-log ojt-nav-log-mobile" aria-label="Log Hours">
          <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round">
            <line x1="12" y1="5" x2="12" y2="19" />
            <line x1="5" y1="12" x2="19" y2="12" />
          </svg>
        </a>
        <button class="ojt-nav-ham" id="ojt-nav-ham" onclick="ojtNavToggle()" aria-label="Menu" aria-expanded="false">
          <span class="ojt-ham-bar"></span>
          <span class="ojt-ham-bar"></span>
          <span class="ojt-ham-bar"></span>
        </button>
      </div>

    </div>

    <!-- Mobile dropdown -->
    <div class="ojt-nav-dropdown" id="ojt-nav-dropdown" aria-hidden="true">
      <div class="ojt-nav-dropdown-inner">
        <div class="ojt-nav-dropdown-user">
          <div class="ojt-nav-dropdown-avatar-wrap">
            <div class="ojt-nav-dropdown-avatar"><?= strtoupper(substr($user['full_name'] ?? 'U', 0, 1)) ?></div>
            <span class="ojt-nav-dd-online-dot"></span>
          </div>
          <div>
            <div class="ojt-nav-dropdown-name"><?= htmlspecialchars($user['full_name'] ?? 'Trainee') ?></div>
            <div class="ojt-nav-dropdown-label"><?= htmlspecialchars($user['username'] ?? '') ?></div>
          </div>
        </div>
        <div class="ojt-nav-dropdown-divider"></div>
        <!-- Mobile stats mini-card -->
        <div class="ojt-nav-dd-stats">
          <div class="ojt-nav-dd-stat">
            <span class="ojt-nav-dd-stat-val"><?= friendlyHours($total) ?></span>
            <span class="ojt-nav-dd-stat-lbl">Logged</span>
          </div>
          <div class="ojt-nav-dd-stat-sep"></div>
          <div class="ojt-nav-dd-stat">
            <span class="ojt-nav-dd-stat-val <?= $remaining > 0 ? 'ojt-dd-stat-warn' : 'ojt-dd-stat-ok' ?>"><?= friendlyHours($remaining) ?></span>
            <span class="ojt-nav-dd-stat-lbl">Remaining</span>
          </div>
          <div class="ojt-nav-dd-stat-sep"></div>
          <div class="ojt-nav-dd-stat">
            <span class="ojt-nav-dd-stat-val"><?= $progress_pct ?>%</span>
            <span class="ojt-nav-dd-stat-lbl">Progress</span>
          </div>
        </div>
        <div class="ojt-nav-dd-prog-bar">
          <div class="ojt-nav-dd-prog-fill" style="width:<?= $progress_pct ?>%"></div>
        </div>
        <div class="ojt-nav-dropdown-divider"></div>
        <a href="log-hours.php" class="ojt-nav-dropdown-item ojt-nav-dropdown-item-accent">
          <span class="dd-icon" style="background:rgba(255,255,255,0.18);border-color:rgba(255,255,255,0.25);">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="#fff" stroke-width="2.5" stroke-linecap="round">
              <line x1="12" y1="5" x2="12" y2="19" />
              <line x1="5" y1="12" x2="19" y2="12" />
            </svg>
          </span>
          Log Hours
        </a>
        <a href="#" class="ojt-nav-dropdown-item" onclick="ojtNavClose();openTutorial();return false;">
          <span class="dd-icon" style="background:color-mix(in srgb,#6366f1 12%,transparent);border-color:color-mix(in srgb,#6366f1 25%,transparent);">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="#6366f1" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
              <circle cx="12" cy="12" r="10" />
              <path d="M9.09 9a3 3 0 0 1 5.83 1c0 2-3 3-3 3" />
              <line x1="12" y1="17" x2="12.01" y2="17" />
            </svg>
          </span>
          Tour
        </a>
        <a href="#" class="ojt-nav-dropdown-item" onclick="ojtNavClose();wnReopen();return false;">
          <span class="dd-icon" style="background:color-mix(in srgb,var(--accent) 12%,transparent);border-color:color-mix(in srgb,var(--accent) 25%,transparent);">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="var(--accent)" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
              <polygon points="12 2 15.09 8.26 22 9.27 17 14.14 18.18 21.02 12 17.77 5.82 21.02 7 14.14 2 9.27 8.91 8.26 12 2" />
            </svg>
          </span>
          What's New
          <span class="ojt-nav-new-badge">New</span>
        </a>
        <a href="settings.php" class="ojt-nav-dropdown-item">
          <span class="dd-icon">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
              <circle cx="12" cy="12" r="3" />
              <path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 0 1-2.83 2.83l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-4 0v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 0 1-2.83-2.83l.06-.06A1.65 1.65 0 0 0 4.68 15a1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1 0-4h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 0 1 2.83-2.83l.06.06A1.65 1.65 0 0 0 9 4.68a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 4 0v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 0 1 2.83 2.83l-.06.06A1.65 1.65 0 0 0 19.4 9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 0 1 0 4h-.09a1.65 1.65 0 0 0-1.51 1z" />
            </svg>
          </span>
          Settings
        </a>
        <div class="ojt-nav-dropdown-divider"></div>
        <a href="logout.php" class="ojt-nav-dropdown-item ojt-nav-dropdown-item-logout">
          <span class="dd-icon" style="background:color-mix(in srgb,var(--warn) 10%,transparent);border-color:color-mix(in srgb,var(--warn) 20%,transparent);">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="var(--warn-dk)" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
              <path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4" />
              <polyline points="16 17 21 12 16 7" />
              <line x1="21" y1="12" x2="9" y2="12" />
            </svg>
          </span>
          Logout
        </a>
      </div>
    </div>
  </header>

  <!-- Click-outside backdrop for mobile menu -->
  <div id="ojt-nav-backdrop" onclick="ojtNavClose()"></div>

  <style>
    /* ══ Navbar Shell ══════════════════════════════════════ */
    #ojt-nav {
      position: fixed;
      top: 0;
      left: 0;
      right: 0;
      z-index: 8000;
      background: color-mix(in srgb, var(--surface) 85%, transparent);
      backdrop-filter: blur(18px) saturate(1.4);
      -webkit-backdrop-filter: blur(18px) saturate(1.4);
      border-bottom: 1px solid var(--border);
      font-family: 'Outfit', sans-serif;
      overflow: visible;
    }

    #ojt-nav-inner {
      max-width: 868px;
      margin: 0 auto;
      padding: 0 24px;
      height: 58px;
      display: flex;
      align-items: center;
      justify-content: space-between;
      gap: 16px;
    }

    /* ══ Brand ══════════════════════════════════════════════ */
    .ojt-nav-brand {
      display: flex;
      align-items: center;
      gap: 9px;
      text-decoration: none;
      flex-shrink: 0;
    }

    .ojt-nav-brand:hover {
      text-decoration: none;
    }

    /* Avatar circle in brand */
    .ojt-nav-avatar {
      width: 32px;
      height: 32px;
      border-radius: 50%;
      background: var(--accent);
      color: var(--on-accent);
      font-size: 0.8rem;
      font-weight: 700;
      display: flex;
      align-items: center;
      justify-content: center;
      flex-shrink: 0;
      letter-spacing: 0;
      box-shadow: 0 0 0 2px color-mix(in srgb, var(--accent) 25%, transparent);
    }

    .ojt-nav-brand-user {
      font-size: 0.85rem;
      font-weight: 600;
      color: var(--text);
      max-width: 180px;
      overflow: hidden;
      text-overflow: ellipsis;
      white-space: nowrap;
    }

    /* ══ Desktop nav links ══════════════════════════════════ */
    .ojt-nav-links {
      display: flex;
      align-items: center;
      gap: 10px;
    }

    /* Pill icon group */
    .ojt-nav-icon-group {
      display: flex;
      align-items: center;
      gap: 1px;
      background: var(--surface2);
      border: 1px solid var(--border2);
      border-radius: 12px;
      padding: 3px;
      overflow: visible;
    }

    .ojt-nav-icon-btn {
      position: relative;
      display: flex;
      align-items: center;
      justify-content: center;
      width: 32px;
      height: 32px;
      border-radius: 9px;
      color: var(--text-muted);
      text-decoration: none;
      transition: background 0.14s, color 0.14s;
      cursor: pointer;
    }

    .ojt-nav-icon-btn svg {
      flex-shrink: 0;
    }

    .ojt-nav-icon-btn:hover {
      background: var(--surface);
      color: var(--text);
      text-decoration: none;
    }

    /* Tooltip via data-tip - appears below the icon */
    .ojt-nav-icon-btn::after {
      content: attr(data-tip);
      position: absolute;
      top: calc(100% + 8px);
      left: 50%;
      transform: translateX(-50%) translateY(-4px);
      background: var(--surface);
      color: var(--text);
      border: 1px solid var(--border2);
      box-shadow: 0 4px 16px rgba(0, 0, 0, 0.12);
      font-size: 0.7rem;
      font-weight: 600;
      white-space: nowrap;
      padding: 4px 10px;
      border-radius: 7px;
      pointer-events: none;
      opacity: 0;
      transition: opacity 0.15s, transform 0.15s;
      z-index: 9999;
    }

    .ojt-nav-icon-btn:hover::after {
      opacity: 1;
      transform: translateX(-50%) translateY(0);
    }

    .ojt-nav-icon-btn-star {
      color: var(--accent);
    }

    .ojt-nav-icon-btn-star:hover {
      background: color-mix(in srgb, var(--accent) 12%, transparent);
      color: var(--accent);
    }

    .ojt-nav-icon-btn-logout:hover {
      background: color-mix(in srgb, var(--warn) 12%, transparent);
      color: var(--warn-dk);
    }

    .ojt-nav-icon-sep {
      width: 1px;
      height: 18px;
      background: var(--border2);
      margin: 0 2px;
      flex-shrink: 0;
    }

    .ojt-nav-log {
      display: flex;
      align-items: center;
      gap: 6px;
      font-size: 0.8rem;
      font-weight: 700;
      color: var(--on-accent);
      background: var(--accent);
      padding: 8px 16px;
      border-radius: 11px;
      text-decoration: none;
      white-space: nowrap;
      transition: background 0.15s, transform 0.1s, box-shadow 0.15s;
      box-shadow: 0 2px 8px color-mix(in srgb, var(--accent) 35%, transparent);
    }

    .ojt-nav-log:hover {
      background: var(--accent-dk);
      transform: translateY(-1px);
      box-shadow: 0 4px 14px color-mix(in srgb, var(--accent) 45%, transparent);
      text-decoration: none;
      color: var(--on-accent);
    }

    /* ══ Mobile right cluster ═══════════════════════════════ */
    .ojt-nav-mobile-right {
      display: none;
      align-items: center;
      gap: 8px;
    }

    .ojt-nav-log-mobile {
      width: 34px;
      height: 34px;
      padding: 0;
      justify-content: center;
      border-radius: 10px;
      margin-left: 0;
    }

    /* ══ Hamburger ══════════════════════════════════════════ */
    .ojt-nav-ham {
      display: flex;
      flex-direction: column;
      justify-content: center;
      align-items: center;
      gap: 4.5px;
      width: 36px;
      height: 36px;
      border: 1px solid var(--border2);
      border-radius: 9px;
      background: var(--surface2);
      cursor: pointer;
      padding: 0;
      transition: background 0.15s, border-color 0.15s;
      flex-shrink: 0;
    }

    .ojt-nav-ham:hover {
      background: var(--border);
    }

    .ojt-nav-ham.active {
      border-color: var(--accent);
    }

    .ojt-ham-bar {
      display: block;
      width: 16px;
      height: 2px;
      border-radius: 99px;
      background: var(--text-muted);
      transition: transform 0.22s cubic-bezier(0.16, 1, 0.3, 1), opacity 0.15s, width 0.2s;
      transform-origin: center;
    }

    .ojt-nav-ham.active .ojt-ham-bar:nth-child(1) {
      transform: translateY(6.5px) rotate(45deg);
    }

    .ojt-nav-ham.active .ojt-ham-bar:nth-child(2) {
      opacity: 0;
      width: 0;
    }

    .ojt-nav-ham.active .ojt-ham-bar:nth-child(3) {
      transform: translateY(-6.5px) rotate(-45deg);
    }

    /* ══ Mobile dropdown ════════════════════════════════════ */
    .ojt-nav-dropdown {
      overflow: hidden;
      max-height: 0;
      opacity: 0;
      transition: max-height 0.32s cubic-bezier(0.16, 1, 0.3, 1), opacity 0.2s ease;
      border-top: 0px solid var(--border);
    }

    .ojt-nav-dropdown.open {
      max-height: 520px;
      opacity: 1;
      border-top-width: 1px;
    }

    .ojt-nav-dropdown-inner {
      padding: 10px 16px 16px;
      max-width: 868px;
      margin: 0 auto;
      display: flex;
      flex-direction: column;
      gap: 2px;
    }

    .ojt-nav-dropdown-user {
      display: flex;
      align-items: center;
      gap: 12px;
      padding: 10px 10px 12px;
    }

    .ojt-nav-dropdown-avatar-wrap {
      position: relative;
      flex-shrink: 0;
    }

    .ojt-nav-dropdown-avatar {
      width: 42px;
      height: 42px;
      border-radius: 50%;
      background: var(--accent);
      color: var(--on-accent);
      font-size: 1rem;
      font-weight: 700;
      display: flex;
      align-items: center;
      justify-content: center;
      box-shadow: 0 0 0 3px color-mix(in srgb, var(--accent) 20%, transparent);
    }

    .ojt-nav-dd-online-dot {
      position: absolute;
      bottom: 1px;
      right: 1px;
      width: 10px;
      height: 10px;
      border-radius: 50%;
      background: #22c55e;
      border: 2px solid var(--surface);
    }

    .ojt-nav-dropdown-name {
      font-size: 0.88rem;
      font-weight: 600;
      color: var(--text);
    }

    .ojt-nav-dropdown-label {
      font-size: 0.7rem;
      color: var(--text-muted);
      margin-top: 1px;
    }

    /* Animate the name in when dropdown opens */
    .ojt-nav-dropdown.open .ojt-nav-dropdown-avatar-wrap {
      animation: ddAvatarIn 0.32s cubic-bezier(0.16, 1, 0.3, 1) 0.05s both;
    }

    .ojt-nav-dropdown.open .ojt-nav-dropdown-name {
      animation: ddNameIn 0.28s cubic-bezier(0.16, 1, 0.3, 1) 0.08s both;
    }

    .ojt-nav-dropdown.open .ojt-nav-dropdown-label {
      animation: ddNameIn 0.28s cubic-bezier(0.16, 1, 0.3, 1) 0.12s both;
    }

    @keyframes ddAvatarIn {
      from {
        opacity: 0;
        transform: scale(0.6) translateY(-10px);
      }

      to {
        opacity: 1;
        transform: scale(1) translateY(0);
      }
    }

    @keyframes ddNameIn {
      from {
        opacity: 0;
        transform: translateY(-8px);
      }

      to {
        opacity: 1;
        transform: translateY(0);
      }
    }

    .ojt-nav-dropdown-divider {
      height: 1px;
      background: var(--border);
      margin: 4px 0;
    }

    .ojt-nav-dropdown-item {
      display: flex;
      align-items: center;
      gap: 10px;
      padding: 11px 12px;
      border-radius: 10px;
      font-size: 0.88rem;
      font-weight: 500;
      color: var(--text-muted);
      text-decoration: none;
      transition: background 0.12s, color 0.12s;
      cursor: pointer;
    }

    .ojt-nav-dropdown-item:hover {
      background: var(--surface2);
      color: var(--text);
      text-decoration: none;
    }

    .ojt-nav-dropdown-item svg {
      flex-shrink: 0;
      opacity: 0.65;
    }

    .ojt-nav-dropdown-item:hover svg {
      opacity: 1;
    }

    /* Colored icon pill for each item */
    .ojt-nav-dropdown-item .dd-icon {
      width: 30px;
      height: 30px;
      border-radius: 8px;
      display: flex;
      align-items: center;
      justify-content: center;
      flex-shrink: 0;
      background: var(--surface2);
      border: 1px solid var(--border);
      transition: background 0.12s;
    }

    .ojt-nav-dropdown-item:hover .dd-icon {
      background: var(--border);
    }

    .ojt-nav-dropdown-item .dd-icon svg {
      opacity: 1;
    }

    .ojt-nav-dropdown-item-accent {
      background: var(--accent);
      color: var(--on-accent);
      font-weight: 700;
      margin-bottom: 4px;
    }

    .ojt-nav-dropdown-item-accent:hover {
      background: var(--accent-dk);
      color: var(--on-accent);
    }

    .ojt-nav-dropdown-item-accent svg {
      opacity: 1;
    }

    .ojt-nav-dropdown-item-logout:hover {
      background: var(--warn-lt);
      color: var(--warn-dk);
    }

    .ojt-nav-new-badge {
      margin-left: auto;
      font-size: 0.6rem;
      font-weight: 700;
      letter-spacing: 0.06em;
      text-transform: uppercase;
      background: var(--accent);
      color: var(--on-accent);
      padding: 2px 7px;
      border-radius: 99px;
    }

    /* ══ Backdrop ═══════════════════════════════════════════ */
    #ojt-nav-backdrop {
      display: none;
      position: fixed;
      inset: 56px 0 0 0;
      z-index: 7999;
      background: rgba(0, 0, 0, 0.25);
      backdrop-filter: blur(2px);
    }

    #ojt-nav-backdrop.active {
      display: block;
    }

    /* ══ Page content offset ════════════════════════════════ */
    .page-wrap {
      padding-top: 80px !important;
    }

    /* ══ Brand text wrapper ══════════════════════════════════ */
    .ojt-nav-brand-text {
      display: flex;
      flex-direction: column;
      gap: 0;
    }

    .ojt-nav-brand-app,
    .ojt-nav-brand-progress-label {
      display: none;
    }

    /* ══ Avatar progress ring ════════════════════════════════ */
    .ojt-nav-avatar-wrap {
      position: relative;
      width: 36px;
      height: 36px;
      flex-shrink: 0;
    }

    .ojt-nav-avatar-wrap .ojt-nav-avatar {
      width: 28px;
      height: 28px;
      position: absolute;
      top: 50%;
      left: 50%;
      transform: translate(-50%, -50%);
      box-shadow: none;
    }

    .ojt-nav-avatar-ring {
      position: absolute;
      inset: 0;
      width: 36px;
      height: 36px;
      transform: rotate(-90deg);
      display: none;
    }

    .ojt-avatar-ring-track {
      stroke: var(--border2);
      fill: none;
    }

    .ojt-avatar-ring-fill {
      stroke: var(--accent);
      fill: none;
      stroke-linecap: round;
      transition: stroke-dashoffset 0.6s ease;
    }

    /* ══ Dropdown stats card ═════════════════════════════════ */
    .ojt-nav-dd-stats {
      display: flex;
      align-items: center;
      justify-content: space-around;
      background: var(--surface2);
      border: 1px solid var(--border);
      border-radius: 12px;
      padding: 12px 8px;
      margin: 4px 0;
      gap: 4px;
    }

    .ojt-nav-dd-stat {
      display: flex;
      flex-direction: column;
      align-items: center;
      gap: 2px;
      flex: 1;
    }

    .ojt-nav-dd-stat-val {
      font-size: 1rem;
      font-weight: 700;
      color: var(--text);
      font-family: var(--font-head, var(--font-body));
      line-height: 1;
    }

    .ojt-dd-stat-warn {
      color: #f59e0b;
    }

    .ojt-dd-stat-ok {
      color: var(--accent);
    }

    .ojt-nav-dd-stat-lbl {
      font-size: 0.62rem;
      letter-spacing: 0.08em;
      text-transform: uppercase;
      color: var(--text-muted);
      font-weight: 500;
    }

    .ojt-nav-dd-stat-sep {
      width: 1px;
      height: 28px;
      background: var(--border2);
      flex-shrink: 0;
    }

    .ojt-nav-dd-prog-bar {
      height: 4px;
      background: var(--border);
      border-radius: 99px;
      overflow: hidden;
      margin: 2px 0 8px;
    }

    .ojt-nav-dd-prog-fill {
      height: 100%;
      background: linear-gradient(90deg, var(--accent), var(--accent-dk));
      border-radius: 99px;
      transition: width 0.5s ease;
      max-width: 100%;
    }

    /* ══ Responsive ══════════════════════════════════════════ */
    @media (max-width: 700px) {
      .ojt-nav-links {
        display: none;
      }

      .ojt-nav-mobile-right {
        display: flex;
      }

      /* Hide desktop brand name, show app name + progress label instead */
      .ojt-nav-brand-user {
        display: none;
      }

      .ojt-nav-brand-app {
        display: block;
        font-size: 0.82rem;
        font-weight: 700;
        color: var(--text);
        line-height: 1.1;
        transition: opacity 0.2s ease, transform 0.2s ease;
      }

      .ojt-nav-brand-progress-label {
        display: block;
        font-size: 0.65rem;
        color: var(--text-muted);
        margin-top: 1px;
        transition: opacity 0.2s ease, transform 0.2s ease;
      }

      /* Hide brand text when nav is open */
      body.nav-open .ojt-nav-brand-app,
      body.nav-open .ojt-nav-brand-progress-label {
        opacity: 0;
        transform: translateY(-6px);
        pointer-events: none;
      }

      /* Shrink/fade avatar in navbar when menu opens */
      .ojt-nav-avatar-wrap {
        transition: opacity 0.2s ease, transform 0.2s ease;
      }

      body.nav-open .ojt-nav-avatar-wrap {
        opacity: 0;
        transform: scale(0.7) translateY(-4px);
        pointer-events: none;
      }

      /* Show progress ring on mobile */
      .ojt-nav-avatar-ring {
        display: block;
      }

      #ojt-nav-inner {
        padding: 0 16px;
      }

      .page-wrap {
        padding-top: 72px !important;
        padding-left: 16px !important;
        padding-right: 16px !important;
      }
    }

    @media (min-width: 701px) {
      .ojt-nav-dropdown {
        display: none !important;
      }

      #ojt-nav-backdrop {
        display: none !important;
      }

      /* On desktop, use the original flat avatar */
      .ojt-nav-avatar-wrap .ojt-nav-avatar {
        width: 32px;
        height: 32px;
      }

      .ojt-nav-avatar-wrap {
        width: 32px;
        height: 32px;
      }

      .ojt-nav-dd-stats,
      .ojt-nav-dd-prog-bar {
        display: none;
      }
    }

    /* ══ Hide clock-out banners on mobile when nav menu is open ══ */
    @media (max-width: 700px) {

      body.nav-open #clockout-banner,
      body.nav-open #clockout-banner-forgot {
        opacity: 0;
        pointer-events: none;
        transition: opacity 0.15s ease;
      }
    }
  </style>

  <script>
    function ojtNavToggle() {
      var ham = document.getElementById('ojt-nav-ham');
      var dropdown = document.getElementById('ojt-nav-dropdown');
      var backdrop = document.getElementById('ojt-nav-backdrop');
      var open = dropdown.classList.toggle('open');
      ham.classList.toggle('active', open);
      ham.setAttribute('aria-expanded', String(open));
      backdrop.classList.toggle('active', open);
      document.body.style.overflow = open ? 'hidden' : '';
      document.body.classList.toggle('nav-open', open);
    }

    function ojtNavClose() {
      var ham = document.getElementById('ojt-nav-ham');
      var dropdown = document.getElementById('ojt-nav-dropdown');
      var backdrop = document.getElementById('ojt-nav-backdrop');
      if (!dropdown) return;
      dropdown.classList.remove('open');
      ham.classList.remove('active');
      ham.setAttribute('aria-expanded', 'false');
      backdrop.classList.remove('active');
      document.body.style.overflow = '';
      document.body.classList.remove('nav-open');
    }
    window.addEventListener('scroll', function() {
      var nav = document.getElementById('ojt-nav');
      if (nav) nav.style.boxShadow = window.scrollY > 4 ?
        '0 2px 20px rgba(0,0,0,0.13)' :
        '0 1px 12px rgba(0,0,0,0.07)';
    }, {
      passive: true
    });

    /* Nudge clock-out banners down when hovering icon group so tooltip doesn't overlap */
    (function() {
      function init() {
        var banner = document.getElementById('clockout-banner');
        var bannerForgot = document.getElementById('clockout-banner-forgot');
        var group = document.querySelector('.ojt-nav-icon-group');
        if (!group) return;
        group.addEventListener('mouseenter', function() {
          if (banner) banner.classList.add('co-nudge');
          if (bannerForgot) bannerForgot.classList.add('co-nudge');
        });
        group.addEventListener('mouseleave', function() {
          if (banner) banner.classList.remove('co-nudge');
          if (bannerForgot) bannerForgot.classList.remove('co-nudge');
        });
      }
      if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init);
      else init();
    })();
  </script>

  <div class="page-wrap">

    <!-- ── Shared clock-out banner styles (today + forgot) ── -->
    <?php if ($today_pending || $prev_pending_log): ?>
      <style>
        /* ── Floating clock-out bars (fixed top) ── */
        #clockout-banner,
        #clockout-banner-forgot {
          position: fixed;
          top: -90px;
          left: 50%;
          transform: translateX(-50%);
          width: min(640px, 92vw);
          pointer-events: none;
          transition: top 0.35s cubic-bezier(0.16, 1, 0.3, 1);
        }

        #clockout-banner {
          z-index: 8500;
        }

        #clockout-banner-forgot {
          z-index: 8499;
        }

        #clockout-banner.co-bar-visible,
        #clockout-banner-forgot.co-bar-visible {
          top: 73px;
          pointer-events: auto;
        }

        #clockout-banner.co-bar-visible.co-nudge,
        #clockout-banner-forgot.co-bar-visible.co-nudge {
          top: 86px;
        }

        .clockout-banner {
          display: flex;
          align-items: center;
          justify-content: space-between;
          gap: 12px;
          background: var(--surface);
          border: 1.5px solid rgba(251, 191, 36, 0.45);
          border-radius: 99px;
          padding: 10px 10px 10px 16px;
          flex-wrap: nowrap;
          box-shadow: 0 8px 32px rgba(0, 0, 0, 0.22), 0 2px 8px rgba(0, 0, 0, 0.12),
            inset 0 0 0 1px rgba(251, 191, 36, 0.08);
        }

        .clockout-banner-left {
          display: flex;
          align-items: center;
          gap: 10px;
          flex: 1;
          min-width: 0;
        }

        .clockout-dot {
          width: 9px;
          height: 9px;
          border-radius: 50%;
          background: #f59e0b;
          flex-shrink: 0;
          box-shadow: 0 0 0 3px rgba(245, 158, 11, 0.25);
          animation: coPulse 1.8s ease-in-out infinite;
        }

        @keyframes coPulse {

          0%,
          100% {
            box-shadow: 0 0 0 3px rgba(245, 158, 11, 0.25);
          }

          50% {
            box-shadow: 0 0 0 7px rgba(245, 158, 11, 0.08);
          }
        }

        .clockout-banner-title {
          font-size: 0.82rem;
          font-weight: 700;
          color: var(--text);
          white-space: nowrap;
        }

        .clockout-banner-sub {
          font-size: 0.72rem;
          color: var(--text-muted);
          margin-top: 1px;
          white-space: nowrap;
          overflow: hidden;
          text-overflow: ellipsis;
        }

        .clockout-btn {
          background: #f59e0b;
          color: #fff;
          border: none;
          border-radius: 99px;
          padding: 8px 16px;
          font-size: 0.8rem;
          font-weight: 700;
          cursor: pointer;
          font-family: var(--font-body);
          white-space: nowrap;
          flex-shrink: 0;
          transition: filter 0.15s, transform 0.1s;
        }

        .clockout-btn:hover {
          filter: brightness(1.1);
          transform: translateY(-1px);
        }

        /* Push page content down when a banner is visible */
        body.has-co-bar .page-wrap {
          padding-top: 150px !important;
        }

        body.has-two-co-bars .page-wrap {
          padding-top: 215px !important;
        }
      </style>
    <?php endif; ?>

    <!-- Clock-Out Shortcut Banner -->
    <?php if ($today_pending): ?>
      <div class="clockout-banner" id="clockout-banner">
        <div class="clockout-banner-left">
          <span class="clockout-dot"></span>
          <div>
            <div class="clockout-banner-title">You're still clocked in</div>
            <div class="clockout-banner-sub">Clocked in at <strong id="co-banner-time-in" data-raw="<?= htmlspecialchars($today_log['time_in']) ?>"><?= htmlspecialchars($today_log['time_in']) ?></strong></div>
          </div>
        </div>
        <button class="clockout-btn" onclick="openClockOutSheet()">Clock Out Now</button>
      </div>
    <?php endif; ?>

    <!-- Forgotten Clock-Out Banner (previous day, never clocked out) -->
    <?php if ($prev_pending_log): ?>
      <?php
      $ppl_date  = $prev_pending_log['log_date'];
      $ppl_label = (date('Y-m-d', strtotime('-1 day')) === $ppl_date)
        ? 'yesterday'
        : date('M j', strtotime($ppl_date));
      ?>
      <div class="clockout-banner clockout-banner-forgot" id="clockout-banner-forgot">
        <div class="clockout-banner-left">
          <span class="clockout-dot clockout-dot-red"></span>
          <div>
            <div class="clockout-banner-title">Forgot to clock out <?= htmlspecialchars($ppl_label) ?></div>
            <div class="clockout-banner-sub">Clocked in at <strong id="co-forgot-time-in" data-raw="<?= htmlspecialchars($prev_pending_log['time_in']) ?>"><?= htmlspecialchars($prev_pending_log['time_in']) ?></strong> - no time out recorded</div>
          </div>
        </div>
        <button class="clockout-btn clockout-btn-red" onclick="openForgotClockOutSheet()">Fix It</button>
      </div>

      <!-- Forgotten Clock-Out Quick Sheet -->
      <div id="forgot-clockout-sheet-backdrop" style="display:none;position:fixed;inset:0;z-index:9999;background:rgba(0,0,0,0.5);backdrop-filter:blur(3px);" onclick="closeForgotClockOutSheet()"></div>
      <div id="forgot-clockout-sheet" style="display:none;position:fixed;bottom:0;left:0;right:0;z-index:10000;background:var(--surface);border-radius:24px 24px 0 0;padding:0 0 max(24px,env(safe-area-inset-bottom));box-shadow:0 -8px 40px rgba(0,0,0,0.25);transform:translateY(105%);transition:transform 0.32s cubic-bezier(0.16,1,0.3,1);">
        <div style="display:flex;justify-content:center;padding:12px 0 8px;"><span style="width:36px;height:4px;border-radius:99px;background:var(--border2);display:block;"></span></div>
        <div style="padding:0 24px 8px;">
          <div style="font-size:0.68rem;font-weight:700;letter-spacing:0.1em;text-transform:uppercase;color:var(--text-muted);margin-bottom:6px;">Fix Missed Clock-Out</div>
          <div style="font-size:1rem;font-weight:600;color:var(--text);margin-bottom:2px;"><?= date('l, F j, Y', strtotime($ppl_date)) ?></div>
          <div style="font-size:0.8rem;color:var(--text-muted);margin-bottom:18px;">Clocked in: <strong id="co-forgot-sheet-time-in" data-raw="<?= htmlspecialchars($prev_pending_log['time_in']) ?>"><?= htmlspecialchars($prev_pending_log['time_in']) ?></strong></div>

          <label style="font-size:0.75rem;font-weight:600;color:var(--text-muted);display:block;margin-bottom:6px;">Time Out</label>
          <div style="display:flex;align-items:center;gap:8px;margin-bottom:20px;">
            <input type="text" inputmode="none" id="co_forgot_time_out" class="tio-input" style="width:130px;" placeholder="17:00" onclick="ojtCpOpen(this,'Time Out','#f87171')">
          </div>

          <label style="font-size:0.75rem;font-weight:600;color:var(--text-muted);display:block;margin-bottom:6px;">Lunch Break <span style="font-weight:400;opacity:0.7;">(optional)</span></label>
          <div style="display:flex;align-items:center;gap:8px;margin-bottom:20px;flex-wrap:wrap;">
            <input type="text" inputmode="none" id="co_forgot_lunch_start" class="tio-input" style="width:120px;" onclick="ojtCpOpen(this,'Lunch Start','#fbbf24')" <?php if (!empty($prev_pending_log['lunch_start'])): ?>data-raw="<?= htmlspecialchars($prev_pending_log['lunch_start']) ?>" value="<?= htmlspecialchars($prev_pending_log['lunch_start']) ?>" <?php endif; ?>>
            <span style="color:var(--text-muted);font-size:0.9rem;">–</span>
            <input type="text" inputmode="none" id="co_forgot_lunch_end" class="tio-input" style="width:120px;" onclick="ojtCpOpen(this,'Lunch End','#fbbf24')" <?php if (!empty($prev_pending_log['lunch_end'])): ?>data-raw="<?= htmlspecialchars($prev_pending_log['lunch_end']) ?>" value="<?= htmlspecialchars($prev_pending_log['lunch_end']) ?>" <?php endif; ?>>
            <button type="button" onclick="clearForgotLunch()" title="No lunch break" style="background:none;border:1px solid var(--border2);border-radius:99px;font-size:0.62rem;color:var(--text-muted);padding:4px 11px;cursor:pointer;transition:all 0.15s;font-family:var(--font-body);" onmouseover="this.style.borderColor='#f87171';this.style.color='#f87171';" onmouseout="this.style.borderColor='';this.style.color='';">Clear</button>
          </div>

          <div style="display:flex;gap:10px;">
            <button class="ojt-cp-btn ojt-cp-btn-clear" style="flex:none;padding:13px 18px;border-radius:12px;border:1px solid var(--border2);background:none;color:var(--text-light);cursor:pointer;font-family:var(--font-body);font-size:0.85rem;" onclick="closeForgotClockOutSheet()">Cancel</button>
            <button id="co-forgot-submit-btn" style="flex:1;padding:13px;border-radius:12px;border:none;background:#ef4444;color:#fff;font-size:0.9rem;font-weight:600;cursor:pointer;font-family:var(--font-body);transition:filter 0.15s;" onclick="submitForgotClockOut()">Save & Fix</button>
          </div>
          <div id="co-forgot-error" style="display:none;margin-top:10px;font-size:0.78rem;color:#f87171;padding:8px 12px;background:rgba(248,113,113,0.08);border-radius:8px;"></div>
        </div>
      </div>

      <style>
        /* ── Red overrides for the forgotten clock-out banner ── */
        .clockout-banner-forgot {
          border-color: rgba(239, 68, 68, 0.4) !important;
          box-shadow: 0 8px 32px rgba(0, 0, 0, 0.22), 0 2px 8px rgba(0, 0, 0, 0.12),
            inset 0 0 0 1px rgba(239, 68, 68, 0.08) !important;
        }

        .clockout-dot-red {
          background: #ef4444 !important;
          box-shadow: 0 0 0 3px rgba(239, 68, 68, 0.25) !important;
          animation: coPulseRed 1.8s ease-in-out infinite !important;
        }

        @keyframes coPulseRed {

          0%,
          100% {
            box-shadow: 0 0 0 3px rgba(239, 68, 68, 0.25);
          }

          50% {
            box-shadow: 0 0 0 7px rgba(239, 68, 68, 0.08);
          }
        }

        .clockout-btn-red {
          background: #ef4444 !important;
        }

        .clockout-btn-red:hover {
          filter: brightness(1.12);
        }

        @media (min-width: 600px) {
          #forgot-clockout-sheet {
            bottom: 32px !important;
            left: 50% !important;
            right: auto !important;
            width: 380px !important;
            transform: translateX(-50%) translateY(calc(100% + 40px)) !important;
            border-radius: 20px !important;
            transition: transform 0.28s cubic-bezier(0.16, 1, 0.3, 1), opacity 0.2s ease !important;
            opacity: 0;
          }

          #forgot-clockout-sheet.co-forgot-open {
            transform: translateX(-50%) translateY(0) !important;
            opacity: 1;
          }

          #forgot-clockout-sheet div[style*="justify-content:center"] {
            display: none;
          }
        }
      </style>
      <script>
        // ── Shared time-format helper (used by both banners) ──
        function coFmt24to(raw, use12h) {
          if (!raw || !/^\d{2}:\d{2}$/.test(raw)) return raw;
          var p = raw.split(':').map(Number);
          if (!use12h) return raw;
          var isPm = p[0] >= 12,
            h12 = p[0] % 12 || 12;
          return h12 + ':' + String(p[1]).padStart(2, '0') + ' ' + (isPm ? 'PM' : 'AM');
        }

        // ── Apply time-format to forgot banner labels immediately (inline, not deferred) ──
        (function() {
          var fmt = localStorage.getItem('ojt-time-format') || '24h';
          var use12h = fmt === '12h';
          ['co-forgot-time-in', 'co-forgot-sheet-time-in'].forEach(function(id) {
            var el = document.getElementById(id);
            if (el && el.dataset.raw) el.textContent = coFmt24to(el.dataset.raw, use12h);
          });
          ['co_forgot_lunch_start', 'co_forgot_lunch_end'].forEach(function(id) {
            var inp = document.getElementById(id);
            if (inp && inp.dataset.raw) inp.value = coFmt24to(inp.dataset.raw, use12h);
          });
        })();

        // ── Animate in forgot banner and stack below today banner if both present ──
        document.addEventListener('DOMContentLoaded', function() {
          var forgot = document.getElementById('clockout-banner-forgot');
          var today = document.getElementById('clockout-banner');
          if (!forgot) return;

          setTimeout(function() {
            forgot.classList.add('co-bar-visible');
            document.body.classList.add('has-co-bar');

            // PHP told us both banners are present - stack forgot beneath today
            <?php if ($today_pending && $prev_pending_log): ?>
              if (today) {
                var gap = 8;
                var todayH = today.getBoundingClientRect().height;
                var basePx = 73;
                forgot.style.top = (basePx + todayH + gap) + 'px';
                document.body.classList.add('has-two-co-bars');
              }
            <?php endif; ?>
          }, 130); // slightly after today's 110ms so today's height is available
        });

        function clearForgotLunch() {
          var lsEl = document.getElementById('co_forgot_lunch_start');
          var leEl = document.getElementById('co_forgot_lunch_end');
          if (lsEl) {
            lsEl.value = '';
            delete lsEl.dataset.raw;
          }
          if (leEl) {
            leEl.value = '';
            delete leEl.dataset.raw;
          }
        }

        function openForgotClockOutSheet() {
          var sheet = document.getElementById('forgot-clockout-sheet');
          var bd = document.getElementById('forgot-clockout-sheet-backdrop');
          sheet.style.display = 'block';
          bd.style.display = 'block';
          void sheet.offsetWidth;
          if (window.innerWidth >= 600) {
            sheet.classList.add('co-forgot-open');
          } else {
            sheet.style.transform = 'translateY(0)';
          }
          // Pre-fill time out as end-of-day; honour user's time format
          var coEl = document.getElementById('co_forgot_time_out');
          if (coEl && !coEl.dataset.raw) {
            coEl.dataset.raw = '17:00';
            coEl.value = coFmt24to('17:00', localStorage.getItem('ojt-time-format') === '12h');
          }
        }

        function closeForgotClockOutSheet() {
          var sheet = document.getElementById('forgot-clockout-sheet');
          var bd = document.getElementById('forgot-clockout-sheet-backdrop');
          if (window.innerWidth >= 600) {
            sheet.classList.remove('co-forgot-open');
            setTimeout(function() {
              sheet.style.display = 'none';
              bd.style.display = 'none';
            }, 280);
          } else {
            sheet.style.transform = 'translateY(105%)';
            setTimeout(function() {
              sheet.style.display = 'none';
              bd.style.display = 'none';
            }, 320);
          }
        }

        function submitForgotClockOut() {
          var el = document.getElementById('co_forgot_time_out');
          var raw = (el && (el.dataset.raw || (el.value && el.value.match(/^\d{2}:\d{2}$/) ? el.value : ''))) || '';
          var err = document.getElementById('co-forgot-error');
          if (!raw || !raw.match(/^\d{2}:\d{2}$/)) {
            err.textContent = 'Please select a valid time.';
            err.style.display = 'block';
            return;
          }
          var btn = document.getElementById('co-forgot-submit-btn');
          btn.disabled = true;
          btn.textContent = 'Saving…';
          err.style.display = 'none';

          var lsEl = document.getElementById('co_forgot_lunch_start');
          var leEl = document.getElementById('co_forgot_lunch_end');
          var lsRaw = (lsEl && (lsEl.dataset.raw || (lsEl.value && lsEl.value.match(/^\d{2}:\d{2}$/) ? lsEl.value : ''))) || '';
          var leRaw = (leEl && (leEl.dataset.raw || (leEl.value && leEl.value.match(/^\d{2}:\d{2}$/) ? leEl.value : ''))) || '';

          var form = document.createElement('form');
          form.method = 'POST';
          form.action = 'edit-log.php?id=<?= (int)$prev_pending_log['id'] ?>&clockout=1';
          var fields = {
            'csrf_token': '<?= htmlspecialchars(csrfToken()) ?>',
            'log_date': '<?= htmlspecialchars($ppl_date) ?>',
            'hours': '0',
            'minutes': '0',
            'time_in': '<?= htmlspecialchars($prev_pending_log['time_in']) ?>',
            'time_out': raw,
            'lunch_start': lsRaw,
            'lunch_end': leRaw,
            'remarks': '',
            '_clockout_quick': '1'
          };
          Object.keys(fields).forEach(function(k) {
            var inp = document.createElement('input');
            inp.type = 'hidden';
            inp.name = k;
            inp.value = fields[k];
            form.appendChild(inp);
          });
          document.body.appendChild(form);
          form.submit();
        }
      </script>
    <?php endif; // end $prev_pending_log 
    ?>

    <?php if ($today_pending): ?>
      <!-- Clock-Out Quick Sheet -->
      <div id="clockout-sheet-backdrop" style="display:none;position:fixed;inset:0;z-index:9999;background:rgba(0,0,0,0.5);backdrop-filter:blur(3px);" onclick="closeClockOutSheet()"></div>
      <div id="clockout-sheet" style="display:none;position:fixed;bottom:0;left:0;right:0;z-index:10000;background:var(--surface);border-radius:24px 24px 0 0;padding:0 0 max(24px,env(safe-area-inset-bottom));box-shadow:0 -8px 40px rgba(0,0,0,0.25);transform:translateY(105%);transition:transform 0.32s cubic-bezier(0.16,1,0.3,1);">
        <div class="co-drag-handle" style="display:flex;justify-content:center;padding:12px 0 8px;"><span style="width:36px;height:4px;border-radius:99px;background:var(--border2);display:block;"></span></div>
        <div style="padding:0 24px 8px;">
          <div style="font-size:0.68rem;font-weight:700;letter-spacing:0.1em;text-transform:uppercase;color:var(--text-muted);margin-bottom:6px;">Clock Out</div>
          <div style="font-size:1rem;font-weight:600;color:var(--text);margin-bottom:2px;">Today - <?= htmlspecialchars($today) ?></div>
          <div style="font-size:0.8rem;color:var(--text-muted);margin-bottom:18px;">Clocked in: <strong id="co-sheet-time-in" data-raw="<?= htmlspecialchars($today_log['time_in']) ?>"><?= htmlspecialchars($today_log['time_in']) ?></strong></div>

          <label style="font-size:0.75rem;font-weight:600;color:var(--text-muted);display:block;margin-bottom:6px;">Time Out</label>
          <div style="display:flex;align-items:center;gap:8px;margin-bottom:20px;">
            <input type="text" inputmode="none" id="co_time_out" class="tio-input" style="width:130px;" placeholder="17:00" onclick="ojtCpOpen(this,'Time Out','#f87171')">
            <button type="button" class="tio-now-btn" style="padding:8px 14px;font-size:0.75rem;" onclick="coSetNow()">Now</button>
          </div>

          <label style="font-size:0.75rem;font-weight:600;color:var(--text-muted);display:block;margin-bottom:6px;">Lunch Break <span style="font-weight:400;opacity:0.7;">(optional - deducted from total)</span></label>
          <div style="display:flex;align-items:center;gap:8px;margin-bottom:20px;flex-wrap:wrap;">
            <input type="text" inputmode="none" id="co_lunch_start" class="tio-input" style="width:120px;" onclick="ojtCpOpen(this,'Lunch Start','#fbbf24')" <?php if (!empty($today_log['lunch_start'])): ?>data-raw="<?= htmlspecialchars($today_log['lunch_start']) ?>" value="<?= htmlspecialchars($today_log['lunch_start']) ?>" <?php endif; ?>>
            <span style="color:var(--text-muted);font-size:0.9rem;">–</span>
            <input type="text" inputmode="none" id="co_lunch_end" class="tio-input" style="width:120px;" onclick="ojtCpOpen(this,'Lunch End','#fbbf24')" <?php if (!empty($today_log['lunch_end'])): ?>data-raw="<?= htmlspecialchars($today_log['lunch_end']) ?>" value="<?= htmlspecialchars($today_log['lunch_end']) ?>" <?php endif; ?>>
            <button type="button" onclick="clearTodayLunch()" title="No lunch break" style="background:none;border:1px solid var(--border2);border-radius:99px;font-size:0.62rem;color:var(--text-muted);padding:4px 11px;cursor:pointer;transition:all 0.15s;font-family:var(--font-body);" onmouseover="this.style.borderColor='#f87171';this.style.color='#f87171';" onmouseout="this.style.borderColor='';this.style.color='';">Clear</button>
          </div>

          <div style="display:flex;gap:10px;">
            <button class="ojt-cp-btn ojt-cp-btn-clear" style="flex:none;padding:13px 18px;border-radius:12px;border:1px solid var(--border2);background:none;color:var(--text-light);cursor:pointer;font-family:var(--font-body);font-size:0.85rem;" onclick="closeClockOutSheet()">Cancel</button>
            <button id="co-submit-btn" style="flex:1;padding:13px;border-radius:12px;border:none;background:var(--accent);color:var(--on-accent);font-size:0.9rem;font-weight:600;cursor:pointer;font-family:var(--font-body);transition:filter 0.15s;" onclick="submitClockOut()">Save Clock Out</button>
          </div>
          <div id="co-error" style="display:none;margin-top:10px;font-size:0.78rem;color:#f87171;padding:8px 12px;background:rgba(248,113,113,0.08);border-radius:8px;"></div>
        </div>
      </div>

      <style>
        /* Desktop: floating card instead of bottom sheet */
        @media (min-width: 600px) {
          #clockout-sheet {
            bottom: 32px !important;
            left: 50% !important;
            right: auto !important;
            width: 380px !important;
            transform: translateX(-50%) translateY(calc(100% + 40px)) !important;
            border-radius: 20px !important;
            transition: transform 0.28s cubic-bezier(0.16, 1, 0.3, 1), opacity 0.2s ease !important;
            opacity: 0;
          }

          #clockout-sheet.co-open {
            transform: translateX(-50%) translateY(0) !important;
            opacity: 1;
          }

          #clockout-sheet .co-drag-handle {
            display: none;
          }
        }
      </style>
      <script>
        // Animate the fixed top bar in after page loads
        document.addEventListener('DOMContentLoaded', function() {
          var bar = document.getElementById('clockout-banner');
          if (!bar) return;
          setTimeout(function() {
            bar.classList.add('co-bar-visible');
            document.body.classList.add('has-co-bar');
          }, 110);
        });

        function clearTodayLunch() {
          var lsEl = document.getElementById('co_lunch_start');
          var leEl = document.getElementById('co_lunch_end');
          if (lsEl) {
            lsEl.value = '';
            delete lsEl.dataset.raw;
          }
          if (leEl) {
            leEl.value = '';
            delete leEl.dataset.raw;
          }
        }

        function openClockOutSheet() {
          var sheet = document.getElementById('clockout-sheet');
          var bd = document.getElementById('clockout-sheet-backdrop');
          sheet.style.display = 'block';
          bd.style.display = 'block';
          void sheet.offsetWidth;
          if (window.innerWidth >= 600) {
            sheet.classList.add('co-open');
          } else {
            sheet.style.transform = 'translateY(0)';
          }
          var co = document.getElementById('co_time_out');
          if (co && !co.dataset.raw) coSetNow();
        }

        function closeClockOutSheet() {
          var sheet = document.getElementById('clockout-sheet');
          var bd = document.getElementById('clockout-sheet-backdrop');
          if (window.innerWidth >= 600) {
            sheet.classList.remove('co-open');
            setTimeout(function() {
              sheet.style.display = 'none';
              bd.style.display = 'none';
            }, 280);
          } else {
            sheet.style.transform = 'translateY(105%)';
            setTimeout(function() {
              sheet.style.display = 'none';
              bd.style.display = 'none';
            }, 320);
          }
        }

        function coSetNow() {
          var now = new Date();
          var h24 = now.getHours(),
            mn = now.getMinutes();
          var raw = String(h24).padStart(2, '0') + ':' + String(mn).padStart(2, '0');
          var el = document.getElementById('co_time_out');
          if (!el) return;
          el.dataset.raw = raw;
          var fmt = localStorage.getItem('ojt-time-format') || '24h';
          if (fmt === '12h') {
            var isPm = h24 >= 12,
              h12 = h24 % 12 || 12;
            el.value = h12 + ':' + String(mn).padStart(2, '0') + ' ' + (isPm ? 'PM' : 'AM');
          } else {
            el.value = raw;
          }
        }

        function submitClockOut() {
          var el = document.getElementById('co_time_out');
          var raw = (el && (el.dataset.raw || (el.value && el.value.match(/^\d{2}:\d{2}$/) ? el.value : ''))) || '';
          var err = document.getElementById('co-error');
          if (!raw || !raw.match(/^\d{2}:\d{2}$/)) {
            err.textContent = 'Please select a valid time.';
            err.style.display = 'block';
            return;
          }
          var btn = document.getElementById('co-submit-btn');
          btn.disabled = true;
          btn.textContent = 'Saving…';
          err.style.display = 'none';

          var lsEl = document.getElementById('co_lunch_start');
          var leEl = document.getElementById('co_lunch_end');
          var lsRaw = (lsEl && (lsEl.dataset.raw || (lsEl.value && lsEl.value.match(/^\d{2}:\d{2}$/) ? lsEl.value : ''))) || '';
          var leRaw = (leEl && (leEl.dataset.raw || (leEl.value && leEl.value.match(/^\d{2}:\d{2}$/) ? leEl.value : ''))) || '';

          var fd = new FormData();
          fd.append('log_id', '<?= (int)($today_log['id'] ?? 0) ?>');
          fd.append('field', 'time_out_direct');
          fd.append('value', raw);
          fd.append('csrf_token', '<?= htmlspecialchars(csrfToken()) ?>');

          // Use update-log-field.php with a special field name, or inline AJAX to edit-log.php
          // We'll POST to a small dedicated handler. Since we don't have one, we build a form.
          var form = document.createElement('form');
          form.method = 'POST';
          form.action = 'edit-log.php?id=<?= (int)($today_log['id'] ?? 0) ?>&clockout=1';
          var fields = {
            'csrf_token': '<?= htmlspecialchars(csrfToken()) ?>',
            'log_date': '<?= htmlspecialchars($today) ?>',
            'hours': '0',
            'minutes': '0',
            'time_in': '<?= htmlspecialchars($today_log['time_in'] ?? '') ?>',
            'time_out': raw,
            'lunch_start': lsRaw,
            'lunch_end': leRaw,
            'remarks': '',
            '_clockout_quick': '1'
          };
          Object.keys(fields).forEach(function(k) {
            var inp = document.createElement('input');
            inp.type = 'hidden';
            inp.name = k;
            inp.value = fields[k];
            form.appendChild(inp);
          });
          document.body.appendChild(form);
          form.submit();
        }
        // Apply saved time-format to static "Clocked in" labels and pre-filled lunch inputs
        (function() {
          var fmt = localStorage.getItem('ojt-time-format') || '24h';

          function fmt24to(raw, use12h) {
            if (!raw || !/^\d{2}:\d{2}$/.test(raw)) return raw;
            var parts = raw.split(':').map(Number);
            var h24 = parts[0],
              mn = parts[1];
            if (!use12h) return raw;
            var isPm = h24 >= 12,
              h12 = h24 % 12 || 12;
            return h12 + ':' + String(mn).padStart(2, '0') + ' ' + (isPm ? 'PM' : 'AM');
          }
          var use12h = fmt === '12h';
          // Banner label
          var bannerEl = document.getElementById('co-banner-time-in');
          if (bannerEl) bannerEl.textContent = fmt24to(bannerEl.dataset.raw, use12h);
          // Sheet label
          var sheetEl = document.getElementById('co-sheet-time-in');
          if (sheetEl) sheetEl.textContent = fmt24to(sheetEl.dataset.raw, use12h);
          // Lunch inputs (ojtRefreshAllDisplays handles .tio-input but runs after clock-picker init;
          // do it eagerly here so the values are correct before the sheet opens)
          ['co_lunch_start', 'co_lunch_end'].forEach(function(id) {
            var inp = document.getElementById(id);
            if (inp && inp.dataset.raw) {
              inp.value = fmt24to(inp.dataset.raw, use12h);
            }
          });
        })();
        // Allow tio-input style inside the sheet (class reuse)
        document.addEventListener('DOMContentLoaded', function() {
          var coEl = document.getElementById('co_time_out');
          if (coEl) coSetNow();
          // Pre-fill lunch with 12:00–13:00 only if there is no existing clock-in record
          // (i.e. this is a brand-new log). If a record already exists with null lunch,
          // the user intentionally cleared it - respect that and leave the fields empty.
          var lunchAlreadyRecorded = <?= ($today_log && array_key_exists('lunch_start', $today_log)) ? 'true' : 'false' ?>;
          var fmt = localStorage.getItem('ojt-time-format') || '24h';
          var lsEl = document.getElementById('co_lunch_start');
          var leEl = document.getElementById('co_lunch_end');
          if (!lunchAlreadyRecorded) {
            if (lsEl && !lsEl.value) {
              lsEl.dataset.raw = '12:00';
              lsEl.value = fmt === '12h' ? '12:00 PM' : '12:00';
            }
            if (leEl && !leEl.value) {
              leEl.dataset.raw = '13:00';
              leEl.value = fmt === '12h' ? '1:00 PM' : '13:00';
            }
          }
        });
      </script>
    <?php endif; ?>
    <?php
    function statHours($h)
    {
      $hh = floor($h);
      $mm = round(($h - $hh) * 60);
      if ($mm === 60) {
        $hh++;
        $mm = 0;
      }
      if ($hh > 0 && $mm > 0) return "<span>{$hh}</span><small>h</small>&nbsp;<span>{$mm}</span><small>m</small>";
      if ($hh > 0)             return "<span>{$hh}</span><small>h</small>";
      if ($mm > 0)             return "<span>{$mm}</span><small>m</small>";
      return "<span>0</span><small>h</small>";
    }
    ?>
    <div class="card-grid">
      <div class="stat-cell">
        <span class="stat-label">Required</span>
        <span class="stat-value stat-hm"><?= statHours($required) ?></span>
        <span class="stat-sub">total hours</span>
      </div>
      <div class="stat-cell">
        <span class="stat-label">Logged</span>
        <span class="stat-value stat-hm"><?= statHours($total) ?></span>
        <span class="stat-sub"><?= $progress_pct ?>% complete</span>
      </div>
      <div class="stat-cell">
        <span class="stat-label">Remaining</span>
        <span class="stat-value stat-hm <?= $remaining > 0 ? 'danger' : 'success' ?>"><?= statHours($remaining) ?></span>
        <span class="stat-sub"><?= $remaining > 0 ? 'hours to go' : 'all done!' ?></span>
      </div>
    </div>

    <!-- Progress -->
    <div class="progress-wrap">
      <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:8px;">
        <span style="font-size:0.75rem; letter-spacing:0.1em; text-transform:uppercase; color:var(--text-light);">Progress</span>
        <span style="font-size:0.82rem; color:var(--text-muted);"><?= $progress_pct ?>%</span>
      </div>
      <div class="progress-bar-track" style="margin-top:10px;">
        <div class="progress-bar-fill<?= $progress_pct > 0 ? ' has-progress' : '' ?>" style="width: <?= $progress_pct ?>%;"></div>
      </div>
      <div class="estimate-block" style="margin-top:16px;">
        <div style="font-size:0.7rem; text-transform:uppercase; letter-spacing:0.1em; opacity:0.7; margin-bottom:4px;">Estimated Completion</div>
        <strong style="color:var(--accent-dk); font-size:0.95rem;"><?= $estimate_date ?></strong>
        <?php if ($estimate_detail): ?>
          <div style="font-size:0.75rem; margin-top:2px; opacity:0.75;"><?= $estimate_detail ?></div>
        <?php endif; ?>
        <?php if ($days_counter !== null): ?>
          <div style="margin-top:10px; display:inline-flex; align-items:center; gap:8px; background:var(--surface2); border:1px solid var(--border2); border-radius:10px; padding:7px 14px;">
            <span style="font-size:1.35rem; font-weight:700; color:var(--accent-dk); line-height:1;"><?= $days_counter ?></span>
            <span style="font-size:0.75rem; color:var(--text-muted); line-height:1.3;">
              working day<?= $days_counter !== 1 ? 's' : '' ?> to go<br>
            </span>
          </div>
        <?php endif; ?>
      </div>
    </div>

    <?php
    // Build a map of date => log for calendar rendering
    $log_map = [];
    foreach ($logs as $log) {
      $log_map[$log['log_date']] = $log;
    }

    // Figure out which months are in the current view
    $months = [];
    $view_start = new DateTime($start_date);
    $view_end   = new DateTime($end_date);
    $view_start->modify('first day of this month');
    $cur = clone $view_start;
    while ($cur <= $view_end) {
      $months[] = clone $cur;
      $cur->modify('+1 month');
    }
    ?>



    <div class="cal-nav" id="cal-section">
      <div class="cal-nav-left">
        <div style="display:flex; align-items:center; gap:10px;">
          <h3 style="font-family:var(--font-head); font-weight:400; font-size:1.1rem; margin:0;">Time Logs</h3>
          <div class="view-toggle-group">
            <button type="button" class="view-toggle-btn <?= $cal_view === 'scroll' ? 'active' : '' ?>" title="Scroll view" onclick="switchView('scroll')">
              <svg width="14" height="14" viewBox="0 0 14 14" fill="none">
                <rect x="1" y="1" width="12" height="3" rx="1" fill="currentColor" opacity="0.9" />
                <rect x="1" y="5.5" width="12" height="3" rx="1" fill="currentColor" opacity="0.6" />
                <rect x="1" y="10" width="12" height="3" rx="1" fill="currentColor" opacity="0.3" />
              </svg>
            </button>
            <button type="button" class="view-toggle-btn <?= $cal_view === 'paged' ? 'active' : '' ?>" title="Paged view" onclick="switchView('paged')">
              <svg width="14" height="14" viewBox="0 0 14 14" fill="none">
                <path d="M1 7 L4.5 3.5 M1 7 L4.5 10.5" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" />
                <rect x="5" y="2" width="8" height="10" rx="1.5" fill="currentColor" opacity="0.8" />
              </svg>
            </button>
            <button type="button" class="view-toggle-btn <?= $cal_view === 'heatmap' ? 'active' : '' ?>" title="Heatmap view" onclick="switchView('heatmap')">
              <svg width="14" height="14" viewBox="0 0 14 14" fill="none">
                <rect x="1" y="1" width="3" height="3" rx="0.7" fill="currentColor" opacity="0.3" />
                <rect x="5.5" y="1" width="3" height="3" rx="0.7" fill="currentColor" opacity="0.7" />
                <rect x="10" y="1" width="3" height="3" rx="0.7" fill="currentColor" />
                <rect x="1" y="5.5" width="3" height="3" rx="0.7" fill="currentColor" opacity="0.7" />
                <rect x="5.5" y="5.5" width="3" height="3" rx="0.7" fill="currentColor" />
                <rect x="10" y="5.5" width="3" height="3" rx="0.7" fill="currentColor" opacity="0.5" />
                <rect x="1" y="10" width="3" height="3" rx="0.7" fill="currentColor" />
                <rect x="5.5" y="10" width="3" height="3" rx="0.7" fill="currentColor" opacity="0.4" />
                <rect x="10" y="10" width="3" height="3" rx="0.7" fill="currentColor" opacity="0.9" />
              </svg>
            </button>
          </div>
        </div>
        <span style="font-size:0.75rem; color:var(--text-light); margin-top: 8px;"><?= date('M j, Y', strtotime($start_date)) ?> - <?= date('M j, Y', strtotime($end_date)) ?></span>
      </div>
      <div style="display:flex; align-items:center; gap:8px; flex-wrap:wrap;">
        <form method="get" id="filter-form" style="display:flex; gap:8px; align-items:flex-end; flex-wrap:wrap;">
          <div class="filter-field">
            <label class="filter-label">From</label>
            <input type="date" name="start" id="filter-start" value="<?= htmlspecialchars($start_date) ?>" onchange="autoFilter()" class="filter-date-input">
          </div>
          <div class="filter-field">
            <label class="filter-label">To</label>
            <input type="date" name="end" id="filter-end" value="<?= htmlspecialchars($end_date) ?>" onchange="autoFilter()" class="filter-date-input">
          </div>
        </form>
        <!-- ── Export dropdown ── -->
        <div class="ojt-export-wrap" id="ojt-export-wrap">
          <button class="ojt-export-btn" id="ojt-export-trigger"
                  onclick="ojtExportToggle(event)"
                  title="Export logs">
            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
              <path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/>
              <polyline points="7 10 12 15 17 10"/>
              <line x1="12" y1="15" x2="12" y2="3"/>
            </svg>
            <span>Export</span>
            <svg class="ojt-export-chevron" width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round"><polyline points="6 9 12 15 18 9"/></svg>
          </button>

          <div class="ojt-export-menu" id="ojt-export-menu" aria-hidden="true">
            <?php
            $exp_base = 'export.php?start=' . urlencode($start_date) . '&end=' . urlencode($end_date);
            $formats = [
              ['csv',   'CSV',  'Spreadsheet rows (.csv)',  'M9 17H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11l5 5v10a2 2 0 0 1-2 2h-1M9 17a2 2 0 0 0 2 2h2a2 2 0 0 0 2-2M9 17H7m10 0h-2', '#16a34a'],
              ['excel', 'XLSX', 'Excel workbook (.xlsx)',    'M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8zM14 2v6h6M10 12l4 8M14 12l-4 8', '#1d6f42'],
              ['pdf',   'PDF',  'Print / Save as PDF',       'M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8zM14 2v6h6M16 17H8M16 13H8M10 9H8', '#dc2626'],
              ['docx',  'DOCX', 'Word document (.docx)',     'M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8zM14 2v6h6M8 13h8M8 17h8M8 9h2', '#2563eb'],
            ];
            foreach ($formats as [$fmt, $label, $desc, $path, $color]):
              $href = $exp_base . '&format=' . $fmt;
              $target = $fmt === 'pdf' ? ' target="_blank" rel="noopener"' : '';
            ?>
            <a href="<?= htmlspecialchars($href, ENT_QUOTES, 'UTF-8') ?>"<?= $target ?> class="ojt-export-option" onclick="ojtExportClose()">
              <span class="ojt-export-icon" style="color:<?= $color ?>; background:<?= $color ?>18; border-color:<?= $color ?>30;">
                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="<?= htmlspecialchars($path, ENT_QUOTES, 'UTF-8') ?>"/></svg>
              </span>
              <span class="ojt-export-label">
                <strong><?= $label ?></strong>
                <small><?= $desc ?></small>
              </span>
            </a>
            <?php endforeach; ?>
          </div>
        </div>

        <style>
          .ojt-export-wrap { position: relative; align-self: flex-end; }
          .ojt-export-btn {
            display: inline-flex; align-items: center; gap: 6px;
            padding: 7px 13px; font-size: 0.78rem; font-weight: 600;
            color: var(--text-muted); background: var(--surface2);
            border: 1px solid var(--border2); border-radius: 8px;
            text-decoration: none; white-space: nowrap; cursor: pointer;
            font-family: var(--font-body); line-height: 1;
            transition: background 0.15s, color 0.15s, border-color 0.15s;
          }
          .ojt-export-btn:hover, .ojt-export-btn.open {
            background: var(--accent-lt); color: var(--accent-dk);
            border-color: color-mix(in srgb, var(--accent) 35%, transparent);
          }
          .ojt-export-chevron { transition: transform 0.2s ease; flex-shrink: 0; }
          .ojt-export-btn.open .ojt-export-chevron { transform: rotate(180deg); }
          .ojt-export-menu {
            display: none; position: absolute; right: 0; top: calc(100% + 6px);
            min-width: 210px; background: var(--surface);
            border: 1px solid var(--border2); border-radius: 12px;
            box-shadow: 0 8px 32px rgba(0,0,0,0.16), 0 2px 8px rgba(0,0,0,0.08);
            padding: 6px; z-index: 800;
            animation: exportMenuIn 0.18s cubic-bezier(0.16,1,0.3,1) both;
          }
          .ojt-export-menu.open { display: block; }
          @keyframes exportMenuIn {
            from { opacity:0; transform: translateY(-6px) scale(0.97); }
            to   { opacity:1; transform: translateY(0) scale(1); }
          }
          .ojt-export-option {
            display: flex; align-items: center; gap: 10px;
            padding: 9px 10px; border-radius: 8px;
            text-decoration: none; color: var(--text); transition: background 0.12s;
          }
          .ojt-export-option:hover { background: var(--surface2); text-decoration: none; }
          .ojt-export-icon {
            width: 32px; height: 32px; border-radius: 8px; border: 1px solid;
            display: flex; align-items: center; justify-content: center; flex-shrink: 0;
          }
          .ojt-export-label { display: flex; flex-direction: column; gap: 1px; }
          .ojt-export-label strong { font-size: 0.82rem; font-weight: 700; line-height: 1; }
          .ojt-export-label small  { font-size: 0.68rem; color: var(--text-muted); line-height: 1; }
          @media (max-width: 600px) {
            .ojt-export-btn { padding: 7px 10px; }
            .ojt-export-menu {
              right: 12px;
              left: 0;
              min-width: unset;
              width: calc(100vw - 24px);
              max-width: 200px;
            }
          }
        </style>
        <script>
          function ojtExportToggle(e) {
            e.stopPropagation();
            var btn  = document.getElementById('ojt-export-trigger');
            var menu = document.getElementById('ojt-export-menu');
            var open = menu.classList.toggle('open');
            btn.classList.toggle('open', open);
            menu.setAttribute('aria-hidden', String(!open));
          }
          function ojtExportClose() {
            document.getElementById('ojt-export-trigger').classList.remove('open');
            var menu = document.getElementById('ojt-export-menu');
            menu.classList.remove('open');
            menu.setAttribute('aria-hidden', 'true');
          }
          document.addEventListener('click', function(e) {
            var wrap = document.getElementById('ojt-export-wrap');
            if (wrap && !wrap.contains(e.target)) ojtExportClose();
          });
          // Keep export links in sync when date filter changes
          document.addEventListener('DOMContentLoaded', function() {
            var origFilter = window.autoFilter;
            window.autoFilter = function() {
              var s  = document.getElementById('filter-start').value;
              var e2 = document.getElementById('filter-end').value;
              if (s && e2) {
                document.querySelectorAll('.ojt-export-option').forEach(function(a) {
                  var url = new URL(a.href, location.href);
                  url.searchParams.set('start', s);
                  url.searchParams.set('end',   e2);
                  a.href = url.pathname + url.search;
                });
              }
              if (origFilter) origFilter();
            };
          });
        </script>
        <form method="post" id="delete-form" style="display:none;">
          <?= csrfField() ?>
          <input type="hidden" name="delete_submit" value="1">
          <input type="hidden" name="start" value="<?= htmlspecialchars($start_date) ?>">
          <input type="hidden" name="end" value="<?= htmlspecialchars($end_date) ?>">
          <input type="hidden" name="scroll_pos" id="delete-scroll-pos" value="0">
          <div id="delete-selections"></div>
        </form>
        <form method="post" id="bulk-edit-form" style="display:none;">
          <?= csrfField() ?>
          <input type="hidden" name="bulk_edit_submit" value="1">
          <input type="hidden" name="start" value="<?= htmlspecialchars($start_date) ?>">
          <input type="hidden" name="end" value="<?= htmlspecialchars($end_date) ?>">
          <input type="hidden" name="scroll_pos" id="bulk-scroll-pos" value="0">
          <div id="bulk-edit-selections"></div>
        </form>
      </div>
    </div>

    <!-- Legend + collapsible tip -->
    <div class="cal-legend-wrap">
      <div class="cal-legend">
        <span class="legend-item"><span class="legend-dot" style="background:var(--surface2); border:1px solid var(--border);"></span>No log</span>
        <span class="legend-item"><span class="legend-dot" style="background:#fff7ed; border-left:3px solid #f59e0b;"></span>Clocked in (no out)</span>
        <span class="legend-item"><span class="legend-dot" style="background:var(--cal-absent);"></span>Absent / 0h</span>
        <span class="legend-item"><span class="legend-dot" style="background:var(--cal-partial);"></span>Partial (&lt;6h)</span>
        <span class="legend-item"><span class="legend-dot" style="background:var(--cal-full);"></span>Full day (≥6h)</span>
      </div>
      <button type="button" class="absent-tip-toggle" id="absent-tip-btn" onclick="toggleAbsentTip()" aria-expanded="false">
        <span>💡</span>
        <span>Tips</span>
        <svg class="absent-tip-chevron" width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round">
          <polyline points="9 18 15 12 9 6" />
        </svg>
      </button>
    </div>
    <div class="absent-tip" id="absent-tip-body" style="display:none;">
      <div class="absent-tip-row">
        <span class="absent-tip-icon">💡</span>
        <span>Log <strong>0 hours</strong> on absent or holiday days - future dates left blank are assumed to be working days, making your estimated completion date appear <strong>earlier than it really is</strong>.</span>
      </div>
      <div class="absent-tip-row">
        <span class="absent-tip-icon">👆</span>
        <span><strong>Tap once</strong> to open a day's details. <strong>Press &amp; hold</strong> to multi-select days for bulk actions.</span>
      </div>
    </div>

    <!-- Calendar Grid(s) -->
    <?php if (empty($logs)): ?>
      <div class="empty-state" style="margin-top:16px;">
        <p>No logs found in the selected date range.</p>
        <a href="log-hours.php" onclick="saveScrollForNav(this)" style="display:inline-block; margin-top:12px; font-size:0.82rem;">+ Add your first log</a>
      </div>

    <?php elseif ($cal_view === 'heatmap'): ?>
      <!-- ════════ HEATMAP VIEW ════════ -->
      <?php
      $hm_start = new DateTime($start_date);
      $hm_end   = new DateTime($end_date);
      $hm_start->modify('first day of this month');
      $hm_cur = clone $hm_start;
      $hm_months = [];
      while ($hm_cur <= $hm_end) {
        $hm_months[] = clone $hm_cur;
        $hm_cur->modify('+1 month');
      }
      ?>
      <div class="hm-year-wrap">
        <?php foreach ($hm_months as $hm_month): ?>
          <?php
          $hm_label     = $hm_month->format('M Y');
          $hm_first_dow = intval($hm_month->format('N')) % 7;
          $hm_days      = intval($hm_month->format('t'));
          ?>
          <div class="hm-month-block">
            <div class="hm-month-name"><?= $hm_label ?></div>
            <div class="hm-day-headers">
              <?php foreach (['S', 'M', 'T', 'W', 'T', 'F', 'S'] as $dh): ?>
                <span class="hm-dh"><?= $dh ?></span>
              <?php endforeach; ?>
            </div>
            <div class="hm-grid">
              <?php for ($e = 0; $e < $hm_first_dow; $e++): ?>
                <span class="hm-dot hm-dot-empty"></span>
              <?php endfor; ?>
              <?php for ($d = 1; $d <= $hm_days; $d++): ?>
                <?php
                $ds  = $hm_month->format('Y-m') . '-' . str_pad($d, 2, '0', STR_PAD_LEFT);
                $log = $log_map[$ds] ?? null;
                $ir  = ($ds >= $start_date && $ds <= $end_date);
                $td  = ($ds === date('Y-m-d'));
                if ($log) {
                  $hrs = floatval($log['hours']);
                  if ($hrs === 0.0) $dc = 'hm-dot-absent';
                  elseif ($hrs < 6)  $dc = 'hm-dot-partial';
                  else               $dc = 'hm-dot-full';
                } else {
                  $dc = '';
                }
                $tip = $log ? ($ds . ' · ' . friendlyHours($log['hours'])) : $ds;
                ?>
                <span
                  class="hm-dot <?= $dc ?> <?= $td ? 'hm-dot-today' : '' ?> <?= !$ir ? 'hm-dot-outrange' : '' ?>"
                  id="day-<?= $ds ?>"
                  data-date="<?= $ds ?>"
                  data-log-id="<?= $log ? $log['id'] : '' ?>"
                  data-hours="<?= $log ? htmlspecialchars(friendlyHours($log['hours'])) : '' ?>"
                  data-remarks="<?= $log ? htmlspecialchars($log['remarks'] ?: '') : '' ?>"
                  data-time-in="<?= $log ? htmlspecialchars($log['time_in'] ?? '') : '' ?>"
                  data-time-out="<?= $log ? htmlspecialchars($log['time_out'] ?? '') : '' ?>"
                  data-has-log="<?= $log ? '1' : '0' ?>"
                  data-in-range="<?= $ir ? '1' : '0' ?>"
                  title="<?= htmlspecialchars($tip) ?>"
                  <?= $ir ? 'onclick="openDayModal(this)"' : '' ?>><span class="hm-day-num"><?= $d ?></span></span>
              <?php endfor; ?>
            </div>
          </div>
        <?php endforeach; ?>
      </div>

    <?php elseif ($cal_view === 'paged'): ?>
      <!-- ════════ PAGED VIEW ════════ -->
      <?php
      $paged_months_data = [];
      foreach ($months as $pm) {
        $paged_months_data[] = $pm->format('Y-m');
      }
      ?>
      <div class="paged-cal-wrap">
        <div class="paged-nav">
          <button class="paged-btn" id="paged-prev" onclick="pagedPrev()" title="Previous month">&#8592;</button>
          <div class="paged-title" id="paged-title"></div>
          <button class="paged-btn" id="paged-next" onclick="pagedNext()" title="Next month">&#8594;</button>
        </div>
        <div id="paged-cal-container"></div>
        <div class="paged-dots" id="paged-dots"></div>
      </div>
      <script>
        (function() {
          var months = <?= json_encode($paged_months_data) ?>;
          var logMap = <?= json_encode($log_map) ?>;
          var startDate = '<?= $start_date ?>';
          var endDate = '<?= $end_date ?>';
          var today = '<?= date('Y-m-d') ?>';
          var cur = months.length - 1;
          var nowKey = today.substring(0, 7);
          var nowIdx = months.indexOf(nowKey);
          if (nowIdx >= 0) cur = nowIdx;
          var savedCur = parseInt(sessionStorage.getItem('ojt-paged-cur'), 10);
          if (!isNaN(savedCur) && savedCur >= 0 && savedCur < months.length) cur = savedCur;

          function friendlyHrs(h) {
            var hh = Math.floor(h),
              mm = Math.round((h - hh) * 60);
            if (hh > 0 && mm > 0) return hh + 'h ' + mm + 'm';
            if (hh > 0) return hh + 'h';
            if (mm > 0) return mm + 'm';
            return '0h';
          }

          var selectedDates = {}; // {date: {id, empty}} - survives month navigation

          function render() {
            // Snapshot checked boxes BEFORE wiping DOM
            document.querySelectorAll('.row-check').forEach(function(cb) {
              if (cb.checked) {
                selectedDates[cb.dataset.date] = {
                  id: cb.dataset.id || '',
                  empty: cb.dataset.empty || ''
                };
              } else {
                // If unchecked (user deselected on this month), remove from map
                delete selectedDates[cb.dataset.date];
              }
            });

            var ym = months[cur];
            var year = parseInt(ym.split('-')[0]);
            var month = parseInt(ym.split('-')[1]);
            var firstDate = new Date(year, month - 1, 1);
            var firstDow = firstDate.getDay();
            var daysInMonth = new Date(year, month, 0).getDate();
            var monthNames = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];
            document.getElementById('paged-title').textContent = monthNames[month - 1] + ' ' + year;
            var prev = document.getElementById('paged-prev');
            var next = document.getElementById('paged-next');
            prev.disabled = cur === 0;
            prev.style.opacity = cur === 0 ? '0.3' : '1';
            next.disabled = cur === months.length - 1;
            next.style.opacity = cur === months.length - 1 ? '0.3' : '1';
            var dotsEl = document.getElementById('paged-dots');
            dotsEl.innerHTML = '';
            months.forEach(function(_, i) {
              var dot = document.createElement('span');
              dot.className = 'paged-dot' + (i === cur ? ' paged-dot-active' : '');
              dot.onclick = (function(idx) {
                return function() {
                  cur = idx;
                  sessionStorage.setItem('ojt-paged-cur', cur);
                  render();
                };
              })(i);
              dotsEl.appendChild(dot);
            });
            var html = '<div class="cal-month-wrap"><div class="cal-grid">';
            ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'].forEach(function(d) {
              html += '<div class="cal-day-header">' + d + '</div>';
            });
            for (var e = 0; e < firstDow; e++) html += '<div class="cal-cell cal-empty"></div>';
            for (var d = 1; d <= daysInMonth; d++) {
              var ds = ym + '-' + (d < 10 ? '0' : '') + d;
              var log = logMap[ds] || null;
              var ir = ds >= startDate && ds <= endDate;
              var isTd = ds === today;
              var dow = new Date(ds + 'T00:00:00').getDay();
              var isWE = dow === 0 || dow === 6;
              var cls = 'cal-cell';
              if (log) {
                var hrs = parseFloat(log.hours);
                var tIn = log.time_in || '',
                  tOut = log.time_out || '';
                if (tIn && !tOut && hrs <= 0) cls += ' cal-cell-pending';
                else if (hrs === 0) cls += ' cal-cell-absent';
                else if (hrs < 6) cls += ' cal-cell-partial';
                else cls += ' cal-cell-full';
              }
              if (isTd) cls += ' cal-today';
              if (!ir) cls += ' cal-out-range';
              if (isWE) cls += ' cal-weekend';
              var dayNumSpan = isTd ?
                '<span class="cal-day-num" style="background:var(--accent);color:var(--on-accent);border-radius:50%;width:22px;height:22px;display:flex;align-items:center;justify-content:center;font-size:0.75rem;">' + d + '</span>' :
                '<span class="cal-day-num">' + d + '</span>';
              var hoursSpan = log ? '<span class="cal-hours-label">' + friendlyHrs(parseFloat(log.hours)) + '</span>' : '';
              var inner = '<div class="cal-mobile-top">' + dayNumSpan + '</div>' + hoursSpan;
              if (log) {
                var timeIn = log.time_in || '',
                  timeOut = log.time_out || '';
                if (timeIn && !timeOut && parseFloat(log.hours) <= 0) {
                  inner += '<span class="cal-tio-badge cal-tio-pending" title="Time In set - Time Out needed">⏰ ' + fmtTime(timeIn) + '</span>';
                } else if (timeIn || timeOut) {
                  inner += '<span class="cal-tio-row">' +
                    '<span class="cal-tio-in">' + (timeIn ? fmtTime(timeIn) : '-') + '</span>' +
                    '<span class="cal-tio-out">' + (timeOut ? fmtTime(timeOut) : '-') + '</span>' +
                    '</span>';
                }
                if (log.remarks) inner += '<span class="cal-remarks-hint" title="' + log.remarks.replace(/"/g, '&quot;') + '">' + ((timeIn || timeOut) ? '…' : log.remarks) + '</span>';
                inner += '<a href="edit-log.php?id=' + log.id + '&ret=' + Math.round(window.scrollY) + '" class="cal-action-edit" onclick="event.stopPropagation()">edit</a><div class="cal-cell-actions"><label class="cal-action-check" onclick="event.stopPropagation()" title="Select"><input type="checkbox" class="row-check" data-id="' + log.id + '" data-date="' + ds + '" onchange="updateSelectionBar()"></label></div>';
              } else if (ir) {
                inner += '<span class="cal-add-hint">+ log</span>';
                inner += '<div class="cal-cell-actions"><label class="cal-action-check" onclick="event.stopPropagation()" title="Select"><input type="checkbox" class="row-check" data-id="" data-date="' + ds + '" data-empty="1" onchange="updateSelectionBar()"></label></div>';
              }
              var onclick = ir ? 'onclick="handleCellClick(event, this)"' : '';
              html += '<div class="' + cls + '" id="day-' + ds + '" data-date="' + ds + '" data-log-id="' + (log ? log.id : '') + '" data-hours="' + (log ? friendlyHrs(parseFloat(log.hours)) : '') + '" data-remarks="' + (log ? (log.remarks || '').replace(/"/g, '&quot;') : '') + '" data-time-in="' + (log ? (log.time_in || '') : '') + '" data-time-out="' + (log ? (log.time_out || '') : '') + '" data-has-log="' + (log ? '1' : '0') + '" data-in-range="' + (ir ? '1' : '0') + '" ' + onclick + '>' + inner + '</div>';
            }
            html += '</div></div>';
            document.getElementById('paged-cal-container').innerHTML = html;
            // Restore checked state for dates selected on other months
            document.querySelectorAll('.row-check').forEach(function(cb) {
              if (selectedDates[cb.dataset.date]) cb.checked = true;
            });
            // Sync selectedDates with the now-restored DOM so pagedGetSelectedCount
            // is accurate for this month's selections immediately (before any new click)
            document.querySelectorAll('.row-check').forEach(function(cb) {
              if (cb.checked) {
                selectedDates[cb.dataset.date] = {
                  id: cb.dataset.id || '',
                  empty: cb.dataset.empty || ''
                };
              } else {
                delete selectedDates[cb.dataset.date];
              }
            });
            // Re-apply type-lock so opposite-type cells are disabled on the new month
            var selBar = document.getElementById('sel-bar');
            var activeType = selBar ? (selBar.dataset.selType || '') : '';
            if (activeType) {
              document.querySelectorAll('.row-check').forEach(function(cb) {
                var isOpposite = activeType === 'logged' ? cb.dataset.empty === '1' :
                  activeType === 'empty' ? !cb.dataset.empty :
                  false;
                var cell = cb.closest('.cal-cell');
                if (isOpposite) {
                  cb.disabled = true;
                  if (cell) cell.classList.add('sel-locked');
                }
              });
            }
            updateSelectionBar();
            attachLongPress();
          }
          window.pagedPrev = function() {
            if (cur > 0) {
              cur--;
              sessionStorage.setItem('ojt-paged-cur', cur);
              render();
            }
          };
          window.pagedNext = function() {
            if (cur < months.length - 1) {
              cur++;
              sessionStorage.setItem('ojt-paged-cur', cur);
              render();
            }
          };
          window.pagedGetSelectedCount = function() {
            return Object.keys(selectedDates).length;
          };
          window.pagedGetSelectedDates = function() {
            return selectedDates;
          };
          window.pagedResetSelection = function() {
            selectedDates = {};
          };
          document.addEventListener('DOMContentLoaded', function() {
            render();
            var startX = null;
            document.getElementById('paged-cal-container').addEventListener('touchstart', function(e) {
              startX = e.touches[0].clientX;
            }, {
              passive: true
            });
            document.getElementById('paged-cal-container').addEventListener('touchend', function(e) {
              if (startX === null) return;
              var dx = e.changedTouches[0].clientX - startX;
              if (Math.abs(dx) > 50) {
                dx < 0 ? pagedNext() : pagedPrev();
              }
              startX = null;
            }, {
              passive: true
            });
          });
        })();
      </script>

    <?php else: ?>
      <!-- ════════ SCROLL VIEW (default) ════════ -->
      <?php foreach ($months as $month_dt): ?>
        <?php
        $month_label = $month_dt->format('F Y');
        $month_key   = $month_dt->format('Y-m');
        $first_dow = intval($month_dt->format('N')) % 7;
        $days_in_month = intval($month_dt->format('t'));
        ?>
        <div class="cal-month-wrap">
          <div class="cal-month-title"><?= $month_label ?></div>
          <div class="cal-grid">
            <?php foreach (['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'] as $dh): ?>
              <div class="cal-day-header"><?= $dh ?></div>
            <?php endforeach; ?>
            <?php for ($e = 0; $e < $first_dow; $e++): ?>
              <div class="cal-cell cal-empty"></div>
            <?php endfor; ?>
            <?php for ($d = 1; $d <= $days_in_month; $d++): ?>
              <?php
              $date_str  = $month_dt->format('Y-m') . '-' . str_pad($d, 2, '0', STR_PAD_LEFT);
              $log       = $log_map[$date_str] ?? null;
              $is_today  = ($date_str === date('Y-m-d'));
              $in_range  = ($date_str >= $start_date && $date_str <= $end_date);
              $dow       = intval((new DateTime($date_str))->format('N'));
              $is_weekend = ($dow === 6 || $dow === 7);
              if ($log) {
                if (!empty($log['time_in']) && empty($log['time_out']) && floatval($log['hours']) <= 0) {
                  $cell_class = 'cal-cell-pending';
                } elseif (floatval($log['hours']) === 0.0) {
                  $cell_class = 'cal-cell-absent';
                } elseif (floatval($log['hours']) < 6) {
                  $cell_class = 'cal-cell-partial';
                } else {
                  $cell_class = 'cal-cell-full';
                }
              } else {
                $cell_class = '';
              }
              ?>
              <div class="cal-cell <?= $cell_class ?> <?= $is_today ? 'cal-today' : '' ?> <?= (!$in_range) ? 'cal-out-range' : '' ?> <?= $is_weekend ? 'cal-weekend' : '' ?>"
                id="day-<?= $date_str ?>"
                data-date="<?= $date_str ?>"
                data-log-id="<?= $log ? $log['id'] : '' ?>"
                data-hours="<?= $log ? htmlspecialchars(friendlyHours($log['hours'])) : '' ?>"
                data-remarks="<?= $log ? htmlspecialchars($log['remarks'] ?: '') : '' ?>"
                data-time-in="<?= $log ? htmlspecialchars($log['time_in'] ?? '') : '' ?>"
                data-time-out="<?= $log ? htmlspecialchars($log['time_out'] ?? '') : '' ?>"
                data-has-log="<?= $log ? '1' : '0' ?>"
                data-in-range="<?= $in_range ? '1' : '0' ?>"
                <?= $in_range ? 'onclick="handleCellClick(event, this)"' : '' ?>>
                <div class="cal-mobile-top">
                  <span class="cal-day-num"><?= $d ?></span>
                </div>
                <?php if ($log): ?>
                  <span class="cal-hours-label"><?= friendlyHours($log['hours']) ?></span>
                <?php endif; ?>
                <?php if ($log): ?>
                  <?php if (!empty($log['time_in']) && empty($log['time_out']) && floatval($log['hours']) <= 0): ?>
                    <span class="cal-tio-badge cal-tio-pending" title="Time In set - Time Out needed"><?= htmlspecialchars($log['time_in']) ?></span>
                  <?php elseif (!empty($log['time_in']) || !empty($log['time_out'])): ?>
                    <span class="cal-tio-row">
                      <span class="cal-tio-in" data-raw="<?= htmlspecialchars($log['time_in'] ?: '') ?>"><?= htmlspecialchars($log['time_in'] ?: '-') ?></span>
                      <span class="cal-tio-out" data-raw="<?= htmlspecialchars($log['time_out'] ?: '') ?>"><?= htmlspecialchars($log['time_out'] ?: '-') ?></span>
                    </span>
                  <?php endif; ?>
                  <?php if ($log['remarks'] && (!empty($log['time_in']) || !empty($log['time_out']))): ?>
                    <span class="cal-remarks-hint" title="<?= htmlspecialchars($log['remarks']) ?>">…</span>
                  <?php elseif ($log['remarks']): ?>
                    <span class="cal-remarks-hint" title="<?= htmlspecialchars($log['remarks']) ?>"><?= htmlspecialchars($log['remarks']) ?></span>
                  <?php endif; ?>
                  <a href="edit-log.php?id=<?= $log['id'] ?>" class="cal-action-edit" onclick="event.stopPropagation()">edit</a>
                  <div class="cal-cell-actions">
                    <label class="cal-action-check" onclick="event.stopPropagation()" title="Select">
                      <input type="checkbox" class="row-check" data-id="<?= $log['id'] ?>" data-date="<?= $date_str ?>" onchange="updateSelectionBar()">
                    </label>
                  </div>
                <?php elseif ($in_range): ?>
                  <span class="cal-add-hint">+ log</span>
                  <div class="cal-cell-actions">
                    <label class="cal-action-check" onclick="event.stopPropagation()" title="Select">
                      <input type="checkbox" class="row-check" data-id="" data-date="<?= $date_str ?>" data-empty="1" onchange="updateSelectionBar()">
                    </label>
                  </div>
                <?php endif; ?>
              </div>
            <?php endfor; ?>
          </div>
        </div>
      <?php endforeach; ?>
    <?php endif; ?>

  </div>

  <footer style="text-align: center; padding: 20px 0; font-size: 0.50rem; color: var(--text-light); border-top: 1px solid var(--border); margin-top: 10px;">
    <span>
      © 2026 <a href="https://erinegeorge.page.gd/">Erine George</a><br>
      <span style="opacity: 0.8;">Developed by <a href="https://erinegeorge.page.gd/">Erine George</a></span><br>
      <span style="opacity: 0.75;">with the assistance of AI-based coding and design tools.</span>
    </span>
  </footer>

  <style>
    .stat-hm small {
      font-size: 1rem;
      font-weight: 400;
      color: var(--text-light);
    }

    .stat-hm span {
      font-size: 2rem;
      font-weight: 600;
      line-height: 1;
    }

    .cal-nav {
      display: flex;
      align-items: flex-start;
      justify-content: space-between;
      gap: 16px;
      flex-wrap: wrap;
      margin: 28px 0 12px;
    }

    .cal-nav-left {
      display: flex;
      flex-direction: column;
      gap: 2px;
    }

    button.view-toggle-btn {
      background: none;
      border: none;
      padding: 0;
      cursor: pointer;
      font: inherit;
    }

    /* ── Date filter fields ───────────────────────────────── */
    .filter-field {
      display: flex;
      flex-direction: column;
      gap: 3px;
    }

    .filter-label {
      font-size: 0.62rem;
      letter-spacing: 0.1em;
      text-transform: uppercase;
      color: var(--text-light);
      font-weight: 500;
    }

    .filter-date-input {
      padding: 6px 10px;
      font-size: 16px;
      border: 1px solid var(--border2);
      border-radius: 8px;
      background: var(--surface);
      color: var(--text);
      font-family: var(--font-body);
      max-width: 148px;
      box-sizing: border-box;
    }

    /* ── Legend + tip row ─────────────────────────────────── */
    .cal-legend-wrap {
      display: flex;
      align-items: center;
      justify-content: space-between;
      gap: 10px;
      flex-wrap: wrap;
      margin-bottom: 10px;
    }

    .cal-legend {
      display: flex;
      gap: 10px;
      flex-wrap: wrap;
      font-size: 0.72rem;
      color: var(--text-muted);
      flex: 1;
      min-width: 0;
    }

    .legend-item {
      display: flex;
      align-items: center;
      gap: 5px;
      white-space: nowrap;
    }

    .legend-dot {
      width: 12px;
      height: 12px;
      border-radius: 3px;
      flex-shrink: 0;
    }

    /* ── Collapsible tip toggle button ────────────────────── */
    .absent-tip-toggle {
      display: inline-flex;
      align-items: center;
      gap: 5px;
      font-size: 0.72rem;
      font-weight: 600;
      color: var(--accent-dk);
      background: var(--accent-lt);
      border: 1px solid color-mix(in srgb, var(--accent) 25%, transparent);
      border-radius: 99px;
      padding: 4px 10px 4px 8px;
      cursor: pointer;
      white-space: nowrap;
      flex-shrink: 0;
      transition: background 0.15s;
      box-shadow: none;
      font-family: var(--font-body);
    }

    .absent-tip-toggle:hover {
      background: color-mix(in srgb, var(--accent) 18%, var(--surface));
      transform: none;
      box-shadow: none;
    }

    .absent-tip-toggle[aria-expanded="true"] .absent-tip-chevron {
      transform: rotate(90deg);
    }

    .absent-tip-chevron {
      transition: transform 0.22s ease;
      flex-shrink: 0;
    }

    /* ── Tip body ─────────────────────────────────────────── */
    .absent-tip {
      font-size: 0.75rem;
      color: var(--text-muted);
      background: var(--accent-lt);
      border: 1px solid color-mix(in srgb, var(--accent) 20%, transparent);
      border-left: 3px solid var(--accent);
      border-radius: 10px;
      padding: 12px 14px;
      margin-bottom: 16px;
      line-height: 1.55;
      display: flex;
      flex-direction: column;
      gap: 8px;
    }

    .absent-tip-row {
      display: flex;
      align-items: flex-start;
      gap: 8px;
    }

    .absent-tip-icon {
      font-size: 0.9rem;
      flex-shrink: 0;
      margin-top: 1px;
    }

    .cal-month-wrap {
      background: var(--surface);
      border: 1px solid var(--border);
      border-radius: var(--radius-lg);
      overflow: hidden;
      margin-bottom: 20px;
      box-shadow: var(--shadow-sm);
      animation: fadeUp 0.35s ease both;
    }

    .cal-month-title {
      padding: 14px 20px;
      font-family: var(--font-head);
      font-size: 1.05rem;
      color: var(--text);
      border-bottom: 1px solid var(--border);
      background: var(--surface2);
    }

    .cal-grid {
      display: grid;
      grid-template-columns: repeat(7, 1fr);
      gap: 1px;
      background: var(--border);
    }

    .cal-day-header {
      background: var(--surface2);
      text-align: center;
      padding: 8px 4px;
      font-size: 0.68rem;
      letter-spacing: 0.08em;
      text-transform: uppercase;
      color: var(--text-light);
      font-weight: 500;
    }

    .cal-cell {
      background: var(--surface);
      min-height: 80px;
      padding: 8px;
      display: flex;
      flex-direction: column;
      gap: 3px;
      position: relative;
      cursor: default;
      transition: background 0.15s;
      overflow: hidden;
      min-width: 0;
      -webkit-user-select: none;
      user-select: none;
      -webkit-touch-callout: none;
    }

    .cal-cell:not(.cal-empty):not(.cal-out-range) {
      cursor: pointer;
    }

    @media (hover: hover) and (pointer: fine) {
      .cal-cell:not(.cal-empty):not(.cal-out-range):not(.selected):hover {
        filter: brightness(0.97);
        outline: 1px dashed var(--accent);
        outline-offset: -2px;
      }
    }

    .cal-empty {
      background: var(--bg);
    }

    .cal-out-range {
      opacity: 0.35;
    }

    .cal-weekend .cal-day-num {
      color: var(--text-light);
    }

    .cal-today .cal-day-num {
      background: var(--accent);
      color: var(--on-accent);
      border-radius: 50%;
      width: 22px;
      height: 22px;
      display: flex;
      align-items: center;
      justify-content: center;
      font-size: 0.75rem;
    }

    .cal-cell-absent {
      background: var(--cal-absent);
    }

    .cal-cell-pending {
      background: #fff7ed;
      border-left: 3px solid #f59e0b !important;
      overflow: visible;
      min-width: unset;
    }

    /* Hide misleading 0h on pending cells */
    .cal-cell-pending .cal-hours-label {
      display: none;
    }

    /* Pulsing dot before the time-in badge */
    .cal-cell-pending .cal-tio-badge {
      display: inline-flex;
      align-items: center;
      gap: 5px;
    }

    .cal-cell-pending .cal-tio-badge::before {
      content: '';
      display: inline-block;
      width: 7px;
      height: 7px;
      border-radius: 50%;
      background: #f59e0b;
      flex-shrink: 0;
      animation: coPulse 1.8s ease-in-out infinite;
    }

    .cal-cell-partial {
      background: var(--cal-partial);
    }

    .cal-cell-full {
      background: var(--cal-full);
    }

    /* Selected for delete */
    .cal-cell.selected {
      outline: 2px solid var(--accent);
      outline-offset: -2px;
      background: var(--cal-selected) !important;
    }

    .cal-day-num {
      font-size: 0.78rem;
      font-weight: 500;
      color: var(--text-muted);
      line-height: 1;
    }

    .cal-hours-label {
      font-family: var(--font-head);
      font-size: 1rem;
      color: var(--text);
      line-height: 1;
    }

    .cal-remarks-hint {
      font-size: 0.65rem;
      color: var(--text-muted);
      line-height: 1.3;
      overflow: hidden;
      white-space: nowrap;
      text-overflow: ellipsis;
      max-width: 100%;
    }

    .cal-tio-badge {
      font-size: 0.58rem;
      font-weight: 700;
      border-radius: 4px;
      padding: 1px 4px;
      line-height: 1.4;
      display: inline-block;
      margin-top: 1px;
      white-space: nowrap;
      overflow: hidden;
      text-overflow: clip;
      max-width: 100%;
    }

    .cal-tio-pending {
      background: rgba(251, 191, 36, 0.18);
      color: #b45309;
      border: 1px solid rgba(251, 191, 36, 0.5);
    }

    .cal-tio-done {
      background: rgba(74, 222, 128, 0.12);
      color: #166534;
      border: 1px solid rgba(74, 222, 128, 0.3);
    }

    [data-theme="dark"] .cal-tio-done {
      color: #4ade80;
    }

    [data-theme="dark"] .cal-tio-pending {
      color: #fbbf24;
    }

    .cal-add-hint {
      font-size: 0.68rem;
      color: var(--text-light);
      margin-top: auto;
    }

    /* absent-tip styles now defined above with .cal-legend-wrap */

    .cal-cell-actions {
      display: none;
      position: absolute;
      top: 6px;
      right: 6px;
      gap: 4px;
      align-items: center;
    }

    .cal-cell:hover .cal-cell-actions,
    .cal-cell.selected .cal-cell-actions {
      display: flex;
    }

    .cal-action-edit {
      display: none;
      position: absolute;
      bottom: 6px;
      right: 6px;
      font-size: 0.65rem;
      padding: 2px 6px;
      background: var(--surface);
      border: 1px solid var(--border2);
      border-radius: 4px;
      color: var(--text-muted);
      text-decoration: none;
      transition: all 0.15s;
    }

    .cal-cell:hover .cal-action-edit,
    .cal-cell.selected .cal-action-edit {
      display: block;
    }

    .cal-action-edit:hover {
      color: var(--accent);
      border-color: var(--accent);
      background: var(--accent-lt);
    }

    .cal-action-check input {
      cursor: pointer;
      width: 14px;
      height: 14px;
      accent-color: var(--warn-dk);
    }

    /* Mobile: compressed calendar layout */
    @media (max-width: 520px) {
      .cal-cell {
        min-height: 72px;
        max-height: 72px;
        padding: 5px 5px 5px;
        gap: 2px;
        overflow: hidden;
      }

      .cal-mobile-top {
        display: flex;
        flex-direction: row;
        align-items: flex-start;
        justify-content: space-between;
        width: 100%;
        min-width: 0;
        gap: 2px;
      }

      .cal-day-num {
        font-size: 0.7rem;
        line-height: 1;
        flex-shrink: 0;
      }

      .cal-hours-label {
        font-size: 0.6rem;
        line-height: 1.2;
        font-weight: 600;
        position: static;
        white-space: nowrap;
        flex-shrink: 0;
      }

      /* Row 2: tio times below top row */
      .cal-tio-row {
        display: flex;
        width: 100%;
        min-width: 0;
      }

      .cal-tio-in,
      .cal-tio-out {
        font-size: 0.45rem;
        line-height: 1.25;
      }

      /* Row 3: remarks sits below, full width */
      .cal-remarks-hint {
        display: block;
        overflow: hidden;
        white-space: normal;
        font-size: 0.58rem;
        opacity: 0.72;
        max-width: 100%;
        line-height: 1.25;
        word-break: break-word;
        padding-right: 0;
      }

      /* Hide edit link on mobile */
      .cal-action-edit {
        display: none !important;
      }

      /* Hide checkbox on mobile - press & hold handles multi-select entry */
      .cal-cell-actions {
        display: none !important;
      }

      /* Show checkbox only when cell is already selected (so user can deselect) */
      .cal-cell.selected .cal-cell-actions {
        display: flex !important;
        top: auto;
        bottom: -7px;
        right: 4px;
        left: auto;
        gap: 0;
      }

      /* When selected, dim the top row content slightly */
      .cal-cell.selected .cal-day-num,
      .cal-cell.selected .cal-hours-label {
        opacity: 0.4;
      }

      .cal-nav {
        flex-direction: column;
        gap: 10px;
      }

      .filter-date-input {
        max-width: 100%;
        width: 100%;
      }

      .filter-field {
        flex: 1;
        min-width: 0;
      }

      #filter-form {
        width: 100%;
        flex-wrap: nowrap;
        gap: 8px;
      }

      .cal-legend {
        gap: 8px;
        font-size: 0.5rem;
      }

      .cal-legend-wrap {
        flex-direction: column;
        align-items: flex-start;
        gap: 8px;
      }

      .absent-tip-toggle {
        align-self: flex-start;
      }
    }

    /* Prevent text selection in modal */
    #day-modal-box {
      user-select: none;
      /* Standard */
      -webkit-user-select: none;
      /* iOS/Safari */
      -moz-user-select: none;
      /* Firefox (less common on mobile) */
      -ms-user-select: none;
      /* IE/Edge */
    }

    /* Optionally, apply to specific text elements inside for finer control */
    #day-modal-box .dm-date,
    #day-modal-box .dm-hours,
    #day-modal-box .dm-remarks {
      user-select: none;
      -webkit-user-select: none;
    }
  </style>

  <script>
    // ── Absent tip toggle ──
    function toggleAbsentTip() {
      var btn = document.getElementById('absent-tip-btn');
      var body = document.getElementById('absent-tip-body');
      var open = btn.getAttribute('aria-expanded') === 'true';
      btn.setAttribute('aria-expanded', String(!open));
      body.style.display = open ? 'none' : 'flex';
    }

    // ── Multi-action selection bar ──
    const deleteSelections = document.getElementById('delete-selections');
    const bulkEditSelections = document.getElementById('bulk-edit-selections');
    // selBar resolved lazily - the #sel-bar element is rendered later in the DOM
    function getSelBar() {
      return document.getElementById('sel-bar');
    }

    function updateSelectionBar() {
      const allChecked = Array.from(document.querySelectorAll('.row-check:checked'));
      const loggedChecked = allChecked.filter(c => !c.dataset.empty);
      const emptyChecked = allChecked.filter(c => c.dataset.empty === '1');

      // Enforce type lock: if both types somehow got checked, uncheck the last type added
      // We track active type via data attribute on the bar
      const bar = getSelBar();
      let activeType = bar.dataset.selType || ''; // 'logged' | 'empty' | ''

      if (loggedChecked.length > 0 && emptyChecked.length > 0) {
        // Conflict - uncheck whichever isn't the active type
        if (activeType === 'empty') {
          loggedChecked.forEach(c => {
            c.checked = false;
          });
        } else {
          emptyChecked.forEach(c => {
            c.checked = false;
          });
        }
      }

      // Re-read after conflict resolution
      const checked = Array.from(document.querySelectorAll('.row-check:checked'));
      const logged = checked.filter(c => !c.dataset.empty);
      const empty = checked.filter(c => c.dataset.empty === '1');
      const count = checked.length;

      // Always sync the paged selectedDates map from the current DOM state so
      // pagedGetSelectedCount() is immediately accurate after every checkbox change.
      if (typeof window.pagedGetSelectedDates === 'function') {
        const selDates = window.pagedGetSelectedDates();
        // Remove entries that belong to the currently rendered month but are now unchecked
        document.querySelectorAll('.row-check').forEach(function(cb) {
          if (cb.checked) {
            selDates[cb.dataset.date] = {
              id: cb.dataset.id || '',
              empty: cb.dataset.empty || ''
            };
          } else {
            delete selDates[cb.dataset.date];
          }
        });
      }

      // Determine and store active type
      // In paged view, off-screen months have no DOM checkboxes, so fall back to
      // the persisted selType on the bar when the current DOM slice is empty.
      if (count === 0) {
        // Only clear type if there are truly no selections anywhere (including off-screen)
        const pagedCountForType = typeof window.pagedGetSelectedCount === 'function' ?
          window.pagedGetSelectedCount() : 0;
        if (pagedCountForType === 0) {
          activeType = '';
        }
        // else: keep existing activeType from bar.dataset.selType - set at top of function
      } else if (logged.length > 0) {
        activeType = 'logged';
      } else {
        activeType = 'empty';
      }
      bar.dataset.selType = activeType;

      // Dim/disable the opposite type's checkboxes
      document.querySelectorAll('.row-check').forEach(cb => {
        const isOpposite = activeType === 'logged' ? cb.dataset.empty === '1' :
          activeType === 'empty' ? !cb.dataset.empty :
          false;
        const cell = cb.closest('.cal-cell');
        if (isOpposite) {
          cb.disabled = true;
          if (cell) cell.classList.add('sel-locked');
        } else {
          cb.disabled = false;
          if (cell) cell.classList.remove('sel-locked');
        }
      });

      // Sync delete/bulk-edit forms - include off-screen paged selections too
      const allSelectedDates = typeof window.pagedGetSelectedDates === 'function' ?
        window.pagedGetSelectedDates() : {};
      deleteSelections.innerHTML = '';
      bulkEditSelections.innerHTML = '';
      // First: DOM-visible checked boxes
      logged.forEach(c => {
        const inp = document.createElement('input');
        inp.type = 'hidden';
        inp.name = 'delete_ids[]';
        inp.value = c.dataset.id;
        deleteSelections.appendChild(inp);
        const inp2 = document.createElement('input');
        inp2.type = 'hidden';
        inp2.name = 'edit_ids[]';
        inp2.value = c.dataset.id;
        bulkEditSelections.appendChild(inp2);
      });
      empty.forEach(c => {
        const inp = document.createElement('input');
        inp.type = 'hidden';
        inp.name = 'insert_dates[]';
        inp.value = c.dataset.date;
        bulkEditSelections.appendChild(inp);
      });
      // Then: off-screen paged selections not currently in DOM
      const domDates = new Set(checked.map(c => c.dataset.date));
      Object.entries(allSelectedDates).forEach(function([date, info]) {
        if (domDates.has(date)) return; // already handled above
        if (info.empty) {
          const inp = document.createElement('input');
          inp.type = 'hidden';
          inp.name = 'insert_dates[]';
          inp.value = date;
          bulkEditSelections.appendChild(inp);
        } else if (info.id) {
          const inp = document.createElement('input');
          inp.type = 'hidden';
          inp.name = 'delete_ids[]';
          inp.value = info.id;
          deleteSelections.appendChild(inp);
          const inp2 = document.createElement('input');
          inp2.type = 'hidden';
          inp2.name = 'edit_ids[]';
          inp2.value = info.id;
          bulkEditSelections.appendChild(inp2);
        }
      });

      // Highlight selected cells
      document.querySelectorAll('.cal-cell').forEach(cell => {
        const cb = cell.querySelector('.row-check');
        if (cb) cell.classList.toggle('selected', cb.checked);
      });

      // Use the paged map as single source of truth - it's kept in sync above
      const pagedTotal = typeof window.pagedGetSelectedCount === 'function' ?
        window.pagedGetSelectedCount() : count;
      const displayCount = pagedTotal;

      if (displayCount === 0) {
        getSelBar().classList.remove('sel-bar-visible');
        hideSelReminder();
        return;
      }

      const wasVisible = getSelBar().classList.contains('sel-bar-visible');
      getSelBar().classList.add('sel-bar-visible');
      if (!wasVisible) showSelReminder();
      const typeLabel = activeType === 'empty' ? 'empty day' : 'log';
      const typePlural = displayCount > 1 ? (activeType === 'empty' ? 'empty days' : 'logs') : typeLabel;
      document.getElementById('sel-bar-count').textContent = displayCount + ' ' + typePlural + ' selected';

      document.getElementById('sel-bar-edit').style.display = 'flex';
      // Delete only for logged entries
      document.getElementById('sel-bar-delete').style.display = activeType === 'logged' ? 'flex' : 'none';
    }

    function goLog(date) {
      var y = Math.round(window.scrollY);
      sessionStorage.setItem('ojt-scroll', y);
      window.location.href = 'log-hours.php?prefill=' + date + '&ret=' + y;
    }

    function submitDelete() {
      const domCount = document.querySelectorAll('.row-check:checked').length;
      const pagedCount = typeof window.pagedGetSelectedCount === 'function' ? window.pagedGetSelectedCount() : 0;
      const count = Math.max(domCount, pagedCount);
      if (count === 0) return;
      if (confirm('Delete ' + count + ' selected log' + (count > 1 ? 's' : '') + '? This cannot be undone.')) {
        sessionStorage.setItem('ojt-scroll', window.scrollY);
        document.getElementById('delete-form').submit();
      }
    }

    function clearSelection() {
      document.querySelectorAll('.row-check:checked').forEach(cb => {
        cb.checked = false;
        cb.disabled = false;
      });
      document.querySelectorAll('.cal-cell.sel-locked').forEach(cell => cell.classList.remove('sel-locked'));
      getSelBar().dataset.selType = '';
      if (typeof window.pagedResetSelection === 'function') window.pagedResetSelection();
      updateSelectionBar();
    }

    var _selReminderTimer = null;

    function showSelReminder() {
      var el = document.getElementById('sel-reminder');
      if (!el) return;
      clearTimeout(_selReminderTimer);
      // Show the mobile sub-line only on touch devices
      var subEl = document.getElementById('sel-reminder-sub');
      if (subEl) {
        subEl.style.display = ('ontouchstart' in window || navigator.maxTouchPoints > 0) ? 'flex' : 'none';
      }
      el.classList.add('sel-reminder-visible');
    }

    function hideSelReminder() {
      var el = document.getElementById('sel-reminder');
      if (el) el.classList.remove('sel-reminder-visible');
      clearTimeout(_selReminderTimer);
    }

    function openBulkEditModal() {
      const checked = Array.from(document.querySelectorAll('.row-check:checked'));
      const activeType = getSelBar().dataset.selType || '';

      // Collect all selected dates including off-screen paged months
      const allSelectedDates = typeof window.pagedGetSelectedDates === 'function' ?
        window.pagedGetSelectedDates() : {};
      const domDates = new Set(checked.map(c => c.dataset.date));
      // Merge: DOM-visible + off-screen
      const allDates = checked.map(c => c.dataset.date).filter(Boolean);
      Object.keys(allSelectedDates).forEach(function(date) {
        if (!domDates.has(date)) allDates.push(date);
      });
      const count = allDates.length;
      if (count === 0) return;

      let countLabel = count + (activeType === 'empty' ? ' empty day' : ' log') + (count > 1 ? 's' : '');
      let breakdown = activeType === 'empty' ?
        count + ' new log entr' + (count > 1 ? 'ies' : 'y') + ' will be created' :
        count + ' existing log' + (count > 1 ? 's' : '') + ' will be updated';

      document.getElementById('bem-count').textContent = countLabel;
      document.getElementById('bem-breakdown').textContent = breakdown;

      const dates = allDates.filter(Boolean).sort();

      const monthNames = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];

      function fmtDate(ds) {
        const parts = ds.split('-');
        return monthNames[parseInt(parts[1]) - 1] + ' ' + parseInt(parts[2]) + ', ' + parts[0];
      }

      let datePreview = dates.slice(0, 4).map(fmtDate).join(' · ');
      if (dates.length > 4) datePreview += ' +' + (dates.length - 4) + ' more';
      document.getElementById('bem-dates').textContent = datePreview;
      document.getElementById('bem-dates').textContent = datePreview;

      // Reset fields
      document.getElementById('bem-hours').value = '';
      document.getElementById('bem-minutes').value = '';
      document.getElementById('bem-remarks').value = '';
      document.getElementById('bem-apply-hours').checked = false;
      document.getElementById('bem-apply-remarks').checked = false;
      updateBemFieldState();

      const modal = document.getElementById('bulk-edit-modal');
      const box = document.getElementById('bulk-edit-box');
      modal.style.display = 'block';
      setTimeout(() => box.classList.add('open'), 20);
      document.getElementById('bem-hours').focus();
    }

    function closeBulkEditModal(e) {
      if (e && e.target !== document.getElementById('bulk-edit-modal')) return;
      _closeBulkEditModal();
    }

    function _closeBulkEditModal() {
      const box = document.getElementById('bulk-edit-box');
      box.classList.remove('open');
      setTimeout(() => {
        document.getElementById('bulk-edit-modal').style.display = 'none';
      }, 300);
    }

    function updateBemFieldState() {
      const applyHours = document.getElementById('bem-apply-hours').checked;
      const applyRemarks = document.getElementById('bem-apply-remarks').checked;

      document.getElementById('bem-hours-row').style.opacity = applyHours ? '1' : '0.4';
      document.getElementById('bem-hours-row').style.pointerEvents = applyHours ? 'auto' : 'none';
      document.getElementById('bem-hours').disabled = !applyHours;
      document.getElementById('bem-minutes').disabled = !applyHours;

      // Also toggle TIO wrap
      const tioWrap = document.getElementById('bem-tio-wrap');
      if (tioWrap) {
        tioWrap.style.opacity = applyHours ? '1' : '0.4';
        tioWrap.style.pointerEvents = applyHours ? 'auto' : 'none';
      }

      document.getElementById('bem-remarks-row').style.opacity = applyRemarks ? '1' : '0.4';
      document.getElementById('bem-remarks-row').style.pointerEvents = applyRemarks ? 'auto' : 'none';
      document.getElementById('bem-remarks').disabled = !applyRemarks;

      document.getElementById('bem-submit').disabled = !applyHours && !applyRemarks;
    }

    // Bulk-edit TIO calculator - called after clock picker confirms
    window.bemTioCalc = function() {
      var inVal = document.getElementById('bem-tio-in')?.value;
      var outVal = document.getElementById('bem-tio-out')?.value;
      var res = document.getElementById('bem-tio-result');
      if (!inVal || !outVal) {
        if (res) res.textContent = '';
        return;
      }
      var inM = inVal.split(':').map(Number),
        outM = outVal.split(':').map(Number);
      var diff = (outM[0] * 60 + outM[1]) - (inM[0] * 60 + inM[1]);
      if (diff <= 0) {
        if (res) res.textContent = '⚠ invalid';
        return;
      }
      var h = Math.floor(diff / 60),
        m = diff % 60;
      document.getElementById('bem-hours').value = h;
      document.getElementById('bem-minutes').value = m;
      if (res) res.textContent = '= ' + (h > 0 && m > 0 ? h + 'h ' + m + 'm' : h > 0 ? h + 'h' : m + 'm');
      updateBemPreview();
    };
    // Also fire on manual change of those inputs
    document.addEventListener('change', function(e) {
      if (e.target && (e.target.id === 'bem-tio-in' || e.target.id === 'bem-tio-out')) bemTioCalc();
    });

    function submitBulkEdit() {
      const applyHours = document.getElementById('bem-apply-hours').checked;
      const applyRemarks = document.getElementById('bem-apply-remarks').checked;
      if (!applyHours && !applyRemarks) return;

      const count = document.querySelectorAll('.row-check:checked').length;
      const parts = [];
      if (applyHours) {
        const h = parseInt(document.getElementById('bem-hours').value) || 0;
        const m = parseInt(document.getElementById('bem-minutes').value) || 0;
        parts.push('hours → ' + (h > 0 && m > 0 ? h + 'h ' + m + 'm' : h > 0 ? h + 'h' : m + 'm'));
      }
      if (applyRemarks) parts.push('remarks');

      if (!confirm('Apply ' + parts.join(' and ') + ' to ' + count + ' log' + (count > 1 ? 's' : '') + '?')) return;

      // Inject apply-flags as hidden inputs into the bulk edit form
      const form = document.getElementById('bulk-edit-form');
      // Remove any previously injected fields
      form.querySelectorAll('.bem-dynamic').forEach(el => el.remove());

      if (applyHours) {
        const ih = document.createElement('input');
        ih.type = 'hidden';
        ih.name = 'bulk_hours';
        ih.value = document.getElementById('bem-hours').value || '0';
        ih.className = 'bem-dynamic';
        form.appendChild(ih);
        const im = document.createElement('input');
        im.type = 'hidden';
        im.name = 'bulk_minutes';
        im.value = document.getElementById('bem-minutes').value || '0';
        im.className = 'bem-dynamic';
        form.appendChild(im);
      }
      if (applyRemarks) {
        const ir = document.createElement('input');
        ir.type = 'hidden';
        ir.name = 'bulk_remarks';
        ir.value = document.getElementById('bem-remarks').value;
        ir.className = 'bem-dynamic';
        form.appendChild(ir);
        const ia = document.createElement('input');
        ia.type = 'hidden';
        ia.name = 'bulk_remarks_apply';
        ia.value = '1';
        ia.className = 'bem-dynamic';
        form.appendChild(ia);
      }

      sessionStorage.setItem('ojt-scroll', window.scrollY);
      form.submit();
    }

    // ── 12h format helper - defined below as 2-arg version (fmtTime) ──
    // Apply 12h formatting to all cal-tio-badge elements after page loads
    document.addEventListener('DOMContentLoaded', function() {
      document.querySelectorAll('.cal-tio-badge').forEach(function(badge) {
        badge.textContent = badge.textContent.replace(/(\d{1,2}:\d{2})/g, function(m) {
          return fmtTime(m);
        });
        var title = badge.getAttribute('title') || '';
        badge.setAttribute('title', title.replace(/(\d{1,2}:\d{2})/g, function(m) {
          return fmtTime(m);
        }));
      });
      // Format PHP-rendered cal-tio-in / cal-tio-out spans using their data-raw value
      document.querySelectorAll('.cal-tio-in[data-raw], .cal-tio-out[data-raw]').forEach(function(el) {
        var raw = el.dataset.raw;
        el.textContent = raw ? fmtTime(raw) : '-';
      });
    });

    function autoFilter() {
      var s = document.getElementById('filter-start').value;
      var e = document.getElementById('filter-end').value;
      if (s && e) {
        sessionStorage.setItem('ojt-scroll', window.scrollY);
        // Keep export link in sync before navigating
        var exportBtn = document.getElementById('export-btn');
        if (exportBtn) exportBtn.href = 'export.php?start=' + encodeURIComponent(s) + '&end=' + encodeURIComponent(e);
        document.getElementById('filter-form').submit();
      }
    }

    function switchView(view) {
      sessionStorage.setItem('ojt-scroll', Math.round(window.scrollY));
      var params = new URLSearchParams(window.location.search);
      params.set('view', view);
      window.location.href = window.location.pathname + '?' + params.toString();
    }

    // Restore scroll position - hash anchor takes priority over saved scroll
    document.addEventListener('DOMContentLoaded', function() {
      var params = new URLSearchParams(window.location.search);
      var scrollParam = parseInt(params.get('scroll'));
      var saved = sessionStorage.getItem('ojt-scroll');
      sessionStorage.removeItem('ojt-scroll');
      var hash = window.location.hash;

      if (hash) {
        // Hash present - let the hash scroll handler below deal with it.
        // Still clean up the ?scroll param from the URL if present.
        if (scrollParam > 0) {
          params.delete('scroll');
          var cleanUrl = window.location.pathname + (params.toString() ? '?' + params.toString() : '') + hash;
          history.replaceState(null, '', cleanUrl);
        }
      } else if (scrollParam > 0) {
        window.scrollTo({
          top: scrollParam,
          behavior: 'instant'
        });
        params.delete('scroll');
        var newUrl = window.location.pathname + (params.toString() ? '?' + params.toString() : '');
        history.replaceState(null, '', newUrl);
      } else if (saved !== null) {
        window.scrollTo({
          top: parseInt(saved),
          behavior: 'instant'
        });
      }
    });

    // Helper: save scroll + inject ret= into a link href before navigating
    function saveScrollForNav(a) {
      var y = Math.round(window.scrollY);
      sessionStorage.setItem('ojt-scroll', y);
      var href = a.getAttribute('href') || '';
      var base = href.split('#')[0];
      var frag = href.indexOf('#') >= 0 ? '#' + href.split('#')[1] : '';
      var sep = base.indexOf('?') >= 0 ? '&' : '?';
      a.href = base + sep + 'ret=' + y + frag;
    }

    // Attach to all static outbound links on page load
    (function() {
      document.querySelectorAll('a[href]').forEach(function(a) {
        var href = a.getAttribute('href') || '';
        if (href && !href.startsWith('#') && href !== 'index.php' && !href.startsWith('?')) {
          a.addEventListener('click', function() {
            saveScrollForNav(a);
          });
        }
      });
    })();

    // Prevent text selection on touch in modal (via CSS only - no preventDefault so scroll works)
  </script>


  <!-- ── Bulk Edit Modal ── -->
  <div id="bulk-edit-modal" style="display:none; position:fixed; inset:0; z-index:9100; background:rgba(0,0,0,0.5); backdrop-filter:blur(4px);" onclick="closeBulkEditModal(event)">
    <div id="bulk-edit-box">
      <div style="display:flex; justify-content:center; padding:12px 0 0;">
        <div style="width:36px; height:4px; border-radius:99px; background:var(--border2);"></div>
      </div>
      <div style="padding:20px 24px 32px;">
        <!-- Header -->
        <div style="margin-bottom:18px;">
          <div style="font-size:0.68rem; letter-spacing:0.15em; text-transform:uppercase; color:var(--text-light); margin-bottom:4px;">Bulk Edit</div>
          <div style="font-size:1.1rem; font-weight:600; color:var(--text);" id="bem-count">0 days</div>
          <div style="font-size:0.72rem; color:var(--accent-dk); margin-top:3px; font-weight:500;" id="bem-breakdown"></div>
          <div style="font-size:0.75rem; color:var(--text-light); margin-top:2px;" id="bem-dates"></div>
        </div>

        <!-- Hours row -->
        <div class="bem-section">
          <label class="bem-toggle-row">
            <input type="checkbox" id="bem-apply-hours" onchange="updateBemFieldState()">
            <span class="bem-toggle-label">Set hours for all selected</span>
          </label>
          <div id="bem-hours-row" class="bem-field-row" style="opacity:0.4; pointer-events:none;">
            <div class="bem-field-group">
              <label class="bem-sublabel">Hours</label>
              <input type="number" id="bem-hours" min="0" max="12" step="1" placeholder="0" class="bem-input">
            </div>
            <div style="align-self:flex-end; padding-bottom:10px; color:var(--text-light); font-size:1rem;">h</div>
            <div class="bem-field-group">
              <label class="bem-sublabel">Minutes</label>
              <input type="number" id="bem-minutes" min="0" max="59" step="1" placeholder="0" class="bem-input">
            </div>
            <div style="align-self:flex-end; padding-bottom:10px; color:var(--text-light); font-size:1rem;">m</div>
            <div id="bem-time-preview" style="align-self:flex-end; padding-bottom:12px; font-size:0.78rem; color:var(--accent-dk); min-width:48px;"></div>
          </div>
        </div>

        <!-- Remarks row -->
        <div class="bem-section" style="margin-top:16px;">
          <label class="bem-toggle-row">
            <input type="checkbox" id="bem-apply-remarks" onchange="updateBemFieldState()">
            <span class="bem-toggle-label">Set remarks for all selected</span>
          </label>
          <div id="bem-remarks-row" class="bem-field-row" style="opacity:0.4; pointer-events:none; flex-direction:column;">
            <label class="bem-sublabel">Remarks / Notes</label>
            <textarea id="bem-remarks" rows="3" placeholder="Tasks done, notes…" class="bem-textarea"></textarea>
            <div style="font-size:0.7rem; color:var(--text-light); margin-top:4px;">Leave blank to clear existing remarks on selected logs.</div>
          </div>
        </div>

        <!-- Actions -->
        <div style="display:flex; flex-direction:column; gap:10px; margin-top:24px;">
          <button id="bem-submit" onclick="submitBulkEdit()" disabled
            style="padding:14px; border-radius:12px; background:var(--accent); color:var(--on-accent); font-size:0.9rem; font-weight:600; border:none; cursor:pointer; font-family:var(--font-body); opacity:1; transition:opacity 0.15s;">
            Apply Changes
          </button>
          <button onclick="_closeBulkEditModal()"
            style="padding:13px; border-radius:12px; background:var(--surface2); color:var(--text-muted); font-size:0.88rem; border:1px solid var(--border2); cursor:pointer; font-family:var(--font-body);">
            Cancel
          </button>
        </div>
      </div>
    </div>
  </div>

  <style>
    #bulk-edit-box {
      position: absolute;
      bottom: 0;
      left: 0;
      right: 0;
      background: var(--surface);
      border-radius: 24px 24px 0 0;
      max-height: 85vh;
      overflow-y: auto;
      transform: translateY(105%);
      transition: transform 0.35s cubic-bezier(0.16, 1, 0.3, 1);
      will-change: transform;
      box-shadow: 0 -8px 40px rgba(0, 0, 0, 0.25);
    }

    #bulk-edit-box.open {
      transform: translateY(0) !important;
    }

    @media(min-width:600px) {
      #bulk-edit-box {
        bottom: auto;
        left: 50%;
        right: auto;
        top: 50%;
        transform: translate(-50%, -44%);
        border-radius: 20px;
        width: min(440px, 92vw);
        max-height: 80vh;
        opacity: 0;
        transition: transform 0.3s cubic-bezier(0.16, 1, 0.3, 1), opacity 0.25s ease;
      }

      #bulk-edit-box.open {
        transform: translate(-50%, -50%) !important;
        opacity: 1 !important;
      }
    }

    .bem-section {
      background: var(--surface2);
      border: 1px solid var(--border);
      border-radius: 14px;
      padding: 14px 16px;
    }

    .bem-toggle-row {
      display: flex;
      align-items: center;
      gap: 10px;
      cursor: pointer;
    }

    .bem-toggle-row input[type="checkbox"] {
      width: 16px;
      height: 16px;
      accent-color: var(--accent);
      cursor: pointer;
      flex-shrink: 0;
    }

    .bem-toggle-label {
      font-size: 0.85rem;
      font-weight: 600;
      color: var(--text);
    }

    .bem-field-row {
      display: flex;
      align-items: flex-end;
      gap: 10px;
      margin-top: 14px;
      transition: opacity 0.2s;
    }

    .bem-field-group {
      display: flex;
      flex-direction: column;
      gap: 4px;
    }

    .bem-sublabel {
      font-size: 0.68rem;
      letter-spacing: 0.1em;
      text-transform: uppercase;
      color: var(--text-light);
    }

    .bem-input {
      width: 68px;
      padding: 9px 10px;
      font-size: 1rem;
      border: 1px solid var(--border2);
      border-radius: 8px;
      background: var(--surface);
      color: var(--text);
      font-family: var(--font-body);
      text-align: center;
    }

    .bem-input:focus {
      outline: none;
      border-color: var(--accent);
    }

    .bem-textarea {
      width: 100%;
      padding: 9px 12px;
      font-size: 0.88rem;
      border: 1px solid var(--border2);
      border-radius: 8px;
      background: var(--surface);
      color: var(--text);
      font-family: var(--font-body);
      resize: vertical;
      margin-top: 6px;
      box-sizing: border-box;
    }

    .bem-textarea:focus {
      outline: none;
      border-color: var(--accent);
    }

    #bem-submit:disabled {
      opacity: 0.4;
      cursor: not-allowed;
    }

    /* TIO input inside modal */
    .tio-input {
      font-size: 0.92rem;
      font-weight: 600;
      font-family: var(--font-body);
      color: var(--text);
      background: var(--surface);
      border: 1.5px solid var(--border2);
      border-radius: 9px;
      padding: 6px 10px;
      cursor: pointer;
      box-sizing: border-box;
      transition: border-color .2s;
    }

    .tio-input:hover {
      border-color: var(--accent);
    }
  </style>

  <script>
    // Live preview for bulk edit hours
    function updateBemPreview() {
      const h = parseInt(document.getElementById('bem-hours').value) || 0;
      const m = parseInt(document.getElementById('bem-minutes').value) || 0;
      const prev = document.getElementById('bem-time-preview');
      if (!prev) return;
      if (h === 0 && m === 0) {
        prev.textContent = '';
        return;
      }
      prev.textContent = '= ' + (h > 0 && m > 0 ? h + 'h ' + m + 'm' : h > 0 ? h + 'h' : m + 'm');
    }
    document.getElementById('bem-hours').addEventListener('input', updateBemPreview);
    document.getElementById('bem-minutes').addEventListener('input', updateBemPreview);
  </script>

  <!-- ── Selection mode reminder tooltip ── -->
  <div id="sel-reminder">
    <div class="sel-reminder-row sel-reminder-row-main">
      <svg width="13" height="13" viewBox="0 0 13 13" fill="none" style="flex-shrink:0;margin-top:1px;">
        <path d="M2.5 6.5L5.5 9.5L10.5 4" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" />
      </svg>
      <span>Multi-select enabled</span>
    </div>
  </div>

  <!-- ── Multi-action Selection Bar ── -->
  <div id="sel-bar">
    <div id="sel-bar-inner">
      <div id="sel-bar-left">
        <button class="sel-bar-clear" onclick="clearSelection()" title="Clear selection">✕</button>
        <span id="sel-bar-count">0 selected</span>
      </div>
      <div id="sel-bar-actions">
        <a id="sel-bar-edit" href="#" class="sel-bar-btn sel-bar-btn-edit" style="display:none;" onclick="event.preventDefault(); openBulkEditModal();">
          <svg width="15" height="15" viewBox="0 0 15 15" fill="none">
            <path d="M11.5 1.5a1.414 1.414 0 012 2L5 12H3v-2L11.5 1.5z" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" />
          </svg>
          Edit
        </a>
        <button id="sel-bar-delete" class="sel-bar-btn sel-bar-btn-delete" onclick="submitDelete()" style="display:none;">
          <svg width="15" height="15" viewBox="0 0 15 15" fill="none">
            <path d="M3 4h9M6 4V3h3v1M5.5 4l.5 8M9.5 4l-.5 8" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" />
          </svg>
          Delete
        </button>
      </div>
    </div>
  </div>

  <style>
    #sel-bar {
      position: fixed;
      bottom: -90px;
      left: 50%;
      transform: translateX(-50%);
      z-index: 9000;
      transition: bottom 0.35s cubic-bezier(0.16, 1, 0.3, 1);
      pointer-events: none;
      width: min(480px, 92vw);
    }

    #sel-bar.sel-bar-visible {
      bottom: 24px;
      pointer-events: auto;
    }

    #themeFab {
      transition: bottom 0.35s cubic-bezier(0.16, 1, 0.3, 1);
    }

    body:has(#sel-bar.sel-bar-visible) #themeFab {
      bottom: 90px;
    }

    #sel-bar-inner {
      display: flex;
      align-items: center;
      justify-content: space-between;
      gap: 12px;
      background: var(--text);
      color: var(--bg);
      border-radius: 99px;
      padding: 10px 10px 10px 16px;
      box-shadow: 0 8px 32px rgba(0, 0, 0, 0.30), 0 2px 8px rgba(0, 0, 0, 0.15);
    }

    #sel-bar-left {
      display: flex;
      align-items: center;
      gap: 10px;
      flex-shrink: 0;
    }

    .sel-bar-clear {
      background: rgba(255, 255, 255, 0.12);
      border: none;
      color: var(--bg);
      width: 28px;
      height: 28px;
      border-radius: 50%;
      cursor: pointer;
      font-size: 0.8rem;
      display: flex;
      align-items: center;
      justify-content: center;
      transition: background 0.15s;
      flex-shrink: 0;
    }

    .sel-bar-clear:hover {
      background: rgba(255, 255, 255, 0.22);
    }

    #sel-bar-count {
      font-size: 0.82rem;
      font-weight: 600;
      opacity: 0.9;
      white-space: nowrap;
    }

    #sel-bar-actions {
      display: flex;
      align-items: center;
      gap: 6px;
    }

    .sel-bar-btn {
      display: flex;
      align-items: center;
      gap: 6px;
      padding: 8px 16px;
      border-radius: 99px;
      font-size: 0.82rem;
      font-weight: 600;
      cursor: pointer;
      border: none;
      font-family: var(--font-body);
      text-decoration: none;
      white-space: nowrap;
      transition: all 0.15s;
    }

    .sel-bar-btn-edit {
      background: var(--accent);
      color: var(--on-accent);
    }

    .sel-bar-btn-edit:hover {
      filter: brightness(1.12);
    }

    [data-theme="mono"] .sel-bar-btn-edit {
      background: #222222;
      color: #ffffff;
    }

    [data-theme="mono"] .sel-bar-btn-edit:hover {
      filter: none;
      background: #444444;
    }

    [data-theme="mono-black"] .sel-bar-btn-edit {
      background: #ffffff;
      color: #1c1c1c;
    }

    [data-theme="mono-black"] .sel-bar-btn-edit:hover {
      filter: none;
      background: #dddddd;
    }

    .sel-bar-btn-delete {
      background: rgba(192, 57, 43, 0.18);
      color: #ff6b6b;
      border: 1px solid rgba(255, 107, 107, 0.25);
    }

    .sel-bar-btn-delete:hover {
      background: rgba(192, 57, 43, 0.32);
      color: #ff4040;
    }

    /* Update selected highlight to be accent-colored instead of red-only */
    .cal-cell.selected {
      outline: 2px solid var(--accent) !important;
      outline-offset: -2px;
      background: var(--accent-lt) !important;
    }

    /* Show checkbox on empty cells when anything is selected */
    .cal-cell.selected .cal-cell-actions,
    .sel-bar-visible~* .cal-cell:not(.cal-empty) .cal-cell-actions {
      display: flex;
    }

    /* Locked cells (opposite type) - dimmed and not interactive */
    .cal-cell.sel-locked {
      opacity: 0.35;
      pointer-events: none;
    }

    /* ── Selection mode reminder ── */
    #sel-reminder {
      position: fixed;
      bottom: -80px;
      left: 50%;
      transform: translateX(-50%);
      z-index: 8999;
      display: flex;
      flex-direction: column;
      align-items: center;
      gap: 4px;
      background: rgba(0, 0, 0, 0.75);
      color: rgba(255, 255, 255, 0.92);
      font-size: 0.72rem;
      font-weight: 500;
      padding: 8px 16px;
      border-radius: 14px;
      white-space: nowrap;
      pointer-events: none;
      transition: bottom 0.35s cubic-bezier(0.16, 1, 0.3, 1), opacity 0.3s ease;
      opacity: 0;
      backdrop-filter: blur(8px);
      -webkit-backdrop-filter: blur(8px);
      box-shadow: 0 4px 20px rgba(0, 0, 0, 0.3);
    }

    #sel-reminder.sel-reminder-visible {
      bottom: 90px;
      opacity: 1;
    }

    .sel-reminder-row {
      display: flex;
      align-items: center;
      gap: 6px;
    }

    .sel-reminder-row-main {
      font-weight: 700;
      font-size: 0.75rem;
      letter-spacing: 0.01em;
      color: #fff;
    }

    .sel-reminder-row-sub {
      font-size: 0.68rem;
      font-weight: 400;
      color: rgba(255, 255, 255, 0.65);
      display: none;
      /* hidden by default, shown on mobile via JS */
    }
  </style>

  <!-- Theme Switcher -->
  <div class="theme-fab" id="themeFab">
    <div class="theme-panel" id="themePanel">
      <div class="theme-panel-title">Choose Theme</div>
      <div class="theme-list">
        <button class="theme-option" data-theme="light" onclick="setTheme('light')">
          <span class="theme-swatch" style="background:#f5f3ef;border-color:#e2ddd6;"></span> Light
        </button>
        <button class="theme-option" data-theme="dark" onclick="setTheme('dark')">
          <span class="theme-swatch" style="background:#1c1c1c;border-color:#333;"></span> Dark
        </button>
        <button class="theme-option" data-theme="midnight" onclick="setTheme('midnight')">
          <span class="theme-swatch" style="background:#131929;border-color:#253550;"></span> Midnight
        </button>
        <button class="theme-option" data-theme="forest" onclick="setTheme('forest')">
          <span class="theme-swatch" style="background:#121f14;border-color:#274029;"></span> Forest
        </button>
        <button class="theme-option" data-theme="rose" onclick="setTheme('rose')">
          <span class="theme-swatch" style="background:#fff0f3;border-color:#f9b8c4;"></span> Rose
        </button>
        <button class="theme-option" data-theme="slate" onclick="setTheme('slate')">
          <span class="theme-swatch" style="background:#e8eef5;border-color:#94a3b8;"></span> Slate
        </button>
        <button class="theme-option" data-theme="sunset" onclick="setTheme('sunset')">
          <span class="theme-swatch" style="background:#231507;border-color:#4f3018;"></span> Sunset
        </button>
        <button class="theme-option" data-theme="arctic" onclick="setTheme('arctic')">
          <span class="theme-swatch" style="background:#e5f3fd;border-color:#90c4ec;"></span> Arctic
        </button>
        <button class="theme-option" data-theme="lavender" onclick="setTheme('lavender')">
          <span class="theme-swatch" style="background:#ede9fe;border-color:#c4b5fd;"></span> Lavender
        </button>
        <button class="theme-option" data-theme="mocha" onclick="setTheme('mocha')">
          <span class="theme-swatch" style="background:#2d201d;border-color:#503830;"></span> Mocha
        </button>
        <button class="theme-option" data-theme="mono" onclick="setTheme('mono')">
          <span class="theme-swatch" style="background:#ffffff;border-color:#000000;"></span> Mono
        </button>
        <button class="theme-option" data-theme="mono-black" onclick="setTheme('mono-black')">
          <span class="theme-swatch" style="background:#1c1c1c;border-color:#ffffff;"></span> Mono (Black)
        </button>
      </div>
    </div>
    <button class="theme-fab-btn" onclick="toggleThemePanel()" title="Change theme">🎨</button>
  </div>
  <script>
    (function() {
      var saved = localStorage.getItem('ojt-theme') || 'light';
      document.documentElement.setAttribute('data-theme', saved);
      document.querySelectorAll('.theme-option').forEach(function(btn) {
        btn.classList.toggle('active', btn.dataset.theme === saved);
      });
    })();

    function setTheme(t) {
      document.documentElement.setAttribute('data-theme', t);
      localStorage.setItem('ojt-theme', t);
      document.querySelectorAll('.theme-option').forEach(function(btn) {
        btn.classList.toggle('active', btn.dataset.theme === t);
      });
    }

    function toggleThemePanel() {
      document.getElementById('themePanel').classList.toggle('open');
    }
    document.addEventListener('click', function(e) {
      var fab = document.getElementById('themeFab');
      if (fab && !fab.contains(e.target)) {
        document.getElementById('themePanel').classList.remove('open');
      }
    });
  </script>

  <!-- Day Detail Modal -->
  <div id="day-modal" style="display:none; position:fixed; inset:0; z-index:88888; background:rgba(0,0,0,0.5); backdrop-filter:blur(4px);" onclick="closeDayModal(event)">
    <div id="day-modal-box">
      <!-- Handle -->
      <div style="display:flex; justify-content:center; padding:12px 0 0;">
        <div style="width:36px; height:4px; border-radius:99px; background:var(--border2);"></div>
      </div>
      <!-- Content -->
      <div style="padding:20px 28px 36px;">
        <div id="dm-date" style="font-size:0.7rem; letter-spacing:0.15em; text-transform:uppercase; color:var(--text-light); margin-bottom:4px;"></div>
        <div id="dm-hours" style="font-size:2rem; font-weight:600; color:var(--text); line-height:1; margin-bottom:8px;"></div>
        <div id="dm-tio" style="display:none; font-size:0.82rem; margin-bottom:14px; padding:8px 12px; background:var(--surface2); border-radius:8px;"></div>

        <div id="dm-remarks-wrap" style="background:var(--surface2); border-radius:10px; padding:14px 16px; margin-bottom:24px; display:none;">
          <div style="font-size:0.65rem; letter-spacing:0.12em; text-transform:uppercase; color:var(--text-light); margin-bottom:6px;">Remarks</div>
          <div id="dm-remarks" style="font-size:0.88rem; color:var(--text-muted); line-height:1.6; white-space:pre-wrap; user-select:text;"></div>
        </div>

        <div id="dm-empty" style="color:var(--text-light); font-size:0.88rem; margin-bottom:24px; display:none;">No log entry for this day yet.</div>

        <div id="dm-actions" style="display:flex; flex-direction:column; gap:10px;"></div>
      </div>
    </div>
  </div>

  <style>
    #day-modal-box {
      position: absolute;
      bottom: 0;
      left: 0;
      right: 0;
      background: var(--surface);
      border-radius: 24px 24px 0 0;
      padding: 0;
      box-shadow: 0 -8px 40px rgba(0, 0, 0, 0.25);
      max-height: 85vh;
      overflow-y: auto;
      -webkit-overflow-scrolling: touch;
      /* iOS momentum scroll */
      overscroll-behavior: contain;
      /* prevent scroll bleeding to backdrop */
      transform: translateY(105%);
      transition: transform 0.35s cubic-bezier(0.16, 1, 0.3, 1);
      will-change: transform;
    }

    #day-modal-box.open {
      transform: translateY(0) !important;
    }

    @media(min-width:600px) {
      #day-modal-box {
        bottom: auto;
        left: 50%;
        right: auto;
        top: 50%;
        transform: translate(-50%, -44%);
        border-radius: 20px;
        width: min(420px, 92vw);
        max-height: 80vh;
        opacity: 0;
        transition: transform 0.3s cubic-bezier(0.16, 1, 0.3, 1), opacity 0.25s ease;
      }

      #day-modal-box.open {
        transform: translate(-50%, -50%) !important;
        opacity: 1 !important;
      }
    }
  </style>

  <script>
    // ── Long-press detection (mobile only - opens detail modal) ──
    // ── Mobile detection ──
    function isMobile() {
      return ('ontouchstart' in window || navigator.maxTouchPoints > 0);
    }

    var pressTimer = null;
    var LONG_MS = 500;
    var didLongPress = false;

    function attachLongPress() {
      if (!isMobile()) return; // desktop doesn't need long press
      document.querySelectorAll('.cal-cell').forEach(function(cell) {
        if (cell._lpAttached) return;
        cell._lpAttached = true;
        if (!cell.dataset.inRange || cell.dataset.inRange !== '1') return;

        cell.addEventListener('touchstart', function(e) {
          didLongPress = false;
          pressTimer = setTimeout(function() {
            didLongPress = true;
            if (navigator.vibrate) navigator.vibrate(30);
            // Enter multi-select by checking this cell
            var cb = cell.querySelector('.row-check');
            var activeType = document.getElementById('sel-bar').dataset.selType || '';
            var isOpposite = activeType === 'logged' ? (cb && cb.dataset.empty === '1') :
              activeType === 'empty' ? (cb && !cb.dataset.empty) :
              false;
            if (cb && !cb.disabled && !isOpposite) {
              cb.checked = true;
              updateSelectionBar();
            }
          }, LONG_MS);
        }, {
          passive: true
        });

        cell.addEventListener('touchend', function() {
          clearTimeout(pressTimer);
        });
        cell.addEventListener('touchmove', function() {
          clearTimeout(pressTimer);
          didLongPress = false;
        });
        cell.addEventListener('contextmenu', function(e) {
          e.preventDefault();
        });

        cell.addEventListener('click', function(e) {
          if (didLongPress) {
            e.stopImmediatePropagation();
          }
        }, true);
      });
    }

    // ── Unified click handler for all calendar cells ──
    function handleCellClick(e, cell) {
      if (e.target.closest('.cal-action-edit') || e.target.closest('.cal-action-check')) return;
      if (didLongPress) {
        didLongPress = false;
        return;
      }

      var hasLog = cell.dataset.hasLog === '1';
      var date = cell.dataset.date || '';
      var logId = cell.dataset.logId || '';
      var cb = cell.querySelector('.row-check');
      var activeType = document.getElementById('sel-bar').dataset.selType || '';
      var pagedCount = typeof window.pagedGetSelectedCount === 'function' ? window.pagedGetSelectedCount() : 0;
      var domCount = document.querySelectorAll('.row-check:checked').length;
      var anySelected = Math.max(pagedCount, domCount) > 0;

      // ── DESKTOP: click shows detail modal, checkbox toggles selection ──
      if (!isMobile()) {
        if (hasLog) {
          if (anySelected) {
            // Multi-select already active - toggle this cell
            if (cb && !cb.disabled) {
              cb.checked = !cb.checked;
              updateSelectionBar();
            }
          } else {
            // No selection active - open detail modal
            openDayModal(cell);
          }
        } else {
          if (anySelected) {
            if (activeType === 'logged') return;
            if (cb && !cb.disabled) {
              cb.checked = !cb.checked;
              updateSelectionBar();
            }
          } else {
            goLog(date);
          }
        }
        return;
      }

      // ── MOBILE ──────────────────────────────────────────────────
      // If multi-select is already active, single tap toggles selection
      if (anySelected) {
        var isOpposite = activeType === 'logged' ? (cb && cb.dataset.empty === '1') :
          activeType === 'empty' ? (cb && !cb.dataset.empty) :
          false;
        if (isOpposite) return; // locked - wrong type
        if (cb && !cb.disabled) {
          cb.checked = !cb.checked;
          updateSelectionBar();
        }
        return;
      }

      // No multi-select active - normal single tap behaviour
      if (hasLog) {
        openDayModal(cell);
      } else {
        var y = Math.round(window.scrollY);
        sessionStorage.setItem('ojt-scroll', y);
        window.location.href = 'log-hours.php?prefill=' + date + '&ret=' + y;
      }
    }

    function openDayModal(cell) {
      var date = cell.dataset.date || '';
      var logId = cell.dataset.logId || '';
      var hours = cell.dataset.hours || '';
      var remarks = cell.dataset.remarks || '';
      var timeIn = cell.dataset.timeIn || '';
      var timeOut = cell.dataset.timeOut || '';
      var hasLog = cell.dataset.hasLog === '1';
      var inRange = cell.dataset.inRange === '1';

      // Format date nicely
      var d = new Date(date + 'T00:00:00');
      var dayNames = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];
      var monthNames = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];
      var label = dayNames[d.getDay()] + ', ' + monthNames[d.getMonth()] + ' ' + d.getDate() + ', ' + d.getFullYear();

      document.getElementById('dm-date').textContent = label;
      document.getElementById('dm-hours').textContent = hasLog ? hours : '-';
      // Show time in/out in modal
      var dmTio = document.getElementById('dm-tio');
      if (dmTio) {
        if (hasLog && timeIn && !timeOut) {
          dmTio.style.display = 'block';
          dmTio.innerHTML = '<span style="color:#d97706;font-weight:600;">Clocked in at ' + fmtTime(timeIn) + ' - Time Out needed</span>';
        } else if (hasLog && timeIn && timeOut) {
          dmTio.style.display = 'block';
          dmTio.innerHTML = '<span style="color:var(--text-muted);">🕐 ' + fmtTime(timeIn) + ' → ' + fmtTime(timeOut) + '</span>';
        } else {
          dmTio.style.display = 'none';
        }
      }

      var remarksWrap = document.getElementById('dm-remarks-wrap');
      var emptyEl = document.getElementById('dm-empty');
      if (hasLog && remarks) {
        document.getElementById('dm-remarks').textContent = remarks;
        remarksWrap.style.display = 'block';
        emptyEl.style.display = 'none';
      } else if (hasLog) {
        remarksWrap.style.display = 'none';
        emptyEl.style.display = 'none';
      } else {
        remarksWrap.style.display = 'none';
        emptyEl.style.display = 'block';
      }

      // Action buttons
      var actions = document.getElementById('dm-actions');
      actions.innerHTML = '';
      if (hasLog) {
        var editBtn = document.createElement('a');
        editBtn.href = 'edit-log.php?id=' + logId;
        editBtn.textContent = 'Edit this log';
        editBtn.style.cssText = 'display:block;text-align:center;padding:13px;border-radius:12px;background:var(--accent);color:var(--on-accent);font-size:0.9rem;font-weight:500;text-decoration:none;';
        actions.appendChild(editBtn);

        var delBtn = document.createElement('button');
        delBtn.textContent = 'Delete this log';
        delBtn.style.cssText = 'display:block;width:100%;text-align:center;padding:13px;border-radius:12px;background:var(--warn-lt);color:var(--warn-dk);font-size:0.9rem;font-weight:500;border:1px solid rgba(192,57,43,0.25);cursor:pointer;font-family:inherit;';
        delBtn.onclick = function() {
          if (confirm('Delete log for ' + date + '? This cannot be undone.')) {
            var form = document.getElementById('delete-form');
            var inp = document.createElement('input');
            inp.type = 'hidden';
            inp.name = 'delete_ids[]';
            inp.value = logId;
            form.appendChild(inp);
            form.submit();
          }
        };
        actions.appendChild(delBtn);
      } else if (inRange) {
        var logBtn = document.createElement('a');
        logBtn.textContent = '+ Log hours for this day';
        logBtn.style.cssText = 'display:block;text-align:center;padding:13px;border-radius:12px;background:var(--accent);color:var(--on-accent);font-size:0.9rem;font-weight:500;text-decoration:none;';
        logBtn.addEventListener('click', function() {
          var y = Math.round(window.scrollY);
          sessionStorage.setItem('ojt-scroll', y);
          logBtn.href = 'log-hours.php?prefill=' + date + '&ret=' + y;
        });
        logBtn.href = 'log-hours.php?prefill=' + date;
        actions.appendChild(logBtn);
      }

      var cancelBtn = document.createElement('button');
      cancelBtn.textContent = 'Close';
      cancelBtn.style.cssText = 'display:block;width:100%;text-align:center;padding:13px;border-radius:12px;background:var(--surface2);color:var(--text-muted);font-size:0.88rem;border:1px solid var(--border2);cursor:pointer;font-family:inherit;';
      cancelBtn.onclick = function() {
        closeDayModal();
      };
      actions.appendChild(cancelBtn);

      // Show modal
      var modal = document.getElementById('day-modal');
      var box = document.getElementById('day-modal-box');
      modal.style.display = 'block';
      setTimeout(function() {
        box.classList.add('open');
      }, 20);
    }

    function closeDayModal(e) {
      // Close when clicking the backdrop, or when called directly (no event arg)
      if (e && e.target !== document.getElementById('day-modal')) return;
      var box = document.getElementById('day-modal-box');
      box.classList.remove('open');
      setTimeout(function() {
        document.getElementById('day-modal').style.display = 'none';
      }, 300);
    }
    // Expose as window property for direct calls (close button, cancel btn)
    window.closeDayModal = closeDayModal;

    // Attach on load and after any dynamic updates
    attachLongPress();

    // ── Stamp scroll position into form hidden fields before submit ──
    (function() {
      var deleteFrm = document.getElementById('delete-form');
      var bulkFrm = document.getElementById('bulk-edit-form');
      if (deleteFrm) {
        deleteFrm.addEventListener('submit', function() {
          document.getElementById('delete-scroll-pos').value = window.scrollY;
        });
      }
      if (bulkFrm) {
        bulkFrm.addEventListener('submit', function() {
          document.getElementById('bulk-scroll-pos').value = window.scrollY;
        });
      }
    })();

    // Scroll to #cal-section or #day-* after redirect
    document.addEventListener('DOMContentLoaded', function() {
      var hash = window.location.hash;
      if (!hash) return;
      if (hash === '#cal-section') {
        var el = document.getElementById('cal-section');
        if (el) {
          el.scrollIntoView({
            behavior: 'smooth',
            block: 'start'
          });
          history.replaceState(null, '', window.location.pathname + window.location.search);
        }
      } else if (hash.indexOf('#day-') === 0) {
        var el = document.getElementById(hash.slice(1));
        if (el) {
          el.scrollIntoView({
            behavior: 'smooth',
            block: 'center'
          });
          el.style.outline = '3px solid var(--accent)';
          el.style.outlineOffset = '-3px';
          setTimeout(function() {
            el.style.transition = 'outline 1.4s ease, outline-offset 1.4s ease';
            el.style.outline = '0px solid transparent';
            el.style.outlineOffset = '0px';
          }, 900);
        }
      }
    });
  </script>
  <script>
    // Global time format sync function
    // Sync DB time_format → localStorage on every page load so multi-device stays consistent
    (function() {
      var serverFmt = '<?= htmlspecialchars($user['time_format'] ?? '24h') ?>';
      localStorage.setItem('ojt-time-format', serverFmt);
    })();
    window.syncTimeFormat = function(newFormat) {
      localStorage.setItem('ojt-time-format', newFormat);
      if (typeof ojtCpSetFormat === 'function') ojtCpSetFormat(newFormat);
      if (typeof ojtRefreshAllDisplays === 'function') ojtRefreshAllDisplays(newFormat);

      // Update calendar time badges
      document.querySelectorAll('.cal-tio-badge').forEach(function(badge) {
        var text = badge.textContent;
        badge.textContent = text.replace(/(\d{1,2}:\d{2})/g, function(m) {
          return fmtTime(m, newFormat);
        });
        var title = badge.getAttribute('title') || '';
        badge.setAttribute('title', title.replace(/(\d{1,2}:\d{2})/g, function(m) {
          return fmtTime(m, newFormat);
        }));
      });

      // Update PHP-rendered cal-tio-in / cal-tio-out spans via data-raw
      document.querySelectorAll('.cal-tio-in[data-raw], .cal-tio-out[data-raw]').forEach(function(el) {
        var raw = el.dataset.raw;
        el.textContent = raw ? fmtTime(raw, newFormat) : '-';
      });
    };

    // Enhanced fmtTime function that accepts format parameter
    function fmtTime(val, format) {
      if (!val || !val.includes(':')) return val;
      var fmt = format || localStorage.getItem('ojt-time-format') || '24h';
      if (fmt !== '12h') return val;
      var parts = val.split(':').map(Number);
      var h24 = parts[0],
        mn = parts[1];
      var isPm = h24 >= 12;
      var h12 = h24 % 12 || 12;
      return h12 + ':' + String(mn).padStart(2, '0') + (isPm ? ' PM' : ' AM');
    }

    // Listen for storage events (changes from other tabs)
    window.addEventListener('storage', function(e) {
      if (e.key === 'ojt-time-format') {
        syncTimeFormat(e.newValue);
      }
    });
  </script>

  <style id="ojt-cp-styles">
    /* ── Popup overlay ── */
    #ojt-cp-popup {
      display: none;
      position: fixed;
      z-index: 99990;
      inset: 0;
      align-items: flex-end;
      justify-content: center;
    }

    #ojt-cp-popup.open {
      display: flex;
    }

    #ojt-cp-backdrop {
      position: absolute;
      inset: 0;
      background: rgba(0, 0, 0, 0.45);
      backdrop-filter: blur(3px);
      -webkit-backdrop-filter: blur(3px);
    }

    #ojt-cp-box {
      position: relative;
      z-index: 1;
      background: var(--surface, #1c1c1e);
      border: 1px solid var(--border2, #3a3a3c);
      width: 100%;
      border-radius: 24px 24px 0 0;
      padding: 0 0 max(20px, env(safe-area-inset-bottom));
      box-shadow: 0 -8px 40px rgba(0, 0, 0, 0.3);
      overflow: hidden;
      transform: translateY(105%);
      transition: transform 0.32s cubic-bezier(0.16, 1, 0.3, 1);
      will-change: transform;
      user-select: none;
      -webkit-user-select: none;
    }

    #ojt-cp-popup.open #ojt-cp-box {
      transform: translateY(0);
    }

    @media (min-width: 500px) {
      #ojt-cp-popup {
        align-items: center;
      }

      #ojt-cp-box {
        width: min(320px, 92vw);
        border-radius: 20px;
        transform: scale(0.92) translateY(14px);
        opacity: 0;
        transition: transform 0.26s cubic-bezier(0.16, 1, 0.3, 1), opacity 0.2s ease;
        box-shadow: 0 20px 60px rgba(0, 0, 0, 0.35), 0 4px 16px rgba(0, 0, 0, 0.15);
      }

      #ojt-cp-popup.open #ojt-cp-box {
        transform: scale(1) translateY(0);
        opacity: 1;
      }

      #ojt-cp-drag-handle {
        display: none;
      }
    }

    #ojt-cp-drag-handle {
      display: flex;
      justify-content: center;
      padding: 12px 0 4px;
    }

    #ojt-cp-drag-handle span {
      width: 36px;
      height: 4px;
      border-radius: 99px;
      background: var(--border2, #555);
      display: block;
    }

    #ojt-cp-inner {
      padding: 0 20px 4px;
    }

    /* ── Header label ── */
    #ojt-cp-label {
      font-size: 0.68rem;
      font-weight: 700;
      letter-spacing: 0.1em;
      text-transform: uppercase;
      color: var(--text-muted, #888);
      margin-bottom: 12px;
      display: flex;
      align-items: center;
      gap: 7px;
      padding-top: 2px;
    }

    #ojt-cp-label-dot {
      width: 8px;
      height: 8px;
      border-radius: 50%;
      background: var(--accent, #6366f1);
      flex-shrink: 0;
    }

    /* ── Drum container ── */
    #ojt-sp-drums-wrap {
      position: relative;
      height: 220px;
      margin: 0 -4px;
    }

    /* Selection highlight: two hairline borders straddling center row */
    #ojt-sp-sel-bar-top,
    #ojt-sp-sel-bar-bot {
      position: absolute;
      left: 12px;
      right: 12px;
      height: 1px;
      background: var(--border2, rgba(128, 128, 128, 0.35));
      z-index: 10;
      pointer-events: none;
    }

    #ojt-sp-sel-bar-top {
      top: calc(50% - 22px);
    }

    #ojt-sp-sel-bar-bot {
      top: calc(50% + 22px);
    }

    /* Top/bottom fade: absolutely positioned, same bg as box, gradient to transparent */
    #ojt-sp-fade-top,
    #ojt-sp-fade-bot {
      position: absolute;
      left: 0;
      right: 0;
      height: 88px;
      /* 2 rows */
      pointer-events: none;
      z-index: 9;
    }

    #ojt-sp-fade-top {
      top: 0;
      background: linear-gradient(to bottom,
          var(--surface) 0%,
          var(--surface) 30%,
          transparent 100%);
    }

    #ojt-sp-fade-bot {
      bottom: 0;
      background: linear-gradient(to top,
          var(--surface) 0%,
          var(--surface) 30%,
          transparent 100%);
    }

    /* Drum columns flex row */
    #ojt-sp-drums {
      display: flex;
      align-items: stretch;
      height: 220px;
      padding: 0 8px;
      box-sizing: border-box;
    }

    /* Individual drum column */
    .ojt-sp-drum {
      flex: 1;
      overflow: hidden;
      position: relative;
      cursor: grab;
      touch-action: none;
    }

    .ojt-sp-drum:active {
      cursor: grabbing;
    }

    /* The scrolling strip */
    .ojt-sp-drum-inner {
      position: absolute;
      top: 0;
      left: 0;
      right: 0;
      will-change: transform;
    }

    .ojt-sp-drum-inner.snapping {
      transition: transform 0.18s cubic-bezier(0.25, 0.46, 0.45, 0.94);
    }

    /* Each item cell */
    .ojt-sp-item {
      height: 44px;
      display: flex;
      align-items: center;
      justify-content: center;
      font-size: 1.55rem;
      font-weight: 600;
      font-variant-numeric: tabular-nums;
      font-family: var(--font-head, var(--font-body, sans-serif));
      color: var(--text, #f0f0f0);
      letter-spacing: -0.01em;
      box-sizing: border-box;
    }

    /* Colon separator */
    .ojt-sp-colon {
      font-size: 1.7rem;
      font-weight: 700;
      color: var(--text-muted, #888);
      flex-shrink: 0;
      width: 24px;
      text-align: center;
      align-self: center;
      position: relative;
      z-index: 11;
      line-height: 1;
    }

    /* AM/PM drum - narrower */
    .ojt-sp-drum-ampm {
      max-width: 68px;
      flex: 0 0 68px;
    }

    .ojt-sp-drum-ampm .ojt-sp-item {
      font-size: 1rem;
      font-weight: 700;
      letter-spacing: 0.05em;
    }

    /* Vertical rule before AM/PM */
    .ojt-sp-vr {
      width: 1px;
      height: 80px;
      background: var(--border2, rgba(128, 128, 128, 0.3));
      flex-shrink: 0;
      align-self: center;
      position: relative;
      z-index: 11;
      margin: 0 2px;
    }

    /* ── Now chip + actions ── */
    .ojt-sp-now-row {
      display: flex;
      justify-content: center;
      margin: 10px 0 8px;
    }

    .ojt-sp-now-chip {
      font-size: 0.8rem;
      font-weight: 600;
      padding: 7px 28px;
      border-radius: 99px;
      border: 1.5px solid var(--border2, #555);
      background: transparent;
      color: var(--text-muted, #888);
      cursor: pointer;
      font-family: var(--font-body, sans-serif);
      transition: all 0.15s;
    }

    .ojt-sp-now-chip:hover {
      border-color: var(--accent);
      color: var(--accent);
    }

    .ojt-sp-actions {
      display: flex;
      gap: 8px;
      margin-top: 4px;
    }

    .ojt-sp-btn {
      flex: 1;
      padding: 13px 10px;
      min-height: 48px;
      border-radius: 12px;
      border: none;
      font-size: 0.85rem;
      font-weight: 600;
      cursor: pointer;
      font-family: var(--font-body, sans-serif);
      transition: all 0.15s;
    }

    .ojt-sp-btn-clear {
      background: none;
      color: var(--text-light, #888);
      border: 1px solid var(--border2, #555);
      flex: none;
      padding: 13px 18px;
    }

    .ojt-sp-btn-clear:hover {
      color: #f87171;
      border-color: #f87171;
    }

    .ojt-sp-btn-ok {
      background: var(--accent, #6366f1);
      color: var(--on-accent);
    }

    .ojt-sp-btn-ok:hover {
      filter: brightness(1.1);
    }
  </style>

  <!-- ── Scroll Picker Popup DOM ── -->
  <div id="ojt-cp-popup">
    <div id="ojt-cp-backdrop"></div>
    <div id="ojt-cp-box">
      <div id="ojt-cp-drag-handle"><span></span></div>
      <div id="ojt-cp-inner">

        <div id="ojt-cp-label">
          <span id="ojt-cp-label-dot"></span>
          <span id="ojt-cp-label-text">Select Time</span>
        </div>

        <div class="ojt-cp-type-row">
          <input id="ojt-cp-type" type="text" inputmode="numeric" autocomplete="off" autocorrect="off" spellcheck="false" enterkeyhint="done" placeholder="Type a time, e.g. 0830" aria-label="Type time">
        </div>

        <!-- Drum wrapper with overlay elements -->
        <div id="ojt-sp-drums-wrap">
          <div id="ojt-sp-sel-bar-top"></div>
          <div id="ojt-sp-sel-bar-bot"></div>
          <div id="ojt-sp-fade-top"></div>
          <div id="ojt-sp-fade-bot"></div>

          <div id="ojt-sp-drums">
            <div class="ojt-sp-drum" id="ojt-sp-drum-h" data-drum="h">
              <div class="ojt-sp-drum-inner" id="ojt-sp-inner-h"></div>
            </div>
            <div class="ojt-sp-colon">:</div>
            <div class="ojt-sp-drum" id="ojt-sp-drum-m" data-drum="m">
              <div class="ojt-sp-drum-inner" id="ojt-sp-inner-m"></div>
            </div>
            <div class="ojt-sp-vr" id="ojt-sp-ampm-vr" style="display:none;"></div>
            <div class="ojt-sp-drum ojt-sp-drum-ampm" id="ojt-sp-drum-ap" data-drum="ap" style="display:none;">
              <div class="ojt-sp-drum-inner" id="ojt-sp-inner-ap"></div>
            </div>
          </div>
        </div>

        <div class="ojt-sp-now-row">
          <button class="ojt-sp-now-chip" onclick="ojtCpNow()">Now</button>
          <button class="ojt-sp-now-chip ojt-sp-min-chip" data-min="0" onclick="ojtCpMin(0)">:00</button>
          <button class="ojt-sp-now-chip ojt-sp-min-chip" data-min="15" onclick="ojtCpMin(15)">:15</button>
          <button class="ojt-sp-now-chip ojt-sp-min-chip" data-min="30" onclick="ojtCpMin(30)">:30</button>
          <button class="ojt-sp-now-chip ojt-sp-min-chip" data-min="45" onclick="ojtCpMin(45)">:45</button>
        </div>
        <div class="ojt-sp-actions">
          <button class="ojt-sp-btn ojt-sp-btn-clear" onclick="ojtCpClear()" title="Clear time" aria-label="Clear time">✕</button>
          <button class="ojt-sp-btn ojt-sp-btn-ok" onclick="ojtCpConfirm()">Done</button>
        </div>
        <div class="ojt-cp-fmt-hint">
          <a href="settings.php" onclick="ojtCpClose()">
            <svg width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">
              <circle cx="12" cy="12" r="3" />
              <path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 0 1-2.83 2.83l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-4 0v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 0 1-2.83-2.83l.06-.06A1.65 1.65 0 0 0 4.68 15a1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1 0-4h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 0 1 2.83-2.83l.06.06A1.65 1.65 0 0 0 9 4.68a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 4 0v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 0 1 2.83 2.83l-.06.06A1.65 1.65 0 0 0 19.4 9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 0 1 0 4h-.09a1.65 1.65 0 0 0-1.51 1z" />
            </svg>
            Change 12h / 24h format in Settings
          </a>
        </div>
      </div>
    </div>
  </div>
  <style>
    .ojt-cp-fmt-hint {
      text-align: center;
      margin-top: 10px;
      padding-bottom: 2px;
    }

    .ojt-cp-fmt-hint a {
      display: inline-flex;
      align-items: center;
      gap: 5px;
      font-size: 0.7rem;
      color: var(--text-muted);
      text-decoration: none;
      opacity: 0.7;
      transition: opacity 0.15s, color 0.15s;
    }

    .ojt-cp-fmt-hint a:hover {
      opacity: 1;
      color: var(--accent);
      text-decoration: none;
    }
  </style>

  <style id="ojt-cp-extra">
    /* ═══ Time picker - polish layer (loads after base styles) ═══ */

    /* One font for the whole picker.
       --font-body / --font-head are not defined anywhere in the site CSS, so the
       var(--font-body, sans-serif) fallbacks above rendered as system sans-serif. */
    #ojt-cp-box,
    #ojt-cp-box button,
    #ojt-cp-box input,
    #ojt-cp-box .ojt-sp-item,
    #ojt-cp-box .ojt-sp-colon {
      font-family: 'Outfit', sans-serif;
    }

    /* Sheet */
    #ojt-cp-backdrop {
      background: rgba(10, 12, 18, 0.5);
      backdrop-filter: blur(6px);
      -webkit-backdrop-filter: blur(6px);
    }
    #ojt-cp-box {
      border-radius: 28px 28px 0 0;
      border-width: 1px 0 0;
      box-shadow: 0 -12px 48px rgba(0, 0, 0, 0.28);
      max-height: 96vh;
      max-height: 96dvh;
      overflow-y: auto;
      overscroll-behavior: contain;
    }
    @media (min-width: 500px) {
      #ojt-cp-box {
        width: min(340px, 92vw);
        border-radius: 24px;
        border-width: 1px;
      }
    }
    #ojt-cp-drag-handle { padding: 10px 0 2px; }
    #ojt-cp-drag-handle span { width: 40px; height: 5px; opacity: 0.6; }
    #ojt-cp-inner { padding: 0 20px 6px; }

    @media (min-width: 500px) {
      #ojt-cp-drag-handle { display: none; }
    }
    .ojt-sp-vr { background: transparent; }

    /* Header */
    #ojt-cp-label {
      margin: 18px 0 12px;
      font-size: 0.7rem;
      letter-spacing: 0.12em;
    }
    #ojt-cp-label-dot {
      width: 9px;
      height: 9px;
      box-shadow: 0 0 0 3px rgba(128, 128, 128, 0.18);
    }

    /* Typed entry */
    .ojt-cp-type-row { margin: 0 0 12px; }
    #ojt-cp-type {
      width: 100%;
      box-sizing: border-box;
      text-align: center;
      font-size: 16px; /* >=16px stops iOS zoom-on-focus */
      font-weight: 700;
      letter-spacing: 0.06em;
      font-variant-numeric: tabular-nums;
      font-family: var(--font-body, sans-serif);
      color: var(--text, #fff);
      background: var(--surface2, rgba(128, 128, 128, 0.12));
      border: 1.5px solid var(--border2, #555);
      border-radius: 14px;
      padding: 11px 14px;
      user-select: text;
      -webkit-user-select: text;
      transition: border-color 0.15s, box-shadow 0.15s;
    }
    #ojt-cp-type::placeholder {
      font-weight: 500;
      letter-spacing: 0;
      color: var(--text-light, #888);
      opacity: 0.85;
    }
    #ojt-cp-type:focus {
      outline: none;
      border-color: var(--accent, #6366f1);
      box-shadow: 0 0 0 3px color-mix(in srgb, var(--accent, #6366f1) 22%, transparent);
    }
    #ojt-cp-type.invalid {
      border-color: #f87171;
      box-shadow: 0 0 0 3px rgba(248, 113, 113, 0.18);
    }

    /* Drum well */
    #ojt-sp-drums-wrap {
      margin: 0 0 12px;
      border-radius: 18px;
      background: var(--surface2, rgba(128, 128, 128, 0.08));
      border: 1px solid var(--border2, rgba(128, 128, 128, 0.3));
      overflow: hidden;
    }
    #ojt-sp-drums { position: relative; z-index: 2; }

    /* One rounded highlight band behind the selected row (replaces the two hairlines) */
    #ojt-sp-sel-bar-top {
      left: 8px;
      right: 8px;
      top: calc(50% - 22px);
      height: 44px;
      box-sizing: border-box;
      border-radius: 12px;
      background: var(--accent-lt, rgba(99, 102, 241, 0.14));
      border: 1.5px solid color-mix(in srgb, var(--accent, #6366f1) 40%, transparent);
      z-index: 1;
    }
    #ojt-sp-sel-bar-bot { display: none; }

    /* Fades must match the well, not the sheet */
    #ojt-sp-fade-top {
      background: linear-gradient(to bottom,
        var(--surface2, var(--surface)) 0%,
        var(--surface2, var(--surface)) 25%,
        transparent 100%);
    }
    #ojt-sp-fade-bot {
      background: linear-gradient(to top,
        var(--surface2, var(--surface)) 0%,
        var(--surface2, var(--surface)) 25%,
        transparent 100%);
    }

    /* Chip row: Now (emphasised) + minute shortcuts */
    .ojt-sp-now-row {
      display: flex;
      gap: 6px;
      flex-wrap: nowrap;
      margin: 0 0 12px;
    }
    .ojt-sp-now-chip {
      flex: 1 1 0;
      min-width: 0;
      min-height: 40px;
      padding: 0;
      border-radius: 12px;
      font-size: 0.82rem;
      font-weight: 600;
      font-variant-numeric: tabular-nums;
    }
    .ojt-sp-now-chip:first-child {
      flex: 1.35 1 0;
      background: var(--accent-lt, rgba(99, 102, 241, 0.14));
      border-color: transparent;
      color: var(--accent-dk, var(--accent));
      font-weight: 700;
    }
    .ojt-sp-now-chip:active { transform: scale(0.96); }
    .ojt-sp-now-chip.active {
      background: var(--accent, #6366f1);
      border-color: var(--accent, #6366f1);
      color: var(--on-accent, #fff);
    }

    /* Actions */
    .ojt-sp-actions {
      display: grid;
      grid-template-columns: 52px 1fr;
      gap: 8px;
      margin-top: 0;
    }
    .ojt-sp-btn {
      min-height: 50px;
      border-radius: 14px;
      font-size: 0.92rem;
    }
    .ojt-sp-btn-clear {
      padding: 0;
      font-size: 1rem;
      background: var(--surface2, transparent);
      border: 1.5px solid var(--border2, #555);
    }
    .ojt-sp-btn-ok {
      font-weight: 700;
      letter-spacing: 0.02em;
      box-shadow: 0 6px 16px color-mix(in srgb, var(--accent, #6366f1) 35%, transparent);
    }
    .ojt-sp-btn:active { transform: scale(0.98); }

    /* Footer hint */
    .ojt-cp-fmt-hint { margin-top: 12px; }

    /* Accessibility */
    .ojt-sp-btn:focus-visible,
    .ojt-sp-now-chip:focus-visible,
    .ojt-cp-fmt-hint a:focus-visible {
      outline: 2px solid var(--accent, #6366f1);
      outline-offset: 2px;
    }
    @media (prefers-reduced-motion: reduce) {
      #ojt-cp-box, .ojt-sp-drum-inner.snapping { transition: none !important; }
    }
  </style>

  <script>
    (function() {
      'use strict';

      var ITEM_H = 44;
      var VISIBLE = 5;
      var PAD = Math.floor(VISIBLE / 2); // 2 blank rows above/below

      var cpHour = 8,
        cpMin = 0,
        cpIsPm = false,
        cpUse12h = false;
      var targetInput = null,
        onConfirmCb = null;
      var typeEl = document.getElementById('ojt-cp-type');

      /* ─── Pad helper ─────────────────────── */
      function p2(n) {
        return String(n).padStart(2, '0');
      }

      /* ─── Item lists ─────────────────────── */
      function hoursArr() {
        var a = [];
        if (cpUse12h) {
          for (var h = 1; h <= 12; h++) a.push(p2(h));
        } else {
          for (var h = 0; h <= 23; h++) a.push(p2(h));
        }
        return a;
      }

      function minsArr() {
        var a = [];
        for (var m = 0; m <= 59; m++) a.push(p2(m));
        return a;
      }

      function apArr() {
        return ['AM', 'PM'];
      }

      /* ─── Build drum HTML ─────────────────── */
      function buildDrumHTML(innerId, items) {
        var el = document.getElementById(innerId);
        if (!el) return;
        var html = '';
        // PAD phantom rows (empty, same height)
        for (var i = 0; i < PAD; i++)
          html += '<div class="ojt-sp-item" style="opacity:0;">' + (items[0] || '') + '</div>';
        for (var j = 0; j < items.length; j++)
          html += '<div class="ojt-sp-item">' + items[j] + '</div>';
        for (var k = 0; k < PAD; k++)
          html += '<div class="ojt-sp-item" style="opacity:0;">' + (items[items.length - 1] || '') + '</div>';
        el.innerHTML = html;
      }

      /* ─── Drum state map ─────────────────── */
      var DS = {}; // keyed by drum id ('h','m','ap')

      function initDrum(drumId, innerId, items) {
        var drumEl = document.getElementById(drumId);
        var innerEl = document.getElementById(innerId);
        if (!drumEl || !innerEl) return;

        buildDrumHTML(innerId, items);

        var s = {
          drumEl: drumEl,
          innerEl: innerEl,
          count: items.length,
          idx: 0,
          curY: 0, // current translateY of inner (negative = scrolled down)
          dragging: false,
          startClientY: 0,
          startY: 0,
          prevClientY: 0,
          prevT: 0,
          vel: 0 // px/ms
        };
        DS[drumEl.dataset.drum] = s;

        /* Pointer events (covers both mouse & touch) */
        drumEl.addEventListener('pointerdown', function(e) {
          e.preventDefault();
          drumEl.setPointerCapture(e.pointerId);
          s.dragging = true;
          s.startClientY = e.clientY;
          s.startY = s.curY;
          s.prevClientY = e.clientY;
          s.prevT = performance.now();
          s.vel = 0;
          innerEl.classList.remove('snapping');
          if (typeEl && document.activeElement === typeEl) typeEl.blur();
        });
        drumEl.addEventListener('pointermove', function(e) {
          if (!s.dragging) return;
          var dy = e.clientY - s.startClientY;
          var now = performance.now();
          var dt = now - s.prevT || 1;
          s.vel = (e.clientY - s.prevClientY) / dt;
          s.prevClientY = e.clientY;
          s.prevT = now;
          var rawY = s.startY + dy;
          // rubber-band clamp
          var minY = -(s.count - 1) * ITEM_H;
          var maxY = 0;
          if (rawY > maxY) rawY = maxY + (rawY - maxY) * 0.25;
          if (rawY < minY) rawY = minY + (rawY - minY) * 0.25;
          applyY(s, rawY, false);
        });
        drumEl.addEventListener('pointerup', function(e) {
          if (!s.dragging) return;
          s.dragging = false;
          // tap (not drag) on an item: jump straight to it
          if (Math.abs(e.clientY - s.startClientY) < 6) {
            var rel = e.clientY - drumEl.getBoundingClientRect().top;
            snapTo(s, Math.round(-s.curY / ITEM_H) + Math.floor(rel / ITEM_H) - PAD);
            return;
          }
          // momentum flick
          var flick = s.vel * 60;
          snapTo(s, Math.round(-(s.curY + flick) / ITEM_H));
        });
        drumEl.addEventListener('pointercancel', function() {
          if (s.dragging) {
            s.dragging = false;
            snapTo(s, Math.round(-s.curY / ITEM_H));
          }
        });

        /* Wheel (desktop) */
        drumEl.addEventListener('wheel', function(e) {
          e.preventDefault();
          snapTo(s, s.idx + (e.deltaY > 0 ? 1 : -1));
        }, {
          passive: false
        });
      }

      function applyY(s, y, snap) {
        s.curY = y;
        if (snap) s.innerEl.classList.add('snapping');
        else s.innerEl.classList.remove('snapping');
        s.innerEl.style.transform = 'translateY(' + y + 'px)';
      }

      function snapTo(s, idx) {
        idx = Math.max(0, Math.min(s.count - 1, idx));
        s.idx = idx;
        applyY(s, -idx * ITEM_H, true);
        propagate(s);
      }

      function propagate(s) {
        var key = s.drumEl.dataset.drum;
        if (key === 'h') {
          cpHour = cpUse12h ? s.idx + 1 : s.idx;
        }
        if (key === 'm') {
          cpMin = s.idx;
        }
        if (key === 'ap') {
          cpIsPm = s.idx === 1;
        }
        refreshTyped(true);
      }

      /* ─── Sync drums → state vars ─────────── */
      function syncDrumsToState(animate) {
        var hd = DS['h'],
          md = DS['m'],
          apd = DS['ap'];
        if (hd) snapIdx(hd, cpUse12h ? cpHour - 1 : cpHour, animate);
        if (md) snapIdx(md, cpMin, animate);
        if (apd) snapIdx(apd, cpIsPm ? 1 : 0, animate);
      }

      function snapIdx(s, idx, animate) {
        idx = Math.max(0, Math.min(s.count - 1, idx));
        s.idx = idx;
        applyY(s, -idx * ITEM_H, animate);
      }

      /* ─── Build / rebuild all drums ──────── */
      function buildAll() {
        var apDrum = document.getElementById('ojt-sp-drum-ap');
        var apVr = document.getElementById('ojt-sp-ampm-vr');
        var show = cpUse12h;
        if (apDrum) apDrum.style.display = show ? '' : 'none';
        if (apVr) apVr.style.display = show ? '' : 'none';

        initDrum('ojt-sp-drum-h', 'ojt-sp-inner-h', hoursArr());
        initDrum('ojt-sp-drum-m', 'ojt-sp-inner-m', minsArr());
        initDrum('ojt-sp-drum-ap', 'ojt-sp-inner-ap', apArr());
        syncDrumsToState(false);
      }

      /* ─── Typed entry + helpers ───────────── */
      function fmtTyped() {
        if (cpUse12h) return (cpHour % 12 || 12) + ':' + p2(cpMin) + ' ' + (cpIsPm ? 'PM' : 'AM');
        return p2(cpHour) + ':' + p2(cpMin);
      }

      function refreshTyped(force) {
        if (typeEl && (force || document.activeElement !== typeEl)) {
          typeEl.value = fmtTyped();
          typeEl.classList.remove('invalid');
        }
        document.querySelectorAll('.ojt-sp-min-chip').forEach(function(c) {
          c.classList.toggle('active', parseInt(c.dataset.min, 10) === cpMin);
        });
      }

      function applyH24(h24, mi, animate) {
        cpMin = mi;
        cpIsPm = h24 >= 12;
        cpHour = cpUse12h ? (h24 % 12 || 12) : h24;
        syncDrumsToState(animate);
      }

      // Accepts: 830, 0830, 8:30, 8.30, 17, 8:30pm, 830 p, 8pm ...
      // Returns {h24, m, complete} or null. "complete" = enough digits to act on live.
      function parseTyped(str) {
        str = String(str || '').trim().toLowerCase();
        if (!str) return null;
        var ap = null,
          am = str.match(/(a|p)\.?\s*m?\.?\s*$/);
        if (am) {
          ap = am[1];
          str = str.slice(0, am.index).trim();
        }
        var h, mi, complete, c = str.match(/^(\d{1,2})\s*[:.h]\s*(\d{1,2})$/);
        if (c) {
          h = +c[1];
          mi = +c[2];
          complete = c[2].length === 2;
        } else if (/^\d{1,4}$/.test(str)) {
          if (str.length <= 2) {
            h = +str;
            mi = 0;
            complete = !!ap;
          } else if (str.length === 3) {
            h = +str[0];
            mi = +str.slice(1);
            complete = true;
          } else {
            h = +str.slice(0, 2);
            mi = +str.slice(2);
            complete = true;
          }
        } else return null;
        if (mi > 59) return null;
        var h24;
        if (ap) {
          if (h < 1 || h > 12) return null;
          h24 = (h % 12) + (ap === 'p' ? 12 : 0);
        } else if (cpUse12h && h >= 1 && h <= 12) {
          h24 = (h % 12) + (cpIsPm ? 12 : 0); // keep current AM/PM
        } else {
          if (h > 23) return null;
          h24 = h;
        }
        return {
          h24: h24,
          m: mi,
          complete: complete
        };
      }

      function applyLenient() {
        if (!typeEl) return;
        var r = parseTyped(typeEl.value);
        if (r) applyH24(r.h24, r.m, true);
        refreshTyped(true);
      }

      window.ojtCpMin = function(m) {
        cpMin = m;
        syncDrumsToState(true);
        refreshTyped(true);
      };

      function liftForKeyboard() {
        var popup = document.getElementById('ojt-cp-popup');
        var vv = window.visualViewport;
        if (!vv || !popup.classList.contains('open')) return;
        var kb = Math.max(0, window.innerHeight - vv.height - vv.offsetTop);
        popup.style.paddingBottom = kb > 80 ? kb + 'px' : '';
      }

      /* ─── Public API ──────────────────────── */
      window.ojtCpSetFormat = function(fmt) {
        cpUse12h = fmt === '12h';
        buildAll();
      };

      window.ojtCpNow = function() {
        var now = new Date();
        cpIsPm = now.getHours() >= 12;
        cpHour = cpUse12h ? (now.getHours() % 12 || 12) : now.getHours();
        cpMin = now.getMinutes();
        syncDrumsToState(true);
        refreshTyped(true);
      };

      window.ojtCpClear = function() {
        if (targetInput) {
          targetInput.value = '';
          delete targetInput.dataset.raw;
        }
        if (typeof onConfirmCb === 'function') onConfirmCb('');
        close_();
      };

      window.ojtCpConfirm = function() {
        if (typeEl && document.activeElement === typeEl) applyLenient();
        if (!targetInput) {
          close_();
          return;
        }
        var h24 = cpUse12h ? ((cpHour % 12) + (cpIsPm ? 12 : 0)) : cpHour;
        var raw = p2(h24) + ':' + p2(cpMin);
        targetInput.dataset.raw = raw;
        if (cpUse12h) {
          targetInput.value = (cpHour % 12 || 12) + ':' + p2(cpMin) + ' ' + (cpIsPm ? 'PM' : 'AM');
        } else {
          targetInput.value = raw;
        }
        targetInput.dispatchEvent(new Event('change', {
          bubbles: true
        }));
        if (typeof onConfirmCb === 'function') onConfirmCb(raw);
        close_();
      };

      function close_() {
        var popup = document.getElementById('ojt-cp-popup');
        popup.classList.remove('open');
        popup.style.paddingBottom = '';
        if (typeEl) typeEl.blur();
        targetInput = null;
        onConfirmCb = null;
        popup.addEventListener('transitionend', function handler() {
          popup.removeEventListener('transitionend', handler);
          if (!popup.classList.contains('open')) popup.style.display = '';
        });
      }
      window.ojtCpClose = close_;

      window.ojtCpOpen = function(input, labelText, dotColor, callback) {
        targetInput = input;
        onConfirmCb = callback || null;
        var fmt = localStorage.getItem('ojt-time-format') || '24h';
        var prevMode = cpUse12h;
        cpUse12h = fmt === '12h';

        var val = input.dataset.raw ||
          (input.value && /^\d{2}:\d{2}$/.test(input.value) ? input.value : '') || '';
        if (/^\d{2}:\d{2}$/.test(val)) {
          var pts = val.split(':').map(Number);
          var h24 = pts[0];
          cpMin = pts[1];
          cpIsPm = h24 >= 12;
          cpHour = cpUse12h ? (h24 % 12 || 12) : h24;
        } else {
          ojtCpNow_internal();
        }

        document.getElementById('ojt-cp-label-text').textContent = labelText || 'Select Time';
        document.getElementById('ojt-cp-label-dot').style.background = dotColor || 'var(--accent)';

        if (prevMode !== cpUse12h) buildAll();
        else syncDrumsToState(false);
        refreshTyped(true);

        var popup = document.getElementById('ojt-cp-popup');
        popup.style.display = 'flex';
        requestAnimationFrame(function() {
          requestAnimationFrame(function() {
            popup.classList.add('open');
            // desktop: start typing immediately; mobile: keep the keyboard closed until the field is tapped
            if (typeEl && window.matchMedia('(pointer: fine)').matches) {
              typeEl.focus({
                preventScroll: true
              });
            }
          });
        });
      };

      function ojtCpNow_internal() {
        var now = new Date();
        cpIsPm = now.getHours() >= 12;
        cpHour = cpUse12h ? (now.getHours() % 12 || 12) : now.getHours();
        cpMin = now.getMinutes();
      }

      window.ojtRefreshAllDisplays = function(fmt) {
        cpUse12h = fmt === '12h';
        document.querySelectorAll('.tio-input').forEach(function(inp) {
          var raw = inp.dataset.raw ||
            (inp.value && /^\d{2}:\d{2}$/.test(inp.value) ? inp.value : '') || '';
          if (!raw) return;
          var pts = raw.split(':').map(Number);
          var h24 = pts[0],
            mn = pts[1];
          inp.dataset.raw = raw;
          if (cpUse12h) {
            inp.value = (h24 % 12 || 12) + ':' + p2(mn) + ' ' + (h24 >= 12 ? 'PM' : 'AM');
          } else {
            inp.value = raw;
            delete inp.dataset.raw;
          }
        });
      };

      /* ─── Backdrop close ─────────────────── */
      document.getElementById('ojt-cp-backdrop').addEventListener('click', close_);

      /* ─── Keyboard ───────────────────────── */
      document.addEventListener('keydown', function(e) {
        if (!document.getElementById('ojt-cp-popup').classList.contains('open')) return;
        if (e.key === 'Escape') {
          close_();
          return;
        }
        if (e.key === 'Enter') {
          window.ojtCpConfirm();
          return;
        }
        // Up/Down = hour +/-1 (works inside the typed field too)
        // Left/Right = minute +/-1 (Shift = 5); left alone inside the typed field so the caret still moves
        var hd = DS['h'],
          md = DS['m'];
        if (e.key === 'ArrowUp' || e.key === 'ArrowDown') {
          e.preventDefault();
          if (hd) snapTo(hd, hd.idx + (e.key === 'ArrowUp' ? 1 : -1));
        } else if ((e.key === 'ArrowLeft' || e.key === 'ArrowRight') && e.target !== typeEl) {
          e.preventDefault();
          if (md) snapTo(md, md.idx + (e.key === 'ArrowRight' ? 1 : -1) * (e.shiftKey ? 5 : 1));
        }
      });

      /* ─── Typed field wiring ─────────────── */
      if (typeEl) {
        typeEl.addEventListener('input', function() {
          var r = parseTyped(typeEl.value);
          typeEl.classList.toggle('invalid', !r && typeEl.value.trim() !== '');
          if (r && r.complete) applyH24(r.h24, r.m, true);
          document.querySelectorAll('.ojt-sp-min-chip').forEach(function(c) {
            c.classList.toggle('active', r && r.complete && parseInt(c.dataset.min, 10) === r.m);
          });
        });
        typeEl.addEventListener('focus', function() {
          setTimeout(function() {
            typeEl.select();
          }, 0);
        });
        typeEl.addEventListener('blur', applyLenient);
      }
      if (window.visualViewport) {
        window.visualViewport.addEventListener('resize', liftForKeyboard);
        window.visualViewport.addEventListener('scroll', liftForKeyboard);
      }

      /* ─── Init ───────────────────────────── */
      (function() {
        var fmt = localStorage.getItem('ojt-time-format') || '24h';
        cpUse12h = fmt === '12h';
        ojtCpNow_internal();
        buildAll();
      })();

    })();
  </script>

  <script>
    /* ── Boiling chemical progress bar ── */
    (function () {
      document.addEventListener('DOMContentLoaded', function () {
        var track = document.querySelector('.progress-bar-track');
        var fill  = document.querySelector('.progress-bar-fill.has-progress');
        if (!fill || !track) return;

        /* ── Tip glow dot ── */
        var glow = document.createElement('span');
        glow.className = 'pb-tip-glow';
        track.appendChild(glow);

        function syncGlow() {
          glow.style.left = fill.offsetWidth + 'px';
        }
        syncGlow();

        // Keep glow pinned during the fill's CSS width transition
        var ro = new ResizeObserver(syncGlow);
        ro.observe(fill);

        /* ── Bubble spawner ── */
        function spawnBubble() {
          var b = document.createElement('span');
          b.className = 'pb-bubble';
          var pct  = 5 + Math.random() * 90;
          var size = 2.5 + Math.random() * 3.5;
          var dur  = 0.7 + Math.random() * 1.1;
          var rise = -(10 + Math.random() * 14);
          b.style.cssText =
            'left:' + pct + '%;' +
            'width:' + size + 'px;height:' + size + 'px;' +
            '--rise:' + rise + 'px;' +
            'animation-duration:' + dur.toFixed(2) + 's;';
          fill.appendChild(b);
          setTimeout(function () { b.remove(); }, dur * 1000 + 50);
        }

        (function loop() {
          spawnBubble();
          setTimeout(loop, 120 + Math.random() * 260);
        })();
      });
    })();
  </script>

</body>

</html>
<style>
  /* cal-mobile-top: flex row only on mobile, invisible wrapper on desktop */
  .cal-mobile-top {
    display: contents;
    /* desktop: acts as if the div isn't there - children flow normally */
  }

  @media (max-width: 520px) {
    .cal-mobile-top {
      display: flex;
      align-items: flex-start;
      justify-content: space-between;
      width: 100%;
      min-width: 0;
    }
  }
</style>