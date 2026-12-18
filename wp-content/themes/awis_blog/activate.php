<?php
/**
 * Activate account (first visit) and reset password (forgot it).
 *
 * Step 1  Register number + date of birth, checked against the ERP.
 * Step 2  One-time code sent to the mobile number in the ERP.
 * Step 3  The student chooses their own password.
 *
 * The date of birth is used only to check, and is never stored.
 */
if (!defined('ABSPATH')) {
    require_once dirname(__DIR__, 3) . '/wp-load.php';
}
require_once __DIR__.'/includes/auth.php';
require_once __DIR__.'/includes/config.php';
require_once __DIR__.'/includes/forms.php';

$_sr = rtrim($siteUrl, '/');

if (is_student_logged_in()) { header('Location: ' . $_sr . '/mycorner'); exit; }

if (isset($_GET['restart'])) { unset($_SESSION['activation']); header('Location: ' . $_sr . '/activate'); exit; }

$act    = $_SESSION['activation'] ?? null;
$error  = '';
$notice = '';
$reg_val = '';

// An unfinished activation expires after 15 minutes.
if ($act && ($act['expires'] ?? 0) < time()) {
    unset($_SESSION['activation']);
    $act    = null;
    $notice = 'That took a while, so we started again. Enter your details once more.';
}

$step = $act['step'] ?? 'details';

