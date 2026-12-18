<?php
// ================= SHARED SETTINGS AND CONTENT =================
// Edit your school details and all sample content in this one file.
$schoolName = "awis blog";
$siteName   = "Insights";

// ── Absolute URLs to site root and theme (auto-matches localhost & live server) ─
(function() {
    global $themeUrl, $siteUrl;

    $is_ssl = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (!empty($_SERVER['HTTP_X_FORWARDED_PROTO']) && strtolower($_SERVER['HTTP_X_FORWARDED_PROTO']) === 'https')
        || (!empty($_SERVER['HTTP_X_FORWARDED_SSL']) && strtolower($_SERVER['HTTP_X_FORWARDED_SSL']) === 'on')
        || (!empty($_SERVER['HTTP_CF_VISITOR']) && strpos($_SERVER['HTTP_CF_VISITOR'], 'https') !== false)
        || (!empty($_SERVER['SERVER_PORT']) && (int)$_SERVER['SERVER_PORT'] === 443);
    $scheme = $is_ssl ? 'https://' : 'http://';
    $host   = $_SERVER['HTTP_HOST'] ?? 'localhost';

    $theme_dir = rtrim(str_replace('\\', '/', realpath(dirname(__DIR__)) ?: dirname(__DIR__)), '/');
    $wp_dir    = rtrim(str_replace('\\', '/', realpath(dirname(__DIR__, 2)) ?: dirname(__DIR__, 2)), '/');
    $doc_root  = isset($_SERVER['DOCUMENT_ROOT']) ? rtrim(str_replace('\\', '/', realpath($_SERVER['DOCUMENT_ROOT']) ?: $_SERVER['DOCUMENT_ROOT']), '/') : '';

    $subfolder = '';
    if ($doc_root !== '' && strpos($wp_dir, $doc_root) === 0) {
        $subfolder = trim(substr($wp_dir, strlen($doc_root)), '/');
    } elseif (!empty($_SERVER['SCRIPT_NAME'])) {
        $sn = str_replace('\\', '/', $_SERVER['SCRIPT_NAME']);
        $subfolder = trim(preg_replace('#/(wp-admin|wp-content|wp-includes|[^/]+\.php).*$#i', '', $sn), '/');
    }

    $detected_site  = rtrim($scheme . $host . ($subfolder !== '' ? '/' . $subfolder : ''), '/');
    $detected_theme = $detected_site . '/wp-content/themes/' . basename($theme_dir);

    // If WordPress defined WP_HOME or home_url() matches current host, prefer it:
    if (function_exists('home_url') && defined('ABSPATH')) {
        $wp_home = rtrim(home_url(), '/');
        $wp_host = parse_url($wp_home, PHP_URL_HOST);
        if (!empty($wp_host) && strcasecmp($wp_host, $host) === 0) {
            $siteUrl  = $wp_home;
            $themeUrl = function_exists('get_template_directory_uri') ? rtrim(get_template_directory_uri(), '/') : $detected_theme;
            return;
        }
    }

    $siteUrl  = $detected_site;
    $themeUrl = $detected_theme;
})();

$stats = [["120+","pieces published"],["64","young writers"],["12","grades writing"]];

