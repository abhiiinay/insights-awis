<?php
/**
 * Standard WordPress Footer Template
 */
// get_footer() runs inside a function, so pull the page's variables in from the global scope.
global $siteName, $schoolName, $active, $scripts;

require_once __DIR__ . '/includes/config.php';
$siteName   = $siteName   ?? 'Insights';
$schoolName = $schoolName ?? 'A';
$active     = $active     ?? '';
$theme_uri  = function_exists('get_template_directory_uri') ? get_template_directory_uri() : ($themeUrl ?? '');
$home_link  = function_exists('home_url') ? home_url('/') : './';

// Contact details
$contact = [
    'address' => 'Karanthur,<br>Kozhikode, Kerala – 673602',
    'email'   => 'awis@markaz.in',
    'phone'   => '+91 907 250 0416',
    'hours'   => 'Mon to Fri, 9 am to 4 pm',
];
$tel = preg_replace('/[^0-9+]/', '', $contact['phone']);
?>
<style>
/* =====================================================
   FOOTER — matches the header and home page
   Headings: Inter Tight · Body: Inter · Accent: rgb(26,83,135)
   ===================================================== */
.site-footer{
  --ft-ink:#0b0b0c;
  --ft-mute:#55565b;
  --ft-soft:#6b6c72;
  --ft-line:#e7e7e9;
  --ft-accent:#1a5387;
  --ft-head:'Inter Tight','Inter',system-ui,sans-serif;
  --ft-body:'Inter',system-ui,sans-serif;
  display:block;padding:0;margin-top:clamp(72px,9vw,120px);
  background:#fff;color:var(--ft-ink);border-top:1px solid var(--ft-line);
  font:400 15px/1.6 var(--ft-body);overflow:hidden;
}
.site-footer.is-home{margin-top:0}
.site-footer *{box-sizing:border-box}
.site-footer :focus-visible{outline:2px solid var(--ft-accent);outline-offset:3px;border-radius:6px}

.f-top{display:grid;grid-template-columns:1.7fr 1fr 1fr 1.3fr;gap:clamp(30px,4vw,64px);padding:72px 0 56px}

