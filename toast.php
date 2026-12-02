<?php
// toast.php — include after <body> open on every page
// Reads from session flash and renders a slide-up toast notification.
$_ojt_flash = flashGet();
?>
<?php if ($_ojt_flash): ?>
  <div id="ojt-toast" class="ojt-toast ojt-toast-<?= htmlspecialchars($_ojt_flash['type']) ?>">
    <span class="ojt-toast-icon"><?= $_ojt_flash['type'] === 'success' ? '✓' : ($_ojt_flash['type'] === 'error' ? '✕' : 'ℹ') ?></span>
    <span class="ojt-toast-msg"><?= htmlspecialchars($_ojt_flash['message']) ?></span>
    <button class="ojt-toast-close" onclick="ojtToastDismiss()" aria-label="Dismiss">✕</button>
  </div>
  <style>
    .ojt-toast {
      position: fixed;
      bottom: -90px;
      left: 50%;
      transform: translateX(-50%);
      display: flex;
      align-items: center;
      gap: 10px;
      padding: 13px 18px 13px 16px;
      border-radius: 99px;
      font-size: 0.85rem;
      font-weight: 500;
      font-family: var(--font-body, 'Outfit', sans-serif);
      box-shadow: 0 8px 32px rgba(0, 0, 0, 0.22), 0 2px 8px rgba(0, 0, 0, 0.12);
      z-index: 99999;
      white-space: nowrap;
      max-width: 90vw;
      transition: bottom 0.4s cubic-bezier(0.16, 1, 0.3, 1), opacity 0.3s ease;
      opacity: 0;
      pointer-events: none;
    }

    .ojt-toast.ojt-toast-visible {
      bottom: 32px;
      opacity: 1;
      pointer-events: auto;
    }

    .ojt-toast-success {
      background: #1a3d28;
      color: #6ee7a0;
      border: 1px solid #2d6645;
    }

    [data-theme="light"] .ojt-toast-success,
    [data-theme="rose"] .ojt-toast-success,
    [data-theme="slate"] .ojt-toast-success,
    [data-theme="arctic"] .ojt-toast-success,
    [data-theme="lavender"] .ojt-toast-success,
    [data-theme="mono"] .ojt-toast-success {
      background: #166534;
      color: #dcfce7;
      border-color: #15803d;
    }

    .ojt-toast-error {
      background: #3d1515;
      color: #fca5a5;
      border: 1px solid #7f1d1d;
    }

    [data-theme="light"] .ojt-toast-error,
    [data-theme="rose"] .ojt-toast-error,
    [data-theme="slate"] .ojt-toast-error,
    [data-theme="arctic"] .ojt-toast-error,
    [data-theme="lavender"] .ojt-toast-error,
    [data-theme="mono"] .ojt-toast-error {
      background: #7f1d1d;
      color: #fee2e2;
      border-color: #991b1b;
    }

    .ojt-toast-info {
      background: var(--text, #1c1917);
      color: var(--bg, #f5f3ef);
      border: 1px solid rgba(255, 255, 255, 0.1);
    }

    .ojt-toast-icon {
      font-size: 0.9rem;
      flex-shrink: 0;
    }

    .ojt-toast-msg {
      flex: 1;
      overflow: hidden;
      text-overflow: ellipsis;
    }

    .ojt-toast-close {
      background: none;
      border: none;
      color: inherit;
      opacity: 0.6;
      cursor: pointer;
      font-size: 0.75rem;
      padding: 2px 4px;
      line-height: 1;
      flex-shrink: 0;
      font-family: inherit;
    }

    .ojt-toast-close:hover {
      opacity: 1;
    }
  </style>
  <script>
    (function() {
      var t = document.getElementById('ojt-toast');
      if (!t) return;
      // Slide up
      setTimeout(function() {
        t.classList.add('ojt-toast-visible');
      }, 80);
      // Auto-dismiss after 4s
      var timer = setTimeout(function() {
        ojtToastDismiss();
      }, 4000);
      window.ojtToastDismiss = function() {
        clearTimeout(timer);
        t.style.opacity = '0';
        t.style.bottom = '-90px';
        setTimeout(function() {
          t.remove();
        }, 400);
      };
    })();
  </script>
<?php endif; ?>