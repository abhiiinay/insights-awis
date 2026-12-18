<?php
/**
 * Template Name: Institutions
 *
 * Page displaying student writings grouped and filterable by institution.
 */
if (!defined('ABSPATH')) {
    require_once dirname(__DIR__, 3) . '/wp-load.php';
}

require_once __DIR__ . '/includes/config.php';

// Retrieve all known institutions with publication counts and metrics
$all_institutions = function_exists('awis_get_all_institutions') ? awis_get_all_institutions() : [];

// Determine selected institution from query string (?code=, ?inst=, ?name=) or pretty URL
$selected_code = trim((string)($_GET['code'] ?? $_GET['inst'] ?? $_GET['name'] ?? ''));

// Support pretty URL e.g. /institution/inst-a
if ($selected_code === '') {
    $req_path = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
    if (preg_match('~/institution/([^/?#]+)~', $req_path, $m) && strpos($m[1], '.php') === false) {
        $selected_code = urldecode($m[1]);
    }
}

// Check for match against all institutions
$current_inst = null;
if ($selected_code !== '' && strtolower($selected_code) !== 'all') {
    foreach ($all_institutions as $k => $inst) {
        if (strcasecmp($k, $selected_code) === 0 ||
            strcasecmp($inst['code'], $selected_code) === 0 ||
            strcasecmp($inst['slug'], $selected_code) === 0 ||
            strcasecmp($inst['name'], $selected_code) === 0 ||
            strcasecmp(sanitize_title($inst['name']), sanitize_title($selected_code)) === 0) {
            $current_inst = $inst;
            break;
        }
    }
    // If code wasn't found in registered list, create a virtual container for it
    if (!$current_inst) {
        $current_inst = [
            'code'            => $selected_code,
            'name'            => ucwords(str_replace(['-', '_'], ' ', $selected_code)),
            'slug'            => sanitize_title($selected_code),
            'color'           => '#3a86ff',
            'published_count' => 0,
            'author_count'    => 0,
            'latest_piece'    => '',
        ];
    }
}

// Fetch published writings
$target_identifier = $current_inst ? $current_inst['code'] : null;
$submissions = function_exists('awis_get_institution_submissions') ? awis_get_institution_submissions($target_identifier) : [];

// Total counts
$total_all_pieces = 0;
foreach ($all_institutions as $inst) {
    $total_all_pieces += (int)($inst['published_count'] ?? 0);
}

$pageTitle = $current_inst ? ($current_inst['name'] . ' — Student Writings') : 'Institutions — Student Writings';
$active    = 'institution';

get_header();
?>
<style>
/* =====================================================
   INSTITUTIONS PAGE STYLES — Matches index.php
   ===================================================== */
.inst-page { padding-bottom: 80px; }

/* ── Hero Head ──────────────────────────────────────── */
.inst-hero { margin-top: 24px; }
.inst-hero-box {
  border: 1px solid var(--line);
  border-radius: 28px;
  padding: clamp(28px, 4.5vw, 48px);
  position: relative;
  overflow: hidden;
  box-shadow: 0 16px 40px rgba(11,11,12,.06);
  transition: transform .2s, box-shadow .2s;
  background: #fff;
}
.inst-hero-top {
  display: flex;
  justify-content: space-between;
  align-items: flex-start;
  gap: 24px;
  flex-wrap: wrap;
}
.inst-hero-title-group h1 {
  font: 700 clamp(32px, 5.2vw, 56px)/1.05 var(--display);
  letter-spacing: -.04em;
  margin: 12px 0 10px;
  color: var(--ink);
}
.inst-hero-lead {
  font: 400 17px/1.65 var(--sans);
  color: var(--mute);
  max-width: 52ch;
  margin: 0;
}
.inst-badge-code {
  display: inline-flex;
  align-items: center;
  gap: 8px;
  font: 600 12px/1.4 var(--sans);
  text-transform: uppercase;
  letter-spacing: .12em;
  padding: 6px 14px;
  border-radius: 999px;
  border: 1px solid #e4e4e7;
  background: #fff;
  color: var(--accent);
}
.inst-hero-stats {
  display: flex;
  gap: 12px;
  flex-wrap: wrap;
  margin-top: 26px;
  padding-top: 22px;
  border-top: 1px solid var(--line);
}
.inst-stat-pill {
  display: inline-flex;
  align-items: center;
  gap: 8px;
  font: 500 14px var(--sans);
  padding: 8px 16px;
  border-radius: 999px;
  background: var(--alt);
  border: 1px solid var(--line);
  color: var(--text);
}
.inst-stat-pill b { font-weight: 700; color: var(--ink); }
.inst-reset-btn {
  display: inline-flex;
  align-items: center;
  gap: 8px;
  font: 600 14px var(--sans);
  color: #fff;
  text-decoration: none;
  border: 1px solid var(--ink);
  border-radius: 999px;
  padding: 10px 22px;
  background: var(--ink);
  transition: all .2s;
}
.inst-reset-btn:hover {
  background: var(--accent);
  border-color: var(--accent);
  color: #fff;
  transform: translateY(-2px);
  box-shadow: 0 8px 20px rgba(26,83,135,.2);
}

