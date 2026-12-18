<?php
/**
 * The main template file / Home Page
 *
 * Layout: hero → genre band → featured (+ authors) → more to read → poem of the week
 *         → pick your form → how to get published → writing prompt
 *         → about + numbers → student voices (only if $voices has real quotes) → FAQ
 *         → final invitation
 *
 * Section numbers (01, 02 …) are counted automatically, so hiding a section
 * never leaves a gap.
 *
 * Styles live in assets/home.css and are scoped to <main class="hm">,
 * so they never touch the other pages that share the global stylesheet.
 */
if (!defined('ABSPATH')) {
    require_once dirname(__DIR__, 3) . '/wp-load.php';
}

$pageTitle = "Student writing from Markaz";
$active    = "home";
require_once __DIR__ . '/includes/config.php';

$themeDir = __DIR__;
$themeUri = get_template_directory_uri();

/* ------------------------------------------------------------------
 * Helpers
 * ------------------------------------------------------------------ */

// Use a photo from /images when it exists, otherwise a placeholder photo.
$hm_img = function (array $files, string $seed, int $w, int $h) use ($themeDir, $themeUri) {
    foreach ($files as $f) {
        if (is_file($themeDir . '/images/' . $f)) {
            return $themeUri . '/images/' . $f;
        }
    }
    return function_exists('pic') ? pic($seed, $w, $h) : "https://picsum.photos/seed/{$seed}/{$w}/{$h}";
};

// Normalise a piece type into [filter-key, label].
$hm_type = function ($type) {
    $t = strtolower(trim((string) $type));
    if ($t === 'creative writing' || strpos($t, 'article') === 0) return ['article', 'Article'];
    if (strpos($t, 'poem') === 0 || strpos($t, 'poetry') === 0)  return ['poem', 'Poem'];
    if (strpos($t, 'stor') !== false)                             return ['story', 'Story'];
    if (strpos($t, 'essay') === 0)                                return ['essay', 'Essay'];
    return [$t !== '' ? sanitize_title($t) : 'other', $type ?: 'Writing'];
};

$hm_url = function (array $p) {
    if (!empty($p['url'])) return $p['url'];
    return function_exists('awis_article_url') ? awis_article_url($p['title'] ?? '', $p['public_id'] ?? '', $p['type'] ?? ($p['category'] ?? '')) : '#';
};

$hm_grade = function (array $p) {
    return trim(($p['grade'] ?? '') . (!empty($p['institution']) ? ', ' . $p['institution'] : ''), ', ');
};

$hm_initials = function ($name) {
    $out = '';
    foreach (array_slice(preg_split('/\s+/', trim((string) $name)), 0, 2) as $part) {
        if ($part === '') continue;
        $out .= function_exists('mb_substr') ? mb_strtoupper(mb_substr($part, 0, 1)) : strtoupper(substr($part, 0, 1));
    }
    return $out !== '' ? $out : '•';
};

$hm_arrow = '<svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M5 12h14"/><path d="M13 6l6 6-6 6"/></svg>';
$hm_check = '<svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M20 6L9 17l-5-5"/></svg>';

/* ------------------------------------------------------------------
 * Photos — drop files with these names into /images to use your own
 * ------------------------------------------------------------------ */
$heroImg   = $hm_img(['home.webp', 'hero_banner.webp', 'hero.jpg'], 'student-writing-hero', 1000, 1250);
$about1    = $hm_img(['about.webp', 'about-1.webp'], 'school-about-one', 900, 1100);
$about2    = $hm_img(['about-2.webp', 'about-2.webp'], 'school-about-two', 600, 600);
$potwImg   = $hm_img(['poem-week.jpg', 'poem-week.webp'], 'poem-week', 800, 1000);
$promptImg = $hm_img(['prompt.jpg', 'prompt.webp'], 'writing-prompt', 700, 700);

/* ------------------------------------------------------------------
 * Data
 * ------------------------------------------------------------------ */
$pieces          = function_exists('awis_get_recent_published_pieces') ? (array) awis_get_recent_published_pieces(30) : [];
$featured_pieces = function_exists('awis_get_featured_pieces') ? (array) awis_get_featured_pieces(3) : [];

if (!empty($featured_pieces)) {
    $feat = $featured_pieces[0] ?? null;
    $side = array_slice($featured_pieces, 1, 2);
} else {
    $feat = $pieces[0] ?? null;
    $side = array_slice($pieces, 1, 2);
}
// "More to read" skips the pieces already shown in the hero and Featured.
$hm_key = function ($p) {
    return !empty($p['public_id']) ? 'id:' . $p['public_id'] : 't:' . ($p['title'] ?? '');
};
$hm_shown = [];
foreach (array_merge($feat ? [$feat] : [], $side) as $sp) {
    $hm_shown[] = $hm_key($sp);
}
$list = array_values(array_filter($pieces, function ($p) use ($hm_key, $hm_shown) {
    return !in_array($hm_key($p), $hm_shown, true);
}));
$list = array_slice($list, 0, 15);

$post_count = function_exists('awis_get_total_published_count')
    ? awis_get_total_published_count()
    : (wp_count_posts()->publish ?? (isset($articles) ? count($articles) : 0));

// Real numbers for the "About" strip: writers and institutions with published work.
$hm_writers = 0;
$hm_insts   = 0;
global $wpdb;
$hm_table = $wpdb->prefix . 'awis_submissions';
if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $hm_table)) === $hm_table) {
    $hm_row = $wpdb->get_row("SELECT COUNT(DISTINCT student_reg) AS w, COUNT(DISTINCT institution_code) AS i FROM {$hm_table} WHERE status = 'Published'");
    if ($hm_row) {
        $hm_writers = (int) $hm_row->w;
        $hm_insts   = (int) $hm_row->i;
    }
}

// Section numbers: 01, 02, … in the order they appear.
$hm_no = 0;
$hm_num = function () use (&$hm_no) {
    return sprintf('%02d', ++$hm_no);
};

