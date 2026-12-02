<?php
require 'config.php';
requireLogin();

$user = getCurrentUser($pdo);
_ensureFeedbackTable($pdo);
?>
<!DOCTYPE html>
<html lang="en">

<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>OJT Calcu — Feedback</title>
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
          <path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z" />
        </svg>
      </div>
    </div>
    <div class="ojt-loader-label">
      <div class="ojt-loader-title">Feedback</div>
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
      <a href="settings.php" class="lh-back-btn">
        <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round">
          <polyline points="15 18 9 12 15 6" />
        </svg>
        Settings
      </a>
      <div class="lh-page-title-wrap">
        <div class="lh-page-icon">💬</div>
        <div>
          <div class="lh-eyebrow">Support</div>
          <h1 class="lh-title">Feedback</h1>
        </div>
      </div>
    </div>

    <!-- Intro blurb -->
    <p class="fb-intro">Found a bug or have a suggestion? <br> Your input directly makes this app better.</p>

    <!-- Feedback form -->
    <form method="post" action="submit-feedback.php" id="feedback-form">
      <?= csrfField() ?>

      <!-- Type selector -->
      <div class="lh-card fb-card">
        <div class="lh-section-heading">
          <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round">
            <path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z" />
          </svg>
          What are you sending?
        </div>

        <div class="fb-type-grid">
          <label class="fb-type-tile">
            <input type="radio" name="feedback_type" value="feedback" checked>
            <div class="fb-tile-inner">
              <span class="fb-tile-emoji">💬</span>
              <span class="fb-tile-label">Feedback</span>
              <span class="fb-tile-desc">Share ideas or suggestions</span>
            </div>
          </label>
          <label class="fb-type-tile">
            <input type="radio" name="feedback_type" value="bug">
            <div class="fb-tile-inner">
              <span class="fb-tile-emoji">🐛</span>
              <span class="fb-tile-label">Bug Report</span>
              <span class="fb-tile-desc">Something isn't working right</span>
            </div>
          </label>
        </div>
      </div>

      <!-- Message -->
      <div class="lh-card">
        <div class="lh-section-heading">
          <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round">
            <line x1="17" y1="10" x2="3" y2="10" />
            <line x1="21" y1="6" x2="3" y2="6" />
            <line x1="21" y1="14" x2="3" y2="14" />
            <line x1="17" y1="18" x2="3" y2="18" />
          </svg>
          Your Message
        </div>
        <div class="lh-field-group">
          <div class="lh-field-label">
            Details
            <span class="fb-char-hint" id="fb-char-hint">0 / 2000</span>
          </div>
          <textarea
            id="feedback_message"
            name="feedback_message"
            class="lh-text-input fb-textarea"
            rows="6"
            maxlength="2000"
            placeholder="Describe the issue or share your thoughts…"
            oninput="document.getElementById('fb-char-hint').textContent=this.value.length+' / 2000'"
            required></textarea>
        </div>

        <div class="fb-actions">
          <button type="submit" class="lh-btn-primary">
            <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round">
              <line x1="22" y1="2" x2="11" y2="13" />
              <polygon points="22 2 15 22 11 13 2 9 22 2" />
            </svg>
            Send
          </button>
          <a href="settings.php" class="lh-btn-cancel">Cancel</a>
        </div>
      </div>

    </form>

  </div><!-- /lh-wrap -->

  <style>
    /* ── Shared layout ─────────────────────────────────────── */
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

    /* ── Feedback-specific ─────────────────────────────────── */
    .fb-intro {
      font-size: 0.85rem;
      color: var(--text-muted);
      line-height: 1.6;
      margin: 0;
      padding: 0 2px;
    }

    /* Type tile grid */
    .fb-type-grid {
      display: grid;
      grid-template-columns: 1fr 1fr;
      gap: 10px;
    }

    .fb-type-tile {
      cursor: pointer;
    }

    .fb-type-tile input[type="radio"] {
      display: none;
    }

    .fb-tile-inner {
      display: flex;
      flex-direction: column;
      align-items: center;
      gap: 6px;
      padding: 16px 10px;
      border-radius: 14px;
      border: 2px solid var(--border2);
      background: var(--surface2);
      transition: all 0.18s;
      text-align: center;
    }

    .fb-type-tile:has(input:checked) .fb-tile-inner {
      border-color: var(--accent);
      background: var(--accent-lt);
    }

    .fb-tile-emoji {
      font-size: 1.6rem;
      line-height: 1;
    }

    .fb-tile-label {
      font-size: 0.85rem;
      font-weight: 700;
      color: var(--text);
    }

    .fb-type-tile:has(input:checked) .fb-tile-label {
      color: var(--accent-dk, var(--accent));
    }

    .fb-tile-desc {
      font-size: 0.68rem;
      color: var(--text-light);
      line-height: 1.4;
    }

    /* Textarea */
    .fb-textarea {
      resize: vertical;
      min-height: 130px;
      line-height: 1.6;
      font-size: 0.88rem;
      margin-top: 2px;
    }

    .fb-char-hint {
      float: right;
      font-size: 0.65rem;
      color: var(--text-light);
      font-weight: 400;
      text-transform: none;
      letter-spacing: 0;
    }

    /* Actions row */
    .fb-actions {
      display: flex;
      gap: 8px;
      align-items: center;
      margin-top: 16px;
      flex-wrap: wrap;
    }

    @media (max-width: 500px) {
      .lh-wrap {
        padding: 16px 12px 60px;
      }

      .fb-type-grid {
        grid-template-columns: 1fr 1fr;
        gap: 8px;
      }

      .fb-tile-inner {
        padding: 12px 8px;
      }
    }
  </style>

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
</body>

</html>