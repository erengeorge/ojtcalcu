<?php
require 'config.php';

if (isLoggedIn()) {
  header("Location: index.php");
  exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  verifyCsrf();

  $username     = trim($_POST['username'] ?? '');
  $password     = $_POST['password'] ?? '';
  $full_name    = trim($_POST['full_name'] ?? '');
  $required_hrs = floatval($_POST['required_hours'] ?? 300);

  if (strlen($full_name) < 2) {
    flashSet('error', 'Full name is required.');
  } elseif (strlen($username) < 4 || strlen($password) < 6) {
    flashSet('error', 'Username ≥ 4 chars, password ≥ 6 chars.');
  } elseif ($required_hrs < 50) {
    flashSet('error', 'Required hours must be realistic (at least 50).');
  } else {
    $stmt = $pdo->prepare("SELECT id FROM users WHERE username = ?");
    $stmt->execute([$username]);
    if ($stmt->fetch()) {
      flashSet('error', 'Username already taken.');
    } else {
      $hash = password_hash($password, PASSWORD_DEFAULT);
      $stmt = $pdo->prepare("INSERT INTO users (username, password, full_name, required_hours) VALUES (?,?,?,?)");
      $stmt->execute([$username, $hash, $full_name, $required_hrs]);
      flashSet('success', 'Account created! You can now log in.');
      header("Location: login.php");
      exit;
    }
  }
  header("Location: register.php");
  exit;
}
?>
<!DOCTYPE html>
<html lang="en">

