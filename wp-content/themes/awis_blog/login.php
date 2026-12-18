<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/forms.php';

$_sr = rtrim($siteUrl, '/'); // e.g. http://localhost/markazawisblog

// Handle logout action first
if (isset($_GET['logout'])) { student_logout(); header('Location: ' . $_sr . '/login?bye=1'); exit; }

// Redirect if already logged in
if (is_student_logged_in()) { header('Location: ' . $_sr . '/mycorner'); exit; }

$error = '';
$username_val = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_ok()) {
        $error = 'Session expired. Please refresh and try again.';
    } else {
        $username_val = erp_normalise_reg(field('username', 40));
        $password     = unslash_value((string)($_POST['password'] ?? ''));
        if ($username_val === '' || $password === '') {
            $error = 'Enter your register number and password.';
        } elseif (!student_login($username_val, $password)) {
            $error = student_login_error();
        } else {
            session_write_close();
            header('Location: ' . $_sr . '/mycorner'); exit;
        }
    }
}

$bye       = isset($_GET['bye']);
$pageTitle = 'Student Login';
$active    = '';
require __DIR__.'/includes/header.php';
?>
<style>
/* ── Login page ────────────────────────────────────────────────────────── */
.login-wrap{min-height:calc(100vh - 100px);display:grid;place-items:center;padding:48px clamp(20px,4vw,56px) 72px}
.login-card{width:100%;max-width:460px;background:#fff;border:1px solid var(--line);border-radius:28px;padding:clamp(36px,5vw,52px);box-shadow:0 20px 48px rgba(11,11,12,.08)}
.login-badge{display:inline-flex;align-items:center;gap:8px;background:#fff;border:1px solid #e4e4e7;border-radius:999px;padding:6px 14px;font:500 13px var(--sans);color:var(--text);margin-bottom:24px}
.login-badge i{width:8px;height:8px;border-radius:50%;background:var(--accent);display:inline-block}
.login-card h1{font:700 clamp(28px,4vw,36px)/1.08 var(--display);letter-spacing:-.035em;margin-bottom:8px;color:var(--ink)}
.login-card .sub{color:var(--mute);font-size:15px;line-height:1.6;margin-bottom:30px}
.lfield{display:grid;gap:6px;margin-bottom:20px}
.lfield label{font:600 14px var(--sans);color:var(--ink)}
.lfield input{width:100%;padding:13px 20px;border:1px solid #d4d4d8;border-radius:999px;font:15px var(--sans);background:#fff;color:var(--ink);transition:border-color .2s,box-shadow .2s}
.lfield input:focus{outline:none;border-color:var(--accent);box-shadow:0 0 0 3px rgba(26,83,135,.15)}
.lfield.pass{position:relative}
.lfield.pass input{padding-right:52px}
.eye-btn{position:absolute;right:16px;bottom:12px;background:none;border:none;cursor:pointer;color:var(--soft);padding:4px;display:grid;place-items:center;transition:color .2s}
.eye-btn:hover{color:var(--ink)}
.lerr{display:flex;align-items:center;gap:10px;background:#fff5f5;border:1px solid #fed7d7;border-radius:14px;padding:14px 18px;margin-bottom:24px;font:500 14px var(--sans);color:#c53030}
.lerr svg{flex:none;color:#e53e3e}
.lsuccess{display:flex;align-items:center;gap:10px;background:#f0fff4;border:1px solid #c6f6d5;border-radius:14px;padding:14px 18px;margin-bottom:24px;font:500 14px var(--sans);color:#22543d}
.lsuccess svg{flex:none;color:#38a169}
.login-btn{width:100%;margin-top:10px;min-height:50px;font:600 15px var(--sans);cursor:pointer;border-radius:999px;background:var(--ink);border:1px solid var(--ink);color:#fff;transition:all .2s}
.login-btn:hover{background:var(--accent);border-color:var(--accent);transform:translateY(-2px);box-shadow:0 8px 20px rgba(26,83,135,.25)}
.login-links{display:flex;flex-direction:column;gap:10px;margin-top:24px;padding-top:20px;border-top:1px solid var(--line);font-size:14px;text-align:center}
.login-links a{color:var(--accent);font-weight:600;transition:color .2s}
.login-links a:hover{text-decoration:underline}
.test-box{background:var(--alt);border:1px dashed #d4d4d8;border-radius:14px;padding:14px 18px;margin-top:20px;font-size:13px;color:var(--mute)}
.test-box code{background:rgba(0,0,0,.06);border-radius:6px;padding:2px 7px;font-family:monospace;color:var(--ink)}
.hp{position:absolute;left:-9999px;height:0;overflow:hidden}
</style>

<main class="login-wrap">
  <div class="login-card">
    <div class="login-badge"><i></i> Student Portal</div>
    <h1>Welcome back</h1>
    <p class="sub">Log in to submit your work and track its progress.</p>

    <?php if ($error): ?>
      <div class="lerr" role="alert">
        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
        <?= e($error) ?>
      </div>
    <?php endif; ?>
    <?php if ($bye): ?>
      <div class="lsuccess" role="status">
        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.01"/></svg>
        You have been logged out successfully.
      </div>
    <?php endif; ?>

    <form method="post" action="login" novalidate>
      <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">

      <div class="lfield">
        <label for="l-username">Register number</label>
        <input id="l-username" name="username" type="text" value="<?= e($username_val) ?>" autocomplete="username" autocapitalize="characters" spellcheck="false" required>
      </div>

      <div class="lfield pass">
        <label for="l-password">Password</label>
        <input id="l-password" name="password" type="password" autocomplete="current-password" required>
        <button type="button" class="eye-btn" id="eyeBtn" aria-label="Show password">
          <svg id="eyeIcon" width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg>
        </button>
      </div>

      <button class="btn login-btn" type="submit" id="loginSubmitBtn">Log in</button>
    </form>

    <div class="login-links">
      <a href="activate">First time here? Activate your account</a>
      <a href="activate?reset=1">Forgot password?</a>
      <a href="coordinator-login">Coordinator? Log in here</a>
    </div>

    <?php if (erp_is_fake()): ?>
      <div class="test-box">
        <b>Test mode active</b><br>
        Enrolled students (INST-A): <code>TEST001</code> or <code>TEST002</code> (Password: <code>Password123</code>)<br>
        Or <a href="activate" style="color:var(--ink);font-weight:700">activate another test account</a>.
      </div>
    <?php endif; ?>
  </div>
</main>

<script>
// Toggle password visibility
(function(){
  const btn = document.getElementById('eyeBtn');
  const inp = document.getElementById('l-password');
  const ico = document.getElementById('eyeIcon');
  if(!btn) return;
  btn.addEventListener('click', function(){
    const show = inp.type === 'password';
    inp.type = show ? 'text' : 'password';
    ico.innerHTML = show
      ? '<path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94"/><path d="M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19"/><line x1="1" y1="1" x2="23" y2="23"/>'
      : '<path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/>';
    btn.setAttribute('aria-label', show ? 'Hide password' : 'Show password');
  });
})();
</script>

<?php require __DIR__.'/includes/footer.php'; ?>
