<?php
/**
 * Author Profile & Published Works Template
 *
 * Displays full author details and lists all published pieces written by the author.
 */
if (!defined('ABSPATH')) {
    require_once dirname(__DIR__, 3) . '/wp-load.php';
}

require_once __DIR__ . '/includes/config.php';

// Determine author identifier from query string or WP query
$author_param = trim((string)($_GET['author'] ?? $_GET['name'] ?? $_GET['reg'] ?? ''));
if ($author_param === '') {
    $cur_auth = (get_query_var('author_name')) ? get_user_by('slug', get_query_var('author_name')) : get_userdata((int)get_query_var('author'));
    if ($cur_auth) {
        $author_param = $cur_auth->display_name ?: $cur_auth->user_login;
    }
}

// Extract from REQUEST_URI if accessed via /author/slug
if ($author_param === '') {
    $req_path = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
    if (preg_match('~/author/([^/?#]+)~', $req_path, $m) && strpos($m[1], '.php') === false) {
        $author_param = urldecode($m[1]);
    }
}

$author = !empty($author_param) ? awis_get_author_profile($author_param) : null;

// If requested via author.php query params and author found, redirect 301 to pretty URL
if ($author && strpos($_SERVER['REQUEST_URI'] ?? '', 'author.php') !== false && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
    wp_safe_redirect(awis_author_url($author['name'], $author['reg']), 301);
    exit;
}

$pieces = $author ? awis_get_author_other_pieces($author['reg'] ?: $author['name'], 0) : [];

$pageTitle = $author ? $author['name'] . ' — Author Profile' : 'Author Profile';
$active    = 'read';

// Category tag colours
$cat_colors = ['#ff5d8f','#ffb703','#3a86ff','#06d6a0','#9b5de5','#f77f00'];

get_header();
?>
<style>
/* ═══════════════════════════════════════════════════════════════
   AUTHOR PROFILE — Modern Editorial Design
═══════════════════════════════════════════════════════════════ */

