<?php
if (!defined('ABSPATH')) {
    exit;
}

if (!function_exists('awis_admin_get_image_url')) {
    /**
     * Resolves a submission cover or inline image to a valid, displayable absolute URL in wp-admin.
     */
    function awis_admin_get_image_url(?string $path): string {
        if (empty($path)) {
            return '';
        }

        // If already an absolute HTTP/HTTPS URL
        if (preg_match('#^https?://#i', $path)) {
            return $path;
        }

        $clean_path = ltrim($path, '/\\');
        $filename   = basename($path);
        $upload_dir = wp_upload_dir();
        $awis_dir   = $upload_dir['basedir'] . '/awis';
        $awis_file  = $awis_dir . '/' . $filename;

        // 1. Check wp-content/uploads/awis/<filename>
        if (file_exists($awis_file) && is_file($awis_file)) {
            return $upload_dir['baseurl'] . '/awis/' . rawurlencode($filename);
        }

        // 2. Check theme uploads directory: wp-content/themes/awis_blog/images/uploads/<filename>
        $theme_upload_file = WP_CONTENT_DIR . '/themes/awis_blog/images/uploads/' . $filename;
        if (file_exists($theme_upload_file) && is_file($theme_upload_file)) {
            if (!is_dir($awis_dir)) {
                @mkdir($awis_dir, 0755, true);
            }
            @copy($theme_upload_file, $awis_file);
            return content_url('/themes/awis_blog/images/uploads/' . rawurlencode($filename));
        }

        // 3. Check relative to themes/awis_blog/<clean_path>
        $theme_file = WP_CONTENT_DIR . '/themes/awis_blog/' . $clean_path;
        if (file_exists($theme_file) && is_file($theme_file)) {
            return content_url('/themes/awis_blog/' . str_replace('\\', '/', $clean_path));
        }

        // 4. Check site root images: ABSPATH . 'images/' . $clean_path
        $root_img = ABSPATH . 'images/' . $clean_path;
        if (file_exists($root_img) && is_file($root_img)) {
            return site_url('/images/' . str_replace('\\', '/', $clean_path));
        }

        // Fallback: theme uploads URL
        return content_url('/themes/awis_blog/images/uploads/' . rawurlencode($filename));
    }
}

if (!function_exists('awis_admin_is_html')) {
    /**
     * Checks if a string contains HTML elements.
     */
    function awis_admin_is_html(string $text): bool {
        if (empty($text)) {
            return false;
        }
        return strpos($text, '<p') !== false
            || strpos($text, '<br') !== false
            || strpos($text, '<div') !== false
            || strpos($text, '<figure') !== false
            || strpos($text, '<img') !== false
            || strpos($text, '<h2') !== false
            || strpos($text, '<h3') !== false
            || strpos($text, '<ul>') !== false
            || strpos($text, '<ol>') !== false
            || strpos($text, '<blockquote') !== false;
    }
}

if (!function_exists('awis_admin_clean_html')) {
    /**
     * Sanitize rich HTML content allowing safe article styling and inline images.
     */
    function awis_admin_clean_html(string $html): string {
        if (trim($html) === '') {
            return '';
        }
        $html = preg_replace('/\\\\+([\'"])/', '$1', $html);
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

        // Un-nest <figure> from inside headings <h1-6>
        if (class_exists('DOMDocument') && (strpos($clean, '<figure') !== false || strpos($clean, '<h') !== false)) {
            $dom = new DOMDocument();
            libxml_use_internal_errors(true);
            $loaded = $dom->loadHTML('<?xml encoding="UTF-8"><div id="awis-admin-clean-root">' . $clean . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
            libxml_clear_errors();

            if ($loaded) {
                $root = $dom->getElementById('awis-admin-clean-root');
                if ($root) {
                    $xpath = new DOMXPath($dom);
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

                    // Remove empty headings
                    $headings = $xpath->query('.//h1 | .//h2 | .//h3 | .//h4 | .//h5 | .//h6', $root);
                    if ($headings) {
                        foreach ($headings as $h) {
                            $text = trim(str_replace(["\xc2\xa0", '&nbsp;'], ' ', $h->textContent));
                            if ($text === '') {
                                $h->parentNode->removeChild($h);
                            }
                        }
                    }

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
}

if (!function_exists('awis_admin_render_content')) {
    /**
     * Renders submission content for display in wp-admin, rewriting relative image paths
     * to valid absolute URLs so images are displayed properly in admin.
     */
    function awis_admin_render_content(string $content): string {
        $content = preg_replace('/\\\\+([\'"])/', '$1', $content);
        $content = preg_replace('/\s*data-pm-[a-z0-9_-]+=(?:"[^"]*"|\'[^\']*\'|[^\s>]+)/i', '', $content);
        if (!awis_admin_is_html($content)) {
            return nl2br(esc_html($content));
        }

        $cleaned = awis_admin_clean_html($content);

        // Convert relative <img> src attributes to absolute URLs
        $rendered = preg_replace_callback('/<img\b([^>]*?)src=["\']([^"\']+)["\']([^>]*?)>/i', function ($matches) {
            $before = $matches[1];
            $src    = $matches[2];
            $after  = $matches[3];

            if (!preg_match('#^https?://#i', $src)) {
                $abs = awis_admin_get_image_url($src);
                if (!empty($abs)) {
                    $src = $abs;
                }
            }

            return '<img ' . $before . 'src="' . esc_url($src) . '"' . $after . '>';
        }, $cleaned);

        return $rendered;
    }
}

/**
 * Handle AJAX upload for inline images in admin visual editor.
 */
add_action('wp_ajax_awis_upload_admin_inline_image', 'awis_ajax_upload_admin_inline_image');
function awis_ajax_upload_admin_inline_image(): void {
    if (!current_user_can('awis_review_submissions')) {
        wp_send_json_error(['error' => __('Permission denied.', 'awis-submissions')], 403);
    }
    check_ajax_referer('awis_admin_inline_img_nonce', 'nonce');

    if (empty($_FILES['inline_image']) || $_FILES['inline_image']['error'] !== UPLOAD_ERR_OK) {
        wp_send_json_error(['error' => __('No image was uploaded or an upload error occurred.', 'awis-submissions')]);
    }

    $file = $_FILES['inline_image'];
    $allowed = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif', 'image/webp' => 'webp'];
    $info = @getimagesize($file['tmp_name']);
    $mime = $info['mime'] ?? '';
    if (!isset($allowed[$mime])) {
        wp_send_json_error(['error' => __('Only JPG, PNG, GIF, or WebP images are allowed.', 'awis-submissions')]);
    }
    if ($file['size'] > 10 * 1024 * 1024) {
        wp_send_json_error(['error' => __('Image size must be under 10 MB.', 'awis-submissions')]);
    }

    $upload_dir = wp_upload_dir();
    $target_dir = $upload_dir['basedir'] . '/awis';
    if (!is_dir($target_dir)) {
        wp_mkdir_p($target_dir);
    }

    $fname = 'admin_' . time() . '_' . wp_generate_password(8, false) . '.' . $allowed[$mime];
    $target_path = $target_dir . '/' . $fname;

    if (move_uploaded_file($file['tmp_name'], $target_path)) {
        $url = $upload_dir['baseurl'] . '/awis/' . rawurlencode($fname);
        wp_send_json_success(['url' => $url]);
    } else {
        wp_send_json_error(['error' => __('Failed to save uploaded image file.', 'awis-submissions')]);
    }
}

/**
 * Handle POST actions on submission detail screen.
 */
add_action('admin_init', 'awis_handle_detail_actions');
function awis_handle_detail_actions(): void {
    if (!isset($_POST['awis_action']) || !isset($_POST['public_id'])) {
        return;
    }

    if (!current_user_can('awis_review_submissions')) {
        wp_die(esc_html__('Sorry, you are not allowed to perform this action.', 'awis-submissions'), 403);
    }

    global $wpdb;
    $table = $wpdb->prefix . 'awis_submissions';

    $public_id = sanitize_text_field(wp_unslash($_POST['public_id']));
    $action    = sanitize_text_field(wp_unslash($_POST['awis_action']));
    $user      = wp_get_current_user();
    $actor     = $user->user_login ?: 'editor';

    $redirect_url = admin_url('admin.php?page=awis-submission&id=' . urlencode($public_id));

    // 1. Action: Edit before publishing
    if ($action === 'edit') {
        check_admin_referer('awis_edit_submission_' . $public_id);

        // Re-read current row from database
        $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$table} WHERE public_id = %s", $public_id));
        if (!$row) {
            wp_die(esc_html__('Submission not found.', 'awis-submissions'), 404);
        }

        if ($row->status !== 'Pending Admin Approval' && $row->status !== 'Published' && $row->status !== 'Unpublished' && $row->status !== 'Returned by Admin') {
            set_transient('awis_notice_' . $public_id, [
                'type'    => 'error',
                'message' => sprintf(__('The status of this submission has changed (current status: %s). No edits were saved.', 'awis-submissions'), esc_html($row->status)),
            ], 45);
            wp_safe_redirect($redirect_url);
            exit;
        }

        $new_title   = sanitize_text_field(preg_replace('/\\\\+([\'"])/', '$1', wp_unslash($_POST['title'] ?? '')));
        $raw_content = preg_replace('/\\\\+([\'"])/', '$1', wp_unslash($_POST['content'] ?? ''));
        $new_content = awis_admin_is_html($raw_content) ? awis_admin_clean_html($raw_content) : wp_strip_all_tags($raw_content);
        $edit_note   = sanitize_text_field(wp_unslash($_POST['edit_note'] ?? ''));

        if (mb_strlen($new_title) < 2 || mb_strlen(trim(strip_tags($new_content))) < 5) {
            set_transient('awis_notice_' . $public_id, [
                'type'    => 'error',
                'message' => __('Title and content cannot be empty.', 'awis-submissions'),
            ], 45);
            wp_safe_redirect($redirect_url);
            exit;
        }

        $wpdb->update(
            $table,
            [
                'title'      => $new_title,
                'content'    => $new_content,
                'updated_at' => current_time('mysql'),
            ],
            ['id' => $row->id],
            ['%s', '%s', '%s'],
            ['%d']
        );

        $default_note = ($row->status === 'Published')
            ? __('Edited published piece', 'awis-submissions')
            : (($row->status === 'Unpublished')
                ? __('Edited unpublished piece', 'awis-submissions')
                : __('Edited title/content before publishing', 'awis-submissions'));
        $history_note = !empty($edit_note) ? $edit_note : $default_note;
        awis_add_submission_history($row->id, 'edited', $actor, 'editor', $history_note);
        if (function_exists('awis_sync_db_action_to_jsonl')) {
            awis_sync_db_action_to_jsonl((int) $row->id, 'edited', $history_note);
        }

        set_transient('awis_notice_' . $public_id, [
            'type'    => 'success',
            'message' => ($row->status === 'Published')
                ? __('Published piece updated successfully.', 'awis-submissions')
                : (($row->status === 'Unpublished')
                    ? __('Unpublished piece updated successfully.', 'awis-submissions')
                    : __('Edits saved successfully.', 'awis-submissions')),
        ], 45);

        wp_safe_redirect($redirect_url);
        exit;
    }

    // 2. Action: Publish
    if ($action === 'publish') {
        check_admin_referer('awis_publish_submission_' . $public_id);

        $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$table} WHERE public_id = %s", $public_id));
        if (!$row) {
            wp_die(esc_html__('Submission not found.', 'awis-submissions'), 404);
        }

        if ($row->status !== 'Pending Admin Approval' && $row->status !== 'Returned by Admin') {
            set_transient('awis_notice_' . $public_id, [
                'type'    => 'error',
                'message' => sprintf(__('The status of this submission has changed (current status: %s). It was not published.', 'awis-submissions'), esc_html($row->status)),
            ], 45);
            wp_safe_redirect($redirect_url);
            exit;
        }

        $now = current_time('mysql');
        $wpdb->update(
            $table,
            [
                'status'       => 'Published',
                'published_at' => $now,
                'updated_at'   => $now,
            ],
            ['id' => $row->id],
            ['%s', '%s', '%s'],
            ['%d']
        );

        awis_add_submission_history($row->id, 'published', $actor, 'editor', __('Approved and published by editor', 'awis-submissions'));
        do_action('awis_submission_published', (int) $row->id);
        if (function_exists('awis_sync_db_action_to_jsonl')) {
            awis_sync_db_action_to_jsonl((int) $row->id, 'published', 'Approved and published by editor');
        }

        set_transient('awis_notice_' . $public_id, [
            'type'    => 'success',
            'message' => __('Submission has been published successfully.', 'awis-submissions'),
        ], 45);

        wp_safe_redirect($redirect_url);
        exit;
    }

    // 3. Action: Return to student
    if ($action === 'return') {
        check_admin_referer('awis_return_submission_' . $public_id);

        $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$table} WHERE public_id = %s", $public_id));
        if (!$row) {
            wp_die(esc_html__('Submission not found.', 'awis-submissions'), 404);
        }

        if ($row->status !== 'Pending Admin Approval' && $row->status !== 'Unpublished' && $row->status !== 'Published' && $row->status !== 'Returned by Admin') {
            set_transient('awis_notice_' . $public_id, [
                'type'    => 'error',
                'message' => sprintf(__('The status of this submission has changed (current status: %s). Action aborted.', 'awis-submissions'), esc_html($row->status)),
            ], 45);
            wp_safe_redirect($redirect_url);
            exit;
        }

        $feedback = trim(sanitize_textarea_field(wp_unslash($_POST['feedback'] ?? '')));
        if (mb_strlen($feedback) < 10) {
            set_transient('awis_notice_' . $public_id, [
                'type'    => 'error',
                'message' => __('Feedback is required and must be at least 10 characters long.', 'awis-submissions'),
            ], 45);
            wp_safe_redirect($redirect_url);
            exit;
        }

        $wpdb->update(
            $table,
            [
                'status'     => 'Returned by Admin',
                'feedback'   => $feedback,
                'updated_at' => current_time('mysql'),
            ],
            ['id' => $row->id],
            ['%s', '%s', '%s'],
            ['%d']
        );

        $history_note = ($row->status === 'Unpublished')
            ? sprintf(__('Returned previously published piece to coordinator: %s', 'awis-submissions'), $feedback)
            : (($row->status === 'Published')
                ? sprintf(__('Unpublished and returned to coordinator: %s', 'awis-submissions'), $feedback)
                : sprintf(__('Returned to coordinator: %s', 'awis-submissions'), $feedback));
        awis_add_submission_history($row->id, 'returned', $actor, 'editor', $history_note);
        if (function_exists('awis_sync_db_action_to_jsonl')) {
            awis_sync_db_action_to_jsonl((int) $row->id, 'returned', $feedback);
        }

        set_transient('awis_notice_' . $public_id, [
            'type'    => 'success',
            'message' => __('Submission has been returned to the coordinator for review.', 'awis-submissions'),
        ], 45);

        wp_safe_redirect($redirect_url);
        exit;
    }

    // 4. Action: Approve or Decline Student Edit Request
    if ($action === 'approve_edit_request' || $action === 'decline_edit_request') {
        check_admin_referer('awis_edit_request_' . $public_id);

        $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$table} WHERE public_id = %s", $public_id));
        if (!$row) {
            wp_die(esc_html__('Submission not found.', 'awis-submissions'), 404);
        }

        $all_reqs = get_option('awis_edit_requests', []);
        if (!is_array($all_reqs)) {
            $all_reqs = [];
        }
        $er = $all_reqs[$public_id] ?? null;
        if (!is_array($er) || ($er['state'] ?? '') !== 'pending_admin') {
            set_transient('awis_notice_' . $public_id, [
                'type'    => 'error',
                'message' => __('No edit request awaiting admin approval for this submission.', 'awis-submissions'),
            ], 45);
            wp_safe_redirect($redirect_url);
            exit;
        }

        if ($action === 'approve_edit_request') {
            $er['state']             = 'approved';
            $er['admin_approved_at'] = current_time('mysql');
            $er['admin_approved_by'] = $actor;
            $all_reqs[$public_id]    = $er;
            update_option('awis_edit_requests', $all_reqs, false);

            $unpublished_note = '';
            if ($row->status === 'Published') {
                $wpdb->update(
                    $table,
                    [
                        'status'     => 'Unpublished',
                        'updated_at' => current_time('mysql'),
                    ],
                    ['id' => $row->id],
                    ['%s', '%s'],
                    ['%d']
                );
                $unpublished_note = ' ' . __('(Unpublished from live site until re-approved.)', 'awis-submissions');
            }

            awis_add_submission_history($row->id, 'Edit request approved by admin', $actor, 'editor', __('Admin approved student edit request. Student can now edit.', 'awis-submissions') . $unpublished_note);
            set_transient('awis_notice_' . $public_id, [
                'type'    => 'success',
                'message' => __('Student edit request approved. The student can now edit this submission.', 'awis-submissions') . $unpublished_note,
            ], 45);
        } else {
            $er['state']       = 'declined';
            $er['declined_at'] = current_time('mysql');
            $er['declined_by'] = $actor;
            $all_reqs[$public_id] = $er;
            update_option('awis_edit_requests', $all_reqs, false);

            awis_add_submission_history($row->id, 'Edit request declined by admin', $actor, 'editor', __('Admin declined student edit request.', 'awis-submissions'));
            set_transient('awis_notice_' . $public_id, [
                'type'    => 'success',
                'message' => __('Student edit request declined.', 'awis-submissions'),
            ], 45);
        }

        wp_safe_redirect($redirect_url);
        exit;
    }

    // 5. Action: Unpublish
    if ($action === 'unpublish') {
        check_admin_referer('awis_unpublish_submission_' . $public_id);

        $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$table} WHERE public_id = %s", $public_id));
        if (!$row) {
            wp_die(esc_html__('Submission not found.', 'awis-submissions'), 404);
        }

        if ($row->status !== 'Published') {
            set_transient('awis_notice_' . $public_id, [
                'type'    => 'error',
                'message' => sprintf(__('The status of this submission has changed (current status: %s). Action aborted.', 'awis-submissions'), esc_html($row->status)),
            ], 45);
            wp_safe_redirect($redirect_url);
            exit;
        }

        $reason = trim(sanitize_textarea_field(wp_unslash($_POST['reason'] ?? '')));
        if (empty($reason)) {
            set_transient('awis_notice_' . $public_id, [
                'type'    => 'error',
                'message' => __('A reason is required to unpublish this piece.', 'awis-submissions'),
            ], 45);
            wp_safe_redirect($redirect_url);
            exit;
        }

        $also_return = !empty($_POST['return_for_revision']);
        $new_status  = $also_return ? 'Returned by Admin' : 'Unpublished';

        $update_data = [
            'status'     => $new_status,
            'updated_at' => current_time('mysql'),
        ];
        if ($also_return) {
            $update_data['feedback'] = $reason;
        }

        $wpdb->update(
            $table,
            $update_data,
            ['id' => $row->id]
        );

        if ($also_return) {
            awis_add_submission_history($row->id, 'returned', $actor, 'editor', sprintf(__('Unpublished and returned to coordinator: %s', 'awis-submissions'), $reason));
            do_action('awis_submission_unpublished', (int) $row->id);
            if (function_exists('awis_sync_db_action_to_jsonl')) {
                awis_sync_db_action_to_jsonl((int) $row->id, 'returned', $reason);
            }

            set_transient('awis_notice_' . $public_id, [
                'type'    => 'success',
                'message' => __('Submission has been unpublished and returned to the coordinator for review.', 'awis-submissions'),
            ], 45);
        } else {
            awis_add_submission_history($row->id, 'unpublished', $actor, 'editor', $reason);
            do_action('awis_submission_unpublished', (int) $row->id);
            if (function_exists('awis_sync_db_action_to_jsonl')) {
                awis_sync_db_action_to_jsonl((int) $row->id, 'unpublished', $reason);
            }

            set_transient('awis_notice_' . $public_id, [
                'type'    => 'success',
                'message' => __('Submission has been unpublished.', 'awis-submissions'),
            ], 45);
        }

        wp_safe_redirect($redirect_url);
        exit;
    }

    // 5. Action: Publish again
    if ($action === 'republish') {
        check_admin_referer('awis_republish_submission_' . $public_id);

        $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$table} WHERE public_id = %s", $public_id));
        if (!$row) {
            wp_die(esc_html__('Submission not found.', 'awis-submissions'), 404);
        }

        if ($row->status !== 'Unpublished') {
            set_transient('awis_notice_' . $public_id, [
                'type'    => 'error',
                'message' => sprintf(__('The status of this submission has changed (current status: %s). Action aborted.', 'awis-submissions'), esc_html($row->status)),
            ], 45);
            wp_safe_redirect($redirect_url);
            exit;
        }

        $now = current_time('mysql');
        $wpdb->update(
            $table,
            [
                'status'       => 'Published',
                'published_at' => $now,
                'updated_at'   => $now,
            ],
            ['id' => $row->id],
            ['%s', '%s', '%s'],
            ['%d']
        );

        awis_add_submission_history($row->id, 'published', $actor, 'editor', __('Published again', 'awis-submissions'));
        do_action('awis_submission_published', (int) $row->id);
        if (function_exists('awis_sync_db_action_to_jsonl')) {
            awis_sync_db_action_to_jsonl((int) $row->id, 'published', 'Published again');
        }

        set_transient('awis_notice_' . $public_id, [
            'type'    => 'success',
            'message' => __('Submission published again successfully.', 'awis-submissions'),
        ], 45);

        wp_safe_redirect($redirect_url);
        exit;
    }
}

