<?php
// Small helpers for the forms (submit, contact, subscribe).
if (session_status() === PHP_SESSION_NONE) session_start();

function csrf_token(){
  if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(16));
  return $_SESSION['csrf'];
}
function csrf_ok(){
  return isset($_POST['csrf'], $_SESSION['csrf']) && hash_equals($_SESSION['csrf'], (string)$_POST['csrf']);
}
// Unslash and normalize quotes across all inputs
function unslash_value($val){
  if (is_array($val)) {
    return array_map('unslash_value', $val);
  }
  $str = (string)$val;
  if (function_exists('wp_unslash')) {
    $str = wp_unslash($str);
  } else {
    $str = stripslashes($str);
  }
  return preg_replace('/\\\\+([\'"])/', '$1', $str);
}

// Read one trimmed text field from the form, cut to a maximum length.
function field($key, $max = 200){
  $val = (string)($_POST[$key] ?? '');
  $val = unslash_value($val);
  return mb_substr(trim($val), 0, $max);
}
// Save subscriber or contact message directly in the database
function save_record($file, array $record){
  global $wpdb;
  if (!$wpdb) {
    if (!defined('ABSPATH')) {
      $wp_load = dirname(__DIR__, 4) . '/wp-load.php';
      if (file_exists($wp_load)) require_once $wp_load;
    }
  }
  if (!$wpdb) return false;

  $now = current_time('mysql');

  if (strpos((string)$file, 'subscriber') !== false) {
    $table = $wpdb->prefix . 'awis_subscribers';
    $email = sanitize_email($record['email'] ?? '');
    if (!$email) return false;
    return (bool) $wpdb->replace($table, [
      'email'      => $email,
      'created_at' => $now,
    ], ['%s', '%s']);
  }

  if (strpos((string)$file, 'message') !== false) {
    $table = $wpdb->prefix . 'awis_messages';
    return (bool) $wpdb->insert($table, [
      'name'       => substr(sanitize_text_field($record['name'] ?? ''), 0, 191),
      'email'      => substr(sanitize_email($record['email'] ?? ''), 0, 191),
      'subject'    => substr(sanitize_text_field($record['subject'] ?? ''), 0, 191),
      'message'    => (string) ($record['message'] ?? ''),
      'created_at' => $now,
    ], ['%s', '%s', '%s', '%s', '%s']);
  }

  return true;
}

/** Check if a text string contains rich HTML elements */
function awis_is_html(string $text): bool {
    return strpos($text, '<p>') !== false
        || strpos($text, '<p ') !== false
        || strpos($text, '<div') !== false
        || strpos($text, '<img') !== false
        || strpos($text, '<figure') !== false
        || strpos($text, '<h2') !== false
        || strpos($text, '<h3') !== false
        || strpos($text, '<ul>') !== false
        || strpos($text, '<ol>') !== false
        || strpos($text, '<blockquote') !== false;
}

/** Sanitize rich HTML content allowing safe article styling and inline images */
function awis_clean_html(string $html): string {
    if (trim($html) === '') return '';

    // Strip magic quotes / accumulated slashes before quotes
    if (function_exists('wp_unslash')) {
        $html = wp_unslash($html);
    }
    $html = preg_replace('/\\\\+([\'"])/', '$1', $html);
    // Strip ProseMirror / TipTap editor artifact attributes
    $html = preg_replace('/\s*data-pm-[a-z0-9_-]+=(?:"[^"]*"|\'[^\']*\'|[^\s>]+)/i', '', $html);

    // Strip scripts, styles, and iframes along with their inner content
    $clean = preg_replace('#<(script|style|iframe)[^>]*>.*?</\1>#is', '', $html);
    $allowed_tags = '<p><br><strong><b><em><i><u><s><h2><h3><h4><blockquote><ul><ol><li><hr><figure><figcaption><img><a><div><span>';
    $clean = strip_tags($clean, $allowed_tags);

    // Strip inline script handlers (onerror, onload, onclick, etc.)
    $clean = preg_replace('/\s+on[a-z]+\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]*)/i', '', $clean);
    // Strip javascript: URLs
    $clean = preg_replace('/(href|src)\s*=\s*["\']\s*javascript:[^"\']*["\']/i', '', $clean);
    // Strip contenteditable attributes
    $clean = preg_replace('/\s+contenteditable=(?:"[^"]*"|\'[^\']*\'|[^\s>]+)/i', '', $clean);
    // Keep only safe font-size and text-align in style attributes; strip font-family, line-height, and unsafe CSS
    $clean = preg_replace_callback('/\s*style\s*=\s*(["\'])(.*?)\1/is', function ($m) {
        $decl = $m[2];
        $kept = [];
        if (preg_match('/(?:^|;)\s*font-size\s*:\s*([0-9]+(?:\.[0-9]+)?(?:px|rem|em))\s*(?:;|$)/i', $decl, $fm)) {
            $kept[] = 'font-size:' . strtolower($fm[1]);
        }
        if (preg_match('/(?:^|;)\s*text-align\s*:\s*(left|center|right|justify)\s*(?:;|$)/i', $decl, $am)) {
            $kept[] = 'text-align:' . strtolower($am[1]);
        }
        return $kept ? ' style="' . implode(';', $kept) . '"' : '';
    }, $clean);

    // Parse into DOMDocument for structural sanitization
    if (class_exists('DOMDocument') && (strpos($clean, '<figure') !== false || strpos($clean, '<h') !== false)) {
        $dom = new DOMDocument();
        libxml_use_internal_errors(true);
        $loaded = $dom->loadHTML('<?xml encoding="UTF-8"><div id="awis-clean-root">' . $clean . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
        libxml_clear_errors();

        if ($loaded) {
            $root = $dom->getElementById('awis-clean-root');
            if ($root) {
                $xpath = new DOMXPath($dom);

                // 1. Un-nest any <figure> mistakenly placed inside <h1-6>
                $figs = $xpath->query('.//h1//figure | .//h2//figure | .//h3//figure | .//h4//figure | .//h5//figure | .//h6//figure', $root);
                if ($figs) {
                    foreach ($figs as $fig) {
                        $h = $fig->parentNode;
                        while ($h && !preg_match('/^h[1-6]$/i', $h->nodeName) && $h !== $root) {
                            $h = $h->parentNode;
                        }
                        if ($h && preg_match('/^h[1-6]$/i', $h->nodeName)) {
                            if ($h->nextSibling) {
                                $h->parentNode->insertBefore($fig, $h->nextSibling);
                            } else {
                                $h->parentNode->appendChild($fig);
                            }
                        }
                    }
                }

                // 2. Remove empty headings (e.g. <h2><br></h2> or <h2></h2>)
                $headings = $xpath->query('.//h1 | .//h2 | .//h3 | .//h4 | .//h5 | .//h6', $root);
                if ($headings) {
                    foreach ($headings as $h) {
                        $text = trim(str_replace(["\xc2\xa0", '&nbsp;'], ' ', $h->textContent));
                        if ($text === '') {
                            $h->parentNode->removeChild($h);
                        }
                    }
                }

                // Save sanitized HTML
                $out = '';
                foreach ($root->childNodes as $child) {
                    $out .= $dom->saveHTML($child);
                }
                if ($out !== '') {
                    $clean = $out;
                }
            }
        }
    }

    // Normalize line endings without altering the author's typed line breaks or spacing
    $clean = str_replace(["\r\n", "\r"], "\n", $clean);

    return $clean;
}
