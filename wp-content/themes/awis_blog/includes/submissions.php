<?php
/**
 * Submissions helper
 *
 * Manages student submissions directly stored in the MySQL database
 * (wp_awis_submissions & wp_awis_submission_history tables).
 */

/**
 * Ensure WordPress environment and $wpdb are initialized.
 */
function awis_get_wpdb()
{
    global $wpdb;
    if ($wpdb instanceof wpdb) {
        return $wpdb;
    }
    if (!defined('ABSPATH')) {
        $paths = [
            dirname(__DIR__, 4) . '/wp-load.php',
            dirname(__DIR__, 3) . '/wp-load.php',
            (isset($_SERVER['DOCUMENT_ROOT']) ? rtrim($_SERVER['DOCUMENT_ROOT'], '/\\') . '/' . trim(basename(dirname(__DIR__, 3)), '/\\') . '/wp-load.php' : ''),
            (isset($_SERVER['DOCUMENT_ROOT']) ? rtrim($_SERVER['DOCUMENT_ROOT'], '/\\') . '/wp-load.php' : ''),
        ];
        foreach ($paths as $p) {
            if (!empty($p) && is_file($p)) {
                require_once $p;
                break;
            }
        }
    }
    global $wpdb;
    return ($wpdb instanceof wpdb) ? $wpdb : null;
}
awis_get_wpdb();

require_once __DIR__ . '/student-store.php';

/**
 * Convert a database row to standard submission record array.
 */
function submission_row_to_record(array $r, array $history = []): array
{
    $public_id = !empty($r['public_id']) ? $r['public_id'] : (string) $r['id'];
    $time_iso  = !empty($r['created_at']) ? $r['created_at'] : current_time('mysql');

    if (empty($history)) {
        $history = [
            [
                'at'     => $time_iso,
                'by'     => !empty($r['student_reg']) ? $r['student_reg'] : 'student',
                'action' => 'Submitted by student',
                'note'   => 'Initial submission',
            ]
        ];
    }

    $raw_class = trim((string) ($r['class_label'] ?? ''));
    $program   = trim((string) ($r['program'] ?? ($r['student_program'] ?? '')));
    $year      = $raw_class;

    // Look up student account program if not already present
    if (!empty($r['student_reg'])) {
        static $cached_acc_meta = [];
        $reg_key = strtoupper(trim((string) $r['student_reg']));
        if (!isset($cached_acc_meta[$reg_key])) {
            $wpdb = awis_get_wpdb();
            if ($wpdb) {
                $acc = $wpdb->get_row($wpdb->prepare("SELECT program, class_label FROM {$wpdb->prefix}awis_student_accounts WHERE register_number = %s", $reg_key), ARRAY_A);
                $cached_acc_meta[$reg_key] = [
                    'program' => (string) ($acc['program'] ?? ''),
                    'class'   => (string) ($acc['class_label'] ?? ''),
                ];
            } else {
                $cached_acc_meta[$reg_key] = ['program' => '', 'class' => ''];
            }
        }
        if ($program === '' && !empty($cached_acc_meta[$reg_key]['program'])) {
            $program = $cached_acc_meta[$reg_key]['program'];
        }
    }

    // Separate year and program cleanly if class_label has both (e.g. "UG, 2nd year")
    if (strpos($year, ',') !== false) {
        $parts = array_map('trim', explode(',', $year, 2));
        if ($program === '' && $parts[0] !== '') {
            $program = $parts[0];
        }
        if ($parts[1] !== '') {
            $year = $parts[1];
        }
    } elseif ($program !== '') {
        $year = trim(preg_replace('/^' . preg_quote($program, '/') . ',\s*/i', '', $year));
    }

    return [
        'id'               => $public_id,
        'db_id'            => (int) $r['id'],
        'public_id'        => $public_id,
        'student_id'       => (string) ($r['student_reg'] ?? ''),
        'student_reg'      => (string) ($r['student_reg'] ?? ''),
        'name'             => (string) ($r['student_name'] ?? ''),
        'student_name'     => (string) ($r['student_name'] ?? ''),
        'institution'      => (string) ($r['institution_name'] ?? ''),
        'institution_name' => (string) ($r['institution_name'] ?? ''),
        'institution_code' => (string) ($r['institution_code'] ?? 'INST-A'),
        'year'             => $year,
        'grade'            => $year,
        'program'          => $program,
        'class_label'      => $year,
        'title'            => preg_replace('/\\\\+([\'"])/', '$1', (string) ($r['title'] ?? '')),
        'category'         => (string) ($r['category'] ?? 'Article'),
        'type'             => (string) ($r['category'] ?? 'Article'),
        'content'          => preg_replace('/\s*data-pm-[a-z0-9_-]+=(?:"[^"]*"|\'[^\']*\'|[^\s>]+)/i', '', preg_replace('/\\\\+([\'"])/', '$1', (string) ($r['content'] ?? ''))),
        'piece'            => preg_replace('/\s*data-pm-[a-z0-9_-]+=(?:"[^"]*"|\'[^\']*\'|[^\s>]+)/i', '', preg_replace('/\\\\+([\'"])/', '$1', (string) ($r['content'] ?? ''))),
        'image'            => !empty($r['image_path']) ? (string) $r['image_path'] : '',
        'image_path'       => !empty($r['image_path']) ? (string) $r['image_path'] : '',
        'status'           => (string) ($r['status'] ?? 'Pending Review'),
        'feedback'         => preg_replace('/\\\\+([\'"])/', '$1', (string) ($r['feedback'] ?? '')),
        'admin_feedback'   => preg_replace('/\\\\+([\'"])/', '$1', (string) ($r['feedback'] ?? '')),
        'submitted_by'     => (string) ($r['submitted_by'] ?? 'student'),
        'time'             => $time_iso,
        'created_at'       => (string) ($r['created_at'] ?? ''),
        'updated_at'       => (string) ($r['updated_at'] ?? ''),
        'published_at'     => $r['published_at'] ?? null,
        'history'          => $history,
    ];
}

