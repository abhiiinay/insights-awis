<?php
if (!defined('ABSPATH')) {
    require_once dirname(__DIR__, 3) . '/wp-load.php';
}
$pageTitle = "About"; $active = "about";
$theme_uri = function_exists('get_template_directory_uri') ? get_template_directory_uri() : '';
require_once __DIR__.'/includes/config.php';
$post_count = function_exists('awis_get_total_published_count')
    ? awis_get_total_published_count()
    : (wp_count_posts()->publish ?? (isset($articles) ? count($articles) : 5));
$team = [["Ms. Priya Nair","English teacher, head editor","#ffb703"],["Mr. Anand Kumar","Malayalam and Hindi editor","#8ecae6"],["Ms. Sara Thomas","Librarian, events lead","#ff9aa2"],["Mr. Imran Khan","Web and photography","#9be8c3"]];
get_header();
?>
<main class="wrap">
  <div class="page-hero-banner">
    <div class="page-hero-content">
      <span class="page-hero-pill"><span class="dot"></span>About The Publication</span>
      <h1 class="page-hero-title">Student writing, read closely & <em>published.</em></h1>
      <p class="page-hero-lead">A publication written by the students of <?= e($schoolName) ?> — providing young writers a real voice, a thoughtful audience, and genuine pride in their craft.</p>
      <div class="page-hero-tags">
        <span class="page-hero-tag">Est. 2024</span>
        <span class="page-hero-tag">Teacher Mentored</span>
        <span class="page-hero-tag">Every Grade Included</span>
      </div>
    </div>
    <div class="page-hero-media">
      <img class="page-hero-img" src="<?= esc_url($theme_uri) ?>/images/about-hero-banner.jpg" alt="Student Writing Workshop" loading="eager" onerror="this.src='<?= esc_url($theme_uri) ?>/images/poetry-library-banner.webp'">
    </div>
  </div>

  <section style="padding-top:40px">
    <div class="prose-block">
      <p><?= e($siteName) ?> began with one notice-board and a pile of notebooks. Students were writing wonderful things that nobody outside the classroom ever saw. So we gave those pieces a home.</p>
      <p>Today every grade writes for it. Pieces are read by teacher-editors, polished together with the writer, and published under the student's own name. The best are printed in our yearly magazine.</p>
    </div>
  </section>

  <section>
    <h2>What we believe</h2>
    <div class="vals">
      <div class="val"><b>Everyone can write</b>You do not need to be the best in the class. You only need to have something to say.</div>
      <div class="val"><b>Editing is kindness</b>Editors help you say it better. They never take the piece away from you.</div>
      <div class="val"><b>Your words are yours</b>Every piece belongs to its author. We publish with permission, always.</div>
    </div>
  </section>

  <div class="stats" role="list" aria-label="By the numbers" data-animate-stats>
    <div role="listitem"><b data-target="<?= esc_attr($post_count) ?>" data-suffix="+"><?= esc_html($post_count) ?>+</b><span>Pieces published</span></div>
    <div role="listitem"><b data-target="64">64</b><span>Young writers</span></div>
    <div role="listitem"><b data-target="12">12</b><span>Grades writing</span></div>
  </div>

  <!-- <section>
    <h2>Meet the editors</h2>
    <p class="lead">Teachers who read every piece. Change these names in <code>about.php</code>.</p>
    <div class="team">
      <?php foreach ($team as $t): ?>
      <div class="person">
        <div class="avatar" style="background:<?= e($t[2]) ?>"><?= e(mb_substr(preg_replace('/^(Ms|Mr|Mrs|Dr)\.?\s+/', '', $t[0]), 0, 1)) ?></div>
        <b><?= e($t[0]) ?></b><span><?= e($t[1]) ?></span>
      </div>
      <?php endforeach; ?>
    </div>
  </section> -->

  <section class="invite">
    <h2>Have something to say?</h2>
    <div><p>Send it to us. We would love to read it.</p><a class="btn" href="mycorner">Send your piece</a></div>
  </section>
</main>
<?php get_footer(); ?>
