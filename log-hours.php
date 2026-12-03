<?php
require 'config.php';
requireLogin();

$user = getCurrentUser($pdo);

$pre_fill_date = date('Y-m-d');
$ret_scroll = intval($_GET['ret'] ?? 0);

// Pre-fill from calendar click (?prefill=YYYY-MM-DD)
if (isset($_GET['prefill'])) {
  $pf = $_GET['prefill'];
  if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $pf)) $pre_fill_date = $pf;
}

// Pre-fill from last_date param (advance to next weekday)
if (isset($_GET['last_date'])) {
  $last = $_GET['last_date'];
  if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $last)) {
    $next = date('Y-m-d', strtotime($last . ' +1 day'));
    // Advance past weekends regardless of whether the date is in the future
    while (in_array(date('N', strtotime($next)), [6, 7])) {
      $next = date('Y-m-d', strtotime($next . ' +1 day'));
    }
    $pre_fill_date = $next;
  }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  verifyCsrf();

  // ── Single entry ──
  if (isset($_POST['single_submit']) && !isset($_POST['mark_absent'])) {
    $log_date = trim($_POST['log_date'] ?? '');
    $hrs_part = intval($_POST['hours']   ?? 0);
    $min_part = intval($_POST['minutes'] ?? 0);
    $hours    = round($hrs_part + ($min_part / 60), 4);
    $remarks  = trim($_POST['remarks']   ?? '');
    $time_in     = preg_match('/^\d{2}:\d{2}$/', trim($_POST['time_in']  ?? '')) ? trim($_POST['time_in'])  : null;
    $time_out    = preg_match('/^\d{2}:\d{2}$/', trim($_POST['time_out'] ?? '')) ? trim($_POST['time_out']) : null;
    $lunch_start = preg_match('/^\d{2}:\d{2}$/', trim($_POST['lunch_start'] ?? '')) ? trim($_POST['lunch_start']) : null;
    $lunch_end   = preg_match('/^\d{2}:\d{2}$/', trim($_POST['lunch_end']   ?? '')) ? trim($_POST['lunch_end'])   : null;
    // Multiple breaks: each break is [start, end]
    $breaks_raw = $_POST['breaks'] ?? [];
    $breaks = [];
    foreach ($breaks_raw as $b) {
      $bs = preg_match('/^\d{2}:\d{2}$/', trim($b['start'] ?? '')) ? trim($b['start']) : null;
      $be = preg_match('/^\d{2}:\d{2}$/', trim($b['end']   ?? '')) ? trim($b['end'])   : null;
      if ($bs || $be) $breaks[] = ['start' => $bs, 'end' => $be];
    }
    $breaks_json = empty($breaks) ? null : json_encode($breaks);
    $is_partial = ($time_in !== null && $time_out === null);
    // Force hours=0 for partial logs (time_in only) so they don't count as 8h
    if ($is_partial) {
      $hours = 0;
    }

    if (!validLogDate($log_date)) {
      flashSet('error', 'Invalid date.');
    } elseif ($hrs_part < 0 || $hrs_part > 24 || $min_part < 0 || $min_part > 59) {
      flashSet('error', 'Hours must be 0–24, minutes must be 0–59.');
    } elseif ($hours <= 0 && !$is_partial) {
      flashSet('error', 'Please enter at least some time worked (or set Time In to save a partial log).');
    } else {
      $stmt = $pdo->prepare("SELECT id FROM time_logs WHERE user_id = ? AND log_date = ?");
      $stmt->execute([$user['id'], $log_date]);
      if ($stmt->fetch()) {
        flashSet('error', "Already logged for $log_date.");
      } else {
        $stmt = $pdo->prepare("INSERT INTO time_logs (user_id, log_date, hours, remarks, time_in, time_out, lunch_start, lunch_end, breaks_json) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)");
        $stmt->execute([$user['id'], $log_date, $hours, $remarks, $time_in, $time_out, $lunch_start, $lunch_end, $breaks_json]);

        // Advance to next weekday for prefill (used in redirect)
        $next = date('Y-m-d', strtotime($log_date . ' +1 day'));
        while (date('N', strtotime($next)) >= 6 && $next <= date('Y-m-d'))
          $next = date('Y-m-d', strtotime($next . ' +1 day'));

        flashSet('success', "Log saved for $log_date.");
        header("Location: index.php#day-$log_date");
        exit;
      }
    }
    header("Location: log-hours.php?prefill=" . urlencode($log_date) . ($ret_scroll > 0 ? "&ret=$ret_scroll" : ""));
    exit;
  }

  // ── Mark absent ──
  if (isset($_POST['mark_absent'])) {
    $log_date = trim($_POST['log_date'] ?? '');
    if (validLogDate($log_date)) {
      $stmt = $pdo->prepare("SELECT id FROM time_logs WHERE user_id = ? AND log_date = ?");
      $stmt->execute([$user['id'], $log_date]);
      if (!$stmt->fetch()) {
        $stmt = $pdo->prepare("INSERT INTO time_logs (user_id, log_date, hours, remarks) VALUES (?, ?, 0, ?)");
        $stmt->execute([$user['id'], $log_date, 'No duty']);
        flashSet('success', "Marked as no duty for $log_date.");
        header("Location: index.php#day-$log_date");
        exit;
      } else {
        flashSet('error', 'Already logged for that date.');
      }
    }
    header("Location: log-hours.php?prefill=" . urlencode($log_date) . ($ret_scroll > 0 ? "&ret=$ret_scroll" : ""));
    exit;
  }

  // ── Bulk entry ──
  if (isset($_POST['bulk_submit'])) {
    $start        = trim($_POST['bulk_start']    ?? '');
    $end          = trim($_POST['bulk_end']      ?? '');
    $default_hrs  = floatval($_POST['default_hours'] ?? 8);
    $excluded_days = array_map('intval', $_POST['exclude_days'] ?? []);

    if (!validLogDate($start) || !validLogDate($end)) {
      flashSet('error', 'Invalid date range.');
    } elseif (strtotime($start) > strtotime($end)) {
      flashSet('error', 'Start date must be before or equal to end date.');
    } elseif ((strtotime($end) - strtotime($start)) / 86400 > 366) {
      flashSet('error', 'Bulk range is limited to 1 year.');
    } elseif ($default_hrs <= 0 || $default_hrs > 24) {
      flashSet('error', 'Hours per day must be between 0.5 and 24.');
    } elseif (count($excluded_days) >= 7) {
      flashSet('error', 'You cannot exclude all days.');
    } else {
      $bulk_success = 0;
      $current = $start;
      $ins = $pdo->prepare("INSERT IGNORE INTO time_logs (user_id, log_date, hours, remarks) VALUES (?, ?, ?, ?)");
      while ($current <= $end) {
        if (!in_array(intval(date('N', strtotime($current))), $excluded_days)) {
          $ins->execute([$user['id'], $current, $default_hrs, 'Regular duty']);
          $bulk_success += $ins->rowCount();
        }
        $current = date('Y-m-d', strtotime($current . ' +1 day'));
      }
      if ($bulk_success > 0) {
        flashSet('success', "Added $bulk_success day(s) via bulk entry.");
        header("Location: index.php");
        exit;
      } else {
        flashSet('error', 'No new days added - all already logged or no weekdays in that range.');
      }
    }
    header("Location: log-hours.php" . ($ret_scroll > 0 ? "?ret=$ret_scroll" : ""));
    exit;
  }
}
?>
<!DOCTYPE html>
<html lang="en">

