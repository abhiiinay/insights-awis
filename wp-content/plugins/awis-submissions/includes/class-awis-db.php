<?php
if (!defined('ABSPATH')) {
    exit;
}

function awis_get_db_version(): string {
    return '1.0.0';
}

function awis_install_db(): void {
    global $wpdb;

    $charset_collate = $wpdb->get_charset_collate();
    require_once ABSPATH . 'wp-admin/includes/upgrade.php';

    $table_submissions = $wpdb->prefix . 'awis_submissions';
    $sql_submissions = "CREATE TABLE {$table_submissions} (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  public_id CHAR(16) NOT NULL,
  student_reg VARCHAR(40) NOT NULL,
  student_name VARCHAR(120) NOT NULL,
  institution_code VARCHAR(20) NOT NULL,
  institution_name VARCHAR(160) NOT NULL,
  class_label VARCHAR(120) NOT NULL,
  title VARCHAR(160) NOT NULL,
  category VARCHAR(60) NOT NULL,
  content MEDIUMTEXT NOT NULL,
  image_path VARCHAR(255) NULL,
  status VARCHAR(30) NOT NULL,
  feedback TEXT NULL,
  submitted_by VARCHAR(80) NOT NULL,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  published_at DATETIME NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY public_id (public_id),
  KEY institution_status (institution_code, status),
  KEY student_reg (student_reg),
  KEY status_created (status, created_at)
) {$charset_collate};";

    $table_history = $wpdb->prefix . 'awis_submission_history';
    $sql_history = "CREATE TABLE {$table_history} (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  submission_id BIGINT UNSIGNED NOT NULL,
  at DATETIME NOT NULL,
  actor VARCHAR(80) NOT NULL,
  actor_type VARCHAR(20) NOT NULL,
  action VARCHAR(40) NOT NULL,
  note TEXT NULL,
  PRIMARY KEY  (id),
  KEY submission_id (submission_id)
) {$charset_collate};";

    dbDelta($sql_submissions);
    dbDelta($sql_history);

    update_option('awis_db_version', awis_get_db_version());
}

function awis_check_db_version(): void {
    if (get_option('awis_db_version') !== awis_get_db_version()) {
        awis_install_db();
    }
}

/**
 * Get count of rows awaiting admin approval.
 */
function awis_get_pending_approval_count(): int {
    global $wpdb;
    if (function_exists('awis_sync_submissions_from_file')) {
        awis_sync_submissions_from_file(false);
    }
    $count = $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}awis_submissions WHERE status = 'Pending Admin Approval'");
    return (int) $count;
}

/**
 * Get count of published rows.
 */
function awis_get_published_count(): int {
    global $wpdb;
    $count = $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}awis_submissions WHERE status = 'Published'");
    return (int) $count;
}

/**
 * Get count of unpublished rows (previously published, now unpublished).
 */
function awis_get_unpublished_count(): int {
    global $wpdb;
    $count = $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}awis_submissions WHERE status = 'Unpublished'");
    return (int) $count;
}


/**
 * Add an entry to the history table.
 */
function awis_add_submission_history(int $submission_id, string $action, string $actor, string $actor_type, ?string $note = null): bool {
    global $wpdb;
    $res = $wpdb->insert(
        $wpdb->prefix . 'awis_submission_history',
        [
            'submission_id' => $submission_id,
            'at'            => current_time('mysql'),
            'actor'         => $actor,
            'actor_type'    => $actor_type,
            'action'        => $action,
            'note'          => $note,
        ],
        ['%d', '%s', '%s', '%s', '%s', '%s']
    );
    return $res !== false;
}

/**
 * Generate a unique 16-character hex public ID.
 */
function awis_generate_public_id(): string {
    global $wpdb;
    do {
        $hex = bin2hex(random_bytes(8));
        $exists = $wpdb->get_var($wpdb->prepare("SELECT id FROM {$wpdb->prefix}awis_submissions WHERE public_id = %s", $hex));
    } while (!empty($exists));

    return $hex;
}
