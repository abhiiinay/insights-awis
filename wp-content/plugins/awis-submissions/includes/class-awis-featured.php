<?php
/**
 * Featured Writing Management for AWIS Submissions
 *
 * Allows editorial admins to select featured pieces in WP-Admin,
 * feature/unfeature directly from submission detail view,
 * and drag-and-drop to reorder them in the "Featured" sidebar menu.
 */

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Ensure database columns exist on activation / load.
 */
add_action('admin_init', 'awis_ensure_featured_columns');
function awis_ensure_featured_columns(): void {
    global $wpdb;
    $table = $wpdb->prefix . 'awis_submissions';
    if ($wpdb->get_var("SHOW TABLES LIKE '{$table}'") !== $table) {
        return;
    }

    $columns = $wpdb->get_col("DESCRIBE {$table}");
    if (!in_array('is_featured', $columns, true)) {
        $wpdb->query("ALTER TABLE {$table} ADD COLUMN is_featured TINYINT(1) NOT NULL DEFAULT 0 AFTER status");
        $wpdb->query("ALTER TABLE {$table} ADD KEY is_featured (is_featured)");
    }
    if (!in_array('featured_order', $columns, true)) {
        $wpdb->query("ALTER TABLE {$table} ADD COLUMN featured_order INT NOT NULL DEFAULT 0 AFTER is_featured");
        $wpdb->query("ALTER TABLE {$table} ADD KEY featured_order (featured_order)");
    }
}

/**
 * Register top-level "Featured" menu and submenu.
 */
add_action('admin_menu', 'awis_register_featured_admin_menu', 20);
function awis_register_featured_admin_menu(): void {
    if (!current_user_can('awis_review_submissions')) {
        return;
    }

    $feat_count = awis_get_featured_count();
    $bubble = '';
    if ($feat_count > 0) {
        $bubble = sprintf(
            ' <span class="awaiting-mod" style="background-color:#f59e0b; color:#fff;"><span class="pending-count">%s</span></span>',
            number_format_i18n($feat_count)
        );
    }

    // 1. Top-level menu in WP sidebar (position 29, right after Unpublished)
    add_menu_page(
        __('Featured Writing', 'awis-submissions'),
        __('Featured', 'awis-submissions') . $bubble,
        'awis_review_submissions',
        'awis-featured-submissions',
        'awis_render_featured_submissions_page',
        'dashicons-star-filled',
        29
    );

    // 2. Also register under Student Writing submenu for easy access
    add_submenu_page(
        'awis-submissions',
        __('Featured writing', 'awis-submissions'),
        __('Featured writing', 'awis-submissions'),
        'awis_review_submissions',
        'awis-featured-submissions',
        'awis_render_featured_submissions_page'
    );
}

/**
 * Get count of currently featured pieces.
 */
function awis_get_featured_count(): int {
    global $wpdb;
    $table = $wpdb->prefix . 'awis_submissions';
    if ($wpdb->get_var("SHOW TABLES LIKE '{$table}'") !== $table) {
        return 0;
    }
    return (int) $wpdb->get_var("SELECT COUNT(*) FROM {$table} WHERE status = 'Published' AND is_featured = 1 AND featured_order > 0");
}

/**
 * Check if a submission is actively featured (has active order > 0).
 */
function awis_is_submission_featured(string $public_id): bool {
    global $wpdb;
    $table = $wpdb->prefix . 'awis_submissions';
    $val = $wpdb->get_var($wpdb->prepare(
        "SELECT is_featured FROM {$table} WHERE public_id = %s",
        $public_id
    ));
    return ((int) $val) === 1;
}

/**
 * Get the 1-based active featured rank/position of a submission.
 */
function awis_get_submission_featured_position(string $public_id): int {
    $featured = awis_get_featured_submissions();
    foreach ($featured as $idx => $f) {
        if ($f->public_id === $public_id) {
            return $idx + 1;
        }
    }
    return 0;
}

/**
 * Get all active featured submissions in their current order (featured_order > 0).
 */
function awis_get_featured_submissions(int $limit = 0): array {
    global $wpdb;
    $table = $wpdb->prefix . 'awis_submissions';
    if ($wpdb->get_var("SHOW TABLES LIKE '{$table}'") !== $table) {
        return [];
    }

    $limit_sql = ($limit > 0) ? $wpdb->prepare("LIMIT %d", $limit) : '';
    $sql = "SELECT * FROM {$table} WHERE status = 'Published' AND is_featured = 1 AND featured_order > 0 ORDER BY featured_order ASC, COALESCE(published_at, created_at) DESC {$limit_sql}";
    $rows = $wpdb->get_results($sql);

    return is_array($rows) ? $rows : [];
}

/**
 * Get marked featured pieces that are waiting in the drop box (is_featured = 1 AND featured_order = 0).
 * These are candidate pieces marked in student writing or returned from the active list.
 */
function awis_get_marked_featured_candidates(): array {
    global $wpdb;
    $table = $wpdb->prefix . 'awis_submissions';
    if ($wpdb->get_var("SHOW TABLES LIKE '{$table}'") !== $table) {
        return [];
    }

    $sql = "SELECT id, public_id, title, student_name, category, class_label, published_at, created_at 
            FROM {$table} 
            WHERE status = 'Published' AND is_featured = 1 AND (featured_order = 0 OR featured_order IS NULL)
            ORDER BY COALESCE(published_at, created_at) DESC";
    $rows = $wpdb->get_results($sql);

    return is_array($rows) ? $rows : [];
}

/**
 * Mark a submission as featured or unfeatured, with optional explicit order.
 *
 * @param string   $public_id  Submission public ID.
 * @param bool     $featured   True to feature/mark, false to unmark.
 * @param int|null $order      If specified, sets featured_order directly (e.g. 0 for waiting drop box).
 */
function awis_set_submission_featured(string $public_id, bool $featured, ?int $order = null): bool {
    global $wpdb;
    $table = $wpdb->prefix . 'awis_submissions';
    $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$table} WHERE public_id = %s", $public_id));
    if (!$row) {
        return false;
    }

    if ($featured) {
        if ($order !== null) {
            $new_order = $order;
        } else {
            // Place at the end of active order
            $max_order = (int) $wpdb->get_var("SELECT MAX(featured_order) FROM {$table} WHERE is_featured = 1 AND featured_order > 0");
            $new_order = $max_order + 1;
        }

        $wpdb->update(
            $table,
            [
                'is_featured'    => 1,
                'featured_order' => $new_order,
                'updated_at'     => current_time('mysql'),
            ],
            ['id' => $row->id],
            ['%d', '%d', '%s'],
            ['%d']
        );
    } else {
        $wpdb->update(
            $table,
            [
                'is_featured'    => 0,
                'featured_order' => 0,
                'updated_at'     => current_time('mysql'),
            ],
            ['id' => $row->id],
            ['%d', '%d', '%s'],
            ['%d']
        );
    }

    awis_reindex_featured_order();
    return true;
}

/**
 * Re-index active featured pieces so their order values are cleanly 1, 2, 3...
 */
function awis_reindex_featured_order(): void {
    global $wpdb;
    $table = $wpdb->prefix . 'awis_submissions';
    $rows = $wpdb->get_results("SELECT id FROM {$table} WHERE is_featured = 1 AND featured_order > 0 AND status = 'Published' ORDER BY featured_order ASC, COALESCE(published_at, created_at) DESC");
    $pos = 1;
    foreach ($rows as $r) {
        $wpdb->update($table, ['featured_order' => $pos], ['id' => $r->id], ['%d'], ['%d']);
        $pos++;
    }
}

/**
 * Update featured order from an array of public_ids (e.g. from drag & drop).
 */
function awis_update_featured_order(array $ordered_public_ids): bool {
    global $wpdb;
    $table = $wpdb->prefix . 'awis_submissions';

    $pos = 1;
    foreach ($ordered_public_ids as $pid) {
        $pid = sanitize_text_field($pid);
        if ($pid === '') continue;
        $wpdb->update(
            $table,
            [
                'is_featured'    => 1,
                'featured_order' => $pos,
                'updated_at'     => current_time('mysql'),
            ],
            ['public_id' => $pid],
            ['%d', '%d', '%s'],
            ['%s']
        );
        $pos++;
    }

    return true;
}

/**
 * Get featured pieces formatted for the frontend (used by index.php).
 * Returns only explicitly featured pieces if any are set, and only
 * falls back to recent published pieces if zero pieces are featured.
 */
function awis_get_featured_pieces(int $limit = 3): array {
    $featured_subs = awis_get_featured_submissions($limit);
    $pieces = [];

    foreach ($featured_subs as $s) {
        $timestamp = strtotime($s->published_at ?: $s->created_at);
        $mins = max(1, (int) ceil(str_word_count(strip_tags($s->content)) / 200));
        $excerpt = wp_trim_words(strip_tags($s->content), 70);
        $cat_type = $s->category;
        if (strcasecmp($cat_type, 'Creative Writing') === 0) {
            $cat_type = 'Article';
        }
        $img_url = !empty($s->image_path) ? (function_exists('awis_get_submission_image_url') ? awis_get_submission_image_url($s->image_path) : '') : '';

        $pieces[] = [
            'id'             => $s->id,
            'public_id'      => $s->public_id,
            'title'          => $s->title,
            'author'         => $s->student_name,
            'grade'          => $s->class_label,
            'institution'    => $s->institution_name,
            'type'           => $cat_type,
            'date_day'       => date('d', $timestamp),
            'date_month'     => date('M', $timestamp),
            'timestamp'      => $timestamp,
            'url'            => function_exists('awis_article_url') ? awis_article_url($s->title, $s->public_id, $cat_type) : '#',
            'excerpt'        => $excerpt,
            'content'        => (string) ($s->content ?? ''),
            'mins'           => $mins,
            'mood'           => 'cozy',
            'image'          => $img_url,
            'image_url'      => $img_url,
            'is_featured'    => true,
            'featured_order' => (int) ($s->featured_order ?? 0),
        ];
    }

    // Only fallback to recent pieces if ZERO pieces are explicitly featured
    if (empty($pieces) && function_exists('awis_get_recent_published_pieces')) {
        $recent = awis_get_recent_published_pieces($limit);
        foreach ($recent as $r) {
            $r['is_featured'] = false;
            $pieces[] = $r;
        }
    }

    return $pieces;
}

