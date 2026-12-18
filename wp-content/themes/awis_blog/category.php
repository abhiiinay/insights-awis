<?php
/**
 * Category Archive Template
 */
if (!defined('ABSPATH')) {
    require_once dirname(__DIR__, 3) . '/wp-load.php';
}

$theme_uri = function_exists('get_template_directory_uri') ? get_template_directory_uri() : '';
require_once __DIR__ . '/includes/config.php';

// Determine if a specific category is requested
$cat_obj = null;
$slug_in = strtolower(trim((string)($_GET['type'] ?? '')));

// Extract from REQUEST_URI if accessed via /category/slug
if ($slug_in === '') {
    $req_path = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
    if (preg_match('~/category/([^/?#]+)~', $req_path, $m) && strpos($m[1], '.php') === false) {
        $slug_in = strtolower(urldecode($m[1]));
    }
}

// 301 Redirect old ?type=slug query URLs to clean /category/slug URLs
if (!empty($_GET['type']) && strpos($_SERVER['REQUEST_URI'] ?? '', 'category.php') === false && strpos($_SERVER['REQUEST_URI'] ?? '', '?type=') !== false && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
    $norm = function_exists('awis_normalize_cat_slug') ? awis_normalize_cat_slug($_GET['type']) : sanitize_title($_GET['type']);
    if (!empty($norm)) {
        wp_safe_redirect(function_exists('awis_category_url') ? awis_category_url($norm) : home_url('/category/' . urlencode($norm)), 301);
        exit;
    }
}

// Only allowed categories: article, essay, poem, stories
$allowed_cat_slugs = ['articles', 'essays', 'poems', 'stories'];

if (function_exists('is_category') && is_category()) {
    $cat_obj = get_queried_object();
} elseif ($slug_in !== '') {
    // Try matching WP category by slug or plural slug
    if (strpos($slug_in, 'art') !== false || strpos($slug_in, 'creative') !== false) {
        $cat_obj = get_category_by_slug('articles') ?: get_category_by_slug('article');
    } elseif (strpos($slug_in, 'essa') !== false) {
        $cat_obj = get_category_by_slug('essays') ?: get_category_by_slug('essay');
    } elseif (strpos($slug_in, 'poe') !== false) {
        $cat_obj = get_category_by_slug('poems') ?: get_category_by_slug('poem');
    } elseif (strpos($slug_in, 'stor') !== false) {
        $cat_obj = get_category_by_slug('stories') ?: get_category_by_slug('story');
    }
} elseif (isset($_GET['cat'])) {
    $cat_obj = get_category((int)$_GET['cat']);
}

// Verify that the requested category is among the 4 allowed categories
if ($cat_obj) {
    $norm_check = function_exists('awis_normalize_cat_slug') ? awis_normalize_cat_slug($cat_obj->slug) : $cat_obj->slug;
    if (!in_array($norm_check, $allowed_cat_slugs, true)) {
        $cat_obj = null;
    }
}

// Color palette for category headers (only article, poem, story, essay)
$cat_colors = [
    'article' => '#4ea8de',
    'articles'=> '#4ea8de',
    'poem'    => '#ffb703',
    'poems'   => '#ffb703',
    'story'   => '#8ecae6',
    'stories' => '#8ecae6',
    'essay'   => '#ff9aa2',
    'essays'  => '#ff9aa2',
];

$pageTitle = $cat_obj ? $cat_obj->name : "Categories";
$active    = "category";
get_header();
?>
<style>
/* ── Publication Cards Grid (Image 2 design) ── */
.read-card-grid {
  display: grid !important;
  grid-template-columns: repeat(3, minmax(0, 1fr)) !important;
  gap: 28px !important;
  margin: 36px 0 64px !important;
  width: 100% !important;
  box-sizing: border-box !important;
}