/* ── Institution Selector Bar ────────────────────────── */
.inst-selector-wrap {
  margin: 36px 0 24px;
  background: var(--alt);
  border: 1px solid var(--line);
  border-radius: 20px;
  padding: 18px 22px;
}
.inst-selector-row {
  display: flex;
  align-items: center;
  gap: 18px;
  flex-wrap: wrap;
}
.inst-selector-label {
  font: 700 15px var(--display);
  letter-spacing: -.02em;
  display: inline-flex;
  align-items: center;
  gap: 8px;
  flex: none;
  color: var(--ink);
}
.inst-search-box-wrap {
  position: relative;
  flex: 1;
  min-width: 280px;
}
.inst-search-field-input {
  width: 100%;
  padding: 12px 42px 12px 44px;
  border: 1px solid #d4d4d8;
  border-radius: 999px;
  font: 15px var(--sans);
  background: #fff;
  color: var(--ink);
  outline: none;
  transition: border-color .2s, box-shadow .2s;
}
.inst-search-field-input:focus {
  border-color: var(--accent);
  box-shadow: 0 0 0 3px rgba(26,83,135,.15);
}
.inst-search-box-icon {
  position: absolute;
  left: 16px;
  top: 50%;
  transform: translateY(-50%);
  pointer-events: none;
  color: var(--soft);
}
.inst-search-clear-btn {
  position: absolute;
  right: 14px;
  top: 50%;
  transform: translateY(-50%);
  width: 24px;
  height: 24px;
  border-radius: 50%;
  border: none;
  background: #e4e4e7;
  color: var(--ink);
  font-size: .8rem;
  line-height: 1;
  display: inline-grid;
  place-items: center;
  cursor: pointer;
  padding: 0;
  transition: all .15s;
}
.inst-search-clear-btn:hover {
  background: var(--ink);
  color: #fff;
}

/* ── Suggestions Menu ────────────────────────────────── */
.inst-suggest-menu {
  position: absolute;
  top: calc(100% + 8px);
  left: 0;
  right: 0;
  z-index: 99;
  background: #fff;
  border: 1px solid var(--line);
  border-radius: 18px;
  box-shadow: 0 16px 40px rgba(11,11,12,.12);
  max-height: 320px;
  overflow-y: auto;
  padding: 8px;
}
.inst-suggest-item {
  display: flex;
  align-items: center;
  gap: 12px;
  padding: 12px 16px;
  border-radius: 12px;
  cursor: pointer;
  transition: background .15s;
}
.inst-suggest-item:hover,
.inst-suggest-item.highlighted {
  background: #f7f7f8;
}
.inst-suggest-item.selected {
  background: var(--accent-tint);
}
.inst-suggest-dot {
  width: 10px;
  height: 10px;
  border-radius: 50%;
  flex: none;
}
.inst-suggest-text {
  flex: 1;
  min-width: 0;
}
.inst-suggest-text strong {
  display: block;
  font: 600 15px var(--sans);
  color: var(--ink);
}
.inst-suggest-text small {
  display: block;
  font: 400 13px var(--sans);
  color: var(--mute);
}
.inst-suggest-badge {
  font: 600 12px var(--sans);
  padding: 4px 10px;
  border-radius: 999px;
  background: #f0f0f2;
  color: var(--text);
  flex: none;
}
.inst-suggest-empty {
  padding: 16px;
  text-align: center;
  color: var(--mute);
  font: 14px var(--sans);
}