/**
 * Render submission detail page: admin.php?page=awis-submission&id=PUBLIC_ID
 */
function awis_render_submission_detail_page(): void {
    if (!current_user_can('awis_review_submissions')) {
        wp_die(esc_html__('Sorry, you are not allowed to access this page.', 'awis-submissions'), 403);
    }

    // Enqueue WordPress media scripts for Media Library picker
    wp_enqueue_media();

    global $wpdb;
    $public_id = isset($_GET['id']) ? sanitize_text_field(wp_unslash($_GET['id'])) : '';

    if (empty($public_id)) {
        wp_die(esc_html__('Missing submission ID.', 'awis-submissions'), 404);
    }

    $sub = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->prefix}awis_submissions WHERE public_id = %s", $public_id));
    if (!$sub) {
        wp_die(esc_html__('Submission not found.', 'awis-submissions'), 404);
    }

    // Retrieve history
    $history = $wpdb->get_results($wpdb->prepare(
        "SELECT * FROM {$wpdb->prefix}awis_submission_history WHERE submission_id = %d ORDER BY at DESC, id DESC",
        $sub->id
    ));

    // Notice
    $notice = get_transient('awis_notice_' . $public_id);
    if ($notice) {
        delete_transient('awis_notice_' . $public_id);
    }

    $status_badges = [
        'Pending Review'          => ['bg' => '#fef3c7', 'color' => '#92400e', 'label' => __('Waiting for coordinator', 'awis-submissions')],
        'Returned by Admin'       => ['bg' => '#fee2e2', 'color' => '#991b1b', 'label' => __('Returned to coordinator', 'awis-submissions')],
        'Needs Revision'          => ['bg' => '#fee2e2', 'color' => '#991b1b', 'label' => __('Returned to student', 'awis-submissions')],
        'Pending Admin Approval' => ['bg' => '#dbeafe', 'color' => '#1e40af', 'label' => __('Awaiting approval', 'awis-submissions')],
        'Published'               => ['bg' => '#d1fae5', 'color' => '#065f46', 'label' => __('Published', 'awis-submissions')],
        'Unpublished'             => ['bg' => '#f3f4f6', 'color' => '#4b5563', 'label' => __('Unpublished', 'awis-submissions')],
    ];
    $s_badge = $status_badges[$sub->status] ?? ['bg' => '#f3f4f6', 'color' => '#374151', 'label' => $sub->status];

    // Image URL if present
    $image_url = '';
    if (!empty($sub->image_path)) {
        $image_url = awis_admin_get_image_url($sub->image_path);
    }
    ?>
    <style>
        @import url('https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&family=Noto+Sans+Malayalam:wght@400;500;600;700&display=swap');
        .awis-piece-box {
            background: #fff;
            padding: 32px;
            border: 1px solid #c3c4c7;
            border-radius: 6px;
            color: #1d2327;
            font-size: 16px;
            line-height: 1.8;
            box-shadow: 0 1px 2px rgba(0,0,0,0.04);
            font-family: 'Inter', 'Noto Sans Malayalam', -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Helvetica Neue", sans-serif;
        }
        .awis-piece-box::after {
            content: "";
            display: table;
            clear: both;
        }
        .awis-piece-box.awis-plain-prose {
            white-space: pre-wrap;
            font-family: 'Inter', 'Noto Sans Malayalam', -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Helvetica Neue", sans-serif;
        }
        .awis-piece-box.awis-rich-prose {
            white-space: normal;
            font-family: 'Inter', 'Noto Sans Malayalam', -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Helvetica Neue", sans-serif;
        }
        .awis-piece-box p {
            margin: 0 0 1.25em 0;
            line-height: 1.8;
        }
        .awis-piece-box h2 {
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
            font-size: 22px;
            font-weight: 700;
            margin: 32px 0 14px 0;
            color: #1d2327;
            clear: both;
        }
        .awis-piece-box h3 {
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
            font-size: 19px;
            font-weight: 600;
            margin: 24px 0 12px 0;
            color: #1d2327;
        }
        .awis-piece-box h4 {
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
            font-size: 16px;
            font-weight: 600;
            margin: 20px 0 10px 0;
            color: #1d2327;
        }
        .awis-piece-box blockquote {
            border-left: 4px solid #ffb703;
            padding: 12px 20px;
            margin: 20px 0;
            background: #faf8f2;
            font-style: italic;
            color: #334155;
            border-radius: 0 8px 8px 0;
        }
        .awis-piece-box ul, .awis-piece-box ol {
            margin: 0 0 1.25em 24px;
            padding: 0;
        }
        .awis-piece-box li {
            margin-bottom: 6px;
        }
        .awis-piece-box hr {
            border: none;
            border-top: 1px dashed #dcdcde;
            margin: 28px 0;
        }
        .awis-piece-box img {
            max-width: 100%;
            height: auto;
            border-radius: 8px;
            border: 1px solid #dcdcde;
            box-shadow: 0 2px 6px rgba(0,0,0,0.06);
            display: block;
        }
        .awis-piece-box figure.article-inline-img {
            margin: 20px 0;
            max-width: 100%;
            clear: both;
        }
        .awis-piece-box figure.article-inline-img.align-center {
            display: block;
            margin: 24px auto;
            text-align: center;
            max-width: 100%;
        }
        .awis-piece-box figure.article-inline-img.align-center img {
            margin: 0 auto;
            display: inline-block;
        }
        .awis-piece-box figure.article-inline-img.align-left {
            float: left;
            margin: 8px 24px 16px 0;
            max-width: 48%;
            text-align: left;
        }
        .awis-piece-box figure.article-inline-img.align-left img {
            margin: 0;
        }
        .awis-piece-box figure.article-inline-img.align-right {
            float: right;
            margin: 8px 0 16px 24px;
            max-width: 48%;
            text-align: right;
        }
        .awis-piece-box figure.article-inline-img.align-right img {
            margin: 0;
        }
        .awis-piece-box figcaption {
            font-size: 13px;
            color: #646970;
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
            margin-top: 8px;
            font-style: italic;
            text-align: center;
            display: block;
        }
        .awis-piece-box .img-inline-tools {
            display: none !important;
        }

        /* Detail View Button & Dashicon Alignment Fix */
        .wp-core-ui .button.awis-btn-with-icon,
        .wp-core-ui a.button.awis-btn-with-icon {
            display: inline-flex !important;
            align-items: center !important;
            justify-content: center !important;
            gap: 8px !important;
            min-height: 38px !important;
            height: auto !important;
            padding: 6px 16px !important;
            line-height: 1.2 !important;
            box-sizing: border-box !important;
            text-decoration: none !important;
            vertical-align: middle !important;
        }
        .wp-core-ui .button.awis-btn-with-icon.awis-btn-block,
        .wp-core-ui a.button.awis-btn-with-icon.awis-btn-block {
            width: 100% !important;
        }
        .wp-core-ui .button.awis-btn-with-icon .dashicons,
        .wp-core-ui a.button.awis-btn-with-icon .dashicons {
            display: inline-flex !important;
            align-items: center !important;
            justify-content: center !important;
            width: 18px !important;
            height: 18px !important;
            font-size: 18px !important;
            line-height: 1 !important;
            margin: 0 !important;
            padding: 0 !important;
            flex-shrink: 0 !important;
            vertical-align: middle !important;
            position: relative !important;
            top: -1px !important;
        }
        .wp-core-ui .button.awis-btn-with-icon .dashicons::before,
        .wp-core-ui a.button.awis-btn-with-icon .dashicons::before {
            display: inline-block !important;
            width: 18px !important;
            height: 18px !important;
            font-size: 18px !important;
            line-height: 18px !important;
            text-align: center !important;
            margin: 0 !important;
            padding: 0 !important;
            vertical-align: middle !important;
        }
        .wp-core-ui .button.awis-btn-with-icon .awis-btn-text,
        .wp-core-ui a.button.awis-btn-with-icon .awis-btn-text {
            display: inline-block !important;
            line-height: 1.2 !important;
            font-size: 13px !important;
            font-weight: 600 !important;
            vertical-align: middle !important;
            margin: 0 !important;
            padding: 0 !important;
        }
    </style>
    <?php
    $back_page = 'awis-submissions';
    if ($sub->status === 'Published') {
        $back_page = 'awis-published-submissions';
    } elseif ($sub->status === 'Unpublished') {
        $back_page = 'awis-unpublished-submissions';
    }
    $back_url = admin_url('admin.php?page=' . $back_page);
    ?>
    <div class="wrap">
        <h1 class="wp-heading-inline">
            <a href="<?php echo esc_url($back_url); ?>" style="text-decoration:none;" title="<?php esc_attr_e('Back to list', 'awis-submissions'); ?>">&larr;</a>
            <?php echo esc_html($sub->title); ?>
        </h1>
        <hr class="wp-header-end">

        <?php if ($notice): ?>
            <div class="notice notice-<?php echo esc_attr($notice['type']); ?> is-dismissible">
                <p><strong><?php echo esc_html($notice['message']); ?></strong></p>
            </div>
        <?php endif; ?>

        <div id="poststuff">
            <div id="post-body" class="metabox-holder columns-2">

                <!-- MAIN COLUMN: Content and Student Metadata -->
                <div id="post-body-content">
                    <div class="postbox" style="padding: 24px;">
                        <!-- Header Badges -->
                        <div style="display:flex; align-items:center; gap:10px; margin-bottom:16px; flex-wrap:wrap;">
                            <span style="display:inline-block; padding:4px 12px; border-radius:12px; font-weight:600; font-size:13px; background:<?php echo esc_attr($s_badge['bg']); ?>; color:<?php echo esc_attr($s_badge['color']); ?>;">
                                <?php echo esc_html($s_badge['label']); ?>
                            </span>
                            <span style="display:inline-block; padding:4px 12px; border-radius:12px; font-weight:600; font-size:13px; background:#e0efff; color:#1a4a8a;">
                                <?php echo esc_html($sub->category); ?>
                            </span>
                            <?php if ($sub->submitted_by !== 'student'): ?>
                                <span style="display:inline-block; padding:4px 12px; border-radius:12px; font-weight:600; font-size:12px; background:#fff4cc; color:#9a6b00;">
                                    <?php echo sprintf(esc_html__('Submitted by coordinator (%s)', 'awis-submissions'), esc_html($sub->submitted_by)); ?>
                                </span>
                            <?php endif; ?>
                            <?php if ($sub->status === 'Pending Admin Approval' || $sub->status === 'Published' || $sub->status === 'Unpublished' || $sub->status === 'Returned by Admin'): ?>
                                <button type="button" class="button button-secondary awis-open-editor-btn awis-btn-with-icon" style="margin-left:auto;">
                                    <span class="dashicons dashicons-edit awis-btn-icon" aria-hidden="true"></span>
                                    <span class="awis-btn-text"><?php esc_html_e('Edit piece', 'awis-submissions'); ?></span>
                                </button>
                            <?php endif; ?>
                        </div>

                        <!-- Title -->
                        <h2 style="font-size:26px; font-weight:700; margin-top:0; margin-bottom:18px; color:#1d2327;">
                            <?php echo esc_html($sub->title); ?>
                        </h2>

                        <!-- Student & Institution Metadata Card -->
                        <div style="background:#f6f7f7; border:1px solid #dcdcde; border-radius:4px; padding:16px 20px; margin-bottom:24px; display:grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap:18px;">
                            <div style="padding-bottom:4px;">
                                <span style="display:block; text-transform:uppercase; font-size:11px; font-weight:700; color:#646970; margin-bottom:5px;"><?php esc_html_e('Student name', 'awis-submissions'); ?></span>
                                <strong style="font-size:14px; color:#1d2327;"><?php echo esc_html($sub->student_name); ?></strong>
                            </div>
                            <div style="padding-bottom:4px;">
                                <span style="display:block; text-transform:uppercase; font-size:11px; font-weight:700; color:#646970; margin-bottom:5px;"><?php esc_html_e('Register number', 'awis-submissions'); ?></span>
                                <strong style="font-size:14px; color:#1d2327;"><?php echo esc_html($sub->student_reg); ?></strong>
                            </div>
                            <div style="padding-bottom:4px;">
                                <span style="display:block; text-transform:uppercase; font-size:11px; font-weight:700; color:#646970; margin-bottom:5px;"><?php esc_html_e('Class / Grade', 'awis-submissions'); ?></span>
                                <strong style="font-size:14px; color:#1d2327;"><?php echo esc_html($sub->class_label); ?></strong>
                            </div>
                            <div style="padding-bottom:4px;">
                                <span style="display:block; text-transform:uppercase; font-size:11px; font-weight:700; color:#646970; margin-bottom:5px;"><?php esc_html_e('Category', 'awis-submissions'); ?></span>
                                <strong style="font-size:14px; color:#1d2327;"><?php echo esc_html($sub->category); ?></strong>
                            </div>
                            <div style="padding-bottom:4px;">
                                <span style="display:block; text-transform:uppercase; font-size:11px; font-weight:700; color:#646970; margin-bottom:5px;"><?php esc_html_e('Institution', 'awis-submissions'); ?></span>
                                <strong style="font-size:14px; color:#1d2327;"><?php echo esc_html($sub->institution_name); ?> (<?php echo esc_html($sub->institution_code); ?>)</strong>
                            </div>
                            <div style="padding-bottom:4px;">
                                <span style="display:block; text-transform:uppercase; font-size:11px; font-weight:700; color:#646970; margin-bottom:5px;"><?php esc_html_e('Submission date', 'awis-submissions'); ?></span>
                                <strong style="font-size:14px; color:#1d2327;"><?php echo esc_html(date_i18n(get_option('date_format') . ' ' . get_option('time_format'), strtotime($sub->created_at))); ?></strong>
                            </div>
                            <div style="padding-bottom:4px;">
                                <span style="display:block; text-transform:uppercase; font-size:11px; font-weight:700; color:#646970; margin-bottom:5px;"><?php esc_html_e('Sent by', 'awis-submissions'); ?></span>
                                <strong style="font-size:14px; color:#1d2327;"><?php echo $sub->submitted_by === 'student' ? esc_html__('Student', 'awis-submissions') : sprintf(esc_html__('Coordinator (%s)', 'awis-submissions'), esc_html($sub->submitted_by)); ?></strong>
                            </div>
                        </div>

                        <!-- Image if present -->
                        <?php if (!empty($image_url)): ?>
                            <div style="margin-bottom:24px;">
                                <h3 style="font-size:14px; margin-bottom:8px;"><?php esc_html_e('Cover image', 'awis-submissions'); ?></h3>
                                <img src="<?php echo esc_url($image_url); ?>" alt="<?php echo esc_attr($sub->title); ?>" style="max-width:100%; height:auto; max-height:420px; border:1px solid #dcdcde; border-radius:6px; display:block; box-shadow:0 1px 3px rgba(0,0,0,0.08);">
                            </div>
                        <?php endif; ?>

                        <!-- Full Piece Content -->
                        <h3 style="font-size:15px; margin-bottom:10px; color:#1d2327;"><?php esc_html_e('Full piece content', 'awis-submissions'); ?></h3>
                        <?php $is_rich = awis_admin_is_html($sub->content ?? ''); ?>
                        <div class="awis-piece-box <?php echo $is_rich ? 'awis-rich-prose' : 'awis-plain-prose'; ?>">
                            <?php echo awis_admin_render_content($sub->content ?? ''); ?>
                        </div>

                        <!-- Feedback if present -->
                        <?php if (!empty($sub->feedback)): ?>
                            <div style="background:#fff4cc; border:1px solid #e0c870; border-radius:4px; padding:16px 20px; margin-top:24px;">
                                <h4 style="margin:0 0 6px 0; font-size:13px; text-transform:uppercase; color:#785800;"><?php esc_html_e('Last feedback provided to student', 'awis-submissions'); ?></h4>
                                <p style="margin:0; font-style:italic; font-size:15px; color:#374151; white-space:pre-wrap;"><?php echo esc_html($sub->feedback); ?></p>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>

                <!-- SIDEBAR: Actions and History -->
                <div id="postbox-container-1" class="postbox-container">

                    <!-- Actions Postbox -->
                    <div class="postbox">
                        <div class="postbox-header">
                            <h2 class="hndle"><?php esc_html_e('Editorial actions', 'awis-submissions'); ?></h2>
                        </div>
                        <div class="inside" style="padding:16px;">
                            <?php
                            $all_edit_reqs = get_option('awis_edit_requests', []);
                            $admin_edit_req = (is_array($all_edit_reqs) && !empty($all_edit_reqs[$sub->public_id])) ? $all_edit_reqs[$sub->public_id] : null;
                            if ($admin_edit_req && ($admin_edit_req['state'] ?? '') === 'pending_admin'): ?>
                                <div style="margin-bottom:20px; padding:14px; background:#eff6ff; border:1px solid #bfdbfe; border-radius:4px;">
                                    <h4 style="margin:0 0 6px 0; color:#1e40af;"><?php esc_html_e('Student Edit Request', 'awis-submissions'); ?></h4>
                                    <p class="description" style="margin-bottom:10px; color:#1e3a8a;"><?php esc_html_e('The student requested permission to edit this work, and the coordinator approved it. Approve below to let the student edit.', 'awis-submissions'); ?></p>
                                    <p style="background:#fffbeb;border:1px solid #fde68a;border-radius:4px;padding:8px 10px;font-size:12px;color:#92400e;margin-bottom:10px;">
                                        <strong><?php esc_html_e('Note:', 'awis-submissions'); ?></strong> <?php esc_html_e('If approved for editing, this writing will not be visible as Published on the live site until it is reviewed and published again.', 'awis-submissions'); ?>
                                    </p>
                                    <?php if (!empty($admin_edit_req['reason'])): ?>
                                        <p style="background:#fff;border:1px solid #bfdbfe;border-radius:4px;padding:8px 10px;font-size:12px;color:#1e293b;margin-bottom:10px;"><strong><?php esc_html_e('Reason:', 'awis-submissions'); ?></strong> <?php echo esc_html($admin_edit_req['reason']); ?></p>
                                    <?php endif; ?>
                                    <form method="post" action="<?php echo esc_url(admin_url('admin.php?page=awis-submission&id=' . urlencode($sub->public_id))); ?>" style="margin-bottom:8px;">
                                        <?php wp_nonce_field('awis_edit_request_' . $sub->public_id); ?>
                                        <input type="hidden" name="public_id" value="<?php echo esc_attr($sub->public_id); ?>">
                                        <input type="hidden" name="awis_action" value="approve_edit_request">
                                        <button type="submit" class="button button-primary" style="width:100%;">
                                            <?php esc_html_e('Approve Student Edit', 'awis-submissions'); ?>
                                        </button>
                                    </form>
                                    <form method="post" action="<?php echo esc_url(admin_url('admin.php?page=awis-submission&id=' . urlencode($sub->public_id))); ?>">
                                        <?php wp_nonce_field('awis_edit_request_' . $sub->public_id); ?>
                                        <input type="hidden" name="public_id" value="<?php echo esc_attr($sub->public_id); ?>">
                                        <input type="hidden" name="awis_action" value="decline_edit_request">
                                        <button type="submit" class="button button-secondary" style="width:100%;">
                                            <?php esc_html_e('Decline Edit Request', 'awis-submissions'); ?>
                                        </button>
                                    </form>
                                </div>
                            <?php elseif ($admin_edit_req && ($admin_edit_req['state'] ?? '') === 'approved'): ?>
                                <div style="margin-bottom:16px; padding:10px 12px; background:#f0fdf4; border:1px solid #bbf7d0; border-radius:4px; color:#15803d; font-weight:600; font-size:12px;">
                                    ✓ <?php esc_html_e('Student edit request approved (student can edit).', 'awis-submissions'); ?>
                                </div>
                            <?php endif; ?>

                            <?php if ($sub->status === 'Pending Admin Approval'): ?>

                                <!-- Action A: Publish -->
                                <div style="margin-bottom:20px; padding-bottom:18px; border-bottom:1px solid #dcdcde;">
                                    <h4 style="margin:0 0 8px 0;"><?php esc_html_e('Approve and publish', 'awis-submissions'); ?></h4>
                                    <p class="description" style="margin-bottom:12px;"><?php esc_html_e('Publish this piece to the magazine website.', 'awis-submissions'); ?></p>
                                    <form method="post" action="<?php echo esc_url(admin_url('admin.php?page=awis-submission&id=' . urlencode($sub->public_id))); ?>">
                                        <?php wp_nonce_field('awis_publish_submission_' . $sub->public_id); ?>
                                        <input type="hidden" name="public_id" value="<?php echo esc_attr($sub->public_id); ?>">
                                        <input type="hidden" name="awis_action" value="publish">
                                        <button type="submit" class="button button-primary button-large" style="width:100%;">
                                            <?php esc_html_e('Publish submission', 'awis-submissions'); ?>
                                        </button>
                                    </form>
                                </div>

                                <!-- Action B: Return to coordinator -->
                                <div style="margin-bottom:20px; padding-bottom:18px; border-bottom:1px solid #dcdcde;">
                                    <h4 style="margin:0 0 8px 0;"><?php esc_html_e('Return to coordinator', 'awis-submissions'); ?></h4>
                                    <p class="description" style="margin-bottom:10px;"><?php esc_html_e('Feedback is required (at least 10 characters). Sent to the coordinator so they can review and forward the revision request to the student.', 'awis-submissions'); ?></p>
                                    <form method="post" action="<?php echo esc_url(admin_url('admin.php?page=awis-submission&id=' . urlencode($sub->public_id))); ?>">
                                        <?php wp_nonce_field('awis_return_submission_' . $sub->public_id); ?>
                                        <input type="hidden" name="public_id" value="<?php echo esc_attr($sub->public_id); ?>">
                                        <input type="hidden" name="awis_action" value="return">
                                        <textarea name="feedback" rows="3" class="widefat" placeholder="<?php esc_attr_e('Write revision notes for coordinator and student...', 'awis-submissions'); ?>" required minlength="10" style="margin-bottom:10px;"></textarea>
                                        <button type="submit" class="button button-secondary" style="width:100%;">
                                            <?php esc_html_e('Return to coordinator for revision', 'awis-submissions'); ?>
                                        </button>
                                    </form>
                                </div>

                                <!-- Action C: Edit before publishing -->
                                <div>
                                    <h4 style="margin:0 0 8px 0;"><?php esc_html_e('Edit before publishing', 'awis-submissions'); ?></h4>
                                    <p class="description" style="margin-bottom:10px;"><?php esc_html_e('Make spelling, typographical or formatting corrections in visual editor.', 'awis-submissions'); ?></p>
                                    <button type="button" class="button button-secondary awis-open-editor-btn awis-btn-with-icon awis-btn-block" id="awis-open-edit-btn" style="margin-bottom:10px;">
                                        <span class="dashicons dashicons-edit awis-btn-icon" aria-hidden="true"></span>
                                        <span class="awis-btn-text"><?php esc_html_e('Open edit form', 'awis-submissions'); ?></span>
                                    </button>
                                </div>

                            <?php elseif ($sub->status === 'Published'): ?>

                                <!-- View Live Piece on Frontend -->
                                <div style="margin-bottom:18px; padding-bottom:16px; border-bottom:1px solid #dcdcde;">
                                    <a href="<?php echo esc_url(function_exists('awis_article_url') ? awis_article_url($sub->title, $sub->public_id, $sub->category ?? '') : site_url('/article/' . urlencode($sub->public_id))); ?>" target="_blank" rel="noopener" class="button button-secondary awis-btn-with-icon awis-btn-block">
                                        <span class="dashicons dashicons-external awis-btn-icon" aria-hidden="true"></span>
                                        <span class="awis-btn-text"><?php esc_html_e('View live on website', 'awis-submissions'); ?></span>
                                    </a>
                                </div>

                                <!-- Action: Edit published piece -->
                                <div style="margin-bottom:20px; padding-bottom:18px; border-bottom:1px solid #dcdcde;">
                                    <h4 style="margin:0 0 8px 0;"><?php esc_html_e('Edit published piece', 'awis-submissions'); ?></h4>
                                    <p class="description" style="margin-bottom:10px;"><?php esc_html_e('Make corrections to title or content. Edits update the live published piece immediately.', 'awis-submissions'); ?></p>
                                    <button type="button" class="button button-primary awis-open-editor-btn awis-btn-with-icon awis-btn-block" id="awis-open-edit-pub-btn" style="margin-bottom:10px;">
                                        <span class="dashicons dashicons-edit awis-btn-icon" aria-hidden="true"></span>
                                        <span class="awis-btn-text"><?php esc_html_e('Open edit form', 'awis-submissions'); ?></span>
                                    </button>
                                </div>

                                <!-- Action D: Unpublish -->
                                <div>
                                    <h4 style="margin:0 0 8px 0; color:#b32d2e;"><?php esc_html_e('Unpublish piece', 'awis-submissions'); ?></h4>
                                    <p class="description" style="margin-bottom:10px;"><?php esc_html_e('Take down this piece upon parent/student request. A reason is required.', 'awis-submissions'); ?></p>
                                    <form method="post" action="<?php echo esc_url(admin_url('admin.php?page=awis-submission&id=' . urlencode($sub->public_id))); ?>">
                                        <?php wp_nonce_field('awis_unpublish_submission_' . $sub->public_id); ?>
                                        <input type="hidden" name="public_id" value="<?php echo esc_attr($sub->public_id); ?>">
                                        <input type="hidden" name="awis_action" value="unpublish">
                                        <textarea name="reason" rows="2" class="widefat" placeholder="<?php esc_attr_e('Reason for unpublishing...', 'awis-submissions'); ?>" required style="margin-bottom:10px;"></textarea>
                                        <label style="display:flex; align-items:center; gap:6px; margin-bottom:10px; font-size:13px; color:#50575e; cursor:pointer;">
                                            <input type="checkbox" name="return_for_revision" value="1">
                                            <span><?php esc_html_e('Also return to coordinator for revision with this reason', 'awis-submissions'); ?></span>
                                        </label>
                                        <button type="submit" class="button button-link-delete" style="width:100%;">
                                            <?php esc_html_e('Unpublish piece', 'awis-submissions'); ?>
                                        </button>
                                    </form>
                                </div>

                            <?php elseif ($sub->status === 'Unpublished'): ?>

                                <!-- Action E: Publish again -->
                                <div style="margin-bottom:18px; padding-bottom:16px; border-bottom:1px solid #dcdcde;">
                                    <h4 style="margin:0 0 8px 0;"><?php esc_html_e('Publish again', 'awis-submissions'); ?></h4>
                                    <p class="description" style="margin-bottom:10px;"><?php esc_html_e('Restore this piece to published status.', 'awis-submissions'); ?></p>
                                    <form method="post" action="<?php echo esc_url(admin_url('admin.php?page=awis-submission&id=' . urlencode($sub->public_id))); ?>">
                                        <?php wp_nonce_field('awis_republish_submission_' . $sub->public_id); ?>
                                        <input type="hidden" name="public_id" value="<?php echo esc_attr($sub->public_id); ?>">
                                        <input type="hidden" name="awis_action" value="republish">
                                        <button type="submit" class="button button-primary" style="width:100%;">
                                            <?php esc_html_e('Publish again', 'awis-submissions'); ?>
                                        </button>
                                    </form>
                                </div>

                                <!-- Action F: Return to coordinator -->
                                <div style="margin-bottom:18px; padding-bottom:16px; border-bottom:1px solid #dcdcde;">
                                    <h4 style="margin:0 0 8px 0; color:#b32d2e;"><?php esc_html_e('Return to coordinator', 'awis-submissions'); ?></h4>
                                    <p class="description" style="margin-bottom:10px;"><?php esc_html_e('Send this unpublished piece back to the coordinator with feedback so they can guide the student to revise.', 'awis-submissions'); ?></p>
                                    <form method="post" action="<?php echo esc_url(admin_url('admin.php?page=awis-submission&id=' . urlencode($sub->public_id))); ?>">
                                        <?php wp_nonce_field('awis_return_submission_' . $sub->public_id); ?>
                                        <input type="hidden" name="public_id" value="<?php echo esc_attr($sub->public_id); ?>">
                                        <input type="hidden" name="awis_action" value="return">
                                        <textarea name="feedback" rows="3" class="widefat" placeholder="<?php esc_attr_e('Write feedback for revision (min 10 characters)...', 'awis-submissions'); ?>" required minlength="10" style="margin-bottom:10px;"></textarea>
                                        <button type="submit" class="button button-secondary" style="width:100%; border-color:#d63638; color:#d63638;">
                                            <?php esc_html_e('Return to coordinator for revision', 'awis-submissions'); ?>
                                        </button>
                                    </form>
                                </div>

                                <!-- Action G: Edit unpublished piece -->
                                <div>
                                    <h4 style="margin:0 0 8px 0;"><?php esc_html_e('Edit unpublished piece', 'awis-submissions'); ?></h4>
                                    <p class="description" style="margin-bottom:10px;"><?php esc_html_e('Make corrections to title or content before republishing or returning.', 'awis-submissions'); ?></p>
                                    <button type="button" class="button button-secondary awis-open-editor-btn awis-btn-with-icon awis-btn-block" id="awis-open-edit-unpub-btn" style="margin-bottom:10px;">
                                        <span class="dashicons dashicons-edit awis-btn-icon" aria-hidden="true"></span>
                                        <span class="awis-btn-text"><?php esc_html_e('Open edit form', 'awis-submissions'); ?></span>
                                    </button>
                                </div>

                            <?php elseif ($sub->status === 'Returned by Admin'): ?>

                                <!-- Status Notice & Actions for Returned by Admin -->
                                <div style="margin-bottom:18px; padding-bottom:16px; border-bottom:1px solid #dcdcde;">
                                    <div style="background:#fff3cd; border-left:4px solid #dba617; padding:10px 14px; margin-bottom:14px; border-radius:0 4px 4px 0;">
                                        <strong style="display:block; color:#684606; margin-bottom:4px; font-size:13px;"><?php esc_html_e('Currently with Coordinator', 'awis-submissions'); ?></strong>
                                        <p style="margin:0; font-size:12px; color:#50575e;">
                                            <?php esc_html_e('Returned to coordinator. Waiting for coordinator to review and send to student or resubmit.', 'awis-submissions'); ?>
                                        </p>
                                        <?php if (!empty($sub->feedback)): ?>
                                            <p style="margin:8px 0 0; font-size:12px; font-style:italic; color:#1d2327;">
                                                <?php echo sprintf(esc_html__('Feedback: "%s"', 'awis-submissions'), esc_html($sub->feedback)); ?>
                                            </p>
                                        <?php endif; ?>
                                    </div>

                                    <!-- Action: Publish anyway -->
                                    <h4 style="margin:0 0 8px 0;"><?php esc_html_e('Publish anyway', 'awis-submissions'); ?></h4>
                                    <p class="description" style="margin-bottom:10px;"><?php esc_html_e('Override and approve for publishing directly.', 'awis-submissions'); ?></p>
                                    <form method="post" action="<?php echo esc_url(admin_url('admin.php?page=awis-submission&id=' . urlencode($sub->public_id))); ?>">
                                        <?php wp_nonce_field('awis_publish_submission_' . $sub->public_id); ?>
                                        <input type="hidden" name="public_id" value="<?php echo esc_attr($sub->public_id); ?>">
                                        <input type="hidden" name="awis_action" value="publish">
                                        <button type="submit" class="button button-primary" style="width:100%; margin-bottom:14px;">
                                            <?php esc_html_e('Publish submission now', 'awis-submissions'); ?>
                                        </button>
                                    </form>

                                    <!-- Action: Update feedback / return note -->
                                    <h4 style="margin:16px 0 8px 0;"><?php esc_html_e('Update coordinator note', 'awis-submissions'); ?></h4>
                                    <form method="post" action="<?php echo esc_url(admin_url('admin.php?page=awis-submission&id=' . urlencode($sub->public_id))); ?>">
                                        <?php wp_nonce_field('awis_return_submission_' . $sub->public_id); ?>
                                        <input type="hidden" name="public_id" value="<?php echo esc_attr($sub->public_id); ?>">
                                        <input type="hidden" name="awis_action" value="return">
                                        <textarea name="feedback" rows="3" class="widefat" placeholder="<?php esc_attr_e('Update feedback note...', 'awis-submissions'); ?>" required minlength="10" style="margin-bottom:10px;"><?php echo esc_textarea($sub->feedback); ?></textarea>
                                        <button type="submit" class="button button-secondary" style="width:100%;">
                                            <?php esc_html_e('Update feedback note', 'awis-submissions'); ?>
                                        </button>
                                    </form>
                                </div>

                                <!-- Action: Edit piece -->
                                <div>
                                    <h4 style="margin:0 0 8px 0;"><?php esc_html_e('Edit piece', 'awis-submissions'); ?></h4>
                                    <p class="description" style="margin-bottom:10px;"><?php esc_html_e('Make corrections to title or content.', 'awis-submissions'); ?></p>
                                    <button type="button" class="button button-secondary awis-open-editor-btn awis-btn-with-icon awis-btn-block" id="awis-open-edit-ret-btn" style="margin-bottom:10px;">
                                        <span class="dashicons dashicons-edit awis-btn-icon" aria-hidden="true"></span>
                                        <span class="awis-btn-text"><?php esc_html_e('Open edit form', 'awis-submissions'); ?></span>
                                    </button>
                                </div>

                            <?php else: ?>
                                <p style="color:#646970; margin:0;">
                                    <?php echo sprintf(esc_html__('This piece is currently in "%s".', 'awis-submissions'), esc_html($s_badge['label'])); ?>
                                </p>
                            <?php endif; ?>
                        </div>
                    </div>

                    <!-- Featured on Homepage Postbox -->
                    <?php 
                    $is_feat = function_exists('awis_is_submission_featured') ? awis_is_submission_featured($sub->public_id) : false;
                    $feat_pos = function_exists('awis_get_submission_featured_position') ? awis_get_submission_featured_position($sub->public_id) : 0;
                    ?>
                    <div class="postbox" style="border-radius:4px; overflow:hidden;">
                        <div class="postbox-header" style="background:#fffbeb; border-bottom:1px solid #fde68a;">
                            <h2 class="hndle" style="display:flex; align-items:center; gap:8px; color:#92400e;">
                                <span class="dashicons dashicons-star-filled" style="color:#f59e0b; font-size:18px;"></span>
                                <?php esc_html_e('Featured Writing', 'awis-submissions'); ?>
                            </h2>
                        </div>
                        <div class="inside" style="padding:16px;">
                            <form method="post" action="<?php echo esc_url(admin_url('admin.php?page=awis-submission&id=' . urlencode($sub->public_id))); ?>">
                                <?php wp_nonce_field('awis_featured_toggle_' . $sub->public_id); ?>
                                <input type="hidden" name="public_id" value="<?php echo esc_attr($sub->public_id); ?>">
                                <input type="hidden" name="awis_action" value="toggle_featured">

                                <label style="display:flex; align-items:flex-start; gap:8px; font-weight:600; font-size:13px; color:#1e293b; cursor:pointer; margin-bottom:8px;">
                                    <input type="checkbox" name="is_featured" value="1" <?php checked($is_feat); ?> style="margin-top:2px;" onchange="this.form.submit()">
                                    <span><?php esc_html_e('Feature this piece on homepage', 'awis-submissions'); ?></span>
                                </label>

                                <div style="margin-top:8px; font-size:12px; color:#64748b; line-height:1.5;">
                                    <?php if ($is_feat): ?>
                                        <div style="background:#ecfdf5; border:1px solid #a7f3d0; border-radius:4px; padding:8px 10px; margin-bottom:8px; color:#065f46;">
                                            <strong>&#10003; <?php esc_html_e('Currently Featured', 'awis-submissions'); ?></strong>
                                            <?php if ($feat_pos === 1): ?>
                                                <span style="display:block; margin-top:2px; font-weight:600; color:#b45309;"><?php esc_html_e('Position #1 (Main Hero Card)', 'awis-submissions'); ?></span>
                                            <?php elseif ($feat_pos === 2 || $feat_pos === 3): ?>
                                                <span style="display:block; margin-top:2px; font-weight:600; color:#0369a1;"><?php echo sprintf(esc_html__('Position #%d (Side Card)', 'awis-submissions'), $feat_pos); ?></span>
                                            <?php elseif ($feat_pos > 3): ?>
                                                <span style="display:block; margin-top:2px;"><?php echo sprintf(esc_html__('Position #%d in featured queue', 'awis-submissions'), $feat_pos); ?></span>
                                            <?php else: ?>
                                                <span style="display:block; margin-top:2px; color:#0369a1; font-weight:600;"><?php esc_html_e('Marked candidate (Waiting in Drop Box)', 'awis-submissions'); ?></span>
                                            <?php endif; ?>
                                        </div>
                                        <p style="margin:0;">
                                            <?php echo sprintf(
                                                __('You can drag and reorder pieces under <a href="%s"><strong>Featured</strong></a> in the WordPress sidebar.', 'awis-submissions'),
                                                esc_url(admin_url('admin.php?page=awis-featured-submissions'))
                                            ); ?>
                                        </p>
                                    <?php else: ?>
                                        <p style="margin:0;">
                                            <?php echo sprintf(
                                                __('Check this box to include this piece in the Featured Writing section on the homepage. You can drag and reorder pieces under <a href="%s"><strong>Featured</strong></a> in the WordPress sidebar.', 'awis-submissions'),
                                                esc_url(admin_url('admin.php?page=awis-featured-submissions'))
                                            ); ?>
                                        </p>
                                    <?php endif; ?>
                                </div>

                                <noscript>
                                    <button type="submit" class="button button-secondary button-small" style="margin-top:10px;">
                                        <?php esc_html_e('Update Featured Status', 'awis-submissions'); ?>
                                    </button>
                                </noscript>
                            </form>
                        </div>
                    </div>

                    <!-- History Timeline Postbox -->
                    <div class="postbox">
                        <div class="postbox-header">
                            <h2 class="hndle"><?php esc_html_e('Submission history', 'awis-submissions'); ?></h2>
                        </div>
                        <div class="inside" style="padding:14px;">
                            <?php if (!empty($history)): ?>
                                <div class="awis-history-timeline" style="display:grid; gap:12px;">
                                    <?php foreach ($history as $h): ?>
                                        <div style="border-bottom:1px dashed #dcdcde; padding-bottom:10px;">
                                            <strong style="text-transform:capitalize; font-size:13px; color:#1d2327;">
                                                <?php echo esc_html($h->action); ?>
                                            </strong>
                                            <?php if (!empty($h->note)): ?>
                                                <div style="font-size:12px; color:#2c3338; margin:4px 0; font-style:italic; background:#f6f7f7; padding:6px 10px; border-radius:3px;">
                                                    &ldquo;<?php echo esc_html($h->note); ?>&rdquo;
                                                </div>
                                            <?php endif; ?>
                                            <div style="font-size:11px; color:#646970;">
                                                <?php
                                                echo sprintf(
                                                    esc_html__('By %s (%s) on %s', 'awis-submissions'),
                                                    esc_html($h->actor),
                                                    esc_html($h->actor_type),
                                                    esc_html(date_i18n(get_option('date_format') . ' ' . get_option('time_format'), strtotime($h->at)))
                                                );
                                                ?>
                                            </div>
                                        </div>
                                    <?php endforeach; ?>
                                </div>
                            <?php else: ?>
                                <p style="color:#646970; margin:0;"><?php esc_html_e('No history entries recorded.', 'awis-submissions'); ?></p>
                            <?php endif; ?>
                        </div>
                    </div>

                </div>

            </div>
        </div>
    </div>

    <!-- ── AWIS Visual Editor Modal ────────────────────────────────────── -->
    <div id="awis-admin-editor-modal" class="awis-modal-backdrop" style="display:none;" aria-hidden="true" data-nonce="<?php echo esc_attr(wp_create_nonce('awis_admin_inline_img_nonce')); ?>">
        <div class="awis-modal-dialog" role="dialog" aria-modal="true" aria-labelledby="awis-modal-title">
            
            <!-- Modal Header -->
            <div class="awis-modal-header">
                <div class="awis-modal-title-wrap">
                    <span class="dashicons dashicons-edit" style="font-size:24px; width:24px; height:24px; color:#2271b1;"></span>
                    <div>
                        <h3 id="awis-modal-title" style="margin:0; font-size:18px; font-weight:700; color:#1d2327;">
                            <?php esc_html_e('Edit Submission', 'awis-submissions'); ?>
                        </h3>
                        <p style="margin:3px 0 0; font-size:12px; color:#646970;">
                            <?php echo sprintf(esc_html__('Author: %s | Status: %s', 'awis-submissions'), esc_html($sub->student_name), esc_html($sub->status)); ?>
                        </p>
                    </div>
                </div>
                <button type="button" class="awis-modal-close" aria-label="<?php esc_attr_e('Close editor', 'awis-submissions'); ?>">&times;</button>
            </div>

            <!-- Modal Form -->
            <form method="post" action="<?php echo esc_url(admin_url('admin.php?page=awis-submission&id=' . urlencode($sub->public_id))); ?>" id="awis-admin-modal-form" class="awis-modal-form">
                <?php wp_nonce_field('awis_edit_submission_' . $sub->public_id); ?>
                <input type="hidden" name="public_id" value="<?php echo esc_attr($sub->public_id); ?>">
                <input type="hidden" name="awis_action" value="edit">
                <input type="hidden" name="content" id="awis-admin-hidden-content">

                <div class="awis-modal-body">
                    <!-- Title Input Field -->
                    <div class="awis-form-row">
                        <label for="awis-modal-title-input" class="awis-form-label">
                            <strong><?php esc_html_e('Piece Title', 'awis-submissions'); ?></strong>
                            <span style="color:#d63638;">*</span>
                        </label>
                        <input type="text" id="awis-modal-title-input" name="title" class="widefat awis-title-input" value="<?php echo esc_attr($sub->title); ?>" required placeholder="<?php esc_attr_e('Enter piece title...', 'awis-submissions'); ?>">
                    </div>

                    <!-- WYSIWYG Editor Container -->
                    <div class="awis-form-row" style="margin-top:16px;">
                        <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:6px;">
                            <label class="awis-form-label" style="margin:0;">
                                <strong><?php esc_html_e('Piece Content', 'awis-submissions'); ?></strong>
                            </label>
                            <span class="awis-editor-badge">
                                <span class="dashicons dashicons-visibility" style="font-size:14px; width:14px; height:14px; vertical-align:middle; margin-right:3px;"></span>
                                <?php esc_html_e('Visual Editor (WYSIWYG)', 'awis-submissions'); ?>
                            </span>
                        </div>

                        <div class="awis-admin-editor-container" id="awisAdminEditorContainer">
                            <!-- Formatting Toolbar matching student editor -->
                            <div class="awis-admin-toolbar" id="awisEditorToolbar" role="toolbar" aria-label="<?php esc_attr_e('Formatting Toolbar', 'awis-submissions'); ?>">
                                <!-- Paragraph & Headings -->
                                <div class="awis-tb-group">
                                    <button type="button" class="awis-tb-btn" data-cmd="formatBlock" data-val="p" title="<?php esc_attr_e('Normal Paragraph (P)', 'awis-submissions'); ?>"><b>P</b></button>
                                    <button type="button" class="awis-tb-btn" data-cmd="formatBlock" data-val="h2" title="<?php esc_attr_e('Large Heading (H2)', 'awis-submissions'); ?>"><b>H2</b></button>
                                    <button type="button" class="awis-tb-btn" data-cmd="formatBlock" data-val="h3" title="<?php esc_attr_e('Subheading (H3)', 'awis-submissions'); ?>"><b>H3</b></button>
                                </div>
                                <div class="awis-tb-sep"></div>

                                <!-- Inline Styles (Bold, Italic, Underline, Strikethrough) -->
                                <div class="awis-tb-group">
                                    <button type="button" class="awis-tb-btn" data-cmd="bold" title="<?php esc_attr_e('Bold (Ctrl+B)', 'awis-submissions'); ?>"><b>B</b></button>
                                    <button type="button" class="awis-tb-btn" data-cmd="italic" title="<?php esc_attr_e('Italic (Ctrl+I)', 'awis-submissions'); ?>"><i>I</i></button>
                                    <button type="button" class="awis-tb-btn" data-cmd="underline" title="<?php esc_attr_e('Underline (Ctrl+U)', 'awis-submissions'); ?>"><u>U</u></button>
                                    <button type="button" class="awis-tb-btn" data-cmd="strikeThrough" title="<?php esc_attr_e('Strikethrough', 'awis-submissions'); ?>"><s>S</s></button>
                                </div>
                                <div class="awis-tb-sep"></div>

                                <!-- Lists, Blockquote, Divider -->
                                <div class="awis-tb-group">
                                    <button type="button" class="awis-tb-btn" data-cmd="insertUnorderedList" title="<?php esc_attr_e('Bullet List (•)', 'awis-submissions'); ?>">
                                        <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><line x1="9" y1="6" x2="20" y2="6"/><line x1="9" y1="12" x2="20" y2="12"/><line x1="9" y1="18" x2="20" y2="18"/><circle cx="4" cy="6" r="1.5" fill="currentColor"/><circle cx="4" cy="12" r="1.5" fill="currentColor"/><circle cx="4" cy="18" r="1.5" fill="currentColor"/></svg>
                                    </button>
                                    <button type="button" class="awis-tb-btn" data-cmd="insertOrderedList" title="<?php esc_attr_e('Numbered List (1, 2, 3)', 'awis-submissions'); ?>">
                                        <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><line x1="10" y1="6" x2="21" y2="6"/><line x1="10" y1="12" x2="21" y2="12"/><line x1="10" y1="18" x2="21" y2="18"/><path d="M4 6h1v4"/><path d="M4 10h2"/><path d="M6 18H4c0-1 2-2 2-3s-1-1.5-2-1"/></svg>
                                    </button>
                                    <button type="button" class="awis-tb-btn" data-cmd="formatBlock" data-val="blockquote" title="<?php esc_attr_e('Quote Block', 'awis-submissions'); ?>">
                                        <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M3 21c3 0 7-1 7-8V5c0-1.25-.756-2.017-2-2H4c-1.25 0-2 .75-2 1.972V11c0 1.25.75 2 2 2 1 0 1 0 1 1v1c0 1-1 2-2 2s-1 .008-1 1.031V20c0 1 0 1 1 1z"/><path d="M15 21c3 0 7-1 7-8V5c0-1.25-.757-2.017-2-2h-4c-1.25 0-2 .75-2 1.972V11c0 1.25.75 2 2 2 1 0 1 0 1 1v1c0 1-1 2-2 2s-1 .008-1 1.031V20c0 1 0 1 1 1z"/></svg>
                                    </button>
                                    <button type="button" class="awis-tb-btn" data-cmd="insertHorizontalRule" title="<?php esc_attr_e('Horizontal Divider Line', 'awis-submissions'); ?>">
                                        <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><line x1="2" y1="12" x2="22" y2="12"/></svg>
                                    </button>
                                </div>
                                <div class="awis-tb-sep"></div>

                                <!-- Insert Image Button -->
                                <div class="awis-tb-group">
                                    <button type="button" class="awis-tb-btn awis-tb-btn-img" id="awisTbInsertImgBtn" title="<?php esc_attr_e('Insert image between paragraphs', 'awis-submissions'); ?>">
                                        <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><rect x="3" y="3" width="18" height="18" rx="2" ry="2"/><circle cx="8.5" cy="8.5" r="1.5"/><polyline points="21 15 16 10 5 21"/></svg>
                                        <span><?php esc_html_e('Insert Image', 'awis-submissions'); ?></span>
                                    </button>
                                </div>
                                <div class="awis-tb-sep"></div>

                                <!-- Undo, Redo, Clear formatting -->
                                <div class="awis-tb-group">
                                    <button type="button" class="awis-tb-btn" data-cmd="undo" title="<?php esc_attr_e('Undo (Ctrl+Z)', 'awis-submissions'); ?>">
                                        <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M3 7v6h6"/><path d="M21 17a9 9 0 0 0-9-9 9 9 0 0 0-6 2.3L3 13"/></svg>
                                    </button>
                                    <button type="button" class="awis-tb-btn" data-cmd="redo" title="<?php esc_attr_e('Redo (Ctrl+Y)', 'awis-submissions'); ?>">
                                        <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M21 7v6h-6"/><path d="M3 17a9 9 0 0 1 9-9 9 9 0 0 1 6 2.3l3 2.7"/></svg>
                                    </button>
                                    <button type="button" class="awis-tb-btn" data-cmd="removeFormat" title="<?php esc_attr_e('Clear Formatting', 'awis-submissions'); ?>">
                                        <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><line x1="18" y1="6" x2="6" y2="18"/><path d="M4 6h16M10 6v10"/></svg>
                                    </button>
                                </div>
                            </div>

                            <!-- ContentEditable Visual Surface -->
                            <div id="awis-admin-editor-surface" class="awis-admin-editor-surface" contenteditable="true" role="textbox" aria-multiline="true" spellcheck="true">
                                <?php
                                $sub_clean_content = preg_replace('/\\\\+([\'"])/', '$1', (string)($sub->content ?? ''));
                                if (awis_admin_is_html($sub_clean_content)) {
                                    $html_to_edit = awis_admin_render_content($sub_clean_content);
                                    // Strip out TipTap / ProseMirror internal slice attributes
                                    $html_to_edit = preg_replace('/\s*data-pm-[a-z0-9_-]+=(?:"[^"]*"|\'[^\']*\'|[^\s>]+)/i', '', $html_to_edit);
                                    echo $html_to_edit;
                                } else {
                                    echo '<p>' . nl2br(esc_html($sub_clean_content)) . '</p>';
                                }
                                ?>
                            </div>
                        </div>
                    </div>

                    <!-- Note of Changes Input Field -->
                    <div class="awis-form-row" style="margin-top:16px;">
                        <label for="awis-modal-note-input" class="awis-form-label">
                            <strong><?php esc_html_e('Note of changes', 'awis-submissions'); ?></strong>
                            <span class="description">(<?php esc_html_e('Recorded in submission history audit log', 'awis-submissions'); ?>)</span>
                        </label>
                        <input type="text" id="awis-modal-note-input" name="edit_note" class="widefat" placeholder="<?php esc_attr_e('e.g. Corrected typo in stanza 2, adjusted image formatting', 'awis-submissions'); ?>" style="padding:8px 12px; border-radius:6px; border:1px solid #8c8f94;">
                    </div>
                </div>

                <!-- Modal Footer -->
                <div class="awis-modal-footer">
                    <div class="awis-modal-stats">
                        <span id="awis-editor-word-count">0</span> <?php esc_html_e('words', 'awis-submissions'); ?> &bull; <span id="awis-editor-char-count">0</span> <?php esc_html_e('characters', 'awis-submissions'); ?>
                    </div>
                    <div class="awis-modal-actions">
                        <button type="button" class="button button-large awis-modal-cancel-btn">
                            <?php esc_html_e('Cancel', 'awis-submissions'); ?>
                        </button>
                        <button type="submit" class="button button-primary button-large" id="awis-modal-submit-btn">
                            <?php echo ($sub->status === 'Published') ? esc_html__('Save changes', 'awis-submissions') : esc_html__('Save corrections', 'awis-submissions'); ?>
                        </button>
                    </div>
                </div>
            </form>

        </div>
    </div>

    <!-- ── Inline Image Insertion Sub-Modal ───────────────────────────── -->
    <div id="awis-admin-img-modal" class="awis-img-modal-backdrop" style="display:none;" aria-hidden="true">
        <div class="awis-img-modal-card" role="dialog" aria-modal="true" aria-labelledby="awis-img-dialog-title">
            <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:14px; border-bottom:1px solid #dcdcde; padding-bottom:10px;">
                <h4 id="awis-img-dialog-title" style="margin:0; font-size:16px; font-weight:700; display:flex; align-items:center; gap:8px;">
                    <span class="dashicons dashicons-format-image" style="color:#2271b1;"></span>
                    <?php esc_html_e('Insert Image into Piece', 'awis-submissions'); ?>
                </h4>
                <button type="button" class="awis-img-modal-close" style="background:none; border:none; font-size:22px; cursor:pointer; color:#646970;">&times;</button>
            </div>

            <!-- Tabs -->
            <div class="awis-img-tabs">
                <button type="button" class="awis-img-tab active" data-pane="upload"><?php esc_html_e('Upload Image', 'awis-submissions'); ?></button>
                <button type="button" class="awis-img-tab" data-pane="medialib"><?php esc_html_e('Media Library', 'awis-submissions'); ?></button>
                <button type="button" class="awis-img-tab" data-pane="url"><?php esc_html_e('Image URL', 'awis-submissions'); ?></button>
            </div>

            <!-- Pane: Upload -->
            <div class="awis-img-pane" id="awis-img-pane-upload">
                <div class="awis-img-dropzone" id="awis-img-dropzone">
                    <span class="dashicons dashicons-cloud-upload" style="font-size:36px; width:36px; height:36px; color:#2271b1; margin-bottom:8px;"></span>
                    <p style="margin:0 0 8px 0; font-weight:600; font-size:13px;"><?php esc_html_e('Drag & drop an image here or browse from computer', 'awis-submissions'); ?></p>
                    <button type="button" class="button" id="awis-img-browse-btn"><?php esc_html_e('Choose File', 'awis-submissions'); ?></button>
                    <input type="file" id="awis-admin-file-picker" accept="image/jpeg,image/png,image/gif,image/webp" style="display:none;">
                </div>
                <div id="awis-img-upload-status" style="margin-top:8px; font-size:12px; display:none;"></div>
                <div id="awis-img-upload-preview" style="margin-top:10px; display:none; text-align:center;">
                    <img src="" style="max-height:120px; border-radius:6px; border:1px solid #ccd0d4;">
                </div>
            </div>

            <!-- Pane: WordPress Media Library -->
            <div class="awis-img-pane" id="awis-img-pane-medialib" style="display:none;">
                <div style="text-align:center; padding:24px 12px; border:1px dashed #c3c4c7; border-radius:8px; background:#f6f7f7;">
                    <p style="margin:0 0 12px 0; font-size:13px; color:#50575e;"><?php esc_html_e('Select or upload an image using WordPress Media Library.', 'awis-submissions'); ?></p>
                    <button type="button" class="button button-secondary button-large" id="awis-open-wp-media-btn">
                        <span class="dashicons dashicons-admin-media" style="margin-top:4px;"></span>
                        <?php esc_html_e('Open WordPress Media Library', 'awis-submissions'); ?>
                    </button>
                </div>
                <div id="awis-medialib-preview" style="margin-top:10px; display:none; text-align:center;">
                    <img src="" style="max-height:120px; border-radius:6px; border:1px solid #ccd0d4;">
                </div>
            </div>

            <!-- Pane: URL -->
            <div class="awis-img-pane" id="awis-img-pane-url" style="display:none;">
                <label style="display:block; font-size:12px; font-weight:600; margin-bottom:4px;"><?php esc_html_e('Image Web URL (HTTPS)', 'awis-submissions'); ?></label>
                <input type="url" id="awis-img-url-input" class="widefat" placeholder="https://example.com/photo.jpg" style="padding:6px 10px; border-radius:4px; border:1px solid #8c8f94;">
            </div>

            <!-- Caption -->
            <div style="margin-top:14px;">
                <label style="display:block; font-size:12px; font-weight:600; margin-bottom:4px;"><?php esc_html_e('Caption (optional)', 'awis-submissions'); ?></label>
                <input type="text" id="awis-img-caption-input" class="widefat" placeholder="<?php esc_attr_e('e.g. Photo taken during morning assembly', 'awis-submissions'); ?>" style="padding:6px 10px; border-radius:4px; border:1px solid #8c8f94;">
            </div>

            <!-- Alignment -->
            <div style="margin-top:12px;">
                <label style="display:block; font-size:12px; font-weight:600; margin-bottom:6px;"><?php esc_html_e('Alignment', 'awis-submissions'); ?></label>
                <div style="display:grid; grid-template-columns:repeat(3,1fr); gap:8px;">
                    <label style="display:flex; align-items:center; gap:6px; padding:6px 10px; border:1px solid #c3c4c7; border-radius:6px; cursor:pointer; background:#fff; font-size:13px;">
                        <input type="radio" name="awis_img_align" value="center" checked>
                        <span><?php esc_html_e('Center', 'awis-submissions'); ?></span>
                    </label>
                    <label style="display:flex; align-items:center; gap:6px; padding:6px 10px; border:1px solid #c3c4c7; border-radius:6px; cursor:pointer; background:#fff; font-size:13px;">
                        <input type="radio" name="awis_img_align" value="left">
                        <span><?php esc_html_e('Float Left', 'awis-submissions'); ?></span>
                    </label>
                    <label style="display:flex; align-items:center; gap:6px; padding:6px 10px; border:1px solid #c3c4c7; border-radius:6px; cursor:pointer; background:#fff; font-size:13px;">
                        <input type="radio" name="awis_img_align" value="right">
                        <span><?php esc_html_e('Float Right', 'awis-submissions'); ?></span>
                    </label>
                </div>
            </div>

            <!-- Footer -->
            <div style="display:flex; justify-content:flex-end; gap:8px; margin-top:18px; border-top:1px solid #dcdcde; padding-top:12px;">
                <button type="button" class="button" id="awis-img-cancel-btn"><?php esc_html_e('Cancel', 'awis-submissions'); ?></button>
                <button type="button" class="button button-primary" id="awis-img-confirm-btn"><?php esc_html_e('Insert into piece', 'awis-submissions'); ?></button>
            </div>
        </div>
    </div>

    <!-- ── Visual Editor Modal CSS ────────────────────────────────────── -->
    <style>
        /* Modal Backdrop */
        .awis-modal-backdrop {
            position: fixed;
            top: 0;
            left: 0;
            width: 100%;
            height: 100%;
            background: rgba(15, 23, 42, 0.7);
            backdrop-filter: blur(4px);
            -webkit-backdrop-filter: blur(4px);
            z-index: 100000;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 24px;
            box-sizing: border-box;
            animation: awisModalFadeIn 0.2s ease-out;
        }
        @keyframes awisModalFadeIn {
            from { opacity: 0; }
            to { opacity: 1; }
        }
        .awis-modal-dialog {
            background: #ffffff;
            border-radius: 12px;
            box-shadow: 0 20px 40px -10px rgba(0, 0, 0, 0.35), 0 0 0 1px rgba(0, 0, 0, 0.08);
            width: 100%;
            max-width: 960px;
            max-height: 92vh;
            display: flex;
            flex-direction: column;
            overflow: hidden;
            animation: awisModalSlideUp 0.25s cubic-bezier(0.16, 1, 0.3, 1);
        }
        @keyframes awisModalSlideUp {
            from { transform: translateY(16px) scale(0.98); opacity: 0; }
            to { transform: translateY(0) scale(1); opacity: 1; }
        }
        .awis-modal-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            padding: 16px 24px;
            background: #f6f7f7;
            border-bottom: 1px solid #dcdcde;
            flex: none;
        }
        .awis-modal-title-wrap {
            display: flex;
            align-items: center;
            gap: 12px;
        }
        .awis-modal-close {
            background: none;
            border: none;
            font-size: 26px;
            line-height: 1;
            color: #646970;
            cursor: pointer;
            padding: 4px 8px;
            border-radius: 4px;
            transition: all 0.15s;
        }
        .awis-modal-close:hover {
            background: #e0e0e0;
            color: #1d2327;
        }
        .awis-modal-form {
            display: flex;
            flex-direction: column;
            flex: 1;
            overflow: hidden;
            margin: 0;
        }
        .awis-modal-body {
            padding: 20px 24px;
            overflow-y: auto;
            flex: 1;
        }
        .awis-modal-footer {
            display: flex;
            justify-content: space-between;
            align-items: center;
            padding: 14px 24px;
            background: #f6f7f7;
            border-top: 1px solid #dcdcde;
            flex: none;
        }
        .awis-title-input {
            font-size: 16px;
            font-weight: 600;
            padding: 8px 12px;
            border-radius: 6px;
            border: 1px solid #8c8f94;
            color: #1d2327;
        }
        .awis-title-input:focus {
            border-color: #2271b1;
            box-shadow: 0 0 0 1px #2271b1;
            outline: none;
        }
        .awis-editor-badge {
            font-size: 11px;
            font-weight: 600;
            background: #f0f6fc;
            color: #2271b1;
            padding: 3px 10px;
            border-radius: 12px;
            border: 1px solid #cce5ff;
            display: inline-flex;
            align-items: center;
        }

        /* Rich Editor Shell */
        .awis-admin-editor-container {
            border: 1px solid #8c8f94;
            border-radius: 8px;
            overflow: hidden;
            background: #fff;
            box-shadow: 0 1px 2px rgba(0,0,0,0.05);
            display: flex;
            flex-direction: column;
        }
        .awis-admin-editor-container:focus-within {
            border-color: #2271b1;
            box-shadow: 0 0 0 1px #2271b1;
        }
        .awis-admin-toolbar {
            display: flex;
            align-items: center;
            gap: 3px;
            padding: 8px 12px;
            background: #f6f7f7;
            border-bottom: 1px solid #dcdcde;
            flex-wrap: wrap;
            user-select: none;
            position: sticky;
            top: 0;
            z-index: 10;
        }
        .awis-tb-group {
            display: inline-flex;
            align-items: center;
            gap: 2px;
        }
        .awis-tb-sep {
            width: 1px;
            height: 20px;
            background: #dcdcde;
            margin: 0 5px;
        }
        .awis-tb-btn {
            background: #fff;
            border: 1px solid #c3c4c7;
            border-radius: 4px;
            padding: 4px 8px;
            min-width: 28px;
            height: 28px;
            font-size: 13px;
            color: #2c3338;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 4px;
            transition: all 0.15s ease;
        }
        .awis-tb-btn:hover {
            background: #f0f0f1;
            border-color: #2271b1;
            color: #2271b1;
        }
        .awis-tb-btn.active {
            background: #2271b1;
            border-color: #2271b1;
            color: #fff;
        }
        .awis-tb-btn.active svg {
            stroke: #fff;
        }
        .awis-tb-btn-img {
            background: #fff8e5;
            border-color: #dba617;
            color: #8a6d00;
            font-weight: 600;
            padding: 4px 10px;
        }
        .awis-tb-btn-img:hover {
            background: #f0c33c;
            color: #1d2327;
            border-color: #c79810;
        }

        /* Editor Visual Surface (Matches Student Editor & Article Reader) */
        .awis-admin-editor-surface {
            min-height: 460px;
            max-height: 75vh;
            resize: vertical;
            overflow-y: auto;
            padding: 20px 24px 60px 24px;
            font-family: 'Inter', 'Noto Sans Malayalam', -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Helvetica Neue", sans-serif;
            font-size: 16px;
            line-height: 1.8;
            color: #1d2327;
            outline: none;
            word-break: break-word;
            background: #ffffff;
            cursor: text;
            box-sizing: border-box;
        }
        .awis-admin-editor-surface p, .awis-admin-editor-surface div {
            margin: 0 0 16px;
            line-height: 1.8;
        }
        .awis-admin-editor-surface h2 {
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
            font-size: 22px;
            font-weight: 700;
            letter-spacing: -0.02em;
            margin: 28px 0 12px;
            color: #1d2327;
            clear: both;
        }
        .awis-admin-editor-surface h3 {
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
            font-size: 19px;
            font-weight: 600;
            letter-spacing: -0.01em;
            margin: 20px 0 10px;
            color: #1d2327;
        }
        .awis-admin-editor-surface blockquote {
            border-left: 4px solid #ffb703;
            padding: 12px 20px;
            margin: 18px 0;
            background: #fffdf6;
            font-style: italic;
            color: #334155;
            border-radius: 0 8px 8px 0;
        }
        .awis-admin-editor-surface ul, .awis-admin-editor-surface ol {
            padding-left: 26px;
            margin: 10px 0 16px;
        }
        .awis-admin-editor-surface li {
            margin-bottom: 6px;
        }
        .awis-admin-editor-surface hr {
            border: none;
            border-top: 2px dashed #dcdcde;
            margin: 24px 0;
        }

        /* Inline Figures inside Editor Surface */
        .awis-admin-editor-surface figure.article-inline-img {
            position: relative;
            margin: 24px 0;
            clear: both;
            display: block;
            text-align: center;
            max-width: 100%;
        }
        .awis-admin-editor-surface figure.article-inline-img.align-center {
            margin: 24px auto;
            text-align: center;
        }
        .awis-admin-editor-surface figure.article-inline-img.align-left {
            float: left;
            margin: 8px 24px 16px 0;
            max-width: 48%;
            text-align: left;
        }
        .awis-admin-editor-surface figure.article-inline-img.align-right {
            float: right;
            margin: 8px 0 16px 24px;
            max-width: 48%;
            text-align: right;
        }
        .awis-admin-editor-surface figure.article-inline-img img {
            max-width: 100%;
            height: auto;
            border-radius: 8px;
            border: 1px solid #c3c4c7;
            box-shadow: 0 2px 8px rgba(0,0,0,0.08);
            display: inline-block;
        }
        .awis-admin-editor-surface figure.article-inline-img figcaption {
            font-size: 13px;
            color: #646970;
            font-style: italic;
            margin-top: 6px;
            display: block;
            text-align: center;
        }

        /* Hover Action Bar on Inline Images */
        .awis-admin-editor-surface figure.article-inline-img .awis-img-tools {
            position: absolute;
            top: 8px;
            right: 8px;
            display: none;
            background: rgba(255, 255, 255, 0.96);
            border: 1px solid #8c8f94;
            border-radius: 6px;
            padding: 3px 6px;
            gap: 4px;
            box-shadow: 0 2px 8px rgba(0,0,0,0.18);
            z-index: 100;
        }
        .awis-admin-editor-surface figure.article-inline-img:hover .awis-img-tools {
            display: flex;
        }
        .awis-img-tool-btn {
            background: none;
            border: 1px solid transparent;
            border-radius: 4px;
            cursor: pointer;
            font-size: 11px;
            font-weight: 700;
            padding: 3px 6px;
            color: #1d2327;
            transition: all 0.15s;
        }
        .awis-img-tool-btn:hover {
            background: #f0f0f1;
            border-color: #8c8f94;
        }
        .awis-img-tool-btn.btn-del:hover {
            background: #fcf0f1;
            color: #d63638;
            border-color: #d63638;
        }

        /* Image Insertion Sub-Modal */
        .awis-img-modal-backdrop {
            position: fixed;
            top: 0;
            left: 0;
            width: 100%;
            height: 100%;
            background: rgba(15, 23, 42, 0.75);
            z-index: 100050;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 20px;
            box-sizing: border-box;
        }
        .awis-img-modal-card {
            background: #ffffff;
            border-radius: 12px;
            box-shadow: 0 20px 40px rgba(0, 0, 0, 0.35);
            max-width: 500px;
            width: 100%;
            padding: 22px 24px;
        }
        .awis-img-tabs {
            display: flex;
            border: 1px solid #c3c4c7;
            border-radius: 6px;
            overflow: hidden;
            margin-bottom: 14px;
        }
        .awis-img-tab {
            flex: 1;
            padding: 8px 10px;
            font-weight: 600;
            font-size: 13px;
            background: #f6f7f7;
            border: none;
            cursor: pointer;
            border-right: 1px solid #c3c4c7;
            transition: all 0.15s;
        }
        .awis-img-tab:last-child {
            border-right: none;
        }
        .awis-img-tab.active {
            background: #2271b1;
            color: #ffffff;
        }
        .awis-img-dropzone {
            border: 2px dashed #2271b1;
            border-radius: 8px;
            padding: 20px;
            text-align: center;
            background: #f8fbff;
            cursor: pointer;
            display: flex;
            flex-direction: column;
            align-items: center;
            transition: background 0.2s;
        }
        .awis-img-dropzone:hover {
            background: #edf5ff;
        }

        /* Detail View Content Box (when viewing piece without modal) */
        .awis-piece-box {
            font-family: 'Inter', 'Noto Sans Malayalam', -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Helvetica Neue", sans-serif;
            font-size: 16px;
            line-height: 1.8;
            color: #1d2327;
            word-break: break-word;
            margin: 16px 0 24px;
        }
        .awis-piece-box::after {
            content: "";
            display: table;
            clear: both;
        }
        .awis-piece-box p, .awis-piece-box div {
            margin: 0 0 16px;
            line-height: 1.8;
        }
        .awis-piece-box h2 {
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
            font-size: 22px;
            font-weight: 700;
            letter-spacing: -0.02em;
            margin: 32px 0 14px;
            color: #1d2327;
            clear: both;
        }
        .awis-piece-box h3 {
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
            font-size: 18px;
            font-weight: 600;
            letter-spacing: -0.01em;
            margin: 24px 0 10px;
            color: #1d2327;
            clear: both;
        }
        .awis-piece-box blockquote {
            border-left: 4px solid #ffb703;
            padding: 12px 20px;
            margin: 18px 0;
            background: #fffdf6;
            font-style: italic;
            color: #334155;
            border-radius: 0 8px 8px 0;
            clear: both;
        }
        .awis-piece-box figure, .awis-piece-box figure.article-inline-img {
            position: relative;
            margin: 22px 0;
            clear: both;
            display: block;
            text-align: center;
            max-width: 100%;
        }
        .awis-piece-box figure.align-left, .awis-piece-box figure.article-inline-img.align-left {
            float: left;
            margin: 8px 24px 16px 0;
            max-width: 44%;
            text-align: left;
            clear: left;
        }
        .awis-piece-box figure.align-right, .awis-piece-box figure.article-inline-img.align-right {
            float: right;
            margin: 8px 0 16px 24px;
            max-width: 44%;
            text-align: right;
            clear: right;
        }
        .awis-piece-box figure.align-center, .awis-piece-box figure.article-inline-img.align-center {
            margin: 24px auto;
            text-align: center;
            clear: both;
        }
        .awis-piece-box figure img {
            max-width: 100%;
            height: auto;
            border-radius: 10px;
            border: 1px solid #c3c4c7;
            box-shadow: 0 2px 6px rgba(0,0,0,0.08);
            display: block;
        }
        .awis-piece-box figure figcaption {
            font-size: 13px;
            font-style: italic;
            color: #646970;
            margin-top: 6px;
            text-align: center;
            display: block;
        }
        .awis-piece-box .awis-img-tools, .awis-piece-box .img-inline-tools {
            display: none !important;
        }
    </style>

    <!-- ── Visual Editor Modal JavaScript ─────────────────────────────── -->
    <script>
    (function(){
        var modal = document.getElementById('awis-admin-editor-modal');
        var openBtns = document.querySelectorAll('.awis-open-editor-btn, #awis-open-edit-btn, #awis-open-edit-pub-btn');
        var closeBtn = document.querySelector('.awis-modal-close');
        var cancelBtn = document.querySelector('.awis-modal-cancel-btn');
        var form = document.getElementById('awis-admin-modal-form');
        var surface = document.getElementById('awis-admin-editor-surface');
        var hiddenContent = document.getElementById('awis-admin-hidden-content');
        var titleInput = document.getElementById('awis-modal-title-input');
        var toolbar = document.getElementById('awisEditorToolbar');
        var wordCountEl = document.getElementById('awis-editor-word-count');
        var charCountEl = document.getElementById('awis-editor-char-count');

        // Image sub-modal elements
        var imgModal = document.getElementById('awis-admin-img-modal');
        var tbInsertImgBtn = document.getElementById('awisTbInsertImgBtn');
        var imgModalClose = document.querySelector('.awis-img-modal-close');
        var imgCancelBtn = document.getElementById('awis-img-cancel-btn');
        var imgConfirmBtn = document.getElementById('awis-img-confirm-btn');
        var imgTabs = document.querySelectorAll('.awis-img-tab');
        var imgPanes = document.querySelectorAll('.awis-img-pane');
        var filePicker = document.getElementById('awis-admin-file-picker');
        var browseBtn = document.getElementById('awis-img-browse-btn');
        var dropzone = document.getElementById('awis-img-dropzone');
        var uploadStatus = document.getElementById('awis-img-upload-status');
        var uploadPreview = document.getElementById('awis-img-upload-preview');
        var wpMediaBtn = document.getElementById('awis-open-wp-media-btn');
        var medialibPreview = document.getElementById('awis-medialib-preview');
        var imgUrlInput = document.getElementById('awis-img-url-input');
        var imgCaptionInput = document.getElementById('awis-img-caption-input');

        var savedSelectionRange = null;
        var activeUploadedUrl = '';
        var wpMediaFrame = null;

        // Set default paragraph separator to <p>
        try {
            document.execCommand('defaultParagraphSeparator', false, 'p');
        } catch(e) {}

        function ensureImageTools(container) {
            if (!container) return;
            var figures = container.querySelectorAll('figure.article-inline-img');
            figures.forEach(function(fig) {
                fig.setAttribute('contenteditable', 'false');
                if (!fig.querySelector('.awis-img-tools')) {
                    var tools = document.createElement('div');
                    tools.className = 'awis-img-tools';
                    tools.setAttribute('contenteditable', 'false');
                    tools.innerHTML = 
                        '<button type="button" class="awis-img-tool-btn btn-align" data-align="left" title="Float Left">⇦ Left</button>' +
                        '<button type="button" class="awis-img-tool-btn btn-align" data-align="center" title="Center">↔ Center</button>' +
                        '<button type="button" class="awis-img-tool-btn btn-align" data-align="right" title="Float Right">⇨ Right</button>' +
                        '<button type="button" class="awis-img-tool-btn btn-del" title="Delete Image">✕ Remove</button>';
                    fig.appendChild(tools);
                }
            });
        }

        function saveSelection() {
            if (!surface) return;
            var sel = window.getSelection();
            if (sel && sel.rangeCount > 0) {
                var range = sel.getRangeAt(0);
                if (surface.contains(range.commonAncestorContainer)) {
                    savedSelectionRange = range.cloneRange();
                }
            }
        }

        function restoreSelection() {
            if (!savedSelectionRange || !surface) return;
            var sel = window.getSelection();
            sel.removeAllRanges();
            sel.addRange(savedSelectionRange);
        }

        function updateStats() {
            if (!surface) return;
            var text = (surface.innerText || surface.textContent || '').trim();
            var chars = text.length;
            var words = text ? text.split(/\s+/).filter(Boolean).length : 0;
            if (charCountEl) charCountEl.textContent = chars;
            if (wordCountEl) wordCountEl.textContent = words;
        }

        function placeCaretAtStart(el) {
            if (!el) return;
            el.focus();
            try {
                var range = document.createRange();
                var sel = window.getSelection();
                range.selectNodeContents(el);
                range.collapse(true);
                sel.removeAllRanges();
                sel.addRange(range);
            } catch (err) {}
        }

        function isNodeVisuallyEmpty(node) {
            if (!node) return true;
            if (node.nodeType === 3) {
                return (node.textContent || '').replace(/[\u200B-\u200D\uFEFF\s\u00A0]/g, '').length === 0;
            }
            if (node.nodeType === 1) {
                if (node.querySelector && node.querySelector('img, figure, table')) return false;
                var txt = (node.textContent || '').replace(/[\u200B-\u200D\uFEFF\s\u00A0]/g, '');
                return txt.length === 0;
            }
            return true;
        }

        function isCaretAtEndOfNode(container, sel) {
            if (!container || !sel || !sel.rangeCount) return false;
            try {
                var range = sel.getRangeAt(0);
                var testRange = document.createRange();
                testRange.selectNodeContents(container);
                testRange.setStart(range.endContainer, range.endOffset);
                var textAfter = (testRange.toString() || '').replace(/[\u200B-\u200D\uFEFF\s\u00A0]/g, '');
                if (textAfter.length > 0) return false;
                var clone = testRange.cloneContents();
                return clone.querySelectorAll('img, figure, table').length === 0;
            } catch (e) {
                return false;
            }
        }

        function updateToolbarState() {
            if (!toolbar) return;
            var curBlock = '';
            var sel = window.getSelection();
            if (sel && sel.anchorNode && surface && surface.contains(sel.anchorNode)) {
                var n = sel.anchorNode;
                while (n && n !== surface) {
                    if (/^(BLOCKQUOTE|H2|H3|H1|P)$/i.test(n.nodeName)) {
                        curBlock = n.nodeName.toLowerCase();
                        break;
                    }
                    n = n.parentNode;
                }
            }
            if (!curBlock) {
                try {
                    curBlock = (document.queryCommandValue('formatBlock') || '').toLowerCase().replace(/[<>]/g, '');
                } catch(e) {}
            }

            var isBold = false, isItalic = false, isUnderline = false, isStrike = false;
            try { isBold = document.queryCommandState('bold'); } catch(e){}
            try { isItalic = document.queryCommandState('italic'); } catch(e){}
            try { isUnderline = document.queryCommandState('underline'); } catch(e){}
            try { isStrike = document.queryCommandState('strikeThrough'); } catch(e){}
            var isUL = false, isOL = false;
            try { isUL = document.queryCommandState('insertUnorderedList'); } catch(e){}
            try { isOL = document.queryCommandState('insertOrderedList'); } catch(e){}

            toolbar.querySelectorAll('.awis-tb-btn[data-cmd="formatBlock"]').forEach(function(btn) {
                var v = (btn.getAttribute('data-val') || '').toLowerCase();
                btn.classList.toggle('active', v === curBlock || (v === 'p' && (curBlock === 'p' || curBlock === 'div' || !curBlock)));
            });

            var boldBtn = toolbar.querySelector('.awis-tb-btn[data-cmd="bold"]');
            if (boldBtn) boldBtn.classList.toggle('active', !!isBold);

            var italicBtn = toolbar.querySelector('.awis-tb-btn[data-cmd="italic"]');
            if (italicBtn) italicBtn.classList.toggle('active', !!isItalic);

            var uBtn = toolbar.querySelector('.awis-tb-btn[data-cmd="underline"]');
            if (uBtn) uBtn.classList.toggle('active', !!isUnderline);

            var sBtn = toolbar.querySelector('.awis-tb-btn[data-cmd="strikeThrough"]');
            if (sBtn) sBtn.classList.toggle('active', !!isStrike);

            var ulBtn = toolbar.querySelector('.awis-tb-btn[data-cmd="insertUnorderedList"]');
            if (ulBtn) ulBtn.classList.toggle('active', !!isUL);

            var olBtn = toolbar.querySelector('.awis-tb-btn[data-cmd="insertOrderedList"]');
            if (olBtn) olBtn.classList.toggle('active', !!isOL);
        }

        function applyCommand(cmd, val) {
            if (!surface) return;
            surface.focus();
            restoreSelection();

            if (cmd === 'formatBlock') {
                var tag = (val || 'p').toLowerCase();
                var sel = window.getSelection();
                var insideBq = null;
                if (sel && sel.anchorNode && surface.contains(sel.anchorNode)) {
                    var n = sel.anchorNode;
                    while (n && n !== surface) {
                        if (n.nodeName === 'BLOCKQUOTE') { insideBq = n; break; }
                        n = n.parentNode;
                    }
                }

                // If user clicks Quote button while already inside a blockquote: toggle off to <p>
                if (tag === 'blockquote' && insideBq) {
                    var p = document.createElement('p');
                    p.innerHTML = insideBq.innerHTML || '<br>';
                    insideBq.parentNode.replaceChild(p, insideBq);
                    var r = document.createRange();
                    r.selectNodeContents(p);
                    r.collapse(false);
                    sel.removeAllRanges();
                    sel.addRange(r);
                    saveSelection();
                    updateToolbarState();
                    updateStats();
                    return;
                }

                // If user clicks P button while inside a blockquote: convert/unwrap to <p>
                if (tag === 'p' && insideBq) {
                    var p = document.createElement('p');
                    p.innerHTML = insideBq.innerHTML || '<br>';
                    insideBq.parentNode.replaceChild(p, insideBq);
                    var r = document.createRange();
                    r.selectNodeContents(p);
                    r.collapse(false);
                    sel.removeAllRanges();
                    sel.addRange(r);
                    saveSelection();
                    updateToolbarState();
                    updateStats();
                    return;
                }

                var ok = false;
                try {
                    ok = document.execCommand('formatBlock', false, '<' + tag + '>');
                } catch(e) { ok = false; }
                if (!ok) {
                    try {
                        ok = document.execCommand('formatBlock', false, tag);
                    } catch(e) { ok = false; }
                }
                if (!ok && tag === 'p') {
                    if (sel && sel.anchorNode) {
                        var block = sel.anchorNode;
                        while (block && block !== surface && !/^(H1|H2|H3|H4|P|DIV|BLOCKQUOTE|LI)$/i.test(block.nodeName)) {
                            block = block.parentNode;
                        }
                        if (block && block !== surface && block.nodeName !== 'P') {
                            var p = document.createElement('p');
                            p.innerHTML = block.innerHTML || '<br>';
                            block.parentNode.replaceChild(p, block);
                            var r = document.createRange();
                            r.selectNodeContents(p);
                            r.collapse(false);
                            sel.removeAllRanges();
                            sel.addRange(r);
                        }
                    }
                }
            } else {
                document.execCommand(cmd, false, val || null);
            }

            saveSelection();
            updateToolbarState();
            updateStats();
        }

        // Toolbar Button Listeners
        if (toolbar) {
            toolbar.addEventListener('mousedown', function(e) {
                if (e.target.closest('.awis-tb-btn')) {
                    e.preventDefault();
                    saveSelection();
                }
            });

            toolbar.addEventListener('click', function(e) {
                var btn = e.target.closest('.awis-tb-btn');
                if (!btn || btn.id === 'awisTbInsertImgBtn') return;
                var cmd = btn.getAttribute('data-cmd');
                var val = btn.getAttribute('data-val') || null;
                if (!cmd) return;
                e.preventDefault();
                applyCommand(cmd, val);
            });
        }

        // Surface Listeners
        if (surface) {
            surface.addEventListener('click', function(e) {
                var delBtn = e.target.closest('.btn-del');
                if (delBtn) {
                    e.preventDefault();
                    var fig = delBtn.closest('.article-inline-img');
                    if (fig) {
                        fig.remove();
                        updateStats();
                    }
                    return;
                }

                var alignBtn = e.target.closest('.btn-align');
                if (alignBtn) {
                    e.preventDefault();
                    var figAlign = alignBtn.closest('.article-inline-img');
                    var alignVal = alignBtn.getAttribute('data-align');
                    if (figAlign && alignVal) {
                        figAlign.classList.remove('align-left', 'align-center', 'align-right');
                        figAlign.classList.add('align-' + alignVal);
                    }
                    return;
                }

                // Clicking below the lowest element in editor canvas creates/focuses next paragraph
                var last = surface.lastElementChild;
                if (last) {
                    var lastRect = last.getBoundingClientRect();
                    if (e.clientY > lastRect.bottom) {
                        var targetP = null;
                        if (last.nodeName === 'P' && isNodeVisuallyEmpty(last)) {
                            targetP = last;
                        } else {
                            targetP = document.createElement('p');
                            targetP.innerHTML = '<br>';
                            surface.appendChild(targetP);
                        }
                        placeCaretAtStart(targetP);
                        updateStats();
                        updateToolbarState();
                    }
                }
            });

            surface.addEventListener('keydown', function(e) {
                var sel = window.getSelection();
                if (!sel || !sel.rangeCount) return;

                // Find if caret is inside a blockquote
                var bq = null;
                var curr = sel.anchorNode;
                while (curr && curr !== surface) {
                    if (curr.nodeName === 'BLOCKQUOTE') {
                        bq = curr;
                        break;
                    }
                    curr = curr.parentNode;
                }

                // 1. Ctrl+Enter or Cmd+Enter: Instant breakout from quote or block
                if ((e.ctrlKey || e.metaKey) && e.key === 'Enter') {
                    e.preventDefault();
                    var targetBlock = bq || (function() {
                        var b = sel.anchorNode;
                        while (b && b.parentNode !== surface && b !== surface) b = b.parentNode;
                        return b;
                    })();
                    var newP = document.createElement('p');
                    newP.innerHTML = '<br>';
                    if (targetBlock && targetBlock !== surface) {
                        targetBlock.insertAdjacentElement('afterend', newP);
                    } else {
                        surface.appendChild(newP);
                    }
                    placeCaretAtStart(newP);
                    updateStats();
                    updateToolbarState();
                    return;
                }

                // 2. Down Arrow at the end of a quote: move to / create next paragraph
                if (e.key === 'ArrowDown' && !e.shiftKey && !e.altKey) {
                    if (bq && isCaretAtEndOfNode(bq, sel)) {
                        if (!bq.nextElementSibling) {
                            e.preventDefault();
                            var newP = document.createElement('p');
                            newP.innerHTML = '<br>';
                            bq.insertAdjacentElement('afterend', newP);
                            placeCaretAtStart(newP);
                            updateStats();
                            updateToolbarState();
                            return;
                        }
                    }
                }

                // 3. Enter key handling
                if (e.key === 'Enter' && !e.shiftKey) {
                    if (bq) {
                        var block = sel.anchorNode;
                        while (block && block.parentNode !== bq && block !== bq) {
                            block = block.parentNode;
                        }

                        var li = null;
                        var n = sel.anchorNode;
                        while (n && n !== bq && n !== surface) {
                            if (n.nodeName === 'LI') { li = n; break; }
                            n = n.parentNode;
                        }

                        // Case A: Inside a list in bq on an empty bullet -> breakout of list and quote!
                        if (li && isNodeVisuallyEmpty(li)) {
                            e.preventDefault();
                            var parentList = li.parentNode;
                            li.remove();
                            if (parentList && parentList.children.length === 0) {
                                parentList.remove();
                            }
                            var newP = document.createElement('p');
                            newP.innerHTML = '<br>';
                            bq.insertAdjacentElement('afterend', newP);
                            placeCaretAtStart(newP);
                            updateStats();
                            updateToolbarState();
                            return;
                        }

                        // Case B: Current block in bq is empty -> breakout to next paragraph!
                        if (block && block !== bq && isNodeVisuallyEmpty(block)) {
                            e.preventDefault();
                            block.remove();
                            var newP = document.createElement('p');
                            newP.innerHTML = '<br>';
                            bq.insertAdjacentElement('afterend', newP);
                            placeCaretAtStart(newP);
                            updateStats();
                            updateToolbarState();
                            return;
                        }

                        // Case C: Entire bq is empty -> convert back to paragraph
                        if (isNodeVisuallyEmpty(bq)) {
                            e.preventDefault();
                            var newP = document.createElement('p');
                            newP.innerHTML = '<br>';
                            bq.parentNode.replaceChild(newP, bq);
                            placeCaretAtStart(newP);
                            updateStats();
                            updateToolbarState();
                            return;
                        }

                        // Case D: If not in a list and at the end of the quote text -> start next line!
                        if (!li && isCaretAtEndOfNode(bq, sel)) {
                            e.preventDefault();
                            while (bq.lastChild && (bq.lastChild.nodeName === 'BR' || (bq.lastChild.nodeType === 3 && !bq.lastChild.textContent.trim()))) {
                                bq.removeChild(bq.lastChild);
                            }
                            var newP = document.createElement('p');
                            newP.innerHTML = '<br>';
                            bq.insertAdjacentElement('afterend', newP);
                            placeCaretAtStart(newP);
                            updateStats();
                            updateToolbarState();
                            return;
                        }
                    }

                    try {
                        document.execCommand('defaultParagraphSeparator', false, 'p');
                    } catch(err) {}
                }
            });

            surface.addEventListener('input', function() {
                updateStats();
                updateToolbarState();
            });

            surface.addEventListener('keyup', function() {
                saveSelection();
                updateToolbarState();
            });

            surface.addEventListener('mouseup', function() {
                saveSelection();
                updateToolbarState();
            });
        }

        // Escape HTML helper
        function escapeHtml(str) {
            return (str || '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
        }

        function insertImageHtml(imgUrl, captionText, align) {
            if (!surface) return;
            surface.focus();
            restoreSelection();

            var alignClass = align === 'left' ? 'align-left' : (align === 'right' ? 'align-right' : 'align-center');
            var safeCaption = captionText ? escapeHtml(captionText.trim()) : '';

            var fig = document.createElement('figure');
            fig.className = 'article-inline-img ' + alignClass;
            fig.setAttribute('contenteditable', 'false');

            var img = document.createElement('img');
            img.src = imgUrl;
            img.alt = safeCaption || 'Article Illustration';
            fig.appendChild(img);

            if (safeCaption) {
                var cap = document.createElement('figcaption');
                cap.textContent = captionText.trim();
                fig.appendChild(cap);
            }

            var tools = document.createElement('div');
            tools.className = 'awis-img-tools';
            tools.setAttribute('contenteditable', 'false');
            tools.innerHTML = 
                '<button type="button" class="awis-img-tool-btn btn-align" data-align="left" title="Float Left">⇦ Left</button>' +
                '<button type="button" class="awis-img-tool-btn btn-align" data-align="center" title="Center">↔ Center</button>' +
                '<button type="button" class="awis-img-tool-btn btn-align" data-align="right" title="Float Right">⇨ Right</button>' +
                '<button type="button" class="awis-img-tool-btn btn-del" title="Delete Image">✕ Remove</button>';
            fig.appendChild(tools);

            var pAfter = document.createElement('p');
            pAfter.innerHTML = '<br>';

            var sel = window.getSelection();
            var range;
            if (sel && sel.rangeCount > 0 && surface.contains(sel.anchorNode)) {
                range = sel.getRangeAt(0);
            } else {
                range = document.createRange();
                range.selectNodeContents(surface);
                range.collapse(false);
                sel.removeAllRanges();
                sel.addRange(range);
            }

            range.deleteContents();
            range.insertNode(pAfter);
            range.insertNode(fig);

            var nextRange = document.createRange();
            nextRange.selectNodeContents(pAfter);
            nextRange.collapse(true);
            sel.removeAllRanges();
            sel.addRange(nextRange);

            saveSelection();
            updateStats();
        }

        // Clean HTML for Form Submission
        function getCleanHtml() {
            if (!surface) return '';
            var clone = surface.cloneNode(true);
            clone.querySelectorAll('.awis-img-tools, .img-inline-tools').forEach(function(el) {
                el.remove();
            });
            return clone.innerHTML.trim();
        }

        if (form) {
            form.addEventListener('submit', function(e) {
                var cleanHtml = getCleanHtml();
                var textOnly = cleanHtml.replace(/<[^>]+>/g, '').trim();
                if (textOnly.length < 5) {
                    e.preventDefault();
                    alert('Please enter at least a few sentences of article content.');
                    return;
                }
                if (hiddenContent) {
                    hiddenContent.value = cleanHtml;
                }
            });
        }

        // Modal Open / Close
        function openModal() {
            if (!modal) return;
            ensureImageTools(surface);
            updateToolbarState();
            updateStats();
            modal.style.display = 'flex';
            modal.setAttribute('aria-hidden', 'false');
            document.body.style.overflow = 'hidden';
            if (titleInput) {
                titleInput.focus();
            }
        }

        function closeModal() {
            if (!modal) return;
            modal.style.display = 'none';
            modal.setAttribute('aria-hidden', 'true');
            document.body.style.overflow = '';
            closeImgModal();
        }

        openBtns.forEach(function(btn) {
            btn.addEventListener('click', function(e) {
                e.preventDefault();
                openModal();
            });
        });

        if (closeBtn) closeBtn.addEventListener('click', closeModal);
        if (cancelBtn) cancelBtn.addEventListener('click', closeModal);

        if (modal) {
            modal.addEventListener('click', function(e) {
                if (e.target === modal) {
                    closeModal();
                }
            });
        }

        document.addEventListener('keydown', function(e) {
            if (e.key === 'Escape') {
                if (imgModal && imgModal.style.display !== 'none') {
                    closeImgModal();
                } else if (modal && modal.style.display !== 'none') {
                    closeModal();
                }
            }
        });

        // Image Sub-Modal Functions
        function openImgModal() {
            saveSelection();
            activeUploadedUrl = '';
            if (imgUrlInput) imgUrlInput.value = '';
            if (imgCaptionInput) imgCaptionInput.value = '';
            if (uploadStatus) { uploadStatus.style.display = 'none'; uploadStatus.textContent = ''; }
            if (uploadPreview) { uploadPreview.style.display = 'none'; }
            if (medialibPreview) { medialibPreview.style.display = 'none'; }
            if (filePicker) filePicker.value = '';

            imgTabs.forEach(function(tab) { tab.classList.remove('active'); });
            imgPanes.forEach(function(pane) { pane.style.display = 'none'; });
            var firstTab = document.querySelector('.awis-img-tab[data-pane="upload"]');
            var firstPane = document.getElementById('awis-img-pane-upload');
            if (firstTab) firstTab.classList.add('active');
            if (firstPane) firstPane.style.display = 'block';

            if (imgModal) {
                imgModal.style.display = 'flex';
                imgModal.setAttribute('aria-hidden', 'false');
            }
        }

        function closeImgModal() {
            if (imgModal) {
                imgModal.style.display = 'none';
                imgModal.setAttribute('aria-hidden', 'true');
            }
        }

        if (tbInsertImgBtn) tbInsertImgBtn.addEventListener('click', function(e) {
            e.preventDefault();
            openImgModal();
        });
        if (imgModalClose) imgModalClose.addEventListener('click', closeImgModal);
        if (imgCancelBtn) imgCancelBtn.addEventListener('click', closeImgModal);

        if (imgModal) {
            imgModal.addEventListener('click', function(e) {
                if (e.target === imgModal) closeImgModal();
            });
        }

        imgTabs.forEach(function(tab) {
            tab.addEventListener('click', function() {
                var paneId = 'awis-img-pane-' + tab.getAttribute('data-pane');
                imgTabs.forEach(function(t) { t.classList.remove('active'); });
                imgPanes.forEach(function(p) { p.style.display = 'none'; });
                tab.classList.add('active');
                var targetPane = document.getElementById(paneId);
                if (targetPane) targetPane.style.display = 'block';
            });
        });

        function uploadFile(file) {
            if (!file) return;
            if (!file.type.match(/^image\/(jpeg|png|gif|webp)$/i)) {
                alert('Only JPG, PNG, GIF, or WebP images are allowed.');
                return;
            }
            if (file.size > 10 * 1024 * 1024) {
                alert('Image file size must be under 10 MB.');
                return;
            }

            if (uploadStatus) {
                uploadStatus.style.display = 'block';
                uploadStatus.style.color = '#2271b1';
                uploadStatus.textContent = 'Uploading image...';
            }

            var nonce = modal.getAttribute('data-nonce') || '';
            var fd = new FormData();
            fd.append('action', 'awis_upload_admin_inline_image');
            fd.append('nonce', nonce);
            fd.append('inline_image', file);

            var ajaxTarget = (typeof ajaxurl !== 'undefined') ? ajaxurl : 'admin-ajax.php';
            fetch(ajaxTarget, {
                method: 'POST',
                body: fd
            })
            .then(function(res) { return res.json(); })
            .then(function(data) {
                if (data && data.success && data.data && data.data.url) {
                    activeUploadedUrl = data.data.url;
                    if (uploadStatus) {
                        uploadStatus.style.color = '#008a20';
                        uploadStatus.textContent = '✓ Upload complete!';
                    }
                    if (uploadPreview) {
                        var prevImg = uploadPreview.querySelector('img');
                        if (prevImg) prevImg.src = data.data.url;
                        uploadPreview.style.display = 'block';
                    }
                } else {
                    var err = (data && data.data && data.data.error) ? data.data.error : 'Upload failed. Please try again.';
                    if (uploadStatus) {
                        uploadStatus.style.color = '#d63638';
                        uploadStatus.textContent = err;
                    }
                }
            })
            .catch(function(err) {
                if (uploadStatus) {
                    uploadStatus.style.color = '#d63638';
                    uploadStatus.textContent = 'Upload failed: ' + err.message;
                }
            });
        }

        if (browseBtn && filePicker) {
            browseBtn.addEventListener('click', function() { filePicker.click(); });
        }
        if (dropzone && filePicker) {
            dropzone.addEventListener('click', function(e) {
                if (e.target !== browseBtn) filePicker.click();
            });
            ['dragenter', 'dragover'].forEach(function(ev) {
                dropzone.addEventListener(ev, function(e) {
                    e.preventDefault();
                    e.stopPropagation();
                    dropzone.style.background = '#edf5ff';
                });
            });
            ['dragleave', 'drop'].forEach(function(ev) {
                dropzone.addEventListener(ev, function(e) {
                    e.preventDefault();
                    e.stopPropagation();
                    dropzone.style.background = '#f8fbff';
                });
            });
            dropzone.addEventListener('drop', function(e) {
                if (e.dataTransfer && e.dataTransfer.files && e.dataTransfer.files[0]) {
                    uploadFile(e.dataTransfer.files[0]);
                }
            });
        }
        if (filePicker) {
            filePicker.addEventListener('change', function() {
                if (this.files && this.files[0]) {
                    uploadFile(this.files[0]);
                }
            });
        }

        // WordPress Media Library Integration
        if (wpMediaBtn) {
            wpMediaBtn.addEventListener('click', function(e) {
                e.preventDefault();
                if (typeof wp === 'undefined' || !wp.media) {
                    alert('WordPress Media Library is unavailable. Please use the Upload or URL tab.');
                    return;
                }
                if (wpMediaFrame) {
                    wpMediaFrame.open();
                    return;
                }
                wpMediaFrame = wp.media({
                    title: 'Select or Upload Article Image',
                    button: { text: 'Use this image' },
                    multiple: false
                });
                wpMediaFrame.on('select', function() {
                    var attachment = wpMediaFrame.state().get('selection').first().toJSON();
                    if (attachment && attachment.url) {
                        activeUploadedUrl = attachment.url;
                        if (medialibPreview) {
                            var prev = medialibPreview.querySelector('img');
                            if (prev) prev.src = attachment.url;
                            medialibPreview.style.display = 'block';
                        }
                    }
                });
                wpMediaFrame.open();
            });
        }

        // Confirm Image Insertion
        if (imgConfirmBtn) {
            imgConfirmBtn.addEventListener('click', function(e) {
                e.preventDefault();
                var activeTab = document.querySelector('.awis-img-tab.active');
                var paneType = activeTab ? activeTab.getAttribute('data-pane') : 'upload';
                var finalUrl = '';

                if (paneType === 'url') {
                    finalUrl = imgUrlInput ? imgUrlInput.value.trim() : '';
                } else {
                    finalUrl = activeUploadedUrl;
                }

                if (!finalUrl) {
                    alert('Please upload an image, select one from Media Library, or enter an Image URL.');
                    return;
                }

                var caption = imgCaptionInput ? imgCaptionInput.value.trim() : '';
                var alignRadio = document.querySelector('input[name="awis_img_align"]:checked');
                var align = alignRadio ? alignRadio.value : 'center';

                insertImageHtml(finalUrl, caption, align);
                closeImgModal();
            });
        }

        // Initialize editor stats
        updateStats();
    })();
    </script>
    <?php
}