/* ── Hero Banner ─────────────────────────────────────────────── */
.ap-hero {
    position: relative;
    background: #0b0b0c;
    overflow: hidden;
    padding: 0;
    margin-bottom: 0;
}
.ap-hero-bg {
    position: absolute;
    inset: 0;
    background:
        radial-gradient(ellipse 70% 60% at 20% 50%, rgba(26,83,135,0.35) 0%, transparent 70%),
        radial-gradient(ellipse 50% 60% at 85% 20%, rgba(26,83,135,0.2) 0%, transparent 60%);
    pointer-events: none;
}
.ap-hero-noise {
    position: absolute;
    inset: 0;
    background-image: url("data:image/svg+xml,%3Csvg viewBox='0 0 200 200' xmlns='http://www.w3.org/2000/svg'%3E%3Cfilter id='n'%3E%3CfeTurbulence type='fractalNoise' baseFrequency='0.85' numOctaves='4' stitchTiles='stitch'/%3E%3C/filter%3E%3Crect width='100%25' height='100%25' filter='url(%23n)' opacity='0.03'/%3E%3C/svg%3E");
    opacity: .4;
    pointer-events: none;
}
.ap-hero-inner {
    position: relative;
    max-width: 1100px;
    margin: 0 auto;
    padding: 60px 40px 52px;
    display: flex;
    gap: 40px;
    align-items: center;
}
.ap-back-link {
    position: absolute;
    top: 22px;
    left: 40px;
    display: inline-flex;
    align-items: center;
    gap: 6px;
    font: 600 13px var(--sans);
    color: rgba(255,255,255,0.65);
    text-decoration: none;
    letter-spacing: .02em;
    transition: color .15s;
}
.ap-back-link:hover { color: #fff; }

/* ── Avatar ──────────────────────────────────────────────────── */
.ap-avatar-wrap {
    flex: none;
    position: relative;
}
.ap-avatar {
    width: 110px;
    height: 110px;
    border-radius: 50%;
    border: 3px solid rgba(255,255,255,0.18);
    display: grid;
    place-items: center;
    font: 700 2.5rem/1 var(--display);
    color: #fff;
    letter-spacing: -.03em;
    box-shadow: 0 10px 30px rgba(0,0,0,.3);
    position: relative;
    z-index: 1;
}
.ap-avatar-ring {
    display: none;
}

/* ── Hero Info ───────────────────────────────────────────────── */
.ap-hero-info {
    flex: 1;
    min-width: 0;
}
.ap-kicker {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    font: 600 11px var(--sans);
    letter-spacing: .12em;
    text-transform: uppercase;
    color: rgba(255,255,255,0.55);
    margin-bottom: 10px;
}
.ap-kicker-dot {
    width: 6px; height: 6px;
    border-radius: 50%;
    background: #60a5fa;
}
.ap-name {
    font: 700 clamp(2.2rem,5vw,3.6rem)/1.05 var(--display);
    letter-spacing: -.035em;
    color: #fff;
    margin: 0 0 18px;
    word-break: break-word;
}
.ap-tags {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
    margin-bottom: 20px;
}
.ap-tag {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    padding: 5px 14px;
    border-radius: 999px;
    font: 600 12px var(--sans);
    border: 1px solid rgba(255,255,255,0.16);
    background: rgba(255,255,255,0.08);
    color: rgba(255,255,255,0.9);
    transition: background .15s, border-color .15s;
}
.ap-tag:hover { background: rgba(255,255,255,0.14); border-color: rgba(255,255,255,0.25); }
.ap-tag.ap-tag-accent {
    background: rgba(26,83,135,0.6);
    border-color: rgba(96,165,250,0.4);
    color: #fff;
    font-weight: 600;
}
.ap-bio {
    font: 400 15px/1.65 var(--sans);
    color: rgba(255,255,255,0.7);
    max-width: 60ch;
    margin: 0;
}

/* ── Stats Strip ─────────────────────────────────────────────── */
.ap-stats {
    background: #fff;
    border-bottom: 1px solid var(--line);
}
.ap-stats-inner {
    max-width: 1100px;
    margin: 0 auto;
    padding: 0 40px;
    display: flex;
    align-items: stretch;
}
.ap-stat {
    flex: 1;
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    padding: 20px 20px;
    gap: 4px;
    border-right: 1px solid var(--line);
    text-align: center;
}
.ap-stat:last-child { border-right: none; }
.ap-stat-num {
    font: 700 1.8rem/1 var(--display);
    letter-spacing: -.03em;
    color: var(--ink);
}
.ap-stat-label {
    font: 600 11px var(--sans);
    letter-spacing: .06em;
    text-transform: uppercase;
    color: var(--mute);
}

/* ── Body ────────────────────────────────────────────────────── */
.ap-body {
    max-width: 1100px;
    margin: 0 auto;
    padding: 48px 40px 80px;
}
.ap-section-head {
    display: flex;
    justify-content: space-between;
    align-items: flex-end;
    margin-bottom: 28px;
    flex-wrap: wrap;
    gap: 12px;
}
.ap-section-title {
    font: 700 clamp(1.4rem,2.8vw,1.85rem)/1.15 var(--display);
    letter-spacing: -.03em;
    color: var(--ink);
    margin: 0;
}
.ap-section-sub {
    font: 500 13px var(--sans);
    color: var(--mute);
}

/* ── Cards Grid ──────────────────────────────────────────────── */
.ap-grid {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(320px, 1fr));
    gap: 24px;
}
.ap-card {
    display: flex;
    flex-direction: column;
    background: #fff;
    border: 1px solid var(--line);
    border-radius: 20px;
    overflow: hidden;
    text-decoration: none;
    color: var(--ink);
    box-shadow: 0 4px 16px rgba(11,11,12,.03);
    transition: transform .2s cubic-bezier(.16,1,.3,1), box-shadow .2s cubic-bezier(.16,1,.3,1), border-color .2s;
    position: relative;
}
.ap-card:hover {
    transform: translateY(-2px);
    box-shadow: 0 12px 28px rgba(11,11,12,.06);
    border-color: #d4d4d8;
}
.ap-card-thumb {
    width: 100%;
    height: 190px;
    object-fit: cover;
    border-bottom: 1px solid var(--line);
    display: block;
    background: #f4f4f6;
}
.ap-card-no-thumb {
    height: 6px;
}
.ap-card-accent {
    position: absolute;
    top: 0; left: 0; right: 0;
    height: 3px;
}
.ap-card-body {
    padding: 22px 24px 20px;
    display: flex;
    flex-direction: column;
    flex: 1;
}
.ap-card-meta {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 10px;
    margin-bottom: 12px;
}
.ap-card-tag {
    font: 600 11px var(--sans);
    letter-spacing: .04em;
    text-transform: uppercase;
    padding: 3px 10px;
    border-radius: 999px;
    border: 1px solid #d0e2ff;
    background: #f0f7ff;
    color: var(--accent);
}
.ap-card-mins {
    font: 500 12px var(--sans);
    color: var(--mute);
    display: flex;
    align-items: center;
    gap: 4px;
}
.ap-card-title {
    font: 700 1.18rem/1.25 var(--display);
    letter-spacing: -.025em;
    color: var(--ink);
    margin: 0 0 8px;
    word-break: break-word;
}
.ap-card-excerpt {
    font: 400 14px/1.6 var(--sans);
    color: #4b5563;
    margin: 0 0 16px;
    flex: 1;
}
.ap-card-footer {
    display: flex;
    justify-content: space-between;
    align-items: center;
    padding-top: 12px;
    border-top: 1px dashed var(--line);
    font: 500 12px var(--sans);
    color: var(--mute);
    margin-top: auto;
}
.ap-card-cta {
    font: 600 13px var(--sans);
    color: var(--ink);
    display: inline-flex;
    align-items: center;
    gap: 4px;
}
.ap-card-cta-arrow { transition: transform .15s; }
.ap-card:hover .ap-card-cta-arrow { transform: translateX(3px); }