/* ── Filter Tools ────────────────────────────────────── */
.inst-tools {
  display: flex;
  gap: 14px;
  align-items: center;
  justify-content: space-between;
  margin: 32px 0 20px;
  flex-wrap: wrap;
}
.inst-search-box {
  position: relative;
  flex: 1;
  min-width: 260px;
  max-width: 440px;
}
.inst-search-input {
  width: 100%;
  padding: 12px 20px 12px 44px;
  border: 1px solid #d4d4d8;
  border-radius: 999px;
  font: 15px var(--sans);
  background: #fff;
  color: var(--ink);
  outline: none;
  transition: border-color .2s, box-shadow .2s;
}
.inst-search-input:focus {
  border-color: var(--accent);
  box-shadow: 0 0 0 3px rgba(26,83,135,.15);
}
.inst-search-icon {
  position: absolute;
  left: 16px;
  top: 50%;
  transform: translateY(-50%);
  pointer-events: none;
  color: var(--soft);
}
.inst-cat-chips {
  display: flex;
  gap: 8px;
  flex-wrap: wrap;
}
.inst-cat-chip {
  font: 600 13px var(--sans);
  padding: 8px 16px;
  border-radius: 999px;
  border: 1px solid #d4d4d8;
  background: #fff;
  color: var(--text);
  cursor: pointer;
  transition: all .15s;
}
.inst-cat-chip:hover {
  border-color: var(--ink);
  color: var(--ink);
}
.inst-cat-chip.active {
  background: var(--ink);
  border-color: var(--ink);
  color: #fff;
}