/**
 * Get the currently active featured poem for the homepage "Poem of the week" section.
 *
 * @return object|null Submission object or null.
 */
function awis_get_featured_poem(): ?object {
    global $wpdb;
    $table = $wpdb->prefix . 'awis_submissions';
    if ($wpdb->get_var("SHOW TABLES LIKE '{$table}'") !== $table) {
        return null;
    }

    // 1. Check explicitly saved option
    $saved_pid = get_option('awis_featured_poem_public_id', '');
    if (!empty($saved_pid)) {
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$table} WHERE public_id = %s AND status = 'Published'",
            $saved_pid
        ));
        if ($row) {
            return $row;
        }
    }

    // 2. Check if any published poem is marked as is_featured = 1
    $sql = "SELECT * FROM {$table} 
            WHERE status = 'Published' 
              AND (LOWER(category) = 'poem' OR LOWER(category) = 'poetry')
              AND is_featured = 1
            ORDER BY featured_order ASC, COALESCE(published_at, created_at) DESC
            LIMIT 1";
    $feat_poem = $wpdb->get_row($sql);
    if ($feat_poem) {
        return $feat_poem;
    }

    // 3. Fallback: newest published poem
    $fallback_sql = "SELECT * FROM {$table} 
                     WHERE status = 'Published' 
                       AND (LOWER(category) = 'poem' OR LOWER(category) = 'poetry')
                     ORDER BY COALESCE(published_at, created_at) DESC
                     LIMIT 1";
    return $wpdb->get_row($fallback_sql) ?: null;
}

/**
 * Get published poems for the Featured Poem dropdown (only poems).
 *
 * @return array
 */
function awis_get_featured_poem_candidates(): array {
    global $wpdb;
    $table = $wpdb->prefix . 'awis_submissions';
    if ($wpdb->get_var("SHOW TABLES LIKE '{$table}'") !== $table) {
        return [];
    }

    $sql = "SELECT id, public_id, title, student_name, category, class_label, image_path, content, published_at, created_at, is_featured
            FROM {$table}
            WHERE status = 'Published' 
              AND (LOWER(category) = 'poem' OR LOWER(category) = 'poetry')
            ORDER BY is_featured DESC, COALESCE(published_at, created_at) DESC";
    $rows = $wpdb->get_results($sql);
    return is_array($rows) ? $rows : [];
}

/**
 * Set the featured poem for homepage "Poem of the week".
 */
function awis_set_featured_poem(string $public_id): bool {
    global $wpdb;
    $table = $wpdb->prefix . 'awis_submissions';
    $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$table} WHERE public_id = %s AND status = 'Published'", $public_id));
    if (!$row) {
        return false;
    }

    update_option('awis_featured_poem_public_id', $public_id);
    $wpdb->update($table, ['is_featured' => 1, 'updated_at' => current_time('mysql')], ['public_id' => $public_id], ['%d', '%s'], ['%s']);
    return true;
}

/**
 * Clear the explicitly pinned featured poem for homepage.
 */
function awis_remove_featured_poem(): void {
    delete_option('awis_featured_poem_public_id');
}

/**
 * Generate 2-letter monogram initials from a student/author name.
 */
if (!function_exists('awis_get_initials')) {
    function awis_get_initials(string $name): string {
        $clean = trim(preg_replace('/[^\p{L}\p{N}\s]/u', '', $name));
        if ($clean === '') {
            return 'AW';
        }
        $words = preg_split('/\s+/u', $clean);
        if (count($words) >= 2) {
            return mb_strtoupper(
                mb_substr($words[0], 0, 1, 'UTF-8') . mb_substr($words[1], 0, 1, 'UTF-8'),
                'UTF-8'
            );
        }
        return mb_strtoupper(mb_substr($words[0], 0, 2, 'UTF-8'), 'UTF-8');
    }
}

/**
 * Check if the Featured Authors slider on the homepage is enabled.
 */
if (!function_exists('awis_is_featured_authors_enabled')) {
    function awis_is_featured_authors_enabled(): bool {
        return get_option('awis_featured_authors_enabled', '1') === '1';
    }
}

/**
 * Retrieve all unique student authors with published submissions.
 */
if (!function_exists('awis_get_all_published_authors')) {
    function awis_get_all_published_authors(): array {
        global $wpdb;
        $table = $wpdb->prefix . 'awis_submissions';
        if ($wpdb->get_var("SHOW TABLES LIKE '{$table}'") !== $table) {
            return [];
        }

        $sql = "SELECT student_name, 
                       MAX(student_reg) AS student_reg, 
                       MAX(class_label) AS class_label, 
                       MAX(institution_name) AS institution_name, 
                       COUNT(*) AS total_publications 
                FROM {$table} 
                WHERE status = 'Published' AND student_name IS NOT NULL AND TRIM(student_name) != '' 
                GROUP BY student_name 
                ORDER BY total_publications DESC, student_name ASC";

        $rows = $wpdb->get_results($sql);
        return is_array($rows) ? $rows : [];
    }
}

/**
 * Retrieve active student authors with published works for homepage author slider.
 *
 * @param int  $limit          Maximum number of authors to retrieve.
 * @param bool $ignore_enabled If true, retrieves authors regardless of enabled setting (useful for admin preview).
 * @return array
 */
if (!function_exists('awis_get_featured_authors')) {
    function awis_get_featured_authors(int $limit = 12, bool $ignore_enabled = false): array {
        if (!$ignore_enabled && !awis_is_featured_authors_enabled()) {
            return [];
        }

        global $wpdb;
        $table = $wpdb->prefix . 'awis_submissions';
        if ($wpdb->get_var("SHOW TABLES LIKE '{$table}'") !== $table) {
            return [];
        }

        $mode = get_option('awis_featured_authors_mode', 'auto');
        $custom_names = (array) get_option('awis_featured_authors_custom', []);

        // If in curated/custom mode and specific authors were selected
        if ($mode === 'custom' && !empty($custom_names)) {
            $authors = [];
            foreach ($custom_names as $cname) {
                $cname = sanitize_text_field($cname);
                if ($cname === '') continue;

                $row = $wpdb->get_row($wpdb->prepare(
                    "SELECT student_name, 
                            MAX(student_reg) AS student_reg, 
                            MAX(class_label) AS class_label, 
                            MAX(institution_name) AS institution_name, 
                            COUNT(*) AS total_publications 
                     FROM {$table} 
                     WHERE status = 'Published' AND (student_name = %s OR student_reg = %s)
                     GROUP BY student_name LIMIT 1",
                    $cname,
                    $cname
                ));

                if ($row) {
                    $authors[] = [
                        'name'               => $row->student_name,
                        'reg'                => $row->student_reg,
                        'class'              => $row->class_label ?: 'Student',
                        'institution'        => $row->institution_name ?: '',
                        'total_publications' => (int) $row->total_publications,
                        'url'                => function_exists('awis_author_url') ? awis_author_url($row->student_name, $row->student_reg) : '#',
                    ];
                }
            }
            if (!empty($authors)) {
                return $authors;
            }
        }

        // Default: Auto mode (top published authors)
        $limit = max(1, min(50, $limit));
        $sql = "SELECT student_name, 
                       MAX(student_reg) AS student_reg, 
                       MAX(class_label) AS class_label, 
                       MAX(institution_name) AS institution_name, 
                       COUNT(*) AS total_publications 
                FROM {$table} 
                WHERE status = 'Published' AND student_name IS NOT NULL AND TRIM(student_name) != '' 
                GROUP BY student_name 
                ORDER BY total_publications DESC, MAX(COALESCE(published_at, created_at)) DESC 
                LIMIT {$limit}";

        $rows = $wpdb->get_results($sql);
        if (!is_array($rows)) {
            return [];
        }

        $authors = [];
        foreach ($rows as $r) {
            $authors[] = [
                'name'               => $r->student_name,
                'reg'                => $r->student_reg,
                'class'              => $r->class_label ?: 'Student',
                'institution'        => $r->institution_name ?: '',
                'total_publications' => (int) $r->total_publications,
                'url'                => function_exists('awis_author_url') ? awis_author_url($r->student_name, $r->student_reg) : '#',
            ];
        }

        return $authors;
    }
}

/**
 * Handle AJAX request to reorder featured pieces via drag-and-drop.
 */
add_action('wp_ajax_awis_reorder_featured', 'awis_ajax_reorder_featured');
function awis_ajax_reorder_featured(): void {
    if (!current_user_can('awis_review_submissions')) {
        wp_send_json_error(['message' => __('Permission denied.', 'awis-submissions')], 403);
    }
    check_ajax_referer('awis_featured_nonce', 'nonce');

    $order = isset($_POST['order']) && is_array($_POST['order']) ? array_map('sanitize_text_field', $_POST['order']) : [];
    if (empty($order)) {
        wp_send_json_error(['message' => __('No order data received.', 'awis-submissions')]);
    }

    awis_update_featured_order($order);
    wp_send_json_success(['message' => __('Featured order saved successfully.', 'awis-submissions')]);
}

/**
 * Handle AJAX request to toggle featured status.
 */
