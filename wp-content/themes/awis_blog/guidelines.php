<?php
if (!defined('ABSPATH')) {
    require_once dirname(__DIR__, 3) . '/wp-load.php';
}
$pageTitle = "Writing guidelines"; $active = "";
require_once __DIR__.'/includes/config.php';
get_header();
?>
<main class="wrap">
  <div class="pagehead">
    <h1>Guidelines</h1>
    <p class="lead">Simple rules so every piece is safe, original and ready to shine.</p>
  </div>

  <section style="padding-top:60px">
    <div class="dd">
      <div class="yes"><h3>Please do</h3><ul>
        <li>Write your own work, in your own words.</li>
        <li>Write in any language you love.</li>
        <li>Give your piece a title.</li>
        <li>Say what you really think, kindly.</li>
        <li>Be ready to edit it with your teacher-editor.</li></ul></div>
      <div class="no"><h3>Please do not</h3><ul>
        <li>Copy from books, websites or other students.</li>
        <li>Include your phone number, address or full school timetable.</li>
        <li>Write anything that hurts or targets a real person.</li>
        <li>Include violent, hateful or adult content.</li>
        <li>Use someone else's photo without asking.</li></ul></div>
    </div>
  </section>

  <section>
    <h2>How long?</h2>
    <table class="lens">
      <tr><th>Articles</th><td>400 to 1,500 words</td></tr>
      <tr><th>Essays</th><td>300 to 1,000 words</td></tr>
      <tr><th>Poems</th><td>Any length up to about 40 lines</td></tr>
      <tr><th>Stories</th><td>300 to 1,200 words</td></tr>
    </table>
  </section>

  <section>
    <h2>What happens next</h2>
    <div class="steps">
      <?php foreach ($steps as $s): ?><div class="step"><b><?= e($s[0]) ?></b><p><?= e($s[1]) ?></p></div><?php endforeach; ?>
    </div>
  </section>

  <section>
    <h2>Common questions</h2>
    <div style="margin-top:34px;max-width:860px">
      <?php foreach ($faq as $q): ?><details><summary><?= e($q[0]) ?></summary><p><?= e($q[1]) ?></p></details><?php endforeach; ?>
    </div>
  </section>

  <section class="invite">
    <h2>Ready to write?</h2>
    <div><p>Your teacher-editor is waiting.</p><a class="btn" href="mycorner">Send your piece</a></div>
  </section>
</main>
<?php get_footer(); ?>
