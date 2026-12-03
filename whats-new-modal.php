<?php
// whats-new-modal.php
// Renders the What's New modal AND the shared OJT UI design system.
// Must be included BEFORE ojt-tutorial-overlay.php so the tour bubble
// can inherit all .ojt-ui-* component styles automatically.
if ($_SERVER['REQUEST_METHOD'] !== 'GET') return;

// Tables new_feature / new_feature_votes already exist - no CREATE/VIEW on page load.
// ↓ Only place to touch when adding a new feature (only features with a vote row need an entry) ↓
$wn_features = [
  'time_picker' => ['title' => 'Faster Time Picker', 'description' => 'Type a time, use quick minute chips, or tap a number on the drum to jump straight to it.'],
];

// Reads counts + this user's vote. A feature row is created lazily the first time it is shown.
function wnFeatureData($pdo, $userId, $featureKey, $meta) {
  $s = $pdo->prepare("SELECT likes, dislikes FROM new_feature WHERE feature_key = ?");
  $s->execute([$featureKey]);
  $row = $s->fetch();
  if (!$row) {
    $pdo->prepare("INSERT IGNORE INTO new_feature (feature_key, title, description) VALUES (?, ?, ?)")
        ->execute([$featureKey, $meta['title'], $meta['description']]);
    $row = ['likes' => 0, 'dislikes' => 0];
  }
  $v = $pdo->prepare("SELECT vote FROM new_feature_votes WHERE feature_key = ? AND user_id = ?");
  $v->execute([$featureKey, $userId]);
  $row['my_vote'] = $v->fetchColumn() ?: '';
  return $row;
}