// This week's writing prompt. Change the text every week,
// or set 'show' => false to hide the whole section.
$prompt = [
    'show' => true,
    'text' => 'Write about a door you were never allowed to open.',
    'tags' => ['Any form', 'Under 500 words'],
    'due'  => function_exists('date_i18n') ? date_i18n('M j', strtotime('next friday')) : date('M j', strtotime('next friday')),
    'week' => date('W'),
];

/* ------------------------------------------------------------------
 * Styles (fonts + home.css)
 * ------------------------------------------------------------------ */
$hm_css     = '/assets/home.css';
$hm_css_ver = is_file($themeDir . $hm_css) ? filemtime($themeDir . $hm_css) : null;
$hm_fonts   = 'https://fonts.googleapis.com/css2?family=Inter+Tight:wght@500;600;700;800&family=Inter:wght@400;500;600;700&family=Noto+Sans+Malayalam:wght@400;500;600;700;800&display=swap';

add_action('wp_enqueue_scripts', function () use ($themeUri, $hm_css, $hm_css_ver, $hm_fonts) {
    wp_enqueue_style('hm-fonts', $hm_fonts, [], null);
    wp_enqueue_style('hm-home', $themeUri . $hm_css, ['hm-fonts'], $hm_css_ver);
});

get_header();

// Fallback for headers that don't call wp_head().
if (!wp_style_is('hm-home', 'done')) {
    echo '<link rel="preconnect" href="https://fonts.googleapis.com">' . "\n";
    echo '<link rel="stylesheet" href="' . esc_url($hm_fonts) . '">' . "\n";
    echo '<link rel="stylesheet" href="' . esc_url($themeUri . $hm_css . ($hm_css_ver ? '?v=' . $hm_css_ver : '')) . '">' . "\n";
}
?>

