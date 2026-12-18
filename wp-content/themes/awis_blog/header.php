<?php
/**
 * Standard WordPress Header Template
 */
require_once __DIR__ . '/includes/config.php';
if (!function_exists('is_student_logged_in') && file_exists(__DIR__ . '/includes/auth.php')) {
    require_once __DIR__ . '/includes/auth.php';
}
if (!function_exists('current_coordinator') && file_exists(__DIR__ . '/includes/coordinator-auth.php')) {
    require_once __DIR__ . '/includes/coordinator-auth.php';
}

$active    = $active ?? '';
$cur       = fn($k) => $active === $k ? ' aria-current="page"' : '';
$_stu      = function_exists('current_student') ? current_student() : null;
$_coord    = function_exists('current_coordinator') ? current_coordinator() : null;
$_site     = function_exists('home_url') ? home_url() : ($siteUrl ?? '');
$theme_uri = function_exists('get_template_directory_uri') ? get_template_directory_uri() : ($themeUrl ?? '');
$site_name = function_exists('get_bloginfo') ? get_bloginfo('name') : ($siteName ?? 'AWIS Blog');
$charset   = function_exists('get_bloginfo') ? get_bloginfo('charset') : 'utf-8';

$_initial = function ($name, $fallback) {
    $name = trim((string) $name);
    if ($name === '') return $fallback;
    return function_exists('mb_substr') ? mb_strtoupper(mb_substr($name, 0, 1)) : strtoupper(substr($name, 0, 1));
};

if (empty($pageTitle)) {
    $pageTitle = function_exists('wp_get_document_title') ? wp_get_document_title() : $site_name;
}
?>
<!DOCTYPE html>
<html <?php if (function_exists('language_attributes')) language_attributes(); else echo 'lang="en"'; ?>>
<head>
<meta charset="<?= esc_attr($charset) ?>">
<meta name="viewport" content="width=device-width, initial-scale=1">
<base href="<?= esc_url(rtrim($_site, '/')) ?>/">
<title><?= esc_html($pageTitle) ?></title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<!-- Inter Tight + Inter for header/home; Noto Sans Malayalam for Malayalam typography; Unbounded, DM Sans, Instrument Serif for pages -->
<link href="https://fonts.googleapis.com/css2?family=Inter+Tight:wght@500;600;700;800&family=Inter:wght@400;500;600;700&family=Noto+Sans+Malayalam:wght@400;500;600;700;800&family=Unbounded:wght@200..900&family=DM+Sans:wght@400;500;700&family=Instrument+Serif:ital@0;1&display=swap" rel="stylesheet">
<link rel="stylesheet" href="<?= esc_url($theme_uri) ?>/assets/style.css?v=<?= file_exists(__DIR__ . '/assets/style.css') ? filemtime(__DIR__ . '/assets/style.css') : time() ?>">
<style>
/* =====================================================
   HEADER — matches the home page
   Headings: Inter Tight · Body: Inter · Malayalam: Noto Sans Malayalam
   ===================================================== */
html{scroll-padding-top:96px}

.site-header{
  --hd-ink:#0b0b0c;
  --hd-mute:#55565b;
  --hd-line:#e7e7e9;
  --hd-accent:#1a5387;
  --hd-accent-dk:#134066;
  --hd-head:'Inter Tight','Noto Sans Malayalam','Inter',system-ui,sans-serif;
  --hd-body:'Inter','Noto Sans Malayalam',system-ui,sans-serif;
  position:sticky;top:0;z-index:500;display:block;padding:0;
  background:rgba(255,255,255,.94);
  -webkit-backdrop-filter:saturate(1.4) blur(12px);backdrop-filter:saturate(1.4) blur(12px);
  border-bottom:1px solid transparent;
  font-family:var(--hd-body);
  transition:border-color .2s,box-shadow .2s,transform .28s cubic-bezier(.16,1,.3,1);
  will-change:transform;
}
.site-header.scrolled{border-bottom-color:var(--hd-line);box-shadow:0 8px 24px rgba(11,11,12,.06)}
.site-header.header-hidden:not(.menu-open){transform:translateY(-100%)}
.site-header .bar{display:flex;align-items:center;justify-content:space-between;gap:24px;min-height:78px}
.site-header :focus-visible{outline:2px solid var(--hd-accent);outline-offset:3px;border-radius:8px}

/* logo */
.site-header .brand{display:inline-flex;align-items:center;text-decoration:none}
.site-header .brand-logo{display:block;width:auto;height:52px;max-width:min(270px,48vw);object-fit:contain}

