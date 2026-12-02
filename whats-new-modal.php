<?php
// whats-new-modal.php
// Renders the What's New modal AND the shared OJT UI design system.
// Must be included BEFORE ojt-tutorial-overlay.php so the tour bubble
// can inherit all .ojt-ui-* component styles automatically.
if ($_SERVER['REQUEST_METHOD'] !== 'GET') return;

// ── Create new_feature tables if missing ──────────────────────────────
$pdo->exec("
  CREATE TABLE IF NOT EXISTS new_feature (
    id          INT AUTO_INCREMENT PRIMARY KEY,
    feature_key VARCHAR(100) UNIQUE NOT NULL,
    title       VARCHAR(255) NOT NULL,
    description TEXT,
    likes       INT DEFAULT 0,
    dislikes    INT DEFAULT 0,
    created_at  TIMESTAMP DEFAULT CURRENT_TIMESTAMP
  )
");
$pdo->exec("
  CREATE TABLE IF NOT EXISTS new_feature_votes (
    id          INT AUTO_INCREMENT PRIMARY KEY,
    feature_key VARCHAR(100) NOT NULL,
    user_id     INT NOT NULL,
    vote        ENUM('like','dislike') NOT NULL,
    voted_at    TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY unique_vote (feature_key, user_id)
  )
");

// ── Seed features (INSERT IGNORE = safe to run every time) ────────────
// ↓ Only place to touch when adding a new feature ↓
$wn_features = [
  'export_formats'  => ['title' => 'Export to CSV, PDF, XLSX & DOCX',  'description' => 'Download your time logs in four different formats — right from the Export dropdown.'],
  'export_filename' => ['title' => 'Clean, Readable File Names',        'description' => 'Exported files now use a clean format like "OJT Report - Juan dela Cruz - Jan 1, 2025 to Jan 31, 2025".'],
];

$seed = $pdo->prepare("INSERT IGNORE INTO new_feature (feature_key, title, description) VALUES (?, ?, ?)");
foreach ($wn_features as $fk => $meta) {
  $seed->execute([$fk, $meta['title'], $meta['description']]);
}

// ── Create readable view (full_name instead of user_id) ───────────────
try {
  $pdo->exec("
    CREATE OR REPLACE VIEW new_feature_votes_readable AS
    SELECT v.id, v.feature_key, u.full_name, v.vote, v.voted_at
    FROM new_feature_votes v
    LEFT JOIN users u ON u.id = v.user_id
  ");
} catch (Exception $e) { /* silently skip if DB user lacks CREATE VIEW privilege */ }

// ── Load vote counts + current user's vote for all features ───────────
function wnFeatureData($pdo, $userId, $featureKey) {
  $s = $pdo->prepare("SELECT likes, dislikes FROM new_feature WHERE feature_key = ?");
  $s->execute([$featureKey]);
  $row = $s->fetch() ?: ['likes' => 0, 'dislikes' => 0];
  $v = $pdo->prepare("SELECT vote FROM new_feature_votes WHERE feature_key = ? AND user_id = ?");
  $v->execute([$featureKey, $userId]);
  $row['my_vote'] = $v->fetchColumn() ?: '';
  return $row;
}

$wn_votes = [];
foreach (array_keys($wn_features) as $fk) {
  $wn_votes[$fk] = wnFeatureData($pdo, $user['id'], $fk);
}
$wn_csrf = csrfToken();
?>
<style>
  /* ── Close button ──────────────────────────────────────────── */
  .ojt-ui-close {
    display: flex;
    align-items: center;
    justify-content: center;
    width: 28px;
    height: 28px;
    flex-shrink: 0;
    background: var(--surface2, #f0ede8);
    border: 1px solid var(--border, #e2ddd6);
    border-radius: 8px;
    color: var(--text-muted, #78716c);
    cursor: pointer;
    transition: background 0.14s, color 0.14s, transform 0.14s;
  }

  .ojt-ui-close:hover {
    background: var(--border, #e2ddd6);
    color: var(--text, #1c1917);
    transform: scale(1.08);
  }

  /* ── Eyebrow: accent badge ─────────────────────────────────── */
  .ojt-ui-badge {
    font-size: 0.62rem;
    font-weight: 700;
    letter-spacing: 0.1em;
    text-transform: uppercase;
    color: var(--accent, #4a7c59);
    background: color-mix(in srgb, var(--accent, #4a7c59) 10%, transparent);
    border: 1px solid color-mix(in srgb, var(--accent, #4a7c59) 25%, transparent);
    border-radius: 99px;
    padding: 3px 10px;
  }

  /* ── Eyebrow: numbered step circle ────────────────────────── */
  .ojt-ui-step-num {
    width: 22px;
    height: 22px;
    border-radius: 50%;
    background: var(--accent, #4a7c59);
    color: var(--on-accent);
    font-size: 0.65rem;
    font-weight: 700;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    flex-shrink: 0;
  }

  /* ── Eyebrow: "Step N of N" text ───────────────────────────── */
  .ojt-ui-step-label {
    font-size: 0.7rem;
    font-weight: 600;
    color: var(--text-muted, #78716c);
    text-transform: uppercase;
    letter-spacing: 0.06em;
  }

  /* ── Emoji / icon display ──────────────────────────────────── */
  .ojt-ui-icon {
    font-size: 1.9rem;
    line-height: 1;
    margin-bottom: 10px;
  }

  .ojt-ui-icon:empty { display: none; }

  /* ── Panel title ───────────────────────────────────────────── */
  .ojt-ui-title {
    font-size: 1.05rem;
    font-weight: 700;
    color: var(--text, #1c1917);
    line-height: 1.28;
    margin: 0 0 7px;
    font-family: var(--font-head, inherit);
  }

  /* ── Panel body copy ───────────────────────────────────────── */
  .ojt-ui-body {
    font-size: 0.81rem;
    color: var(--text-muted, #78716c);
    line-height: 1.65;
    margin: 0;
  }

  .ojt-ui-body strong { color: var(--text, #1c1917); font-weight: 600; }

  /* ── Inline chip / kbd tag ─────────────────────────────────── */
  .ojt-ui-chip {
    display: inline-block;
    background: var(--surface2, #f0ede8);
    border: 1px solid var(--border, #e2ddd6);
    border-radius: 6px;
    padding: 2px 8px;
    font-size: 0.72rem;
    font-weight: 500;
    color: var(--text-muted, #78716c);
    white-space: nowrap;
  }

  /* ── Panel footer strip ────────────────────────────────────── */
  .ojt-ui-footer {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 8px;
    border-top: 1px solid var(--border, #e2ddd6);
    background: color-mix(in srgb, var(--surface2, #f0ede8) 55%, var(--surface, #fff));
  }

  /* ── Button group wrapper ──────────────────────────────────── */
  .ojt-ui-actions {
    display: flex;
    align-items: center;
    gap: 6px;
  }

  /* ── Back / Next buttons ───────────────────────────────────── */
  .ojt-ui-btn-back,
  .ojt-ui-btn-next {
    display: inline-flex;
    align-items: center;
    gap: 5px;
    padding: 7px 14px;
    border-radius: 10px;
    font-size: 0.77rem;
    font-weight: 600;
    line-height: 1;
    cursor: pointer;
    border: none;
    white-space: nowrap;
    font-family: inherit;
    transition: filter 0.15s, transform 0.15s, color 0.15s, border-color 0.15s, opacity 0.2s;
  }

  .ojt-ui-btn-next { background: var(--accent, #4a7c59); color: var(--on-accent); }
  .ojt-ui-btn-next:hover { filter: brightness(1.1); transform: translateY(-1px); }
  .ojt-ui-btn-next:active { transform: translateY(0) scale(0.97); filter: brightness(0.95); }

  .ojt-ui-btn-back {
    background: var(--surface, #fff);
    color: var(--text-muted, #78716c);
    border: 1px solid var(--border, #e2ddd6);
  }
  .ojt-ui-btn-back:hover { color: var(--text, #1c1917); border-color: var(--text-light, #a8a29e); transform: translateY(-1px); }
  .ojt-ui-btn-back:active { transform: translateY(0) scale(0.97); }
  .ojt-ui-btn-back[disabled], .ojt-ui-btn-back.hidden { opacity: 0; pointer-events: none; }

  /* ── Progress pips ─────────────────────────────────────────── */
  .ojt-ui-pips { display: flex; gap: 4px; align-items: center; }
  .ojt-ui-pip {
    width: 6px; height: 6px; border-radius: 50%;
    background: var(--border, #e2ddd6);
    cursor: pointer;
    transition: background 0.25s, width 0.25s cubic-bezier(0.34, 1.56, 0.64, 1), border-radius 0.25s;
    border: none; padding: 0; flex-shrink: 0;
  }
  .ojt-ui-pip.on { background: var(--accent, #4a7c59); width: 18px; border-radius: 3px; }
  .ojt-ui-pip:hover:not(.on) { background: var(--text-light, #a8a29e); }

  /* ── Skip / dismiss link ───────────────────────────────────── */
  .ojt-ui-skip {
    display: block; width: 100%; background: none;
    border: none; border-top: 1px solid var(--border, #e2ddd6);
    font-size: 0.72rem; color: var(--text-light, #a8a29e);
    cursor: pointer; font-family: inherit; padding: 10px 18px 14px;
    transition: color 0.15s; text-align: center; letter-spacing: 0.01em;
  }
  .ojt-ui-skip:hover { color: var(--text, #1c1917); }

  /* ── Feature card ──────────────────────────────────────────── */
  .ojt-ui-feature-card {
    display: flex; align-items: flex-start; gap: 14px;
    background: color-mix(in srgb, var(--accent, #4a7c59) 6%, var(--bg, #f5f3ef));
    border: 1px solid color-mix(in srgb, var(--accent, #4a7c59) 18%, transparent);
    border-radius: 14px; padding: 16px 18px;
  }
  .ojt-ui-feature-icon {
    width: 40px; height: 40px; border-radius: 50%; flex-shrink: 0;
    background: color-mix(in srgb, var(--accent, #4a7c59) 13%, transparent);
    display: flex; align-items: center; justify-content: center;
  }
  .ojt-ui-feature-label { font-size: 0.8rem; font-weight: 600; color: var(--text, #1c1917); margin-bottom: 4px; }
  .ojt-ui-feature-text { font-size: 0.76rem; color: var(--text-muted, #78716c); line-height: 1.6; }
  .ojt-ui-feature-text strong { color: var(--text, #1c1917); font-weight: 600; }

  /* ── UI preview block ──────────────────────────────────────── */
  .ojt-ui-preview {
    background: color-mix(in srgb, var(--accent, #4a7c59) 5%, var(--bg, #f5f3ef));
    border: 1px solid color-mix(in srgb, var(--accent, #4a7c59) 15%, transparent);
    border-radius: 14px; padding: 14px 16px;
  }
  .ojt-ui-preview-label {
    font-size: 0.62rem; font-weight: 700; letter-spacing: 0.09em;
    text-transform: uppercase; color: var(--text-muted, #78716c); margin-bottom: 10px;
  }

  /* ── Shared keyframe animations ────────────────────────────── */
  @keyframes ojtPulse { 0%,100%{box-shadow:0 0 0 3px rgba(245,158,11,0.25)} 50%{box-shadow:0 0 0 7px rgba(245,158,11,0.07)} }
  @keyframes ojtFadeUp { from{opacity:0;transform:translateY(8px)} to{opacity:1;transform:translateY(0)} }
  @keyframes ojtIconPop { from{opacity:0;transform:scale(0.55)} to{opacity:1;transform:scale(1)} }

  /* ── Like / Dislike vote row ───────────────────────────────── */
  .wn-vote-row {
    display: flex; align-items: center; gap: 10px;
    margin-top: 16px; padding-top: 14px; border-top: 1px solid var(--border);
  }
  .wn-vote-label { font-size: 0.72rem; color: var(--text-muted); flex: 1; font-style: italic; }
  .wn-vote-btn {
    display: inline-flex; align-items: center; gap: 5px;
    padding: 7px 14px; border-radius: 99px;
    border: 1.5px solid var(--border2); background: var(--surface2);
    color: var(--text-muted); font-size: 0.78rem; font-weight: 600;
    cursor: pointer; font-family: inherit; transition: all 0.16s; user-select: none;
  }
  .wn-vote-btn:hover { border-color: var(--text-light); color: var(--text); }
  .wn-vote-btn.wn-voted-like { background: color-mix(in srgb,#22c55e 14%,var(--surface)); border-color:#22c55e; color:#16a34a; }
  .wn-vote-btn.wn-voted-dislike { background: color-mix(in srgb,#f87171 14%,var(--surface)); border-color:#f87171; color:#dc2626; }
  .wn-vote-btn:disabled { cursor: default; opacity: 0.6; }
</style>

<!-- ═══════════════════════════════════════════════════════════
     WHAT'S NEW MODAL
     ═══════════════════════════════════════════════════════════ -->

<div id="whats-new-backdrop"></div>
<div id="whats-new-modal" role="dialog" aria-modal="true" aria-labelledby="wn-modal-title">

  <!-- Close -->
  <button class="ojt-ui-close wn-x" onclick="closeWhatsNew()" aria-label="Close">
    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round">
      <line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/>
    </svg>
  </button>

  <div class="wn-slides-wrap">
    <div class="wn-slides-track" id="wn-slides-track">

      <!-- ── Slide 0: Intro ── -->
      <div class="wn-slide">
        <div class="wn-eyebrow">
          <span class="ojt-ui-badge">🆕 What's New</span>
        </div>
        <div class="ojt-ui-icon">📤</div>
        <h2 class="ojt-ui-title">Export just got a big upgrade</h2>
        <p class="ojt-ui-body" style="margin-bottom:18px;">Your time logs can now be downloaded in <strong>4 different formats</strong> — with a clean dropdown picker and beautiful file names. Here's what changed.</p>
        <div style="display:flex;flex-direction:column;gap:10px;">
          <div class="ojt-ui-feature-card">
            <div class="ojt-ui-feature-icon">
              <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="var(--accent)" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/>
              </svg>
            </div>
            <div>
              <div class="ojt-ui-feature-label">4 Export Formats</div>
              <div class="ojt-ui-feature-text">Download as <strong>CSV</strong>, <strong>XLSX</strong>, <strong>PDF</strong>, or <strong>DOCX</strong>.</div>
            </div>
          </div>
          <div class="ojt-ui-feature-card">
            <div class="ojt-ui-feature-icon">
              <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="var(--accent)" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="16" y1="13" x2="8" y2="13"/><line x1="16" y1="17" x2="8" y2="17"/>
              </svg>
            </div>
            <div>
              <div class="ojt-ui-feature-label">Clean File Names</div>
              <div class="ojt-ui-feature-text">Files are now named like <strong>OJT Report - Juan dela Cruz - Jan 1, 2025 to Jan 31, 2025</strong>.</div>
            </div>
          </div>
        </div>
      </div>

      <!-- ── Slide 1: Export Formats ── -->
      <div class="wn-slide">
        <div class="wn-eyebrow">
          <div style="display:flex;flex-direction:column;gap:4px;">
            <div style="display:flex;align-items:center;gap:8px;">
              <span class="ojt-ui-step-num">1</span>
              <span class="ojt-ui-step-label">Update 1 of 2</span>
            </div>
            <span class="ojt-ui-badge" style="align-self:flex-start;">📥 New Feature</span>
          </div>
        </div>
        <div class="ojt-ui-icon">📊</div>
        <h2 class="ojt-ui-title">Export to CSV, PDF, XLSX &amp; DOCX</h2>
        <p class="ojt-ui-body" style="margin-bottom:16px;">Hit the <strong>Export ▾</strong> button on your dashboard to pick your format. Each file includes your full summary, stats, and a styled log table.</p>

        <!-- Format picker preview -->
        <div class="ojt-ui-preview" style="margin-bottom:16px;">
          <div class="ojt-ui-preview-label">Format picker</div>
          <div style="display:flex;flex-direction:column;gap:4px;">
            <?php
            $fmt_items = [
              ['#16a34a', 'M9 17H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11l5 5v10a2 2 0 0 1-2 2h-1M9 17a2 2 0 0 0 2 2h2a2 2 0 0 0 2-2M9 17H7m10 0h-2', 'CSV',  'Spreadsheet rows (.csv)'],
              ['#1d6f42', 'M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8zM14 2v6h6M10 12l4 8M14 12l-4 8',                              'XLSX', 'Excel workbook (.xlsx)'],
              ['#dc2626', 'M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8zM14 2v6h6M16 17H8M16 13H8M10 9H8',                          'PDF',  'Print / Save as PDF'],
              ['#2563eb', 'M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8zM14 2v6h6M8 13h8M8 17h8M8 9h2',                             'DOCX', 'Word document (.docx)'],
            ];
            foreach ($fmt_items as [$color, $path, $label, $desc]):
            ?>
            <div style="display:flex;align-items:center;gap:10px;padding:8px 10px;border-radius:8px;background:var(--surface);">
              <span style="width:30px;height:30px;border-radius:7px;border:1px solid <?= $color ?>30;background:<?= $color ?>18;display:flex;align-items:center;justify-content:center;flex-shrink:0;">
                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="<?= $color ?>" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="<?= $path ?>"/></svg>
              </span>
              <span style="display:flex;flex-direction:column;gap:1px;">
                <strong style="font-size:0.78rem;color:var(--text);"><?= $label ?></strong>
                <small style="font-size:0.66rem;color:var(--text-muted);"><?= $desc ?></small>
              </span>
            </div>
            <?php endforeach; ?>
          </div>
        </div>

        <!-- Vote -->
        <div class="wn-vote-row">
          <span class="wn-vote-label">Do you like this feature?</span>
          <button class="wn-vote-btn <?= $wn_votes['export_formats']['my_vote'] === 'like'    ? 'wn-voted-like'    : '' ?>"
                  data-vote-key="export_formats" data-vote="like"
                  onclick="wnVote('export_formats','like')">👍</button>
          <button class="wn-vote-btn <?= $wn_votes['export_formats']['my_vote'] === 'dislike' ? 'wn-voted-dislike' : '' ?>"
                  data-vote-key="export_formats" data-vote="dislike"
                  onclick="wnVote('export_formats','dislike')">👎</button>
        </div>
      </div>

      <!-- ── Slide 2: Clean File Names ── -->
      <div class="wn-slide">
        <div class="wn-eyebrow">
          <div style="display:flex;flex-direction:column;gap:4px;">
            <div style="display:flex;align-items:center;gap:8px;">
              <span class="ojt-ui-step-num">2</span>
              <span class="ojt-ui-step-label">Update 2 of 2</span>
            </div>
            <span class="ojt-ui-badge" style="align-self:flex-start;">✨ Polish</span>
          </div>
        </div>
        <div class="ojt-ui-icon">🏷️</div>
        <h2 class="ojt-ui-title">Clean, Readable File Names</h2>
        <p class="ojt-ui-body" style="margin-bottom:16px;">No more <strong>ojt_logs_Juan_2024-01-01</strong>. Exported files now have a clean, human-readable name so you can find them instantly in your downloads folder.</p>

        <!-- Before / After -->
        <div class="ojt-ui-preview" style="margin-bottom:16px;">
          <div class="ojt-ui-preview-label">Before vs. After</div>
          <div style="display:flex;flex-direction:column;gap:8px;">
            <div>
              <div style="font-size:0.6rem;font-weight:700;letter-spacing:.08em;text-transform:uppercase;color:var(--warn,#dc2626);margin-bottom:5px;">Before</div>
              <div style="display:flex;align-items:center;gap:8px;background:var(--surface);border:1px solid var(--border);border-radius:8px;padding:9px 12px;opacity:0.7;">
                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="var(--text-muted)" stroke-width="2" stroke-linecap="round"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/></svg>
                <code style="font-size:0.68rem;color:var(--text-muted);font-family:monospace;">ojt_logs_Juan_dela_Cruz_2025-01-01_to_2025-01-31.csv</code>
              </div>
            </div>
            <div>
              <div style="font-size:0.6rem;font-weight:700;letter-spacing:.08em;text-transform:uppercase;color:var(--accent-dk,#355c41);margin-bottom:5px;">After ✓</div>
              <div style="display:flex;align-items:center;gap:8px;background:var(--surface);border:1.5px solid var(--accent,#4a7c59);border-radius:8px;padding:9px 12px;">
                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="var(--accent)" stroke-width="2" stroke-linecap="round"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/></svg>
                <code style="font-size:0.68rem;color:var(--text);font-family:monospace;font-weight:600;">OJT Report - Juan dela Cruz - Jan 1, 2025 to Jan 31, 2025.csv</code>
              </div>
            </div>
            <p style="font-size:0.7rem;color:var(--text-muted);margin-top:2px;">Works the same way for <strong style="color:var(--text)">.xlsx</strong>, <strong style="color:var(--text)">.pdf</strong>, and <strong style="color:var(--text)">.docx</strong>.</p>
          </div>
        </div>

        <!-- Vote -->
        <div class="wn-vote-row">
          <span class="wn-vote-label">Do you like this feature?</span>
          <button class="wn-vote-btn <?= $wn_votes['export_filename']['my_vote'] === 'like'    ? 'wn-voted-like'    : '' ?>"
                  data-vote-key="export_filename" data-vote="like"
                  onclick="wnVote('export_filename','like')">👍</button>
          <button class="wn-vote-btn <?= $wn_votes['export_filename']['my_vote'] === 'dislike' ? 'wn-voted-dislike' : '' ?>"
                  data-vote-key="export_filename" data-vote="dislike"
                  onclick="wnVote('export_filename','dislike')">👎</button>
        </div>
      </div>

      <!-- ── Slide 3: Done ── -->
      <div class="wn-slide">
        <div class="wn-eyebrow">
          <span class="ojt-ui-badge">All done</span>
        </div>
        <div class="ojt-ui-icon">🎉</div>
        <h2 class="ojt-ui-title">You're all caught up!</h2>
        <p class="ojt-ui-body" style="margin-bottom:16px;">That's everything in this update. More improvements are on the way — if you have ideas or run into issues, use the <strong>Feedback</strong> page to let us know.</p>
        <div class="ojt-ui-feature-card">
          <div class="ojt-ui-feature-icon">
            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="var(--accent)" stroke-width="2" stroke-linecap="round">
              <path d="M20.84 4.61a5.5 5.5 0 0 0-7.78 0L12 5.67l-1.06-1.06a5.5 5.5 0 0 0-7.78 7.78l1.06 1.06L12 21.23l7.78-7.78 1.06-1.06a5.5 5.5 0 0 0 0-7.78z"/>
            </svg>
          </div>
          <div>
            <div class="ojt-ui-feature-label">Thanks for using OJT Calcu</div>
            <div class="ojt-ui-feature-text">You can revisit this screen anytime via the ⭐ button in the nav.</div>
          </div>
        </div>
      </div>

    </div><!-- /wn-slides-track -->
  </div><!-- /wn-slides-wrap -->

  <!-- Footer -->
  <div class="ojt-ui-footer wn-footer">
    <div class="ojt-ui-pips" id="wn-dots">
      <button class="ojt-ui-pip on" aria-label="Slide 1"></button>
      <button class="ojt-ui-pip" aria-label="Slide 2"></button>
      <button class="ojt-ui-pip" aria-label="Slide 3"></button>
      <button class="ojt-ui-pip" aria-label="Slide 4"></button>
    </div>
    <div class="ojt-ui-actions">
      <button id="wn-btn-prev" class="ojt-ui-btn-back hidden" onclick="wnPrev()">
        <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round"><polyline points="15 18 9 12 15 6"/></svg>
        Back
      </button>
      <button id="wn-btn-next" class="ojt-ui-btn-next" onclick="wnNext()">
        Next
        <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round"><polyline points="9 18 15 12 9 6"/></svg>
      </button>
    </div>
  </div>

</div><!-- /whats-new-modal -->

<!-- ── Modal-specific styles ── -->
<style>
  /* ── Backdrop ─────────────────────────────────────────────── */
  #whats-new-backdrop {
    display: none; position: fixed; inset: 0; z-index: 99990;
    background: rgba(0,0,0,0.5); backdrop-filter: blur(6px);
    -webkit-backdrop-filter: blur(6px); opacity: 0; transition: opacity 0.32s ease;
  }

  /* ── Modal shell ──────────────────────────────────────────── */
  #whats-new-modal {
    display: none; position: fixed; left: 50%; top: 50%;
    transform: translate(-50%,-52%) scale(0.94); z-index: 99991;
    width: min(460px, 92vw); background: var(--surface);
    border: 1px solid var(--border2); border-radius: 24px;
    box-shadow: 0 2px 0 rgba(255,255,255,0.06) inset, 0 32px 80px rgba(0,0,0,0.28), 0 8px 24px rgba(0,0,0,0.1);
    opacity: 0; overflow: hidden;
    transition: opacity 0.32s cubic-bezier(0.16,1,0.3,1), transform 0.38s cubic-bezier(0.16,1,0.3,1);
  }
  #whats-new-modal.wn-open { opacity: 1; transform: translate(-50%,-50%) scale(1); }

  .wn-x { position: absolute; top: 14px; right: 14px; z-index: 20; pointer-events: auto; }

  /* ── Slides ───────────────────────────────────────────────── */
  .wn-slides-wrap { overflow: hidden; }
  .wn-slides-track { display: flex; transition: transform 0.38s cubic-bezier(0.16,1,0.3,1); }
  .wn-slide { min-width: 100%; box-sizing: border-box; padding: 52px 28px 24px; }

  .wn-slide.wn-active .ojt-ui-icon  { animation: ojtIconPop 0.4s cubic-bezier(0.34,1.56,0.64,1) 0.06s both; }
  .wn-slide.wn-active .ojt-ui-title { animation: ojtFadeUp 0.32s cubic-bezier(0.16,1,0.3,1) 0.10s both; }
  .wn-slide.wn-active .ojt-ui-body  { animation: ojtFadeUp 0.32s cubic-bezier(0.16,1,0.3,1) 0.15s both; }
  .wn-slide.wn-active .ojt-ui-feature-card,
  .wn-slide.wn-active .ojt-ui-preview { animation: ojtFadeUp 0.35s cubic-bezier(0.16,1,0.3,1) 0.18s both; }

  .wn-eyebrow { display: flex; align-items: center; gap: 8px; margin-bottom: 16px; }
  .wn-footer  { padding: 14px 20px 20px; }
</style>

<script>
  (function() {
    document.addEventListener('DOMContentLoaded', function() {
      // ── Bump this key whenever slides change so returning users see it again ──
      var SEEN_KEY = 'ojt-whats-new-v7-export-upgrade';
      var TOTAL = 4;
      var current = 0;
      var isAnimating = false;

      var backdrop = document.getElementById('whats-new-backdrop');
      var modal    = document.getElementById('whats-new-modal');
      var track    = document.getElementById('wn-slides-track');
      var btnPrev  = document.getElementById('wn-btn-prev');
      var btnNext  = document.getElementById('wn-btn-next');
      var pips     = document.querySelectorAll('#wn-dots .ojt-ui-pip');
      var slides   = modal.querySelectorAll('.wn-slide');

      var SVG_NEXT  = '<svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round"><polyline points="9 18 15 12 9 6"/></svg>';
      var SVG_CHECK = '<svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round"><polyline points="20 6 9 17 4 12"/></svg>';

      function goTo(idx) {
        if (isAnimating) return;
        current = Math.max(0, Math.min(TOTAL - 1, idx));
        track.style.transform = 'translateX(-' + (current * 100) + '%)';

        slides.forEach(function(s, i) {
          s.classList.remove('wn-active');
          if (i === current) { void s.offsetWidth; s.classList.add('wn-active'); }
        });
        pips.forEach(function(p, i) { p.classList.toggle('on', i === current); });
        btnPrev.classList.toggle('hidden', current === 0);

        if (current === TOTAL - 1) {
          btnNext.innerHTML = SVG_CHECK + ' Got it!';
          btnNext.onclick = closeWhatsNew;
        } else {
          btnNext.innerHTML = 'Next ' + SVG_NEXT;
          btnNext.onclick = wnNext;
        }

        isAnimating = true;
        setTimeout(function() { isAnimating = false; }, 340);
      }

      pips.forEach(function(p, i) { p.onclick = function() { goTo(i); }; });

      /* Swipe */
      var tx0 = 0;
      modal.addEventListener('touchstart', function(e) { tx0 = e.changedTouches[0].clientX; }, { passive: true });
      modal.addEventListener('touchend',   function(e) {
        var dx = e.changedTouches[0].clientX - tx0;
        if (Math.abs(dx) > 45) { dx < 0 ? wnNext() : wnPrev(); }
      }, { passive: true });

      /* Keyboard */
      document.addEventListener('keydown', function(e) {
        if (!modal.classList.contains('wn-open')) return;
        if (e.key === 'ArrowRight') wnNext();
        if (e.key === 'ArrowLeft')  wnPrev();
        if (e.key === 'Escape')     closeWhatsNew();
      });

      function show() {
        backdrop.style.display = 'block';
        modal.style.display    = 'block';
        document.body.style.overflow = 'hidden';
        goTo(0);
        requestAnimationFrame(function() {
          requestAnimationFrame(function() {
            backdrop.style.opacity = '1';
            modal.classList.add('wn-open');
          });
        });
      }

      function hide() {
        backdrop.style.opacity = '0';
        modal.classList.remove('wn-open');
        setTimeout(function() {
          backdrop.style.display = 'none';
          modal.style.display    = 'none';
          document.body.style.overflow = '';
        }, 400);
      }

      window.wnNext        = function() { goTo(current + 1); };
      window.wnPrev        = function() { goTo(current - 1); };
      window.closeWhatsNew = function() { localStorage.setItem(SEEN_KEY, '1'); hide(); };
      window.wnReopen      = function() { localStorage.removeItem(SEEN_KEY); show(); };

      backdrop.addEventListener('click', closeWhatsNew);

      if (!localStorage.getItem(SEEN_KEY)) setTimeout(show, 700);
    }); // DOMContentLoaded
  })();

  /* ── Like / Dislike — optimistic UI, fire-and-forget ── */
  var _wnMyVotes = <?= json_encode(array_map(function($v) { return $v['my_vote']; }, $wn_votes)) ?>;
  var _wnVoting  = {};

  window.wnVote = function(featureKey, action) {
    if (_wnVoting[featureKey]) return;
    _wnVoting[featureKey] = true;

    var likeBtn    = document.querySelector('[data-vote-key="' + featureKey + '"][data-vote="like"]');
    var dislikeBtn = document.querySelector('[data-vote-key="' + featureKey + '"][data-vote="dislike"]');
    var prev = _wnMyVotes[featureKey];
    var next = prev === action ? null : action; // toggle off if same

    _wnMyVotes[featureKey] = next;
    if (likeBtn)    likeBtn.classList.toggle('wn-voted-like',       next === 'like');
    if (dislikeBtn) dislikeBtn.classList.toggle('wn-voted-dislike', next === 'dislike');

    var fd = new FormData();
    fd.append('action',      action);
    fd.append('feature_key', featureKey);
    fd.append('csrf_token',  '<?= $wn_csrf ?>');

    fetch('feature-vote.php', { method: 'POST', body: fd })
      .catch(function() {
        _wnMyVotes[featureKey] = prev;
        if (likeBtn)    likeBtn.classList.toggle('wn-voted-like',       prev === 'like');
        if (dislikeBtn) dislikeBtn.classList.toggle('wn-voted-dislike', prev === 'dislike');
      })
      .finally(function() { _wnVoting[featureKey] = false; });
  };
</script>