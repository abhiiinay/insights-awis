<?php
/**
 * Student accounts, attempt limits and activity logging, backed by MySQL database.
 *
 * All data is stored in the database:
 * - wp_awis_student_accounts (passwords as bcrypt hashes, profile details)
 * - wp_awis_throttles (rate limiting attempts)
 * - wp_awis_auth_logs (authentication & activity logs)
 */

if (!defined('ABSPATH')) {
    $wp_load = dirname(__DIR__, 4) . '/wp-load.php';
    if (file_exists($wp_load)) {
        require_once $wp_load;
    }
}

/** Ensure tables exist in the database */
function awis_ensure_student_tables(): void
{
    global $wpdb;
    if (!$wpdb) return;

    static $checked = false;
    if ($checked) return;
    $checked = true;

    $charset = $wpdb->get_charset_collate();

    $t_accounts  = $wpdb->prefix . 'awis_student_accounts';
    $t_throttles = $wpdb->prefix . 'awis_throttles';
    $t_logs      = $wpdb->prefix . 'awis_auth_logs';

    if ($wpdb->get_var("SHOW TABLES LIKE '{$t_accounts}'") !== $t_accounts) {
        $wpdb->query("CREATE TABLE IF NOT EXISTS `{$t_accounts}` (
          `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
          `register_number` VARCHAR(64) NOT NULL UNIQUE,
          `password_hash` VARCHAR(255) NOT NULL,
          `display_name` VARCHAR(191) DEFAULT '',
          `institution_code` VARCHAR(64) DEFAULT '',
          `institution_name` VARCHAR(191) DEFAULT '',
          `program` VARCHAR(100) DEFAULT '',
          `class_label` VARCHAR(100) DEFAULT '',
          `active` TINYINT(1) DEFAULT 1,
          `minor` TINYINT(1) DEFAULT 0,
          `consent` TINYINT(1) DEFAULT 1,
          `profile_json` LONGTEXT NULL,
          `activated_at` DATETIME NULL,
          `password_set_at` DATETIME NULL,
          `synced_at` BIGINT NULL,
          `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
          `updated_at` DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
          INDEX `idx_reg` (`register_number`)
        ) $charset;");
    }

    if ($wpdb->get_var("SHOW TABLES LIKE '{$t_throttles}'") !== $t_throttles) {
        $wpdb->query("CREATE TABLE IF NOT EXISTS `{$t_throttles}` (
          `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
          `throttle_key` VARCHAR(191) NOT NULL,
          `attempted_at` BIGINT NOT NULL,
          INDEX `idx_key_attempt` (`throttle_key`, `attempted_at`)
        ) $charset;");
    }

    if ($wpdb->get_var("SHOW TABLES LIKE '{$t_logs}'") !== $t_logs) {
        $wpdb->query("CREATE TABLE IF NOT EXISTS `{$t_logs}` (
          `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
          `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
          `event` VARCHAR(50) NOT NULL,
          `reg` VARCHAR(64) NOT NULL,
          `result` VARCHAR(50) NOT NULL,
          `ip` VARCHAR(45) NOT NULL,
          INDEX `idx_event` (`event`),
          INDEX `idx_reg` (`reg`)
        ) $charset;");
    }
}

/* ----- Accounts ----------------------------------------------------------- */

function account_get(string $reg): ?array
{
    global $wpdb;
    if (!$wpdb) return null;
    awis_ensure_student_tables();

    $reg = strtoupper(trim($reg));
    $table = $wpdb->prefix . 'awis_student_accounts';
    $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$table} WHERE register_number = %s", $reg));
    if (!$row) {
        return null;
    }

    $profile = json_decode((string)($row->profile_json ?? ''), true);
    if (!is_array($profile)) {
        $profile = [
            'register_number'  => $row->register_number,
            'display_name'     => $row->display_name,
            'institution_code' => $row->institution_code,
            'institution_name' => $row->institution_name,
            'program'          => $row->program,
            'class_label'      => $row->class_label,
            'active'           => (bool) $row->active,
            'minor'            => (bool) $row->minor,
            'consent'          => (bool) $row->consent,
        ];
    }

    return [
        'password_hash' => $row->password_hash,
        'profile'       => $profile,
        'activated_at'  => $row->activated_at,
        'password_set'  => $row->password_set_at,
        'synced_at'     => (int) $row->synced_at,
    ];
}

/** Create the account, or replace the password on reset. */
function account_set_password(string $reg, string $password, array $profile): bool
{
    global $wpdb;
    if (!$wpdb) return false;
    awis_ensure_student_tables();

    $reg = strtoupper(trim($reg));
    $hash = password_hash($password, PASSWORD_DEFAULT);
    $table = $wpdb->prefix . 'awis_student_accounts';
    $now = current_time('mysql');
    $time_ts = time();

    // Preserve original activation date if account already exists
    $existing = $wpdb->get_row($wpdb->prepare("SELECT activated_at FROM {$table} WHERE register_number = %s", $reg));
    $activated_at = $existing && !empty($existing->activated_at) ? $existing->activated_at : $now;

    $result = $wpdb->replace(
        $table,
        [
            'register_number'  => $reg,
            'password_hash'    => $hash,
            'display_name'     => (string) ($profile['display_name'] ?? ''),
            'institution_code' => (string) ($profile['institution_code'] ?? ''),
            'institution_name' => (string) ($profile['institution_name'] ?? ''),
            'program'          => (string) ($profile['program'] ?? ''),
            'class_label'      => (string) ($profile['class_label'] ?? ''),
            'active'           => !empty($profile['active']) ? 1 : 0,
            'minor'            => !empty($profile['minor']) ? 1 : 0,
            'consent'          => !empty($profile['consent']) ? 1 : 0,
            'profile_json'     => json_encode($profile, JSON_UNESCAPED_UNICODE),
            'activated_at'     => $activated_at,
            'password_set_at'  => $now,
            'synced_at'        => $time_ts,
        ],
        ['%s', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%d', '%d', '%s', '%s', '%s', '%d']
    );

    return $result !== false;
}

function account_update_profile(string $reg, array $profile): void
{
    global $wpdb;
    if (!$wpdb) return;
    awis_ensure_student_tables();

    $reg = strtoupper(trim($reg));
    $table = $wpdb->prefix . 'awis_student_accounts';
    $time_ts = time();

    $wpdb->update(
        $table,
        [
            'display_name'     => (string) ($profile['display_name'] ?? ''),
            'institution_code' => (string) ($profile['institution_code'] ?? ''),
            'institution_name' => (string) ($profile['institution_name'] ?? ''),
            'program'          => (string) ($profile['program'] ?? ''),
            'class_label'      => (string) ($profile['class_label'] ?? ''),
            'active'           => !empty($profile['active']) ? 1 : 0,
            'minor'            => !empty($profile['minor']) ? 1 : 0,
            'consent'          => !empty($profile['consent']) ? 1 : 0,
            'profile_json'     => json_encode($profile, JSON_UNESCAPED_UNICODE),
            'synced_at'        => $time_ts,
        ],
        ['register_number' => $reg],
        ['%s', '%s', '%s', '%s', '%s', '%d', '%d', '%d', '%s', '%d'],
        ['%s']
    );
}

/* ----- Attempt limits ------------------------------------------------------ */

/** True when $key has $max or more failures in the last $window seconds. */
function throttle_blocked(string $key, int $max, int $window): bool
{
    global $wpdb;
    if (!$wpdb) return false;
    awis_ensure_student_tables();

    $table = $wpdb->prefix . 'awis_throttles';
    $cutoff = time() - $window;
    $hits = (int) $wpdb->get_var($wpdb->prepare(
        "SELECT COUNT(*) FROM {$table} WHERE throttle_key = %s AND attempted_at > %d",
        $key,
        $cutoff
    ));
    return $hits >= $max;
}

function throttle_fail(string $key): void
{
    global $wpdb;
    if (!$wpdb) return;
    awis_ensure_student_tables();

    $table = $wpdb->prefix . 'awis_throttles';
    $now = time();
    $wpdb->insert(
        $table,
        [
            'throttle_key' => $key,
            'attempted_at' => $now,
        ],
        ['%s', '%d']
    );

    // Periodically prune stale throttle records older than 1 hour (approx 5% chance)
    if (mt_rand(1, 20) === 1) {
        $purge_before = $now - 3600;
        $wpdb->query($wpdb->prepare("DELETE FROM {$table} WHERE attempted_at < %d", $purge_before));
    }
}

function throttle_clear(string $key): void
{
    global $wpdb;
    if (!$wpdb) return;
    awis_ensure_student_tables();

    $table = $wpdb->prefix . 'awis_throttles';
    $wpdb->delete($table, ['throttle_key' => $key], ['%s']);
}

function client_ip(): string
{
    // REMOTE_ADDR only: forwarded headers can be faked by the visitor.
    return (string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown');
}

/** Log logins and activations to the database. Never passwords, DOBs or codes. */
function portal_log(string $event, string $reg, string $result): void
{
    global $wpdb;
    if (!$wpdb) return;
    awis_ensure_student_tables();

    $table = $wpdb->prefix . 'awis_auth_logs';
    $wpdb->insert(
        $table,
        [
            'created_at' => current_time('mysql'),
            'event'      => substr($event, 0, 50),
            'reg'        => substr($reg, 0, 64),
            'result'     => substr($result, 0, 50),
            'ip'         => substr(client_ip(), 0, 45),
        ],
        ['%s', '%s', '%s', '%s', '%s']
    );
}

// Backward-compatibility stubs (returns safe directory inside wp-content/uploads, never root)
function portal_data_dir(): string {
    if (function_exists('wp_upload_dir')) {
        $u = wp_upload_dir();
        $dir = $u['basedir'] . '/awis-data';
        if (!is_dir($dir)) {
            @wp_mkdir_p($dir);
        }
        return $dir;
    }
    return WP_CONTENT_DIR . '/uploads/awis-data';
}
function store_path(string $name): string {
    return portal_data_dir() . '/' . preg_replace('/[^a-zA-Z0-9_-]/', '', $name) . '.json';
}
function store_read(string $name): array { return []; }
function store_update(string $name, callable $change): bool { return true; }