add_action('wp_ajax_awis_toggle_featured', 'awis_ajax_toggle_featured');
function awis_ajax_toggle_featured(): void {
    if (!current_user_can('awis_review_submissions')) {
        wp_send_json_error(['message' => __('Permission denied.', 'awis-submissions')], 403);
    }
    check_ajax_referer('awis_featured_nonce', 'nonce');

    $public_id = sanitize_text_field($_POST['public_id'] ?? '');
    $featured  = !empty($_POST['is_featured']);

    if (empty($public_id)) {
        wp_send_json_error(['message' => __('Missing submission ID.', 'awis-submissions')]);
    }

    awis_set_submission_featured($public_id, $featured);
    $pos = awis_get_submission_featured_position($public_id);

    wp_send_json_success([
        'is_featured' => $featured,
        'position'    => $pos,
        'count'       => awis_get_featured_count(),
        'message'     => $featured
            ? sprintf(__('Piece featured successfully at position #%d.', 'awis-submissions'), $pos)
            : __('Piece removed from featured.', 'awis-submissions'),
    ]);
}

/**
 * Handle POST submission for toggling featured status on the detail view or featured page.
 */
add_action('admin_init', 'awis_handle_featured_post_actions');
function awis_handle_featured_post_actions(): void {
    if (!current_user_can('awis_review_submissions')) {
        return;
    }

    // 1. Add piece to active featured from the marked drop box dropdown
    if (isset($_POST['awis_action']) && $_POST['awis_action'] === 'add_featured_piece') {
        check_admin_referer('awis_add_featured');
        $public_id = sanitize_text_field($_POST['add_public_id'] ?? '');
        if (!empty($public_id)) {
            // Move from waiting drop box (featured_order = 0) to active list (featured_order = max + 1)
            awis_set_submission_featured($public_id, true);
            set_transient('awis_featured_notice', [
                'type'    => 'success',
                'message' => __('Piece has been added to Active Featured Writing.', 'awis-submissions'),
            ], 45);
        }
        wp_safe_redirect(admin_url('admin.php?page=awis-featured-submissions'));
        exit;
    }

    // 2. Remove piece from active featured (move to drop box: keep is_featured = 1, set featured_order = 0)
    if (isset($_GET['action']) && ($_GET['action'] === 'unfeature' || $_GET['action'] === 'move_to_dropbox') && isset($_GET['public_id'])) {
        $public_id = sanitize_text_field($_GET['public_id']);
        check_admin_referer('awis_unfeature_' . $public_id);
        
        global $wpdb;
        $table = $wpdb->prefix . 'awis_submissions';
        $wpdb->update(
            $table,
            ['featured_order' => 0, 'updated_at' => current_time('mysql')],
            ['public_id' => $public_id],
            ['%d', '%s'],
            ['%s']
        );
        awis_reindex_featured_order();

        set_transient('awis_featured_notice', [
            'type'    => 'success',
            'message' => __('Piece moved from active featured cards to the Select Piece drop box.', 'awis-submissions'),
        ], 45);
        wp_safe_redirect(admin_url('admin.php?page=awis-featured-submissions'));
        exit;
    }

    // 3. Completely unmark featured (set is_featured = 0, featured_order = 0)
    if (isset($_GET['action']) && $_GET['action'] === 'permanent_unmark' && isset($_GET['public_id'])) {
        $public_id = sanitize_text_field($_GET['public_id']);
        check_admin_referer('awis_unmark_' . $public_id);
        awis_set_submission_featured($public_id, false);
        set_transient('awis_featured_notice', [
            'type'    => 'success',
            'message' => __('Piece completely unfeatured and removed.', 'awis-submissions'),
        ], 45);
        wp_safe_redirect(admin_url('admin.php?page=awis-featured-submissions'));
        exit;
    }

    // 4. Toggle featured in detail view
    if (isset($_POST['awis_action']) && $_POST['awis_action'] === 'toggle_featured' && isset($_POST['public_id'])) {
        $public_id = sanitize_text_field($_POST['public_id']);
        check_admin_referer('awis_featured_toggle_' . $public_id);
        $is_featured = !empty($_POST['is_featured']);
        
        global $wpdb;
        $table = $wpdb->prefix . 'awis_submissions';

        if ($is_featured) {
            $current_order = (int) $wpdb->get_var($wpdb->prepare(
                "SELECT featured_order FROM {$table} WHERE public_id = %s",
                $public_id
            ));
            // If already > 0, keep active position; otherwise add to waiting drop box (featured_order = 0)
            awis_set_submission_featured($public_id, true, $current_order > 0 ? $current_order : 0);
            $msg = __('Piece marked as featured and added to the Featured Drop Box.', 'awis-submissions');
        } else {
            awis_set_submission_featured($public_id, false);
            $msg = __('Piece removed from Featured Writing.', 'awis-submissions');
        }

        set_transient('awis_notice_' . $public_id, [
            'type'    => 'success',
            'message' => $msg,
        ], 45);

        wp_safe_redirect(admin_url('admin.php?page=awis-submission&id=' . urlencode($public_id)));
        exit;
    }

    // 5. Set featured poem for homepage "Poem of the week"
    if (isset($_POST['awis_action']) && $_POST['awis_action'] === 'set_featured_poem') {
        check_admin_referer('awis_set_featured_poem');
        $public_id = sanitize_text_field($_POST['featured_poem_public_id'] ?? '');
        if (!empty($public_id)) {
            awis_set_featured_poem($public_id);
            set_transient('awis_featured_notice', [
                'type'    => 'success',
                'message' => __('Featured Poem updated successfully! It is now active as Poem of the Week on the homepage.', 'awis-submissions'),
            ], 45);
        }
        wp_safe_redirect(admin_url('admin.php?page=awis-featured-submissions'));
        exit;
    }

    // 6. Reset / clear featured poem
    if (isset($_GET['action']) && $_GET['action'] === 'clear_featured_poem') {
        check_admin_referer('awis_clear_featured_poem');
        awis_remove_featured_poem();
        set_transient('awis_featured_notice', [
            'type'    => 'success',
            'message' => __('Featured Poem selection cleared. Homepage will automatically display the latest published poem.', 'awis-submissions'),
        ], 45);
        wp_safe_redirect(admin_url('admin.php?page=awis-featured-submissions'));
        exit;
    }

    // 7. Save Featured Authors Settings (Enable/Disable & Mode)
    if (isset($_POST['awis_action']) && $_POST['awis_action'] === 'save_featured_authors_settings') {
        check_admin_referer('awis_save_featured_authors');
        $enabled = !empty($_POST['awis_featured_authors_enabled']) ? '1' : '0';
        $mode = sanitize_key($_POST['awis_featured_authors_mode'] ?? 'auto');
        if (!in_array($mode, ['auto', 'custom'], true)) {
            $mode = 'auto';
        }

        update_option('awis_featured_authors_enabled', $enabled);
        update_option('awis_featured_authors_mode', $mode);

        $status_msg = ($enabled === '1')
            ? __('Featured Authors slider is ENABLED on homepage.', 'awis-submissions')
            : __('Featured Authors slider is DISABLED (hidden from homepage).', 'awis-submissions');

        set_transient('awis_featured_notice', [
            'type'    => 'success',
            'message' => sprintf(__('Author Slider settings saved: %s', 'awis-submissions'), $status_msg),
        ], 45);

        wp_safe_redirect(admin_url('admin.php?page=awis-featured-submissions#awis-featured-authors-box'));
        exit;
    }

    // 8. Add Curated Featured Author
    if (isset($_POST['awis_action']) && $_POST['awis_action'] === 'add_featured_author') {
        check_admin_referer('awis_add_featured_author');
        $author_name = sanitize_text_field(wp_unslash($_POST['author_name'] ?? ''));
        if (!empty($author_name)) {
            $custom = (array) get_option('awis_featured_authors_custom', []);
            if (!in_array($author_name, $custom, true)) {
                $custom[] = $author_name;
                update_option('awis_featured_authors_custom', array_values($custom));
            }
            update_option('awis_featured_authors_mode', 'custom');

            set_transient('awis_featured_notice', [
                'type'    => 'success',
                'message' => sprintf(__('Author "%s" added to Featured Authors slider (Mode switched to Curated).', 'awis-submissions'), esc_html($author_name)),
            ], 45);
        }
        wp_safe_redirect(admin_url('admin.php?page=awis-featured-submissions#awis-featured-authors-box'));
        exit;
    }

    // 9. Remove Curated Featured Author
    if (isset($_GET['action']) && $_GET['action'] === 'remove_featured_author' && isset($_GET['author'])) {
        $author_name = sanitize_text_field(wp_unslash($_GET['author']));
        check_admin_referer('awis_remove_author_' . md5($author_name));

        $custom = (array) get_option('awis_featured_authors_custom', []);
        $custom = array_values(array_filter($custom, function($name) use ($author_name) {
            return $name !== $author_name;
        }));
        update_option('awis_featured_authors_custom', $custom);

        set_transient('awis_featured_notice', [
            'type'    => 'success',
            'message' => sprintf(__('Author "%s" removed from Featured Authors slider.', 'awis-submissions'), esc_html($author_name)),
        ], 45);

        wp_safe_redirect(admin_url('admin.php?page=awis-featured-submissions#awis-featured-authors-box'));
        exit;
    }
}

/**
 * Render the "Featured Writing" management page in WP Admin.
 */