<main class="hm" id="top">

  <style>
    .hm-title-mobile {
      display: none !important;
    }

    /* Desktop vs Mobile Toggle */
    @media (min-width: 769px) {
      .hm-desktop-only {
        display: block !important;
      }
      .hm-mobile-only {
        display: none !important;
      }
    }

    /* ---- Mobile View: Show Hero, Pick your form, All writings, and Invitation ---- */
    @media (max-width: 768px) {
      .hm {
        display: flex !important;
        flex-direction: column !important;
      }
      .hm > .hm-hero {
        order: 1 !important;
      }
      .hm > #kinds {
        order: 2 !important;
      }
      .hm > #latest {
        order: 3 !important;
      }
      .hm > #invite {
        order: 4 !important;
        display: block !important;
        padding: 44px 0 56px 0 !important;
      }

      /* Hide all other sections in mobile view */
      .hm > *:not(.hm-hero):not(#kinds):not(#latest):not(#invite) {
        display: none !important;
      }

      #invite .hm-invite {
        gap: 16px !important;
        text-align: center !important;
        padding: 0 16px !important;
      }
      #invite h2 {
        font-size: clamp(28px, 7.5vw, 38px) !important;
        line-height: 1.15 !important;
        letter-spacing: -0.03em !important;
        margin: 0 !important;
      }
      #invite p {
        font-size: 15.5px !important;
        line-height: 1.55 !important;
        color: #64748b !important;
        margin: 0 0 10px 0 !important;
      }
      #invite .hm-btns {
        flex-direction: column !important;
        width: 100% !important;
        max-width: 320px !important;
        margin: 0 auto !important;
        gap: 12px !important;
      }
      #invite .hm-btns .hm-btn {
        width: 100% !important;
        justify-content: center !important;
        text-align: center !important;
        box-sizing: border-box !important;
      }

      .hm-title-desktop {
        display: none !important;
      }
      .hm-title-mobile {
        display: inline !important;
      }

      /* Category cards 2-column grid on mobile */
      .hm-kinds {
        grid-template-columns: repeat(2, minmax(0, 1fr)) !important;
        gap: 12px !important;
      }
      .hm .hm-kind {
        min-height: 120px !important;
        padding: 18px 16px !important;
        border-radius: 18px !important;
        gap: 8px !important;
        transform: none !important;
      }
      .hm-kind b {
        font-size: clamp(20px, 5.2vw, 26px) !important;
        letter-spacing: -0.03em;
      }
      .hm-kind p {
        display: none !important;
      }
      .hm-kind span {
        font-size: 11.5px !important;
      }

      /* ---- Writings in Mobile as Cards ---- */
      .hm-tabs {
        display: flex !important;
        flex-wrap: nowrap !important;
        overflow-x: auto !important;
        -webkit-overflow-scrolling: touch !important;
        scrollbar-width: none !important;
        gap: 8px !important;
        padding-bottom: 4px !important;
        margin-top: 14px !important;
      }
      .hm-tabs::-webkit-scrollbar {
        display: none !important;
      }
      .hm-tab {
        flex-shrink: 0 !important;
        white-space: nowrap !important;
      }

      .hm-desktop-only {
        display: none !important;
      }
      .hm-mobile-only {
        display: grid !important;
        grid-template-columns: 1fr !important;
        gap: 18px !important;
        margin: 18px 0 28px !important;
      }

      /* Mobile Card matching user reference */
      .read-card {
        position: relative !important;
        display: flex !important;
        flex-direction: column !important;
        background: #ffffff !important;
        border: 1px solid #eef0f3 !important;
        border-radius: 20px !important;
        overflow: hidden !important;
        text-decoration: none !important;
        color: inherit !important;
        box-shadow: 0 4px 16px rgba(11, 11, 12, 0.04) !important;
        box-sizing: border-box !important;
        transition: transform .2s ease, box-shadow .2s ease !important;
      }
      .read-card[hidden] {
        display: none !important;
      }
      .read-card:active {
        transform: scale(0.985) !important;
      }
      .read-card-media {
        position: relative !important;
        width: 100% !important;
        height: 205px !important;
        min-height: 205px !important;
        max-height: 205px !important;
        background: #f4f4f5 !important;
        overflow: hidden !important;
      }
      .read-card-media img {
        width: 100% !important;
        height: 100% !important;
        object-fit: cover !important;
        display: block !important;
      }
      .read-card-badge {
        position: absolute !important;
        top: 14px !important;
        left: 14px !important;
        z-index: 2 !important;
        background: #ffffff !important;
        color: #0b0b0c !important;
        border: 1px solid rgba(0, 0, 0, 0.06) !important;
        border-radius: 999px !important;
        padding: 5px 14px !important;
        font: 700 11px/1.2 var(--sans, 'Inter', sans-serif) !important;
        letter-spacing: .08em !important;
        text-transform: uppercase !important;
        box-shadow: 0 2px 8px rgba(0, 0, 0, 0.06) !important;
      }
      .read-card-body {
        padding: 20px 20px 16px 20px !important;
        display: flex !important;
        flex-direction: column !important;
        flex: 1 !important;
        box-sizing: border-box !important;
      }
      .read-card-title {
        font: 700 1.25rem/1.32 var(--display, 'Inter Tight', 'Noto Sans Malayalam', sans-serif) !important;
        letter-spacing: -.02em !important;
        color: #0b0b0c !important;
        margin: 0 0 8px 0 !important;
        display: -webkit-box !important;
        -webkit-line-clamp: 2 !important;
        -webkit-box-orient: vertical !important;
        overflow: hidden !important;
        word-break: break-word !important;
      }
      .read-card-excerpt {
        font: 400 0.88rem/1.45 var(--sans, 'Inter', sans-serif) !important;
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
        gap: 10px !important;
      }
      .read-card-author-icon {
        flex-shrink: 0 !important;
        width: 30px !important;
        height: 30px !important;
        border-radius: 50% !important;
        background: #f1f5f9 !important;
        border: 1px solid #e2e8f0 !important;
        color: #64748b !important;
        display: flex !important;
        align-items: center !important;
        justify-content: center !important;
        margin-top: 1px !important;
      }
      .read-card-author-icon svg {
        width: 15px !important;
        height: 15px !important;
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
        font-weight: 600 !important;
        font-size: 0.92rem !important;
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
        font-weight: 500 !important;
        font-size: 0.78rem !important;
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
        border-top: 1px solid #f1f5f9 !important;
        display: flex !important;
        justify-content: space-between !important;
        align-items: center !important;
      }
      .read-card-mins {
        font: 500 0.86rem var(--sans, 'Inter', sans-serif) !important;
        color: #64748b !important;
      }
      .read-card-arrow {
        color: #1a5387 !important;
        display: inline-flex !important;
        align-items: center !important;
        justify-content: center !important;
      }
    }
  </style>

  <!-- 1. HERO -->
  <section class="hm-hero" aria-labelledby="hm-hero-title">
    <div class="hm-wrap">
      <div class="hm-hero-text">
        <span class="hm-pill"><span class="hm-dot"></span>Now accepting pieces for the next issue</span>
        <h1 id="hm-hero-title">Where student writers get <em>published.</em></h1>
        <p class="hm-sub">Essays, poems, short stories and articles by the students of <?= esc_html($schoolName) ?> — read closely, edited with care and published for readers everywhere.</p>
        <div class="hm-btns">
          <a class="hm-btn" href="mycorner">Send your piece <?= $hm_arrow ?></a>
          <a class="hm-btn hm-btn--line" href="read">Start reading</a>
        </div>
        <ul class="hm-checks">
          <li><?= $hm_check ?>Every Markaz student can write</li>
          <li><?= $hm_check ?>Reviewed by your institution</li>
          <li><?= $hm_check ?>Your name on every piece</li>
        </ul>
      </div>

      <div class="hm-hero-media">
        <img class="hm-hero-photo" src="<?= esc_url($heroImg) ?>" alt="<?= esc_attr($siteName) ?>" loading="eager" fetchpriority="high" onerror="this.removeAttribute('src')">
        <span class="hm-sticker" aria-hidden="true">Written by<br>students</span>
        <?php if ($feat): [, $fLabel] = $hm_type($feat['type'] ?? ''); ?>
        <a class="hm-latest" href="<?= esc_url($hm_url($feat)) ?>">
          <small>Editors’ pick · <?= esc_html($fLabel) ?></small>
          <b><?= esc_html($feat['title'] ?? '') ?></b>
          <span>By <?= esc_html($feat['author'] ?? '') ?><?= !empty($feat['mins']) ? ' · ' . (int) $feat['mins'] . ' min read' : '' ?></span>
        </a>
        <?php endif; ?>
      </div>
    </div>
  </section>

  <!-- Genre band -->
  <div class="hm-band" aria-hidden="true">
    <div class="hm-wrap">
      <span>Essays</span><i>/</i><span>Poems</span><i>/</i><span>Stories</span><i>/</i><span>Articles</span>
    </div>
  </div>

  <!-- FEATURED WRITING -->
  <section class="hm-sec hm-sec--alt" id="read" aria-labelledby="hm-feat-title">
    <div class="hm-wrap">
      <div class="hm-head">
        <div>
          <span class="hm-eyebrow">Featured</span>
          <h2 class="hm-h2" id="hm-feat-title">Featured writing</h2>
          <p class="hm-lead">Hand-picked by our editors.</p>
        </div>
        <a class="hm-link" href="read">All pieces <?= $hm_arrow ?></a>
      </div>

      <?php if ($feat): 
        [$fKey, $fLabel] = $hm_type($feat['type'] ?? ''); 
        $feat_raw_img = !empty($feat['image_url']) ? $feat['image_url'] : (!empty($feat['image']) ? $feat['image'] : '');
        $feat_img = !empty($feat_raw_img) ? (function_exists('awis_get_submission_image_url') ? awis_get_submission_image_url($feat_raw_img) : $feat_raw_img) : '';
        if (empty($feat_img)) {
            $feat_img = function_exists('pic') ? pic($feat['public_id'] ?? 'featured', 1200, 720) : $heroImg;
        }
        $f_type_str   = strtolower(trim((string)($feat['type'] ?? '')));
        $feat_is_song = ($fKey === 'song') || (strpos($f_type_str, 'song') !== false) || (strpos($f_type_str, 'lyric') !== false);
        $feat_is_poem = ($fKey === 'poem') || (strpos($f_type_str, 'poe') !== false);
        $feat_is_verse = $feat_is_song || $feat_is_poem;
        $side_count    = !empty($side) ? count($side) : 0;
        $feat_cls      = 'hm-feat';
        if ($side_count === 0) {
            $feat_cls .= ' hm-feat--single';
        } elseif ($side_count === 1) {
            $feat_cls .= ' hm-feat--two';
        }

        $hero_initials = function_exists('awis_get_initials') ? awis_get_initials($feat['author'] ?? '') : 'AW';
        $hero_meta_parts = [];
        $hero_grade = !empty($feat['grade']) ? $feat['grade'] : ($hm_grade($feat) !== '' ? $hm_grade($feat) : '');
        if (!empty($hero_grade)) {
            $hero_meta_parts[] = $hero_grade;
        }
        if (!empty($feat['institution'])) {
            $hero_meta_parts[] = $feat['institution'];
        }
        if (!empty($feat['mins'])) {
            $hero_meta_parts[] = (int) $feat['mins'] . ' min read';
        }
        $hero_meta_str = implode(' · ', $hero_meta_parts);

        $f_raw = !empty($feat['content']) ? $feat['content'] : ($feat['excerpt'] ?? '');
        $f_text = trim(preg_replace('/\s+/', ' ', strip_tags($f_raw)));
        $f_excerpt = wp_trim_words($f_text, 28, '...');
      ?>
      <div class="<?= esc_attr($feat_cls) ?>">
        <!-- Left Hero Card (Full-Bleed Image with Dark Gradient & Glass Pill) -->
        <a class="hm-card-hero<?= $feat_is_song ? ' hm-card-hero--song' : ($feat_is_poem ? ' hm-card-hero--poem' : '') ?>" href="<?= esc_url($hm_url($feat)) ?>">
          <div class="hm-card-hero-media">
            <img src="<?= esc_url($feat_img) ?>" alt="<?= esc_attr($feat['title'] ?? '') ?>" loading="lazy" onerror="this.removeAttribute('src')">
            <div class="hm-card-hero-overlay"></div>
          </div>
          
          <div class="hm-card-hero-top">
            <span class="hm-chip-glass">Editor’s pick · <?= esc_html($fLabel) ?></span>
            <span class="hm-hero-arrow-btn" aria-hidden="true">
              <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">
                <line x1="7" y1="17" x2="17" y2="7"></line>
                <polyline points="7 7 17 7 17 17"></polyline>
              </svg>
            </span>
          </div>

          <div class="hm-card-hero-content">
            <h3 class="hm-hero-title" style="color:#ffffff !important;"><?= esc_html($feat['title'] ?? '') ?></h3>
            <?php if ($feat_is_verse): ?>
              <?php
                $v_fmt = function_exists('awis_format_verse') ? awis_format_verse($f_raw, 3) : $f_raw;
              ?>
              <?php if (!empty($v_fmt)): ?>
                <div class="hm-hero-verse<?= $feat_is_song ? ' hm-hero-verse--song' : '' ?>"><?= esc_html($v_fmt) ?></div>
              <?php endif; ?>
            <?php else: ?>
              <?php if (!empty($f_excerpt)): ?>
                <p class="hm-hero-excerpt"><?= esc_html($f_excerpt) ?></p>
              <?php endif; ?>
            <?php endif; ?>
            <div class="hm-hero-author-row">
              <span class="hm-avatar-circle"><?= esc_html($hero_initials) ?></span>
              <b class="hm-hero-author-name"><?= esc_html($feat['author'] ?? '') ?></b>
              <?php if (!empty($hero_meta_str)): ?>
                <span class="hm-hero-author-meta"><?= esc_html($hero_meta_str) ?></span>
              <?php endif; ?>
            </div>
          </div>
        </a>

        <?php if (!empty($side)): ?>
        <!-- Right Side Cards (Horizontal Cards Stacked) -->
        <div class="hm-side">
          <?php foreach ($side as $p): 
            [$pKey, $pLabel] = $hm_type($p['type'] ?? ''); 
            $p_raw_img = !empty($p['image_url']) ? $p['image_url'] : (!empty($p['image']) ? $p['image'] : '');
            $p_img = !empty($p_raw_img) ? (function_exists('awis_get_submission_image_url') ? awis_get_submission_image_url($p_raw_img) : $p_raw_img) : '';
            if (empty($p_img)) {
                $p_img = function_exists('pic') ? pic($p['public_id'] ?? ('side-' . ($p['id'] ?? '')), 800, 480) : $about2;
            }
            $p_type_str  = strtolower(trim((string)($p['type'] ?? '')));
            $p_is_song   = ($pKey === 'song') || (strpos($p_type_str, 'song') !== false) || (strpos($p_type_str, 'lyric') !== false);
            $p_is_poem   = ($pKey === 'poem') || (strpos($p_type_str, 'poe') !== false);
            $p_is_verse  = $p_is_song || $p_is_poem;

            $side_initials = function_exists('awis_get_initials') ? awis_get_initials($p['author'] ?? '') : 'AW';

            $p_raw = !empty($p['content']) ? $p['content'] : ($p['excerpt'] ?? '');
                        if ($p_is_verse) {
                $p_snippet = function_exists('awis_format_verse') ? awis_format_verse($p_raw, 4) : $p_raw;
            } else {
                $p_text = trim(preg_replace('/\s+/', ' ', strip_tags($p_raw)));
                $p_snippet = wp_trim_words($p_text, 45, '...');
            }
          ?>
          <a class="hm-card-side-h<?= $p_is_song ? ' hm-card-side-h--song' : ($p_is_poem ? ' hm-card-side-h--poem' : '') ?>" href="<?= esc_url($hm_url($p)) ?>">
            <div class="hm-side-h-media">
              <img src="<?= esc_url($p_img) ?>" alt="<?= esc_attr($p['title'] ?? '') ?>" loading="lazy" onerror="this.removeAttribute('src')">
            </div>
            <div class="hm-side-h-body">
              <div class="hm-side-h-top">
                <span class="hm-side-h-cat"><?= esc_html(strtoupper($pLabel)) ?></span>
                <h3 class="hm-side-h-title"><?= esc_html($p['title'] ?? '') ?></h3>
                <?php if ($p_is_verse): ?>
                  <?php if (!empty($p_snippet)): ?>
                    <div class="hm-side-h-verse"><?= esc_html($p_snippet) ?></div>
                  <?php endif; ?>
                <?php else: ?>
                  <?php if (!empty($p_snippet)): ?>
                    <p class="hm-side-h-excerpt"><?= esc_html($p_snippet) ?></p>
                  <?php endif; ?>
                <?php endif; ?>
              </div>
              <div class="hm-side-h-meta">
                <span class="hm-avatar-circle hm-avatar-circle--sm"><?= esc_html($side_initials) ?></span>
                <b class="hm-side-h-author"><?= esc_html($p['author'] ?? '') ?></b>
                <?php if (!empty($p['mins'])): ?>
                  <span class="hm-side-h-time">· <?= (int) $p['mins'] ?> min read</span>
                <?php endif; ?>
              </div>
            </div>
          </a>
          <?php endforeach; ?>
        </div>
        <?php endif; ?>
      </div>

      <?php
      $authors_enabled = function_exists('awis_is_featured_authors_enabled') ? awis_is_featured_authors_enabled() : true;
      $featured_authors = ($authors_enabled && function_exists('awis_get_featured_authors')) ? (array) awis_get_featured_authors(12) : [];
      if ($authors_enabled && !empty($featured_authors)):
      ?>
      <!-- Author Cards Slider (Below Featured Writing Cards) -->
      <div class="hm-author-slider-section">
        <div class="hm-author-slider-header">
          <div class="hm-author-slider-heading">
            <span class="hm-author-slider-tag"><?php esc_html_e('Featured Authors', 'awis-theme'); ?></span>
            <h3 class="hm-author-slider-title"><?php esc_html_e('Student writers behind the stories', 'awis-theme'); ?></h3>
          </div>
          <div class="hm-author-slider-nav">
            <button type="button" class="hm-author-nav-btn hm-author-prev" aria-label="<?php esc_attr_e('Previous authors', 'awis-theme'); ?>">
              <svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M15 18l-6-6 6-6"/></svg>
            </button>
            <button type="button" class="hm-author-nav-btn hm-author-next" aria-label="<?php esc_attr_e('Next authors', 'awis-theme'); ?>">
              <svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M9 18l6-6-6-6"/></svg>
            </button>
          </div>
        </div>

        <div class="hm-author-track" id="hmAuthorTrack" role="region" aria-label="<?php esc_attr_e('Student authors carousel', 'awis-theme'); ?>" tabindex="0">
          <?php foreach ($featured_authors as $fa): 
            $pubs = (int) $fa['total_publications'];
            $pubs_text = $pubs === 1 ? '1 publication' : $pubs . ' publications';
          ?>
            <a class="hm-author-card" href="<?= esc_url($fa['url']) ?>">
              <div class="hm-author-card-content">
                <div class="hm-author-top-row">
                  <span class="hm-author-pubs-pill">
                    <svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 20h9"/><path d="M16.5 3.5a2.121 2.121 0 0 1 3 3L7 19l-4 1 1-4L16.5 3.5z"/></svg>
                    <span><?= esc_html($pubs_text) ?></span>
                  </span>
                  <span class="hm-author-arrow-icon" aria-hidden="true"><?= $hm_arrow ?></span>
                </div>
                <div class="hm-author-name-row">
                  <span class="hm-avatar-circle hm-avatar-circle--author" aria-hidden="true"><?= esc_html(function_exists('awis_get_initials') ? awis_get_initials($fa['name'] ?? '') : $hm_initials($fa['name'] ?? '')) ?></span>
                  <h4 class="hm-author-name"><?= esc_html($fa['name']) ?></h4>
                </div>
                <div class="hm-author-meta-box">
                  <?php if (!empty($fa['class'])): ?>
                    <span class="hm-author-class"><?= esc_html($fa['class']) ?></span>
                  <?php endif; ?>
                  <?php if (!empty($fa['institution'])): ?>
                    <span class="hm-author-inst"><?= esc_html($fa['institution']) ?></span>
                  <?php endif; ?>
                </div>
              </div>
            </a>
          <?php endforeach; ?>
        </div>
      </div>
      <?php endif; ?>
      <?php else: ?>
        <p class="hm-empty">No student writings published yet. The first one could be yours.</p>
      <?php endif; ?>
    </div>
  </section>

  <!-- MORE TO READ / ALL WRITINGS (recently published) -->
  <?php 
  $writings_list = !empty($pieces) ? $pieces : (!empty($list) ? $list : []);
  $writings_list = array_slice($writings_list, 0, 15);
  if (!empty($writings_list)): 
  ?>
  <section class="hm-sec" id="latest" aria-labelledby="hm-more-title">
    <div class="hm-wrap">
      <div class="hm-head">
        <div>
          <span class="hm-eyebrow">
            <span class="hm-title-desktop">Recently published</span>
            <span class="hm-title-mobile">Recent Writings</span>
          </span>
          <h2 class="hm-h2" id="hm-more-title">
            <span class="hm-title-desktop">More to read</span>
            <span class="hm-title-mobile">All writings</span>
          </h2>
        </div>
        <?php if (!empty($writings_list)): ?>
        <div class="hm-tabs" role="group" aria-label="Filter by form">
          <button type="button" class="hm-tab" data-type="all" aria-pressed="true">All</button>
          <button type="button" class="hm-tab" data-type="essay" aria-pressed="false">Essays</button>
          <button type="button" class="hm-tab" data-type="poem" aria-pressed="false">Poems</button>
          <button type="button" class="hm-tab" data-type="story" aria-pressed="false">Stories</button>
          <button type="button" class="hm-tab" data-type="article" aria-pressed="false">Articles</button>
        </div>
        <?php endif; ?>
      </div>

      <!-- Desktop Rows List -->
      <div class="hm-list hm-desktop-only">
        <?php if (!empty($writings_list)):
          $i = 0;
          foreach ($writings_list as $p):
            $i++;
            [$pKey, $pLabel] = $hm_type($p['type'] ?? '');
            $date = trim(($p['date_month'] ?? '') . ' ' . ($p['date_day'] ?? ''));
        ?>
          <a class="hm-row" data-type="<?= esc_attr($pKey) ?>" href="<?= esc_url($hm_url($p)) ?>">
            <span class="n"><?= sprintf('%02d', $i) ?></span>
            <span class="t"><?= esc_html($pLabel) ?></span>
            <span class="main">
              <b><?= esc_html($p['title'] ?? '') ?></b>
              <span>by <?= esc_html($p['author'] ?? '') ?><?= $hm_grade($p) !== '' ? ', ' . esc_html($hm_grade($p)) : '' ?></span>
            </span>
            <span class="d"><?= esc_html($date) ?></span>
            <span class="m"><?= !empty($p['mins']) ? (int) $p['mins'] . ' min' : '' ?></span>
            <svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M7 17L17 7"/><path d="M8 7h9v9"/></svg>
          </a>
        <?php endforeach; ?>
          <p class="hm-empty" id="hm-empty-desktop" hidden>Nothing in this form yet — why not write the first one?</p>
        <?php else: ?>
          <p class="hm-empty">No student writings published yet.</p>
        <?php endif; ?>
      </div>

      <!-- Mobile Cards Grid -->
      <div class="read-card-grid hm-mobile-only">
        <?php if (!empty($writings_list)):
          foreach ($writings_list as $p):
            if (empty($p['school']) && !empty($p['institution'])) $p['school'] = $p['institution'];
            if (empty($p['year']) && !empty($p['grade'])) $p['year'] = $p['grade'];
            if (function_exists('awis_render_post_card')) {
                awis_render_post_card($p);
            }
          endforeach;
        ?>
          <p class="hm-empty" id="hm-empty-mobile" hidden style="grid-column: 1 / -1; text-align: center; padding: 24px 10px; color: #64748b;">Nothing in this form yet — why not write the first one?</p>
        <?php else: ?>
          <p class="hm-empty" style="grid-column: 1 / -1; text-align: center; padding: 24px 10px; color: #64748b;">No student writings published yet.</p>
        <?php endif; ?>
      </div>

      <?php if ($post_count > 15 || count($pieces) > 15 || count($writings_list) >= 15): ?>
      <div class="hm-center"><a class="hm-btn hm-btn--line" href="read"><span class="hm-title-desktop">See all pieces</span><span class="hm-title-mobile">View all writings <?= $hm_arrow ?></span></a></div>
      <?php endif; ?>
    </div>
  </section>
  <?php endif; ?>

  <?php
  // POEM OF THE WEEK — uses admin selected featured poem with automatic fallback
  $potw = function_exists('awis_get_featured_poem') ? awis_get_featured_poem() : null;
  if (!$potw && function_exists('awis_get_published_submissions')) {
      $published_poems = (array) awis_get_published_submissions('poems', 1);
      $potw = $published_poems[0] ?? null;
  }
  if (!empty($potw)):
      $potw_img = !empty($potw->image_path) ? (function_exists('awis_get_submission_image_url') ? awis_get_submission_image_url($potw->image_path) : '') : '';
      if (empty($potw_img)) $potw_img = $potwImg;
      $potw_text = function_exists('awis_format_verse') ? awis_format_verse($potw->content, 8) : $potw->content;
  ?>
  <section class="hm-sec hm-sec--alt" aria-labelledby="hm-potw-title">
    <div class="hm-wrap hm-potw">
      <img src="<?= esc_url($potw_img) ?>" alt="<?= esc_attr($potw->title) ?>" loading="lazy" onerror="this.removeAttribute('src')">
      <div>
        <span class="hm-eyebrow">Poem of the week</span>
        <h2 class="hm-h2" id="hm-potw-title"><?= esc_html($potw->title) ?></h2>
        <div class="hm-poem"><?= esc_html($potw_text) ?></div>
        <small>Written by <b><?= esc_html($potw->student_name) ?></b>, <?= esc_html($potw->class_label) ?>.</small>
        <div class="hm-btns"><a class="hm-btn" href="<?= esc_url(function_exists('awis_article_url') ? awis_article_url($potw->title, $potw->public_id, 'poem') : 'read') ?>">Read the full poem <?= $hm_arrow ?></a></div>
      </div>
    </div>
  </section>
  <?php endif; ?>

  <!-- PICK YOUR FORM -->
  <section class="hm-sec" id="kinds" aria-labelledby="hm-kinds-title">
    <div class="hm-wrap">
      <div class="hm-head">
        <div>
          <span class="hm-eyebrow">Ways to be a writer</span>
          <h2 class="hm-h2" id="hm-kinds-title">Pick your form. Find your voice.</h2>
        </div>
        <p class="hm-lead hm-lead--side">Not sure where to start? Pick the one that sounds most like you.</p>
      </div>

      <div class="hm-kinds">
        <?php
        $wp_cats    = get_categories(['hide_empty' => false]);
        $cat_counts = function_exists('awis_get_category_published_counts') ? awis_get_category_published_counts() : [];
        $cat_style  = [
            'essays'   => ['#ff9aa2', 'Essays by Markaz students: arguments, reflections and big ideas.'],
            'poems'    => ['#ffb703', 'Poems by Markaz students: free verse, songs and spoken word.'],
            'stories'  => ['#8ecae6', 'Stories by Markaz students: worlds, characters and twists.'],
            'articles' => ['#a8ddb5', 'Articles by Markaz students: reports, interviews and explainers.'],
        ];
        $cards = [];

        foreach ((array) $wp_cats as $wc) {
            if ($wc->slug === 'uncategorized') continue;
            $norm = function_exists('awis_normalize_cat_slug') ? awis_normalize_cat_slug($wc->slug) : $wc->slug;
            if (!isset($cat_style[$norm])) continue;
            $count = (int) ($cat_counts[$norm] ?? 0);
            if ($count <= 0) continue; // only show forms with published pieces
            $cards[$norm] = [
                'name'  => $wc->name,
                'desc'  => $wc->description ?: $cat_style[$norm][1],
                'bg'    => $cat_style[$norm][0],
                'count' => $count,
                'link'  => function_exists('awis_category_url') ? awis_category_url($norm) : home_url('/category/' . urlencode($norm)),
            ];
        }

        // Keep a steady order: essays, poems, stories, articles.
        $ordered = array_filter(array_merge(array_fill_keys(array_keys($cat_style), null), $cards));

        if (!empty($ordered)):
            foreach ($ordered as $c): ?>
            <a class="hm-kind" style="background:<?= esc_attr($c['bg']) ?>" href="<?= esc_url($c['link']) ?>">
              <b><?= esc_html($c['name']) ?></b>
              <p><?= esc_html($c['desc']) ?></p>
              <span><?= (int) $c['count'] ?> published. Browse them</span>
            </a>
        <?php endforeach;
        else: ?>
            <p class="hm-empty" style="grid-column:1/-1">No student writings published yet in any category.</p>
        <?php endif; ?>
      </div>
    </div>
  </section>

  <!-- HOW TO GET PUBLISHED -->
  <section class="hm-sec hm-sec--top" id="publish" aria-labelledby="hm-steps-title">
    <div class="hm-wrap">
      <div class="hm-head">
        <div>
          <span class="hm-eyebrow">How to publish</span>
          <h2 class="hm-h2 hm-h2--heavy" id="hm-steps-title">How to get published</h2>
          <p class="hm-lead">Four small steps between your notebook and the front page.</p>
        </div>
      </div>
      <ol class="hm-steps">
        <?php $n = 0; foreach ((array) $steps as $s): $n++; ?>
        <li class="hm-step">
          <span class="num" aria-hidden="true"><?= $n ?></span>
          <b><?= esc_html($s[0]) ?></b>
          <p><?= esc_html($s[1]) ?></p>
        </li>
        <?php endforeach; ?>
      </ol>
    </div>
  </section>

  <!-- WRITING PROMPT OF THE WEEK -->
  <?php if (!empty($prompt['show'])): ?>
  <section class="hm-sec hm-sec--prompt" aria-labelledby="hm-prompt-title">
    <div class="hm-wrap">
      <div class="hm-prompt">
        <div class="hm-prompt-text">
          <span class="hm-eyebrow"><span class="hm-dot"></span>Writing prompt · Week <?= esc_html($prompt['week']) ?></span>
          <h2 id="hm-prompt-title"><?= esc_html($prompt['text']) ?></h2>
          <div class="hm-tags">
            <?php foreach ($prompt['tags'] as $tag): ?><span><?= esc_html($tag) ?></span><?php endforeach; ?>
            <span>Due <?= esc_html($prompt['due']) ?></span>
          </div>
          <div><a class="hm-btn hm-btn--light" href="mycorner">Answer the prompt <?= $hm_arrow ?></a></div>
        </div>
        <img src="<?= esc_url($promptImg) ?>" alt="" loading="lazy" onerror="this.removeAttribute('src')">
      </div>
    </div>
  </section>
  <?php endif; ?>

  <!-- ABOUT + NUMBERS -->
  <section class="hm-sec" id="about" aria-labelledby="hm-about-title">
    <div class="hm-wrap hm-about">
      <div class="hm-about-pics">
        <img class="p1" src="<?= esc_url($about1) ?>" alt="" loading="lazy" onerror="this.removeAttribute('src')">
        <img class="p2" src="<?= esc_url($about2) ?>" alt="" loading="lazy" onerror="this.removeAttribute('src')">
      </div>
      <div class="hm-about-text">
        <span class="hm-eyebrow">About <?= esc_html($siteName) ?></span>
        <h2 class="hm-h2" id="hm-about-title">A magazine from the students, for the students.</h2>
        <p class="hm-lead">Students across the Markaz institutions write wonderful things that rarely leave the classroom. <?= esc_html($siteName) ?> gives those pieces a home: reviewed by their own institution, edited with care and published under the writer's own name.</p>
        <ul class="hm-points">
          <li><span class="n">01</span><div><b>Every student can write</b><span>Higher Secondary, Diploma and UG, from every Markaz institution.</span></div></li>
          <li><span class="n">02</span><div><b>Coordinators who help</b><span>Your institution reads each piece and suggests changes.</span></div></li>
          <li><span class="n">03</span><div><b>Your name on it</b><span>Every piece belongs to its writer.</span></div></li>
        </ul>
        <div class="hm-btns">
          <a class="hm-btn" href="about">Read our story</a>
          <a class="hm-btn hm-btn--line" href="mycorner">Send your piece</a>
        </div>
      </div>
    </div>
  </section>

  <!-- Numbers (real counts from published pieces) -->
  <div class="hm-wrap">
    <div class="hm-stats" role="list" aria-label="By the numbers" data-animate-stats>
            <?php $hm_plus = function ($n) { return (int) $n > 0 ? '+' : ''; }; ?>
      <div role="listitem"><b data-target="<?= esc_attr($post_count) ?>" data-suffix="<?= $hm_plus($post_count) ?>"><?= esc_html($post_count) . $hm_plus($post_count) ?></b><span>Pieces published</span></div>
      <div role="listitem"><b data-target="<?= esc_attr($hm_writers) ?>" data-suffix="<?= $hm_plus($hm_writers) ?>"><?= esc_html($hm_writers) . $hm_plus($hm_writers) ?></b><span>Student writers</span></div>
      <div role="listitem"><b data-target="<?= esc_attr($hm_insts) ?>" data-suffix="<?= $hm_plus($hm_insts) ?>"><?= esc_html($hm_insts) . $hm_plus($hm_insts) ?></b><span>Institutions</span></div>
    </div>
  </div>

  <!-- STUDENT VOICES: shows only when $voices in includes/config.php has real, permitted quotes -->
  <?php if (!empty($voices)): ?>
  <section class="hm-sec" aria-labelledby="hm-voices-title">
    <div class="hm-wrap">
      <div class="hm-head">
        <div>
          <span class="hm-eyebrow">Student voices</span>
          <h2 class="hm-h2" id="hm-voices-title">Heard across Markaz.</h2>
        </div>
      </div>
      <div class="hm-voices">
        <?php foreach ($voices as $v): ?>
        <figure class="hm-voice">
          <svg aria-hidden="true" viewBox="0 0 36 28"><path d="M0 28V16C0 7 5 1.5 14 0l1.5 4C10 6 8 9.5 8 14h7v14zm20 0V16c0-9 5-14.5 14-16l1.5 4C30 6 28 9.5 28 14h7v14z"/></svg>
          <blockquote><?= esc_html($v[0]) ?></blockquote>
          <figcaption>
            <span class="hm-av" aria-hidden="true"><?= esc_html($hm_initials($v[1] ?? '')) ?></span>
            <span><b><?= esc_html($v[1] ?? '') ?></b><span><?= esc_html($v[2] ?? '') ?></span></span>
          </figcaption>
        </figure>
        <?php endforeach; ?>
      </div>
    </div>
  </section>
  <?php endif; ?>

  <!-- FAQ -->
  <section class="hm-sec hm-sec--top" id="faq" aria-labelledby="hm-faq-title">
    <div class="hm-wrap hm-faq">
      <div>
        <span class="hm-eyebrow">FAQ</span>
        <h2 class="hm-h2" id="hm-faq-title">Questions, answered.</h2>
        <p class="hm-lead">Still curious? Ask your institution's coordinator, or <a href="about">read our story</a>.</p>
      </div>
      <div class="hm-faq-list">
        <?php $q_i = 0; foreach ((array) $faq as $q): ?>
        <details<?= $q_i++ === 0 ? ' open' : '' ?>>
          <summary><?= esc_html($q[0]) ?></summary>
          <p><?= esc_html($q[1]) ?></p>
        </details>
        <?php endforeach; ?>
      </div>
    </div>
  </section>

  <!-- FINAL INVITATION -->
  <section class="hm-sec hm-sec--invite" id="invite" aria-labelledby="hm-invite-title">
    <div class="hm-wrap hm-invite">
      <h2 id="hm-invite-title">Your first reader is <em>waiting.</em></h2>
      <p>Write it, send it from My Corner, and see it published under your own name.</p>
      <div class="hm-btns" style="justify-content:center">
        <a class="hm-btn" href="mycorner">Send your piece <?= $hm_arrow ?></a>
        <a class="hm-btn hm-btn--line" href="read">Start reading</a>
      </div>
    </div>
  </section>