/* brand + newsletter */
.f-brand .logo{display:inline-flex;align-items:center;text-decoration:none}
.f-brand .logo img{display:block;width:auto;height:56px;max-width:270px;object-fit:contain}
.f-brand p{max-width:36ch;margin:18px 0 24px;color:var(--ft-mute);font-size:16px}
.f-sub-label{display:block;margin-bottom:10px;font:600 14px/1.4 var(--ft-body);color:var(--ft-ink)}
.f-sub{display:flex;flex-wrap:wrap;gap:8px;max-width:420px}
.f-sub input{flex:1 1 200px;min-width:0;min-height:48px;padding:0 20px;border:1px solid #d4d4d8;border-radius:999px;background:#fff;color:var(--ft-ink);font:15px var(--ft-body)}
.f-sub input::placeholder{color:#8a8b91}
.f-sub input:hover{border-color:#a1a1aa}
.f-sub button{min-height:48px;padding:0 24px;border:1px solid var(--ft-ink);border-radius:999px;background:var(--ft-ink);color:#fff;font:600 15px var(--ft-body);cursor:pointer;transition:background .2s,border-color .2s}
.f-sub button:hover{background:var(--ft-accent);border-color:var(--ft-accent)}

/* link columns */
.site-footer .f-col{display:block}
.f-col h4{margin:0 0 18px;font:600 12px/1.4 var(--ft-body);letter-spacing:.14em;text-transform:uppercase;color:var(--ft-accent)}
.f-col ul{list-style:none;margin:0;padding:0;display:grid;gap:4px}
.f-col a{display:inline-block;padding:4px 0;color:var(--ft-ink);text-decoration:none;font-size:15px;background:linear-gradient(var(--ft-accent),var(--ft-accent)) 0 calc(100% - 2px)/0 2px no-repeat;transition:background-size .25s,color .2s}
.f-col a:hover{color:var(--ft-accent);background-size:100% 2px}
.f-col address{margin:0 0 14px;font-style:normal;color:var(--ft-ink)}
.f-contact{display:grid;gap:6px}
.f-contact a{display:inline-flex;align-items:center;gap:10px;width:max-content;max-width:100%}
.f-contact svg{width:16px;height:16px;flex:none;stroke:var(--ft-soft)}
.f-col .dim{display:block;margin-top:8px;font-size:14px;color:var(--ft-soft)}

/* bottom bar */
.f-bottom{display:flex;flex-wrap:wrap;justify-content:space-between;align-items:center;gap:16px 30px;padding:22px 0;border-top:1px solid var(--ft-line);font-size:14px;color:var(--ft-mute)}
.f-links{display:flex;flex-wrap:wrap;align-items:center;gap:8px 24px}
.f-links a{color:var(--ft-mute);text-decoration:none;transition:color .2s}
.f-links a:hover{color:var(--ft-accent)}
.f-links .totop{display:inline-flex;align-items:center;gap:8px;min-height:40px;padding:0 16px;border:1px solid #d4d4d8;border-radius:999px;font-weight:600;color:var(--ft-ink);transition:background .2s,border-color .2s,color .2s}
.f-links .totop:hover{background:var(--ft-ink);border-color:var(--ft-ink);color:#fff}

/* oversized wordmark */
.f-mark{padding-top:8px;margin-bottom:-.08em;font:800 clamp(4rem,19vw,17rem)/.8 var(--ft-head);letter-spacing:-.06em;text-align:center;white-space:nowrap;color:#eef3f8;user-select:none}

@media (max-width:980px){
  .f-top{grid-template-columns:1fr 1fr}
  .f-brand{grid-column:1/-1}
}
@media (max-width:560px){
  .f-top{grid-template-columns:1fr 1fr;gap:36px 20px;padding:44px 0 32px}
  .f-brand{grid-column:1/-1}
  .f-col--read{grid-column:1}
  .f-col--students{grid-column:2}
  .f-col--visit{grid-column:1/-1}
  .f-col h4{margin:0 0 14px;font-size:11px}
  .f-col a{font-size:14px;padding:3px 0}
  .f-bottom{flex-direction:column;align-items:flex-start}
}
@media (prefers-reduced-motion:reduce){.site-footer *{transition:none!important}}
</style>

<footer class="site-footer<?= $active === 'home' ? ' is-home' : '' ?>">
  <div class="wrap">
    <div class="f-top">

      <div class="f-brand">
        <a class="logo" href="<?= esc_url($home_link) ?>">
          <img src="<?= esc_url($theme_uri) ?>/images/markaz-awis-logo.png" alt="<?= esc_attr($siteName) ?>">
        </a>
        <p>The student writing magazine of <?= esc_html($schoolName) ?>. Written by students, for everyone.</p>
        <form class="f-sub" action="subscribe" method="post">
          <label class="f-sub-label" for="f-email" style="flex-basis:100%">New writing every Friday</label>
          <input id="f-email" type="email" name="email" placeholder="Your email address" autocomplete="email" required>
          <button type="submit">Subscribe</button>
        </form>
      </div>

      <div class="f-col f-col--read" role="navigation" aria-label="Read">
        <h4>Read</h4>
        <ul>
          <li><a href="read">All pieces</a></li>
          <li><a href="institutions">Institutions</a></li>
          <li><a href="category?type=article">Articles</a></li>
          <li><a href="category?type=essay">Essays</a></li>
          <li><a href="category?type=poem">Poems</a></li>
          <li><a href="category?type=story">Stories</a></li>
        </ul>
      </div>

      <div class="f-col f-col--students" role="navigation" aria-label="For students">
        <h4>For students</h4>
        <ul>
          <li><a href="mycorner">Send your piece</a></li>
          <li><a href="guidelines">Guidelines</a></li>
          <li><a href="about">About us</a></li>
          <li><a href="contact">Contact Us</a></li>
        </ul>
      </div>

      <div class="f-col f-col--visit">
        <h4>Visit us</h4>
        <address><?= function_exists('wp_kses') ? wp_kses($contact['address'], ['br' => []]) : strip_tags($contact['address'], '<br>') ?></address>
        <div class="f-contact">
          <a href="mailto:<?= esc_attr($contact['email']) ?>">
            <svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="5" width="18" height="14" rx="2"/><path d="M3 7l9 6 9-6"/></svg>
            <?= esc_html($contact['email']) ?>
          </a>
          <a href="tel:<?= esc_attr($tel) ?>">
            <svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M22 16.9v3a2 2 0 0 1-2.2 2 19.8 19.8 0 0 1-8.6-3.1 19.5 19.5 0 0 1-6-6A19.8 19.8 0 0 1 2.1 4.2 2 2 0 0 1 4.1 2h3a2 2 0 0 1 2 1.7c.1 1 .4 1.9.7 2.8a2 2 0 0 1-.5 2.1L8 9.9a16 16 0 0 0 6 6l1.3-1.3a2 2 0 0 1 2.1-.4c.9.3 1.8.6 2.8.7a2 2 0 0 1 1.7 2z"/></svg>
            <?= esc_html($contact['phone']) ?>
          </a>
        </div>
        <span class="dim"><?= esc_html($contact['hours']) ?></span>
      </div>
    </div>

    <div class="f-bottom">
      <span>© <?= date('Y') ?> <?= esc_html($schoolName) ?>. Every piece belongs to its author.</span>
      <div class="f-links">
        <a href="guidelines">Guidelines</a>
        <a href="contact">Contact</a>
        <a class="totop" href="#top">Back to top <span aria-hidden="true">↑</span></a>
      </div>
    </div>
  </div>
  <div class="f-mark" aria-hidden="true"><?= esc_html($siteName) ?></div>
</footer>

<?php foreach ((array) ($scripts ?? []) as $js): 
  $js_src = (str_starts_with($js, 'http://') || str_starts_with($js, 'https://') || str_starts_with($js, '/'))
            ? $js
            : $theme_uri . '/' . ltrim($js, '/');
?>
  <script src="<?= esc_url($js_src) ?>"></script>
<?php endforeach; ?>

<script>
(function () {
  var statBlocks = document.querySelectorAll('[data-animate-stats]');
  if (!statBlocks.length) return;

  var prefersReduced = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;

  Array.prototype.forEach.call(statBlocks, function (block) {
    if (prefersReduced) return;
    block.classList.add('js-stats-ready');

    var items = block.querySelectorAll('b[data-target]');
    var animated = false;

    var runCountUp = function () {
      if (animated) return;
      animated = true;
      block.classList.add('is-animated');

      Array.prototype.forEach.call(items, function (el) {
        var target = parseInt(el.getAttribute('data-target'), 10) || 0;
        var suffix = el.getAttribute('data-suffix') || '';
        var duration = 1400;
        var start = null;

        el.textContent = '0' + suffix;

        var step = function (ts) {
          if (!start) start = ts;
          var elapsed = ts - start;
          var progress = Math.min(elapsed / duration, 1);
          var ease = 1 - Math.pow(1 - progress, 3);
          var current = Math.round(ease * target);
          el.textContent = current + suffix;

          if (progress < 1) {
            requestAnimationFrame(step);
          } else {
            el.textContent = target + suffix;
          }
        };
        requestAnimationFrame(step);
      });
    };

    if ('IntersectionObserver' in window) {
      var observer = new IntersectionObserver(function (entries) {
        Array.prototype.forEach.call(entries, function (entry) {
          if (entry.isIntersecting) {
            runCountUp();
            observer.unobserve(block);
          }
        });
      }, { threshold: 0.15 });
      observer.observe(block);
    } else {
      runCountUp();
    }
  });
})();
</script>

<?php if (function_exists('wp_footer')) wp_footer(); ?>
</body>
</html>