const SPP_ERP_DOWN = 'We can’t reach the student records system right now. Try again in a few minutes.';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $posted_step = field('step', 20);
    $ip = client_ip();

    if (!csrf_ok()) {
        $error = 'Session expired. Please refresh and try again.';
    } elseif ($posted_step !== $step) {
        $error = 'This page was out of date, so we reloaded it. Please try again.';

    // ── Step 1: register number + date of birth ──────────────────────────────
    } elseif ($step === 'details') {
        $reg_val = erp_normalise_reg(field('register_number', 40));
        $dob     = field('dob', 10);
        $dob_ok  = DateTime::createFromFormat('!Y-m-d', $dob);

        if ($reg_val === '' || !preg_match('/^[A-Z0-9\/-]{3,40}$/', $reg_val)) {
            $error = 'Enter your register number exactly as it appears on your ID card.';
        } elseif (!$dob_ok || $dob_ok->format('Y-m-d') !== $dob || $dob_ok > new DateTime()) {
            $error = 'Enter your date of birth.';
        } elseif (throttle_blocked("act:$reg_val", 5, 900) || throttle_blocked("act-ip:$ip", 20, 900)) {
            $error = 'Too many attempts. Wait 15 minutes, then try again.';
            portal_log('activate', $reg_val, 'throttled');
        } else {
            $check = erp_verify_student($reg_val, $dob);
            if ($check === null) {
                $error = SPP_ERP_DOWN;
                portal_log('activate', $reg_val, 'erp-down');
            } elseif (empty($check['match'])) {
                throttle_fail("act:$reg_val");
                throttle_fail("act-ip:$ip");
                $error = 'Those details don’t match our records. Check your register number and date of birth.';
                portal_log('activate', $reg_val, 'no-match');
                        } elseif (empty($check['active'])) {
                $error = 'Your record shows you are no longer enrolled. If that’s wrong, contact your institution office.';
                portal_log('activate', $reg_val, 'inactive');
            } else {
                if (!erp_otp_enabled()) {
                    unset($check['match']);
                    $_SESSION['activation'] = [
                        'step'      => 'password',
                        'reg'       => $reg_val,
                        'profile'   => $check,
                        'reset'     => account_get($reg_val) !== null,
                        'reference' => '',
                        'test_code' => '',
                        'fails'     => 0,
                        'resends'   => 0,
                        'expires'   => time() + 900,
                    ];
                    throttle_clear("act:$reg_val");
                    portal_log('activate', $reg_val, 'activated-without-code');
                    header('Location: ' . $_sr . '/activate'); exit;
                }
                $otp = erp_send_otp($reg_val);
                if ($otp === null) {
                    $error = SPP_ERP_DOWN;
                } elseif (empty($otp['sent']) || ($otp['reference'] ?? '') === '') {
                    $error = 'We couldn’t send a code to your registered mobile number. Ask your institution office to check it.';
                    portal_log('activate', $reg_val, 'otp-not-sent');
                } else {
                    unset($check['match']);
                    $_SESSION['activation'] = [
                        'step'      => 'code',
                        'reg'       => $reg_val,
                        'profile'   => $check,
                        'reset'     => account_get($reg_val) !== null,
                        'reference' => $otp['reference'],
                        'test_code' => $otp['test_code'] ?? '',
                        'fails'     => 0,
                        'resends'   => 0,
                        'expires'   => time() + 900,
                    ];
                    throttle_clear("act:$reg_val");
                    portal_log('activate', $reg_val, 'code-sent');
                    header('Location: ' . $_sr . '/activate'); exit;
                }
            }
        }

    // ── Step 2: one-time code ────────────────────────────────────────────────
    } elseif ($step === 'code' && field('resend') === '1') {
        if ($act['resends'] >= 3) {
            $error = 'You’ve asked for three new codes. Start again, or wait and try later.';
        } else {
            $otp = erp_send_otp($act['reg']);
            if (!$otp || empty($otp['sent'])) {
                $error = SPP_ERP_DOWN;
            } else {
                $_SESSION['activation']['reference'] = $otp['reference'];
                $_SESSION['activation']['test_code'] = $otp['test_code'] ?? '';
                $_SESSION['activation']['resends']++;
                $_SESSION['activation']['fails'] = 0;
                $notice = 'We sent a new code. Use the latest one.';
            }
        }
    } elseif ($step === 'code') {
        $code  = preg_replace('/\D/', '', field('code', 12));
        $check = strlen($code) === 6 ? erp_verify_otp($act['reference'], $code) : ['valid' => false];
        if ($check === null) {
            $error = SPP_ERP_DOWN;
        } elseif (empty($check['valid'])) {
            $_SESSION['activation']['fails']++;
            portal_log('activate', $act['reg'], 'bad-code');
            if ($_SESSION['activation']['fails'] >= 5) {
                unset($_SESSION['activation']);
                header('Location: ' . $_sr . '/activate?toomany=1'); exit;
            }
            $error = 'That code isn’t right. Check the latest SMS and try again.';
        } else {
            $_SESSION['activation']['step']    = 'password';
            $_SESSION['activation']['expires'] = time() + 900;
            header('Location: ' . $_sr . '/activate'); exit;
        }

    // ── Step 3: choose a password ────────────────────────────────────────────
    } elseif ($step === 'password') {
        $p1 = unslash_value((string) ($_POST['password'] ?? ''));
        $p2 = unslash_value((string) ($_POST['password2'] ?? ''));
        $reg = (string) ($act['reg'] ?? '');
        $pw_ok = strlen($p1) >= 8
                 && preg_match('/[A-Z]/', $p1)
                 && preg_match('/[a-z]/', $p1)
                 && preg_match('/[0-9]/', $p1)
                 && preg_match('/[^A-Za-z0-9]/', $p1);
        if (!$pw_ok) {
            $error = 'Password must be at least 8 characters and include an uppercase letter, a lowercase letter, a number, and a special character.';
        } elseif ($p1 !== $p2) {
            $error = 'The two passwords don’t match.';
        } elseif ($reg !== '' && stripos($p1, $reg) !== false) {
            $error = 'Don’t use your register number in your password.';
        } elseif (!account_set_password($reg, $p1, (array) ($act['profile'] ?? []))) {
            $error = 'We couldn’t save your password. Please try again.';
        } else {
            portal_log('activate', $reg, !empty($act['reset']) ? 'password-reset' : 'activated');
            unset($_SESSION['activation']);
            student_start_session($reg);
            session_write_close();
            header('Location: ' . $_sr . '/mycorner'); exit;
        }
    }

    $act  = $_SESSION['activation'] ?? null;
    $step = $act['step'] ?? 'details';
}

