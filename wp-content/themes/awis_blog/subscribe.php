<?php
if (!defined('ABSPATH')) {
    require_once dirname(__DIR__, 3) . '/wp-load.php';
}
require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/forms.php';

$email = field('email', 150);
$success = false;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (filter_var($email, FILTER_VALIDATE_EMAIL)) {
        save_record('subscribers.jsonl', ['email' => $email]);
        $success = true;
    }
}

$pageTitle = 'Subscribed';
$active = '';
get_header();
?>
<main class="wrap" style="padding:90px 20px;display:grid;place-items:center;min-height:calc(100vh - 120px)">
  <div style="max-width:560px;width:100%;background:#fff;border:2px solid var(--ink);border-radius:28px;padding:clamp(32px,5vw,56px);box-shadow:10px 10px 0 #ffb703;text-align:center">
    <?php if ($success): ?>
      <div style="width:56px;height:56px;border-radius:50%;background:#d9f7e8;border:2px solid var(--ink);display:grid;place-items:center;margin:0 auto 20px;font-size:1.5rem">✓</div>
      <h1 style="font:800 clamp(1.8rem,5vw,2.4rem)/1.1 var(--display);letter-spacing:-.04em;margin-bottom:12px">You're on the list!</h1>
      <p style="color:var(--mute);font-size:1.05rem;line-height:1.6;margin-bottom:28px">Thank you for subscribing. We will send you the latest articles, essays, poems and stories every Friday.</p>
      <a class="btn" href="read">Start reading</a>
    <?php else: ?>
      <h1 style="font:800 clamp(1.8rem,5vw,2.4rem)/1.1 var(--display);letter-spacing:-.04em;margin-bottom:12px">Subscribe to our newsletter</h1>
      <p style="color:var(--mute);font-size:1.05rem;line-height:1.6;margin-bottom:28px">Get fresh student writing in your inbox every Friday.</p>
      <form method="post" action="subscribe" style="display:flex;gap:10px;max-width:420px;margin:0 auto;flex-wrap:wrap">
        <input type="email" name="email" placeholder="Your email address" style="flex:1;min-width:220px;padding:14px 18px;border:2px solid var(--ink);border-radius:12px;font:inherit" required>
        <button class="btn" type="submit" style="padding:14px 24px">Join</button>
      </form>
    <?php endif; ?>
  </div>
</main>
<?php get_footer(); ?>
