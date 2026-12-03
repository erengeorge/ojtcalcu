<?php
// tutorial-modal.php
// Renders the Dashboard Tour as a floating modal overlay.
// Include this file in index.php (after whats-new-modal.php) and call
// openTutorial() from the Tour nav icon instead of linking to tutorial.php.
//
// In index.php nav:
//   <a href="#" class="ojt-nav-icon-btn" onclick="openTutorial();return false;" data-tip="Tour"> … </a>
// In the mobile dropdown:
//   <a href="#" class="ojt-nav-dropdown-item" onclick="ojtNavClose();openTutorial();return false;"> … </a>
if ($_SERVER['REQUEST_METHOD'] !== 'GET') return;

$user       = getCurrentUser($pdo);
$first_name = htmlspecialchars(explode(' ', trim($user['full_name'] ?? 'there'))[0]);
$req_hrs    = number_format($user['required_hours'] ?? 300, 0);
$avatar_l   = strtoupper(substr($user['full_name'] ?? 'U', 0, 1));
$full_name  = htmlspecialchars($user['full_name'] ?? 'Trainee');
?>

<div id="tut-backdrop" style="display:none;"></div>
<div id="tut-modal" role="dialog" aria-modal="true" aria-label="Dashboard Tour" style="display:none;">

  <button class="ojt-ui-close tut-x" onclick="closeTutorial()" aria-label="Close tour">
    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round">
      <line x1="18" y1="6" x2="6" y2="18" />
      <line x1="6" y1="6" x2="18" y2="18" />
    </svg>
  </button>

  <div class="wn-slides-wrap">
    <div class="wn-slides-track" id="tut-track">

      <!-- ─────────────────────────────────────────────────
           SLIDE 0 · Welcome
           ───────────────────────────────────────────────── -->
      <div class="wn-slide">
        <div class="wn-eyebrow"><span class="ojt-ui-badge">Dashboard Tour</span></div>
        <div class="ojt-ui-icon">👋</div>
        <h2 class="ojt-ui-title">Hey <?= $first_name ?>, welcome to OJT Calcu!</h2>
        <p class="ojt-ui-body" style="margin-bottom:18px;">
          A quick walk-through of your dashboard. Use <span class="ojt-ui-chip">← →</span> keys or swipe to navigate.
        </p>
        <div class="ojt-ui-preview">
          <div class="ojt-ui-preview-label">Your dashboard</div>
          <div class="r-nav">
            <div class="r-nav-brand">
              <div class="r-avatar"><?= $avatar_l ?></div>
              <span class="r-name"><?= $full_name ?></span>
            </div>
            <div class="r-nav-right">
              <div class="r-icon-group">
                <div class="r-icon-btn"><svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <circle cx="12" cy="12" r="10" />
                    <path d="M9.09 9a3 3 0 0 1 5.83 1c0 2-3 3-3 3" />
                    <line x1="12" y1="17" x2="12.01" y2="17" />
                  </svg></div>
                <div class="r-icon-btn r-icon-star"><svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <polygon points="12 2 15.09 8.26 22 9.27 17 14.14 18.18 21.02 12 17.77 5.82 21.02 7 14.14 2 9.27 8.91 8.26 12 2" />
                  </svg></div>
                <div class="r-icon-btn"><svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <circle cx="12" cy="12" r="3" />
                    <path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 0 1-2.83 2.83l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-4 0v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 0 1-2.83-2.83l.06-.06A1.65 1.65 0 0 0 4.68 15a1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1 0-4h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 0 1 2.83-2.83l.06.06A1.65 1.65 0 0 0 9 4.68a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 4 0v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 0 1 2.83 2.83l-.06.06A1.65 1.65 0 0 0 19.4 9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 0 1 0 4h-.09a1.65 1.65 0 0 0-1.51 1z" />
                  </svg></div>
                <div class="r-icon-sep"></div>
                <div class="r-icon-btn r-icon-logout"><svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4" />
                    <polyline points="16 17 21 12 16 7" />
                    <line x1="21" y1="12" x2="9" y2="12" />
                  </svg></div>
              </div>
              <div class="r-log-btn"><svg width="10" height="10" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round">
                  <line x1="12" y1="5" x2="12" y2="19" />
                  <line x1="5" y1="12" x2="19" y2="12" />
                </svg> Log Hours</div>
            </div>
          </div>
          <div class="r-stat-grid" style="margin-top:10px;">
            <div class="r-stat-cell"><span class="r-stat-lbl">Required</span><span class="r-stat-val"><?= $req_hrs ?><span class="r-stat-unit">h</span></span><span class="r-stat-sub">total hours</span></div>
            <div class="r-stat-cell"><span class="r-stat-lbl">Logged</span><span class="r-stat-val">102<span class="r-stat-unit">h</span></span><span class="r-stat-sub">34% complete</span></div>
            <div class="r-stat-cell"><span class="r-stat-lbl">Remaining</span><span class="r-stat-val r-stat-warn">198<span class="r-stat-unit">h</span></span><span class="r-stat-sub">hours to go</span></div>
          </div>
        </div>
      </div>

      <!-- ─────────────────────────────────────────────────
           SLIDE 1 · Navigation
           ───────────────────────────────────────────────── -->
      <div class="wn-slide">
        <div class="wn-eyebrow"><span class="ojt-ui-step-num">1</span><span class="ojt-ui-step-label">Step 1 of 8</span></div>
        <div class="ojt-ui-icon">🏠</div>
        <h2 class="ojt-ui-title">Top navigation</h2>
        <p class="ojt-ui-body" style="margin-bottom:16px;">
          Your name sits on the left. On the right: <strong>Tour</strong>, <strong>What's New ★</strong>, <strong>Settings</strong>, <strong>Logout</strong>, and the primary <strong>+ Log Hours</strong> button.
        </p>
        <div class="ojt-ui-preview">
          <div class="ojt-ui-preview-label">Navigation bar</div>
          <div class="r-nav">
            <div class="r-nav-brand">
              <div class="r-avatar"><?= $avatar_l ?></div>
              <span class="r-name"><?= $full_name ?></span>
            </div>
            <div class="r-nav-right">
              <div class="r-icon-group">
                <div class="r-icon-btn r-hl" title="Tour - you are here"><svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <circle cx="12" cy="12" r="10" />
                    <path d="M9.09 9a3 3 0 0 1 5.83 1c0 2-3 3-3 3" />
                    <line x1="12" y1="17" x2="12.01" y2="17" />
                  </svg></div>
                <div class="r-icon-btn r-icon-star"><svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <polygon points="12 2 15.09 8.26 22 9.27 17 14.14 18.18 21.02 12 17.77 5.82 21.02 7 14.14 2 9.27 8.91 8.26 12 2" />
                  </svg></div>
                <div class="r-icon-btn"><svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <circle cx="12" cy="12" r="3" />
                    <path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 0 1-2.83 2.83l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-4 0v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 0 1-2.83-2.83l.06-.06A1.65 1.65 0 0 0 4.68 15a1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1 0-4h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 0 1 2.83-2.83l.06.06A1.65 1.65 0 0 0 9 4.68a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 4 0v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 0 1 2.83 2.83l-.06.06A1.65 1.65 0 0 0 19.4 9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 0 1 0 4h-.09a1.65 1.65 0 0 0-1.51 1z" />
                  </svg></div>
                <div class="r-icon-sep"></div>
                <div class="r-icon-btn r-icon-logout"><svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4" />
                    <polyline points="16 17 21 12 16 7" />
                    <line x1="21" y1="12" x2="9" y2="12" />
                  </svg></div>
              </div>
              <div class="r-log-btn"><svg width="10" height="10" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round">
                  <line x1="12" y1="5" x2="12" y2="19" />
                  <line x1="5" y1="12" x2="19" y2="12" />
                </svg> Log Hours</div>
            </div>
          </div>
          <div class="r-tip">
            <svg width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="var(--accent)" stroke-width="2.5" stroke-linecap="round">
              <circle cx="12" cy="12" r="10" />
              <line x1="12" y1="8" x2="12" y2="12" />
              <line x1="12" y1="16" x2="12.01" y2="16" />
            </svg>
            On mobile, these collapse into a hamburger menu.
          </div>
        </div>
      </div>

      <!-- ─────────────────────────────────────────────────
           SLIDE 2 · Stat cards
           ───────────────────────────────────────────────── -->
      <div class="wn-slide">
        <div class="wn-eyebrow"><span class="ojt-ui-step-num">2</span><span class="ojt-ui-step-label">Step 2 of 8</span></div>
        <div class="ojt-ui-icon">📊</div>
        <h2 class="ojt-ui-title">Your three key numbers</h2>
        <p class="ojt-ui-body" style="margin-bottom:16px;">
          Right below the nav - your current standing at a glance. These update instantly every time you save a log.
        </p>
        <div class="ojt-ui-preview">
          <div class="ojt-ui-preview-label">Stats row</div>
          <div class="r-stat-grid r-stat-grid-lg">
            <div class="r-stat-cell r-stat-cell-lg"><span class="r-stat-lbl">Required</span><span class="r-stat-val r-stat-val-lg"><?= $req_hrs ?><span class="r-stat-unit">h</span></span><span class="r-stat-sub">total hours</span></div>
            <div class="r-stat-cell r-stat-cell-lg"><span class="r-stat-lbl">Logged</span><span class="r-stat-val r-stat-val-lg">102<span class="r-stat-unit">h</span></span><span class="r-stat-sub">34% complete</span></div>
            <div class="r-stat-cell r-stat-cell-lg"><span class="r-stat-lbl">Remaining</span><span class="r-stat-val r-stat-val-lg r-stat-warn">198<span class="r-stat-unit">h</span></span><span class="r-stat-sub">hours to go</span></div>
          </div>
        </div>
      </div>

      <!-- ─────────────────────────────────────────────────
           SLIDE 3 · Progress bar
           ───────────────────────────────────────────────── -->
      <div class="wn-slide">
        <div class="wn-eyebrow"><span class="ojt-ui-step-num">3</span><span class="ojt-ui-step-label">Step 3 of 8</span></div>
        <div class="ojt-ui-icon">🎯</div>
        <h2 class="ojt-ui-title">Progress &amp; estimated finish</h2>
        <p class="ojt-ui-body" style="margin-bottom:16px;">
          The bar fills as you log. After <strong>3+ logged days</strong> your estimated completion date appears, based on your daily average.
        </p>
        <div class="ojt-ui-preview">
          <div class="ojt-ui-preview-label">Progress section</div>
          <div class="r-progress-wrap">
            <div class="r-progress-header"><span>Progress</span><span>34%</span></div>
            <div class="r-progress-track">
              <div class="r-progress-fill" style="width:34%"></div>
            </div>
            <div class="r-estimate-block">
              <div class="r-estimate-eyebrow">Estimated Completion</div>
              <div class="r-estimate-date">February 24, 2026</div>
              <div class="r-estimate-sub">Based on avg 6.4 hrs/day over 16 days</div>
              <div class="r-days-pill">
                <span class="r-days-num">20</span>
                <span class="r-days-label">working days to go<br><span style="opacity:.7;">Keep it up, you're making progress!</span></span>
              </div>
            </div>
          </div>
        </div>
      </div>

      <!-- ─────────────────────────────────────────────────
           SLIDE 4 · Calendar
           ───────────────────────────────────────────────── -->
      <div class="wn-slide">
        <div class="wn-eyebrow"><span class="ojt-ui-step-num">4</span><span class="ojt-ui-step-label">Step 4 of 8</span></div>
        <div class="ojt-ui-icon">📅</div>
        <h2 class="ojt-ui-title">Time logs calendar</h2>
        <p class="ojt-ui-body" style="margin-bottom:16px;">
          Your full history as a calendar. Switch between <strong>Scroll</strong>, <strong>Paged</strong>, and <strong>Heatmap</strong> views. <strong>Tap any day</strong> to view, edit, or add hours.
        </p>
        <div class="ojt-ui-preview">
          <div class="ojt-ui-preview-label">Time logs - January 2026</div>
          <div class="r-cal-wrap">
            <div class="r-cal-header">
              <span>January 2026</span>
              <div class="r-view-btns">
                <span class="r-view-btn r-view-active">≡</span>
                <span class="r-view-btn">‹›</span>
                <span class="r-view-btn">⠿</span>
              </div>
            </div>
            <div class="r-cal-grid">
              <?php foreach (['S', 'M', 'T', 'W', 'T', 'F', 'S'] as $d): ?><div class="r-cal-dh"><?= $d ?></div><?php endforeach; ?>
              <?php for ($i = 0; $i < 6; $i++): ?><div class="r-cal-cell r-cal-empty"></div><?php endfor; ?>
              <?php
              $cells = [
                [1, '', ''],
                [2, '', ''],
                [3, '', ''],
                [4, '', ''],
                [5, 'r-absent', '0h'],
                [6, '', ''],
                [7, '', ''],
                [8, '', ''],
                [9, '', ''],
                [10, 'r-full', '8h'],
                [11, 'r-full', '8h'],
                [12, 'r-full', '9h'],
                [13, 'r-absent', '0h'],
                [14, '', ''],
                [15, '', ''],
                [16, '', ''],
                [17, 'r-full', '7h'],
                [18, 'r-partial', '4h'],
                [19, 'r-full', '8h'],
                [20, 'r-today r-full', '8h'],
              ];
              foreach ($cells as [$day, $cls, $hrs]): ?>
                <div class="r-cal-cell <?= $cls ?>">
                  <span class="r-cal-num <?= $cls === 'r-today r-full' ? 'r-cal-today-num' : '' ?>"><?= $day ?></span>
                  <?php if ($hrs): ?><span class="r-cal-hrs"><?= $hrs ?></span><?php endif; ?>
                  <?php if (!$hrs && $cls === ''): ?><span class="r-cal-add">+</span><?php endif; ?>
                </div>
              <?php endforeach; ?>
            </div>
          </div>
        </div>
      </div>

      <!-- ─────────────────────────────────────────────────
           SLIDE 5 · Color legend
           ───────────────────────────────────────────────── -->
      <div class="wn-slide">
        <div class="wn-eyebrow"><span class="ojt-ui-step-num">5</span><span class="ojt-ui-step-label">Step 5 of 8</span></div>
        <div class="ojt-ui-icon">🎨</div>
        <h2 class="ojt-ui-title">Reading the colors</h2>
        <p class="ojt-ui-body" style="margin-bottom:16px;">
          Every cell is color-coded at a glance. Log <strong>0 hours</strong> on absent days - blank future dates make your estimate appear earlier than it really is!
        </p>
        <div class="ojt-ui-preview">
          <div class="ojt-ui-preview-label">Cell colors</div>
          <div class="r-legend-grid">
            <div class="r-legend-row">
              <div class="r-legend-cell"><span class="r-cal-num">5</span><span class="r-cal-add">+</span></div>
              <div class="r-legend-desc"><strong>No color</strong><span>No entry yet</span></div>
            </div>
            <div class="r-legend-row">
              <div class="r-legend-cell r-absent"><span class="r-cal-num">13</span><span class="r-cal-hrs">0h</span></div>
              <div class="r-legend-desc"><strong>Yellow</strong><span>Absent / 0 hours</span></div>
            </div>
            <div class="r-legend-row">
              <div class="r-legend-cell r-partial"><span class="r-cal-num">18</span><span class="r-cal-hrs">4h</span></div>
              <div class="r-legend-desc"><strong>Light green</strong><span>Partial day - less than 6h</span></div>
            </div>
            <div class="r-legend-row">
              <div class="r-legend-cell r-full"><span class="r-cal-num">10</span><span class="r-cal-hrs">8h</span></div>
              <div class="r-legend-desc"><strong>Green</strong><span>Full day - 6h or more</span></div>
            </div>
          </div>
        </div>
      </div>

      <!-- ─────────────────────────────────────────────────
           SLIDE 6 · Log Hours - Single Entry
           ───────────────────────────────────────────────── -->
      <div class="wn-slide">
        <div class="wn-eyebrow"><span class="ojt-ui-step-num">6</span><span class="ojt-ui-step-label">Step 6 of 8</span></div>
        <div class="ojt-ui-icon">⏱️</div>
        <h2 class="ojt-ui-title">Logging your hours</h2>
        <p class="ojt-ui-body" style="margin-bottom:16px;">
          Tap <strong>+ Log Hours</strong> in the nav to open the log form. Pick a date, enter hours &amp; minutes, and optionally add Time In/Out and remarks.
        </p>
        <div class="ojt-ui-preview">
          <div class="ojt-ui-preview-label">Log Hours - Single Entry</div>
          <div class="r-section-label">Single Entry</div>
          <div class="r-section-title">Log One Day</div>
          <div class="r-form-row">
            <div class="r-form-group">
              <div class="r-form-label">Date</div>
              <div class="r-form-input r-form-input-date"><svg width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round">
                  <rect x="3" y="4" width="18" height="18" rx="2" ry="2" />
                  <line x1="16" y1="2" x2="16" y2="6" />
                  <line x1="8" y1="2" x2="8" y2="6" />
                  <line x1="3" y1="10" x2="21" y2="10" />
                </svg> Today</div>
            </div>
            <div class="r-form-group">
              <div class="r-form-label">Hours</div>
              <div class="r-form-input r-form-input-num">8</div>
            </div>
            <div class="r-form-group">
              <div class="r-form-label">Minutes</div>
              <div class="r-form-input r-form-input-num">0</div>
            </div>
          </div>
          <div class="r-time-preview">→ 8h total</div>
          <div class="r-tio-toggle">
            <span class="r-tio-icon">🕐</span>
            <span><span class="r-section-label" style="margin:0;font-size:0.58rem;">Optional</span><span class="r-tio-title">Time In / Out &amp; Breaks</span></span>
            <span class="r-tio-chevron">▸</span>
          </div>
          <div class="r-tio-body">
            <div class="r-tio-row"><span class="r-tio-dot" style="background:#4ade80;"></span><span class="r-tio-field-label">Time In</span>
              <div class="r-tio-input">08:00 AM</div>
              <div class="r-tio-now">Now</div>
            </div>
            <div class="r-tio-row"><span class="r-tio-dot" style="background:#f87171;"></span><span class="r-tio-field-label">Time Out</span>
              <div class="r-tio-input">05:00 PM</div>
              <div class="r-tio-now">Now</div>
            </div>
            <div class="r-tio-divider"></div>
            <div class="r-tio-row"><span class="r-tio-dot" style="background:#fbbf24;"></span><span class="r-tio-field-label">Lunch</span>
              <div class="r-tio-input r-tio-input-sm">12:00 PM</div><span style="font-size:.62rem;color:var(--text-muted);">–</span>
              <div class="r-tio-input r-tio-input-sm">1:00 PM</div>
            </div>
            <div class="r-tio-chips">
              <div class="r-tio-chip r-tio-chip-primary">
                <div class="r-tio-chip-val">8h</div>
                <div class="r-tio-chip-lbl">Net</div>
              </div>
              <div class="r-tio-chip">
                <div class="r-tio-chip-val">9h</div>
                <div class="r-tio-chip-lbl">Gross</div>
              </div>
              <div class="r-tio-chip">
                <div class="r-tio-chip-val">-1h</div>
                <div class="r-tio-chip-lbl">Deducted</div>
              </div>
            </div>
          </div>
          <div class="r-form-group" style="margin-top:10px;">
            <div class="r-form-label">Remarks / Tasks</div>
            <div class="r-form-textarea">Attended daily stand-up, worked on project documentation…</div>
          </div>
          <div class="r-btn-row">
            <div class="r-btn r-btn-primary">Save Day</div>
            <div class="r-btn r-btn-orange">Mark as No Duty (0 hrs)</div>
          </div>
        </div>
      </div>

      <!-- ─────────────────────────────────────────────────
           SLIDE 7 · Bulk Entry & Tips
           ───────────────────────────────────────────────── -->
      <div class="wn-slide">
        <div class="wn-eyebrow"><span class="ojt-ui-step-num">7</span><span class="ojt-ui-step-label">Step 7 of 8</span></div>
        <div class="ojt-ui-icon">📋</div>
        <h2 class="ojt-ui-title">Bulk entry &amp; quick tips</h2>
        <p class="ojt-ui-body" style="margin-bottom:16px;">
          Missed a few days? Use <strong>Fill Past Days</strong> to log a date range at once. Weekends and already-logged days are skipped automatically.
        </p>
        <div class="ojt-ui-preview">
          <div class="ojt-ui-preview-label">Bulk Entry - Fill Past Days</div>
          <div class="r-bulk-header"><span><span class="r-section-label" style="margin:0;font-size:0.58rem;">Bulk Entry</span><span class="r-bulk-title">Fill Past Days</span></span><span class="r-tio-chevron">▾</span></div>
          <div class="r-bulk-body">
            <div class="r-form-row r-form-row-3">
              <div class="r-form-group">
                <div class="r-form-label">From</div>
                <div class="r-form-input r-form-input-date"><svg width="10" height="10" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round">
                    <rect x="3" y="4" width="18" height="18" rx="2" ry="2" />
                    <line x1="16" y1="2" x2="16" y2="6" />
                    <line x1="8" y1="2" x2="8" y2="6" />
                    <line x1="3" y1="10" x2="21" y2="10" />
                  </svg> Jan 1</div>
              </div>
              <div class="r-form-group">
                <div class="r-form-label">To</div>
                <div class="r-form-input r-form-input-date"><svg width="10" height="10" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round">
                    <rect x="3" y="4" width="18" height="18" rx="2" ry="2" />
                    <line x1="16" y1="2" x2="16" y2="6" />
                    <line x1="8" y1="2" x2="8" y2="6" />
                    <line x1="3" y1="10" x2="21" y2="10" />
                  </svg> Jan 20</div>
              </div>
              <div class="r-form-group">
                <div class="r-form-label">Hrs/Day</div>
                <div class="r-form-input r-form-input-num">8</div>
              </div>
            </div>
            <div class="r-day-chips">
              <?php foreach ([['Mon', true], ['Tue', true], ['Wed', true], ['Thu', true], ['Fri', true], ['Sat', false], ['Sun', false]] as [$d, $on]): ?>
                <div class="r-day-chip <?= $on ? 'r-day-chip-on' : '' ?>"><?= $d ?></div>
              <?php endforeach; ?>
            </div>
            <div class="r-btn-row" style="margin-top:10px;">
              <div class="r-btn r-btn-primary">Fill Days</div>
            </div>
          </div>
        </div>
        <div class="r-tips-list">
          <div class="r-tips-item"><span class="r-tips-icon">💡</span><span><strong>Clock in now</strong> - set Time In, leave Time Out blank, then fill it in at end of day.</span></div>
          <div class="r-tips-item"><span class="r-tips-icon">📅</span><span><strong>Pre-log absences</strong> - mark 0-hour days so your estimate stays accurate.</span></div>
          <div class="r-tips-item"><span class="r-tips-icon">✏️</span><span><strong>Edit any log</strong> - tap a calendar day to update hours or remarks inline.</span></div>
        </div>
      </div>

      <!-- ─────────────────────────────────────────────────
           SLIDE 8 · Done
           ───────────────────────────────────────────────── -->
      <div class="wn-slide">
        <div class="wn-eyebrow"><span class="ojt-ui-badge">All done!</span></div>
        <div class="ojt-ui-icon">🎓</div>
        <h2 class="ojt-ui-title">You're all set, <?= $first_name ?>!</h2>
        <p class="ojt-ui-body" style="margin-bottom:20px;">
          You have <strong><?= $req_hrs ?> hours</strong> to complete - start logging and watch that bar climb! 💪<br><br>
          Relaunch this tour any time from the <strong>Tour icon</strong> in the top nav.
        </p>
        <div class="ojt-ui-feature-card">
          <div class="ojt-ui-feature-icon">
            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="var(--accent)" stroke-width="2" stroke-linecap="round">
              <polyline points="20 6 9 17 4 12" />
            </svg>
          </div>
          <div>
            <div class="ojt-ui-feature-label">Ready to go</div>
            <div class="ojt-ui-feature-text">Hit <strong>Close Tour</strong> below and start logging!</div>
          </div>
        </div>
      </div>

    </div><!-- /tut-track -->
  </div>

  <!-- Footer -->
  <div class="ojt-ui-footer wn-footer">
    <div class="ojt-ui-pips" id="tut-dots">
      <?php for ($i = 0; $i < 9; $i++): ?>
        <button class="ojt-ui-pip <?= $i === 0 ? 'on' : '' ?>" aria-label="Slide <?= $i + 1 ?>"></button>
      <?php endfor; ?>
    </div>
    <div class="ojt-ui-actions">
      <button id="tut-btn-prev" class="ojt-ui-btn-back hidden" onclick="tutPrev()">
        <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round">
          <polyline points="15 18 9 12 15 6" />
        </svg>
        Back
      </button>
      <button id="tut-btn-next" class="ojt-ui-btn-next" onclick="tutNext()">
        Next <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round">
          <polyline points="9 18 15 12 9 6" />
        </svg>
      </button>
    </div>
  </div>

  <button class="ojt-ui-skip" onclick="closeTutorial()">Skip - close tour</button>