<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>OJT Calcu — Register</title>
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
      <svg class="ojt-ring-svg" viewBox="0 0 80 80" fill="none">
        <circle class="ojt-ring-track" cx="40" cy="40" r="30" />
        <circle class="ojt-ring-arc" cx="40" cy="40" r="30" />
      </svg>
      <div class="ojt-circle-icon">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
          <rect x="3" y="4" width="18" height="18" rx="2" />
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
      <div class="ojt-loader-status">Loading…</div>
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

  <div class="auth-wrap">

    <!-- Brand -->
    <div class="auth-brand">
      <div class="auth-brand-icon">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
          <rect x="3" y="4" width="18" height="18" rx="2" />
          <line x1="16" y1="2" x2="16" y2="6" />
          <line x1="8" y1="2" x2="8" y2="6" />
          <line x1="3" y1="10" x2="21" y2="10" />
          <line x1="12" y1="14" x2="12" y2="17" />
          <line x1="10.5" y1="17" x2="13.5" y2="17" />
        </svg>
      </div>
      <div>
        <div class="auth-brand-name">OJT Calcu</div>
        <div class="auth-brand-sub">Internship hours tracker</div>
      </div>
    </div>

    <!-- Card -->
    <div class="auth-card-new">

      <div class="auth-card-header">
        <div class="auth-eyebrow">Get started</div>
        <h1 class="auth-card-title">Create account</h1>
      </div>

      <form method="post">
        <?= csrfField() ?>

        <div class="auth-field-group">
          <div class="auth-field-label">Full Name</div>
          <input type="text" id="full_name" name="full_name" class="auth-input"
            required placeholder="Juan dela Cruz">
        </div>

        <div class="auth-field-group">
          <div class="auth-field-label">Username</div>
          <input type="text" id="username" name="username" class="auth-input"
            required minlength="4" placeholder="at least 4 characters">
        </div>

        <div class="auth-field-group">
          <div class="auth-field-label">Password</div>
          <div class="auth-pw-wrap">
            <input type="password" id="password" name="password" class="auth-input"
              required minlength="6" placeholder="at least 6 characters">
            <button type="button" class="auth-pw-toggle" onclick="togglePw('password',this)" aria-label="Show/hide password">
              <svg class="pw-icon-show" width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round">
                <path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z" />
                <circle cx="12" cy="12" r="3" />
              </svg>
              <svg class="pw-icon-hide" width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" style="display:none">
                <path d="M17.94 17.94A10.07 10.07 0 0112 20c-7 0-11-8-11-8a18.45 18.45 0 015.06-5.94" />
                <path d="M9.9 4.24A9.12 9.12 0 0112 4c7 0 11 8 11 8a18.5 18.5 0 01-2.16 3.19" />
                <line x1="1" y1="1" x2="23" y2="23" />
              </svg>
            </button>
          </div>
        </div>

        <div class="auth-field-group">
          <div class="auth-field-label">Required OJT Hours</div>
          <div class="auth-hours-wrap">
            <input type="number" id="required_hours" name="required_hours" class="auth-input auth-input-num"
              step="0.5" min="50" value="300" required>
            <span class="auth-hours-unit">hrs</span>
          </div>
          <div class="auth-field-hint">Minimum 50 hours — check your school's requirement</div>
        </div>

        <button type="submit" class="auth-submit-btn">
          Create account
          <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round">
            <polyline points="9 18 15 12 9 6" />
          </svg>
        </button>
      </form>

      <div class="auth-footer-new">
        Already have an account? <a href="login.php">Log in</a>
      </div>

    </div>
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

  <style>
    body {
      margin: 0;
    }

    /* ── Page wrap ─────────────────────────────────────────────── */
    .auth-wrap {
      min-height: 100vh;
      display: flex;
      flex-direction: column;
      align-items: center;
      justify-content: center;
      padding: 32px 16px 80px;
      gap: 22px;
      background: var(--bg);
    }

    /* ── Brand ─────────────────────────────────────────────────── */
    .auth-brand {
      display: flex;
      align-items: center;
      gap: 13px;
    }

    .auth-brand-icon {
      width: 46px;
      height: 46px;
      border-radius: 14px;
      background: var(--accent);
      display: flex;
      align-items: center;
      justify-content: center;
      flex-shrink: 0;
      box-shadow: 0 4px 16px color-mix(in srgb, var(--accent) 38%, transparent);
    }

    .auth-brand-icon svg {
      width: 22px;
      height: 22px;
      color: var(--on-accent);
    }

    .auth-brand-name {
      font-size: 1.05rem;
      font-weight: 700;
      color: var(--text);
      font-family: var(--font-head, inherit);
      line-height: 1.2;
    }

    .auth-brand-sub {
      font-size: 0.7rem;
      color: var(--text-muted);
      margin-top: 1px;
    }

    /* ── Card ──────────────────────────────────────────────────── */
    .auth-card-new {
      width: 100%;
      max-width: 390px;
      background: var(--surface);
      border: 1px solid var(--border2);
      border-radius: 20px;
      padding: 28px 26px 24px;
      box-shadow: var(--shadow-lg);
      animation: fadeUp 0.35s cubic-bezier(0.16, 1, 0.3, 1) both;
    }

    .auth-card-header {
      margin-bottom: 20px;
    }

    .auth-eyebrow {
      font-size: 0.61rem;
      text-transform: uppercase;
      letter-spacing: 0.1em;
      color: var(--accent);
      font-weight: 600;
      margin-bottom: 3px;
    }

    .auth-card-title {
      font-size: 1.5rem;
      font-weight: 700;
      color: var(--text);
      font-family: var(--font-head, inherit);
      margin: 0;
      line-height: 1.15;
    }

    /* ── Fields ────────────────────────────────────────────────── */
    .auth-field-group {
      display: flex;
      flex-direction: column;
      gap: 5px;
      margin-bottom: 12px;
    }

    .auth-field-label {
      font-size: 0.61rem;
      text-transform: uppercase;
      letter-spacing: 0.07em;
      color: var(--text-light);
      font-weight: 500;
    }

    .auth-field-hint {
      font-size: 0.68rem;
      color: var(--text-light);
      margin-top: 4px;
      line-height: 1.4;
    }

    .auth-input {
      width: 100%;
      box-sizing: border-box;
      background: var(--surface2);
      border: 1.5px solid var(--border2);
      border-radius: 10px;
      padding: 10px 13px;
      font-size: 0.95rem;
      color: var(--text);
      font-family: var(--font-body);
      transition: border-color 0.18s;
    }

    .auth-input:focus {
      outline: none;
      border-color: var(--accent);
    }

    .auth-input::placeholder {
      color: var(--text-light);
      opacity: 0.7;
    }

    /* ── Hours field ───────────────────────────────────────────── */
    .auth-hours-wrap {
      position: relative;
      display: flex;
      align-items: center;
    }

    .auth-hours-wrap .auth-input {
      padding-right: 38px;
    }

    .auth-hours-unit {
      position: absolute;
      right: 13px;
      font-size: 0.75rem;
      font-weight: 600;
      color: var(--text-muted);
      pointer-events: none;
    }

    .auth-input-num {
      font-weight: 700;
      font-family: var(--font-head, inherit);
    }

    /* ── Password toggle ───────────────────────────────────────── */
    .auth-pw-wrap {
      position: relative;
      display: flex;
      align-items: center;
    }

    .auth-pw-wrap .auth-input {
      padding-right: 42px;
    }

    .auth-pw-toggle {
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

    .auth-pw-toggle:hover {
      color: var(--accent);
      box-shadow: none;
      transform: none;
    }

    /* ── Submit ────────────────────────────────────────────────── */
    .auth-submit-btn {
      width: 100%;
      margin-top: 8px;
      display: flex;
      align-items: center;
      justify-content: center;
      gap: 7px;
      background: var(--accent);
      color: var(--on-accent);
      border: none;
      border-radius: 11px;
      padding: 12px 20px;
      font-size: 0.92rem;
      font-weight: 700;
      font-family: var(--font-body);
      cursor: pointer;
      box-shadow: 0 4px 14px color-mix(in srgb, var(--accent) 35%, transparent);
      transition: filter 0.15s, transform 0.15s;
    }

    .auth-submit-btn:hover {
      filter: brightness(1.07);
      transform: translateY(-1px);
    }

    /* ── Footer ────────────────────────────────────────────────── */
    .auth-footer-new {
      margin-top: 20px;
      padding-top: 16px;
      border-top: 1px solid var(--border);
      text-align: center;
      font-size: 0.78rem;
      color: var(--text-muted);
    }

    .auth-footer-new a {
      color: var(--accent);
      font-weight: 600;
      text-decoration: none;
    }

    .auth-footer-new a:hover {
      text-decoration: underline;
    }

    @media (max-width: 480px) {
      .auth-wrap {
        padding: 48px 20px 80px;
        justify-content: flex-start;
      }

      .auth-card-new {
        background: transparent;
        border: none;
        border-radius: 0;
        box-shadow: none;
        padding: 0;
        animation: none;
      }
    }
  </style>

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