/* ── Empty & 404 States ──────────────────────────────────────── */
.ap-empty {
    text-align: center;
    padding: 64px 24px;
    background: var(--alt);
    border: 1px dashed var(--line);
    border-radius: 24px;
}
.ap-empty-icon { font-size: 2.5rem; margin-bottom: 12px; }
.ap-empty-title { font: 700 1.5rem var(--display); letter-spacing: -.025em; margin: 0 0 8px; }

/* ── Not Found Hero ──────────────────────────────────────────── */
.ap-notfound {
    max-width: 520px;
    margin: 60px auto 80px;
    text-align: center;
    padding: 56px 28px;
    background: #fff;
    border: 1px solid var(--line);
    border-radius: 24px;
    box-shadow: 0 10px 30px rgba(11,11,12,.06);
}
.ap-notfound-icon { font-size: 3rem; margin-bottom: 16px; }

/* ── Responsive ──────────────────────────────────────────────── */
@media (max-width: 768px) {
    .ap-hero-inner { flex-direction: column; align-items: center; text-align: center; padding: 64px 20px 40px; gap: 24px; }
    .ap-back-link { left: 20px; }
    .ap-tags { justify-content: center; }
    .ap-bio { max-width: 100%; }
    .ap-stats-inner { flex-wrap: wrap; }
    .ap-stat { flex: 0 0 50%; border-right: 1px solid var(--line); border-bottom: 1px solid var(--line); }
    .ap-stat:nth-child(2n) { border-right: none; }
    .ap-body { padding: 32px 20px 60px; }
    .ap-grid { grid-template-columns: 1fr; gap: 20px; }
}
</style>

