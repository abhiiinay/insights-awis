<?php
/**
 * Direct article routing: bridges ?slug=... / ?id=... to a published submission.
 * Shows author card + comments section below every article.
 */
if (!defined('ABSPATH')) {
    require_once dirname(__DIR__, 3) . '/wp-load.php';
}

require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/forms.php';
require_once __DIR__ . '/includes/student-store.php';
require_once __DIR__ . '/includes/comments.php';

$raw_slug  = trim((string)($_GET['slug'] ?? ''));
$public_id = sanitize_text_field($_GET['id'] ?? '');

// Extract from REQUEST_URI if accessed via /(article|story|poem|essay)/slug
if ($raw_slug === '' && $public_id === '') {
    $req_path = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
    if (preg_match('~/(?:article|story|poem|essay)/([^/?#]+)~', $req_path, $m) && strpos($m[1], '.php') === false) {
        $raw_slug = urldecode($m[1]);
    }
}
$slug = sanitize_title($raw_slug);

/* ── helper: resolve a submission row ──────────────────────────────── */
function _awis_article_find_sub(string $public_id, string $slug): ?object
{
    if (function_exists('awis_find_submission')) {
        return awis_find_submission($public_id ?: $slug);
    }
    global $wpdb;
    $t = $wpdb->prefix . 'awis_submissions';
    if ($public_id !== '') {
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$t} WHERE public_id = %s AND status = 'Published'", $public_id));
        if ($row) return $row;
    }
    if ($slug !== '') {
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$t} WHERE (public_id = %s OR title = %s) AND status = 'Published'", $slug, $slug));
        if ($row) return $row;
    }
    return null;
}

/* ── helper: render an awis_submission article ──────────────────────── */
function _awis_render_sub_article(object $sub): void
{
    global $siteUrl, $siteName, $schoolName;

    $mins   = max(1, (int) ceil((function_exists('awis_word_count') ? awis_word_count((string)$sub->content) : str_word_count(strip_tags($sub->content))) / 200));
    $raw_c  = $sub->category ?? 'Article';
    if (strcasecmp($raw_c, 'Creative Writing') === 0 || stripos($raw_c, 'art') !== false) {
        $disp_category = 'Article';
    } elseif (stripos($raw_c, 'poe') !== false) {
        $disp_category = 'Poem';
    } elseif (stripos($raw_c, 'stor') !== false) {
        $disp_category = 'Story';
    } elseif (stripos($raw_c, 'essa') !== false) {
        $disp_category = 'Essay';
    } else {
        $disp_category = 'Article';
    }
    $isPoem = ($disp_category === 'Poem');
    $inks   = ['#ff5d8f', '#ffb703', '#3a86ff', '#06d6a0', '#9b5de5'];
    $tint   = $inks[$sub->id % count($inks)];
    $name   = $sub->student_name ?? '';
    $inst   = $sub->institution_name ?? ($sub->institution ?? '');
    $grade  = $sub->class_label ?? ($sub->year ?? '');

    // Author profile link & other published pieces
    $author_url = function_exists('awis_author_url')
        ? awis_author_url($name, $sub->student_reg ?? '')
        : ('author/' . urlencode(sanitize_title($name)));
    $author_other_pieces = function_exists('awis_get_author_other_pieces')
        ? awis_get_author_other_pieces($sub->student_reg ?: $name, (int)$sub->id, 6)
        : [];
    $total_author_pieces = count($author_other_pieces) + 1;

    // Author initials
    $words    = preg_split('/\s+/', trim($name));
    $initials = mb_strtoupper(mb_substr($words[0] ?? 'S', 0, 1) . (isset($words[1]) ? mb_substr($words[1], 0, 1) : ''));

    // Current URL for the comment form action and copy-link
    $cur_url = function_exists('awis_article_url')
        ? awis_article_url($sub->title, $sub->public_id, $sub->category ?? '')
        : (
            (((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (!empty($_SERVER['HTTP_X_FORWARDED_PROTO']) && strtolower($_SERVER['HTTP_X_FORWARDED_PROTO']) === 'https')) ? 'https' : 'http')
            . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost')
            . ($_SERVER['REQUEST_URI'] ?? '')
        );

    // Comments
    $post_id_key = (int) ($sub->wp_post_id ?? $sub->id ?? 0);
    $comments    = awis_comments_for_post($post_id_key);

    // Handle comment POST
    $comment_err = '';
    $comment_ok  = false;
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['awis_comment_submit'])) {
        $nc_name = trim(strip_tags(wp_unslash($_POST['commenter_name'] ?? '')));
        $nc_text = trim(strip_tags(wp_unslash($_POST['comment_text'] ?? '')));
        $nc_hp   = $_POST['website2'] ?? '';

        if ($nc_hp !== '') {
            $comment_ok = true;
        } elseif (mb_strlen($nc_name) < 2) {
            $comment_err = 'Please enter your name (at least 2 characters).';
        } elseif (mb_strlen($nc_text) < 5) {
            $comment_err = 'Your comment is too short — say a little more!';
        } else {
            $new_id = awis_add_comment($post_id_key, $name, $nc_name, $nc_text, $sub->title ?? '', 'reader');
            if ($new_id) {
                $comment_ok = true;
                $comments   = awis_comments_for_post($post_id_key);
            } else {
                $comment_err = 'Could not save your comment. Please try again.';
            }
        }
    }
    $comment_count = count($comments);
    ?>
