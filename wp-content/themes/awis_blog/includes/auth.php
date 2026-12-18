<?php
/**
 * Student login, backed by the ERP.
 *
 * Keeps the function names login.php and mycorner.php already use:
 * student_login(), is_student_logged_in(), current_student(),
 * require_student_login(), student_logout().
 *
 * Students log in with their register number and the password they chose
 * on the Activate page. Each login re-checks the ERP, so students who have
 * passed out or left are blocked automatically.
 */

require_once __DIR__ . '/erp.php';
require_once __DIR__ . '/student-store.php';


if (session_status() !== PHP_SESSION_ACTIVE) {
    session_set_cookie_params([
        'httponly' => true,
        'samesite' => 'Lax',
        'secure'   => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
    ]);
    session_start();
}

$GLOBALS['student_login_error'] = '';

/** Why the last student_login() failed, in words a student understands. */
function student_login_error(): string
{
    return (string) $GLOBALS['student_login_error'];
}

function student_login(string $reg, string $password): bool
{
    $reg = erp_normalise_reg($reg);
    $ip  = client_ip();
    $GLOBALS['student_login_error'] = '';

    if (throttle_blocked("login:$reg", 5, 900) || throttle_blocked("login-ip:$ip", 30, 900)) {
        $GLOBALS['student_login_error'] = 'Too many attempts. Wait 15 minutes, then try again.';
        portal_log('login', $reg, 'throttled');
        return false;
    }

    $account = account_get($reg);
    if (!$account || !password_verify($password, (string) ($account['password_hash'] ?? ''))) {
        throttle_fail("login:$reg");
        throttle_fail("login-ip:$ip");
        $GLOBALS['student_login_error'] = $account
            ? 'That password is not right. Forgot it? Reset it with your date of birth.'
            : 'There is no account for that register number yet. Activate it first.';
        portal_log('login', $reg, $account ? 'bad-password' : 'no-account');
        return false;
    }

    // Re-check with the ERP on every login.
    $fresh = erp_get_student($reg);
    if ($fresh === null) {
        $grace = (int) erp_cfg('ERP_OFFLINE_GRACE_HOURS', 24) * 3600;
        if (time() - (int) ($account['synced_at'] ?? 0) > $grace) {
            $GLOBALS['student_login_error'] = 'We can’t reach the student records system right now. Try again in a few minutes.';
            portal_log('login', $reg, 'erp-down-blocked');
            return false;
        }
        portal_log('login', $reg, 'erp-down-allowed');
    } elseif (empty($fresh['found']) || empty($fresh['active'])) {
        $GLOBALS['student_login_error'] = 'Your record shows you are no longer enrolled. If that’s wrong, contact your institution office.';
        portal_log('login', $reg, 'inactive');
        return false;
        } else {
        unset($fresh['found']);
        $old_name = (string) ($account['profile']['display_name'] ?? '');
        account_update_profile($reg, $fresh);

        // Name corrected in the ERP: correct it on this student's pieces too.
        if ($fresh['display_name'] !== '' && $fresh['display_name'] !== $old_name) {
            global $wpdb;
            $wpdb->update(
                $wpdb->prefix . 'awis_submissions',
                ['student_name' => $fresh['display_name']],
                ['student_reg'  => $reg]
            );
        }
    }

    throttle_clear("login:$reg");
    student_start_session($reg);
    portal_log('login', $reg, 'ok');
    return true;
}

/** Log a student in after a successful login or activation. */
function student_start_session(string $reg): void
{
    if (!headers_sent()) {
        session_regenerate_id(true);
    }
    $_SESSION['student_reg']      = $reg;
    $_SESSION['student_login_at'] = time();
}

function is_student_logged_in(): bool
{
    return current_student() !== null;
}

/**
 * The logged-in student, or null. Fields come from the ERP and are read-only.
 * 'id' is the register number.
 */
function current_student(): ?array
{
    $reg = (string) ($_SESSION['student_reg'] ?? '');
    if ($reg === '') {
        return null;
    }
    $account = account_get($reg);
    if (!$account) {
        return null;
    }
    $p = $account['profile'] ?? [];
    $prog = (string) ($p['program'] ?? '');
    $year = (string) ($p['class_label'] ?? '');
    if ($prog !== '' && $year !== '') {
        $year = trim(preg_replace('/^' . preg_quote($prog, '/') . ',\s*/i', '', $year));
    }
    return [
        'id'               => $reg,
        'username'         => $reg,
        'register_number'  => $reg,
        'email'            => '',
        'name'             => (string) ($p['display_name'] ?? $reg),
        'institution'      => (string) ($p['institution_name'] ?? ''),
        'institution_code' => (string) ($p['institution_code'] ?? ''),
        'program'          => $prog,
        'year'             => $year,
        'minor'            => !empty($p['minor']),
        'consent'          => !empty($p['consent']),
    ];
}

/** True when an under-18 student is still waiting for their consent form. */
function student_needs_consent(?array $stu): bool
{
    return $stu !== null && $stu['minor'] && !$stu['consent'];
}

function require_student_login(string $loginUrl = 'login'): void
{
    if (!is_student_logged_in()) {
        header('Location: ' . $loginUrl);
        exit;
    }
}

function student_logout(): void
{
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $p = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $p['path'], $p['domain'], $p['secure'], $p['httponly']);
    }
    session_destroy();
    session_start();
}

/* ---------------------------------------------------------------------------
 * Submissions (delegates to database in includes/submissions.php)
 * ------------------------------------------------------------------------- */

function get_student_submissions(string $student_id): array
{
    require_once __DIR__ . '/submissions.php';
    $all = submissions_all();
    $rows = [];
    foreach ($all as $r) {
        if (($r['student_id'] ?? '') === $student_id) {
            $rows[] = $r;
        }
    }
    return $rows;
}

function save_student_submission(array $record): bool
{
    require_once __DIR__ . '/submissions.php';
    return (submission_create($record) !== null);
}