<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>OJT Calcu - Log Hours</title>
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
      <div class="ojt-loader-title">Log Hours</div>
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
        <div class="lh-page-icon">⏱️</div>
        <div>
          <div class="lh-eyebrow">Single Entry</div>
          <h1 class="lh-title">Log One Day</h1>
        </div>
      </div>
    </div>

    <!-- ── Single Entry Card ── -->
    <div class="lh-card">
      <form method="post">
        <?= csrfField() ?>

        <!-- Date + Hours + Minutes -->
        <div class="lh-field-grid">
          <div class="lh-field-group lh-field-date">
            <div class="lh-field-label">Date</div>
            <div class="lh-input-wrap lh-input-date">
              <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round">
                <rect x="3" y="4" width="18" height="18" rx="2" ry="2" />
                <line x1="16" y1="2" x2="16" y2="6" />
                <line x1="8" y1="2" x2="8" y2="6" />
                <line x1="3" y1="10" x2="21" y2="10" />
              </svg>
              <input type="date" id="log_date" name="log_date" value="<?= htmlspecialchars($pre_fill_date) ?>" required>
            </div>
          </div>
          <div class="lh-field-group">
            <div class="lh-field-label">Hours</div>
            <input type="number" id="hours" name="hours" class="lh-num-input" step="1" min="0" max="24" value="8" required>
          </div>
          <div class="lh-field-group">
            <div class="lh-field-label">Min</div>
            <input type="number" id="minutes" name="minutes" class="lh-num-input" step="1" min="0" max="59" value="0" placeholder="0">
          </div>
        </div>

        <div class="lh-time-preview" id="time-preview"></div>

        <!-- ── Time In / Out collapsible ── -->
        <div class="lh-tio-section">
          <button type="button" class="lh-tio-toggle" onclick="toggleTio(this)" id="tio-toggle-btn" aria-expanded="false">
            <span class="lh-tio-toggle-inner">
              <span class="lh-tio-icon">🕐</span>
              <span>
                <span class="lh-optional-badge">Optional</span>
                <span class="lh-tio-title">Time In / Out &amp; Breaks</span>
              </span>
            </span>
            <span class="lh-tio-chevron">
              <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round">
                <polyline points="9 18 15 12 9 6" />
              </svg>
            </span>
          </button>

          <div class="lh-tio-body" id="tio-body" style="display:none;">
            <div class="lh-tio-info">Clock in now and fill out your time at end of day - or enter both at once. Hours auto-calculate from these times.</div>
            <div class="tio-rows">
              <!-- Time In -->
              <div class="tio-row lh-tio-row">
                <div class="lh-dot-label"><span class="tio-dot" style="background:#4ade80;"></span><span>Time In</span></div>
                <div class="tio-field-wrap lh-tio-field-wrap">
                  <input type="text" inputmode="none" autocomplete="off" id="tio_in" class="tio-input lh-tio-input" onclick="ojtCpOpen(this,'Time In','#4ade80')">
                  <button type="button" class="lh-now-btn" onclick="ojtCpNowDirect('tio_in')">Now</button>
                </div>
              </div>
              <!-- Time Out -->
              <div class="tio-row lh-tio-row">
                <div class="lh-dot-label"><span class="tio-dot" style="background:#f87171;"></span><span>Time Out</span></div>
                <div class="tio-field-wrap lh-tio-field-wrap">
                  <input type="text" inputmode="none" autocomplete="off" id="tio_out" class="tio-input lh-tio-input" onclick="ojtCpOpen(this,'Time Out','#f87171')">
                  <button type="button" class="lh-now-btn" onclick="ojtCpNowDirect('tio_out')">Now</button>
                </div>
                <div class="lh-field-hint">Leave blank to fill in later</div>
              </div>
              <div class="tio-divider lh-tio-divider"></div>
              <!-- Lunch -->
              <div class="tio-row lh-tio-row">
                <div class="lh-dot-label"><span class="tio-dot" style="background:#fbbf24;"></span><span>Lunch</span></div>
                <div class="tio-field-wrap lh-tio-field-wrap lh-tio-field-wrap-lunch">
                  <input type="text" inputmode="none" autocomplete="off" id="tio_lunch_s" class="tio-input tio-input-sm lh-tio-input lh-tio-input-sm" onclick="ojtCpOpen(this,'Lunch Start','#fbbf24')">
                  <span class="tio-sep">–</span>
                  <input type="text" inputmode="none" autocomplete="off" id="tio_lunch_e" class="tio-input tio-input-sm lh-tio-input lh-tio-input-sm" onclick="ojtCpOpen(this,'Lunch End','#fbbf24')">
                  <button type="button" class="lh-lunch-clear-btn" onclick="clearLunch()" title="No lunch break">Clear</button>
                </div>
              </div>
            </div>
            <!-- Result chips -->
            <div class="tio-result-bar lh-tio-chips" id="tio-result-bar" style="display:none;">
              <div class="tio-chip lh-tio-chip lh-tio-chip-primary tio-chip-primary">
                <div class="tio-chip-val lh-chip-val" id="tio-net">–</div>
                <div class="tio-chip-lbl lh-chip-lbl">Net</div>
              </div>
              <div class="tio-chip lh-tio-chip">
                <div class="tio-chip-val lh-chip-val" id="tio-gross">–</div>
                <div class="tio-chip-lbl lh-chip-lbl">Gross</div>
              </div>
              <div class="tio-chip lh-tio-chip">
                <div class="tio-chip-val lh-chip-val" id="tio-deduct">–</div>
                <div class="tio-chip-lbl lh-chip-lbl">Deducted</div>
              </div>
            </div>
            <div class="tio-error lh-tio-error" id="tio-error" style="display:none;"></div>
          </div>
        </div>

        <!-- Remarks -->
        <div class="lh-field-group" style="margin-top:14px;">
          <div class="lh-field-label">Remarks / Tasks</div>
          <textarea id="remarks" name="remarks" class="lh-textarea" rows="3" placeholder="What did you work on today?"></textarea>
        </div>

        <input type="hidden" name="time_in" id="form_time_in">
        <input type="hidden" name="time_out" id="form_time_out">
        <input type="hidden" name="lunch_start" id="form_lunch_start">
        <input type="hidden" name="lunch_end" id="form_lunch_end">
        <div id="breaks-hidden-container"></div>

        <div class="lh-btn-row">
          <button type="submit" name="single_submit" value="1" id="single-submit-btn" class="lh-btn-primary" onclick="localStorage.removeItem('ojt-clockin')">
            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round">
              <polyline points="20 6 9 17 4 12" />
            </svg>
            Save Day
          </button>
          <button type="submit" name="mark_absent" value="1" class="lh-btn-absent">Mark as No Duty (0 hrs)</button>
        </div>
      </form>
    </div>

    <!-- ── Bulk Entry Card ── -->
    <div class="lh-card lh-bulk-card">
      <button type="button" class="lh-bulk-toggle" onclick="toggleBulk(this)" aria-expanded="false" aria-controls="bulk-body">
        <span>
          <span class="lh-eyebrow">Bulk Entry</span>
          <span class="lh-bulk-title">Fill Past Days</span>
        </span>
        <span class="lh-tio-chevron lh-bulk-chevron">
          <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round">
            <polyline points="9 18 15 12 9 6" />
          </svg>
        </span>
      </button>

      <div id="bulk-body" style="display:none;" class="lh-bulk-body">
        <div class="lh-tio-info" style="margin-top:16px; margin-bottom:16px;">
          Fills all selected days with a default hour count. Already-logged and excluded days are skipped automatically.
        </div>
        <form method="post">
          <?= csrfField() ?>
          <input type="hidden" name="bulk_submit" value="1">
          <div class="lh-bulk-grid">
            <div class="lh-field-group">
              <div class="lh-field-label">From</div>
              <div class="lh-input-wrap lh-input-date">
                <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round">
                  <rect x="3" y="4" width="18" height="18" rx="2" ry="2" />
                  <line x1="16" y1="2" x2="16" y2="6" />
                  <line x1="8" y1="2" x2="8" y2="6" />
                  <line x1="3" y1="10" x2="21" y2="10" />
                </svg>
                <input type="date" id="bulk_start" name="bulk_start" required>
              </div>
            </div>
            <div class="lh-field-group">
              <div class="lh-field-label">To</div>
              <div class="lh-input-wrap lh-input-date">
                <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round">
                  <rect x="3" y="4" width="18" height="18" rx="2" ry="2" />
                  <line x1="16" y1="2" x2="16" y2="6" />
                  <line x1="8" y1="2" x2="8" y2="6" />
                  <line x1="3" y1="10" x2="21" y2="10" />
                </svg>
                <input type="date" id="bulk_end" name="bulk_end" required>
              </div>
            </div>
            <div class="lh-field-group">
              <div class="lh-field-label">Hrs / Day</div>
              <input type="number" id="default_hours" name="default_hours" class="lh-num-input" step="0.5" min="0.5" max="12" value="8">
            </div>
          </div>

          <div class="lh-field-group" style="margin-top:14px;">
            <div class="lh-field-label">Exclude days <span style="font-size:0.7em; opacity:.6;">(selected = skip)</span></div>
            <div class="day-exclude-grid" style="margin-top:8px;">
              <?php
              $day_names = [1 => 'Mon', 2 => 'Tue', 3 => 'Wed', 4 => 'Thu', 5 => 'Fri', 6 => 'Sat', 7 => 'Sun'];
              $default_excluded = [6, 7];
              foreach ($day_names as $num => $name):
                $checked = in_array($num, $default_excluded) ? 'checked' : '';
              ?>
                <label class="day-chip <?= $checked ? 'day-chip-active' : '' ?>">
                  <input type="checkbox" name="exclude_days[]" value="<?= $num ?>" <?= $checked ?> onchange="toggleChip(this)">
                  <?= $name ?>
                </label>
              <?php endforeach; ?>
            </div>
          </div>

          <div class="lh-btn-row" style="margin-top:16px;">
            <button type="submit" class="lh-btn-primary">
              <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round">
                <rect x="3" y="4" width="18" height="18" rx="2" ry="2" />
                <line x1="16" y1="2" x2="16" y2="6" />
                <line x1="8" y1="2" x2="8" y2="6" />
                <line x1="3" y1="10" x2="21" y2="10" />
              </svg>
              Fill Days in Range
            </button>
          </div>
        </form>
      </div>
    </div>

  </div><!-- /lh-wrap -->

  <style>
    /* ── Layout ────────────────────────────────────────────── */
    .lh-wrap {
      max-width: 560px;
      margin: 0 auto;
      padding: 24px 16px 60px;
      display: flex;
      flex-direction: column;
      gap: 14px;
    }

    /* ── Page header ─────────────────────────────────────── */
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

    /* ── Card ────────────────────────────────────────────── */
    .lh-card {
      background: var(--surface);
      border: 1px solid var(--border2);
      border-radius: 18px;
      padding: 22px 22px 20px;
      box-shadow: var(--shadow-sm);
    }

    /* ── Field grid ──────────────────────────────────────── */
    .lh-field-grid {
      display: grid;
      grid-template-columns: 1fr 72px 72px;
      gap: 10px;
      margin-bottom: 8px;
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

    /* Date input wrapper */
    .lh-input-wrap {
      position: relative;
      display: flex;
      align-items: center;
    }

    .lh-input-date svg {
      position: absolute;
      left: 11px;
      color: var(--text-muted);
      pointer-events: none;
      flex-shrink: 0;
    }

    .lh-input-date input[type="date"] {
      padding-left: 30px;
      width: 100%;
      box-sizing: border-box;
    }

    /* Number inputs - big & bold */
    .lh-num-input {
      background: var(--surface2);
      border: 1.5px solid var(--border2);
      border-radius: 10px;
      padding: 9px 10px;
      font-size: 1.15rem;
      font-weight: 700;
      font-family: var(--font-head, inherit);
      color: var(--text);
      width: 100%;
      box-sizing: border-box;
      text-align: center;
      transition: border-color 0.2s;
    }

    .lh-num-input:focus {
      outline: none;
      border-color: var(--accent);
    }

    /* Time preview */
    .lh-time-preview {
      font-size: 0.75rem;
      color: var(--accent-dk);
      font-weight: 600;
      min-height: 1.1em;
      margin-bottom: 14px;
      padding-left: 2px;
    }

    /* ── TIO collapsible ──────────────────────────────────── */
    .lh-tio-section {
      border: 1px solid var(--border2);
      border-radius: 14px;
      overflow: hidden;
    }

    .lh-tio-toggle {
      width: 100%;
      display: flex;
      align-items: center;
      justify-content: space-between;
      padding: 13px 16px;
      background: none;
      border: none;
      cursor: pointer;
      text-align: left;
      color: var(--text);
      transition: background 0.15s;
      box-shadow: none;
      border-radius: 0;
    }

    .lh-tio-toggle:hover {
      background: var(--surface2);
      transform: none;
      box-shadow: none;
    }

    .lh-tio-toggle[aria-expanded="true"] .lh-tio-chevron {
      transform: rotate(90deg);
    }

    .lh-tio-toggle-inner {
      display: flex;
      align-items: center;
      gap: 10px;
    }

    .lh-tio-icon {
      font-size: 1.1rem;
    }

    .lh-optional-badge {
      display: inline-block;
      font-size: 0.55rem;
      text-transform: uppercase;
      letter-spacing: 0.1em;
      color: var(--accent);
      font-weight: 700;
      margin-bottom: 2px;
    }

    .lh-tio-title {
      display: block;
      font-size: 0.88rem;
      font-weight: 600;
      color: var(--text);
      font-family: var(--font-head, inherit);
    }

    .lh-tio-chevron {
      color: var(--text-muted);
      transition: transform 0.25s ease;
      flex-shrink: 0;
      display: flex;
      align-items: center;
    }

    .lh-tio-body {
      padding: 0 16px 18px;
      border-top: 1px solid var(--border);
      background: var(--bg);
    }

    .lh-tio-info {
      font-size: 0.72rem;
      color: var(--text-muted);
      margin: 12px 0 14px;
      line-height: 1.55;
    }

    .lh-tio-row {
      display: flex;
      align-items: center;
      gap: 10px;
      flex-wrap: wrap;
      padding: 4px 0;
    }

    .lh-dot-label {
      display: flex;
      align-items: center;
      gap: 6px;
      font-size: 0.68rem;
      font-weight: 700;
      text-transform: uppercase;
      letter-spacing: 0.05em;
      color: var(--text-muted);
      width: 68px;
      flex-shrink: 0;
      white-space: nowrap;
    }

    .lh-tio-field-wrap {
      display: flex;
      align-items: center;
      gap: 7px;
      flex-wrap: wrap;
    }

    .lh-tio-field-wrap-lunch {
      flex-wrap: nowrap;
    }

    .lh-tio-input {
      font-size: 0.95rem;
      font-weight: 600;
      font-family: var(--font-body);
      color: var(--text);
      background: var(--surface);
      border: 1.5px solid var(--border2);
      border-radius: 9px;
      padding: 7px 11px;
      width: 108px;
      cursor: pointer;
      box-sizing: border-box;
      transition: border-color 0.2s;
    }

    .lh-tio-input:hover {
      border-color: var(--accent);
    }

    .lh-tio-input-sm {
      width: 90px;
    }

    .lh-now-btn {
      background: none;
      border: 1px solid var(--border2);
      border-radius: 99px;
      font-size: 0.62rem;
      color: var(--text-muted);
      padding: 4px 11px;
      cursor: pointer;
      transition: all 0.15s;
      font-family: var(--font-body);
    }

    .lh-now-btn:hover {
      border-color: var(--accent);
      color: var(--accent);
      background: none;
      box-shadow: none;
      transform: none;
    }

    .lh-lunch-clear-btn {
      background: none;
      border: 1px solid var(--border2);
      border-radius: 99px;
      font-size: 0.62rem;
      color: var(--text-muted);
      padding: 4px 11px;
      cursor: pointer;
      transition: all 0.15s;
      font-family: var(--font-body);
    }

    .lh-lunch-clear-btn:hover {
      border-color: #f87171;
      color: #f87171;
      background: none;
      box-shadow: none;
      transform: none;
    }

    .lh-field-hint {
      font-size: 0.65rem;
      color: var(--text-muted);
      opacity: 0.7;
      width: 100%;
      padding-left: 74px;
    }

    .lh-tio-divider {
      height: 1px;
      background: var(--border);
      margin: 6px 0;
    }

    .lh-tio-chips {
      display: flex;
      gap: 8px;
      flex-wrap: wrap;
      margin-top: 14px;
    }

    .lh-tio-chip {
      flex: 1;
      min-width: 72px;
      display: flex;
      flex-direction: column;
      align-items: center;
      padding: 9px 10px;
      border-radius: 11px;
      border: 1.5px solid var(--border2);
      background: var(--surface);
    }

    .lh-tio-chip-primary {
      border-color: var(--accent);
      background: color-mix(in srgb, var(--accent) 8%, var(--surface));
    }

    .lh-chip-val {
      font-size: 1.05rem;
      font-weight: 700;
      color: var(--accent);
      font-family: var(--font-head, var(--font-body));
      white-space: nowrap;
    }

    .lh-chip-lbl {
      font-size: 0.58rem;
      font-weight: 600;
      text-transform: uppercase;
      letter-spacing: 0.06em;
      color: var(--text-muted);
      margin-top: 2px;
    }

    .lh-tio-error {
      font-size: 0.75rem;
      color: #f87171;
      margin-top: 10px;
      padding: 8px 12px;
      background: rgba(248, 113, 113, 0.08);
      border-radius: 8px;
    }

    /* ── Remarks ──────────────────────────────────────────── */
    .lh-textarea {
      width: 100%;
      box-sizing: border-box;
      background: var(--surface2);
      border: 1.5px solid var(--border2);
      border-radius: 10px;
      padding: 10px 12px;
      font-size: 0.88rem;
      color: var(--text);
      font-family: var(--font-body);
      line-height: 1.55;
      resize: vertical;
      transition: border-color 0.2s;
    }

    .lh-textarea:focus {
      outline: none;
      border-color: var(--accent);
    }

    .lh-textarea::placeholder {
      color: var(--text-light);
    }

    /* ── Buttons ──────────────────────────────────────────── */
    .lh-btn-row {
      display: flex;
      gap: 8px;
      flex-wrap: wrap;
      margin-top: 18px;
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
      box-shadow: 0 5px 14px color-mix(in srgb, var(--accent) 35%, transparent);
    }

    .lh-btn-absent {
      display: inline-flex;
      align-items: center;
      gap: 6px;
      background: color-mix(in srgb, #f97316 10%, var(--surface));
      color: #c2550a;
      border: 1.5px solid color-mix(in srgb, #f97316 30%, transparent);
      border-radius: 10px;
      padding: 10px 16px;
      font-size: 0.82rem;
      font-weight: 600;
      font-family: var(--font-body);
      cursor: pointer;
      transition: all 0.15s;
    }

    .lh-btn-absent:hover {
      background: color-mix(in srgb, #f97316 18%, var(--surface));
      transform: translateY(-1px);
      box-shadow: none;
    }

    /* ── Bulk card ────────────────────────────────────────── */
    .lh-bulk-card {
      padding: 0;
      overflow: hidden;
    }

    .lh-bulk-toggle {
      width: 100%;
      display: flex;
      align-items: center;
      justify-content: space-between;
      padding: 18px 22px;
      background: none;
      border: none;
      cursor: pointer;
      text-align: left;
      color: var(--text);
      transition: background 0.15s;
      box-shadow: none;
      border-radius: 0;
    }

    .lh-bulk-toggle:hover {
      background: var(--surface2);
      transform: none;
      box-shadow: none;
    }

    .lh-bulk-toggle[aria-expanded="true"] .lh-bulk-chevron {
      transform: rotate(90deg);
    }

    .lh-bulk-title {
      display: block;
      font-size: 1rem;
      font-weight: 600;
      color: var(--text);
      font-family: var(--font-head, inherit);
      margin-top: 2px;
    }

    .lh-bulk-body {
      padding: 0 22px 22px;
      border-top: 1px solid var(--border);
    }

    .lh-bulk-grid {
      display: grid;
      grid-template-columns: 1fr 1fr 80px;
      gap: 10px;
    }

    /* ── Day chips ────────────────────────────────────────── */
    .day-exclude-grid {
      display: flex;
      gap: 7px;
      flex-wrap: wrap;
    }

    .day-chip {
      display: inline-flex;
      align-items: center;
      gap: 5px;
      padding: 6px 13px;
      border: 1.5px solid var(--border2);
      border-radius: 99px;
      font-size: 0.75rem;
      font-weight: 600;
      cursor: pointer;
      background: var(--surface2);
      color: var(--text-muted);
      transition: all 0.15s;
      user-select: none;
    }

    .day-chip input[type="checkbox"] {
      display: none;
    }

    .day-chip:hover {
      border-color: var(--warn-dk);
      color: var(--warn-dk);
      background: var(--warn-lt);
    }

    .day-chip-active {
      background: var(--warn-lt) !important;
      border-color: var(--warn-dk) !important;
      color: var(--warn-dk) !important;
    }

    .day-chip-active::before {
      content: '✕ ';
      font-size: 0.68rem;
    }

    /* ── TIO compat shims ─────────────────────────────────── */
    .tio-dot {
      width: 8px;
      height: 8px;
      border-radius: 50%;
      flex-shrink: 0;
      display: inline-block;
    }

    .tio-sep {
      color: var(--text-muted);
      font-size: 0.85rem;
    }

    /* ── Responsive ───────────────────────────────────────── */
    @media (max-width: 500px) {
      .lh-wrap {
        padding: 16px 12px 60px;
      }

      .lh-field-grid {
        grid-template-columns: 1fr 0.5fr 0.5fr;
        gap: 8px;
      }

      .lh-field-label {
        font-size: 0.58rem;
      }

      .lh-bulk-grid {
        grid-template-columns: 1fr;
      }

      .lh-bulk-grid .lh-field-group:last-child {
        grid-column: 1 / -1;
      }

      .lh-tio-body {
        padding: 0 12px 16px;
      }

      .lh-tio-input {
        width: 100%;
      }

      .lh-tio-input-sm {
        width: calc(50% - 20px);
      }

      .lh-tio-field-wrap-lunch {
        flex-wrap: wrap;
      }

      .lh-field-hint {
        padding-left: 0;
      }
    }

    /* ── Keep old tio- classes working (clock picker JS uses them) ── */
    .tio-result-bar {
      display: flex;
      gap: 8px;
      flex-wrap: wrap;
      margin-top: 14px;
    }

    .tio-chip {
      flex: 1;
      min-width: 72px;
      display: flex;
      flex-direction: column;
      align-items: center;
      padding: 9px 10px;
      border-radius: 11px;
      border: 1.5px solid var(--border2);
      background: var(--surface);
    }

    .tio-chip-primary {
      border-color: var(--accent);
      background: color-mix(in srgb, var(--accent) 8%, var(--surface));
    }

    .tio-chip-val {
      font-size: 1.05rem;
      font-weight: 700;
      color: var(--accent);
      font-family: var(--font-head, var(--font-body));
    }

    .tio-chip-lbl {
      font-size: 0.58rem;
      font-weight: 600;
      text-transform: uppercase;
      letter-spacing: 0.06em;
      color: var(--text-muted);
      margin-top: 2px;
    }

    .tio-error {
      font-size: 0.75rem;
      color: #f87171;
      margin-top: 10px;
      padding: 8px 12px;
      background: rgba(248, 113, 113, 0.08);
      border-radius: 8px;
    }

    .tio-divider {
      height: 1px;
      background: var(--border);
      margin: 6px 0;
    }

    .tio-rows {
      display: flex;
      flex-direction: column;
      gap: 2px;
    }

    .tio-row {
      display: flex;
      align-items: center;
      gap: 10px;
      flex-wrap: wrap;
    }

    .tio-field-wrap {
      display: flex;
      align-items: center;
      gap: 7px;
    }

    .tio-dot-label {
      display: flex;
      align-items: center;
      gap: 6px;
      font-size: 0.68rem;
      font-weight: 700;
      text-transform: uppercase;
      letter-spacing: 0.05em;
      color: var(--text-muted);
      width: 68px;
      flex-shrink: 0;
      white-space: nowrap;
    }

    .tio-input {
      font-size: 0.95rem;
      font-weight: 600;
      font-family: var(--font-body);
      color: var(--text);
      background: var(--surface);
      border: 1.5px solid var(--border2);
      border-radius: 9px;
      padding: 7px 11px;
      width: 108px;
      cursor: pointer;
      box-sizing: border-box;
      transition: border-color 0.2s;
    }

    .tio-input:hover {
      border-color: var(--accent);
    }

    .tio-input-sm {
      width: 90px;
      min-width: 80px;
    }

    .tio-now-btn {
      background: none;
      border: 1px solid var(--border2);
      border-radius: 99px;
      font-size: 0.62rem;
      color: var(--text-muted);
      padding: 4px 11px;
      cursor: pointer;
      transition: all 0.15s;
      font-family: var(--font-body);
    }

    .tio-now-btn:hover {
      border-color: var(--accent);
      color: var(--accent);
      background: none;
      box-shadow: none;
      transform: none;
    }

    .tio-add-break-btn {
      font-size: .72rem;
      font-weight: 600;
      color: var(--accent);
      background: none;
      border: 1.5px dashed var(--accent);
      border-radius: 99px;
      padding: 5px 14px;
      cursor: pointer;
      font-family: var(--font-body);
      margin-top: 4px;
      transition: background .15s, color .15s;
    }

    .tio-add-break-btn:hover {
      background: var(--accent);
      color: var(--on-accent);
    }

    .tio-remove-break-btn {
      font-size: 1rem;
      font-weight: 700;
      line-height: 1;
      color: var(--text-light);
      background: none;
      border: 1px solid var(--border2);
      border-radius: 50%;
      width: 24px;
      height: 24px;
      cursor: pointer;
      padding: 0;
      display: flex;
      align-items: center;
      justify-content: center;
      flex-shrink: 0;
      transition: all .15s;
      font-family: var(--font-body);
    }

    .tio-remove-break-btn:hover {
      color: #f87171;
      border-color: #f87171;
    }

    .tio-field-hint {
      font-size: 0.65rem;
      color: var(--text-muted);
      opacity: 0.7;
      width: 100%;
      margin-top: 2px;
    }

    @media (max-width: 500px) {
      .tio-input:not(.tio-input-sm) {
        width: 100%;
      }

      .tio-input-sm {
        width: calc(50% - 20px);
      }

      .tio-now-btn {
        padding: 8px 12px;
        min-height: 38px;
        font-size: 0.72rem;
      }
    }
  </style>

  <script>
    function toggleChip(cb) {
      cb.closest('.day-chip').classList.toggle('day-chip-active', cb.checked);
    }

    function toggleBulk(btn) {
      const body = document.getElementById('bulk-body');
      const exp = btn.getAttribute('aria-expanded') === 'true';
      btn.setAttribute('aria-expanded', !exp);
      body.style.display = exp ? 'none' : 'block';
    }

    function clearLunch() {
      var lsEl = document.getElementById('tio_lunch_s');
      var leEl = document.getElementById('tio_lunch_e');
      if (lsEl) {
        lsEl.value = '';
        delete lsEl.dataset.raw;
        lsEl.dispatchEvent(new Event('change', {
          bubbles: true
        }));
      }
      if (leEl) {
        leEl.value = '';
        delete leEl.dataset.raw;
        leEl.dispatchEvent(new Event('change', {
          bubbles: true
        }));
      }
      recalcTio();
    }

    function toggleTio(btn) {
      const body = document.getElementById('tio-body');
      const exp = btn.getAttribute('aria-expanded') === 'true';
      btn.setAttribute('aria-expanded', String(!exp));
      body.style.display = exp ? 'none' : 'block';
    }

    /* Manual preview */
    function updatePreview() {
      const h = parseInt(document.getElementById('hours')?.value) || 0;
      const m = parseInt(document.getElementById('minutes')?.value) || 0;
      const p = document.getElementById('time-preview');
      if (!p) return;
      if (h === 0 && m === 0) {
        p.textContent = '';
        return;
      }
      p.textContent = '→ ' + (h > 0 && m > 0 ? h + 'h ' + m + 'm' : h > 0 ? h + 'h' : m + 'm') + ' total';
    }
    document.getElementById('hours')?.addEventListener('input', updatePreview);
    document.getElementById('minutes')?.addEventListener('input', updatePreview);
    updatePreview();

    /* ── TIO helpers ── */
    function toMins(s) {
      if (!s) return null;
      var p = s.split(':').map(Number);
      return isNaN(p[0]) || isNaN(p[1]) ? null : p[0] * 60 + p[1];
    }

    function fmtDur(m) {
      if (m === null || m < 0) return '–';
      var h = Math.floor(m / 60),
        mn = m % 60;
      return (h ? h + 'h ' : '') + (mn ? mn + 'm' : (h ? '' : '0m'));
    }

    /* ── Dynamic breaks ── */
    var breakCount = 0;

    function addBreak(initStart, initEnd) {
      var idx = breakCount++;
      var list = document.getElementById('tio-breaks-list');
      var row = document.createElement('div');
      row.className = 'tio-break-row';
      row.id = 'break-row-' + idx;
      // Build with DOM to avoid string quoting issues
      var wrap = document.createElement('div');
      wrap.className = 'tio-field-wrap';
      wrap.style.cssText = 'gap:6px; margin-bottom:6px;';
      var lbl = document.createElement('span');
      lbl.style.cssText = 'font-size:0.7rem;font-weight:700;color:var(--text-muted);text-transform:uppercase;letter-spacing:.04em;width:40px;flex-shrink:0;';
      lbl.textContent = 'Break ' + (idx + 1);
      var inpS = document.createElement('input');
      inpS.type = 'text';
      inpS.inputMode = 'none';
      inpS.autocomplete = 'off';
      inpS.id = 'break_s_' + idx;
      inpS.className = 'tio-input tio-input-sm';
      inpS.placeholder = '15:00';
      if (initStart) inpS.value = initStart;
      (function(i, el) {
        el.addEventListener('click', function() {
          ojtCpOpen(el, 'Break ' + (i + 1) + ' Start', '#34d399');
        });
      })(idx, inpS);
      inpS.addEventListener('change', recalcTio);
      var sep = document.createElement('span');
      sep.className = 'tio-sep';
      sep.textContent = '\u2013';
      var inpE = document.createElement('input');
      inpE.type = 'text';
      inpE.inputMode = 'none';
      inpE.autocomplete = 'off';
      inpE.id = 'break_e_' + idx;
      inpE.className = 'tio-input tio-input-sm';
      inpE.placeholder = '15:15';
      if (initEnd) inpE.value = initEnd;
      (function(i, el) {
        el.addEventListener('click', function() {
          ojtCpOpen(el, 'Break ' + (i + 1) + ' End', '#34d399');
        });
      })(idx, inpE);
      inpE.addEventListener('change', recalcTio);
      var remBtn = document.createElement('button');
      remBtn.type = 'button';
      remBtn.className = 'tio-remove-break-btn';
      remBtn.title = 'Remove';
      remBtn.textContent = '\u00d7';
      (function(i) {
        remBtn.addEventListener('click', function() {
          removeBreak(i);
        });
      })(idx);
      wrap.appendChild(lbl);
      wrap.appendChild(inpS);
      wrap.appendChild(sep);
      wrap.appendChild(inpE);
      wrap.appendChild(remBtn);
      row.appendChild(wrap);
      list.appendChild(row);
    }

    function removeBreak(idx) {
      var row = document.getElementById('break-row-' + idx);
      if (row) row.remove();
      recalcTio();
    }

    function getBreaks() {
      var breaks = [];
      document.querySelectorAll('.tio-break-row').forEach(function(row) {
        var id = row.id.replace('break-row-', '');
        var s = document.getElementById('break_s_' + id)?.value || '';
        var e = document.getElementById('break_e_' + id)?.value || '';
        breaks.push({
          start: s,
          end: e
        });
      });
      return breaks;
    }

    function syncBreaksHidden() {
      var c = document.getElementById('breaks-hidden-container');
      if (!c) return;
      c.innerHTML = '';
      getBreaks().forEach(function(b, i) {
        var hs = document.createElement('input');
        hs.type = 'hidden';
        hs.name = 'breaks[' + i + '][start]';
        hs.value = b.start;
        c.appendChild(hs);
        var he = document.createElement('input');
        he.type = 'hidden';
        he.name = 'breaks[' + i + '][end]';
        he.value = b.end;
        c.appendChild(he);
      });
    }

    /* ── recalcTio ── */
    function getRaw(id) {
      var el = document.getElementById(id);
      if (!el) return null;
      // data-raw holds the canonical 24h value; fall back to .value for 24h mode
      return el.dataset.raw || el.value || null;
    }

    function recalcTio() {
      var inM = toMins(getRaw('tio_in'));
      var outM = toMins(getRaw('tio_out'));
      var lsM = toMins(getRaw('tio_lunch_s'));
      var leM = toMins(getRaw('tio_lunch_e'));
      var bar = document.getElementById('tio-result-bar');
      var errEl = document.getElementById('tio-error');
      if (inM === null) {
        if (bar) bar.style.display = 'none';
        return;
      }
      if (outM === null) {
        if (bar) bar.style.display = 'flex';
        document.getElementById('tio-net').textContent = '…';
        document.getElementById('tio-gross').textContent = '…';
        document.getElementById('tio-deduct').textContent = '–';
        if (errEl) {
          errEl.style.display = 'block';
          errEl.textContent = '⏳ Clocked in - waiting for Clock Out';
        }
        return;
      }
      if (errEl) errEl.style.display = 'none';
      var grossMins = outM >= inM ? outM - inM : outM + 1440 - inM; // handle overnight
      var adjOut = outM < inM ? outM + 1440 : outM; // adjusted out for clipping
      // Only deduct the portion of lunch that actually falls within the work period
      var lunchMins = 0;
      if (lsM !== null && leM !== null && leM > lsM) {
        var ls = lsM,
          le = leM;
        if (adjOut > 1440) {
          if (ls < inM) ls += 1440;
          if (le < inM) le += 1440;
        } // push post-midnight lunch forward
        var effectiveLs = Math.max(ls, inM);
        var effectiveLe = Math.min(le, adjOut);
        lunchMins = Math.max(0, effectiveLe - effectiveLs);
      }
      var breakMins = 0;
      getBreaks().forEach(function(b) {
        var bs = toMins(b.start),
          be = toMins(b.end);
        if (bs !== null && be !== null && be > bs) breakMins += be - bs;
      });
      var deduct = lunchMins + breakMins;
      var netMins = Math.max(0, grossMins - deduct);
      if (bar) bar.style.display = 'flex';
      document.getElementById('tio-gross').textContent = fmtDur(grossMins);
      document.getElementById('tio-deduct').textContent = deduct > 0 ? '-' + fmtDur(deduct) : '–';
      document.getElementById('tio-net').textContent = fmtDur(netMins);
      {
        document.getElementById('hours').value = Math.floor(netMins / 60);
        document.getElementById('minutes').value = netMins % 60;
        updatePreview();
      }
      if (grossMins <= 0 && errEl) {
        errEl.style.display = 'block';
        errEl.textContent = '⚠ Time Out must be after Time In.';
      }
    }

    /* ── Hook static TIO fields ── */
    ['tio_in', 'tio_out', 'tio_lunch_s', 'tio_lunch_e'].forEach(function(id) {
      var el = document.getElementById(id);
      if (el) el.addEventListener('change', recalcTio);
    });

    /* ── Now button (no picker) ── */
    window.ojtCpNowDirect = function(id) {
      var now = new Date();
      var h24 = now.getHours(),
        mn = now.getMinutes();
      var raw = String(h24).padStart(2, '0') + ':' + String(mn).padStart(2, '0');
      var el = document.getElementById(id);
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
      el.dispatchEvent(new Event('change', {
        bubbles: true
      }));
    };

    /* ── Sync all fields to hidden inputs + localStorage before submit ── */
    function saveClockState() {
      var inEl = document.getElementById('tio_in');
      var outEl = document.getElementById('tio_out');
      var lsEl = document.getElementById('tio_lunch_s');
      var leEl = document.getElementById('tio_lunch_e');
      var dateEl = document.getElementById('log_date');
      var inVal = inEl ? (inEl.dataset.raw || inEl.value) : '';
      var outVal = outEl ? (outEl.dataset.raw || outEl.value) : '';
      var fi = document.getElementById('form_time_in');
      var fo = document.getElementById('form_time_out');
      var fls = document.getElementById('form_lunch_start');
      var fle = document.getElementById('form_lunch_end');
      if (fi) fi.value = inVal;
      if (fo) fo.value = outVal;
      if (fls) fls.value = lsEl ? (lsEl.dataset.raw || '') : '';
      if (fle) fle.value = leEl ? (leEl.dataset.raw || '') : '';
      syncBreaksHidden();
      if (inVal) {
        var today = dateEl ? dateEl.value : '';
        var existing = {};
        try {
          existing = JSON.parse(localStorage.getItem('ojt-clockin') || '{}');
        } catch (e) {}
        var ms = (existing.time === inVal) ? (existing.ms || Date.now()) : Date.now();
        localStorage.setItem('ojt-clockin', JSON.stringify({
          time: inVal,
          ms: ms,
          hasOut: !!outVal,
          date: today
        }));
      }
    }
    ['tio_in', 'tio_out', 'tio_lunch_s', 'tio_lunch_e'].forEach(function(id) {
      var el = document.getElementById(id);
      if (el) el.addEventListener('change', saveClockState);
    });
    document.querySelector('button[name="single_submit"]')?.addEventListener('click', saveClockState);

    /* ── Dynamic submit button label ── */
    function updateSubmitLabel() {
      var btn = document.getElementById('single-submit-btn');
      if (!btn) return;
      var inEl = document.getElementById('tio_in');
      var outEl = document.getElementById('tio_out');
      var hasIn = inEl && !!(inEl.dataset.raw || inEl.value.trim());
      var hasOut = outEl && !!(outEl.dataset.raw || outEl.value.trim());
      if (hasIn && !hasOut) {
        btn.textContent = 'Clock In';
      } else if (hasIn && hasOut) {
        btn.textContent = 'Clock Out & Save';
      } else {
        btn.textContent = 'Save Day';
      }
    }
    ['tio_in', 'tio_out'].forEach(function(id) {
      var el = document.getElementById(id);
      if (el) el.addEventListener('change', updateSubmitLabel);
    });
    document.addEventListener('DOMContentLoaded', updateSubmitLabel);

    // Apply stored time format to clock picker
    document.addEventListener('DOMContentLoaded', function() {
      var fmt = localStorage.getItem('ojt-time-format') || '24h';
      // Auto-fill lunch 12:00–13:00
      var lsEl = document.getElementById('tio_lunch_s');
      var leEl = document.getElementById('tio_lunch_e');
      if (lsEl && !lsEl.value) {
        lsEl.dataset.raw = '12:00';
        lsEl.value = fmt === '12h' ? '12:00 PM' : '12:00';
      }
      if (leEl && !leEl.value) {
        leEl.dataset.raw = '13:00';
        leEl.value = fmt === '12h' ? '1:00 PM' : '13:00';
      }
      if (typeof ojtRefreshAllDisplays === 'function') ojtRefreshAllDisplays(fmt);
      recalcTio();
    });
  </script>
  </div>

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
  </script>
  <script>
    // Global time format sync function
    window.syncTimeFormat = function(newFormat) {
      localStorage.setItem('ojt-time-format', newFormat);
      if (typeof ojtCpSetFormat === 'function') ojtCpSetFormat(newFormat);
      if (typeof ojtRefreshAllDisplays === 'function') ojtRefreshAllDisplays(newFormat);

      // Update any visible time displays
      document.querySelectorAll('.tio-input').forEach(function(input) {
        var raw = input.dataset.raw;
        if (raw && raw.match(/^\d{2}:\d{2}$/)) {
          if (newFormat === '12h') {
            var parts = raw.split(':').map(Number);
            var h24 = parts[0],
              mn = parts[1];
            var isPm = h24 >= 12;
            var h12 = h24 % 12 || 12;
            input.value = h12 + ':' + String(mn).padStart(2, '0') + ' ' + (isPm ? 'PM' : 'AM');
          } else {
            input.value = raw;
          }
        }
      });
    };

    // Enhanced fmtTime function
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
  <!-- ═══════════════════════════════════════════════════════
     OJT Scroll Picker - iOS-style drum-roll time picker
     ═══════════════════════════════════════════════════════ -->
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

</body>

</html>