/**
 * Read all submissions from the database.
 */
function submissions_all(): array
{
    $wpdb = awis_get_wpdb();
    if (!$wpdb) {
        return [];
    }

    $table_subs = $wpdb->prefix . 'awis_submissions';
    $table_hist = $wpdb->prefix . 'awis_submission_history';

    if ($wpdb->get_var("SHOW TABLES LIKE '{$table_subs}'") !== $table_subs) {
        return [];
    }

    $rows = $wpdb->get_results("SELECT * FROM {$table_subs} ORDER BY created_at DESC", ARRAY_A);
    if (!$rows) {
        return [];
    }

    $history_by_sub = [];
    if ($wpdb->get_var("SHOW TABLES LIKE '{$table_hist}'") === $table_hist) {
        $hist_rows = $wpdb->get_results("SELECT * FROM {$table_hist} ORDER BY at ASC", ARRAY_A);
        foreach ($hist_rows ?: [] as $h) {
            $sid = (int) $h['submission_id'];
            $history_by_sub[$sid][] = [
                'at'     => $h['at'],
                'by'     => $h['actor'],
                'action' => $h['action'],
                'note'   => (string) ($h['note'] ?? ''),
            ];
        }
    }

    $records = [];
    foreach ($rows as $r) {
        $records[] = submission_row_to_record($r, $history_by_sub[(int) $r['id']] ?? []);
    }

    return $records;
}

/**
 * Find a single submission by its unique id (public_id or database id).
 */
