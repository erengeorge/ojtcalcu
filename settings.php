<?php
require 'config.php';
requireLogin();

$user = getCurrentUser($pdo);
$ret_scroll = intval($_GET['ret'] ?? 0);

// Auto-migrate: add time_format column if missing
try {
  $pdo->exec("ALTER TABLE users ADD COLUMN time_format VARCHAR(4) NOT NULL DEFAULT '24h'");
} catch (PDOException $e) {
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  verifyCsrf();

  $full_name    = trim($_POST['full_name']      ?? '');
  $required_hrs = floatval($_POST['required_hours'] ?? 0);
  $new_password = $_POST['new_password']  ?? '';
  $confirm_pass = $_POST['confirm_password'] ?? '';
  $cal_view     = in_array($_POST['cal_view'] ?? '', ['scroll', 'paged', 'heatmap']) ? $_POST['cal_view'] : 'scroll';
  $work_weekends = isset($_POST['work_weekends']) ? 1 : 0;
  $time_format   = in_array($_POST['time_format'] ?? '', ['12h', '24h']) ? $_POST['time_format'] : '24h';

  if (strlen($full_name) < 3) {
    flashSet('error', 'Full name is too short.');
    header("Location: settings.php" . ($ret_scroll > 0 ? "?ret=$ret_scroll" : ""));
    exit;
  } elseif ($required_hrs < 50) {
    flashSet('error', 'Required hours must be at least 50.');
    header("Location: settings.php" . ($ret_scroll > 0 ? "?ret=$ret_scroll" : ""));
    exit;
  } elseif ($new_password && $new_password !== $confirm_pass) {
    flashSet('error', "Passwords don't match.");
    header("Location: settings.php" . ($ret_scroll > 0 ? "?ret=$ret_scroll" : ""));
    exit;
  } elseif ($new_password && strlen($new_password) < 6) {
    flashSet('error', 'New password must be at least 6 characters.');
    header("Location: settings.php" . ($ret_scroll > 0 ? "?ret=$ret_scroll" : ""));
    exit;
  } else {
    $updates = [];
    $params = [];
    if ($full_name    !== $user['full_name']) {
      $updates[] = "full_name = ?";
      $params[] = $full_name;
    }
    if ($required_hrs != $user['required_hours']) {
      $updates[] = "required_hours = ?";
      $params[] = $required_hrs;
    }
    if ($cal_view     !== ($user['cal_view'] ?? 'scroll')) {
      $updates[] = "cal_view = ?";
      $params[] = $cal_view;
    }
    if ($work_weekends != intval($user['work_weekends'] ?? 0)) {
      $updates[] = "work_weekends = ?";
      $params[] = $work_weekends;
    }
    if ($time_format !== ($user['time_format'] ?? '24h')) {
      $updates[] = "time_format = ?";
      $params[] = $time_format;
    }
    if ($new_password) {
      $updates[] = "password = ?";
      $params[]  = password_hash($new_password, PASSWORD_DEFAULT);
    }
    $cal_view_changed = $cal_view !== ($user['cal_view'] ?? 'scroll');
    if (!empty($updates)) {
      $params[] = $user['id'];
      $pdo->prepare("UPDATE users SET " . implode(', ', $updates) . " WHERE id = ?")->execute($params);
      flashSet('success', 'Settings updated successfully.');
    } else {
      flashSet('info', 'No changes were made.');
    }
    header("Location: " . ($cal_view_changed ? "index.php#cal-section" : "index.php"));
    exit;
  }
}

$user = getCurrentUser($pdo);
?>
<!DOCTYPE html>
<html lang="en">