// Replace with database rows later. "mood" drives the filter buttons.
$articles = [
  ["type"=>"Poem",  "title"=>"The Last Bench",           "author"=>"Aisha R.",   "grade"=>"Grade 9",  "mins"=>1, "slug"=>"the-last-bench",         "mood"=>"cozy missing", "excerpt"=>"The window keeps the rain for us, and the last bench keeps our names."],
  ["type"=>"Story", "title"=>"The Day the Bell Forgot",  "author"=>"Rohan M.",   "grade"=>"Grade 7",  "mins"=>5, "slug"=>"day-the-bell-forgot",    "mood"=>"funny",        "excerpt"=>"Nobody noticed at first. Then the whole school listened to the quiet."],
  ["type"=>"Poem",  "title"=>"Monsoon Arithmetic",       "author"=>"Meera S.",   "grade"=>"Grade 10", "mins"=>1, "slug"=>"monsoon-arithmetic",     "mood"=>"rainy funny",  "excerpt"=>"Add the puddles, subtract the shoes, and what is left is laughter."],
  ["type"=>"Essay", "title"=>"Why I Still Read Paper",   "author"=>"Joel T.",    "grade"=>"Grade 11", "mins"=>4, "slug"=>"why-i-still-read-paper", "mood"=>"cozy",         "excerpt"=>"A screen can hold a library. A book can hold a Tuesday afternoon."],
  ["type"=>"Poem",  "title"=>"Ammachi's Kitchen",        "author"=>"Nandana P.", "grade"=>"Grade 8",  "mins"=>1, "slug"=>"ammachis-kitchen",       "mood"=>"cozy missing", "excerpt"=>"Steam writes her name on the glass and I read it every morning."],
  ["type"=>"Essay", "title"=>"Dear Next Year's Me",      "author"=>"Farhan K.",  "grade"=>"Grade 12", "mins"=>3, "slug"=>"dear-next-years-me",     "mood"=>"brave",        "excerpt"=>"I hope you still laugh at the same bad jokes. I hope you remember the bus."],
  ["type"=>"Story", "title"=>"Seat 14B",                 "author"=>"Diya V.",    "grade"=>"Grade 6",  "mins"=>6, "slug"=>"seat-14b",               "mood"=>"brave",        "excerpt"=>"The old lady next to me had a suitcase full of maps and no destination."],
  ["type"=>"Poem",  "title"=>"Rain on the Tin Roof",     "author"=>"Gopika S.",  "grade"=>"Grade 9",  "mins"=>1, "slug"=>"rain-on-the-tin-roof",   "mood"=>"rainy cozy",   "excerpt"=>"Ten thousand small drums, and none of them out of tune."],
  ["type"=>"Essay", "title"=>"In Defence of Being Late", "author"=>"Tara N.",    "grade"=>"Grade 10", "mins"=>4, "slug"=>"in-defence-of-being-late","mood"=>"funny brave",  "excerpt"=>"Some of the best things I have seen were on the long way round."],
];
$moods = ["all"=>"Anything","cozy"=>"Cozy","funny"=>"Funny","brave"=>"Brave","missing"=>"Missing home","rainy"=>"Rainy day"];
$inks  = ["#ff5d8f","#ffb703","#3a86ff","#06d6a0","#9b5de5"];

$kinds = [
  ["Articles","article","Clear thoughts, real insights and thoughtful perspectives.","#4ea8de","18"],
  ["Essays","essay","Your opinion, argued well. Make us think again.","#ff9aa2","31"],
  ["Poems","poem","Short lines that say a lot. Rhymed or free, anything goes.","#ffb703","38"],
  ["Stories","story","Invented worlds, funny mishaps and honest endings.","#8ecae6","27"],
];
$voices = [
  ["Seeing my name in print made me want to write every day.","Aisha R.","Grade 9"],
  ["I thought my story was too silly. The editors said silly is a gift.","Rohan M.","Grade 7"],
  ["My grandmother read my poem aloud to the whole street.","Nandana P.","Grade 8"],
];
$steps = [["Write it","Any length, any style.Type it straight into My Corner."],["Send it","Give it to your teacher-editor or use the form."],["Polish it","An editor reads it with you and suggests small changes."],["See it published","Your piece goes live and may be printed in the magazine."]];
$faq = [
  ["Who can write for the site?","Every student, from the youngest class to the oldest. You do not need to be the best writer in your class."],
  ["Can I write in my own language?","Yes. Poems and stories in Malayalam, Hindi, Arabic and other languages are welcome. Add a short English summary if you can."],
  ["How long should my piece be?","Poems can be a few lines. Stories and essays work best between 300 and 1,200 words."],
  ["How long until it is published?","Usually one to two weeks, after an editor has read it with you."],
];


