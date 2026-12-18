<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Perform the one-time submissions import from submissions.jsonl.
 * Idempotent: skips records where (student_reg, title, created_at) already exists.
 * Never deletes the source file.
 */
function awis_run_submissions_import(?string $custom_path = null): array {
    global $wpdb;

    $table_subs = $wpdb->prefix . 'awis_submissions';
    $table_hist = $wpdb->prefix . 'awis_submission_history';

    if ($custom_path && file_exists($custom_path)) {
        $jsonl_path = $custom_path;
    } else {
        $jsonl_path = get_theme_root() . '/awis_blog/data/submissions.jsonl';
        if (!file_exists($jsonl_path)) {
            $jsonl_path = WP_CONTENT_DIR . '/themes/awis_blog/data/submissions.jsonl';
        }
    }

    if (!file_exists($jsonl_path)) {
        return [
            'imported' => 0,
            'skipped'  => 0,
            'problems' => [__('Error: submissions.jsonl was not found.', 'awis-submissions')],
        ];
    }

    $lines = file($jsonl_path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if ($lines === false) {
        return [
            'imported' => 0,
            'skipped'  => 0,
            'problems' => [__('Error reading submissions.jsonl file.', 'awis-submissions')],
        ];
    }

    // Destination directory for imported images
    $upload_dir = wp_upload_dir();
    $awis_upload_dir = $upload_dir['basedir'] . '/awis';
    if (!is_dir($awis_upload_dir)) {
        wp_mkdir_p($awis_upload_dir);
        @file_put_contents($awis_upload_dir . '/index.html', '');
    }

    $theme_upload_dir = WP_CONTENT_DIR . '/themes/awis_blog/images/uploads';

    $imported = 0;
    $skipped  = 0;
    $problems = [];

    $valid_statuses = ['Pending Review', 'Needs Revision', 'Pending Admin Approval', 'Published', 'Unpublished', 'Returned by Admin'];

    foreach ($lines as $line_num => $line) {
        $line = trim($line);
        if ($line === '') {
            continue;
        }

        $r = json_decode($line, true);
        if (!is_array($r)) {
            $problems[] = sprintf(__('Line %d: Invalid JSON format. Skipped.', 'awis-submissions'), $line_num + 1);
            continue;
        }

        // Field mapping:
        // student_id -> student_reg
        // name -> student_name
        // institution -> institution_name
        // year -> class_label
        // time -> created_at
        $student_reg      = sanitize_text_field($r['student_id'] ?? ($r['student_reg'] ?? ''));
        $student_name     = sanitize_text_field($r['name'] ?? ($r['student_name'] ?? ''));
        $institution_name = sanitize_text_field($r['institution'] ?? ($r['institution_name'] ?? ''));
        $class_label      = sanitize_text_field($r['year'] ?? ($r['grade'] ?? ($r['class_label'] ?? '')));
        $title            = sanitize_text_field($r['title'] ?? '');
        $category         = sanitize_text_field($r['category'] ?? ($r['type'] ?? 'Other'));
        $content          = (string) ($r['content'] ?? ($r['piece'] ?? ''));
        $feedback         = (string) ($r['feedback'] ?? '');
        $submitted_by     = sanitize_text_field($r['submitted_by'] ?? 'student');

        // Missing institution_code: store 'UNKNOWN' and list these rows on the result screen
        $raw_inst_code = trim((string) ($r['institution_code'] ?? ''));
        if ($raw_inst_code === '') {
            $institution_code = 'UNKNOWN';
            $problems[] = sprintf(
                __('Row #%d "%s" by %s: Missing institution code. Stored as UNKNOWN.', 'awis-submissions'),
                $line_num + 1,
                esc_html($title ?: __('(no title)', 'awis-submissions')),
                esc_html($student_name ?: $student_reg)
            );
        } else {
            $institution_code = sanitize_text_field($raw_inst_code);
        }

        // Status: 'Pending Review' stays; anything unknown becomes 'Pending Review'
        $status = (string) ($r['status'] ?? '');
        if (!in_array($status, $valid_statuses, true)) {
            $status = 'Pending Review';
        }

        // Timestamps
        $created_at = !empty($r['time']) ? date('Y-m-d H:i:s', strtotime($r['time'])) : current_time('mysql');
        $updated_at = current_time('mysql');
        $published_at = ($status === 'Published') ? $created_at : null;

        // Idempotent duplicate check: match on student_reg + title + created_at
        $existing_id = $wpdb->get_var($wpdb->prepare(
            "SELECT id FROM {$table_subs} WHERE student_reg = %s AND title = %s AND created_at = %s",
            $student_reg,
            $title,
            $created_at
        ));

        if (!empty($existing_id)) {
            $skipped++;
            continue;
        }

        // Unique public ID
        $public_id = '';
        if (!empty($r['id']) && preg_match('/^[a-f0-9]{16}$/i', $r['id'])) {
            $check_pub = $wpdb->get_var($wpdb->prepare("SELECT id FROM {$table_subs} WHERE public_id = %s", $r['id']));
            if (empty($check_pub)) {
                $public_id = strtolower($r['id']);
            }
        }
        if ($public_id === '') {
            $public_id = awis_generate_public_id();
        }

        // Copy images from themes/awis_blog/images/uploads/ into uploads/awis/
        $image_path = null;
        if (!empty($r['image'])) {
            $src_filename = basename($r['image']);
            $src_candidates = [
                WP_CONTENT_DIR . '/themes/awis_blog/' . ltrim($r['image'], '/\\'),
                $theme_upload_dir . '/' . $src_filename,
            ];

            foreach ($src_candidates as $candidate) {
                if (file_exists($candidate) && is_file($candidate)) {
                    $dest_file = $awis_upload_dir . '/' . $src_filename;
                    if (@copy($candidate, $dest_file)) {
                        $image_path = $src_filename;
                    }
                    break;
                }
            }

            // If image is referenced but file wasn't found on disk, still record filename or null
            if ($image_path === null && !empty($src_filename)) {
                $image_path = $src_filename;
            }
        }

        // Insert into awis_submissions
        $insert_res = $wpdb->insert(
            $table_subs,
            [
                'public_id'        => $public_id,
                'student_reg'      => $student_reg,
                'student_name'     => $student_name,
                'institution_code' => $institution_code,
                'institution_name' => $institution_name,
                'class_label'      => $class_label,
                'title'            => $title,
                'category'         => $category,
                'content'          => $content,
                'image_path'       => $image_path,
                'status'           => $status,
                'feedback'         => $feedback,
                'submitted_by'     => $submitted_by,
                'created_at'       => $created_at,
                'updated_at'       => $updated_at,
                'published_at'     => $published_at,
            ],
            ['%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s']
        );

        if ($insert_res === false) {
            $problems[] = sprintf(__('Error inserting record "%s" into database: %s', 'awis-submissions'), esc_html($title), esc_html($wpdb->last_error));
            continue;
        }

        $new_sub_id = (int) $wpdb->insert_id;

        // Import history timeline
        if (!empty($r['history']) && is_array($r['history'])) {
            foreach ($r['history'] as $h) {
                $h_at     = !empty($h['at']) ? date('Y-m-d H:i:s', strtotime($h['at'])) : $created_at;
                $h_actor  = sanitize_text_field($h['by'] ?? 'student');
                $h_action = sanitize_text_field($h['action'] ?? 'submitted');
                $h_note   = sanitize_textarea_field($h['note'] ?? '');

                // Map actor type
                if ($h_actor === $student_reg || $h_actor === 'student') {
                    $h_actor_type = 'student';
                } elseif (stripos($h_actor, 'coord') !== false) {
                    $h_actor_type = 'coordinator';
                } else {
                    $h_actor_type = 'editor';
                }

                // Map action keywords
                $action_clean = 'submitted';
                if (stripos($h_action, 'return') !== false) {
                    $action_clean = 'returned';
                } elseif (stripos($h_action, 'forward') !== false) {
                    $action_clean = 'forwarded';
                } elseif (stripos($h_action, 'resubmit') !== false || stripos($h_action, 'edit') !== false) {
                    $action_clean = 'edited';
                } elseif (stripos($h_action, 'unpublish') !== false) {
                    $action_clean = 'unpublished';
                } elseif (stripos($h_action, 'publish') !== false) {
                    $action_clean = 'published';
                }

                $wpdb->insert(
                    $table_hist,
                    [
                        'submission_id' => $new_sub_id,
                        'at'            => $h_at,
                        'actor'         => $h_actor,
                        'actor_type'    => $h_actor_type,
                        'action'        => $action_clean,
                        'note'          => $h_note,
                    ],
                    ['%d', '%s', '%s', '%s', '%s', '%s']
                );
            }
        } else {
            // Add default submitted history entry
            $wpdb->insert(
                $table_hist,
                [
                    'submission_id' => $new_sub_id,
                    'at'            => $created_at,
                    'actor'         => $student_reg ?: 'student',
                    'actor_type'    => 'student',
                    'action'        => 'submitted',
                    'note'          => __('Initial submission', 'awis-submissions'),
                ],
                ['%d', '%s', '%s', '%s', '%s', '%s']
            );
        }

        $imported++;
    }

    return [
        'imported' => $imported,
        'skipped'  => $skipped,
        'problems' => $problems,
    ];
}

/**
 * Handle and render the one-time import page (administrator only).
 */
function awis_render_importer_page(): void {
    if (!current_user_can('manage_options')) {
        wp_die(esc_html__('Sorry, you are not allowed to access this page.', 'awis-submissions'), 403);
    }

    global $wpdb;
    $table_subs = $wpdb->prefix . 'awis_submissions';

    $jsonl_path = get_theme_root() . '/awis_blog/data/submissions.jsonl';
    if (!file_exists($jsonl_path)) {
        $jsonl_path = WP_CONTENT_DIR . '/themes/awis_blog/data/submissions.jsonl';
    }

    $file_exists = file_exists($jsonl_path);
    $total_file_records = 0;
    if ($file_exists) {
        $lines = file($jsonl_path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        $total_file_records = $lines !== false ? count($lines) : 0;
    }

    $results = null;

    // Process Import POST
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['awis_run_import'])) {
        check_admin_referer('awis_run_import_action');
        $results = awis_run_submissions_import($jsonl_path);
    }
    ?>
    <div class="wrap">
        <h1 class="wp-heading-inline"><?php esc_html_e('Import Old Submissions', 'awis-submissions'); ?></h1>
        <hr class="wp-header-end">

        <p class="description">
            <?php esc_html_e('Import historical student submissions from the JSON lines file into the WordPress database.', 'awis-submissions'); ?>
        </p>

        <?php if ($results): ?>
            <div class="notice notice-success is-dismissible">
                <p>
                    <strong><?php echo sprintf(esc_html__('Import complete: %d records imported, %d skipped (already in database).', 'awis-submissions'), (int) $results['imported'], (int) $results['skipped']); ?></strong>
                </p>
                <p style="color:#646970; font-size:12px;">
                    <?php esc_html_e('The source file data/submissions.jsonl was preserved and not deleted.', 'awis-submissions'); ?>
                </p>
            </div>

            <?php if (!empty($results['problems'])): ?>
                <div class="notice notice-warning">
                    <p><strong><?php esc_html_e('Notes & Items requiring attention:', 'awis-submissions'); ?></strong></p>
                    <ul style="list-style:disc; margin-left:20px;">
                        <?php foreach ($results['problems'] as $problem): ?>
                            <li><?php echo esc_html($problem); ?></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            <?php endif; ?>
        <?php endif; ?>

        <div class="card" style="max-width: 680px; margin-top:20px; padding:20px;">
            <h2><?php esc_html_e('Source file status', 'awis-submissions'); ?></h2>
            <table class="form-table" role="presentation">
                <tr>
                    <th scope="row"><?php esc_html_e('File location', 'awis-submissions'); ?></th>
                    <td><code><?php echo esc_html($jsonl_path); ?></code></td>
                </tr>
                <tr>
                    <th scope="row"><?php esc_html_e('File status', 'awis-submissions'); ?></th>
                    <td>
                        <?php if ($file_exists): ?>
                            <span style="color:#007017; font-weight:600;">&#10003; <?php echo sprintf(esc_html__('Found (%d lines)', 'awis-submissions'), $total_file_records); ?></span>
                        <?php else: ?>
                            <span style="color:#d63638; font-weight:600;">&#10007; <?php esc_html_e('Not found', 'awis-submissions'); ?></span>
                        <?php endif; ?>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><?php esc_html_e('Target database table', 'awis-submissions'); ?></th>
                    <td><code><?php echo esc_html($table_subs); ?></code></td>
                </tr>
                <tr>
                    <th scope="row"><?php esc_html_e('Images destination', 'awis-submissions'); ?></th>
                    <td><code>wp-content/uploads/awis/</code></td>
                </tr>
            </table>

            <form method="post" action="<?php echo esc_url(admin_url('admin.php?page=awis-import-submissions')); ?>" style="margin-top:20px;">
                <?php wp_nonce_field('awis_run_import_action'); ?>
                <input type="hidden" name="awis_run_import" value="1">
                <p>
                    <button type="submit" class="button button-primary button-hero" <?php disabled(!$file_exists || $total_file_records === 0); ?>>
                        <?php esc_html_e('Run one-time import now', 'awis-submissions'); ?>
                    </button>
                </p>
                <p class="description">
                    <?php esc_html_e('This operation is idempotent. Running it multiple times will not duplicate existing submissions.', 'awis-submissions'); ?>
                </p>
            </form>
        </div>
    </div>
    <?php
}