/* ── Institution Overview Cards Grid ─────────────────── */
.inst-cards-grid {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(320px, 1fr));
  gap: 22px;
  margin: 36px 0 54px;
}
.inst-card {
  border: 1px solid var(--line);
  border-radius: 24px;
  padding: 28px;
  background: #fff;
  color: var(--ink);
  text-decoration: none;
  box-shadow: 0 8px 24px rgba(11,11,12,.04);
  display: flex;
  flex-direction: column;
  justify-content: space-between;
  gap: 20px;
  position: relative;
  overflow: hidden;
  transition: transform .22s cubic-bezier(.16,1,.3,1), box-shadow .22s cubic-bezier(.16,1,.3,1), border-color .22s;
}
.inst-card:hover {
  transform: translateY(-4px);
  box-shadow: 0 20px 48px rgba(11,11,12,.08);
  border-color: #d4d4d8;
}
.inst-card-top-bar { display: none; }
.inst-card-header {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 14px;
}
.inst-avatar {
  width: 48px;
  height: 48px;
  border-radius: 14px;
  background: var(--card-color, #1a5387);
  color: #fff;
  display: inline-grid;
  place-items: center;
  font: 700 18px var(--display);
  border: none;
  flex: none;
}
.inst-code-pill {
  font: 600 12px var(--sans);
  text-transform: uppercase;
  padding: 4px 12px;
  border-radius: 999px;
  background: var(--alt);
  border: 1px solid var(--line);
  letter-spacing: .08em;
  color: var(--text);
}
.inst-card h3 {
  font: 700 clamp(20px, 2.2vw, 24px)/1.2 var(--display);
  letter-spacing: -.03em;
  margin: 0;
  color: var(--ink);
}
.inst-card-snippet {
  font: 400 15px/1.6 var(--sans);
  color: var(--mute);
  margin: 0;
  border-left: 3px solid var(--accent);
  padding-left: 12px;
}
.inst-card-footer {
  display: flex;
  align-items: center;
  justify-content: space-between;
  padding-top: 16px;
  border-top: 1px solid var(--line);
}
.inst-card-count {
  font: 500 14px var(--sans);
  color: var(--mute);
}
.inst-card-count b {
  color: var(--ink);
  font-weight: 700;
}
.inst-card-arrow {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  font: 600 14px var(--sans);
  color: var(--ink);
  transition: transform .2s, color .2s;
}
.inst-card:hover .inst-card-arrow {
  transform: translateX(4px);
  color: var(--accent);
}

/* ── Section Title & Count ───────────────────────────── */
.inst-writings-header {
  display: flex;
  justify-content: space-between;
  align-items: baseline;
  gap: 20px;
  margin: 48px 0 20px;
  flex-wrap: wrap;
}
.inst-writings-header h2 {
  font: 700 clamp(24px, 3.5vw, 36px)/1.1 var(--display);
  letter-spacing: -.035em;
  margin: 0;
}
.inst-writings-count {
  font: 500 14px var(--sans);
  color: var(--mute);
}

/* ── Empty State ─────────────────────────────────────── */
.inst-empty-box {
  border: 1px dashed var(--line);
  border-radius: 24px;
  padding: 56px 32px;
  text-align: center;
  background: var(--alt);
  margin: 30px 0;
}
.inst-empty-icon {
  font-size: 2.5rem;
  margin-bottom: 14px;
  display: block;
}
.inst-empty-box h3 {
  font: 700 22px var(--display);
  letter-spacing: -.03em;
  margin-bottom: 8px;
}
.inst-empty-box p {
  color: var(--mute);
  max-width: 48ch;
  margin: 0 auto 24px;
  font-size: 15px;
}
.inst-empty-actions {
  display: flex;
  gap: 12px;
  justify-content: center;
  flex-wrap: wrap;
}

/* Card boundary & text wrapping containment */
.inst-piece-row { width: 100%; max-width: 100%; min-width: 0; }
.inst-piece-row .row {
  width: 100%;
  max-width: 100%;
  box-sizing: border-box;
  overflow: hidden;
}
.inst-piece-row .row .top {
  width: 100%;
  max-width: 100%;
  min-width: 0;
}
.inst-piece-row .row .who {
  white-space: normal !important;
  word-break: break-word;
  overflow-wrap: break-word;
  max-width: 100%;
}
.inst-piece-row .row h3 {
  word-break: break-word;
  overflow-wrap: break-word;
  max-width: 100%;
}

@media (max-width: 768px) {
  .inst-hero-box { padding: 24px 20px; }
  .inst-selector-wrap { padding: 16px; border-radius: 18px; }
  .inst-search-box { max-width: 100%; }
}
@media (max-width: 560px) {
  .inst-cards-grid {
    grid-template-columns: 1fr;
    gap: 16px;
    margin: 24px 0 40px;
  }
  .inst-card {
    padding: 22px 18px;
    border-radius: 20px;
    min-width: 0;
  }
  .inst-card h3 {
    word-break: break-word;
    overflow-wrap: break-word;
  }
  .inst-card-snippet {
    word-break: break-word;
    overflow-wrap: break-word;
  }
  .inst-piece-row .row {
    padding: 18px 16px;
    border-radius: 16px;
  }
}
</style>

<main class="wrap inst-page">

  <!-- ── HERO / BANNER SECTION ─────────────────────────────────── -->
  <div class="inst-hero">
    <?php if ($current_inst): ?>
      <a class="back" href="institutions">← View all institutions</a>
      <div class="inst-hero-box" style="--hero-c: <?= esc_attr($current_inst['color'] ?? '#3a86ff') ?>;">
        <div class="inst-hero-top">
          <div class="inst-hero-title-group">
            <span class="inst-badge-code">
              <span class="inst-pill-dot" style="background:<?= esc_attr($current_inst['color'] ?? '#3a86ff') ?>"></span>
              <?= esc_html($current_inst['code']) ?>
            </span>
            <h1><?= esc_html($current_inst['name']) ?></h1>
            <p class="inst-hero-lead">Student writings, articles, essays, and creative works from this institution.</p>
          </div>
          <div>
            <a class="inst-reset-btn" href="institutions">
              All Institutions
              <span aria-hidden="true">→</span>
            </a>
          </div>
        </div>

        <div class="inst-hero-stats">
          <span class="inst-stat-pill">
            <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M4 19.5A2.5 2.5 0 0 1 6.5 17H20"/><path d="M6.5 2H20v20H6.5A2.5 2.5 0 0 1 4 19.5v-15A2.5 2.5 0 0 1 6.5 2z"/></svg>
            <b><?= (int)count($submissions) ?></b> published <?= count($submissions) === 1 ? 'piece' : 'pieces' ?>
          </span>
          <span class="inst-stat-pill">
            <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg>
            <b><?= (int)($current_inst['author_count'] ?? 0) ?></b> young writers
          </span>
          <span class="inst-stat-pill">
            <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><rect x="2" y="3" width="20" height="14" rx="2"/><path d="M8 21h8M12 17v4"/></svg>
            Campus: <?= esc_html($current_inst['code']) ?>
          </span>
        </div>
      </div>

    <?php else: ?>

      <div class="pagehead" style="padding-top:40px">
        <h1>Institutions</h1>
        <p class="lead">Every campus has a voice. Select an institution to explore writings, essays, stories, and poems created by its students.</p>
      </div>

    <?php endif; ?>
  </div>

  <!-- ── INTERACTIVE INSTITUTION SELECTOR ──────────────────────── -->
  <!-- ── INSTITUTION SEARCH SELECTOR ───────────────────────────── -->
  <div class="inst-selector-wrap" id="selectorSection">
    <div class="inst-selector-row">
      <label class="inst-selector-label" for="instSearchInput">
        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M3 21h18M3 7v14M21 7v14M6 11h4M6 15h4M14 11h4M14 15h4M12 3l9 4H3l9-4z"/></svg>
        Select Institution:
      </label>

      <div class="inst-search-box-wrap">
        <svg class="inst-search-box-icon" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
        <input 
          type="text" 
          id="instSearchInput" 
          class="inst-search-field-input" 
          placeholder="Search and select institution..." 
          value="<?= $current_inst ? esc_attr($current_inst['name']) : '' ?>" 
          autocomplete="off" 
          aria-label="Search institution"
        >
        <button type="button" id="instSearchClear" class="inst-search-clear-btn" title="Clear and show all" <?= !$current_inst ? 'style="display:none;"' : '' ?>>✕</button>

        <!-- Dropdown / Autocomplete suggestions list -->
        <div class="inst-suggest-menu" id="instSuggestMenu" style="display:none;">
          <div class="inst-suggest-item <?= !$current_inst ? 'selected' : '' ?>" data-code="all" data-name="all institutions">
            <span class="inst-suggest-dot" style="background:#ffb703"></span>
            <div class="inst-suggest-text">
              <strong>All Institutions</strong>
              <small>View writings across all campuses (<?= (int)$total_all_pieces ?> pieces)</small>
            </div>
            <span class="inst-suggest-badge"><?= (int)$total_all_pieces ?> pieces</span>
          </div>

          <?php foreach ($all_institutions as $code => $inst):
            $is_cur = ($current_inst && strcasecmp($current_inst['code'], $code) === 0);
            $dot_c = $inst['color'] ?? '#3a86ff';
          ?>
            <div class="inst-suggest-item <?= $is_cur ? 'selected' : '' ?>" data-code="<?= esc_attr($code) ?>" data-name="<?= esc_attr(strtolower($inst['name'] . ' ' . $code)) ?>" data-display="<?= esc_attr($inst['name']) ?>">
              <span class="inst-suggest-dot" style="background:<?= esc_attr($dot_c) ?>"></span>
              <div class="inst-suggest-text">
                <strong><?= esc_html($inst['name']) ?></strong>
                <small>Campus code: <?= esc_html($code) ?></small>
              </div>
              <span class="inst-suggest-badge"><?= (int)$inst['published_count'] ?> pieces</span>
            </div>
          <?php endforeach; ?>
          <div class="inst-suggest-empty" id="instSuggestEmpty" style="display:none;">No matching institution found.</div>
        </div>
      </div>
    </div>
  </div>

  <?php if (!$current_inst): ?>
    <!-- ── OVERVIEW: INSTITUTIONS SHOWCASE CARDS ────────────────── -->
    <section style="padding: 20px 0 0;">
      <h2 style="font-size:clamp(1.6rem, 3vw, 2.4rem); margin-bottom: 8px;">Explore by Campus</h2>
      <p class="lead" style="margin-top:0; margin-bottom: 24px;">Click an institution to read the creative writing, articles, and essays of its students.</p>

      <div class="inst-cards-grid">
        <?php foreach ($all_institutions as $code => $inst):
          $card_color = $inst['color'] ?? '#3a86ff';
          $initial = mb_strtoupper(mb_substr($inst['name'], 0, 1));
          $words = preg_split('/\s+/', $inst['name']);
          if (count($words) > 1) {
            $initial = mb_strtoupper(mb_substr($words[0], 0, 1) . mb_substr($words[1], 0, 1));
          }
        ?>
          <a class="inst-card" href="<?= esc_url(function_exists('awis_institution_url') ? awis_institution_url($code) : 'institution/' . urlencode($code)) ?>" style="--card-color:<?= esc_attr($card_color) ?>" data-inst-code="<?= esc_attr($code) ?>">
            <div class="inst-card-top-bar"></div>
            <div>
              <div class="inst-card-header">
                <div class="inst-avatar"><?= esc_html($initial) ?></div>
                <span class="inst-code-pill"><?= esc_html($code) ?></span>
              </div>
              <h3 style="margin-top:16px"><?= esc_html($inst['name']) ?></h3>
              <?php if (!empty($inst['latest_piece'])): ?>
                <p class="inst-card-snippet" style="margin-top:14px">“<?= esc_html($inst['latest_piece']) ?>”</p>
              <?php endif; ?>
            </div>
            <div class="inst-card-footer">
              <span class="inst-card-count">
                <b><?= (int)$inst['published_count'] ?></b> published writings
              </span>
              <span class="inst-card-arrow">
                View writings <span aria-hidden="true">→</span>
              </span>
            </div>
          </a>
        <?php endforeach; ?>
      </div>
    </section>
  <?php endif; ?>

  <!-- ── SEARCH & CATEGORY FILTER TOOLS ────────────────────────── -->
  <div class="inst-tools">
    <div class="inst-search-box">
      <svg class="inst-search-icon" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
      <input type="search" class="inst-search-input" id="instSearch" placeholder="Search writings, student authors..." aria-label="Search writings">
    </div>

    <div class="inst-cat-chips" role="group" aria-label="Filter by writing category">
      <button type="button" class="inst-cat-chip active" data-cat="all">All kinds</button>
      <button type="button" class="inst-cat-chip" data-cat="article">Articles</button>
      <button type="button" class="inst-cat-chip" data-cat="essay">Essays</button>
      <button type="button" class="inst-cat-chip" data-cat="poem">Poems</button>
      <button type="button" class="inst-cat-chip" data-cat="story">Stories</button>
    </div>
  </div>

  <!-- ── WRITINGS LIST ─────────────────────────────────────────── -->
  <div class="inst-writings-header">
    <h2 id="writingsHeading">
      <?= $current_inst ? ('Writings from ' . esc_html($current_inst['name'])) : 'All Student Writings' ?>
    </h2>
    <span class="inst-writings-count" id="writingsCount">
      Showing <?= (int)count($submissions) ?> <?= count($submissions) === 1 ? 'piece' : 'pieces' ?>
    </span>
  </div>

  <div id="instPiecesList">
    <?php if (!empty($submissions)): ?>
      <div class="hm-list" id="list">
        <?php
        $i = 0;
        foreach ($submissions as $sp):
          $title     = $sp->title;
          $author    = $sp->student_name;
          $grade     = $sp->class_label . (!empty($sp->institution_name) ? ', ' . $sp->institution_name : '');
          $cat_raw   = $sp->category;
          if (strcasecmp($cat_raw, 'Creative Writing') === 0 || stripos($cat_raw, 'art') !== false) {
              $type = 'Article';
          } elseif (stripos($cat_raw, 'poe') !== false) {
              $type = 'Poem';
          } elseif (stripos($cat_raw, 'stor') !== false) {
              $type = 'Story';
          } elseif (stripos($cat_raw, 'essa') !== false) {
              $type = 'Essay';
          } else {
              $type = 'Article';
          }
          $mins      = max(1, (int) ceil((function_exists('awis_word_count') ? awis_word_count((string)$sp->content) : str_word_count(strip_tags($sp->content))) / 200));
          $excerpt   = wp_trim_words(strip_tags($sp->content), 26);
          $permalink = awis_article_url($sp->title, $sp->public_id, $type);
          $author_url = awis_author_url($author, $sp->student_reg ?? '');
          $inst_code = $sp->institution_code ?: 'INST-A';
          $c         = $inks[$i % count($inks)];
          $i++;
        ?>
          <div class="inst-piece-row" data-inst-code="<?= esc_attr($inst_code) ?>" data-category="<?= esc_attr(strtolower($type)) ?>">
            <a class="row" href="<?= esc_url($permalink) ?>" data-mood="cozy" style="--c:<?= esc_attr($c) ?>">
              <div class="top">
                <h3><?= esc_html($title) ?></h3>
                <div class="who">
                  <b><?= esc_html($type) ?> by <?= esc_html($author) ?></b>
                  <?= esc_html($grade) ?>, <?= (int)$mins ?> min read
                </div>
              </div>
              <div class="more">
                <div>
                  <p><?= esc_html($excerpt) ?></p>
                </div>
              </div>
            </a>
          </div>
        <?php endforeach; ?>
      </div>

    <?php else: ?>

      <div class="inst-empty-box" id="emptyNotice">
        <span class="inst-empty-icon" aria-hidden="true">✍️</span>
        <h3>No student writings published yet</h3>
        <p>
          <?php if ($current_inst): ?>
            Students at <b><?= esc_html($current_inst['name']) ?></b> haven't had any writings published yet. Coordinators review submissions as they arrive.
          <?php else: ?>
            No student writings have been published yet.
          <?php endif; ?>
        </p>
        <div class="inst-empty-actions">
          <a class="btn" href="mycorner">Send your piece</a>
          <?php if ($current_inst): ?>
            <a class="btn ghost" style="color:var(--ink); border-color:var(--ink)" href="institutions">Browse all institutions</a>
          <?php endif; ?>
        </div>
      </div>

    <?php endif; ?>
  </div>

  <!-- ── CTA BANNER ────────────────────────────────────────────── -->
  <section>
    <div class="box">
      <h3>Are you a student at one of our institutions?</h3>
      <p>Whether you write poetry, short stories, essays, or articles, submit your writing through My Corner to have your work reviewed by your coordinator and published in the magazine.</p>
      <div style="display:flex; gap:12px; flex-wrap:wrap">
        <a class="btn" href="mycorner">Go to My Corner</a>
        <a class="btn ghost" style="color:var(--ink); border-color:var(--ink)" href="guidelines">Read submission guidelines</a>
      </div>
    </div>
  </section>

</main>

<script>
(function() {
  const instSearchInput = document.getElementById('instSearchInput');
  const instSearchClear = document.getElementById('instSearchClear');
  const instSuggestMenu = document.getElementById('instSuggestMenu');
  const suggestItems    = document.querySelectorAll('.inst-suggest-item');
  const suggestEmpty    = document.getElementById('instSuggestEmpty');
  const pieceRows       = document.querySelectorAll('.inst-piece-row');
  const countEl         = document.getElementById('writingsCount');
  const searchIn        = document.getElementById('instSearch');
  const catChips        = document.querySelectorAll('.inst-cat-chip');

  let activeCat   = 'all';
  let searchQuery = '';

  // Suggestions search & filter
  function filterSuggestions(query) {
    query = (query || '').toLowerCase().trim();
    let matches = 0;
    suggestItems.forEach(item => {
      const code = item.getAttribute('data-code');
      const name = (item.getAttribute('data-name') || '').toLowerCase();
      if (code === 'all') {
        item.style.display = (!query || query === 'all') ? 'flex' : 'none';
        if (item.style.display === 'flex') matches++;
      } else {
        if (!query || name.includes(query)) {
          item.style.display = 'flex';
          matches++;
        } else {
          item.style.display = 'none';
        }
      }
    });
    if (suggestEmpty) {
      suggestEmpty.style.display = matches === 0 ? 'block' : 'none';
    }
  }

  if (instSearchInput && instSuggestMenu) {
    instSearchInput.addEventListener('focus', function() {
      filterSuggestions(this.value);
      instSuggestMenu.style.display = 'block';
    });

    instSearchInput.addEventListener('input', function() {
      filterSuggestions(this.value);
      instSuggestMenu.style.display = 'block';
      if (instSearchClear) {
        instSearchClear.style.display = this.value.trim() ? 'inline-grid' : 'none';
      }
    });

    instSearchInput.addEventListener('keydown', function(e) {
      if (e.key === 'Escape') {
        instSuggestMenu.style.display = 'none';
      } else if (e.key === 'Enter') {
        e.preventDefault();
        const first = Array.from(suggestItems).find(i => i.style.display !== 'none');
        if (first) {
          first.click();
        }
      }
    });
  }

  suggestItems.forEach(item => {
    item.addEventListener('click', function(e) {
      e.stopPropagation();
      const code = this.getAttribute('data-code');
      const display = this.getAttribute('data-display') || '';
      if (instSearchInput) {
        instSearchInput.value = (code === 'all') ? '' : display;
      }
      if (instSearchClear) {
        instSearchClear.style.display = (code === 'all') ? 'none' : 'inline-grid';
      }
      if (instSuggestMenu) {
        instSuggestMenu.style.display = 'none';
      }
      selectInstitution(code);
    });
  });

  if (instSearchClear) {
    instSearchClear.addEventListener('click', function(e) {
      e.stopPropagation();
      if (instSearchInput) instSearchInput.value = '';
      this.style.display = 'none';
      if (instSuggestMenu) instSuggestMenu.style.display = 'none';
      selectInstitution('all');
    });
  }

  document.addEventListener('click', function(e) {
    if (!e.target.closest('#selectorSection') && instSuggestMenu) {
      instSuggestMenu.style.display = 'none';
    }
  });

  // Switch institution
  function selectInstitution(code) {
    const targetUrl = code === 'all' ? 'institutions' : ('institution/' + encodeURIComponent(code));
    window.location.href = targetUrl;
  }

  // Filter handler for bottom writings search & category chips
  function filterPieces() {
    let visible = 0;
    const query = searchQuery.toLowerCase().trim();

    pieceRows.forEach(row => {
      const rowCat  = (row.getAttribute('data-category') || '').toLowerCase();
      const rowText = row.textContent.toLowerCase();

      // Check category match
      let catMatch = (activeCat === 'all' || rowCat.includes(activeCat) || activeCat.includes(rowCat));

      // Check search match
      let searchMatch = !query || rowText.includes(query);

      if (catMatch && searchMatch) {
        row.style.display = '';
        visible++;
      } else {
        row.style.display = 'none';
      }
    });

    if (countEl) {
      countEl.textContent = 'Showing ' + visible + ' ' + (visible === 1 ? 'piece' : 'pieces');
    }
  }

  // Bottom search input event
  if (searchIn) {
    searchIn.addEventListener('input', function() {
      searchQuery = this.value;
      filterPieces();
    });
  }

  // Category chips
  catChips.forEach(chip => {
    chip.addEventListener('click', function() {
      catChips.forEach(c => c.classList.remove('active'));
      this.classList.add('active');
      activeCat = this.getAttribute('data-cat') || 'all';
      filterPieces();
    });
  });
})();
</script>

<?php get_footer(); ?>
