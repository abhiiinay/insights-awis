<?php
/**
 * Direct ERP mode: answers the same five questions as the separate erp-api,
 * but by reading the ERP database from this website (both are in one cPanel account).
 *
 * Read-only. Returns only the fields the portal may keep: never dates of birth,
 * phone numbers, addresses or parents' details.
 */

function erp_is_direct(): bool
{
    return erp_cfg('ERP_MODE', 'fake') === 'direct';
}

function erp_direct_cfg(): array
{
    static $cfg = null;
    return $cfg ?? ($cfg = require __DIR__ . '/erp-direct-config.php');
}

function erp_direct_db(): PDO
{
    static $pdo = null;
    if ($pdo === null) {
        $c   = erp_direct_cfg()['db'];
        $pdo = new PDO($c['dsn'], $c['user'], $c['pass'], [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]);
    }
    return $pdo;
}

function erp_direct_date(string $raw): string
{
    $raw = trim($raw);
    foreach (erp_direct_cfg()['dob_formats'] as $fmt) {
        $d = DateTime::createFromFormat('!' . $fmt, $raw);
        if ($d && $d->format($fmt) === $raw) {
            return $d->format('Y-m-d');
        }
    }
    return '';
}

function erp_otp_enabled(): bool
{
    if (erp_is_direct()) {
        return (erp_direct_cfg()['otp']['mode'] ?? 'log') !== 'off';
    }
    return true;
}

/** Internal only: the row includes dob and mobile and is never returned as it is. */
function erp_direct_find_student(string $reg): ?array
{
    $reg = erp_normalise_reg($reg);
    if ($reg === '' || strlen($reg) > 60) {
        return null;
    }
    foreach (erp_direct_cfg()['student_tables'] as $table => $meta) {
        if (!preg_match('/^[a-z0-9_]+$/', $table)) {
            continue;
        }
        $st = erp_direct_db()->prepare(
            "SELECT std_reg_num, std_inst_id, std_name, std_dob, std_father_mob, std_status
             FROM `$table` WHERE UPPER(REPLACE(std_reg_num, ' ', '')) = ? LIMIT 1"
        );
        $st->execute([$reg]);
        if ($row = $st->fetch()) {
            return $row + ['_meta' => $meta];
        }
    }
    return null;
}

function erp_direct_institution(int $id): array
{
    static $cache = [];
    if (!isset($cache[$id])) {
        $col = erp_direct_cfg()['institution_key'] === 'uid' ? 'uid' : 'id';
        $st  = erp_direct_db()->prepare("SELECT insti_name, insti_short_name FROM institutions WHERE `$col` = ? LIMIT 1");
        $st->execute([$id]);
        $cache[$id] = $st->fetch() ?: ['insti_name' => '', 'insti_short_name' => ''];
    }
    return $cache[$id];
}

function erp_direct_has_consent(string $reg): bool
{
    try {
        $st = erp_direct_db()->prepare('SELECT 1 FROM portal_consent WHERE reg_num = ? AND revoked_at IS NULL LIMIT 1');
        $st->execute([erp_normalise_reg($reg)]);
        return (bool) $st->fetchColumn();
    } catch (PDOException $e) {
        return false;
    }
}

function erp_direct_profile(array $row): array
{
    $cfg   = erp_direct_cfg();
    $dob   = erp_direct_date((string) $row['std_dob']);
    $minor = $dob === '' ? true : (new DateTime($dob))->diff(new DateTime('today'))->y < 18;
    $inst  = erp_direct_institution((int) $row['std_inst_id']);
    $consent = true;
    if ($minor && !empty($cfg['require_consent'])) {
        $consent = erp_direct_has_consent((string) $row['std_reg_num']);
    }
    return erp_public_student([
        'register_number'  => $row['std_reg_num'],
        'display_name'     => $row['std_name'],
        'institution_code' => (string) (int) $row['std_inst_id'],
        'institution_name' => $inst['insti_name'] ?: $inst['insti_short_name'],
        'program'          => $row['_meta']['program'],
        'class_label'      => $row['_meta']['class'],
        'active'           => (int) $row['std_status'] === (int) $cfg['active_status'],
        'minor'            => $minor,
        'consent'          => $consent,
    ]);
}

function erp_direct_verify_student(string $reg, string $dob): ?array
{
    try {
        $row = erp_direct_find_student($reg);
        $ok  = $row && $dob !== '' && hash_equals(erp_direct_date((string) $row['std_dob']), $dob);
        return $ok ? ['match' => true] + erp_direct_profile($row) : ['match' => false];
    } catch (PDOException $e) {
        erp_log('direct', 'database error: ' . $e->getMessage());
        return null;
    }
}

function erp_direct_get_student(string $reg): ?array
{
    try {
        $row = erp_direct_find_student($reg);
        return $row ? ['found' => true] + erp_direct_profile($row) : ['found' => false];
    } catch (PDOException $e) {
        erp_log('direct', 'database error: ' . $e->getMessage());
        return null;
    }
}

/* ----- One-time codes (hashed, in the portal's data folder) ---------------- */