</div><!-- /tut-modal -->

<!-- ═══════════════════════════════════════════════════════════
     TUTORIAL MODAL STYLES
     ═══════════════════════════════════════════════════════════ -->
<style>
  /* ── Backdrop ─────────────────────────────────────────────── */
  #tut-backdrop {
    position: fixed;
    inset: 0;
    z-index: 99989;
    background: rgba(0, 0, 0, 0.5);
    backdrop-filter: blur(6px);
    -webkit-backdrop-filter: blur(6px);
    opacity: 0;
    transition: opacity 0.32s cubic-bezier(0.16, 1, 0.3, 1);
  }

  /* ── Modal card ───────────────────────────────────────────── */
  #tut-modal {
    position: fixed;
    left: 50%;
    top: 50%;
    transform: translate(-50%, -52%) scale(0.94);
    z-index: 99991;
    width: min(480px, 92vw);
    max-height: 92dvh;
    display: flex;
    flex-direction: column;
    background: var(--surface);
    border: 1px solid var(--border2);
    border-radius: 24px;
    box-shadow:
      inset 0 2px 0 rgba(255, 255, 255, 0.06),
      0 32px 80px rgba(0, 0, 0, 0.28),
      0 8px 24px rgba(0, 0, 0, 0.10);
    overflow: hidden;
    opacity: 0;
    transition:
      opacity 0.32s cubic-bezier(0.16, 1, 0.3, 1),
      transform 0.38s cubic-bezier(0.16, 1, 0.3, 1);
  }

  /* Visible state */
  #tut-modal.tut-open {
    opacity: 1;
    transform: translate(-50%, -50%) scale(1);
  }

  /* Close button position */
  .tut-x {
    position: absolute;
    top: 14px;
    right: 14px;
    z-index: 20;
    pointer-events: auto;
  }

  /* ── Slide scroll area ────────────────────────────────────── */
  .wn-slides-wrap {
    overflow: hidden;
    flex: 1;
    min-height: 0;
  }

  .wn-slide {
    overflow-y: auto;
    max-height: calc(92dvh - 130px);
    box-sizing: border-box;
    padding: 52px 28px 24px;
  }

  /* ── Slide animations ─────────────────────────────────────── */
  .wn-slide.tut-active .ojt-ui-icon {
    animation: ojtIconPop 0.4s cubic-bezier(0.34, 1.56, 0.64, 1) 0.06s both;
  }

  .wn-slide.tut-active .ojt-ui-title {
    animation: ojtFadeUp 0.32s cubic-bezier(0.16, 1, 0.3, 1) 0.10s both;
  }

  .wn-slide.tut-active .ojt-ui-body {
    animation: ojtFadeUp 0.32s cubic-bezier(0.16, 1, 0.3, 1) 0.15s both;
  }

  .wn-slide.tut-active .ojt-ui-feature-card,
  .wn-slide.tut-active .ojt-ui-preview,
  .wn-slide.tut-active .r-tips-list {
    animation: ojtFadeUp 0.35s cubic-bezier(0.16, 1, 0.3, 1) 0.18s both;
  }

  /* ════════════════════════════════════════════════════════════
   REPLICA COMPONENTS  (r- prefix)
   ════════════════════════════════════════════════════════════ */

  .r-tip {
    display: flex;
    align-items: flex-start;
    gap: 5px;
    margin-top: 10px;
    font-size: 0.71rem;
    color: var(--text-muted);
    line-height: 1.5;
  }

  /* Nav */
  .r-nav {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 8px;
    background: color-mix(in srgb, var(--surface) 88%, transparent);
    backdrop-filter: blur(12px);
    border: 1px solid var(--border);
    border-radius: 12px;
    padding: 8px 12px;
  }

  .r-nav-brand {
    display: flex;
    align-items: center;
    gap: 7px;
    min-width: 0;
  }

  .r-avatar {
    width: 26px;
    height: 26px;
    border-radius: 50%;
    background: var(--accent);
    color: var(--on-accent);
    font-size: 0.65rem;
    font-weight: 700;
    display: flex;
    align-items: center;
    justify-content: center;
    flex-shrink: 0;
    box-shadow: 0 0 0 2px color-mix(in srgb, var(--accent) 25%, transparent);
  }

  .r-name {
    font-size: 0.72rem;
    font-weight: 600;
    color: var(--text);
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
    max-width: 80px;
  }

  .r-nav-right {
    display: flex;
    align-items: center;
    gap: 5px;
    flex-shrink: 0;
  }

  .r-icon-group {
    display: flex;
    align-items: center;
    gap: 1px;
    background: var(--surface2);
    border: 1px solid var(--border2);
    border-radius: 9px;
    padding: 2px;
  }

  .r-icon-btn {
    width: 24px;
    height: 24px;
    border-radius: 6px;
    display: flex;
    align-items: center;
    justify-content: center;
    color: var(--text-muted);
    flex-shrink: 0;
  }

  .r-icon-star {
    color: var(--accent);
  }

  .r-icon-logout {
    color: var(--text-light);
  }

  .r-icon-sep {
    width: 1px;
    height: 14px;
    background: var(--border2);
    margin: 0 1px;
  }

  .r-hl {
    background: color-mix(in srgb, var(--accent) 12%, transparent);
    color: var(--accent) !important;
    outline: 1.5px solid var(--accent);
    outline-offset: -1px;
    border-radius: 6px;
  }

  .r-log-btn {
    background: var(--accent);
    color: var(--on-accent);
    font-size: 0.62rem;
    font-weight: 700;
    padding: 5px 8px;
    border-radius: 7px;
    white-space: nowrap;
    box-shadow: 0 2px 6px color-mix(in srgb, var(--accent) 35%, transparent);
    display: flex;
    align-items: center;
    gap: 4px;
  }

  /* Stats */
  .r-stat-grid {
    display: grid;
    grid-template-columns: repeat(3, 1fr);
    gap: 1px;
    background: var(--border);
    border: 1px solid var(--border);
    border-radius: 10px;
    overflow: hidden;
    box-shadow: var(--shadow-sm);
  }

  .r-stat-cell {
    background: var(--surface);
    padding: 10px;
    display: flex;
    flex-direction: column;
    gap: 3px;
  }

  .r-stat-cell-lg {
    padding: 14px;
  }

  .r-stat-lbl {
    font-size: 0.58rem;
    letter-spacing: 0.1em;
    text-transform: uppercase;
    color: var(--text-light);
  }

  .r-stat-val {
    font-size: 1.15rem;
    font-weight: 600;
    color: var(--text);
    line-height: 1;
    font-family: var(--font-head, inherit);
  }

  .r-stat-val-lg {
    font-size: 1.55rem;
  }

  .r-stat-unit {
    font-size: 0.7rem;
    font-weight: 400;
    color: var(--text-light);
    margin-left: 1px;
  }

  .r-stat-warn {
    color: var(--warn-dk);
  }

  .r-stat-sub {
    font-size: 0.6rem;
    color: var(--text-light);
  }

  /* Progress */
  .r-progress-wrap {
    background: var(--surface);
    border: 1px solid var(--border);
    border-radius: 12px;
    padding: 14px 16px;
    box-shadow: var(--shadow-sm);
  }

  .r-progress-header {
    display: flex;
    justify-content: space-between;
    font-size: 0.65rem;
    letter-spacing: 0.08em;
    text-transform: uppercase;
    color: var(--text-light);
    margin-bottom: 8px;
  }

  .r-progress-track {
    height: 6px;
    background: var(--surface2);
    border-radius: 99px;
    overflow: hidden;
  }

  .r-progress-fill {
    height: 100%;
    background: linear-gradient(90deg, var(--accent), var(--accent-dk));
    border-radius: 99px;
  }

  .r-estimate-block {
    background: var(--accent-lt);
    border: 1px solid color-mix(in srgb, var(--accent) 20%, transparent);
    border-radius: 9px;
    padding: 12px 14px;
    margin-top: 12px;
  }

  .r-estimate-eyebrow {
    font-size: 0.58rem;
    text-transform: uppercase;
    letter-spacing: 0.09em;
    opacity: .7;
    margin-bottom: 3px;
    color: var(--accent-dk);
  }

  .r-estimate-date {
    font-size: 0.88rem;
    font-weight: 700;
    color: var(--accent-dk);
  }

  .r-estimate-sub {
    font-size: 0.65rem;
    margin-top: 2px;
    opacity: .75;
    color: var(--accent-dk);
  }

  .r-days-pill {
    display: inline-flex;
    align-items: center;
    gap: 7px;
    background: var(--surface2);
    border: 1px solid var(--border2);
    border-radius: 8px;
    padding: 5px 11px;
    margin-top: 9px;
  }

  .r-days-num {
    font-size: 1.1rem;
    font-weight: 700;
    color: var(--accent-dk);
    line-height: 1;
  }

  .r-days-label {
    font-size: 0.62rem;
    color: var(--text-muted);
    line-height: 1.4;
  }

  /* Calendar */
  .r-cal-wrap {
    background: var(--surface);
    border: 1px solid var(--border);
    border-radius: 10px;
    overflow: hidden;
    box-shadow: var(--shadow-sm);
  }

  .r-cal-header {
    display: flex;
    align-items: center;
    justify-content: space-between;
    padding: 8px 12px;
    font-size: 0.75rem;
    font-weight: 600;
    color: var(--text);
    border-bottom: 1px solid var(--border);
    background: var(--surface2);
  }

  .r-view-btns {
    display: flex;
    gap: 1px;
    background: var(--surface);
    border: 1px solid var(--border2);
    border-radius: 6px;
    padding: 2px;
  }

  .r-view-btn {
    padding: 2px 7px;
    border-radius: 4px;
    font-size: 0.68rem;
    color: var(--text-muted);
    cursor: default;
  }

  .r-view-active {
    background: var(--surface2);
    color: var(--text);
    box-shadow: 0 1px 3px rgba(0, 0, 0, .07);
  }

  .r-cal-grid {
    display: grid;
    grid-template-columns: repeat(7, 1fr);
    gap: 1px;
    background: var(--border);
  }

  .r-cal-dh {
    background: var(--surface2);
    text-align: center;
    padding: 4px 2px;
    font-size: 0.55rem;
    letter-spacing: .06em;
    text-transform: uppercase;
    color: var(--text-light);
    font-weight: 500;
  }

  .r-cal-cell {
    background: var(--surface);
    min-height: 38px;
    padding: 4px 5px;
    display: flex;
    flex-direction: column;
    gap: 2px;
  }

  .r-cal-empty {
    background: var(--bg);
  }

  .r-absent {
    background: var(--cal-absent);
  }

  .r-partial {
    background: var(--cal-partial);
  }

  .r-full {
    background: var(--cal-full);
  }

  .r-today {
    outline: 1.5px solid var(--accent);
    outline-offset: -1.5px;
  }

  .r-cal-num {
    font-size: 0.58rem;
    font-weight: 500;
    color: var(--text-muted);
    line-height: 1;
  }

  .r-cal-today-num {
    background: var(--accent);
    color: var(--on-accent);
    border-radius: 50%;
    width: 14px;
    height: 14px;
    display: flex;
    align-items: center;
    justify-content: center;
    font-size: 0.52rem;
  }

  .r-cal-hrs {
    font-size: 0.68rem;
    font-weight: 600;
    color: var(--text);
    font-family: var(--font-head, inherit);
  }

  .r-cal-add {
    font-size: 0.6rem;
    color: var(--text-light);
    margin-top: auto;
  }

  /* Legend */
  .r-legend-grid {
    display: flex;
    flex-direction: column;
    gap: 8px;
  }

  .r-legend-row {
    display: flex;
    align-items: center;
    gap: 12px;
  }

  .r-legend-cell {
    width: 44px;
    height: 36px;
    border-radius: 6px;
    background: var(--surface);
    border: 1px solid var(--border);
    flex-shrink: 0;
    display: flex;
    flex-direction: column;
    padding: 4px 5px;
    gap: 2px;
  }

  .r-legend-cell.r-absent {
    background: var(--cal-absent);
    border-color: color-mix(in srgb, var(--cal-absent) 60%, var(--border));
  }

  .r-legend-cell.r-partial {
    background: var(--cal-partial);
    border-color: color-mix(in srgb, var(--cal-partial) 60%, var(--border));
  }

  .r-legend-cell.r-full {
    background: var(--cal-full);
    border-color: color-mix(in srgb, var(--cal-full) 60%, var(--border));
  }

  .r-legend-desc {
    display: flex;
    flex-direction: column;
    gap: 1px;
  }

  .r-legend-desc strong {
    font-size: 0.78rem;
    font-weight: 600;
    color: var(--text);
  }

  .r-legend-desc span {
    font-size: 0.7rem;
    color: var(--text-muted);
  }

  /* Log Hours form */
  .r-section-label {
    font-size: 0.58rem;
    text-transform: uppercase;
    letter-spacing: .09em;
    color: var(--accent);
    font-weight: 600;
    margin-bottom: 2px;
  }

  .r-section-title {
    font-size: 0.88rem;
    font-weight: 600;
    color: var(--text);
    margin-bottom: 10px;
    font-family: var(--font-head, inherit);
  }

  .r-form-row {
    display: grid;
    grid-template-columns: repeat(3, 1fr);
    gap: 8px;
    margin-bottom: 4px;
  }

  .r-form-row-3 {
    grid-template-columns: 1fr 1fr 72px;
  }

  .r-form-group {
    display: flex;
    flex-direction: column;
    gap: 4px;
  }

  .r-form-label {
    font-size: 0.6rem;
    color: var(--text-light);
    letter-spacing: .04em;
  }

  .r-form-input {
    background: var(--surface2);
    border: 1px solid var(--border2);
    border-radius: 8px;
    padding: 6px 8px;
    font-size: 0.72rem;
    color: var(--text);
    display: flex;
    align-items: center;
    gap: 5px;
  }

  .r-form-input-num {
    font-family: var(--font-head, inherit);
    font-size: 0.8rem;
    font-weight: 600;
  }

  .r-form-input-date {
    font-size: 0.68rem;
  }

  .r-time-preview {
    font-size: 0.68rem;
    color: var(--accent-dk);
    margin-bottom: 8px;
    padding-left: 2px;
  }

  .r-form-textarea {
    background: var(--surface2);
    border: 1px solid var(--border2);
    border-radius: 8px;
    padding: 8px 10px;
    font-size: 0.68rem;
    color: var(--text-muted);
    line-height: 1.5;
    min-height: 40px;
  }

  .r-tio-toggle {
    display: flex;
    align-items: center;
    gap: 8px;
    background: var(--surface2);
    border: 1px solid var(--border2);
    border-radius: 10px;
    padding: 8px 12px;
    margin-bottom: 6px;
    cursor: default;
  }

  .r-tio-icon {
    font-size: 0.85rem;
  }

  .r-tio-title {
    display: block;
    font-size: 0.72rem;
    font-weight: 600;
    color: var(--text);
  }

  .r-tio-chevron {
    margin-left: auto;
    font-size: 0.65rem;
    color: var(--text-muted);
  }

  .r-tio-body {
    background: var(--bg);
    border: 1px solid var(--border);
    border-radius: 10px;
    padding: 10px 12px;
    margin-bottom: 8px;
    display: flex;
    flex-direction: column;
    gap: 6px;
  }

  .r-tio-row {
    display: flex;
    align-items: center;
    gap: 6px;
  }

  .r-tio-dot {
    width: 7px;
    height: 7px;
    border-radius: 50%;
    flex-shrink: 0;
  }

  .r-tio-field-label {
    font-size: 0.62rem;
    color: var(--text-muted);
    width: 50px;
    flex-shrink: 0;
  }

  .r-tio-input {
    background: var(--surface);
    border: 1px solid var(--border2);
    border-radius: 6px;
    padding: 4px 7px;
    font-size: 0.68rem;
    color: var(--text);
    flex: 1;
  }

  .r-tio-input-sm {
    flex: none;
    width: 68px;
  }

  .r-tio-now {
    background: var(--surface2);
    border: 1px solid var(--border2);
    border-radius: 5px;
    padding: 3px 7px;
    font-size: 0.58rem;
    color: var(--text-muted);
    cursor: default;
    flex-shrink: 0;
  }

  .r-tio-divider {
    height: 1px;
    background: var(--border);
    margin: 2px 0;
  }

  .r-tio-chips {
    display: flex;
    gap: 6px;
    margin-top: 4px;
  }

  .r-tio-chip {
    flex: 1;
    background: var(--surface);
    border: 1px solid var(--border2);
    border-radius: 8px;
    padding: 6px 4px;
    text-align: center;
  }

  .r-tio-chip-primary {
    background: color-mix(in srgb, var(--accent) 10%, var(--surface));
    border-color: color-mix(in srgb, var(--accent) 25%, transparent);
  }

  .r-tio-chip-val {
    font-size: 0.82rem;
    font-weight: 700;
    color: var(--text);
    font-family: var(--font-head, inherit);
  }

  .r-tio-chip-lbl {
    font-size: 0.55rem;
    color: var(--text-muted);
    text-transform: uppercase;
    letter-spacing: .06em;
  }

  .r-btn-row {
    display: flex;
    gap: 7px;
    flex-wrap: wrap;
    margin-top: 10px;
  }

  .r-btn {
    padding: 7px 12px;
    border-radius: 8px;
    font-size: 0.68rem;
    font-weight: 700;
    cursor: default;
    flex-shrink: 0;
  }

  .r-btn-primary {
    background: var(--accent);
    color: var(--on-accent);
    box-shadow: 0 2px 6px color-mix(in srgb, var(--accent) 35%, transparent);
  }

  .r-btn-orange {
    background: color-mix(in srgb, #f97316 12%, var(--surface));
    border: 1px solid color-mix(in srgb, #f97316 30%, transparent);
    color: #c2550a;
  }

  /* Bulk */
  .r-bulk-header {
    display: flex;
    align-items: center;
    justify-content: space-between;
    padding: 10px 14px;
    background: var(--surface2);
    border: 1px solid var(--border2);
    border-radius: 10px 10px 0 0;
    cursor: default;
  }

  .r-bulk-title {
    display: block;
    font-size: 0.82rem;
    font-weight: 600;
    color: var(--text);
    font-family: var(--font-head, inherit);
  }

  .r-bulk-body {
    padding: 12px 14px;
    background: var(--surface);
    border: 1px solid var(--border2);
    border-top: none;
    border-radius: 0 0 10px 10px;
    margin-bottom: 12px;
  }

  .r-day-chips {
    display: flex;
    gap: 5px;
    margin-top: 10px;
    flex-wrap: wrap;
  }

  .r-day-chip {
    padding: 5px 9px;
    border-radius: 7px;
    font-size: 0.65rem;
    font-weight: 600;
    background: var(--surface2);
    border: 1px solid var(--border2);
    color: var(--text-muted);
    cursor: default;
  }

  .r-day-chip-on {
    background: color-mix(in srgb, var(--accent) 12%, var(--surface));
    border-color: color-mix(in srgb, var(--accent) 30%, transparent);
    color: var(--accent-dk);
  }

  /* Tips */
  .r-tips-list {
    display: flex;
    flex-direction: column;
    gap: 8px;
    margin-top: 12px;
  }

  .r-tips-item {
    display: flex;
    align-items: flex-start;
    gap: 8px;
    background: var(--surface2);
    border: 1px solid var(--border);
    border-radius: 10px;
    padding: 9px 12px;
    font-size: 0.72rem;
    color: var(--text);
    line-height: 1.45;
  }

  .r-tips-icon {
    font-size: 0.85rem;
    flex-shrink: 0;
    margin-top: 1px;
  }

  /* ── Mobile ───────────────────────────────────────────────── */
  @media (max-width: 500px) {
    #tut-modal {
      width: 100%;
      max-width: 100%;
      border-radius: 20px 20px 0 0;
      top: auto;
      bottom: 0;
      left: 0;
      right: 0;
      transform: translateY(20px) scale(0.99);
    }

    #tut-modal.tut-open {
      transform: translateY(0) scale(1);
    }

    .wn-slide {
      max-height: calc(92dvh - 120px);
      padding: 20px 18px 55px !important;
    }

    .r-stat-val-lg {
      font-size: 1.25rem;
    }

    .r-stat-cell-lg {
      padding: 10px 8px;
    }

    .r-form-row {
      grid-template-columns: 1fr 1fr;
    }

    .r-form-row .r-form-group:first-child {
      grid-column: 1 / -1;
    }

    .r-name {
      max-width: 60px;
    }
  }

  @media (max-height: 680px) {
    .wn-slide {
      max-height: calc(100dvh - 120px);
    }

    .ojt-ui-icon {
      font-size: 1.5rem !important;
      margin-bottom: 6px !important;
    }

    .ojt-ui-title {
      font-size: 0.95rem !important;
    }
  }