if (isset($_GET['toomany'])) {
    $error = 'Too many wrong codes. Enter your details again to get a new one.';
}

$is_reset  = !empty($act['reset']) || isset($_GET['reset']);
$step_no   = ['details' => 1, 'code' => 2, 'password' => 3][$step];
$step_titles = [
    'details'  => $is_reset ? 'Reset Details' : 'Student Verification',
    'code'     => 'Verification Code',
    'password' => 'Create Password',
];
$step_label = $step_titles[$step] ?? 'Activation';
$pageTitle  = $is_reset ? 'Reset your password' : 'Activate your account';
$active     = '';
require __DIR__.'/includes/header.php';
?>
<style>
/* =====================================================================
   Activate & Password Reset Template
   Aligned with index.php design system
   Headings: Inter Tight · Body: Inter · Accent: rgb(26, 83, 135)
   ===================================================================== */
.act-wrap {
  position: relative;
  min-height: calc(100vh - 90px);
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  padding: clamp(48px, 6vw, 84px) clamp(20px, 4vw, 40px);
  background: #fff;
}
.act-wrap::before {
  content: "";
  position: absolute;
  inset: 0;
  background-image: linear-gradient(#f1f1f3 1px, transparent 1px);
  background-size: 100% 36px;
  opacity: .75;
  pointer-events: none;
}
.act-card {
  position: relative;
  width: 100%;
  max-width: 480px;
  background: #fff;
  border: 1px solid var(--line);
  border-radius: 28px;
  padding: clamp(32px, 5vw, 48px);
  box-shadow: 0 20px 48px rgba(11, 11, 12, .07), 0 1px 3px rgba(11, 11, 12, .04);
}

/* ── 3-Step Progress Tracker ────────────────────────────────────────── */
.act-progress {
  display: flex;
  align-items: center;
  justify-content: space-between;
  margin-bottom: 26px;
  padding-bottom: 20px;
  border-bottom: 1px solid var(--line);
}
.act-prog-step {
  display: flex;
  align-items: center;
  gap: 8px;
  font-size: 13px;
  font-weight: 500;
  color: var(--soft);
}
.act-prog-step.is-active {
  color: var(--ink);
  font-weight: 700;
}
.act-prog-step.is-done {
  color: var(--accent);
  font-weight: 600;
}
.prog-dot {
  width: 26px;
  height: 26px;
  border-radius: 50%;
  display: grid;
  place-items: center;
  font: 600 12px/1 var(--sans);
  background: #fafafa;
  border: 1px solid #d4d4d8;
  color: var(--soft);
  transition: all .2s;
  flex: none;
}
.act-prog-step.is-active .prog-dot {
  border-color: var(--accent);
  background: var(--accent-tint, #f0f5fa);
  color: var(--accent);
  box-shadow: 0 0 0 3px rgba(26, 83, 135, .15);
}
.act-prog-step.is-done .prog-dot {
  background: var(--accent);
  border-color: var(--accent);
  color: #fff;
}
.act-prog-line {
  flex: 1;
  height: 2px;
  background: #e4e4e7;
  margin: 0 10px;
  border-radius: 2px;
  transition: background .3s;
}
.act-prog-line.is-done {
  background: var(--accent);
}

/* ── Pill badge (matching hm-pill) ─────────────────────────────────── */
.act-pill {
  display: inline-flex;
  align-items: center;
  gap: 8px;
  padding: 6px 14px;
  border: 1px solid #e4e4e7;
  border-radius: 999px;
  background: #fff;
  font: 500 12px/1.3 var(--sans);
  color: var(--text);
  margin-bottom: 18px;
}
.act-dot {
  width: 7px;
  height: 7px;
  border-radius: 50%;
  background: var(--accent);
  flex: none;
}

/* ── Typography ─────────────────────────────────────────────────────── */
.act-card h1 {
  font: 700 clamp(26px, 4vw, 34px)/1.15 var(--display);
  letter-spacing: -.035em;
  color: var(--ink);
  margin: 0 0 8px;
}
.act-card h1 em {
  font-style: normal;
  color: var(--accent);
}
.act-card .sub {
  color: var(--mute);
  font-size: 15px;
  line-height: 1.6;
  margin: 0 0 24px;
}

/* ── Form Fields ────────────────────────────────────────────────────── */
.lfield {
  display: grid;
  gap: 6px;
  margin-bottom: 20px;
}
.lfield label {
  font: 600 14px var(--sans);
  color: var(--ink);
}
.lfield small {
  color: var(--soft);
  font-size: 13px;
  line-height: 1.4;
}
.lfield input {
  width: 100%;
  padding: 13px 18px;
  border: 1px solid #d4d4d8;
  border-radius: 12px;
  font: 15px var(--sans);
  background: #fff;
  color: var(--ink);
  transition: border-color .2s, box-shadow .2s;
}
.lfield input:focus {
  outline: none;
  border-color: var(--accent);
  box-shadow: 0 0 0 3px rgba(26, 83, 135, .15);
}
.lfield input.code {
  font: 700 24px/1.2 var(--display);
  letter-spacing: .35em;
  text-align: center;
  border-radius: 14px;
  padding: 14px 18px;
  background: #fafafa;
}
.lfield input.code:focus {
  background: #fff;
}

/* Password field with eye toggle */
.lfield.pass {
  position: relative;
}
.lfield.pass input {
  padding-right: 50px;
}
.eye-btn {
  position: absolute;
  right: 14px;
  top: 36px;
  background: none;
  border: none;
  cursor: pointer;
  color: var(--soft);
  padding: 4px;
  display: grid;
  place-items: center;
  border-radius: 6px;
  transition: color .2s;
}
.eye-btn:hover {
  color: var(--ink);
}

/* ── Alerts ─────────────────────────────────────────────────────────── */
.act-alert {
  display: flex;
  align-items: flex-start;
  gap: 12px;
  border-radius: 14px;
  padding: 14px 16px;
  margin-bottom: 24px;
  font: 500 14px/1.5 var(--sans);
}
.act-alert svg {
  flex: none;
  margin-top: 1px;
}
.act-alert--err {
  background: #fef2f2;
  border: 1px solid #fecaca;
  color: #991b1b;
}
.act-alert--err svg {
  color: #dc2626;
}
.act-alert--note {
  background: #f0f5fa;
  border: 1px solid #dce6f0;
  color: #1a5387;
}
.act-alert--note svg {
  color: #1a5387;
}

/* ── Primary Action Button (matching hm-btn) ────────────────────────── */
.act-btn {
  width: 100%;
  margin-top: 10px;
  min-height: 50px;
  padding: 13px 26px;
  border-radius: 999px;
  border: 1px solid var(--ink);
  background: var(--ink);
  color: #fff;
  font: 600 15px/1.2 var(--sans);
  cursor: pointer;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  gap: 10px;
  transition: background .2s, border-color .2s, color .2s, transform .2s, box-shadow .2s;
}
.act-btn svg {
  width: 18px;
  height: 18px;
  flex: none;
  transition: transform .2s;
}
.act-btn:hover {
  background: var(--accent);
  border-color: var(--accent);
  color: #fff;
  transform: translateY(-2px);
  box-shadow: 0 8px 20px rgba(26, 83, 135, .25);
}
.act-btn:hover svg {
  transform: translateX(2px);
}
.link-btn {
  background: none;
  border: none;
  padding: 0;
  font: 600 14px var(--sans);
  color: var(--accent);
  text-decoration: underline;
  text-underline-offset: 3px;
  cursor: pointer;
  transition: opacity .2s;
}
.link-btn:hover {
  opacity: .8;
}

/* ── Card Footer ────────────────────────────────────────────────────── */
.act-foot {
  display: flex;
  justify-content: space-between;
  align-items: center;
  gap: 16px;
  flex-wrap: wrap;
  margin-top: 26px;
  padding-top: 20px;
  border-top: 1px solid var(--line);
  font-size: 14px;
  color: var(--mute);
}
.act-foot a {
  color: var(--accent);
  font-weight: 600;
  text-decoration: none;
  transition: color .2s;
}
.act-foot a:hover {
  text-decoration: underline;
}

/* ── Test Mode Callout ──────────────────────────────────────────────── */
.act-test-box {
  background: var(--alt);
  border: 1px dashed #d4d4d8;
  border-radius: 14px;
  padding: 14px 18px;
  margin-bottom: 24px;
  font-size: 13px;
  line-height: 1.5;
  color: var(--mute);
}
.act-test-box .test-head {
  display: flex;
  align-items: center;
  gap: 8px;
  font-weight: 600;
  color: var(--ink);
  margin-bottom: 6px;
}
.act-test-box .test-head svg {
  color: var(--accent);
}
.act-test-box code {
  background: #fff;
  border: 1px solid #e4e4e7;
  border-radius: 6px;
  padding: 2px 7px;
  font-family: monospace;
  font-size: 13px;
  color: var(--ink);
  font-weight: 600;
}
.act-test-box code.code-hl {
  background: #eef5fc;
  border-color: #bad3eb;
  color: var(--accent);
  letter-spacing: .08em;
  font-size: 14px;
}

.hp {
  position: absolute;
  left: -9999px;
  height: 0;
  overflow: hidden;
}

/* ── Segmented strength bar ─────────────────────────────────────────── */
.pw-bar-wrap {
  display: flex;
  gap: 5px;
  margin-top: 10px;
}
.pw-seg {
  flex: 1;
  height: 6px;
  border-radius: 999px;
  background: #e4e4e7;
  transition: background .3s ease;
}
.pw-seg.s1 { background: #ef4444; }
.pw-seg.s2 { background: #f97316; }
.pw-seg.s3 { background: #eab308; }
.pw-seg.s4 { background: #22c55e; }
.pw-missing {
  min-height: 20px;
  margin-top: 7px;
  font: 500 12.5px/1.4 var(--sans);
  color: #dc2626;
  display: flex;
  align-items: center;
  gap: 5px;
  transition: opacity .2s;
}
.pw-missing.hidden { opacity: 0; }
.pw-missing svg { flex: none; }

/* ── Password requirement checklist ─────────────────────────────────── */
.pw-rules {
  display: flex;
  flex-direction: column;
  gap: 10px;
  margin-top: 14px;
  padding: 16px 18px;
  background: #f0faf4;
  border: 1px solid #bbf7d0;
  border-radius: 14px;
  list-style: none;
  margin-bottom: 0;
}
.pw-rule {
  display: flex;
  align-items: center;
  gap: 10px;
  font: 500 13.5px/1.3 var(--sans);
  color: #6b7280;
  transition: color .25s;
}
.pw-rule .rule-icon {
  width: 22px;
  height: 22px;
  border-radius: 50%;
  border: 2px solid #d1d5db;
  background: #fff;
  display: grid;
  place-items: center;
  flex: none;
  transition: background .25s, border-color .25s;
}
.pw-rule .rule-icon svg {
  opacity: 0;
  transition: opacity .15s;
  stroke: #fff;
}
.pw-rule.pass {
  color: #166534;
  font-weight: 600;
}
.pw-rule.pass .rule-icon {
  background: #16a34a;
  border-color: #16a34a;
}
.pw-rule.pass .rule-icon svg {
  opacity: 1;
}
.pw-match-msg {
  display: flex;
  align-items: center;
  gap: 6px;
  font: 500 13px/1.3 var(--sans);
  margin-top: 8px;
  min-height: 20px;
  transition: color .2s;
}
.pw-match-msg.ok  { color: #15803d; }
.pw-match-msg.err { color: #dc2626; }
.pw-match-msg svg { flex: none; }
</style>

<main class="act-wrap">
  <div class="act-card">
    <!-- Stepper progress -->
    <div class="act-progress" aria-label="Step progress">
      <div class="act-prog-step <?= $step_no >= 1 ? ($step_no > 1 ? 'is-done' : 'is-active') : '' ?>">
        <div class="prog-dot"><?= $step_no > 1 ? '<svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3"><polyline points="20 6 9 17 4 12"/></svg>' : '1' ?></div>
        <span class="prog-label">Details</span>
      </div>
      <div class="act-prog-line <?= $step_no > 1 ? 'is-done' : '' ?>"></div>
      <div class="act-prog-step <?= $step_no >= 2 ? ($step_no > 2 ? 'is-done' : 'is-active') : '' ?>">
        <div class="prog-dot"><?= $step_no > 2 ? '<svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3"><polyline points="20 6 9 17 4 12"/></svg>' : '2' ?></div>
        <span class="prog-label">Verify</span>
      </div>
      <div class="act-prog-line <?= $step_no > 2 ? 'is-done' : '' ?>"></div>
      <div class="act-prog-step <?= $step_no >= 3 ? 'is-active' : '' ?>">
        <div class="prog-dot">3</div>
        <span class="prog-label">Password</span>
      </div>
    </div>

    <!-- Active step pill -->
    <div class="act-pill"><span class="act-dot"></span>Step <?= $step_no ?> of 3 · <?= esc_html($step_label) ?></div>

    <?php if ($error): ?>
      <div class="act-alert act-alert--err" role="alert">
        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
        <div><?= e($error) ?></div>
      </div>
    <?php endif; ?>

    <?php if ($notice): ?>
      <div class="act-alert act-alert--note" role="status">
        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="8" x2="12.01" y2="8"/></svg>
        <div><?= e($notice) ?></div>
      </div>
    <?php endif; ?>

    <?php if ($step === 'details'): ?>
      <h1><?= $is_reset ? 'Reset your <em>password</em>' : 'Activate your <em>account</em>' ?></h1>
            <p class="sub"><?= erp_otp_enabled()
          ? 'We’ll verify your record with your institution and text a one-time code to your registered mobile number.'
          : 'We’ll check your details against your institution’s records.' ?></p>

      <?php if (erp_is_fake()): ?>
        <div class="act-test-box">
          <div class="test-head">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="8" x2="12.01" y2="8"/></svg>
            <b>Test mode: demo records active</b>
          </div>
          Try <code>TEST001</code> with date of birth <code>2005-06-15</code>.
        </div>
      <?php endif; ?>

      <form method="post" action="activate" novalidate>
        <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="step" value="details">

        <div class="lfield">
          <label for="a-reg">Register number</label>
          <input id="a-reg" name="register_number" value="<?= e($reg_val) ?>" autocomplete="username" autocapitalize="characters" spellcheck="false" placeholder="e.g. 2024AWIS001" required>
          <small>As printed on your student identity card.</small>
        </div>

        <div class="lfield">
          <label for="a-dob">Date of birth</label>
          <input id="a-dob" name="dob" type="date" max="<?= date('Y-m-d') ?>" required>
          <small>Used only to verify your identity; never stored or shared.</small>
        </div>

        <button class="act-btn" type="submit">
          <span>Check my details</span>
          <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M5 12h14"/><path d="M13 6l6 6-6 6"/></svg>
        </button>
      </form>

      <div class="act-foot">
        <span>Already activated?</span>
        <a href="login">Log in to your account &rarr;</a>
      </div>

    <?php elseif ($step === 'code'): ?>
      <h1>Enter verification <em>code</em></h1>
      <p class="sub">We texted a 6-digit code to the mobile number registered for <b><?= e($act['reg']) ?></b>.</p>

      <?php if (erp_is_fake() && $act['test_code'] !== ''): ?>
        <div class="act-test-box">
          <div class="test-head">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="8" x2="12.01" y2="8"/></svg>
            <b>Test mode: no SMS sent</b>
          </div>
          Your verification code is <code class="code-hl"><?= e($act['test_code']) ?></code>
        </div>
      <?php endif; ?>

      <form method="post" action="activate" novalidate>
        <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="step" value="code">

        <div class="lfield">
          <label for="a-code">6-digit verification code</label>
          <input id="a-code" class="code" name="code" inputmode="numeric" autocomplete="one-time-code" maxlength="6" pattern="[0-9]{6}" placeholder="······" required autofocus>
          <small>Enter the code sent to your mobile phone.</small>
        </div>

        <button class="act-btn" type="submit">
          <span>Confirm and continue</span>
          <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M5 12h14"/><path d="M13 6l6 6-6 6"/></svg>
        </button>
      </form>

      <form method="post" action="activate" class="act-foot">
        <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="step" value="code">
        <input type="hidden" name="resend" value="1">
        <button type="submit" class="link-btn">Didn’t receive it? Send new code</button>
        <a href="activate?restart=1">Start over</a>
      </form>

    <?php else: ?>
      <h1><?= $act['reset'] ? 'Choose a new <em>password</em>' : 'Set your <em>password</em>' ?></h1>
      <p class="sub">Welcome, <b><?= e($act['profile']['display_name'] ?? '') ?></b>. Set a secure password to access your writing corner.</p>

      <form method="post" action="activate" novalidate>
        <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="step" value="password">
        <input type="hidden" name="username" value="<?= e($act['reg']) ?>" autocomplete="username">

        <div class="lfield pass">
          <label for="a-p1">New password</label>
          <input id="a-p1" name="password" type="password" autocomplete="new-password" placeholder="At least 8 characters" required>
          <button type="button" class="eye-btn" data-target="a-p1" aria-label="Toggle password visibility">
            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg>
          </button>
          <!-- segmented strength bar -->
          <div class="pw-bar-wrap" id="pw-bar" aria-hidden="true">
            <div class="pw-seg" id="seg-0"></div>
            <div class="pw-seg" id="seg-1"></div>
            <div class="pw-seg" id="seg-2"></div>
            <div class="pw-seg" id="seg-3"></div>
          </div>
          <!-- missing hint -->
          <div class="pw-missing hidden" id="pw-missing" aria-live="polite">
            <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
            <span id="pw-missing-text"></span>
          </div>
          <!-- requirement checklist -->
          <ul class="pw-rules" id="pw-rules" aria-live="polite">
            <li class="pw-rule" id="r-len">
              <span class="rule-icon"><svg width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="#fff" stroke-width="3.5"><polyline points="20 6 9 17 4 12"/></svg></span>
              Password must be over 8 characters
            </li>
            <li class="pw-rule" id="r-num">
              <span class="rule-icon"><svg width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="#fff" stroke-width="3.5"><polyline points="20 6 9 17 4 12"/></svg></span>
              Password must contain 1 number
            </li>
            <li class="pw-rule" id="r-special">
              <span class="rule-icon"><svg width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="#fff" stroke-width="3.5"><polyline points="20 6 9 17 4 12"/></svg></span>
              Password must contain 1 special character
            </li>
            <li class="pw-rule" id="r-case">
              <span class="rule-icon"><svg width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="#fff" stroke-width="3.5"><polyline points="20 6 9 17 4 12"/></svg></span>
              Password must contain 1 upper case and 1 lower case letter
            </li>
          </ul>
        </div>

        <div class="lfield pass">
          <label for="a-p2">Confirm password</label>
          <input id="a-p2" name="password2" type="password" autocomplete="new-password" placeholder="Retype your password" required>
          <button type="button" class="eye-btn" data-target="a-p2" aria-label="Toggle password visibility">
            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg>
          </button>
          <!-- match indicator -->
          <div class="pw-match-msg" id="pw-match" aria-live="polite"></div>
        </div>

        <button class="act-btn" id="pw-submit" type="submit" disabled style="opacity:.55;cursor:not-allowed;">
          <span>Save password &amp; access portal</span>
          <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M5 12h14"/><path d="M13 6l6 6-6 6"/></svg>
        </button>
      </form>
    <?php endif; ?>
  </div>
</main>

<script>
(function () {
  /* ── Eye-toggle (all password fields) ──────────────────────────────── */
  var eyeSVG = {
    show: '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg>',
    hide: '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94"/><path d="M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19"/><line x1="1" y1="1" x2="23" y2="23"/></svg>'
  };
  document.querySelectorAll('.eye-btn').forEach(function (btn) {
    btn.addEventListener('click', function () {
      var input = document.getElementById(this.getAttribute('data-target'));
      if (!input) return;
      var show = input.type === 'password';
      input.type = show ? 'text' : 'password';
      this.innerHTML = show ? eyeSVG.hide : eyeSVG.show;
      this.setAttribute('aria-label', show ? 'Hide password' : 'Show password');
    });
  });

  /* ── Real-time password validation (Step 3 only) ────────────────────── */
  var p1    = document.getElementById('a-p1');
  var p2    = document.getElementById('a-p2');
  var match = document.getElementById('pw-match');
  var btn   = document.getElementById('pw-submit');
  if (!p1 || !p2 || !match || !btn) return;

  var rules = [
    { id: 'r-len',     label: 'over 8 characters',                    test: function (v) { return v.length > 8; } },
    { id: 'r-num',     label: 'at least 1 number',                    test: function (v) { return /[0-9]/.test(v); } },
    { id: 'r-special', label: 'at least 1 special character',         test: function (v) { return /[^A-Za-z0-9]/.test(v); } },
    { id: 'r-case',    label: 'both upper and lower case letters',    test: function (v) { return /[A-Z]/.test(v) && /[a-z]/.test(v); } }
  ];

  /* segment colour classes indexed by number of rules passed */
  var SEG_CLASS = ['', 's1', 's2', 's3', 's4'];

  function check () {
    var v = p1.value;
    var passed = 0;
    var firstMissing = '';

    rules.forEach(function (r, i) {
      var el = document.getElementById(r.id);
      var ok = r.test(v);
      if (ok) {
        passed++;
        if (el) el.classList.add('pass');
      } else {
        if (!firstMissing) firstMissing = r.label;
        if (el) el.classList.remove('pass');
      }
    });

    /* update segments — colour as many as rules passed, rest grey */
    for (var s = 0; s < 4; s++) {
      var seg = document.getElementById('seg-' + s);
      if (!seg) continue;
      seg.className = 'pw-seg';
      if (s < passed) seg.classList.add(SEG_CLASS[passed]);
    }

    /* show / hide missing hint */
    var missingEl  = document.getElementById('pw-missing');
    var missingTxt = document.getElementById('pw-missing-text');
    if (v.length === 0) {
      if (missingEl) missingEl.classList.add('hidden');
    } else if (firstMissing) {
      if (missingTxt) missingTxt.textContent = 'Missing: ' + firstMissing;
      if (missingEl)  missingEl.classList.remove('hidden');
    } else {
      if (missingEl) missingEl.classList.add('hidden');
    }

    checkMatch();
  }

  function checkMatch () {
    var allPass = rules.every(function (r) { return r.test(p1.value); });
    var v2 = p2.value;
    var matched = v2.length > 0 && p1.value === v2;
    var mismatch = v2.length > 0 && p1.value !== v2;

    if (matched) {
      match.className = 'pw-match-msg ok';
      match.innerHTML = '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3"><polyline points="20 6 9 17 4 12"/></svg> Passwords match';
    } else if (mismatch) {
      match.className = 'pw-match-msg err';
      match.innerHTML = '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg> Passwords do not match';
    } else {
      match.className = 'pw-match-msg';
      match.innerHTML = '';
    }

    var ready = allPass && matched;
    btn.disabled = !ready;
    btn.style.opacity = ready ? '1' : '.55';
    btn.style.cursor  = ready ? '' : 'not-allowed';
  }

  p1.addEventListener('input', check);
  p2.addEventListener('input', checkMatch);
})();
</script>

<?php require __DIR__.'/includes/footer.php'; ?>