<?php if ($author): ?>

<!-- ── HERO BANNER ────────────────────────────────────────────── -->
<div class="ap-hero">
  <div class="ap-hero-bg"></div>
  <div class="ap-hero-noise"></div>

  <div class="ap-hero-inner">
    <a href="read" class="ap-back-link">
      <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><line x1="19" y1="12" x2="5" y2="12"/><polyline points="12 19 5 12 12 5"/></svg>
      All writings
    </a>

    <!-- Avatar -->
    <div class="ap-avatar-wrap">
      <div class="ap-avatar" style="background:<?= esc_attr($author['tint']) ?>">
        <?= esc_html($author['initials']) ?>
      </div>
    </div>

    <!-- Info -->
    <div class="ap-hero-info">
      <div class="ap-kicker">
        <span class="ap-kicker-dot"></span>
        Author Profile
      </div>
      <h1 class="ap-name"><?= esc_html($author['name']) ?></h1>

      <div class="ap-tags">
        <?php if (!empty($author['grade'])): ?>
          <span class="ap-tag">
            <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M22 10v6M2 10l10-5 10 5-10 5z"/><path d="M6 12v5c3 3 9 3 12 0v-5"/></svg>
            <?= esc_html($author['grade']) ?>
          </span>
        <?php endif; ?>
        <?php if (!empty($author['institution'])): ?>
          <a href="<?= esc_url(function_exists('awis_institution_url') ? awis_institution_url($author['institution']) : ('institution/' . urlencode(sanitize_title($author['institution'])))) ?>" class="ap-tag" style="text-decoration:none;" title="View all student writings from <?= esc_attr($author['institution']) ?>">
            <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><rect x="2" y="3" width="20" height="14" rx="2"/><path d="M8 21h8M12 17v4"/></svg>
            <?= esc_html($author['institution']) ?>
          </a>
        <?php endif; ?>
        <?php foreach (($author['categories'] ?? []) as $ci => $cat): ?>
          <span class="ap-tag">
            <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M12 20h9"/><path d="M16.5 3.5a2.121 2.121 0 0 1 3 3L7 19l-4 1 1-4z"/></svg>
            <?= esc_html($cat) ?>
          </span>
        <?php endforeach; ?>
        <span class="ap-tag ap-tag-accent">
          <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M4 19.5A2.5 2.5 0 0 1 6.5 17H20"/><path d="M6.5 2H20v20H6.5A2.5 2.5 0 0 1 4 19.5v-15A2.5 2.5 0 0 1 6.5 2z"/></svg>
          <?= (int)$author['total_pieces'] ?> <?= (int)$author['total_pieces'] === 1 ? 'Piece' : 'Pieces' ?>
        </span>
      </div>

      <p class="ap-bio"><?= esc_html($author['bio']) ?></p>
    </div>
  </div>
</div>

<!-- ── STATS STRIP ────────────────────────────────────────────── -->
<div class="ap-stats">
  <div class="ap-stats-inner">
    <div class="ap-stat">
      <span class="ap-stat-num"><?= (int)$author['total_pieces'] ?></span>
      <span class="ap-stat-label">Published Pieces</span>
    </div>
    <?php
    $cats = $author['categories'] ?? [];
    ?>
    <div class="ap-stat">
      <span class="ap-stat-num"><?= count($cats) ?: '—' ?></span>
      <span class="ap-stat-label">Genre<?= count($cats) !== 1 ? 's' : '' ?></span>
    </div>
    <?php
    // Total word count across all pieces
    $total_words = 0;
    foreach ($pieces as $p) {
        $total_words += (function_exists('awis_word_count') ? awis_word_count((string)($p['excerpt'] ?? '')) : str_word_count(strip_tags($p['excerpt'] ?? ''))) * 20; // rough estimate from excerpt
    }
    // Better: count words from mins (mins × 200 words/min)
    $total_mins = 0;
    foreach ($pieces as $p) { $total_mins += (int)($p['mins'] ?? 1); }
    ?>
    <div class="ap-stat">
      <span class="ap-stat-num"><?= $total_mins ?>+</span>
      <span class="ap-stat-label">Min of Reading</span>
    </div>
    <!-- <div class="ap-stat">
      <span class="ap-stat-num"><?= !empty($author['institution']) ? '1' : '—' ?></span>
      <span class="ap-stat-label">Institution</span>
    </div> -->
  </div>