</style>

<!-- ═══════════════════════════════════════════════════════════
     TUTORIAL MODAL JS
     ═══════════════════════════════════════════════════════════ -->
<script>
  (function() {
    'use strict';

    var TOUR_KEY = 'ojt-tour-done';
    var TOTAL = 9;
    var current = 0;
    var isAnimating = false;

    var backdrop = document.getElementById('tut-backdrop');
    var modal = document.getElementById('tut-modal');
    var track = document.getElementById('tut-track');
    var btnPrev = document.getElementById('tut-btn-prev');
    var btnNext = document.getElementById('tut-btn-next');
    var pips = document.querySelectorAll('#tut-dots .ojt-ui-pip');
    var slides = modal.querySelectorAll('.wn-slide');

    var SVG_NEXT = '<svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round"><polyline points="9 18 15 12 9 6"/></svg>';
    var SVG_CHECK = '<svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round"><polyline points="20 6 9 17 4 12"/></svg>';

    function goTo(idx) {
      if (isAnimating) return;
      current = Math.max(0, Math.min(TOTAL - 1, idx));
      track.style.transform = 'translateX(-' + (current * 100) + '%)';
      slides.forEach(function(s, i) {
        s.classList.remove('tut-active');
        if (i === current) {
          void s.offsetWidth;
          s.classList.add('tut-active');
        }
      });
      pips.forEach(function(p, i) {
        p.classList.toggle('on', i === current);
      });
      btnPrev.classList.toggle('hidden', current === 0);
      if (current === TOTAL - 1) {
        btnNext.innerHTML = SVG_CHECK + ' Close Tour';
        btnNext.onclick = closeTutorial;
      } else {
        btnNext.innerHTML = 'Next ' + SVG_NEXT;
        btnNext.onclick = tutNext;
      }
      isAnimating = true;
      setTimeout(function() {
        isAnimating = false;
      }, 340);
    }

    pips.forEach(function(p, i) {
      p.onclick = function() {
        goTo(i);
      };
    });

    /* Swipe support */
    var tx0 = 0;
    modal.addEventListener('touchstart', function(e) {
      tx0 = e.changedTouches[0].clientX;
    }, {
      passive: true
    });
    modal.addEventListener('touchend', function(e) {
      var dx = e.changedTouches[0].clientX - tx0;
      if (Math.abs(dx) > 45) {
        dx < 0 ? tutNext() : tutPrev();
      }
    }, {
      passive: true
    });

    /* Keyboard arrows - only when open */
    document.addEventListener('keydown', function(e) {
      if (!modal.classList.contains('tut-open')) return;
      if (e.key === 'ArrowRight') tutNext();
      if (e.key === 'ArrowLeft') tutPrev();
      if (e.key === 'Escape') closeTutorial();
    });

    /* Show / hide */
    function show() {
      backdrop.style.display = 'block';
      modal.style.display = 'flex';
      document.body.style.overflow = 'hidden';
      goTo(0);
      requestAnimationFrame(function() {
        requestAnimationFrame(function() {
          backdrop.style.opacity = '1';
          modal.classList.add('tut-open');
        });
      });
    }

    function hide() {
      backdrop.style.opacity = '0';
      modal.classList.remove('tut-open');
      setTimeout(function() {
        backdrop.style.display = 'none';
        modal.style.display = 'none';
        document.body.style.overflow = '';
      }, 400);
    }

    /* Public API */
    window.tutNext = function() {
      goTo(current + 1);
    };
    window.tutPrev = function() {
      goTo(current - 1);
    };
    window.closeTutorial = function() {
      localStorage.setItem(TOUR_KEY, '1');
      hide();
    };
    window.openTutorial = function() {
      show();
    };

    backdrop.addEventListener('click', closeTutorial);

    /* Auto-open on first visit (after whats-new has had its chance) */
    document.addEventListener('DOMContentLoaded', function() {
      if (!localStorage.getItem(TOUR_KEY)) {
        setTimeout(show, 1400);
      }
    });

  })();
</script>