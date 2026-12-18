<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Get path to submissions.jsonl
 */
function awis_get_submissions_jsonl_path(): string {
    $theme_root = get_theme_root();
    $paths = [
        $theme_root . '/awis_blog/data/submissions.jsonl',
        WP_CONTENT_DIR . '/themes/awis_blog/data/submissions.jsonl',
        dirname(ABSPATH) . '/wp-content/themes/awis_blog/data/submissions.jsonl',
    ];
    foreach ($paths as $p) {
        if (file_exists($p)) {
            return $p;
        }
    }
    return WP_CONTENT_DIR . '/themes/awis_blog/data/submissions.jsonl';
}

/**
 * Automatically sync from submissions.jsonl into wp_awis_submissions.
 * Fast and idempotent: checks filemtime unless $force is true.
 */
function awis_sync_submissions_from_file(bool $force = false): array {
    return ['synced' => 0, 'updated' => 0, 'status' => 'db_primary'];

    $current_mtime = filemtime($jsonl_path);
    $last_mtime    = (int) get_option('awis_submissions_jsonl_mtime', 0);

    if (!$force && $last_mtime > 0 && $current_mtime <= $last_mtime) {
        return ['synced' => 0, 'updated' => 0, 'status' => 'up_to_date'];
    }

    $lines = file($jsonl_path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if ($lines === false) {
        return ['synced' => 0, 'updated' => 0, 'status' => 'read_error'];
    }

    $table_subs = $wpdb->prefix . 'awis_submissions';
    $table_hist = $wpdb->prefix . 'awis_submission_history';

    // Verify table exists
    if ($wpdb->get_var("SHOW TABLES LIKE '{$table_subs}'") !== $table_subs) {
        return ['synced' => 0, 'updated' => 0, 'status' => 'no_table'];
    }

    $inserted = 0;
    $updated  = 0;
    $valid_statuses = ['Pending Review', 'Needs Revision', 'Pending Admin Approval', 'Published', 'Unpublished', 'Returned by Admin'];
    $jsonl_needs_write = false;
    $jsonl_records = [];

    foreach ($lines as $line) {
        $line = trim($line);
        if ($line === '') continue;

        $r = json_decode($line, true);
        if (!is_array($r)) continue;

        $student_reg      = sanitize_text_field($r['student_id'] ?? ($r['student_reg'] ?? ''));
        $student_name     = sanitize_text_field($r['name'] ?? ($r['student_name'] ?? ''));
        $institution_name = sanitize_text_field($r['institution'] ?? ($r['institution_name'] ?? ''));
        $class_label      = sanitize_text_field($r['year'] ?? ($r['grade'] ?? ($r['class_label'] ?? '')));
        $title            = sanitize_text_field($r['title'] ?? '');
        $category         = sanitize_text_field($r['category'] ?? ($r['type'] ?? 'Other'));
        $content          = (string) ($r['content'] ?? ($r['piece'] ?? ''));
        $feedback         = (string) ($r['feedback'] ?? '');
        $submitted_by     = sanitize_text_field($r['submitted_by'] ?? 'student');
        $raw_inst_code    = trim((string) ($r['institution_code'] ?? ''));
        $institution_code = $raw_inst_code !== '' ? sanitize_text_field($raw_inst_code) : 'INST-A';

        $status = (string) ($r['status'] ?? 'Pending Review');
        if (!in_array($status, $valid_statuses, true)) {
            $status = 'Pending Review';
        }

        $created_at   = !empty($r['time']) ? date('Y-m-d H:i:s', strtotime($r['time'])) : current_time('mysql');
        $updated_at   = current_time('mysql');
        $published_at = ($status === 'Published') ? $created_at : null;

        $public_id = '';
        if (!empty($r['id']) && preg_match('/^[a-f0-9]{16}$/i', $r['id'])) {
            $public_id = strtolower($r['id']);
        }
        if ($public_id === '') {
            $public_id = awis_generate_public_id();
            $r['id']   = $public_id;
            $jsonl_needs_write = true;
        }

        $image_path = null;
        if (!empty($r['image'])) {
            $image_path = basename($r['image']);
            $upload_dir = wp_upload_dir();
            $awis_dir   = $upload_dir['basedir'] . '/awis';
            if (!is_dir($awis_dir)) {
                @mkdir($awis_dir, 0755, true);
            }
            $candidates = [
                WP_CONTENT_DIR . '/themes/awis_blog/' . ltrim($r['image'], '/\\'),
                WP_CONTENT_DIR . '/themes/awis_blog/images/uploads/' . $image_path,
            ];
            foreach ($candidates as $cand) {
                if (file_exists($cand) && is_file($cand)) {
                    @copy($cand, $awis_dir . '/' . $image_path);
                    break;
                }
            }
        }

        // Look up existing DB row by public_id OR (student_reg, title, created_at)
        $existing = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$table_subs} WHERE public_id = %s OR (student_reg = %s AND title = %s AND created_at = %s) LIMIT 1",
            $public_id,
            $student_reg,
            $title,
            $created_at
        ));

        if (!$existing) {
            // INSERT NEW RECORD
            $wpdb->insert(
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
            $new_db_id = (int) $wpdb->insert_id;
            $inserted++;

            // Import history entries
            if (!empty($r['history']) && is_array($r['history']) && $new_db_id > 0) {
                foreach ($r['history'] as $h) {
                    $h_at     = !empty($h['at']) ? date('Y-m-d H:i:s', strtotime($h['at'])) : $created_at;
                    $h_actor  = sanitize_text_field($h['by'] ?? 'student');
                    $h_action = sanitize_text_field($h['action'] ?? 'submitted');
                    $h_note   = sanitize_textarea_field($h['note'] ?? '');
                    $actor_type = ($h_actor === $student_reg || $h_actor === 'student') ? 'student' : (stripos($h_actor, 'coord') !== false ? 'coordinator' : 'editor');

                    $wpdb->insert(
                        $table_hist,
                        [
                            'submission_id' => $new_db_id,
                            'at'            => $h_at,
                            'actor'         => $h_actor,
                            'actor_type'    => $actor_type,
                            'action'        => $h_action,
                            'note'          => $h_note,
                        ],
                        ['%d', '%s', '%s', '%s', '%s', '%s']
                    );
                }
            }
        } else {
            // RECORD EXISTS IN DB - CHECK IF STATUS OR CONTENT CHANGED
            $db_id = (int) $existing->id;
            $db_status = $existing->status;
            $changed_db = false;
            $update_data = [];
            $update_format = [];

            // 1. If DB is Published, Unpublished, or Returned by Admin, DB is authority -> sync back to JSONL if out of date
            if ($db_status === 'Published' || $db_status === 'Unpublished') {
                if ($r['status'] !== $db_status) {
                    $r['status'] = $db_status;
                    $jsonl_needs_write = true;
                }
            } elseif ($db_status === 'Returned by Admin') {
                if ($status === 'Needs Revision') {
                    // Coordinator in review.php forwarded admin's revision request to student
                    $update_data['status'] = $status;
                    $update_data['feedback'] = $feedback;
                    $update_format[] = '%s';
                    $update_format[] = '%s';
                    $changed_db = true;
                } elseif ($status === 'Pending Admin Approval') {
                    // Coordinator resubmitted piece back to admin
                    $update_data['status'] = $status;
                    $update_format[] = '%s';
                    $changed_db = true;
                } elseif ($r['status'] !== $db_status) {
                    // Otherwise DB state 'Returned by Admin' is authority
                    $r['status'] = $db_status;
                    $r['admin_feedback'] = (string) $existing->feedback;
                    $jsonl_needs_write = true;
                }
            } elseif ($db_status === 'Needs Revision' && $r['status'] === 'Pending Admin Approval') {
                // If coordinator forwarded after revision, JSONL has the newer state
                $update_data['status'] = $status;
                $update_format[] = '%s';
                $changed_db = true;
            } elseif ($status === 'Pending Admin Approval' && $db_status === 'Pending Review') {
                // Coordinator forwarded to admin
                $update_data['status'] = $status;
                $update_format[] = '%s';
                $changed_db = true;
            } elseif ($status === 'Needs Revision' && $db_status === 'Pending Review') {
                // Coordinator returned for revision
                $update_data['status'] = $status;
                $update_data['feedback'] = $feedback;
                $update_format[] = '%s';
                $update_format[] = '%s';
                $changed_db = true;
            }

            // Sync image_path if DB is empty
            if (empty($existing->image_path) && !empty($image_path)) {
                $update_data['image_path'] = $image_path;
                $update_format[] = '%s';
                $changed_db = true;
            }

            // Sync title and content if student updated the piece or line breaks were updated in JSONL
            $has_newer_student_update = false;
            if (!empty($r['history']) && is_array($r['history'])) {
                $last_event = end($r['history']);
                if ($last_event && in_array($last_event['action'] ?? '', ['Updated by student', 'Resubmitted by student', 'Forwarded to admin', 'Submitted by student'], true)) {
                    $has_newer_student_update = true;
                }
            }
            if ($content !== '' && ($existing->content !== $content || $existing->title !== $title)) {
                if ($db_status !== 'Published' || $has_newer_student_update) {
                    $update_data['title'] = $title;
                    $update_format[] = '%s';
                    $update_data['category'] = $category;
                    $update_format[] = '%s';
                    $update_data['content'] = $content;
                    $update_format[] = '%s';
                    $changed_db = true;
                }
            }

            if ($changed_db) {
                $update_data['updated_at'] = current_time('mysql');
                $update_format[] = '%s';
                $wpdb->update($table_subs, $update_data, ['id' => $db_id], $update_format, ['%d']);
                $updated++;
            }

            // Check if any history entry in JSONL is missing in DB
            if (!empty($r['history']) && is_array($r['history'])) {
                foreach ($r['history'] as $h) {
                    $h_action = sanitize_text_field($h['action'] ?? 'action');
                    $h_actor  = sanitize_text_field($h['by'] ?? 'user');
                    $h_at     = !empty($h['at']) ? date('Y-m-d H:i:s', strtotime($h['at'])) : $created_at;
                    $h_note   = sanitize_textarea_field($h['note'] ?? '');

                    $h_exists = $wpdb->get_var($wpdb->prepare(
                        "SELECT id FROM {$table_hist} WHERE submission_id = %d AND action = %s AND actor = %s AND at = %s",
                        $db_id, $h_action, $h_actor, $h_at
                    ));
                    if (!$h_exists) {
                        $actor_type = ($h_actor === $student_reg || $h_actor === 'student') ? 'student' : (stripos($h_actor, 'coord') !== false ? 'coordinator' : 'editor');
                        $wpdb->insert(
                            $table_hist,
                            [
                                'submission_id' => $db_id,
                                'at'            => $h_at,
                                'actor'         => $h_actor,
                                'actor_type'    => $actor_type,
                                'action'        => $h_action,
                                'note'          => $h_note,
                            ],
                            ['%d', '%s', '%s', '%s', '%s', '%s']
                        );
                    }
                }
            }
        }

        $jsonl_records[] = $r;
    }

    // If any JSONL record needed an update (e.g. Published status back-sync or public_id assignment)
    if ($jsonl_needs_write && !empty($jsonl_records)) {
        $temp_path = dirname($jsonl_path) . '/sync_tmp_' . uniqid('', true) . '.tmp';
        $fh = fopen($temp_path, 'wb');
        if ($fh) {
            foreach ($jsonl_records as $rec) {
                fwrite($fh, json_encode($rec, JSON_UNESCAPED_UNICODE) . PHP_EOL);
            }
            fflush($fh);
            fclose($fh);
            @rename($temp_path, $jsonl_path);
        }
    }

    update_option('awis_submissions_jsonl_mtime', filemtime($jsonl_path));

    return [
        'synced'  => $inserted,
        'updated' => $updated,
        'status'  => 'success',
    ];
}

/**
 * Sync an editor action from DB back to submissions.jsonl
 */
function awis_sync_db_action_to_jsonl(int $submission_id, string $action, ?string $note = null): bool {
    // Database is primary; no JSONL syncing required.
    return true;
}