</div>

<!-- ── PUBLISHED WORKS ────────────────────────────────────────── -->
<main class="wrap" style="max-width:none;padding:0">
  <div class="ap-body">
    <div class="ap-section-head">
      <h2 class="ap-section-title">Published Works</h2>
      <span class="ap-section-sub"><?= count($pieces) ?> <?= count($pieces) === 1 ? 'writing' : 'writings' ?></span>
    </div>

    <?php if (!empty($pieces)): ?>
      <div class="ap-grid">
        <?php foreach ($pieces as $pi => $p):
          $accent = $cat_colors[$pi % count($cat_colors)];
          $card_img = !empty($p['image_url']) 
              ? (function_exists('awis_get_submission_image_url') ? awis_get_submission_image_url($p['image_url']) : $p['image_url'])
              : (!empty($p['image']) ? (function_exists('awis_get_submission_image_url') ? awis_get_submission_image_url($p['image']) : $p['image']) : '');
        ?>
          <a href="<?= esc_url($p['permalink']) ?>" class="ap-card">
            <?php if (!empty($card_img)): ?>
              <img src="<?= esc_url($card_img) ?>" alt="<?= esc_attr($p['title']) ?>" class="ap-card-thumb" loading="lazy">
            <?php else: ?>
              <div class="ap-card-no-thumb"></div>
              <div class="ap-card-accent" style="background:<?= esc_attr($accent) ?>"></div>
            <?php endif; ?>
            <div class="ap-card-body">
              <div class="ap-card-meta">
                <span class="ap-card-tag"><?= esc_html($p['category']) ?></span>
                <span class="ap-card-mins">
                  <svg width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg>
                  <?= (int)$p['mins'] ?> min
                </span>
              </div>
              <h3 class="ap-card-title"><?= esc_html($p['title']) ?></h3>
              <p class="ap-card-excerpt"><?= esc_html($p['excerpt']) ?></p>
              <div class="ap-card-footer">
                <span><?= esc_html($p['date']) ?></span>
                <span class="ap-card-cta">
                  Read piece
                  <span class="ap-card-cta-arrow">→</span>
                </span>
              </div>
            </div>
          </a>
        <?php endforeach; ?>
      </div>

    <?php else: ?>
      <div class="ap-empty">
        <div class="ap-empty-icon">✍️</div>
        <h3 class="ap-empty-title">No published writings yet</h3>
        <p style="color:var(--mute);margin:8px 0 24px;font-size:.97rem">This author hasn't published any writings on the magazine yet.</p>
        <a href="read" class="btn">Explore all writings</a>
      </div>
    <?php endif; ?>
  </div>
</main>

<?php else: ?>

<!-- ── AUTHOR NOT FOUND ───────────────────────────────────────── -->
<main class="wrap">
  <div class="ap-notfound">
    <div class="ap-notfound-icon">🔍</div>
    <h1 style="font:700 1.8rem var(--display);letter-spacing:-.03em;margin:0 0 10px">Author Not Found</h1>
    <p style="color:var(--mute);margin:0 0 28px;font-size:1rem;line-height:1.6">We couldn't find an author profile matching that name or registration ID.</p>
    <a href="read" class="btn">Browse all student writings</a>
  </div>
</main>

<?php endif; ?>

<?php get_footer(); ?>