function erp_direct_otp_store(callable $change)
{
    $all = get_option('awis_erp_direct_otps', []);
    if (!is_array($all)) {
        $all = [];
    }
    foreach ($all as $k => $v) {
        if (($v['created'] ?? 0) < time() - 3600) {
            unset($all[$k]);
        }
    }
    $result = $change($all);
    update_option('awis_erp_direct_otps', $all, false);
    return $result;
}

/** TODO before going live: send $code to $mobile through your SMS provider. */
function erp_direct_send_sms(string $mobile, string $code): bool
{
    return false;
}

function erp_direct_send_otp(string $reg): ?array
{
    try {
        $reg = erp_normalise_reg($reg);
        $row = erp_direct_find_student($reg);
    } catch (PDOException $e) {
        erp_log('direct', 'database error: ' . $e->getMessage());
        return null;
    }
    $mobile = $row ? preg_replace('/\D/', '', (string) $row['std_father_mob']) : '';
    if (strlen($mobile) < 10) {
        return ['sent' => false];
    }
    $cfg  = erp_direct_cfg()['otp'];
    $code = (string) random_int(100000, 999999);
    $ref  = bin2hex(random_bytes(12));
    $allowed = erp_direct_otp_store(function (array &$all) use ($reg, $ref, $code, $cfg) {
        $recent = array_filter($all, function ($o) use ($reg) {
            return $o['reg'] === $reg && $o['created'] > time() - 3600;
        });
        if (count($recent) >= $cfg['max_sends']) {
            return false;
        }
        $all[$ref] = ['reg' => $reg, 'hash' => password_hash($code, PASSWORD_DEFAULT), 'created' => time(), 'tries' => 0];
        return true;
    });
    if (!$allowed) {
        return ['sent' => false];
    }
    if ($cfg['mode'] === 'log') {
        erp_log('direct-otp', "OTP for $reg: $code");
        if (function_exists('wp_upload_dir')) {
            $u = wp_upload_dir();
            $log_dir = $u['basedir'] . '/awis-logs';
            if (!is_dir($log_dir)) {
                @wp_mkdir_p($log_dir);
            }
            @file_put_contents($log_dir . '/otp-dev.log', date('c') . "\t$reg\t$code\n", FILE_APPEND | LOCK_EX);
        }
        $sent = true;
    } else {
        $sent = erp_direct_send_sms($mobile, $code);
    }
    return $sent ? ['sent' => true, 'reference' => $ref] : ['sent' => false];
}

function erp_direct_verify_otp(string $reference, string $code): ?array
{
    $cfg  = erp_direct_cfg()['otp'];
    $code = preg_replace('/\D/', '', $code);
    $valid = erp_direct_otp_store(function (array &$all) use ($reference, $code, $cfg) {
        if (!isset($all[$reference])) {
            return false;
        }
        $o = &$all[$reference];
        if ($o['created'] < time() - $cfg['ttl'] || $o['tries'] >= $cfg['max_tries']) {
            unset($all[$reference]);
            return false;
        }
        if (strlen($code) === 6 && password_verify($code, $o['hash'])) {
            unset($all[$reference]);
            return true;
        }
        $o['tries']++;
        return false;
    });
    return ['valid' => $valid];
}

/* ----- Coordinator login ---------------------------------------------------- */

function erp_direct_verify_staff(string $username, string $password): ?array
{
    if (function_exists('unslash_value')) {
        $username = unslash_value($username);
        $password = unslash_value($password);
    } else {
        if (function_exists('wp_unslash')) {
            $username = wp_unslash($username);
            $password = wp_unslash($password);
        } else {
            $username = stripslashes($username);
            $password = stripslashes($password);
        }
        $username = preg_replace('/\\\\+([\'"])/', '$1', $username);
        $password = preg_replace('/\\\\+([\'"])/', '$1', $password);
    }
    $username = trim($username);
    if ($username === '' || $password === '') {
        return ['valid' => false];
    }
    try {
        $st = erp_direct_db()->prepare(
            'SELECT inst_id, username, email, password, role, status FROM users WHERE (username = ? OR email = ?) LIMIT 1'
        );
        $st->execute([$username, $username]);
        $u = $st->fetch();
        $hash = $u ? (string) $u['password'] : '';
        if (!$u || strncmp($hash, '$2', 2) !== 0) {
            if ($u) {
                erp_log('direct', "unsupported password format for $username");
            }
            password_verify($password, password_hash('timing-pad', PASSWORD_DEFAULT));
            return ['valid' => false];
        }
        if (!password_verify($password, $hash)) {
            return ['valid' => false];
        }
        $inst  = erp_direct_institution((int) $u['inst_id']);
        $coord = (int) $u['status'] === 1
            && (int) $u['inst_id'] > 0
            && in_array((int) $u['role'], erp_direct_cfg()['coordinator_roles'], true);
        return [
            'valid'            => true,
            'name'             => (string) ($u['username'] ?: $inst['insti_name']),
            'institution_code' => (string) (int) $u['inst_id'],
            'institution_name' => (string) ($inst['insti_name'] ?: $inst['insti_short_name']),
            'is_coordinator'   => $coord,
        ];
    } catch (PDOException $e) {
        erp_log('direct', 'database error: ' . $e->getMessage());
        return null;
    }
}