<style>
/* ── article page (Wide Magazine Editorial Layout) ─────────────── */
.art-head{padding:50px 0 10px;max-width:1500px;margin:0 auto 36px}
.art-head .tag{display:inline-flex;align-items:center;padding:5px 14px;border-radius:999px;border:1px solid var(--line);font:600 12px var(--sans);letter-spacing:.04em;text-transform:uppercase;margin-bottom:18px;background:var(--alt);color:var(--ink)}
.art-head h1{font:700 clamp(2.2rem,4.6vw,3.6rem)/1.08 var(--display);letter-spacing:-.035em;margin-bottom:18px;color:var(--ink);word-break:break-word}
.byline{display:flex;flex-wrap:wrap;gap:16px;align-items:center;color:var(--mute);font-size:15px}
.byline b{color:var(--ink);font-weight:600}
.copy{background:#fff;border:1px solid var(--line);border-radius:999px;padding:6px 16px;cursor:pointer;font:600 13px var(--sans);color:var(--ink);transition:all .2s}
.copy:hover{background:var(--alt);border-color:var(--ink)}

.art-cover{width:100%;max-width:1500px;height:auto;max-height:500px;object-fit:cover;object-position:center;border-radius:20px;border:1px solid var(--line);box-shadow:0 10px 30px rgba(11,11,12,.06);margin:0 auto 48px;display:block}

.poem{max-width:68ch;margin:0 auto 60px;font:400 1.2rem/2.1 var(--serif);display:grid;padding:10px 20px}
.poem span{display:block}
.prose.is-poem, .prose.is-poem p, .prose-rich.is-poem p{font-family:var(--serif);font-size:1.2rem;line-height:2.05;max-width:72ch;margin-left:auto;margin-right:auto}

/* ── Prose Content (Wide, High-Readability Editorial) ────────── */
.prose{max-width:1500px;margin:0 auto 60px;font:400 1.15rem/1.85 var(--serif);color:var(--ink)}
.prose::after{content:"";display:table;clear:both}
.prose.prose-plain{white-space:pre-wrap}
.prose p,.prose div{margin:0 0 20px;line-height:1.85}
.prose h2{clear:both;font:700 clamp(1.6rem,3vw,2.1rem)/1.2 var(--display);letter-spacing:-.03em;margin:44px 0 16px;padding-top:10px;color:var(--ink)}
.prose h3{clear:both;font:700 clamp(1.3rem,2.2vw,1.55rem)/1.25 var(--display);letter-spacing:-.025em;margin:32px 0 12px;color:var(--ink)}
.prose h4{clear:both;font:700 1.15rem/1.3 var(--display);margin:24px 0 8px;color:var(--ink)}
.prose hr{clear:both;border:none;border-top:1px dashed var(--line);margin:40px 0}
.prose blockquote{clear:both;border-left:3px solid var(--accent);padding:14px 24px;margin:28px 0;background:var(--alt);font-style:italic;border-radius:0 14px 14px 0;font-size:1.15rem;line-height:1.75}
.prose ul,.prose ol{padding-left:30px;margin-bottom:22px}
.prose li{margin-bottom:6px;line-height:1.75}

/* ── Inline Article Images ───────────────────────────────────── */
.prose figure,.prose .article-inline-img{margin:28px 0;position:relative}
.prose figure img,.prose .article-inline-img img{display:block;max-width:100%;height:auto;border-radius:14px;border:1px solid var(--line);box-shadow:0 6px 20px rgba(11,11,12,.04);transition:transform .2s ease}
.prose figure:hover img,.prose .article-inline-img:hover img{transform:translateY(-2px)}
.prose figure.align-left,.prose .article-inline-img.align-left{float:left;margin:10px 32px 20px 0;max-width:44%;clear:left;text-align:left}
.prose figure.align-left img,.prose .article-inline-img.align-left img{margin:0}
.prose figure.align-right,.prose .article-inline-img.align-right{float:right;margin:10px 0 20px 32px;max-width:44%;clear:right;text-align:right}
.prose figure.align-right img,.prose .article-inline-img.align-right img{margin:0 0 0 auto}
.prose figure.align-center,.prose .article-inline-img.align-center{clear:both;float:none;margin:32px auto;max-width:86%;text-align:center}
.prose figure.align-center img,.prose .article-inline-img.align-center img{margin:0 auto}
.prose figcaption,.prose .article-inline-img figcaption{font:italic 400 13px var(--sans);color:var(--mute);margin-top:8px;text-align:center;display:block}
.prose .img-inline-tools,.prose .awis-img-tools{display:none!important}

/* ── Author card ───────────────────────────────────────────────── */
.byline-author-link{color:inherit;text-decoration:none;border-bottom:1.5px solid transparent;transition:border-color .2s}
.byline-author-link:hover{border-color:var(--ink);color:var(--ink)}
.author-section{max-width:1500px;margin:50px auto 10px;padding-top:40px;border-top:1px solid var(--line)}
.author-section>h2{font:700 11px var(--sans);letter-spacing:.08em;text-transform:uppercase;color:var(--mute);margin-bottom:20px}
.author-card{display:flex;gap:24px;align-items:flex-start;padding:26px 30px;border:1px solid var(--line);border-radius:24px;background:#fff;box-shadow:0 10px 30px rgba(11,11,12,.04)}
.author-avatar-link{text-decoration:none;display:block}
.author-avatar{flex:none;width:64px;height:64px;border-radius:50%;display:grid;place-items:center;font:700 1.5rem var(--display);color:#fff;border:1px solid rgba(0,0,0,.08);transition:transform .2s}
.author-avatar-link:hover .author-avatar{transform:scale(1.05)}
.author-details{flex:1}
.author-card-top{display:flex;justify-content:space-between;align-items:center;gap:12px;margin-bottom:6px;flex-wrap:wrap}
.author-details h3{font:700 1.25rem var(--display);letter-spacing:-.03em;margin:0}
.author-name-link{color:var(--ink);text-decoration:none;transition:color .15s}
.author-name-link:hover{color:var(--accent)}
.btn-author-profile{display:inline-flex;align-items:center;gap:6px;font:600 13px var(--sans);color:var(--ink);background:#fff;border:1px solid var(--line);padding:6px 14px;border-radius:999px;text-decoration:none;transition:all .15s}
.btn-author-profile:hover{background:var(--alt);border-color:var(--ink)}
.author-details .author-meta{display:flex;flex-wrap:wrap;gap:7px;margin:10px 0 12px}
.author-meta-chip{display:inline-flex;align-items:center;gap:5px;padding:4px 12px;border:1px solid var(--line);border-radius:999px;font:600 12px var(--sans);color:var(--mute);background:var(--alt)}
.author-bio-text{color:var(--ink);font-size:15px;line-height:1.6;max-width:65ch;margin:0}

/* ── Two-Column Article Layout with Right Sidebar ─────────────── */
.art-page-wrap{max-width:1500px;margin:0 auto;width:100%}
.art-layout{max-width:1500px;margin:0 auto}
.art-layout.has-sidebar{
  max-width:1500px;
  display:grid;
  grid-template-columns:minmax(0,1fr) 350px;
  gap:56px;
  align-items:start;
}
.art-page-wrap.has-sidebar .art-head,
.art-page-wrap.has-sidebar .art-cover{
  max-width:100%;
}
.art-content-col{
  min-width:0;
}
.art-content-col .art-head{
  padding:36px 0 10px;
  max-width:100%;
  margin:0 0 36px;
}
.art-content-col .art-cover{
  width:100%;
  max-width:100%;
  height:auto;
  max-height:500px;
  object-fit:cover;
  object-position:center;
  margin:0 0 48px;
}
.art-content-col .prose,
.art-content-col .poem,
.art-content-col .author-section{
  max-width:100%;
  margin-left:0;
  margin-right:0;
}

/* ── Right Sidebar: Author's Other Writings (Matching User Design) ── */
.art-sidebar{
  position:sticky;
  top:96px;
  margin-top:36px;
  margin-bottom:40px;
}
.author-sidebar-writings{
  background:#fff;
  border:1px solid rgba(0,0,0,.08);
  border-radius:16px;
  padding:26px 24px;
  box-shadow:0 4px 20px rgba(0,0,0,.03);
}
.asw-heading{
  font:700 1.25rem/1.2 var(--display);
  letter-spacing:-.025em;
  color:var(--ink);
  margin:0;
}
.asw-accent-bar{
  width:38px;
  height:3px;
  background:var(--accent, #1a5387);
  margin:10px 0 20px;
  border-radius:2px;
}
.asw-list{
  list-style:none;
  padding:0;
  margin:0;
  display:flex;
  flex-direction:column;
}
.asw-item{
  border-bottom:1px solid rgba(0,0,0,.07);
}
.asw-item:last-child{
  border-bottom:none;
}
.asw-link{
  display:flex;
  flex-direction:column;
  gap:5px;
  padding:14px 0;
  text-decoration:none;
  color:inherit;
  transition:all .15s ease;
}
.asw-item:first-child .asw-link{
  padding-top:0;
}
.asw-item-title{
  font:600 .94rem/1.42 var(--sans);
  color:#111827;
  transition:color .15s ease;
  word-break:break-word;
}
.asw-link:hover .asw-item-title{
  color:var(--accent);
}
.asw-date{
  font:400 .78rem/1.2 var(--sans);
  color:#8e95a2;
}
.asw-footer{
  margin-top:16px;
  padding-top:14px;
  border-top:1px solid rgba(0,0,0,.07);
}
.asw-view-all{
  display:flex;
  align-items:center;
  justify-content:space-between;
  gap:6px;
  font:600 12.5px var(--sans);
  color:var(--ink);
  text-decoration:none;
  transition:color .15s;
}
.asw-view-all:hover{
  color:var(--accent);
}
.asw-view-all span:last-child{
  transition:transform .15s;
}
.asw-view-all:hover span:last-child{
  transform:translateX(3px);
}

@media(max-width:980px){
  .art-layout.has-sidebar{
    grid-template-columns:1fr;
    gap:0;
  }
  .art-content-col .art-head{
    padding:24px 0 10px;
    margin-bottom:28px;
  }
  .art-sidebar{
    position:static;
    margin-top:36px;
    width:100%;
  }
  .author-sidebar-writings{
    background:transparent;
    border:none;
    border-top:1px solid var(--line);
    border-radius:0;
    padding:32px 0 0;
    box-shadow:none;
  }
  .asw-heading{
    font-size:1.2rem;
  }
  .asw-item-title{
    font-size:1rem;
  }
}

/* ── Comments ──────────────────────────────────────────────────── */
.comments-section{max-width:1500px;margin:50px auto 80px;padding-top:40px;border-top:1px solid var(--line)}
.comments-section>h2{font:700 clamp(1.4rem,3vw,2rem)/1.1 var(--display);letter-spacing:-.035em;margin-bottom:6px}
.comments-section .c-sub{color:var(--mute);font-size:14px;margin-bottom:30px}
.c-form{display:grid;grid-template-columns:1fr 1fr;gap:16px;padding:26px 30px;border:1px solid var(--line);border-radius:20px;background:var(--alt);margin-bottom:40px}
.c-form h3{font:700 1.15rem var(--display);letter-spacing:-.025em;grid-column:1/-1;margin-bottom:2px}
.c-form .field{display:flex;flex-direction:column;gap:6px}
.c-form .field.full{grid-column:1/-1}
.c-form label{font:600 11px var(--sans);letter-spacing:.05em;text-transform:uppercase;color:var(--mute)}
.c-form input,.c-form textarea{padding:10px 14px;border:1px solid var(--line);border-radius:10px;font:inherit;font-size:14px;background:#fff;color:var(--ink);resize:vertical;transition:border-color .2s,box-shadow .2s}
.c-form input:focus,.c-form textarea:focus{border-color:var(--accent);box-shadow:0 0 0 3px rgba(26,83,135,.12);outline:none}
.c-form .submit-row{grid-column:1/-1;display:flex;align-items:center;gap:14px;flex-wrap:wrap}
.btn-comment{display:inline-flex;align-items:center;gap:8px;font:600 14px var(--sans);padding:10px 22px;border:1px solid var(--ink);border-radius:999px;background:var(--ink);color:#fff;cursor:pointer;transition:all .2s}
.btn-comment:hover{background:var(--accent);border-color:var(--accent)}
.c-err{color:#dc2626;font:600 13px var(--sans);grid-column:1/-1}
.c-ok{display:flex;align-items:center;gap:10px;padding:12px 16px;background:#f0fdf4;border:1px solid #bbf7d0;border-radius:12px;font:500 14px var(--sans);color:#15803d;grid-column:1/-1}
.hp-field{position:absolute;left:-9999px;height:0;overflow:hidden}
.c-list{display:grid;gap:12px}
.c-item{display:flex;gap:14px;align-items:flex-start;padding:18px 22px;border:1px solid var(--line);border-radius:16px;background:#fff;box-shadow:0 2px 8px rgba(11,11,12,.02)}
.c-avatar{flex:none;width:38px;height:38px;border-radius:50%;border:1px solid rgba(0,0,0,.08);display:grid;place-items:center;font:700 14px var(--display);color:#fff}
.c-meta{display:flex;align-items:center;gap:8px;flex-wrap:wrap;margin-bottom:4px}
.c-meta strong{font:600 14px var(--sans)}
.c-meta time{font-size:12px;color:var(--mute)}
.c-text{margin:0;font-size:14px;line-height:1.6;color:var(--ink)}
.art-back-row{max-width:1500px;margin:20px auto 40px}

@media(max-width:800px){
  .c-form{grid-template-columns:1fr}
  .c-form .field.full,.c-form .submit-row{grid-column:1/-1}
  .author-card{flex-direction:column;gap:16px}
  .prose figure.align-left,.prose figure.align-right,
  .prose .article-inline-img.align-left,.prose .article-inline-img.align-right{
    float:none;
    max-width:100%;
    margin:20px auto;
    text-align:center;
    clear:both;
  }
  .prose figure img,.prose .article-inline-img img{margin:0 auto}
  .art-head{padding:32px 0 20px}
}
/* Author has only one publication (no sidebar): keep the page narrower */
main.art-page-wrap:not(.has-sidebar),
main.art-page-wrap:not(.has-sidebar) .art-layout,
main.art-page-wrap:not(.has-sidebar) .art-back-row {
  max-width: 1250px;
}
</style>

<main class="wrap art-page-wrap<?= !empty($author_other_pieces) ? ' has-sidebar' : '' ?>">
  <div class="art-layout<?= !empty($author_other_pieces) ? ' has-sidebar' : '' ?>">
    <div class="art-content-col">
      <div class="art-head">
        <span class="tag"><?= esc_html($disp_category) ?></span>
        <h1><?= esc_html($sub->title) ?></h1>
        <div class="byline">
          <span>By <a href="<?= esc_url($author_url) ?>" class="byline-author-link" title="View <?= esc_attr($name) ?>'s author profile"><b><?= esc_html($name) ?></b></a><?= $grade ? ', ' . esc_html($grade) : '' ?><?= $inst ? ' (' . esc_html($inst) . ')' : '' ?></span>
          <span><?= (int)$mins ?> min read</span>
          <button class="copy" type="button" id="copy">Copy link</button>
        </div>
      </div>

      <?php 
      $cover_raw = !empty($sub->image_path) ? $sub->image_path : (!empty($sub->image) ? $sub->image : '');
      $cover_url = !empty($cover_raw) ? (function_exists('awis_get_submission_image_url') ? awis_get_submission_image_url($cover_raw) : $cover_raw) : '';
      if (!empty($cover_url)):
      ?>
        <img class="art-cover" src="<?= esc_url($cover_url) ?>" alt="<?= esc_attr($sub->title) ?>">
      <?php endif; ?>

      <?php if ($isPoem && !awis_is_html($sub->content)):
          $lines = explode("\n", $sub->content);
      ?>
        <div class="poem">
          <?php foreach ($lines as $line):
              $line = rtrim($line);
              if ($line === ''): ?>
              <span style="display:block;height:1.2em"></span>
          <?php else: ?>
              <span><?= esc_html($line) ?></span>
          <?php endif; endforeach; ?>
        </div>
      <?php elseif (awis_is_html($sub->content)): ?>
        <article class="prose prose-rich <?= $isPoem ? 'is-poem' : '' ?>"><?= awis_clean_html($sub->content) ?></article>
      <?php else: ?>
        <article class="prose prose-plain"><?= nl2br(esc_html($sub->content)) ?></article>
      <?php endif; ?>

      <!-- ── Author card ──────────────────────────────────────────── -->
      <section class="author-section" id="author-section">
        <h2>About the author</h2>
        <div class="author-card">
          <a href="<?= esc_url($author_url) ?>" class="author-avatar-link" title="View <?= esc_attr($name) ?>'s author profile">
            <div class="author-avatar" style="background:<?= esc_attr($tint) ?>"><?= esc_html($initials) ?></div>
          </a>
          <div class="author-details">
            <div class="author-card-top">
              <h3><a href="<?= esc_url($author_url) ?>" class="author-name-link" title="View <?= esc_attr($name) ?>'s profile"><?= esc_html($name) ?></a></h3>
              <a href="<?= esc_url($author_url) ?>" class="btn-author-profile">View profile &amp; all works (<?= (int)$total_author_pieces ?>) →</a>
            </div>
            <div class="author-meta">
              <?php if ($grade): ?>
                <span class="author-meta-chip">
                  <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M22 10v6M2 10l10-5 10 5-10 5z"/><path d="M6 12v5c3 3 9 3 12 0v-5"/></svg>
                  <?= esc_html($grade) ?>
                </span>
              <?php endif; ?>
              <?php if ($inst): ?>
                <a href="<?= esc_url(function_exists('awis_institution_url') ? awis_institution_url($sub->institution_code ?: $inst) : ('institution/' . urlencode(sanitize_title($sub->institution_code ?: $inst)))) ?>" class="author-meta-chip" style="text-decoration:none;" title="View all writings from <?= esc_attr($inst) ?>">
                  <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><rect x="2" y="3" width="20" height="14" rx="2"/><path d="M8 21h8M12 17v4"/></svg>
                  <?= esc_html($inst) ?>
                </a>
              <?php endif; ?>
              <?php if (!empty($disp_category)): ?>
                <span class="author-meta-chip">
                  <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M12 20h9"/><path d="M16.5 3.5a2.121 2.121 0 0 1 3 3L7 19l-4 1 1-4z"/></svg>
                  <?= esc_html($disp_category) ?> writer
                </span>
              <?php endif; ?>
            </div>
            <p class="author-bio-text">
              <?= esc_html($name) ?><?= $grade ? ' is a ' . esc_html(strtolower($grade)) . ' student' : ' is a student' ?>
              <?= $inst ? ' at ' . esc_html($inst) : '' ?>.
              This piece was published in <em><?= esc_html($siteName ?? 'AWIS Blog') ?></em>.
              It is a <?= (int)$mins ?>-minute read.
            </p>
          </div>
        </div>
      </section>
    </div>

    <!-- ── Right sidebar: Other writings by this author ──────────── -->
    <?php if (!empty($author_other_pieces)): ?>
      <aside class="art-sidebar">
        <div class="author-sidebar-writings">
          <h3 class="asw-heading">Author's Other Writings</h3>
          <div class="asw-accent-bar" aria-hidden="true"></div>
          <ul class="asw-list">
            <?php foreach ($author_other_pieces as $aop): 
                $aop_time = !empty($aop['date']) ? strtotime($aop['date']) : false;
                $aop_date = $aop_time ? date('F j, Y', $aop_time) : ($aop['date'] ?? '');
            ?>
              <li class="asw-item">
                <a href="<?= esc_url($aop['permalink']) ?>" class="asw-link" title="<?= esc_attr($aop['title']) ?>">
                  <span class="asw-item-title"><?= esc_html($aop['title']) ?></span>
                  <?php if (!empty($aop_date)): ?>
                    <time class="asw-date"><?= esc_html($aop_date) ?></time>
                  <?php endif; ?>
                </a>
              </li>
            <?php endforeach; ?>
          </ul>
          <?php if (!empty($author_url)): ?>
            <div class="asw-footer">
              <a href="<?= esc_url($author_url) ?>" class="asw-view-all">
                <span>View all by <?= esc_html($name) ?> (<?= (int)$total_author_pieces ?>)</span>
                <span aria-hidden="true">→</span>
              </a>
            </div>
          <?php endif; ?>
        </div>
      </aside>
    <?php endif; ?>
  </div>

  <!-- ── Comments section ─────────────────────────────────────── -->
 <?php /* <section class="comments-section" id="comments">
    <h2>Comments <span style="font-size:1rem;font-weight:400;color:var(--mute)">(<?= $comment_count ?>)</span></h2>
    <p class="c-sub">Share your thoughts on this piece — the author will see your message.</p>

    <form class="c-form" method="post" action="<?= esc_url($cur_url) ?>#comments" novalidate>
      <h3>Leave a comment</h3>
      <?php if ($comment_ok): ?>
        <div class="c-ok">
          <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="#0a7040" stroke-width="2.5"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.01"/></svg>
          Thank you! Your comment has been posted.
        </div>
      <?php else: ?>
        <?php if ($comment_err): ?>
          <p class="c-err"><?= esc_html($comment_err) ?></p>
        <?php endif; ?>
        <div class="hp-field" aria-hidden="true">
          <label>Leave blank <input name="website2" tabindex="-1" autocomplete="off"></label>
        </div>
        <div class="field">
          <label for="c-name">Your name <span style="color:#d62e63">*</span></label>
          <input id="c-name" name="commenter_name" maxlength="80" placeholder="e.g. Name "
                 value="<?= isset($_POST['commenter_name']) ? esc_attr(strip_tags(wp_unslash($_POST['commenter_name']))) : '' ?>" required>
        </div>
        <div class="field"><!-- spacer --></div>
        <div class="field full">
          <label for="c-text">Your comment <span style="color:#d62e63">*</span></label>
          <textarea id="c-text" name="comment_text" rows="4" maxlength="1000"
                    placeholder="What did this piece make you think or feel?" required><?= isset($_POST['comment_text']) ? esc_html(strip_tags(wp_unslash($_POST['comment_text']))) : '' ?></textarea>
        </div>
        <div class="submit-row">
          <button class="btn-comment" type="submit" name="awis_comment_submit" value="1">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><line x1="22" y1="2" x2="11" y2="13"/><polygon points="22 2 15 22 11 13 2 9 22 2"/></svg>
            Post comment
          </button>
          <small style="color:var(--mute)">Max 1 000 characters</small>
        </div>
      <?php endif; ?>
    </form>

    <?php if (empty($comments)): ?>
      <div class="c-empty">
        <div class="c-empty-icon">💬</div>
        <p>No comments yet — be the first to share your thoughts!</p>
      </div>
    <?php else: ?>
      <div class="c-list">
        <?php
        $avatar_colors = ['#3a86ff','#9b5de5','#ff5d8f','#06d6a0','#ffb703'];
        foreach ($comments as $ci => $cm):
          $av_bg  = $avatar_colors[$ci % count($avatar_colors)];
          $av_let = mb_strtoupper(mb_substr($cm['name'] ?? 'A', 0, 1));
          $dt     = isset($cm['time']) ? date('j M Y', strtotime($cm['time'])) : '—';
        ?>
          <div class="c-item">
            <div class="c-avatar" style="background:<?= esc_attr($av_bg) ?>"><?= esc_html($av_let) ?></div>
            <div>
              <div class="c-meta">
                <strong><?= esc_html($cm['name'] ?? 'Anonymous') ?></strong>
                <time datetime="<?= esc_attr($cm['time'] ?? '') ?>"><?= esc_html($dt) ?></time>
              </div>
              <p class="c-text"><?= esc_html($cm['text'] ?? '') ?></p>
            </div>
          </div>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </section> */ ?>

  <div class="art-back-row"><a class="btn" href="read">&larr; Back to all pieces</a></div>
</main>

<script>
(function(){
  const b = document.getElementById('copy');
  if(!b) return;
  b.addEventListener('click', function(){
    navigator.clipboard.writeText(location.href).then(function(){
      b.textContent='Copied!';
      setTimeout(function(){b.textContent='Copy link';},2000);
    });
  });
})();
</script>
<?php
}  // end _awis_render_sub_article

/* ═══════════════════════════════════════════════════════════════════
   ROUTING
   ═══════════════════════════════════════════════════════════════════ */

// 1. Try resolving student submission by public_id or title/slug
$sub = null;
if ($public_id !== '') {
    $sub = function_exists('awis_find_submission') ? awis_find_submission($public_id) : _awis_article_find_sub($public_id, '');
}
if (!$sub && $raw_slug !== '') {
    $sub = function_exists('awis_find_submission') ? awis_find_submission($raw_slug) : _awis_article_find_sub('', $raw_slug);
}

if ($sub) {
    // 301 Canonical redirect: If accessed via old percent-encoded Malayalam URL, legacy query string, or wrong type prefix (e.g. /article/story-slug instead of /story/story-slug)
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
        $canonical_url = awis_article_url($sub->title, $sub->public_id, $sub->category ?? '');
        $req_path      = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH) ?? '';
        $can_path      = parse_url($canonical_url, PHP_URL_PATH) ?? '';

        if (strpos($_SERVER['REQUEST_URI'] ?? '', 'article.php') !== false) {
            wp_safe_redirect($canonical_url, 301);
            exit;
        }

        // 301 redirect to canonical type-based URL (e.g. /story/orutthante-koottukaaran)
        if ($req_path !== '' && $can_path !== '' && rtrim($req_path, '/') !== rtrim($can_path, '/')) {
            wp_safe_redirect($canonical_url, 301);
            exit;
        }
    }
    $pageTitle = $sub->title;
    $active    = 'read';
    get_header();
    _awis_render_sub_article($sub);
    get_footer();
    exit;
}

// 2. Try WordPress post by slug
if ($slug !== '') {
    $wp_query = new WP_Query([
        'name'           => $slug,
        'post_type'      => 'post',
        'posts_per_page' => 1,
        'post_status'    => 'publish',
    ]);
    if ($wp_query->have_posts()) {
        include __DIR__ . '/single.php';
        exit;
    }
}

// 4. 404
status_header(404);
$pageTitle = 'Piece not found';
$active    = 'read';
get_header(); ?>
<main class="wrap">
  <div class="pagehead"><h1>Not found</h1><p class="lead">We could not find that piece. It may have moved or is not yet published.</p></div>
  <p style="margin-top:34px"><a class="btn" href="read">Back to all pieces</a></p>
</main>
<?php get_footer(); exit;
