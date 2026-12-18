<?php
/**
 * Database-backed comment system for AWIS Blog.
 *
 * Comments are stored in the MySQL database: `wp_awis_comments`.
 */

if (!defined('ABSPATH')) {
    $wp_load = dirname(__DIR__, 4) . '/wp-load.php';
    if (file_exists($wp_load)) {
        require_once $wp_load;
    }
}

/** Ensure comments table exists */
function awis_ensure_comments_table(): void
{
    global $wpdb;
    if (!$wpdb) return;

    static $checked = false;
    if ($checked) return;
    $checked = true;

    $table = $wpdb->prefix . 'awis_comments';
    if ($wpdb->get_var("SHOW TABLES LIKE '{$table}'") !== $table) {
        $charset = $wpdb->get_charset_collate();
        $wpdb->query("CREATE TABLE IF NOT EXISTS `{$table}` (
          `id` VARCHAR(32) NOT NULL PRIMARY KEY,
          `post_id` BIGINT NOT NULL,
          `post_title` VARCHAR(255) DEFAULT '',
          `author_name` VARCHAR(191) DEFAULT '',
          `name` VARCHAR(191) NOT NULL,
          `type` VARCHAR(50) DEFAULT 'reader',
          `text` TEXT NOT NULL,
          `time` VARCHAR(50) NOT NULL,
          `approved` TINYINT(1) DEFAULT 1,
          `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
          INDEX `idx_post_id` (`post_id`),
          INDEX `idx_author_name` (`author_name`)
        ) $charset;");
    }
}

/**
 * Return all approved comments for a given post ID, newest first.
 */
function awis_comments_for_post(int $post_id): array
{
    global $wpdb;
    if (!$wpdb) return [];
    awis_ensure_comments_table();

    $table = $wpdb->prefix . 'awis_comments';
    $rows = $wpdb->get_results($wpdb->prepare(
        "SELECT * FROM {$table} WHERE post_id = %d AND approved = 1 ORDER BY created_at DESC, id DESC",
        $post_id
    ), ARRAY_A);

    return is_array($rows) ? $rows : [];
}

/**
 * Return all approved comments for articles written by a given student name.
 * Used in My Corner so the student can see reader reactions.
 */
function awis_comments_for_student(string $student_name): array
{
    global $wpdb;
    if (!$wpdb) return [];
    awis_ensure_comments_table();

    $student_name = trim($student_name);
    if ($student_name === '') return [];

    $table = $wpdb->prefix . 'awis_comments';
    $rows = $wpdb->get_results($wpdb->prepare(
        "SELECT * FROM {$table} WHERE author_name = %s AND approved = 1 ORDER BY created_at DESC, id DESC",
        $student_name
    ), ARRAY_A);

    return is_array($rows) ? $rows : [];
}

/**
 * Append a new comment into the database. Returns the comment id on success, null on failure.
 *
 * @param int    $post_id      WordPress post ID / Submission ID
 * @param string $author_name  Student name (article author, for My Corner lookup)
 * @param string $commenter    Display name of the commenter
 * @param string $text         Comment body
 * @param string $post_title   Article title (stored for display in My Corner)
 * @param string $type         'reader' | 'student'
 */
function awis_add_comment(int $post_id, string $author_name, string $commenter, string $text, string $post_title = '', string $type = 'reader'): ?string
{
    global $wpdb;
    if (!$wpdb) return null;
    awis_ensure_comments_table();

    $text      = trim(strip_tags($text));
    $commenter = trim(strip_tags($commenter));
    if ($text === '' || $commenter === '' || mb_strlen($text) < 2) {
        return null;
    }

    $id = bin2hex(random_bytes(8));
    $table = $wpdb->prefix . 'awis_comments';
    $now_mysql = current_time('mysql');
    $now_iso = $now_mysql;

    $ok = $wpdb->insert(
        $table,
        [
            'id'          => $id,
            'post_id'     => $post_id,
            'post_title'  => substr($post_title, 0, 255),
            'author_name' => substr($author_name, 0, 191),
            'name'        => substr($commenter, 0, 191),
            'type'        => substr($type, 0, 50),
            'text'        => mb_substr($text, 0, 1000),
            'time'        => $now_iso,
            'approved'    => 1,
            'created_at'  => $now_mysql,
        ],
        ['%s', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%s']
    );

    return $ok ? $id : null;
}