<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>OJT Calcu — Settings</title>
  <link rel="stylesheet" href="styles1.css?v=1.2">
  <link rel="stylesheet" href="loading.css?v=1.2">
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
      <div class="ojt-loader-title">Settings</div>
      <div class="ojt-loader-status" id="ojt-loader-status">Loading…</div>
    </div>
  </div>
  <div id="ojt-page-bar"></div>
  <script>
    document.addEventListener('DOMContentLoaded', function() {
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
  </script>

  <?php include 'toast.php'; ?>

  <div class="lh-wrap">

    <!-- Page header -->
    <div class="lh-page-header">
      <a href="index.php<?= $ret_scroll > 0 ? '?scroll=' . $ret_scroll : '' ?>" class="lh-back-btn">
        <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round">
          <polyline points="15 18 9 12 15 6" />
        </svg>
        Dashboard
      </a>
      <div class="lh-page-title-wrap">
        <div class="lh-page-icon">⚙️</div>
        <div>
          <div class="lh-eyebrow">Account</div>
          <h1 class="lh-title">Settings</h1>
        </div>
      </div>
    </div>

    <!-- ── Feedback link card ── -->
    <a href="feedback.php" class="lh-card feedback-link-card">
      <div class="flc-left">
        <div class="lh-section-heading" style="margin-bottom:4px;">
          <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round">
            <path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z" />
          </svg>
          Feedback &amp; Bug Reports
        </div>
        <div class="lh-section-desc" style="margin:0;">Found a bug or have a suggestion? Click here.</div>
      </div>
    </a>

    <form method="post" id="settings-form">
      <?= csrfField() ?>

      <!-- ── Profile card ── -->
      <div class="lh-card">
        <div class="lh-section-heading">
          <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round">
            <path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2" />
            <circle cx="12" cy="7" r="4" />
          </svg>
          Profile
        </div>
        <div class="lh-field-group">
          <div class="lh-field-label">Full Name</div>
          <input type="text" id="full_name" name="full_name" class="lh-text-input" value="<?= htmlspecialchars($user['full_name']) ?>" required>
        </div>
        <div class="lh-field-group" style="margin-top:12px;">
          <div class="lh-field-label">Required OJT Hours</div>
          <input type="number" id="required_hours" name="required_hours" class="lh-text-input" step="0.5" min="50" value="<?= $user['required_hours'] ?>" required>
        </div>
      </div>

      <!-- ── Password card ── -->
      <div class="lh-card">
        <div class="lh-section-heading">
          <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round">
            <rect x="3" y="11" width="18" height="11" rx="2" ry="2" />
            <path d="M7 11V7a5 5 0 0 1 10 0v4" />
          </svg>
          Change Password
        </div>
        <div class="lh-field-group">
          <div class="lh-field-label">New Password <span style="opacity:.55; font-size:0.9em;">(leave blank to keep current)</span></div>
          <div class="lh-pw-wrap">
            <input type="password" id="new_password" name="new_password" class="lh-text-input" minlength="6" placeholder="min. 6 characters">
            <button type="button" class="lh-pw-toggle" onclick="togglePw('new_password',this)" aria-label="Show/hide">
              <svg class="pw-icon-show" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round">
                <path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z" />
                <circle cx="12" cy="12" r="3" />
              </svg>
              <svg class="pw-icon-hide" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" style="display:none;">
                <path d="M17.94 17.94A10.07 10.07 0 0112 20c-7 0-11-8-11-8a18.45 18.45 0 015.06-5.94" />
                <path d="M9.9 4.24A9.12 9.12 0 0112 4c7 0 11 8 11 8a18.5 18.5 0 01-2.16 3.19" />
                <line x1="1" y1="1" x2="23" y2="23" />
              </svg>
            </button>
          </div>
        </div>
        <div class="lh-field-group" style="margin-top:12px;">
          <div class="lh-field-label">Confirm New Password</div>
          <div class="lh-pw-wrap">
            <input type="password" id="confirm_password" name="confirm_password" class="lh-text-input" placeholder="repeat new password">
            <button type="button" class="lh-pw-toggle" onclick="togglePw('confirm_password',this)" aria-label="Show/hide">
              <svg class="pw-icon-show" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round">
                <path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z" />
                <circle cx="12" cy="12" r="3" />
              </svg>
              <svg class="pw-icon-hide" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" style="display:none;">
                <path d="M17.94 17.94A10.07 10.07 0 0112 20c-7 0-11-8-11-8a18.45 18.45 0 015.06-5.94" />
                <path d="M9.9 4.24A9.12 9.12 0 0112 4c7 0 11 8 11 8a18.5 18.5 0 01-2.16 3.19" />
                <line x1="1" y1="1" x2="23" y2="23" />
              </svg>
            </button>
          </div>
        </div>
      </div>

      <!-- ── Work Schedule card ── -->
      <div class="lh-card">
        <div class="lh-section-heading">
          <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round">
            <rect x="3" y="4" width="18" height="18" rx="2" ry="2" />
            <line x1="16" y1="2" x2="16" y2="6" />
            <line x1="8" y1="2" x2="8" y2="6" />
            <line x1="3" y1="10" x2="21" y2="10" />
          </svg>
          Work Schedule
        </div>
        <div class="lh-toggle-row">
          <div class="ww-toggle-wrap" id="wwWrap">
            <input type="checkbox" id="work_weekends" name="work_weekends" value="1" <?= intval($user['work_weekends'] ?? 0) ? 'checked' : '' ?> style="display:none;">
            <div class="ww-track" id="wwTrack" onclick="var cb=document.getElementById('work_weekends');cb.checked=!cb.checked;document.getElementById('wwWrap').classList.toggle('ww-on',cb.checked);">
              <div class="ww-thumb"></div>
            </div>
          </div>
          <div>
            <div class="lh-toggle-label">I work on weekends</div>
            <div class="lh-toggle-desc">Saturdays &amp; Sundays count toward your estimated completion date.</div>
          </div>
        </div>
      </div>

      <!-- ── Time Format card ── -->
      <div class="lh-card">
        <div class="lh-section-heading">
          <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round">
            <circle cx="12" cy="12" r="10" />
            <polyline points="12 6 12 12 16 14" />
          </svg>
          Time Format
        </div>
        <div class="lh-section-desc">How times are displayed in the clock picker and time logs.</div>
        <div class="time-fmt-options">
          <label class="time-fmt-card">
            <input type="radio" name="time_format" value="12h" <?= (($user['time_format'] ?? '24h') === '12h') ? 'checked' : '' ?> onchange="syncTimeFmt(this)">
            <div class="time-fmt-preview">
              <span class="tfp-time">3:45</span>
              <span class="tfp-ampm">PM</span>
            </div>
            <div class="time-fmt-label">12-hour</div>
            <div class="time-fmt-desc">AM / PM format</div>
          </label>
          <label class="time-fmt-card">
            <input type="radio" name="time_format" value="24h" <?= (($user['time_format'] ?? '24h') === '24h') ? 'checked' : '' ?> onchange="syncTimeFmt(this)">
            <div class="time-fmt-preview">
              <span class="tfp-time">15:45</span>
            </div>
            <div class="time-fmt-label">24-hour</div>
            <div class="time-fmt-desc">Military / 24h format</div>
          </label>
        </div>
      </div>

      <!-- ── Calendar View card ── -->
      <div class="lh-card">
        <div class="lh-section-heading">
          <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round">
            <rect x="3" y="4" width="18" height="18" rx="2" ry="2" />
            <line x1="16" y1="2" x2="16" y2="6" />
            <line x1="8" y1="2" x2="8" y2="6" />
            <line x1="3" y1="10" x2="21" y2="10" />
          </svg>
          Calendar View
        </div>
        <div class="lh-section-desc">How your time log calendar is displayed on the dashboard.</div>
        <div class="cal-view-options">
          <label class="cal-view-card">
            <input type="radio" name="cal_view" value="scroll" <?= (($user['cal_view'] ?? 'scroll') === 'scroll') ? 'checked' : '' ?>>
            <div class="cal-view-preview">
              <div class="cvp-month"></div>
              <div class="cvp-month"></div>
              <div class="cvp-month"></div>
            </div>
            <div class="cal-view-label">Scroll</div>
            <div class="cal-view-desc">All months stacked</div>
          </label>
          <label class="cal-view-card">
            <input type="radio" name="cal_view" value="paged" <?= (($user['cal_view'] ?? 'scroll') === 'paged') ? 'checked' : '' ?>>
            <div class="cal-view-preview cvp-paged-wrap">
              <div class="cvp-nav-row"><span class="cvp-arrow">‹</span><span class="cvp-month-label">Jan</span><span class="cvp-arrow">›</span></div>
              <div class="cvp-month cvp-single"></div>
            </div>
            <div class="cal-view-label">Paged</div>
            <div class="cal-view-desc">One month at a time</div>
          </label>
          <label class="cal-view-card">
            <input type="radio" name="cal_view" value="heatmap" <?= (($user['cal_view'] ?? 'scroll') === 'heatmap') ? 'checked' : '' ?>>
            <div class="cal-view-preview cvp-heatmap-wrap">
              <?php for ($i = 0; $i < 35; $i++): ?>
                <span class="cvp-dot" style="opacity:<?= [0.15, 0.4, 0.7, 1.0][array_rand([0, 1, 2, 3])] ?>"></span>
              <?php endfor; ?>
            </div>
            <div class="cal-view-label">Heatmap</div>
            <div class="cal-view-desc">Compact dot grid</div>
          </label>
        </div>
      </div>

      <!-- ── Action buttons ── -->
      <div class="lh-btn-row">
        <button type="submit" class="lh-btn-primary">
          <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round">
            <polyline points="20 6 9 17 4 12" />
          </svg>
          Save Changes
        </button>
        <a href="index.php<?= $ret_scroll > 0 ? '?scroll=' . $ret_scroll : '' ?>" class="lh-btn-cancel">Cancel</a>
      </div>

    </form>
  </div><!-- /lh-wrap -->

  <style>
    /* ── Shared layout (same as log-hours / edit-log) ─────────── */
    .lh-wrap {
      max-width: 560px;
      margin: 0 auto;
      padding: 24px 16px 60px;
      display: flex;
      flex-direction: column;
      gap: 14px;
    }

    .lh-back-btn {
      display: inline-flex;
      align-items: center;
      gap: 5px;
      font-size: 0.75rem;
      color: var(--text-muted);
      text-decoration: none;
      padding: 5px 0;
      transition: color 0.15s;
    }

    .lh-back-btn:hover {
      color: var(--accent);
    }

    .lh-page-title-wrap {
      display: flex;
      align-items: center;
      gap: 14px;
      margin-top: 10px;
    }

    .lh-page-icon {
      font-size: 2rem;
      line-height: 1;
    }

    .lh-eyebrow {
      font-size: 0.62rem;
      text-transform: uppercase;
      letter-spacing: 0.1em;
      color: var(--accent);
      font-weight: 600;
      margin-bottom: 2px;
    }

    .lh-title {
      font-size: 1.45rem;
      font-weight: 700;
      color: var(--text);
      font-family: var(--font-head, inherit);
      margin: 0;
      line-height: 1.1;
    }

    .lh-card {
      background: var(--surface);
      border: 1px solid var(--border2);
      border-radius: 18px;
      padding: 20px 22px;
      box-shadow: var(--shadow-sm);
      display: flex;
      flex-direction: column;
      gap: 0;
      margin-bottom: 16px;
    }

    .lh-field-group {
      display: flex;
      flex-direction: column;
      gap: 5px;
    }

    .lh-field-label {
      font-size: 0.62rem;
      text-transform: uppercase;
      letter-spacing: 0.06em;
      color: var(--text-light);
      font-weight: 500;
    }

    .lh-btn-row {
      display: flex;
      gap: 8px;
      flex-wrap: wrap;
    }

    .lh-btn-primary {
      display: inline-flex;
      align-items: center;
      gap: 6px;
      background: var(--accent);
      color: var(--on-accent);
      border: none;
      border-radius: 10px;
      padding: 10px 18px;
      font-size: 0.85rem;
      font-weight: 700;
      font-family: var(--font-body);
      cursor: pointer;
      box-shadow: 0 3px 10px color-mix(in srgb, var(--accent) 35%, transparent);
      transition: filter 0.15s, transform 0.15s;
    }

    .lh-btn-primary:hover {
      filter: brightness(1.08);
      transform: translateY(-1px);
    }

    .lh-btn-cancel {
      display: inline-flex;
      align-items: center;
      padding: 10px 16px;
      border-radius: 10px;
      font-size: 0.82rem;
      font-weight: 600;
      font-family: var(--font-body);
      color: var(--text-muted);
      text-decoration: none;
      border: 1.5px solid var(--border2);
      background: var(--surface2);
      transition: all 0.15s;
    }

    .lh-btn-cancel:hover {
      color: var(--text);
      border-color: var(--border);
      background: var(--surface);
    }

    /* ── Section heading ──────────────────────────────────────── */
    .lh-section-heading {
      display: flex;
      align-items: center;
      gap: 7px;
      font-size: 0.62rem;
      text-transform: uppercase;
      letter-spacing: 0.1em;
      color: var(--text-light);
      font-weight: 600;
      margin-bottom: 14px;
    }

    .lh-section-heading svg {
      color: var(--accent);
      flex-shrink: 0;
    }

    .lh-section-desc {
      font-size: 0.78rem;
      color: var(--text-muted);
      margin-bottom: 14px;
      line-height: 1.5;
      margin-top: -8px;
    }

    /* ── Text input ───────────────────────────────────────────── */
    .lh-text-input {
      width: 100%;
      box-sizing: border-box;
      background: var(--surface2);
      border: 1.5px solid var(--border2);
      border-radius: 10px;
      padding: 10px 13px;
      font-size: 0.92rem;
      color: var(--text);
      font-family: var(--font-body);
      transition: border-color 0.2s;
    }

    .lh-text-input:focus {
      outline: none;
      border-color: var(--accent);
    }

    /* ── Password wrap ────────────────────────────────────────── */
    .lh-pw-wrap {
      position: relative;
      display: flex;
      align-items: center;
    }

    .lh-pw-wrap .lh-text-input {
      padding-right: 42px;
    }

    .lh-pw-toggle {
      position: absolute;
      right: 10px;
      background: none;
      border: none;
      padding: 4px;
      cursor: pointer;
      color: var(--text-light);
      line-height: 0;
      transition: color 0.15s;
    }

    .lh-pw-toggle:hover {
      color: var(--accent);
      box-shadow: none;
      transform: none;
    }

    /* ── Toggle row (weekend) ─────────────────────────────────── */
    .lh-toggle-row {
      display: flex;
      align-items: center;
      gap: 14px;
    }

    .lh-toggle-label {
      font-size: 0.88rem;
      font-weight: 600;
      color: var(--text);
    }

    .lh-toggle-desc {
      font-size: 0.72rem;
      color: var(--text-light);
      margin-top: 2px;
      line-height: 1.45;
    }

    .ww-toggle-wrap {
      flex-shrink: 0;
    }

    .ww-track {
      width: 44px;
      height: 24px;
      border-radius: 12px;
      background: var(--border2);
      border: 1px solid var(--border);
      position: relative;
      cursor: pointer;
      transition: background 0.2s, border-color 0.2s;
    }

    .ww-thumb {
      position: absolute;
      top: 3px;
      left: 3px;
      width: 16px;
      height: 16px;
      border-radius: 50%;
      background: #fff;
      box-shadow: 0 1px 3px rgba(0, 0, 0, .25);
      transition: transform 0.2s;
    }

    .ww-on .ww-track {
      background: var(--accent);
      border-color: var(--accent);
    }

    .ww-on .ww-thumb {
      transform: translateX(20px);
    }

    /* ── Time format cards ────────────────────────────────────── */
    .time-fmt-options {
      display: grid;
      grid-template-columns: 1fr 1fr;
      gap: 10px;
    }

    .time-fmt-card {
      display: flex;
      flex-direction: column;
      align-items: center;
      gap: 8px;
      padding: 14px 10px;
      border: 2px solid var(--border2);
      border-radius: 14px;
      cursor: pointer;
      transition: all 0.18s;
      background: var(--surface2);
      text-align: center;
    }

    .time-fmt-card:has(input:checked) {
      border-color: var(--accent);
      background: var(--accent-lt);
    }

    .time-fmt-card input[type="radio"] {
      display: none;
    }

    .time-fmt-preview {
      width: 100%;
      height: 52px;
      background: var(--surface);
      border-radius: 9px;
      border: 1px solid var(--border);
      display: flex;
      align-items: center;
      justify-content: center;
      gap: 4px;
    }

    .tfp-time {
      font-size: 1.25rem;
      font-weight: 700;
      color: var(--text);
      font-variant-numeric: tabular-nums;
      font-family: var(--font-head, var(--font-body));
    }

    .tfp-ampm {
      font-size: 0.75rem;
      font-weight: 700;
      color: var(--accent);
      margin-top: 2px;
    }

    .time-fmt-label {
      font-size: 0.82rem;
      font-weight: 600;
      color: var(--text);
    }

    .time-fmt-card:has(input:checked) .time-fmt-label {
      color: var(--accent-dk);
    }

    .time-fmt-desc {
      font-size: 0.68rem;
      color: var(--text-light);
      line-height: 1.4;
    }

    /* ── Calendar view cards ──────────────────────────────────── */
    .cal-view-options {
      display: grid;
      grid-template-columns: repeat(3, 1fr);
      gap: 10px;
    }

    .cal-view-card {
      display: flex;
      flex-direction: column;
      align-items: center;
      gap: 8px;
      padding: 14px 10px;
      border: 2px solid var(--border2);
      border-radius: 14px;
      cursor: pointer;
      transition: all 0.18s;
      background: var(--surface2);
      text-align: center;
    }

    .cal-view-card:has(input:checked) {
      border-color: var(--accent);
      background: var(--accent-lt);
    }

    .cal-view-card input[type="radio"] {
      display: none;
    }

    .cal-view-preview {
      width: 100%;
      height: 64px;
      background: var(--surface);
      border-radius: 8px;
      border: 1px solid var(--border);
      overflow: hidden;
      display: flex;
      flex-direction: column;
      gap: 4px;
      padding: 6px;
      box-sizing: border-box;
    }

    .cvp-month {
      height: 12px;
      background: var(--border2);
      border-radius: 3px;
      opacity: 0.5;
      flex-shrink: 0;
    }

    .cvp-paged-wrap {
      flex-direction: column;
      gap: 4px;
    }

    .cvp-nav-row {
      display: flex;
      align-items: center;
      justify-content: space-between;
      padding: 0 2px;
    }

    .cvp-arrow {
      font-size: 1rem;
      font-weight: 700;
      color: var(--accent);
      line-height: 1;
    }

    .cvp-month-label {
      font-size: 0.58rem;
      color: var(--text-muted);
      font-weight: 600;
      letter-spacing: 0.05em;
    }

    .cvp-single {
      height: 32px;
      opacity: 0.4;
    }

    .cvp-heatmap-wrap {
      display: grid !important;
      grid-template-columns: repeat(7, 1fr);
      gap: 2px;
      padding: 7px !important;
      flex-direction: unset !important;
    }

    .cvp-dot {
      display: block;
      width: 100%;
      aspect-ratio: 1;
      background: var(--accent);
      border-radius: 2px;
    }

    .cal-view-label {
      font-size: 0.78rem;
      font-weight: 600;
      color: var(--text);
    }

    .cal-view-card:has(input:checked) .cal-view-label {
      color: var(--accent-dk);
    }

    .cal-view-desc {
      font-size: 0.65rem;
      color: var(--text-light);
      line-height: 1.4;
    }

    /* ── Feedback link card ──────────────────────────────────── */
    .feedback-link-card {
      text-decoration: none;
      display: flex;
      align-items: start;
      justify-content: space-between;
      border-color: color-mix(in srgb, var(--accent) 30%, var(--border2));
      transition: border-color 0.18s, box-shadow 0.18s, transform 0.15s;
      cursor: pointer;
    }

    .feedback-link-card:hover {
      border-color: var(--accent);
      box-shadow: 0 4px 16px color-mix(in srgb, var(--accent) 18%, transparent);
      transform: translateY(-1px);
    }

    .flc-left {
      flex: 1;
      min-width: 0;
    }

    .flc-arrow {
      color: var(--text-light);
      flex-shrink: 0;
      margin-left: 10px;
      transition: color 0.15s, transform 0.15s;
    }

    .feedback-link-card:hover .flc-arrow {
      color: var(--accent);
      transform: translateX(2px);
    }

    @media (max-width: 500px) {
      .lh-wrap {
        padding: 16px 12px 60px;
      }

      .cal-view-options {
        grid-template-columns: repeat(3, 1fr);
        gap: 8px;
      }

      .cal-view-card {
        padding: 10px 6px;
      }
    }
  </style>

  <!-- ── Unsaved-changes guard ── -->
  <script>
    (function() {
      var form = document.querySelector('.form-card form');
      var cancelBtn = document.querySelector('a.btn-secondary[href]');
      var backLink = document.querySelector('.nav-links a[href]');
      var dirty = false;

      /* Snapshot every serialisable field */
      function snapshot() {
        return new FormData(form);
      }

      function formDataEqual(a, b) {
        var ka = Array.from(a.entries()).map(function(e) {
          return e[0] + '=' + e[1];
        }).sort().join('&');
        var kb = Array.from(b.entries()).map(function(e) {
          return e[0] + '=' + e[1];
        }).sort().join('&');
        return ka === kb;
      }

      var original = snapshot();

      /* Mark dirty on any input change */
      form.addEventListener('input', function() {
        dirty = !formDataEqual(snapshot(), original);
      });
      form.addEventListener('change', function() {
        dirty = !formDataEqual(snapshot(), original);
      });

      /* Clear dirty flag when the form is actually submitted */
      form.addEventListener('submit', function() {
        dirty = false;
      });

      /* Browser back / close / navigate away */
      window.addEventListener('beforeunload', function(e) {
        if (!dirty) return;
        e.preventDefault();
        e.returnValue = 'You have unsaved changes. Are you sure you want to leave?';
        return e.returnValue;
      });

      /* "← Dashboard" back link */
      if (backLink) {
        backLink.addEventListener('click', function(e) {
          if (!dirty) return;
          e.preventDefault();
          var dest = backLink.getAttribute('href');
          if (confirm('You have unsaved changes. Leave without saving?')) {
            dirty = false;
            window.location.href = dest;
          }
        });
      }

      /* Cancel button */
      if (cancelBtn) {
        cancelBtn.addEventListener('click', function(e) {
          if (!dirty) return;
          e.preventDefault();
          var dest = cancelBtn.getAttribute('href');
          if (confirm('You have unsaved changes. Leave without saving?')) {
            dirty = false;
            window.location.href = dest;
          }
        });
      }
    })();
  </script>

  <!-- Theme Switcher -->
  <div class="theme-fab" id="themeFab">
    <div class="theme-panel" id="themePanel">
      <div class="theme-panel-title">Choose Theme</div>
      <div class="theme-list">
        <button class="theme-option" data-theme="light" onclick="setTheme('light')"><span class="theme-swatch" style="background:#f5f3ef;border-color:#e2ddd6;"></span> Light</button>
        <button class="theme-option" data-theme="dark" onclick="setTheme('dark')"><span class="theme-swatch" style="background:#1c1c1c;border-color:#333;"></span> Dark</button>
        <button class="theme-option" data-theme="midnight" onclick="setTheme('midnight')"><span class="theme-swatch" style="background:#131929;border-color:#253550;"></span> Midnight</button>
        <button class="theme-option" data-theme="forest" onclick="setTheme('forest')"><span class="theme-swatch" style="background:#121f14;border-color:#274029;"></span> Forest</button>
        <button class="theme-option" data-theme="rose" onclick="setTheme('rose')"><span class="theme-swatch" style="background:#fff0f3;border-color:#f9b8c4;"></span> Rose</button>
        <button class="theme-option" data-theme="slate" onclick="setTheme('slate')"><span class="theme-swatch" style="background:#e8eef5;border-color:#94a3b8;"></span> Slate</button>
        <button class="theme-option" data-theme="sunset" onclick="setTheme('sunset')"><span class="theme-swatch" style="background:#231507;border-color:#4f3018;"></span> Sunset</button>
        <button class="theme-option" data-theme="arctic" onclick="setTheme('arctic')"><span class="theme-swatch" style="background:#e5f3fd;border-color:#90c4ec;"></span> Arctic</button>
        <button class="theme-option" data-theme="lavender" onclick="setTheme('lavender')"><span class="theme-swatch" style="background:#ede9fe;border-color:#c4b5fd;"></span> Lavender</button>
        <button class="theme-option" data-theme="mocha" onclick="setTheme('mocha')"><span class="theme-swatch" style="background:#2d201d;border-color:#503830;"></span> Mocha</button>
        <button class="theme-option" data-theme="mono" onclick="setTheme('mono')"><span class="theme-swatch" style="background:#ffffff;border-color:#000000;"></span> Mono</button>
        <button class="theme-option" data-theme="mono-black" onclick="setTheme('mono-black')"><span class="theme-swatch" style="background:#1c1c1c;border-color:#ffffff;"></span> Mono (Black)</button>
      </div>
    </div>
    <button class="theme-fab-btn" onclick="toggleThemePanel()" title="Change theme">🎨</button>
  </div>
  <script>
    (function() {
      var s = localStorage.getItem('ojt-theme') || 'light';
      document.documentElement.setAttribute('data-theme', s);
      document.querySelectorAll('.theme-option').forEach(function(b) {
        b.classList.toggle('active', b.dataset.theme === s);
      });
    })();
    // Sync weekend toggle visual on load
    (function() {
      var cb = document.getElementById('work_weekends');
      if (cb && cb.checked) document.getElementById('wwWrap').classList.add('ww-on');
    })();

    // Global time format sync function
    window.syncTimeFormat = function(newFormat) {
      localStorage.setItem('ojt-time-format', newFormat);
      // Try to notify other pages
      if (typeof ojtCpSetFormat === 'function') ojtCpSetFormat(newFormat);
      if (typeof ojtRefreshAllDisplays === 'function') ojtRefreshAllDisplays(newFormat);
    };

    // Sync time format selection to localStorage so clock picker picks it up immediately
    function syncTimeFmt(radio) {
      var newFormat = radio.value;
      localStorage.setItem('ojt-time-format', newFormat);

      // If there are any time inputs on the page, refresh them
      if (typeof ojtRefreshAllDisplays === 'function') {
        ojtRefreshAllDisplays(newFormat);
      }

      // Update clock picker format if it exists
      if (typeof ojtCpSetFormat === 'function') {
        ojtCpSetFormat(newFormat);
      }

      // Show visual feedback
      var selectedCard = radio.closest('.time-fmt-card');
      if (selectedCard) {
        selectedCard.style.transform = 'scale(0.98)';
        setTimeout(function() {
          selectedCard.style.transform = '';
        }, 150);
      }
    }

    // Add change listeners to all time format radios
    document.querySelectorAll('input[name="time_format"]').forEach(function(radio) {
      radio.addEventListener('change', function() {
        syncTimeFmt(this);
      });
    });

    // Always sync the server (DB) value into localStorage so all pages stay
    // consistent even when the user logs in on a new device or clears storage.
    (function() {
      var serverFmt = '<?= htmlspecialchars($user['time_format'] ?? '24h') ?>';
      localStorage.setItem('ojt-time-format', serverFmt);
      // Reflect the server value in the radio buttons
      var selectedRadio = document.querySelector('input[name="time_format"][value="' + serverFmt + '"]');
      if (selectedRadio) selectedRadio.checked = true;
    })();

    // Listen for storage events (changes from other tabs)
    window.addEventListener('storage', function(e) {
      if (e.key === 'ojt-time-format') {
        // Update radio selection if needed
        var radio = document.querySelector('input[name="time_format"][value="' + e.newValue + '"]');
        if (radio) radio.checked = true;
      }
    });

    function setTheme(t) {
      document.documentElement.setAttribute('data-theme', t);
      localStorage.setItem('ojt-theme', t);
      document.querySelectorAll('.theme-option').forEach(function(b) {
        b.classList.toggle('active', b.dataset.theme === t);
      });
    }

    function toggleThemePanel() {
      document.getElementById('themePanel').classList.toggle('open');
    }
    document.addEventListener('click', function(e) {
      var f = document.getElementById('themeFab');
      if (f && !f.contains(e.target)) document.getElementById('themePanel').classList.remove('open');
    });

    function togglePw(id, btn) {
      var inp = document.getElementById(id);
      var showing = inp.type === 'text';
      inp.type = showing ? 'password' : 'text';
      btn.querySelector('.pw-icon-show').style.display = showing ? '' : 'none';
      btn.querySelector('.pw-icon-hide').style.display = showing ? 'none' : '';
    }
  </script>
</body>

</html>