.read-card {
  position: relative !important;
  display: flex !important;
  flex-direction: column !important;
  background: #ffffff !important;
  border: 1px solid var(--line, #e7e7e9) !important;
  border-radius: 20px !important;
  overflow: hidden !important;
  text-decoration: none !important;
  color: inherit !important;
  transition: transform .22s cubic-bezier(.16, 1, .3, 1), box-shadow .22s ease, border-color .22s ease !important;
  box-shadow: 0 4px 14px rgba(11, 11, 12, .03) !important;
  box-sizing: border-box !important;
}

.read-card:hover {
  transform: translateY(-4px) !important;
  box-shadow: 0 16px 36px rgba(11, 11, 12, .08) !important;
  border-color: #cbd5e1 !important;
}

.read-card-media {
  position: relative !important;
  width: 100% !important;
  height: 220px !important;
  min-height: 220px !important;
  max-height: 220px !important;
  background: #f4f4f5 !important;
  overflow: hidden !important;
}

.read-card-media img {
  width: 100% !important;
  height: 100% !important;
  object-fit: cover !important;
  display: block !important;
  transition: transform .35s ease !important;
}

.read-card:hover .read-card-media img {
  transform: scale(1.04) !important;
}

.read-card-badge {
  position: absolute !important;
  top: 14px !important;
  left: 14px !important;
  z-index: 2 !important;
  background: #ffffff !important;
  color: #0b0b0c !important;
  border: 1px solid #d4d4d8 !important;
  border-radius: 999px !important;
  padding: 5px 14px !important;
  font: 700 11px/1.2 var(--sans, 'Inter', sans-serif) !important;
  letter-spacing: .08em !important;
  text-transform: uppercase !important;
  box-shadow: 0 2px 8px rgba(0, 0, 0, .06) !important;
}

.read-card-body {
  padding: 22px 22px 18px 22px !important;
  display: flex !important;
  flex-direction: column !important;
  flex: 1 !important;
  box-sizing: border-box !important;
}

.read-card-title {
  font: 700 1.25rem/1.32 var(--display, 'Inter Tight', 'Noto Sans Malayalam', sans-serif) !important;
  letter-spacing: -.02em !important;
  color: var(--ink, #0b0b0c) !important;
  margin: 0 0 8px 0 !important;
  display: -webkit-box !important;
  -webkit-line-clamp: 2 !important;
  -webkit-box-orient: vertical !important;
  overflow: hidden !important;
  word-break: break-word !important;
  transition: color .15s ease !important;
}

.read-card:hover .read-card-title {
  color: var(--accent, #1a5387) !important;
}

.read-card-excerpt {
  font: 400 0.86rem/1.45 var(--sans, 'Inter', sans-serif) !important;
  color: #64748b !important;
  margin: 0 0 14px 0 !important;
  display: -webkit-box !important;
  -webkit-line-clamp: 2 !important;
  -webkit-box-orient: vertical !important;
  overflow: hidden !important;
  word-break: break-word !important;
}

.read-card-byline,
.read-card-author {
  margin: 0 0 14px 0 !important;
  display: flex !important;
  align-items: flex-start !important;
  gap: 9px !important;
}

.read-card-author-icon {
  flex-shrink: 0 !important;
  width: 28px !important;
  height: 28px !important;
  border-radius: 50% !important;
  background: #f1f5f9 !important;
  border: 1px solid #e2e8f0 !important;
  color: #64748b !important;
  display: flex !important;
  align-items: center !important;
  justify-content: center !important;
  margin-top: 1px !important;
}

.read-card-author-info {
  display: flex !important;
  flex-direction: column !important;
  gap: 2px !important;
  min-width: 0 !important;
  flex: 1 !important;
}

.read-card-name,
.read-card-author-name {
  font-family: var(--sans, 'Inter', sans-serif) !important;
  font-weight: 500 !important;
  font-size: 0.90rem !important;
  line-height: 1.35 !important;
  color: #1e293b !important;
  display: -webkit-box !important;
  -webkit-line-clamp: 1 !important;
  -webkit-box-orient: vertical !important;
  overflow: hidden !important;
  word-break: break-word !important;
}

.read-card-school,
.read-card-author-school {
  font-family: var(--sans, 'Inter', sans-serif) !important;
  font-weight: 400 !important;
  font-size: 0.80rem !important;
  line-height: 1.35 !important;
  color: #64748b !important;
  display: -webkit-box !important;
  -webkit-line-clamp: 2 !important;
  -webkit-box-orient: vertical !important;
  overflow: hidden !important;
  word-break: break-word !important;
}

.read-card-footer {
  margin-top: auto !important;
  padding-top: 14px !important;
  border-top: 1px solid #f4f4f5 !important;
  display: flex !important;
  justify-content: space-between !important;
  align-items: center !important;
}

.read-card-mins {
  font: 500 0.86rem var(--sans, 'Inter', sans-serif) !important;
  color: var(--mute, #55565b) !important;
}

.read-card-arrow {
  color: var(--accent, #1a5387) !important;
  display: inline-flex !important;
  align-items: center !important;
  justify-content: center !important;
  transition: transform .2s ease !important;
}

.read-card:hover .read-card-arrow {
  transform: translate(3px, -3px) !important;
}

@media (max-width: 980px) {
  .read-card-grid {
    grid-template-columns: repeat(2, minmax(0, 1fr)) !important;
    gap: 20px !important;
  }
}

@media (max-width: 600px) {
  .read-card-grid {
    grid-template-columns: 1fr !important;
    gap: 18px !important;
  }
}
</style>
<main class="wrap">
<?php if ($cat_obj):
  $bg_tint = $cat_colors[$cat_obj->slug] ?? '#ffb703';
  $sub_pieces = function_exists('awis_get_published_submissions') ? awis_get_published_submissions($cat_obj->slug) : [];
  $cat_query = new WP_Query([
      'cat'            => $cat_obj->term_id,
      'post_type'      => 'post',
      'posts_per_page' => -1,
      'post_status'    => 'publish'
  ]);
  $total_cat_pieces = count($sub_pieces) + (int)$cat_query->found_posts;
?>

  <div class="page-hero-banner has-cat-tint" style="--cat-c: <?= esc_attr($bg_tint) ?>;">
    <div class="page-hero-content">
      <a class="back" href="<?= esc_url(function_exists('awis_category_url') ? awis_category_url() : home_url('/category')) ?>" style="margin-bottom:14px">
        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M19 12H5"/><path d="M12 19l-7-7 7-7"/></svg>
        All categories
      </a>
      <span class="page-hero-pill"><span class="dot" style="background:<?= esc_attr($bg_tint) ?>"></span>Category Archive</span>
      <h1 class="page-hero-title"><?= esc_html($cat_obj->name) ?></h1>
      <p class="page-hero-lead"><?= esc_html($cat_obj->description ?: "Pieces written by our students in this category.") ?></p>
      <div class="page-hero-tags">
        <span class="page-hero-tag"><?= (int)$total_cat_pieces ?> works published</span>
        <span class="page-hero-tag">Curated Form</span>
      </div>
    </div>
    <div class="page-hero-media">
      <img class="page-hero-img" src="<?= esc_url($theme_uri) ?>/images/category-hero-banner.jpg" alt="<?= esc_attr($cat_obj->name) ?> Archive" loading="eager" onerror="this.src='<?= esc_url($theme_uri) ?>/images/poetry-library-banner.webp'">
    </div>
  </div>

  <section style="padding-top:20px">
    <?php 
    $has_posts = $cat_query->have_posts() || !empty($sub_pieces);

    if ($has_posts): 
    ?>
      <div class="read-card-grid" id="list">
        <?php
        $i = 0;
        // Render published student submissions first
        foreach ($sub_pieces as $sp) {
            $raw_cat = $sp->category;
            if (strcasecmp($raw_cat, 'Creative Writing') === 0 || stripos($raw_cat, 'art') !== false) {
                $type = 'Article';
            } elseif (stripos($raw_cat, 'poe') !== false) {
                $type = 'Poem';
            } elseif (stripos($raw_cat, 'stor') !== false) {
                $type = 'Story';
            } elseif (stripos($raw_cat, 'essa') !== false) {
                $type = 'Essay';
            } else {
                $type = 'Article';
            }
            $card_img = !empty($sp->image_path) ? $sp->image_path : (!empty($sp->image) ? $sp->image : '');
            $item = [
                'title'     => $sp->title,
                'author'    => $sp->student_name,
                'year'      => $sp->class_label ?? '',
                'school'    => $sp->institution_name ?? '',
                'grade'     => trim(($sp->class_label ?? '') . (!empty($sp->institution_name) ? ', ' . $sp->institution_name : ''), ', '),
                'type'      => $type,
                'mins'      => max(1, (int) ceil((function_exists('awis_word_count') ? awis_word_count((string)$sp->content) : str_word_count(strip_tags($sp->content))) / 200)),
                'mood'      => 'cozy',
                'excerpt'   => wp_trim_words(strip_tags($sp->content), 25),
                'permalink' => awis_article_url($sp->title, $sp->public_id, $type),
                'image'     => $card_img,
                'image_url' => $card_img,
            ];
            awis_render_post_card($item, $i++);
        }

        // Render WP posts
        while ($cat_query->have_posts()): $cat_query->the_post();
            awis_render_post_card(get_post(), $i++);
        endwhile;
        wp_reset_postdata();
        ?>
      </div>
    <?php else: ?>
      <p class="empty">No <?= esc_html(strtolower($cat_obj->name)) ?> yet. Be the first to write one.</p>
      <a class="btn" href="mycorner">Send your piece</a>
    <?php endif; ?>
  </section>

  <section>
    <h2>Try another kind</h2>
    <div class="kinds">
      <?php
      $other_cats = get_categories(['hide_empty' => false, 'exclude' => [$cat_obj->term_id]]);
      $cat_counts = function_exists('awis_get_category_published_counts') ? awis_get_category_published_counts() : [];
      $ci = 0;
      foreach ($other_cats as $oc):
          if ($oc->slug === 'uncategorized') continue;
          $norm_slug = function_exists('awis_normalize_cat_slug') ? awis_normalize_cat_slug($oc->slug) : $oc->slug;
          if (!in_array($norm_slug, ['articles', 'essays', 'poems', 'stories'], true)) continue;
          $published_count = $cat_counts[$norm_slug] ?? (int)$oc->count;
          if ($published_count <= 0) continue;
          $c_bg = $cat_colors[$oc->slug] ?? ($inks[$ci++ % count($inks)]);
          $c_link = function_exists('awis_category_url') ? awis_category_url($norm_slug) : home_url('/category/' . urlencode($norm_slug));
      ?>
      <a class="kind" style="background:<?= esc_attr($c_bg) ?>" href="<?= esc_url($c_link) ?>">
        <div><b><?= esc_html($oc->name) ?></b><p><?= esc_html($oc->description ?: "Student writing") ?></p></div>
        <span><?= (int)$published_count ?> published. Browse them</span>
      </a>
      <?php endforeach; ?>
    </div>
  </section>

<?php else: ?>

  <div class="page-hero-banner">
    <div class="page-hero-content">
      <span class="page-hero-pill"><span class="dot"></span>Ways to be a writer</span>
      <h1 class="page-hero-title">Pick your form, find your <em>voice.</em></h1>
      <p class="page-hero-lead">Every kind of student writing has a home here. Explore essays, poetry, short stories, and articles written across all grades.</p>
      <div class="page-hero-tags">
        <a class="page-hero-tag" href="<?= esc_url(function_exists('awis_category_url') ? awis_category_url('articles') : home_url('/category/articles')) ?>">Articles</a>
        <a class="page-hero-tag" href="<?= esc_url(function_exists('awis_category_url') ? awis_category_url('essays') : home_url('/category/essays')) ?>">Essays</a>
        <a class="page-hero-tag" href="<?= esc_url(function_exists('awis_category_url') ? awis_category_url('poems') : home_url('/category/poems')) ?>">Poems</a>
        <a class="page-hero-tag" href="<?= esc_url(function_exists('awis_category_url') ? awis_category_url('stories') : home_url('/category/stories')) ?>">Stories</a>
      </div>
    </div>
    <div class="page-hero-media">
      <img class="page-hero-img" src="<?= esc_url($theme_uri) ?>/images/category-hero-banner.jpg" alt="Categories of Student Writing" loading="eager" onerror="this.src='<?= esc_url($theme_uri) ?>/images/poetry-library-banner.webp'">
    </div>
  </div>

  <section style="padding-top:50px">
    <div class="kinds" style="margin-top:0">
      <?php
      $all_cats = get_categories(['hide_empty' => false]);
      $cat_counts = function_exists('awis_get_category_published_counts') ? awis_get_category_published_counts() : [];
      $ci = 0;
      $has_rendered_cat = false;

      if (!empty($all_cats)):
          foreach ($all_cats as $k):
              if ($k->slug === 'uncategorized') continue;
              $norm_slug = function_exists('awis_normalize_cat_slug') ? awis_normalize_cat_slug($k->slug) : $k->slug;
              if (!in_array($norm_slug, ['articles', 'essays', 'poems', 'stories'], true)) continue;
              $published_count = $cat_counts[$norm_slug] ?? (int)$k->count;
              if ($published_count <= 0) continue;
              $has_rendered_cat = true;
              $c_bg = $cat_colors[$k->slug] ?? ($inks[$ci++ % count($inks)]);
              $c_link = function_exists('awis_category_url') ? awis_category_url($norm_slug) : home_url('/category/' . urlencode($norm_slug));
              ?>
              <a class="kind" style="background:<?= esc_attr($c_bg) ?>" href="<?= esc_url($c_link) ?>">
                <div><b><?= esc_html($k->name) ?></b><p><?= esc_html($k->description ?: "Pieces by our students.") ?></p></div>
                <span><?= (int)$published_count ?> published. Browse them</span>
              </a>
              <?php
          endforeach;
      endif;

      if (!$has_rendered_cat):
          echo '<p class="empty" style="grid-column: 1 / -1; color: var(--mute); padding: 10px 0;">No student writings published yet in any category.</p>';
      endif;
      ?>
    </div>
  </section>

  <section>
    <div class="box">
      <h3>Have something that fits none of these?</h3>
      <p>Tell the editors. Songs, scripts and comics have found a home here before.</p>
      <a class="btn" href="mycorner">Send your piece</a>
    </div>
  </section>

<?php endif; ?>
</main>
<?php get_footer(); ?>
