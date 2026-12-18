<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/forms.php';
require_once __DIR__ . '/includes/coordinator-auth.php';

$_sr = rtrim($siteUrl, '/'); // e.g. http://localhost/markazawisblog

// Handle logout action first
if (isset($_GET['logout'])) {
    coordinator_logout();
    header('Location: ' . $_sr . '/coordinator-login?bye=1');
    exit;
}

// Redirect if already logged in as coordinator
if (is_coordinator_logged_in()) {
    header('Location: ' . $_sr . '/review');
    exit;
}

$error        = '';
$username_val = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_ok()) {
        $error = 'Session expired. Please refresh and try again.';
    } else {
        $username_val = field('username', 100);
        $password     = unslash_value((string) ($_POST['password'] ?? ''));

        if ($username_val === '' || $password === '') {
            $error = 'Enter your username and password.';
        } elseif (!coordinator_login($username_val, $password)) {
            $error = coordinator_login_error();
        } else {
            session_write_close();
            header('Location: ' . $_sr . '/review');
            exit;
        }
    }
}

$bye       = isset($_GET['bye']);
$pageTitle = 'Coordinator Login';
$active    = '';
require __DIR__ . '/includes/header.php';
?>
<style>
/* ── Coordinator login page (matching login.php card look) ────────────── */
.login-wrap{min-height:calc(100vh - 120px);display:grid;place-items:center;padding:60px clamp(20px,4vw,56px) 80px}
.login-card{width:100%;max-width:440px;background:#fff;border:1px solid var(--line);border-radius:28px;padding:clamp(32px,5vw,48px);box-shadow:0 20px 48px rgba(11,11,12,.06)}
.login-badge{display:inline-flex;align-items:center;gap:8px;background:var(--alt);border:1px solid var(--line);border-radius:999px;padding:6px 14px;font:600 12px var(--sans);color:var(--mute);margin-bottom:24px}
.login-badge i{width:8px;height:8px;border-radius:50%;background:var(--accent);display:inline-block}
.login-card h1{font:700 clamp(1.8rem,4vw,2.4rem)/1.1 var(--display);letter-spacing:-.035em;margin-bottom:8px}
.login-card .sub{color:var(--mute);font-size:15px;margin-bottom:32px;line-height:1.5}
.lfield{display:grid;gap:6px;margin-bottom:18px}
.lfield label{font:600 13px var(--sans);color:var(--ink)}
.lfield input{width:100%;padding:13px 18px;border:1px solid var(--line);border-radius:999px;font:inherit;font-size:14px;background:#fff;color:var(--ink);transition:border-color .2s,box-shadow .2s}
.lfield input:focus{outline:none;border-color:var(--accent);box-shadow:0 0 0 3px rgba(26,83,135,.12)}
.lfield.pass{position:relative}
.lfield.pass input{padding-right:50px}
.eye-btn{position:absolute;right:14px;bottom:11px;background:none;border:none;cursor:pointer;color:var(--mute);padding:4px;display:grid;place-items:center;transition:color .2s}
.eye-btn:hover{color:var(--ink)}
.lerr{display:flex;align-items:center;gap:10px;background:#fef2f2;border:1px solid #fecaca;border-radius:14px;padding:12px 16px;margin-bottom:20px;font:500 14px var(--sans);color:#991b1b}
.lerr svg{flex:none;color:#dc2626}
.lsuccess{display:flex;align-items:center;gap:10px;background:#f0fdf4;border:1px solid #bbf7d0;border-radius:14px;padding:12px 16px;margin-bottom:20px;font:500 14px var(--sans);color:#15803d}
.lsuccess svg{flex:none;color:#16a34a}
.login-btn{width:100%;margin-top:8px;padding:14px;font:700 15px var(--display);letter-spacing:-.02em;cursor:pointer;border:1px solid var(--ink);border-radius:999px;background:var(--ink);color:#fff;transition:all .2s}
.login-btn:hover{background:var(--accent);border-color:var(--accent)}
.login-links{display:flex;justify-content:space-between;gap:16px;flex-wrap:wrap;margin-top:24px;padding-top:20px;border-top:1px solid var(--line);font-size:13px}
.login-links a{color:var(--ink);font-weight:600;text-decoration:none}
.login-links a:hover{color:var(--accent)}
.test-box{background:var(--alt);border:1px solid var(--line);border-radius:14px;padding:14px 16px;margin-top:20px;font-size:13px;color:var(--mute)}
.test-box code{background:#fff;border:1px solid var(--line);border-radius:6px;padding:2px 6px;font-family:monospace;color:var(--ink)}
.hp{position:absolute;left:-9999px;height:0;overflow:hidden}
</style>

<main class="login-wrap">
  <div class="login-card">
    <div class="login-badge"><i></i> Coordinator Portal</div>
    <h1>Coordinator login</h1>
    <p class="sub">Log in with your credentials to review student work from your institution.</p>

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

    <form method="post" action="coordinator-login" novalidate>
      <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">

      <div class="lfield">
        <label for="c-username">Username</label>
        <input id="c-username" name="username" type="text" value="<?= e($username_val) ?>" autocomplete="username" spellcheck="false" required>
      </div>

      <div class="lfield pass">
        <label for="c-password">Password</label>
        <input id="c-password" name="password" type="password" autocomplete="current-password" required>
        <button type="button" class="eye-btn" id="eyeBtn" aria-label="Show password">
          <svg id="eyeIcon" width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg>
        </button>
      </div>

      <button class="btn login-btn" type="submit" id="loginSubmitBtn">Log in as coordinator</button>
    </form>

    <div class="login-links">
      <a href="login">Student? Log in to My Corner</a>
    </div>

    <?php if (erp_is_fake()): ?>
      <div class="test-box">
        <b>Test mode active</b><br>
        Coordinator: <code>coord.a</code> / <code>Test@Coord1</code> (INST-A)<br>
        Former coordinator (refused): <code>former.coord</code> / <code>Test@Coord2</code> (INST-B)
      </div>
    <?php endif; ?>
  </div>
</main>

<script>
// Toggle password visibility
(function(){
  const btn = document.getElementById('eyeBtn');
  const inp = document.getElementById('c-password');
  const ico = document.getElementById('eyeIcon');
  if(!btn || !inp || !ico) return;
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

<?php require __DIR__ . '/includes/footer.php'; ?>