$wn_votes = [];
foreach ($wn_features as $fk => $meta) {
  $wn_votes[$fk] = wnFeatureData($pdo, $user['id'], $fk, $meta);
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
    padding: 0;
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

      <!-- ── Slide 0: Apology letter ── -->
      <div class="wn-slide">
        <div class="wn-eyebrow">
          <span class="ojt-ui-badge">💌 A note from us</span>
        </div>
        <div class="ojt-ui-icon">🙏</div>
        <h2 class="ojt-ui-title" id="wn-modal-title">We're sorry for the downtime</h2>
        <div class="wn-letter">
          <p>Hi there,</p>
          <p>OJT Calcu was unavailable for a while because of a <strong>problem with our database</strong>. We know many of you rely on it to log your hours every day, and we're truly sorry for the inconvenience.</p>
          <p>The issue is now <strong>fully fixed</strong> and the site is back to normal. We've also made some behind-the-scenes improvements to help keep this from happening again.</p>
          <p>If anything looks off with your logs, please tell us through the <strong>Feedback</strong> page. Thank you for your patience and for sticking with us. 💚</p>
          <div class="wn-letter-sign">- OJT Calcu Developer</div>
        </div>
      </div>

      <!-- ── Slide 1: Password reminder ── -->
      <div class="wn-slide">
        <div class="wn-eyebrow">
          <span class="ojt-ui-badge wn-badge-warn">⚠️ Important</span>
        </div>
        <div class="ojt-ui-icon">🔑</div>
        <h2 class="ojt-ui-title">Don't forget your password</h2>
        <p class="ojt-ui-body" style="margin-bottom:14px;">OJT Calcu doesn't ask for your <strong>email or phone number</strong>. That keeps your account private, but it also means there is <strong>no way to recover or reset a forgotten password</strong> - not even by us.</p>
        <div class="wn-note">
          <div class="wn-note-title">Take a moment to save it</div>
          <ul class="wn-note-list">
            <li><span class="wn-note-emoji">📝</span><span><strong>Write down</strong> your username and password, or save them in your phone's notes app.</span></li>
            <li><span class="wn-note-emoji">🔐</span><span>Use a <strong>password manager</strong> if you have one.</span></li>
            <li><span class="wn-note-emoji">🧠</span><span>Choose something you'll remember. You can change it anytime in <strong>Settings</strong>.</span></li>
          </ul>
        </div>
      </div>

      <!-- ── Slide 2: Time picker ── -->
      <div class="wn-slide">
        <div class="wn-eyebrow">
          <span class="ojt-ui-badge">⏱️ New Feature</span>
        </div>
        <div class="ojt-ui-icon">🕒</div>
        <h2 class="ojt-ui-title">A faster, easier time picker</h2>
        <p class="ojt-ui-body" style="margin-bottom:14px;">Setting your time in and time out no longer means endless scrolling. Tap any time field to try it.</p>

        <div class="ojt-ui-preview" style="margin-bottom:6px;">
          <div class="ojt-ui-preview-label">What's new</div>
          <div class="wn-mock">
            <div class="wn-mock-field">08:30</div>
            <div class="wn-mock-chips">
              <span class="wn-mock-now">Now</span><span>:00</span><span>:15</span><span class="wn-mock-on">:30</span><span>:45</span>
            </div>
          </div>
          <ul class="wn-feat-list">
            <li><span class="wn-note-emoji">⌨️</span><span><strong>Type it.</strong> Enter <code>0830</code> or <code>8:30 pm</code> and the picker follows.</span></li>
            <li><span class="wn-note-emoji">🎯</span><span><strong>Quick minutes.</strong> Jump to <code>:00</code> <code>:15</code> <code>:30</code> <code>:45</code> in one tap.</span></li>
            <li><span class="wn-note-emoji">👆</span><span><strong>Tap to jump.</strong> Tap any number on the drum instead of dragging.</span></li>
          </ul>
        </div>

        <!-- Vote -->
        <div class="wn-vote-row">
          <span class="wn-vote-label">Do you like this feature?</span>
          <button class="wn-vote-btn <?= $wn_votes['time_picker']['my_vote'] === 'like'    ? 'wn-voted-like'    : '' ?>"
                  data-vote-key="time_picker" data-vote="like"
                  onclick="wnVote('time_picker','like')">👍</button>
          <button class="wn-vote-btn <?= $wn_votes['time_picker']['my_vote'] === 'dislike' ? 'wn-voted-dislike' : '' ?>"
                  data-vote-key="time_picker" data-vote="dislike"
                  onclick="wnVote('time_picker','dislike')">👎</button>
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

  /* Keep tall slides usable on small / short screens */
  .wn-slide { max-height: calc(100vh - 140px); max-height: calc(100dvh - 140px); overflow-y: auto; overscroll-behavior: contain; }

  /* ── Letter ── */
  .wn-letter {
    background: color-mix(in srgb, var(--accent, #4a7c59) 5%, var(--bg, #f5f3ef));
    border: 1px solid color-mix(in srgb, var(--accent, #4a7c59) 15%, transparent);
    border-left: 3px solid var(--accent, #4a7c59);
    border-radius: 14px; padding: 14px 16px;
    font-size: 0.81rem; line-height: 1.65; color: var(--text-muted, #78716c);
  }
  .wn-letter p { margin: 0 0 9px; }
  .wn-letter strong { color: var(--text, #1c1917); font-weight: 600; }
  .wn-letter-sign { margin-top: 12px; font-size: 0.8rem; font-weight: 600; color: var(--text, #1c1917); font-family: var(--font-head, inherit); }
  .wn-slide.wn-active .wn-letter,
  .wn-slide.wn-active .wn-note { animation: ojtFadeUp 0.35s cubic-bezier(0.16,1,0.3,1) 0.18s both; }

  /* ── Warning badge + note card ── */
  .ojt-ui-badge.wn-badge-warn {
    color: #b45309; background: color-mix(in srgb, #f59e0b 14%, transparent);
    border-color: color-mix(in srgb, #f59e0b 35%, transparent);
  }
  [data-theme="dark"] .ojt-ui-badge.wn-badge-warn,
  [data-theme="midnight"] .ojt-ui-badge.wn-badge-warn,
  [data-theme="forest"] .ojt-ui-badge.wn-badge-warn,
  [data-theme="sunset"] .ojt-ui-badge.wn-badge-warn,
  [data-theme="mocha"] .ojt-ui-badge.wn-badge-warn,
  [data-theme="mono-black"] .ojt-ui-badge.wn-badge-warn { color: #fbbf24; }
  .wn-note {
    background: color-mix(in srgb, #f59e0b 8%, var(--bg, #f5f3ef));
    border: 1px solid color-mix(in srgb, #f59e0b 28%, transparent);
    border-radius: 14px; padding: 14px 16px;
  }
  .wn-note-title { font-size: 0.78rem; font-weight: 700; color: var(--text, #1c1917); margin-bottom: 10px; }
  .wn-note-list, .wn-feat-list { list-style: none; margin: 0; padding: 0; display: flex; flex-direction: column; gap: 9px; }
  .wn-note-list li, .wn-feat-list li {
    display: flex; gap: 10px; align-items: flex-start;
    font-size: 0.76rem; line-height: 1.55; color: var(--text-muted, #78716c);
  }
  .wn-note-list strong, .wn-feat-list strong { color: var(--text, #1c1917); font-weight: 600; }
  .wn-note-emoji { font-size: 1rem; line-height: 1.35; flex-shrink: 0; }
  .wn-feat-list { margin-top: 12px; }
  .wn-feat-list code {
    background: var(--surface, #fff); border: 1px solid var(--border, #e2ddd6);
    border-radius: 5px; padding: 0 5px; font-size: 0.7rem; color: var(--text, #1c1917);
  }

  /* ── Mini picker mock (slide 3) ── */
  .wn-mock { display: flex; flex-direction: column; gap: 8px; background: var(--surface, #fff); border: 1px solid var(--border, #e2ddd6); border-radius: 12px; padding: 10px; }
  .wn-mock-field {
    text-align: center; font-weight: 700; font-size: 0.95rem; letter-spacing: 0.06em; color: var(--text, #1c1917);
    background: var(--surface2, #f0ede8); border: 1.5px solid var(--accent, #4a7c59); border-radius: 10px; padding: 7px 10px;
    box-shadow: 0 0 0 3px color-mix(in srgb, var(--accent, #4a7c59) 18%, transparent);
  }
  .wn-mock-chips { display: flex; gap: 5px; }
  .wn-mock-chips span {
    flex: 1; text-align: center; font-size: 0.7rem; font-weight: 600; padding: 6px 0; border-radius: 9px;
    border: 1.5px solid var(--border2, #d6d0c8); color: var(--text-muted, #78716c);
  }
  .wn-mock-chips .wn-mock-now { flex: 1.35; border-color: transparent; background: color-mix(in srgb, var(--accent, #4a7c59) 14%, transparent); color: var(--accent-dk, var(--accent, #4a7c59)); font-weight: 700; }
  .wn-mock-chips .wn-mock-on { background: var(--accent, #4a7c59); border-color: var(--accent, #4a7c59); color: var(--on-accent, #fff); }
</style>

<script>
  (function() {
    document.addEventListener('DOMContentLoaded', function() {
      // ── Bump this key whenever slides change so returning users see it again ──
      var SEEN_KEY = 'ojt-whats-new-v8-apology-password-picker';
      var TOTAL = 3;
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

  /* ── Like / Dislike - optimistic UI, fire-and-forget ── */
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