function awis_render_featured_submissions_page(): void {
    if (!current_user_can('awis_review_submissions')) {
        wp_die(esc_html__('Sorry, you are not allowed to access this page.', 'awis-submissions'), 403);
    }

    // Enqueue jQuery UI Sortable and Droppable for drag-and-drop
    wp_enqueue_script('jquery-ui-sortable');
    wp_enqueue_script('jquery-ui-droppable');

    global $wpdb;
    $table = $wpdb->prefix . 'awis_submissions';

    $notice = get_transient('awis_featured_notice');
    if ($notice) {
        delete_transient('awis_featured_notice');
    }

    $featured = awis_get_featured_submissions();

    // Query ONLY published pieces that are marked as featured candidates (waiting in drop box)
    $available = awis_get_marked_featured_candidates();

    // Featured Poem data for Homepage ("Poem of the week")
    $current_featured_poem = awis_get_featured_poem();
    $saved_poem_pid = get_option('awis_featured_poem_public_id', '');
    $poem_candidates = awis_get_featured_poem_candidates();

    // Featured Authors data for Homepage Slider
    $authors_enabled = function_exists('awis_is_featured_authors_enabled') ? awis_is_featured_authors_enabled() : true;
    $authors_mode    = get_option('awis_featured_authors_mode', 'auto');
    $custom_authors  = (array) get_option('awis_featured_authors_custom', []);
    $all_authors     = function_exists('awis_get_all_published_authors') ? awis_get_all_published_authors() : [];
    $active_authors  = function_exists('awis_get_featured_authors') ? awis_get_featured_authors(12, true) : [];

    $nonce = wp_create_nonce('awis_featured_nonce');
    ?>
    <div class="wrap awis-featured-wrap">
        <h1 class="wp-heading-inline">
            <span class="dashicons dashicons-star-filled" style="color:#f59e0b; font-size:28px; width:28px; height:28px; vertical-align:middle; margin-right:4px;"></span>
            <?php esc_html_e('Featured Writing on Homepage', 'awis-submissions'); ?>
        </h1>
        <p class="description" style="font-size:14px; margin:6px 0 16px; color:#50575e;">
            <?php esc_html_e('Manage which pieces appear in the Featured Writing section on the homepage. Drag and drop rows to reorder. Piece #1 is the Main Hero Card; pieces #2 and #3 are the Side Cards.', 'awis-submissions'); ?>
        </p>

        <?php if (!empty($notice)): ?>
            <div class="notice notice-<?php echo esc_attr($notice['type'] ?? 'info'); ?> is-dismissible">
                <p><?php echo esc_html($notice['message'] ?? ''); ?></p>
            </div>
        <?php endif; ?>

        <div id="awis-featured-ajax-alert" style="display:none; margin-bottom:16px;" class="notice notice-success is-dismissible">
            <p id="awis-featured-ajax-msg"></p>
        </div>

        <!-- 1. Top Card: Select Piece from Marked Featured Drop Box -->
        <div class="postbox" style="margin-bottom:24px; border-radius:6px; overflow:hidden;">
            <div class="postbox-header" style="background:#f8fafc; border-bottom:1px solid #e2e8f0; padding:12px 18px; display:flex; justify-content:space-between; align-items:center;">
                <h2 class="hndle" style="font-size:14px; font-weight:600; margin:0; display:flex; align-items:center; gap:8px;">
                    <span class="dashicons dashicons-archive" style="color:#0284c7;"></span>
                    <?php esc_html_e('Select Piece (Marked Featured Drop Box)', 'awis-submissions'); ?>
                    <span class="count" style="font-weight:normal; color:#64748b; font-size:13px;">(<?php echo count($available); ?> waiting)</span>
                </h2>
            </div>
            <div class="inside" style="padding:16px 18px;">
                <?php if (!empty($available)): ?>
                    <form method="post" action="<?php echo esc_url(admin_url('admin.php?page=awis-featured-submissions')); ?>" style="display:flex; flex-wrap:wrap; align-items:center; gap:12px;">
                        <?php wp_nonce_field('awis_add_featured'); ?>
                        <input type="hidden" name="awis_action" value="add_featured_piece">
                        
                        <label for="add_public_id" style="font-weight:600; font-size:13px;">
                            <?php esc_html_e('Select piece:', 'awis-submissions'); ?>
                        </label>
                        <select id="add_public_id" name="add_public_id" style="min-width:360px; max-width:600px; padding:4px 8px; font-size:13px;" required>
                            <option value="">-- <?php esc_html_e('Choose from marked featured pieces...', 'awis-submissions'); ?> --</option>
                            <?php foreach ($available as $av): ?>
                                <option value="<?php echo esc_attr($av->public_id); ?>">
                                    <?php echo esc_html($av->title); ?> — <?php echo esc_html($av->student_name); ?> (<?php echo esc_html($av->category); ?>)
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <button type="submit" class="button button-primary awis-btn-with-icon">
                            <span class="dashicons dashicons-star-filled" aria-hidden="true"></span>
                            <span><?php esc_html_e('Add to Featured', 'awis-submissions'); ?></span>
                        </button>
                    </form>
                <?php else: ?>
                    <p style="margin:0; color:#64748b; font-size:13px; line-height:1.6;">
                        <span class="dashicons dashicons-info" style="color:#0284c7; vertical-align:middle; margin-right:4px;"></span>
                        <?php esc_html_e('No marked pieces waiting in the drop box. All marked pieces are currently active on the homepage, or no pieces have been marked yet.', 'awis-submissions'); ?>
                        <br>
                        <?php echo sprintf(
                            __('To mark a student piece as featured, check the "Feature this piece on homepage" box in <a href="%s">Student Writing</a>, or click Remove on any piece below to return it to this drop box.', 'awis-submissions'),
                            esc_url(admin_url('admin.php?page=awis-submissions'))
                        ); ?>
                    </p>
                <?php endif; ?>
            </div>
        </div>

        <!-- 2. Drag & Drop Reorderable List of Featured Pieces -->
        <div class="postbox" style="border-radius:6px; overflow:hidden;">
            <div class="postbox-header" style="background:#f8fafc; border-bottom:1px solid #e2e8f0; padding:12px 18px; display:flex; justify-content:space-between; align-items:center;">
                <h2 class="hndle" style="font-size:15px; font-weight:700; margin:0; display:flex; align-items:center; gap:8px;">
                    <span class="dashicons dashicons-move" style="color:#64748b;"></span>
                    <?php esc_html_e('Current Featured Order (Drag to Reorder)', 'awis-submissions'); ?>
                    <span class="count" style="font-weight:normal; color:#64748b; font-size:13px;">(<?php echo count($featured); ?>)</span>
                </h2>
                <span id="awis-save-spinner" class="spinner" style="float:none; margin:0;"></span>
            </div>
            <div class="inside" style="padding:0; margin:0;">
                <?php if (!empty($featured)): ?>
                    <ul id="awis-featured-list" class="awis-featured-sortable-list" style="margin:0; padding:0; list-style:none;">
                        <?php 
                        $i = 0;
                        foreach ($featured as $f): 
                            $i++;
                            $img = !empty($f->image_path) ? (function_exists('awis_admin_get_image_url') ? awis_admin_get_image_url($f->image_path) : $f->image_path) : '';
                            $role_tag = '';
                            if ($i === 1) {
                                $role_tag = '<span class="awis-rank-role awis-rank-hero">' . esc_html__('Main Card', 'awis-submissions') . '</span>';
                            } elseif ($i === 2 || $i === 3) {
                                $role_tag = '<span class="awis-rank-role awis-rank-side">' . sprintf(esc_html__('Side Card %d', 'awis-submissions'), $i - 1) . '</span>';
                            } else {
                                $role_tag = '<span class="awis-rank-role awis-rank-queue">' . esc_html__('In Queue', 'awis-submissions') . '</span>';
                            }
                        ?>
                            <li class="awis-featured-item" data-id="<?php echo esc_attr($f->public_id); ?>">
                                <div class="awis-feat-drag-handle" title="<?php esc_attr_e('Drag up or down to reorder', 'awis-submissions'); ?>">
                                    <span class="dashicons dashicons-menu"></span>
                                </div>
                                <div class="awis-feat-rank">
                                    <span class="awis-rank-num">#<?php echo (int) $i; ?></span>
                                    <?php echo $role_tag; ?>
                                </div>
                                <div class="awis-feat-thumb">
                                    <?php if (!empty($img)): ?>
                                        <img src="<?php echo esc_url($img); ?>" alt="<?php echo esc_attr($f->title); ?>">
                                    <?php else: ?>
                                        <div class="awis-feat-thumb-placeholder">
                                            <span class="dashicons dashicons-format-aside"></span>
                                        </div>
                                    <?php endif; ?>
                                </div>
                                <div class="awis-feat-main">
                                    <h3 class="awis-feat-title">
                                        <a href="<?php echo esc_url(admin_url('admin.php?page=awis-submission&id=' . urlencode($f->public_id))); ?>">
                                            <?php echo esc_html($f->title); ?>
                                        </a>
                                    </h3>
                                    <div class="awis-feat-meta">
                                        <span><strong><?php esc_html_e('By:', 'awis-submissions'); ?></strong> <?php echo esc_html($f->student_name); ?> (<?php echo esc_html($f->class_label); ?>)</span>
                                        <span><strong><?php esc_html_e('Category:', 'awis-submissions'); ?></strong> <span class="awis-cat-pill"><?php echo esc_html($f->category); ?></span></span>
                                        <span><strong><?php esc_html_e('Institution:', 'awis-submissions'); ?></strong> <?php echo esc_html($f->institution_name); ?></span>
                                    </div>
                                </div>
                                <div class="awis-feat-actions">
                                    <a href="<?php echo esc_url(admin_url('admin.php?page=awis-submission&id=' . urlencode($f->public_id))); ?>" class="button button-small awis-btn-with-icon" title="<?php esc_attr_e('Open submission detail view', 'awis-submissions'); ?>">
                                        <span class="dashicons dashicons-edit" aria-hidden="true"></span>
                                        <span><?php esc_html_e('Edit', 'awis-submissions'); ?></span>
                                    </a>
                                    <button type="button" 
                                            class="button button-small button-link-delete awis-btn-with-icon awis-open-delete-modal-btn" 
                                            data-id="<?php echo esc_attr($f->public_id); ?>" 
                                            data-title="<?php echo esc_attr($f->title); ?>" 
                                            data-url="<?php echo esc_url(wp_nonce_url(admin_url('admin.php?page=awis-featured-submissions&action=move_to_dropbox&public_id=' . urlencode($f->public_id)), 'awis_unfeature_' . $f->public_id)); ?>" 
                                            data-unmark-url="<?php echo esc_url(wp_nonce_url(admin_url('admin.php?page=awis-featured-submissions&action=permanent_unmark&public_id=' . urlencode($f->public_id)), 'awis_unmark_' . $f->public_id)); ?>"
                                            title="<?php esc_attr_e('Remove from active featured and return to drop box', 'awis-submissions'); ?>">
                                        <span class="dashicons dashicons-trash" aria-hidden="true"></span>
                                        <span><?php esc_html_e('Remove', 'awis-submissions'); ?></span>
                                    </button>
                                </div>
                            </li>
                        <?php endforeach; ?>
                    </ul>

                    <!-- Visual Drag-to-Delete Drop Zone Box -->
                    <div id="awis-feat-dropzone" class="awis-dropzone-box" style="display:none;">
                        <span class="dashicons dashicons-download" style="font-size:24px; width:24px; height:24px; vertical-align:middle; margin-right:6px; color:#ef4444;"></span>
                        <strong><?php esc_html_e('Drop piece here to remove and return to drop box', 'awis-submissions'); ?></strong>
                    </div>
                <?php else: ?>
                    <div style="padding:40px 20px; text-align:center; color:#64748b;">
                        <span class="dashicons dashicons-star-empty" style="font-size:48px; width:48px; height:48px; color:#cbd5e1; margin-bottom:12px;"></span>
                        <h3 style="margin:0 0 8px; color:#334155; font-size:16px;"><?php esc_html_e('No pieces are currently active on homepage', 'awis-submissions'); ?></h3>
                        <p style="margin:0 0 16px; max-width:480px; margin-left:auto; margin-right:auto; font-size:13px;">
                            <?php esc_html_e('Use the drop box above to select marked pieces and add them to active featured cards, or check "Feature this piece on homepage" in Student Writing.', 'awis-submissions'); ?>
                        </p>
                    </div>
                <?php endif; ?>
            </div>
        </div>

        <!-- 3. Featured Poem Section (for Homepage "Poem of the week") -->
        <div class="postbox" style="margin-top:28px; margin-bottom:28px; border-radius:6px; overflow:hidden;">
            <div class="postbox-header" style="background:#f8fafc; border-bottom:1px solid #e2e8f0; padding:12px 18px; display:flex; justify-content:space-between; align-items:center;">
                <h2 class="hndle" style="font-size:15px; font-weight:600; margin:0; display:flex; align-items:center; gap:8px; color:#1e293b;">
                    <span class="dashicons dashicons-format-quote" style="color:#8b5cf6; font-size:20px; width:20px; height:20px;"></span>
                    <span><?php esc_html_e('Featured Poem (Homepage Poem of the Week)', 'awis-submissions'); ?></span>
                </h2>
                <?php if ($current_featured_poem): ?>
                    <span class="awis-rank-role" style="background:#f3e8ff; color:#6b21a8; border:1px solid #e9d5ff;">
                        <?php echo !empty($saved_poem_pid) ? esc_html__('Pinned Featured Poem', 'awis-submissions') : esc_html__('Active (Default Newest)', 'awis-submissions'); ?>
                    </span>
                <?php endif; ?>
            </div>
            <div class="inside" style="padding:18px 20px;">
                <p style="margin:0 0 16px; font-size:13px; color:#64748b; line-height:1.5;">
                    <?php esc_html_e('Select which poem is featured in the "Poem of the week" section on the homepage index. In this drop box, only poems are shown.', 'awis-submissions'); ?>
                </p>

                <!-- Currently Active Featured Poem Preview -->
                <?php if ($current_featured_poem): 
                    $cp_img = !empty($current_featured_poem->image_path) ? (function_exists('awis_admin_get_image_url') ? awis_admin_get_image_url($current_featured_poem->image_path) : $current_featured_poem->image_path) : '';
                    $cp_verse = function_exists('awis_format_verse') ? awis_format_verse($current_featured_poem->content, 4) : wp_trim_words(strip_tags($current_featured_poem->content), 20);
                ?>
                    <div style="display:flex; align-items:flex-start; gap:16px; padding:14px 16px; background:#faf5ff; border:1px solid #e9d5ff; border-radius:6px; margin-bottom:18px;">
                        <div class="awis-feat-thumb" style="width:76px; height:56px; border-radius:4px; overflow:hidden; background:#ede9fe; flex-shrink:0; border:1px solid #ddd6fe;">
                            <?php if (!empty($cp_img)): ?>
                                <img src="<?php echo esc_url($cp_img); ?>" alt="<?php echo esc_attr($current_featured_poem->title); ?>" style="width:100%; height:100%; object-fit:cover; display:block;">
                            <?php else: ?>
                                <div style="width:100%; height:100%; display:flex; align-items:center; justify-content:center; color:#8b5cf6;">
                                    <span class="dashicons dashicons-format-quote" style="font-size:22px; width:22px; height:22px;"></span>
                                </div>
                            <?php endif; ?>
                        </div>
                        <div style="flex:1; min-width:0;">
                            <div style="display:flex; align-items:center; gap:8px; margin-bottom:4px;">
                                <span style="font-size:11px; font-weight:700; text-transform:uppercase; letter-spacing:0.04em; background:#8b5cf6; color:#fff; padding:2px 8px; border-radius:4px;">
                                    <?php esc_html_e('Currently Active on Homepage', 'awis-submissions'); ?>
                                </span>
                                <?php if (!empty($saved_poem_pid)): ?>
                                    <span style="font-size:12px; color:#6b21a8; font-weight:500;">
                                        (<?php esc_html_e('Pinned by Admin', 'awis-submissions'); ?>)
                                    </span>
                                <?php endif; ?>
                            </div>
                            <h4 style="margin:0 0 4px; font-size:15px; font-weight:600; color:#0f172a;">
                                <a href="<?php echo esc_url(admin_url('admin.php?page=awis-submission&id=' . urlencode($current_featured_poem->public_id))); ?>" style="text-decoration:none; color:inherit;">
                                    <?php echo esc_html($current_featured_poem->title); ?>
                                </a>
                            </h4>
                            <div style="font-size:12px; color:#64748b; margin-bottom:6px;">
                                <span><strong><?php esc_html_e('Poet:', 'awis-submissions'); ?></strong> <?php echo esc_html($current_featured_poem->student_name); ?> (<?php echo esc_html($current_featured_poem->class_label); ?>)</span>
                                <span style="margin-left:12px;"><strong><?php esc_html_e('Institution:', 'awis-submissions'); ?></strong> <?php echo esc_html($current_featured_poem->institution_name); ?></span>
                            </div>
                            <?php if (!empty($cp_verse)): ?>
                                <div style="font-size:12px; color:#475569; font-style:italic; background:#fff; padding:6px 10px; border-radius:4px; border-left:3px solid #8b5cf6; max-width:600px; white-space:pre-line;">
                                    <?php echo esc_html($cp_verse); ?>
                                </div>
                            <?php endif; ?>
                        </div>
                        <div style="display:flex; flex-direction:column; gap:6px; flex-shrink:0;">
                            <a href="<?php echo esc_url(admin_url('admin.php?page=awis-submission&id=' . urlencode($current_featured_poem->public_id))); ?>" class="button button-small awis-btn-with-icon">
                                <span class="dashicons dashicons-edit" aria-hidden="true"></span>
                                <span><?php esc_html_e('View', 'awis-submissions'); ?></span>
                            </a>
                            <?php if (!empty($saved_poem_pid)): ?>
                                <a href="<?php echo esc_url(wp_nonce_url(admin_url('admin.php?page=awis-featured-submissions&action=clear_featured_poem'), 'awis_clear_featured_poem')); ?>" class="button button-small button-link-delete awis-btn-with-icon" onclick="return confirm('<?php echo esc_js(__('Clear this pinned poem and return to automatic latest poem?', 'awis-submissions')); ?>');">
                                    <span class="dashicons dashicons-dismiss" aria-hidden="true"></span>
                                    <span><?php esc_html_e('Reset', 'awis-submissions'); ?></span>
                                </a>
                            <?php endif; ?>
                        </div>
                    </div>
                <?php endif; ?>

                <!-- Dropdown Form: Select Featured Poem (Shows Only Featured Poems) -->
                <?php
                $marked_poems = [];
                $other_poems = [];
                foreach ($poem_candidates as $pc) {
                    if ((int) $pc->is_featured === 1) {
                        $marked_poems[] = $pc;
                    } else {
                        $other_poems[] = $pc;
                    }
                }
                ?>
                <form method="post" action="<?php echo esc_url(admin_url('admin.php?page=awis-featured-submissions')); ?>" style="display:flex; flex-wrap:wrap; align-items:center; gap:12px; background:#f8fafc; padding:14px 16px; border:1px solid #e2e8f0; border-radius:6px;">
                    <?php wp_nonce_field('awis_set_featured_poem'); ?>
                    <input type="hidden" name="awis_action" value="set_featured_poem">

                    <label for="featured_poem_public_id" style="font-weight:600; font-size:13px; color:#1e293b;">
                        <span class="dashicons dashicons-arrow-down-alt2" style="font-size:16px; width:16px; height:16px; vertical-align:text-bottom; color:#8b5cf6;"></span>
                        <?php esc_html_e('Select Featured Poem:', 'awis-submissions'); ?>
                    </label>

                    <select id="featured_poem_public_id" name="featured_poem_public_id" style="min-width:380px; max-width:620px; padding:5px 8px; font-size:13px;" required>
                        <option value="">-- <?php esc_html_e('Choose a poem to feature on index...', 'awis-submissions'); ?> --</option>
                        
                        <?php if (!empty($marked_poems)): ?>
                            <optgroup label="<?php esc_attr_e('Featured Poems (Marked)', 'awis-submissions'); ?>">
                                <?php foreach ($marked_poems as $mp): ?>
                                    <option value="<?php echo esc_attr($mp->public_id); ?>" <?php selected($saved_poem_pid, $mp->public_id); ?>>
                                        ★ <?php echo esc_html($mp->title); ?> — <?php echo esc_html($mp->student_name); ?> (<?php echo esc_html($mp->class_label); ?>)
                                    </option>
                                <?php endforeach; ?>
                            </optgroup>
                        <?php endif; ?>

                        <?php if (!empty($other_poems)): ?>
                            <optgroup label="<?php esc_attr_e('Other Published Poems', 'awis-submissions'); ?>">
                                <?php foreach ($other_poems as $op): ?>
                                    <option value="<?php echo esc_attr($op->public_id); ?>" <?php selected($saved_poem_pid, $op->public_id); ?>>
                                        <?php echo esc_html($op->title); ?> — <?php echo esc_html($op->student_name); ?> (<?php echo esc_html($op->class_label); ?>)
                                    </option>
                                <?php endforeach; ?>
                            </optgroup>
                        <?php endif; ?>

                        <?php if (empty($marked_poems) && empty($other_poems)): ?>
                            <option value="" disabled><?php esc_html_e('No published poems found in database', 'awis-submissions'); ?></option>
                        <?php endif; ?>
                    </select>

                    <button type="submit" class="button button-primary awis-btn-with-icon" style="background:#8b5cf6; border-color:#7c3aed;">
                        <span class="dashicons dashicons-star-filled" aria-hidden="true"></span>
                        <span><?php esc_html_e('Set as Featured Poem', 'awis-submissions'); ?></span>
                    </button>
                </form>
            </div>
        </div>

        <!-- 4. Featured Authors (Homepage Author Slider) -->
        <div class="postbox" id="awis-featured-authors-box" style="margin-top:28px; border-radius:8px; overflow:hidden; box-shadow:0 1px 3px rgba(0,0,0,0.08);">
            <div class="postbox-header" style="background:#fff; border-bottom:1px solid #e2e8f0; padding:14px 18px; display:flex; align-items:center; justify-content:space-between; flex-wrap:wrap; gap:10px;">
                <h2 style="font-size:16px; font-weight:700; color:#1e293b; margin:0; display:flex; align-items:center; gap:8px;">
                    <span class="dashicons dashicons-admin-users" style="color:#0ea5e9; font-size:22px; width:22px; height:22px;"></span>
                    <span><?php esc_html_e('Featured Authors (Homepage Author Slider)', 'awis-submissions'); ?></span>
                </h2>
                <div>
                    <?php if ($authors_enabled): ?>
                        <span style="display:inline-flex; align-items:center; gap:6px; font-size:12px; font-weight:600; color:#166534; background:#dcfce7; border:1px solid #bbf7d0; padding:3px 10px; border-radius:12px;">
                            <span style="display:inline-block; width:7px; height:7px; border-radius:50%; background:#22c55e;"></span>
                            <?php esc_html_e('Active on Homepage', 'awis-submissions'); ?>
                        </span>
                    <?php else: ?>
                        <span style="display:inline-flex; align-items:center; gap:6px; font-size:12px; font-weight:600; color:#991b1b; background:#fee2e2; border:1px solid #fecaca; padding:3px 10px; border-radius:12px;">
                            <span style="display:inline-block; width:7px; height:7px; border-radius:50%; background:#ef4444;"></span>
                            <?php esc_html_e('Disabled / Hidden', 'awis-submissions'); ?>
                        </span>
                    <?php endif; ?>
                </div>
            </div>
            <div class="inside" style="padding:18px;">
                <p style="margin:0 0 16px; font-size:13px; color:#64748b; line-height:1.5;">
                    <?php esc_html_e('Manage student author cards displayed in the slider directly below the Featured Writing cards on the homepage. You can enable or disable the section entirely, or choose between automatic top writers or manually curated authors.', 'awis-submissions'); ?>
                </p>

                <!-- Settings Form: Enable/Disable & Mode -->
                <form method="post" action="<?php echo esc_url(admin_url('admin.php?page=awis-featured-submissions')); ?>" style="background:#f8fafc; border:1px solid #e2e8f0; border-radius:8px; padding:16px 18px; margin-bottom:20px;">
                    <?php wp_nonce_field('awis_save_featured_authors'); ?>
                    <input type="hidden" name="awis_action" value="save_featured_authors_settings">

                    <div style="margin-bottom:14px;">
                        <label style="display:inline-flex; align-items:center; gap:10px; font-size:14px; font-weight:700; color:#0f172a; cursor:pointer;">
                            <input type="checkbox" name="awis_featured_authors_enabled" value="1" <?php checked($authors_enabled, true); ?> style="width:18px; height:18px; margin:0;">
                            <span><?php esc_html_e('Enable Featured Authors section on Homepage', 'awis-submissions'); ?></span>
                        </label>
                        <p style="margin:4px 0 0 28px; font-size:12px; color:#64748b;">
                            <?php esc_html_e('Uncheck this option to completely disable and hide the author slider on the homepage (index.php).', 'awis-submissions'); ?>
                        </p>
                    </div>

                    <div style="border-top:1px solid #e2e8f0; padding-top:14px; margin-top:14px; display:flex; flex-wrap:wrap; align-items:center; gap:24px;">
                        <span style="font-size:13px; font-weight:600; color:#334155;">
                            <?php esc_html_e('Selection Mode:', 'awis-submissions'); ?>
                        </span>
                        <label style="display:inline-flex; align-items:center; gap:6px; font-size:13px; color:#1e293b; cursor:pointer;">
                            <input type="radio" name="awis_featured_authors_mode" value="auto" <?php checked($authors_mode, 'auto'); ?>>
                            <span><strong><?php esc_html_e('Automatic', 'awis-submissions'); ?></strong> (<?php esc_html_e('Show top student writers with most publications', 'awis-submissions'); ?>)</span>
                        </label>
                        <label style="display:inline-flex; align-items:center; gap:6px; font-size:13px; color:#1e293b; cursor:pointer;">
                            <input type="radio" name="awis_featured_authors_mode" value="custom" <?php checked($authors_mode, 'custom'); ?>>
                            <span><strong><?php esc_html_e('Curated', 'awis-submissions'); ?></strong> (<?php esc_html_e('Show only manually selected authors below', 'awis-submissions'); ?>)</span>
                        </label>
                    </div>

                    <div style="margin-top:16px;">
                        <button type="submit" class="button button-primary awis-btn-with-icon" style="background:#0284c7; border-color:#0369a1;">
                            <span class="dashicons dashicons-saved" aria-hidden="true"></span>
                            <span><?php esc_html_e('Save Author Slider Settings', 'awis-submissions'); ?></span>
                        </button>
                    </div>
                </form>

                <!-- Curated Authors Management (Dropdown to Add + List of Active Authors) -->
                <div style="background:#fff; border:1px solid #e2e8f0; border-radius:8px; padding:16px 18px;">
                    <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; margin-bottom:14px;">
                        <h4 style="margin:0; font-size:14px; font-weight:700; color:#0f172a;">
                            <span class="dashicons dashicons-plus-alt" style="color:#0ea5e9; font-size:16px; width:16px; height:16px; vertical-align:text-bottom;"></span>
                            <?php esc_html_e('Add Author to Featured Slider', 'awis-submissions'); ?>
                        </h4>
                        <span style="font-size:12px; color:#64748b;">
                            <?php
                            if ($authors_mode === 'auto') {
                                esc_html_e('Mode: Automatic (Showing Top Published Authors)', 'awis-submissions');
                            } else {
                                esc_html_e('Mode: Curated (Showing Handpicked Authors)', 'awis-submissions');
                            }
                            ?>
                        </span>
                    </div>

                    <!-- Add Author Form -->
                    <form method="post" action="<?php echo esc_url(admin_url('admin.php?page=awis-featured-submissions')); ?>" style="display:flex; flex-wrap:wrap; align-items:center; gap:12px; margin-bottom:18px;">
                        <?php wp_nonce_field('awis_add_featured_author'); ?>
                        <input type="hidden" name="awis_action" value="add_featured_author">

                        <select name="author_name" style="min-width:320px; max-width:480px; padding:5px 8px; font-size:13px;" required>
                            <option value="">-- <?php esc_html_e('Choose student author from published submissions...', 'awis-submissions'); ?> --</option>
                            <?php if (!empty($all_authors)): ?>
                                <?php foreach ($all_authors as $au): 
                                    $is_already_custom = in_array($au->student_name, $custom_authors, true);
                                ?>
                                    <option value="<?php echo esc_attr($au->student_name); ?>" <?php disabled($is_already_custom, true); ?>>
                                        <?php echo esc_html($au->student_name); ?> 
                                        (<?php echo esc_html($au->class_label ?: 'Student'); ?>, <?php echo (int) $au->total_publications; ?> <?php echo (int) $au->total_publications === 1 ? 'publication' : 'publications'; ?>)
                                        <?php echo $is_already_custom ? ' — ' . esc_html__('Already in list', 'awis-submissions') : ''; ?>
                                    </option>
                                <?php endforeach; ?>
                            <?php else: ?>
                                <option value="" disabled><?php esc_html_e('No published student authors found', 'awis-submissions'); ?></option>
                            <?php endif; ?>
                        </select>

                        <button type="submit" class="button button-secondary awis-btn-with-icon">
                            <span class="dashicons dashicons-plus-alt" aria-hidden="true"></span>
                            <span><?php esc_html_e('Add to Curated Slider', 'awis-submissions'); ?></span>
                        </button>
                    </form>

                    <!-- Active Featured Authors Table / Preview -->
                    <h4 style="margin:16px 0 10px; font-size:13px; font-weight:700; color:#334155; text-transform:uppercase; letter-spacing:0.04em;">
                        <?php esc_html_e('Currently Active Authors in Homepage Slider', 'awis-submissions'); ?>
                        <span style="font-size:12px; font-weight:400; color:#64748b; text-transform:none; margin-left:6px;">
                            (<?php echo count($active_authors); ?> <?php esc_html_e('authors', 'awis-submissions'); ?>)
                        </span>
                    </h4>

                    <?php if (empty($active_authors)): ?>
                        <div style="background:#f8fafc; border:1px dashed #cbd5e1; border-radius:6px; padding:18px; text-align:center; color:#64748b; font-size:13px;">
                            <?php if (!$authors_enabled): ?>
                                <span class="dashicons dashicons-hidden" style="color:#94a3b8; font-size:20px; width:20px; height:20px; vertical-align:middle; margin-right:4px;"></span>
                                <strong><?php esc_html_e('Section is currently disabled.', 'awis-submissions'); ?></strong>
                                <?php esc_html_e('Check "Enable Featured Authors section on Homepage" above to activate the slider.', 'awis-submissions'); ?>
                            <?php elseif ($authors_mode === 'custom'): ?>
                                <span class="dashicons dashicons-info" style="color:#0ea5e9; font-size:20px; width:20px; height:20px; vertical-align:middle; margin-right:4px;"></span>
                                <?php esc_html_e('Curated list is currently empty. Use the dropdown above to add featured student writers.', 'awis-submissions'); ?>
                            <?php else: ?>
                                <?php esc_html_e('No student authors with published submissions found in the database yet.', 'awis-submissions'); ?>
                            <?php endif; ?>
                        </div>
                    <?php else: ?>
                        <div style="overflow-x:auto;">
                            <table class="wp-list-table widefat fixed striped" style="border:1px solid #e2e8f0; border-radius:6px; overflow:hidden;">
                                <thead>
                                    <tr>
                                        <th style="width:40px; text-align:center;">#</th>
                                        <th style="width:220px;"><?php esc_html_e('Author Name', 'awis-submissions'); ?></th>
                                        <th style="width:140px;"><?php esc_html_e('Class / Grade', 'awis-submissions'); ?></th>
                                        <th><?php esc_html_e('Institution', 'awis-submissions'); ?></th>
                                        <th style="width:140px; text-align:center;"><?php esc_html_e('Publications', 'awis-submissions'); ?></th>
                                        <th style="width:120px; text-align:center;"><?php esc_html_e('Source', 'awis-submissions'); ?></th>
                                        <th style="width:100px; text-align:right;"><?php esc_html_e('Actions', 'awis-submissions'); ?></th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($active_authors as $a_idx => $a_row): 
                                        $is_curated_item = in_array($a_row['name'], $custom_authors, true);
                                    ?>
                                        <tr>
                                            <td style="text-align:center; font-weight:700; color:#64748b;"><?php echo (int) ($a_idx + 1); ?></td>
                                            <td>
                                                <strong style="color:#0f172a; font-size:13px;"><?php echo esc_html($a_row['name']); ?></strong>
                                            </td>
                                            <td style="color:#475569; font-size:12px;"><?php echo esc_html($a_row['class'] ?: 'Student'); ?></td>
                                            <td style="color:#64748b; font-size:12px;"><?php echo esc_html($a_row['institution'] ?: '—'); ?></td>
                                            <td style="text-align:center;">
                                                <span style="display:inline-block; background:#e0f2fe; color:#0369a1; font-weight:700; font-size:12px; padding:2px 8px; border-radius:10px;">
                                                    <?php echo (int) $a_row['total_publications']; ?>
                                                </span>
                                            </td>
                                            <td style="text-align:center; font-size:11px;">
                                                <?php if ($is_curated_item): ?>
                                                    <span style="color:#8b5cf6; font-weight:600;"><?php esc_html_e('Curated', 'awis-submissions'); ?></span>
                                                <?php else: ?>
                                                    <span style="color:#059669; font-weight:600;"><?php esc_html_e('Auto Rank', 'awis-submissions'); ?></span>
                                                <?php endif; ?>
                                            </td>
                                            <td style="text-align:right;">
                                                <?php if ($is_curated_item): ?>
                                                    <a href="<?php echo esc_url(wp_nonce_url(admin_url('admin.php?page=awis-featured-submissions&action=remove_featured_author&author=' . urlencode($a_row['name'])), 'awis_remove_author_' . md5($a_row['name']))); ?>" class="button button-small button-link-delete awis-btn-with-icon" onclick="return confirm('<?php echo esc_js(sprintf(__('Remove %s from featured author slider?', 'awis-submissions'), $a_row['name'])); ?>');">
                                                        <span class="dashicons dashicons-trash" aria-hidden="true"></span>
                                                        <span><?php esc_html_e('Remove', 'awis-submissions'); ?></span>
                                                    </a>
                                                <?php else: ?>
                                                    <span style="color:#94a3b8; font-size:12px;">—</span>
                                                <?php endif; ?>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>

    <!-- Custom Modal Dialog Box for Removing a Featured Piece -->
    <div id="awis-remove-modal" class="awis-modal-backdrop" style="display:none;" role="dialog" aria-modal="true" aria-labelledby="awis-modal-heading">
        <div class="awis-modal-window">
            <div class="awis-modal-header">
                <span class="dashicons dashicons-warning awis-modal-icon"></span>
                <h3 id="awis-modal-heading" style="margin:0; font-size:16px; font-weight:700; color:#0f172a;">
                    <?php esc_html_e('Remove from Active Featured?', 'awis-submissions'); ?>
                </h3>
            </div>
            <div class="awis-modal-body">
                <p class="awis-modal-piece-name" id="awis-modal-piece-title"></p>
                <p class="awis-modal-desc">
                    <?php esc_html_e('This piece will be removed from the homepage cards and moved back to the ', 'awis-submissions'); ?>
                    <strong><?php esc_html_e('Select piece drop box', 'awis-submissions'); ?></strong>
                    <?php esc_html_e(', ready to be selected and added again anytime.', 'awis-submissions'); ?>
                </p>
            </div>
            <div class="awis-modal-footer">
                <button type="button" class="button button-secondary" id="awis-modal-cancel-btn">
                    <?php esc_html_e('Cancel', 'awis-submissions'); ?>
                </button>
                <a href="#" class="button button-primary button-link-delete awis-btn-with-icon" id="awis-modal-dropbox-btn">
                    <span class="dashicons dashicons-arrow-down-alt" aria-hidden="true"></span>
                    <span><?php esc_html_e('Move to Drop Box', 'awis-submissions'); ?></span>
                </a>
                <a href="#" class="awis-modal-unmark-link" id="awis-modal-unmark-btn" onclick="return confirm('<?php echo esc_js(__('Completely unmark this piece so it does not appear in the drop box either?', 'awis-submissions')); ?>');">
                    <?php esc_html_e('Permanently Unmark', 'awis-submissions'); ?>
                </a>
            </div>
        </div>
    </div>

    <style>
        .awis-featured-sortable-list {
            border-top: 1px solid #f1f5f9;
        }
        .awis-featured-item {
            display: flex;
            align-items: center;
            gap: 16px;
            padding: 14px 18px;
            background: #fff;
            border-bottom: 1px solid #e2e8f0;
            transition: background 0.15s, box-shadow 0.15s;
        }
        .awis-featured-item:hover {
            background: #f8fafc;
        }
        .awis-featured-item.ui-sortable-helper {
            background: #ffffff;
            box-shadow: 0 12px 28px rgba(0,0,0,0.12);
            border: 1px solid #0284c7;
            border-radius: 6px;
        }
        .awis-featured-item.ui-sortable-placeholder {
            background: #f0f9ff;
            border: 2px dashed #38bdf8;
            visibility: visible !important;
            height: 72px;
        }
        .awis-feat-drag-handle {
            cursor: grab;
            color: #94a3b8;
            padding: 6px;
            border-radius: 4px;
            display: flex;
            align-items: center;
            justify-content: center;
        }
        .awis-feat-drag-handle:hover {
            color: #0284c7;
            background: #e0f2fe;
        }
        .awis-feat-drag-handle:active {
            cursor: grabbing;
        }
        .awis-feat-rank {
            display: flex;
            flex-direction: column;
            align-items: flex-start;
            min-width: 96px;
        }
        .awis-rank-num {
            font-size: 16px;
            font-weight: 700;
            color: #1e293b;
        }
        .awis-rank-role {
            font-size: 11px;
            font-weight: 600;
            padding: 2px 7px;
            border-radius: 4px;
            text-transform: uppercase;
            letter-spacing: 0.04em;
            margin-top: 2px;
        }
        .awis-rank-hero {
            background: #fef3c7;
            color: #92400e;
            border: 1px solid #fde68a;
        }
        .awis-rank-side {
            background: #e0f2fe;
            color: #0369a1;
            border: 1px solid #bae6fd;
        }
        .awis-rank-queue {
            background: #f1f5f9;
            color: #475569;
            border: 1px solid #e2e8f0;
        }
        .awis-feat-thumb {
            width: 72px;
            height: 48px;
            border-radius: 4px;
            overflow: hidden;
            background: #e2e8f0;
            flex-shrink: 0;
            border: 1px solid #cbd5e1;
        }
        .awis-feat-thumb img {
            width: 100%;
            height: 100%;
            object-fit: cover;
            display: block;
        }
        .awis-feat-thumb-placeholder {
            width: 100%;
            height: 100%;
            display: flex;
            align-items: center;
            justify-content: center;
            color: #94a3b8;
        }
        .awis-feat-main {
            flex: 1;
            min-width: 0;
        }
        .awis-feat-title {
            margin: 0 0 4px 0;
            font-size: 15px;
            font-weight: 600;
            line-height: 1.3;
        }
        .awis-feat-title a {
            color: #0f172a;
            text-decoration: none;
        }
        .awis-feat-title a:hover {
            color: #0284c7;
        }
        .awis-feat-meta {
            display: flex;
            flex-wrap: wrap;
            gap: 12px;
            font-size: 12px;
            color: #64748b;
        }
        .awis-cat-pill {
            background: #f1f5f9;
            color: #334155;
            padding: 1px 6px;
            border-radius: 3px;
            font-weight: 500;
        }
        .awis-feat-actions {
            display: flex;
            gap: 8px;
            flex-shrink: 0;
        }

        /* Button & Dashicon Alignment */
        .wp-core-ui .button.awis-btn-with-icon,
        .wp-core-ui a.button.awis-btn-with-icon {
            display: inline-flex !important;
            align-items: center !important;
            justify-content: center !important;
            gap: 6px !important;
            min-height: 32px !important;
            height: auto !important;
            padding: 0 12px !important;
            line-height: normal !important;
            vertical-align: middle !important;
            box-sizing: border-box !important;
        }
        .wp-core-ui .button.awis-btn-with-icon.button-small,
        .wp-core-ui a.button.awis-btn-with-icon.button-small {
            min-height: 28px !important;
            padding: 0 8px !important;
            font-size: 12px !important;
            gap: 4px !important;
        }
        .wp-core-ui .button.awis-btn-with-icon .dashicons,
        .wp-core-ui a.button.awis-btn-with-icon .dashicons {
            display: inline-flex !important;
            align-items: center !important;
            justify-content: center !important;
            width: 16px !important;
            height: 16px !important;
            font-size: 16px !important;
            line-height: 1 !important;
            margin: 0 !important;
            padding: 0 !important;
            vertical-align: middle !important;
            position: relative !important;
            top: 0 !important;
            flex-shrink: 0 !important;
        }
        .wp-core-ui .button.awis-btn-with-icon .dashicons::before,
        .wp-core-ui a.button.awis-btn-with-icon .dashicons::before {
            display: inline-block !important;
            width: 16px !important;
            height: 16px !important;
            font-size: 16px !important;
            line-height: 16px !important;
            text-align: center !important;
            margin: 0 !important;
            padding: 0 !important;
            vertical-align: middle !important;
        }
        /* Modal Dialog Box */
        .awis-modal-backdrop {
            position: fixed;
            top: 0;
            left: 0;
            width: 100vw;
            height: 100vh;
            background: rgba(15, 23, 42, 0.55);
            backdrop-filter: blur(2px);
            z-index: 100050;
            display: flex;
            align-items: center;
            justify-content: center;
            animation: awisFadeIn 0.2s ease-out;
        }
        @keyframes awisFadeIn {
            from { opacity: 0; }
            to { opacity: 1; }
        }
        .awis-modal-window {
            background: #ffffff;
            border-radius: 12px;
            box-shadow: 0 20px 40px -10px rgba(0, 0, 0, 0.25), 0 0 0 1px rgba(0, 0, 0, 0.05);
            width: 90%;
            max-width: 480px;
            overflow: hidden;
            animation: awisSlideUp 0.22s cubic-bezier(0.16, 1, 0.3, 1);
        }
        @keyframes awisSlideUp {
            from { transform: translateY(16px) scale(0.97); opacity: 0; }
            to { transform: translateY(0) scale(1); opacity: 1; }
        }
        .awis-modal-header {
            display: flex;
            align-items: center;
            gap: 12px;
            padding: 18px 22px 14px;
            border-bottom: 1px solid #f1f5f9;
        }
        .awis-modal-icon {
            font-size: 24px !important;
            width: 24px !important;
            height: 24px !important;
            color: #f59e0b;
        }
        .awis-modal-body {
            padding: 20px 22px;
            font-size: 14px;
            color: #334155;
            line-height: 1.5;
        }
        .awis-modal-piece-name {
            font-size: 15px;
            font-weight: 600;
            color: #0f172a;
            margin: 0 0 10px 0;
            padding: 10px 12px;
            background: #f8fafc;
            border-left: 3px solid #38bdf8;
            border-radius: 4px;
            word-break: break-word;
        }
        .awis-modal-desc {
            margin: 0;
            color: #64748b;
            font-size: 13px;
        }
        .awis-modal-footer {
            display: flex;
            align-items: center;
            justify-content: flex-end;
            gap: 10px;
            padding: 14px 22px;
            background: #f8fafc;
            border-top: 1px solid #f1f5f9;
        }
        .awis-modal-unmark-link {
            margin-right: auto;
            color: #94a3b8;
            font-size: 12px;
            text-decoration: underline;
            cursor: pointer;
        }
        .awis-modal-unmark-link:hover {
            color: #ef4444;
        }

        /* Drag-to-remove Drop Zone Box */
        .awis-dropzone-box {
            margin: 16px;
            padding: 18px;
            border: 2px dashed #cbd5e1;
            border-radius: 8px;
            background: #f8fafc;
            text-align: center;
            color: #64748b;
            font-size: 14px;
            transition: all 0.2s ease;
        }
        .awis-dropzone-box.awis-dropzone-active {
            border-color: #f87171;
            background: #fef2f2;
            color: #991b1b;
        }
        .awis-dropzone-box.awis-dropzone-hover {
            border-color: #ef4444;
            background: #fee2e2;
            color: #7f1d1d;
            box-shadow: 0 0 0 3px rgba(239, 68, 68, 0.15);
        }
    </style>

    <script>
    jQuery(document).ready(function($) {
        var $list = $('#awis-featured-list');
        var nonce = <?php echo json_encode($nonce); ?>;
        var ajaxurl = <?php echo json_encode(admin_url('admin-ajax.php')); ?>;
        var $modal = $('#awis-remove-modal');
        var $modalTitle = $('#awis-modal-piece-title');
        var $dropboxBtn = $('#awis-modal-dropbox-btn');
        var $unmarkBtn = $('#awis-modal-unmark-btn');
        var $dropzone = $('#awis-feat-dropzone');

        // Open custom drop box modal when Remove is clicked
        $(document).on('click', '.awis-open-delete-modal-btn', function(e) {
            e.preventDefault();
            var title = $(this).data('title') || '';
            var dropboxUrl = $(this).data('url') || '#';
            var unmarkUrl = $(this).data('unmark-url') || '#';

            $modalTitle.text('“' + title + '”');
            $dropboxBtn.attr('href', dropboxUrl);
            $unmarkBtn.attr('href', unmarkUrl);
            $modal.fadeIn(150);
        });

        // Close modal handlers
        $('#awis-modal-cancel-btn').on('click', function() {
            $modal.fadeOut(150);
        });

        $modal.on('click', function(e) {
            if ($(e.target).is($modal)) {
                $modal.fadeOut(150);
            }
        });

        $(document).on('keydown', function(e) {
            if (e.key === 'Escape' && $modal.is(':visible')) {
                $modal.fadeOut(150);
            }
        });

        function updateRanks() {
            $list.children('.awis-featured-item').each(function(index) {
                var pos = index + 1;
                $(this).find('.awis-rank-num').text('#' + pos);

                var $role = $(this).find('.awis-rank-role');
                $role.removeClass('awis-rank-hero awis-rank-side awis-rank-queue');
                if (pos === 1) {
                    $role.addClass('awis-rank-hero').text(<?php echo json_encode(__('Main Card', 'awis-submissions')); ?>);
                } else if (pos === 2 || pos === 3) {
                    $role.addClass('awis-rank-side').text((pos === 2 ? <?php echo json_encode(__('Side Card 1', 'awis-submissions')); ?> : <?php echo json_encode(__('Side Card 2', 'awis-submissions')); ?>));
                } else {
                    $role.addClass('awis-rank-queue').text(<?php echo json_encode(__('In Queue', 'awis-submissions')); ?>);
                }
            });
        }

        // Enable droppable on drop zone
        if ($dropzone.length && typeof $.fn.droppable === 'function') {
            $dropzone.droppable({
                accept: '.awis-featured-item',
                hoverClass: 'awis-dropzone-hover',
                drop: function(event, ui) {
                    var $item = ui.draggable;
                    var $removeBtn = $item.find('.awis-open-delete-modal-btn');
                    var url = $removeBtn.data('url');
                    if (url) {
                        window.location.href = url;
                    }
                }
            });
        }

        if ($list.length && typeof $.fn.sortable === 'function') {
            $list.sortable({
                handle: '.awis-feat-drag-handle',
                placeholder: 'awis-featured-item ui-sortable-placeholder',
                axis: 'y',
                opacity: 0.85,
                cursor: 'grabbing',
                start: function(event, ui) {
                    if ($dropzone.length) {
                        $dropzone.addClass('awis-dropzone-active').slideDown(150);
                    }
                },
                stop: function(event, ui) {
                    if ($dropzone.length) {
                        $dropzone.removeClass('awis-dropzone-active').slideUp(150);
                    }
                },
                update: function(event, ui) {
                    updateRanks();

                    var order = [];
                    $list.children('.awis-featured-item').each(function() {
                        var id = $(this).data('id');
                        if (id) order.push(id);
                    });

                    $('#awis-save-spinner').addClass('is-active');

                    $.ajax({
                        url: ajaxurl,
                        type: 'POST',
                        dataType: 'json',
                        data: {
                            action: 'awis_reorder_featured',
                            nonce: nonce,
                            order: order
                        },
                        success: function(response) {
                            $('#awis-save-spinner').removeClass('is-active');
                            if (response && response.success) {
                                $('#awis-featured-ajax-msg').text(response.data.message || 'Order updated successfully.');
                                $('#awis-featured-ajax-alert').removeClass('notice-error').addClass('notice-success').slideDown(200);
                                setTimeout(function() {
                                    $('#awis-featured-ajax-alert').slideUp(300);
                                }, 3500);
                            } else {
                                var err = (response && response.data && response.data.message) ? response.data.message : 'Error saving order.';
                                $('#awis-featured-ajax-msg').text(err);
                                $('#awis-featured-ajax-alert').removeClass('notice-success').addClass('notice-error').slideDown(200);
                            }
                        },
                        error: function() {
                            $('#awis-save-spinner').removeClass('is-active');
                            $('#awis-featured-ajax-msg').text('Server communication error. Order may not have been saved.');
                            $('#awis-featured-ajax-alert').removeClass('notice-success').addClass('notice-error').slideDown(200);
                        }
                    });
                }
            });
        }
    });
    </script>
    <?php
}