</main>

<script>
(function () {
  var tabs  = document.querySelectorAll('.hm-tab');
  var rows  = document.querySelectorAll('.hm-row');
  var cards = document.querySelectorAll('.read-card');
  var emptyDesktop = document.getElementById('hm-empty-desktop') || document.getElementById('hm-empty');
  var emptyMobile  = document.getElementById('hm-empty-mobile');

  Array.prototype.forEach.call(tabs, function (tab) {
    tab.addEventListener('click', function () {
      var type = tab.getAttribute('data-type');
      Array.prototype.forEach.call(tabs, function (t) {
        t.setAttribute('aria-pressed', t === tab ? 'true' : 'false');
      });

      var shownRows = 0;
      Array.prototype.forEach.call(rows, function (row) {
        var match = type === 'all' || row.getAttribute('data-type') === type;
        row.hidden = !match;
        if (match) {
          shownRows++;
          var n = row.querySelector('.n');
          if (n) n.textContent = (shownRows < 10 ? '0' : '') + shownRows;
        }
      });
      if (emptyDesktop) emptyDesktop.hidden = shownRows > 0;

      var shownCards = 0;
      Array.prototype.forEach.call(cards, function (card) {
        var match = type === 'all' || card.getAttribute('data-type') === type;
        card.hidden = !match;
        if (match) {
          shownCards++;
        }
      });
      if (emptyMobile) emptyMobile.hidden = shownCards > 0;
    });
  });

  // Author Cards Slider Logic
  var track = document.getElementById('hmAuthorTrack');
  var prevBtn = document.querySelector('.hm-author-prev');
  var nextBtn = document.querySelector('.hm-author-next');
  if (track) {
    function getScrollStep() {
      var card = track.querySelector('.hm-author-card');
      return card ? (card.offsetWidth + 16) : 260;
    }

    if (prevBtn) {
      prevBtn.addEventListener('click', function () {
        track.scrollBy({ left: -getScrollStep(), behavior: 'smooth' });
      });
    }

    if (nextBtn) {
      nextBtn.addEventListener('click', function () {
        track.scrollBy({ left: getScrollStep(), behavior: 'smooth' });
      });
    }

    // Arrows: hidden when all cards fit, greyed out at either end
    var nav = document.querySelector('.hm-author-slider-nav');
    function updateNav() {
      var max = track.scrollWidth - track.clientWidth - 2;
      if (nav) nav.style.visibility = max > 0 ? 'visible' : 'hidden';
      if (prevBtn) prevBtn.disabled = track.scrollLeft <= 2;
      if (nextBtn) nextBtn.disabled = track.scrollLeft >= max;
    }
    track.addEventListener('scroll', updateNav, { passive: true });
    window.addEventListener('resize', updateNav);
    updateNav();

    // Drag / swipe to slide
    var isDown = false, startX = 0, scrollLeft = 0;
    track.addEventListener('mousedown', function (e) {
      isDown = true;
      track.classList.add('is-dragging');
      startX = e.pageX - track.offsetLeft;
      scrollLeft = track.scrollLeft;
    });
    track.addEventListener('mouseleave', function () {
      isDown = false;
      track.classList.remove('is-dragging');
    });
    track.addEventListener('mouseup', function () {
      isDown = false;
      track.classList.remove('is-dragging');
    });
    track.addEventListener('mousemove', function (e) {
      if (!isDown) return;
      e.preventDefault();
      var x = e.pageX - track.offsetLeft;
      var walk = (x - startX) * 1.5;
      track.scrollLeft = scrollLeft - walk;
    });
  }
})();
</script>

<?php
$scripts = [];
get_footer();
?>