/* menu */
.site-header .menu{display:flex;align-items:center;gap:2px}
.site-header .menu a{position:relative;display:inline-flex;align-items:center;min-height:44px;padding:10px 14px;border-radius:999px;font:500 15px/1.2 var(--hd-body);color:var(--hd-ink);text-decoration:none;transition:color .2s}
.site-header .menu a:not(.pill)::after{content:"";position:absolute;left:14px;right:14px;bottom:6px;height:2px;border-radius:2px;background:var(--hd-accent);transform:scaleX(0);transform-origin:left;transition:transform .25s}
.site-header .menu a:not(.pill):hover{color:var(--hd-accent)}
.site-header .menu a:not(.pill):hover::after,
.site-header .menu a[aria-current="page"]::after{transform:scaleX(1)}
.site-header .menu a[aria-current="page"]{font-weight:600;color:var(--hd-ink)}

/* pills */
.site-header .menu .pill{margin-left:14px;gap:8px;padding:12px 22px;background:var(--hd-ink);color:#fff;font-weight:600;transition:background .2s,transform .2s,box-shadow .2s}
.site-header .menu .pill:hover{background:var(--hd-accent);color:#fff;transform:translateY(-2px);box-shadow:0 8px 20px rgba(26,83,135,.25)}
.site-header .menu .pill .pill-arrow{display:inline-block;transition:transform .2s}
.site-header .menu .pill:hover .pill-arrow{transform:translateX(3px)}

/* login / my-corner / review variants */
.site-header .menu .pill-login{background:var(--hd-ink)}
.site-header .menu .pill-corner{gap:10px;padding:7px 20px 7px 8px;background:var(--hd-accent)}
.site-header .menu .pill-corner:hover{background:var(--hd-accent-dk);box-shadow:0 8px 20px rgba(26,83,135,.3)}
.site-header .menu .pill-review{gap:10px;padding:7px 20px 7px 8px;background:#0f7b5f}
.site-header .menu .pill-review:hover{background:#0b6049;box-shadow:0 8px 20px rgba(15,123,95,.3)}
.stu-avatar{flex:none;width:30px;height:30px;border-radius:50%;display:inline-grid;place-items:center;background:rgba(255,255,255,.2);border:1.5px solid rgba(255,255,255,.7);color:#fff;font:700 13px/1 var(--hd-head);letter-spacing:0}

/* phone menu button */
.menu-btn{display:none;position:relative;flex:none;width:44px;height:44px;border:none;border-radius:8px;background:transparent;padding:0;cursor:pointer;box-shadow:none;outline:none;-webkit-tap-highlight-color:transparent;transition:transform .15s ease,opacity .2s ease}
.menu-btn:hover{background:transparent;opacity:.85}
.menu-btn:active{transform:scale(.92)}
.menu-btn .bars,.menu-btn .bars::before,.menu-btn .bars::after{position:absolute;height:2.5px;border-radius:99px;background:var(--hd-accent,#1a5387);transition:transform .28s cubic-bezier(.16,1,.3,1),background .2s ease,opacity .2s ease}
.menu-btn .bars{top:50%;left:9px;right:9px;margin-top:-1.25px}
.menu-btn .bars::before,.menu-btn .bars::after{content:"";left:0;right:0}
.menu-btn .bars::before{top:-7.5px}
.menu-btn .bars::after{top:7.5px}
.menu-btn[aria-expanded="true"] .bars{background:transparent}
.menu-btn[aria-expanded="true"] .bars::before{transform:translateY(7.5px) rotate(45deg);background:var(--hd-accent,#1a5387)}
.menu-btn[aria-expanded="true"] .bars::after{transform:translateY(-7.5px) rotate(-45deg);background:var(--hd-accent,#1a5387)}
.sr{position:absolute;width:1px;height:1px;overflow:hidden;clip:rect(0 0 0 0);white-space:nowrap}

@media (max-width:900px){
  .site-header .bar{min-height:70px}
  .site-header .brand-logo{height:44px;max-width:60vw}
  .menu-btn{display:block}
  .site-header .menu{position:absolute;top:100%;left:0;right:0;flex-direction:column;align-items:stretch;gap:0;padding:8px clamp(20px,4vw,56px) 26px;background:#fff;border-bottom:1px solid var(--hd-line);box-shadow:0 18px 30px rgba(11,11,12,.08);opacity:0;visibility:hidden;transform:translateY(-8px);transition:opacity .2s,transform .2s,visibility .2s}
  .site-header .menu.open{opacity:1;visibility:visible;transform:none}
  .site-header .menu a{padding:18px 4px;border-radius:0;border-bottom:1px solid var(--hd-line);font:700 22px/1.2 var(--hd-head);letter-spacing:-.02em}
  .site-header .menu a:not(.pill)::after{left:4px;right:auto;width:40px;bottom:10px}
  .site-header .menu .pill{justify-content:center;margin:20px 0 0;border-bottom:0;border-radius:999px;font:600 17px/1.2 var(--hd-body);letter-spacing:0}
}
@media (prefers-reduced-motion:reduce){.site-header,.site-header *{transition:none!important}}
</style>
<?php if (function_exists('wp_head')) wp_head(); ?>
</head>
<body id="top" <?php if (function_exists('body_class')) body_class(); ?>>
<?php if (function_exists('wp_body_open')) wp_body_open(); ?>

<header class="site-header" id="siteHeader">
  <div class="wrap bar">
    <a class="brand" href="<?= esc_url($_site) ?>/" aria-label="<?= esc_attr($site_name) ?> home">
      <img class="brand-logo" src="<?= esc_url($theme_uri) ?>/images/markaz-awis-logo.png" alt="<?= esc_attr($site_name) ?>">
    </a>

    <button class="menu-btn" type="button" aria-expanded="false" aria-controls="menu">
      <span class="sr">Menu</span><span class="bars" aria-hidden="true"></span>
    </button>

    <div class="menu" id="menu" role="navigation" aria-label="Main">
      <a href="read"<?= $cur('read') ?>>Read</a>
      <a href="category"<?= $cur('category') ?>>Categories</a>
      <a href="institutions"<?= $cur('institution') ?>>Institutions</a>
      <a href="about"<?= $cur('about') ?>>About</a>
      <?php if (function_exists('is_student_logged_in') && is_student_logged_in()): ?>
        <a class="pill pill-corner" href="mycorner">
          <span class="stu-avatar" aria-hidden="true"><?= esc_html($_initial($_stu['name'] ?? '', 'S')) ?></span>
          My Corner
        </a>
      <?php elseif (!empty($_coord)): ?>
        <a class="pill pill-review" href="review">
          <span class="stu-avatar" aria-hidden="true"><?= esc_html($_initial($_coord['name'] ?? '', 'C')) ?></span>
          Review Submissions
        </a>
      <?php else: ?>
        <a class="pill pill-login" href="login">Login <span class="pill-arrow" aria-hidden="true">→</span></a>
      <?php endif; ?>
    </div>
  </div>
</header>

<script>
(function () {
  const header = document.getElementById('siteHeader');
  if (!header) return;
  const btn  = header.querySelector('.menu-btn');
  const menu = document.getElementById('menu');

  let lastScrollY = window.scrollY || 0;
  let ticking = false;

  const onScroll = () => {
    const currentScrollY = window.scrollY || 0;
    const isMenuOpen = menu && menu.classList.contains('open');

    header.classList.toggle('scrolled', currentScrollY > 8);

    if (window.innerWidth <= 900) {
      if (isMenuOpen || currentScrollY <= 12) {
        header.classList.remove('header-hidden');
      } else if (currentScrollY > lastScrollY && currentScrollY > 70) {
        header.classList.add('header-hidden');
      } else if (currentScrollY < lastScrollY) {
        header.classList.remove('header-hidden');
      }
    } else {
      header.classList.remove('header-hidden');
    }

    lastScrollY = Math.max(0, currentScrollY);
    ticking = false;
  };

  window.addEventListener('scroll', () => {
    if (!ticking) {
      window.requestAnimationFrame(onScroll);
      ticking = true;
    }
  }, { passive: true });

  onScroll();

  if (btn && menu) {
    const set = open => {
      menu.classList.toggle('open', open);
      header.classList.toggle('menu-open', open);
      btn.setAttribute('aria-expanded', open);
      if (open) header.classList.remove('header-hidden');
    };
    btn.addEventListener('click', () => set(btn.getAttribute('aria-expanded') !== 'true'));
    menu.addEventListener('click', e => { if (e.target.closest('a')) set(false); });
    document.addEventListener('keydown', e => { if (e.key === 'Escape') set(false); });
    document.addEventListener('click', e => { if (!header.contains(e.target)) set(false); });
    matchMedia('(min-width:901px)').addEventListener('change', () => {
      set(false);
      header.classList.remove('header-hidden');
    });
  }
})();
</script>