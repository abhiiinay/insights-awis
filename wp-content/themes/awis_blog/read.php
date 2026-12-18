<?php
/**
 * Template Name: Read Archive
 */
if (!defined('ABSPATH')) {
    require_once dirname(__DIR__, 3) . '/wp-load.php';
}

$pageTitle = "Read";
$active    = "read";
$theme_uri = function_exists('get_template_directory_uri') ? get_template_directory_uri() : '';
require_once __DIR__ . '/includes/config.php';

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
  <div class="page-hero-banner">
    <div class="page-hero-content">
      <span class="page-hero-pill"><span class="dot"></span>The Student Archive</span>
      <h1 class="page-hero-title">All published <em>pieces.</em></h1>
      <p class="page-hero-lead">Every essay, poem, short story and article written by our students across campuses. Search by title, author or keyword, or filter by reading mood.</p>
      <div class="page-hero-tags">
        <span class="page-hero-tag"><?= function_exists('awis_get_total_published_count') ? awis_get_total_published_count() : (isset($articles) ? count($articles) : 5) ?>+ Works Published</span>
        <span class="page-hero-tag">All Grades</span>
        <span class="page-hero-tag">Curated Student Voices</span>
      </div>
    </div>
    <div class="page-hero-media">
      <img class="page-hero-img" src="<?= esc_url($theme_uri) ?>/images/read-hero-banner.jpg" alt="Student Archive Library" loading="eager" onerror="this.src='<?= esc_url($theme_uri) ?>/images/poetry-library-banner.webp'">
    </div>
  </div>

  <div class="tools">
    <input class="search" id="q" type="search" placeholder="Search titles, authors, keywords..." aria-label="Search the writing" value="<?= esc_attr($_GET['q'] ?? $_GET['s'] ?? '') ?>">
    <!-- <div class="moods" role="group" aria-label="Filter by mood">
      <?php foreach ($moods as $k => $label): ?>
        <button class="chip" type="button" data-mood="<?= esc_attr($k) ?>" aria-pressed="<?= $k === 'all' ? 'true' : 'false' ?>"><?= esc_html($label) ?></button>
      <?php endforeach; ?>
    </div> -->
  </div>
    <!-- <p class="count" id="count" aria-live="polite"></p> -->

  <div class="read-card-grid" id="list">
    <?php
    $search_query = sanitize_text_field($_GET['q'] ?? $_GET['s'] ?? '');

    // 1. Fetch published submissions from awis_submissions
    global $wpdb;
    $table_subs = $wpdb->prefix . 'awis_submissions';
    $sub_pieces = [];
    if ($wpdb->get_var("SHOW TABLES LIKE '{$table_subs}'") === $table_subs) {
        $where_subs = ["status = 'Published'"];
        $params_subs = [];
        if ($search_query !== '') {
            $like = '%' . $wpdb->esc_like($search_query) . '%';
            $where_subs[] = "(title LIKE %s OR student_name LIKE %s OR content LIKE %s)";
            $params_subs[] = $like;
            $params_subs[] = $like;
            $params_subs[] = $like;
        }
        $where_sub_sql = implode(' AND ', $where_subs);
        $sql_subs = "SELECT * FROM {$table_subs} WHERE {$where_sub_sql} ORDER BY COALESCE(published_at, created_at) DESC";
        $sub_pieces = !empty($params_subs) ? $wpdb->get_results($wpdb->prepare($sql_subs, $params_subs)) : $wpdb->get_results($sql_subs);
    }

    $query_args = [
        'post_type'      => 'post',
        'posts_per_page' => -1,
        'post_status'    => 'publish',
        'orderby'        => 'date',
        'order'          => 'DESC'
    ];
    if ($search_query !== '') {
        $query_args['s'] = $search_query;
    }

    $all_pieces = new WP_Query($query_args);
    $has_any = $all_pieces->have_posts() || !empty($sub_pieces);

    if ($has_any):
        $i = 0;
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

        while ($all_pieces->have_posts()): $all_pieces->the_post();
            awis_render_post_card(get_post(), $i++);
        endwhile;
        wp_reset_postdata();
    ?>
        <p class="empty" id="read-empty-msg" style="grid-column:1/-1;color:var(--mute);padding:40px 0;display:none;">No matching student writings found.</p>
    <?php else: ?>
        <p class="empty" id="read-empty-msg" style="grid-column:1/-1;color:var(--mute);padding:40px 0;">No student writings published yet.</p>
    <?php endif; ?>
  </div>

  <section>
    <div class="box">
      <h3>Not finding your favourite?</h3>
      <p>Browse by kind of writing instead, or send us a piece to add to the list.</p>
      <a class="btn" href="category">Browse categories</a>
    </div>
  </section>
</main>
<?php
$scripts = ['assets/mood.js'];
get_footer();
?>