function submission_find(string $id): ?array
{
    $wpdb = awis_get_wpdb();
    if (!$wpdb) {
        return null;
    }

    $id = trim($id);
    if ($id === '') {
        return null;
    }

    $table_subs = $wpdb->prefix . 'awis_submissions';
    $table_hist = $wpdb->prefix . 'awis_submission_history';

    if ($wpdb->get_var("SHOW TABLES LIKE '{$table_subs}'") !== $table_subs) {
        return null;
    }

    if (ctype_digit($id)) {
        $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$table_subs} WHERE id = %d OR public_id = %s", (int) $id, $id), ARRAY_A);
    } else {
        $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$table_subs} WHERE public_id = %s", $id), ARRAY_A);
    }

    if (!$row) {
        return null;
    }

    $history = [];
    if ($wpdb->get_var("SHOW TABLES LIKE '{$table_hist}'") === $table_hist) {
        $h_rows = $wpdb->get_results($wpdb->prepare("SELECT * FROM {$table_hist} WHERE submission_id = %d ORDER BY at ASC", (int) $row['id']), ARRAY_A);
        foreach ($h_rows ?: [] as $h) {
            $history[] = [
                'at'     => $h['at'],
                'by'     => $h['actor'],
                'action' => $h['action'],
                'note'   => (string) ($h['note'] ?? ''),
            ];
        }
    }

    return submission_row_to_record($row, $history);
}

/**
 * Filter submissions for a given institution code.
 *
 * @param string      $code   Institution code (e.g. 'INST-A' or '1')
 * @param string|null $status Optional status filter ('Pending Review', 'Needs Revision', 'Pending Admin Approval', 'Published', etc.)
 * @param string      $search Optional search query (matches title, student name, or register number)
 * @return array List of matching submissions sorted newest first
 */
function submissions_for_institution(string $code, ?string $status = null, string $search = ''): array
{
    $wpdb = awis_get_wpdb();
    if (!$wpdb) {
        return [];
    }

    $table_subs = $wpdb->prefix . 'awis_submissions';
    $table_hist = $wpdb->prefix . 'awis_submission_history';

    if ($wpdb->get_var("SHOW TABLES LIKE '{$table_subs}'") !== $table_subs) {
        return [];
    }

    $where = ["institution_code = %s"];
    $params = [$code];

    if ($status !== null && $status !== '') {
        $where[]  = "status = %s";
        $params[] = $status;
    }

    $search = trim($search);
    if ($search !== '') {
        $like     = '%' . $wpdb->esc_like($search) . '%';
        $where[]  = "(title LIKE %s OR student_name LIKE %s OR student_reg LIKE %s)";
        $params[] = $like;
        $params[] = $like;
        $params[] = $like;
    }

    $sql = "SELECT * FROM {$table_subs} WHERE " . implode(' AND ', $where) . " ORDER BY created_at DESC";
    $rows = $wpdb->get_results($wpdb->prepare($sql, $params), ARRAY_A);
    if (!$rows) {
        return [];
    }

    $sub_ids = array_column($rows, 'id');
    $history_by_sub = [];
    if (!empty($sub_ids) && $wpdb->get_var("SHOW TABLES LIKE '{$table_hist}'") === $table_hist) {
        $in_placeholders = implode(',', array_fill(0, count($sub_ids), '%d'));
        $h_rows = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$table_hist} WHERE submission_id IN ({$in_placeholders}) ORDER BY at ASC",
            $sub_ids
        ), ARRAY_A);
        foreach ($h_rows ?: [] as $h) {
            $sid = (int) $h['submission_id'];
            $history_by_sub[$sid][] = [
                'at'     => $h['at'],
                'by'     => $h['actor'],
                'action' => $h['action'],
                'note'   => (string) ($h['note'] ?? ''),
            ];
        }
    }

    $records = [];
    foreach ($rows as $r) {
        $records[] = submission_row_to_record($r, $history_by_sub[(int) $r['id']] ?? []);
    }

    return $records;
}

/**
 * Update a single submission by id in the database.
 *
 * @param string   $id     The submission id (public_id or database id)
 * @param callable $change Function(&$record) to modify the found record
 * @return bool True if found and updated successfully
 */