function e($s){ return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
if (!function_exists('esc_url')) {
    function esc_url($url) { return htmlspecialchars((string)$url, ENT_QUOTES, 'UTF-8'); }
}
if (!function_exists('esc_html')) {
    function esc_html($text) { return htmlspecialchars((string)$text, ENT_QUOTES, 'UTF-8'); }
}
if (!function_exists('esc_attr')) {
    function esc_attr($text) { return htmlspecialchars((string)$text, ENT_QUOTES, 'UTF-8'); }
}
if (!function_exists('sanitize_text_field')) {
    function sanitize_text_field($str) {
        $str = (string)$str;
        $filtered = strip_tags($str);
        $filtered = preg_replace('/[\r\n\t ]+/', ' ', $filtered);
        return trim($filtered);
    }
}
if (!function_exists('sanitize_textarea_field')) {
    function sanitize_textarea_field($str) {
        $str = (string)$str;
        return trim(strip_tags($str));
    }
}
if (!function_exists('sanitize_email')) {
    function sanitize_email($email) {
        $email = (string)$email;
        return filter_var($email, FILTER_SANITIZE_EMAIL);
    }
}
if (!function_exists('sanitize_title')) {
    function sanitize_title($title) {
        $title = (string)$title;
        $title = strip_tags($title);
        $title = preg_replace('/[^\p{L}\p{Nd}\-_]+/u', '-', $title);
        $title = trim($title, '-');
        return strtolower($title);
    }
}
if (!function_exists('wp_strip_all_tags')) {
    function wp_strip_all_tags($text) {
        return trim(strip_tags((string)$text));
    }
}
if (!function_exists('home_url')) {
    function home_url($path = '') {
        global $siteUrl;
        $base = rtrim($siteUrl ?? '', '/');
        $path = (string)$path;
        if ($path === '' || $path === '/') {
            return $base . '/';
        }
        return $base . '/' . ltrim($path, '/');
    }
}
if (!function_exists('get_template_directory_uri')) {
    function get_template_directory_uri() {
        global $themeUrl;
        return rtrim($themeUrl ?? '', '/');
    }
}
if (!function_exists('wp_kses')) {
    function wp_kses($string, $allowed_html = []) {
        $tags = '';
        if (is_array($allowed_html)) {
            foreach (array_keys($allowed_html) as $tag) {
                $tags .= '<' . $tag . '>';
            }
        }
        return strip_tags((string)$string, $tags);
    }
}
if (!function_exists('wp_kses_post')) {
    function wp_kses_post($string) {
        return strip_tags((string)$string, '<p><br><strong><em><a><ul><ol><li><blockquote><h1><h2><h3><h4><h5><h6><hr><code><pre><img>');
    }
}
function pic($seed,$w,$h){ return "https://picsum.photos/seed/".rawurlencode($seed)."/$w/$h"; }

// One article row in the reading list (used on the home, read and category pages).
function render_row($a, $i){
  global $inks; $c = $inks[$i % count($inks)]; ?>
  <a class="row" href="article/<?= e($a["slug"]) ?>" data-mood="<?= e($a["mood"]) ?>" style="--c:<?= $c ?>">
    <div class="top">
      <h3><?= e($a["title"]) ?></h3>
      <div class="who"><b><?= e($a["type"]) ?> by <?= e($a["author"]) ?></b><?= e($a["grade"]) ?>, <?= (int)$a["mins"] ?> min read</div>
    </div>
    <div class="more"><div><p><?= e($a["excerpt"]) ?></p></div></div>
  </a>
<?php }


// ================= FULL TEXT OF EACH PIECE =================
// Key = the piece's slug. Leave a blank line between paragraphs or stanzas.
$bodies = [];
$bodies['the-last-bench'] = <<<TXT
The window keeps the rain for us,
and the last bench keeps our names,
carved small, the way you write
when you are afraid of being caught
and more afraid of being forgotten.

We sat there through the exams,
through the long jokes and the short lunches,
and nobody told us
that a bench can be a country.

Now the bell rings for other people.
But if you pass the back row,
put your hand flat on the wood.
It is still warm.
TXT;
$bodies['day-the-bell-forgot'] = <<<TXT
Nobody noticed at first. The clock on the wall said 9:00, the corridor said 9:00, and the hundred and forty students of Class Seven said nothing at all, because they were busy being exactly where they were supposed to be.

Then Mr. Anand looked up from his register. “Has anyone heard the bell?” he asked. We looked at each other. We had not. For the first time in our school lives, nothing was telling us what to do next.

So we did what students do when time stops. We listened. The ceiling fans, the chalk, a crow arguing on the roof, someone's stomach. It was the loudest quiet I have ever heard. By the time the bell finally rang, forty minutes late, nobody wanted to leave.
TXT;
$bodies['monsoon-arithmetic'] = <<<TXT
Add the puddles,
subtract the shoes,
and what is left is laughter.

Multiply the umbrellas
by the number of friends
who did not bring one.

Divide the road
into islands,
and jump.

The answer, ma'am,
is a wet notebook
and a very good day.
TXT;
$bodies['why-i-still-read-paper'] = <<<TXT
A screen can hold a library. A book can hold a Tuesday afternoon. I have both, and I know which one I remember.

When I read on my phone, the story arrives politely and leaves the same way. When I read a paper book, it comes with a smell, a weight, a coffee ring from a stranger, and a pencil note in the margin that says “Yes!” I like knowing someone else was here before me.

I am not against screens. I wrote this essay on one. But if you are looking for a place where nothing buzzes, nothing is on sale and nobody is watching you read, try a page. It will wait for you as long as you need.
TXT;
$bodies['ammachis-kitchen'] = <<<TXT
Steam writes her name on the glass
and I read it every morning.

The pressure cooker sings
two notes, always the same,
and the whole house
stands up to listen.

She does not measure.
She says the salt knows,
the rice knows,
the hands know.

I am learning slowly
that recipes are only
a way of remembering
someone who is still here.
TXT;
$bodies['dear-next-years-me'] = <<<TXT
Dear Next Year's Me,

I hope you still laugh at the same bad jokes. I hope you remember the bus, the one that was always late and always full, and the way we pretended to hate it.

Right now I am scared of the exams, of the future, and of the question “So, what do you want to be?” I do not know yet. I hope you know a little more, and I hope you are kind about how little I knew.

Please keep the notebook. Please call the people we promised to call. And if you are reading this on a hard day, remember that I believed in you before you had any proof.

Yours, a year too early,
Farhan
TXT;
$bodies['seat-14b'] = <<<TXT
The old lady next to me on the flight had a suitcase full of maps and no destination. She told me this before we had even taken off, as if it were perfectly normal, like telling someone your name.

“I collect places I have not been,” she said, unfolding a map of a city I had never heard of. “Ask me anything about it.” So I asked where to eat, and she described a tiny café with blue chairs and a cat called Monday. I could almost taste the tea.

When we landed, she handed me the map. “Now you have been there,” she said. I still have it in my school bag. I have never visited that city, but I know exactly which chair to sit in.
TXT;
$bodies['rain-on-the-tin-roof'] = <<<TXT
Ten thousand small drums,
and none of them out of tune.

The roof is a stage tonight.
The rain is a band
that never asks for applause.

Inside, we stop talking.
Even the dog lifts his head
to hear the whole sky
practising its one long song.
TXT;
$bodies['in-defence-of-being-late'] = <<<TXT
Some of the best things I have seen were on the long way round. A line of ants carrying a petal like a flag. A shopkeeper teaching his daughter to count by tapping the scale. The exact second the streetlights came on.

I am not saying you should miss the bell on purpose. I am saying that the person who is always early has never met the stray dog who walks you to the gate.

Being late has taught me that the day is not a straight line from home to school. It is a map with small, secret doors. If you are never late, you will never find them. My teacher would like me to add that I should still leave ten minutes earlier. She is right. But I will not stop looking.
TXT;

// The "Poem of the week" on the home page
$poemOfWeek = ["type"=>"Poem","title"=>"Waiting for the Bell","author"=>"A Grade 8 student","grade"=>"Grade 8","mins"=>1,"slug"=>"poem-of-the-week","mood"=>"cozy","excerpt"=>"We were told the sky is far, but it sat on our school roof every afternoon."];
$bodies['poem-of-the-week'] = <<<TXT
We were told the sky is far,
but it sat on our school roof
every afternoon,
waiting for the bell.

It watched us line up,
count off, copy the board,
and when we ran out
it ran out with us,
a hundred small kites
tied to nothing.
TXT;


// Contact details shown in the footer and on the contact page
$contact = [
  "address" => "Markaz AWIS, Kerala",
  "email"   => "blog@awis.example",
  "phone"   => "+91 00000 00000",
  "hours"   => "Mon to Fri, 9 am to 4 pm",
];


// ================= AUTHOR PROFILES =================
// Key = the author name exactly as written in $articles. "bio" is optional.
// Photo: save a picture as images/authors/<name-in-lowercase-with-dashes>.jpg
// (for example images/authors/aisha-r.jpg). Without a photo, a coloured initial is shown.
$authors = [
  "Aisha R."   => ["bio" => "Loves rainy afternoons, back-row benches and poems short enough to fit on a bookmark."],
  "Rohan M."   => ["bio" => "Collects funny school moments and turns them into stories. Believes every bell has a secret."],
  "Meera S."   => ["bio" => "Writes about monsoon days, maths homework and the small joys in between."],
  "Joel T."    => ["bio" => "A proud paperback reader who writes essays about books, libraries and quiet places."],
  "Nandana P." => ["bio" => "Writes about family, food and the stories grandmothers tell without noticing."],
  "Farhan K."  => ["bio" => "Plans to write a letter to himself every year. Always asks the big questions."],
  "Diya V."    => ["bio" => "Loves maps, journeys and people who have a story ready for every stranger."],
  "Gopika S."  => ["bio" => "Listens to the rain and writes down what it says."],
  "Tara N."    => ["bio" => "Often late, never bored. Writes about the long way round."],
];

// ── ERP connection ───────────────────────────────────────────────────────────
define('ERP_MODE', 'direct');
// define('ERP_BASE_URL', 'http://localhost/erp-api/index.php');
// define('ERP_API_KEY', 'awis-local-7f3c9e1b84d26a5f0c4e8b3d91a7e62f');
define('ERP_OFFLINE_GRACE_HOURS', 24);