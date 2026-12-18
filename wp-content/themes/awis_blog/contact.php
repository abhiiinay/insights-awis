<?php
/**
 * Contact Page Template
 */
if (!defined('ABSPATH')) {
    require_once dirname(__DIR__, 3) . '/wp-load.php';
}

require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/forms.php';

$errors   = [];
$old      = [];
$sent     = isset($_GET['sent']);
$subjects = ["A question", "Feedback on the site", "Report a problem", "Suggest an event", "Something else"];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $old = [
        "name"    => sanitize_text_field(wp_unslash($_POST['name'] ?? '')),
        "email"   => sanitize_email(wp_unslash($_POST['email'] ?? '')),
        "subject" => sanitize_text_field(wp_unslash($_POST['subject'] ?? '')),
        "message" => sanitize_textarea_field(wp_unslash($_POST['message'] ?? ''))
    ];

    if (!csrf_ok()) {
        $errors[] = "Your session expired. Please try again.";
    } elseif (!empty($_POST['website'])) {
        // Honeypot trap
        wp_safe_redirect(home_url('/contact?sent=1'));
        exit;
    } else {
        if (mb_strlen($old["name"]) < 2) {
            $errors[] = "Please write your name.";
        }
        if (!filter_var($old["email"], FILTER_VALIDATE_EMAIL)) {
            $errors[] = "Please add a valid email address so we can reply.";
        }
        if (!in_array($old["subject"], $subjects, true)) {
            $errors[] = "Please choose a subject.";
        }
        if (mb_strlen($old["message"]) < 10) {
            $errors[] = "Your message is a little short. Please write at least a sentence.";
        }

        if (!$errors) {
            if (save_record('messages.jsonl', $old)) {
                wp_safe_redirect(home_url('/contact?sent=1'));
                exit;
            }
            $errors[] = "We could not save your message. Please try again later.";
        }
    }
}

$pageTitle = "Contact the editors";
$active    = "contact";
get_header();
?>
<main class="wrap">
  <div class="pagehead">
    <h1>Contact</h1>
    <p class="lead">Questions, ideas or a problem with the site? The editors read every message.</p>
  </div>

  <?php if ($sent): ?>
    <div class="alert ok" style="margin-top:50px">
      <h2>Message sent.</h2>
      <p>Thank you. We will reply by email, usually within a few days.</p>
    </div>
  <?php else: ?>
  <div class="formgrid">
    <form method="post" action="contact" novalidate>
      <?php if ($errors): ?>
        <div class="alert err" role="alert">
          <b>Please fix this:</b>
          <ul><?php foreach ($errors as $m): ?><li><?= esc_html($m) ?></li><?php endforeach; ?></ul>
        </div>
      <?php endif; ?>

      <input type="hidden" name="csrf" value="<?= esc_attr(csrf_token()) ?>">
      <div class="hp" aria-hidden="true"><label>Leave this empty <input name="website" tabindex="-1" autocomplete="off"></label></div>

      <div class="row2">
        <div class="field">
          <label for="name">Your name</label>
          <input id="name" name="name" value="<?= esc_attr($old["name"] ?? '') ?>" required>
        </div>
        <div class="field">
          <label for="email">Email</label>
          <input id="email" name="email" type="email" value="<?= esc_attr($old["email"] ?? '') ?>" required>
        </div>
      </div>

      <div class="field">
        <label for="subject">Subject</label>
        <select id="subject" name="subject" required>
          <option value="">Choose</option>
          <?php foreach ($subjects as $s): ?>
            <option <?= ($old["subject"] ?? '') === $s ? 'selected' : '' ?>><?= esc_html($s) ?></option>
          <?php endforeach; ?>
        </select>
      </div>

      <div class="field">
        <label for="message">Message</label>
        <textarea id="message" name="message" style="min-height:200px" required><?= esc_textarea($old["message"] ?? '') ?></textarea>
      </div>

      <button class="btn" type="submit">Send message</button>
    </form>

    <aside class="panel" style="background:#fff">
      <div>
        <h3>Other ways to reach us</h3>
        <p>Drop a note in the box outside the library, or come talk to an editor in person.</p>
      </div>
      <div>
        <h4>Email</h4>
        <p><a href="mailto:<?= esc_attr($contact["email"] ?? '') ?>"><?= esc_html($contact["email"] ?? '') ?></a></p>
      </div>
      <div>
        <h4>Office hours</h4>
        <p><?= esc_html($contact["hours"] ?? '') ?></p>
      </div>
      <div>
        <h4>Where to find us</h4>
        <p><?= esc_html($contact["address"] ?? '') ?></p>
      </div>
    </aside>
  </div>
  <?php endif; ?>
</main>
<?php get_footer(); ?>