function submission_update(string $id, callable $change): bool
{
    $wpdb = awis_get_wpdb();
    if (!$wpdb) {
        return false;
    }

    $id = trim($id);
    if ($id === '') {
        return false;
    }

    $table_subs = $wpdb->prefix . 'awis_submissions';
    $table_hist = $wpdb->prefix . 'awis_submission_history';

    if ($wpdb->get_var("SHOW TABLES LIKE '{$table_subs}'") !== $table_subs) {
        return false;
    }

    if (ctype_digit($id)) {
        $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$table_subs} WHERE id = %d OR public_id = %s", (int) $id, $id), ARRAY_A);
    } else {
        $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$table_subs} WHERE public_id = %s", $id), ARRAY_A);
    }

    if (!$row) {
        return false;
    }

    $db_id = (int) $row['id'];

    $history = [];
    if ($wpdb->get_var("SHOW TABLES LIKE '{$table_hist}'") === $table_hist) {
        $h_rows = $wpdb->get_results($wpdb->prepare("SELECT * FROM {$table_hist} WHERE submission_id = %d ORDER BY at ASC", $db_id), ARRAY_A);
        foreach ($h_rows ?: [] as $h) {
            $history[] = [
                'at'     => $h['at'],
                'by'     => $h['actor'],
                'action' => $h['action'],
                'note'   => (string) ($h['note'] ?? ''),
            ];
        }
    }

    $record = submission_row_to_record($row, $history);
    $orig_hist_count = count($record['history'] ?? []);

    // Apply the change
    $change($record);

    $status = $record['status'] ?? $row['status'];
    $published_at = $row['published_at'];
    if ($status === 'Published' && empty($published_at)) {
        $published_at = current_time('mysql');
    }

    $image_path = null;
    if (isset($record['image'])) {
        $image_path = !empty($record['image']) ? (string) $record['image'] : null;
    } elseif (isset($record['image_path'])) {
        $image_path = !empty($record['image_path']) ? (string) $record['image_path'] : null;
    } else {
        $image_path = $row['image_path'];
    }

    $update_data = [
        'title'        => sanitize_text_field(preg_replace('/\\\\+([\'"])/', '$1', $record['title'] ?? $row['title'])),
        'category'     => sanitize_text_field($record['category'] ?? ($record['type'] ?? $row['category'])),
        'content'      => preg_replace('/\s*data-pm-[a-z0-9_-]+=(?:"[^"]*"|\'[^\']*\'|[^\s>]+)/i', '', preg_replace('/\\\\+([\'"])/', '$1', (string) ($record['content'] ?? ($record['piece'] ?? $row['content'])))),
        'image_path'   => $image_path,
        'status'       => $status,
        'feedback'     => preg_replace('/\\\\+([\'"])/', '$1', (string) ($record['feedback'] ?? $row['feedback'])),
        'updated_at'   => current_time('mysql'),
        'published_at' => $published_at,
    ];

    if (!empty($record['name'])) {
        $update_data['student_name'] = sanitize_text_field($record['name']);
    }
    if (!empty($record['institution'])) {
        $update_data['institution_name'] = sanitize_text_field($record['institution']);
    }
    if (!empty($record['institution_code'])) {
        $update_data['institution_code'] = sanitize_text_field($record['institution_code']);
    }
    if (!empty($record['year'])) {
        $update_data['class_label'] = sanitize_text_field($record['year']);
    }

    $ok = ($wpdb->update($table_subs, $update_data, ['id' => $db_id]) !== false);

    // Insert any new history items
    $new_history = $record['history'] ?? [];
    if ($ok && count($new_history) > $orig_hist_count && $wpdb->get_var("SHOW TABLES LIKE '{$table_hist}'") === $table_hist) {
        $added_items = array_slice($new_history, $orig_hist_count);
        foreach ($added_items as $h) {
            $h_action   = sanitize_text_field($h['action'] ?? 'Updated');
            $h_actor    = sanitize_text_field($h['by'] ?? 'user');
            $h_at       = !empty($h['at']) ? (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $h['at']) ? $h['at'] : current_time('mysql')) : current_time('mysql');
            $h_note     = sanitize_textarea_field($h['note'] ?? '');
            $actor_type = ($h_actor === ($record['student_id'] ?? '') || $h_actor === 'student') ? 'student' : (stripos($h_actor, 'coord') !== false ? 'coordinator' : 'editor');

            $wpdb->insert($table_hist, [
                'submission_id' => $db_id,
                'at'            => $h_at,
                'actor'         => $h_actor,
                'actor_type'    => $actor_type,
                'action'        => $h_action,
                'note'          => $h_note,
            ]);
        }
    }

    return $ok;
}

/**
 * Create a new submission record in the database.
 *
 * @param array $record The submission fields
 * @return string|null The created submission public_id or null on failure
 */
function submission_create(array $record): ?string
{
    $wpdb = awis_get_wpdb();
    if (!$wpdb) {
        return null;
    }

    $table_subs = $wpdb->prefix . 'awis_submissions';
    $table_hist = $wpdb->prefix . 'awis_submission_history';

    if ($wpdb->get_var("SHOW TABLES LIKE '{$table_subs}'") !== $table_subs) {
        return null;
    }

    $public_id = !empty($record['id']) && preg_match('/^[a-f0-9]{16}$/i', $record['id'])
        ? strtolower($record['id'])
        : bin2hex(random_bytes(8));

    $created_at   = !empty($record['time']) ? (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $record['time']) ? $record['time'] : current_time('mysql')) : current_time('mysql');
    $status       = $record['status'] ?? 'Pending Review';
    $published_at = ($status === 'Published') ? $created_at : null;

    $image_path = !empty($record['image']) ? (string) $record['image'] : (!empty($record['image_path']) ? (string) $record['image_path'] : null);

    $insert_data = [
        'public_id'        => $public_id,
        'student_reg'      => sanitize_text_field($record['student_id'] ?? ($record['student_reg'] ?? '')),
        'student_name'     => sanitize_text_field($record['name'] ?? ($record['student_name'] ?? '')),
        'institution_code' => sanitize_text_field($record['institution_code'] ?? 'INST-A'),
        'institution_name' => sanitize_text_field($record['institution'] ?? ($record['institution_name'] ?? '')),
        'class_label'      => sanitize_text_field($record['year'] ?? ($record['grade'] ?? ($record['class_label'] ?? ''))),
        'title'            => sanitize_text_field(preg_replace('/\\\\+([\'"])/', '$1', $record['title'] ?? '')),
        'category'         => sanitize_text_field($record['category'] ?? ($record['type'] ?? 'Article')),
        'content'          => preg_replace('/\s*data-pm-[a-z0-9_-]+=(?:"[^"]*"|\'[^\']*\'|[^\s>]+)/i', '', preg_replace('/\\\\+([\'"])/', '$1', (string) ($record['content'] ?? ($record['piece'] ?? '')))),
        'image_path'       => $image_path,
        'status'           => $status,
        'feedback'         => preg_replace('/\\\\+([\'"])/', '$1', (string) ($record['feedback'] ?? '')),
        'submitted_by'     => sanitize_text_field($record['submitted_by'] ?? 'student'),
        'created_at'       => $created_at,
        'updated_at'       => current_time('mysql'),
        'published_at'     => $published_at,
    ];

    $res = $wpdb->insert($table_subs, $insert_data);
    if (!$res) {
        return null;
    }

    $db_id = (int) $wpdb->insert_id;

    if (!empty($record['history']) && is_array($record['history']) && $wpdb->get_var("SHOW TABLES LIKE '{$table_hist}'") === $table_hist) {
        foreach ($record['history'] as $h) {
            $h_action   = sanitize_text_field($h['action'] ?? 'Submitted');
            $h_actor    = sanitize_text_field($h['by'] ?? 'student');
            $h_at       = !empty($h['at']) ? (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $h['at']) ? $h['at'] : $created_at) : $created_at;
            $h_note     = sanitize_textarea_field($h['note'] ?? '');
            $actor_type = ($h_actor === $insert_data['student_reg'] || $h_actor === 'student') ? 'student' : 'coordinator';

            $wpdb->insert($table_hist, [
                'submission_id' => $db_id,
                'at'            => $h_at,
                'actor'         => $h_actor,
                'actor_type'    => $actor_type,
                'action'        => $h_action,
                'note'          => $h_note,
            ]);
        }
    }

    return $public_id;
}

/**
 * Delete a submission by id from the database.
 *
 * @param string $id The submission id (public_id or database id)
 * @return bool True if found and deleted successfully
 */
function submission_delete(string $id): bool
{
    $wpdb = awis_get_wpdb();
    if (!$wpdb) {
        return false;
    }

    $id = trim($id);
    if ($id === '') {
        return false;
    }

    $table_subs = $wpdb->prefix . 'awis_submissions';
    $table_hist = $wpdb->prefix . 'awis_submission_history';

    if ($wpdb->get_var("SHOW TABLES LIKE '{$table_subs}'") !== $table_subs) {
        return false;
    }

    if (ctype_digit($id)) {
        $row = $wpdb->get_row($wpdb->prepare("SELECT id FROM {$table_subs} WHERE id = %d OR public_id = %s", (int) $id, $id));
    } else {
        $row = $wpdb->get_row($wpdb->prepare("SELECT id FROM {$table_subs} WHERE public_id = %s", $id));
    }

    if (!$row) {
        return false;
    }

    $db_id = (int) $row->id;
    if ($wpdb->get_var("SHOW TABLES LIKE '{$table_hist}'") === $table_hist) {
        $wpdb->delete($table_hist, ['submission_id' => $db_id]);
    }
    $deleted = $wpdb->delete($table_subs, ['id' => $db_id]);

    return ($deleted !== false);
}

/**
 * Legacy sync stub kept for compatibility.
 */
function submission_sync_to_wpdb(array $record): void
{
    // Natively stored in the database.
}

/**
 * Get the edit-request state for a submission public_id.
 */
function awis_get_edit_request(string $sub_id): ?array
{
    if ($sub_id === '' || !function_exists('get_option')) {
        return null;
    }
    $all = get_option('awis_edit_requests', []);
    if (!is_array($all) || empty($all[$sub_id]) || !is_array($all[$sub_id])) {
        return null;
    }
    return $all[$sub_id];
}

/**
 * Set or clear the edit-request state for a submission public_id.
 */
function awis_set_edit_request(string $sub_id, ?array $data): void
{
    if ($sub_id === '' || !function_exists('get_option') || !function_exists('update_option')) {
        return;
    }
    $all = get_option('awis_edit_requests', []);
    if (!is_array($all)) {
        $all = [];
    }
    if ($data === null) {
        unset($all[$sub_id]);
    } else {
        $all[$sub_id] = $data;
    }
    update_option('awis_edit_requests', $all, false);
}

/**
 * Determine whether the student is currently permitted to edit a submission.
 * Drafts and 'Needs Revision' are editable directly; all other statuses require
 * both Coordinator and Admin edit-request approval.
 */
function awis_can_student_edit(array $sub): bool
{
    $st = (string) ($sub['status'] ?? '');
    if ($st === 'Draft' || $st === 'Needs Revision') {
        return true;
    }
    $sub_id = (string) ($sub['id'] ?? '');
    $req = awis_get_edit_request($sub_id);
    return ($req !== null && ($req['state'] ?? '') === 'approved');
}
