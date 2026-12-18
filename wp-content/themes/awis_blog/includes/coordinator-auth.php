<?php
/**
 * Coordinator authentication, backed by ERP staff verification.
 *
 * Session key: 'awis_coordinator'.
 * Completely separate from student session key 'student_reg'.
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

$GLOBALS['coordinator_login_error'] = '';

/**
 * Return error message for the last failed coordinator_login() attempt.
 */
function coordinator_login_error(): string
{
    return (string) ($GLOBALS['coordinator_login_error'] ?? '');
}

/**
 * Attempt coordinator login.
 * Throttles: 5 failures per username, 20 per IP in 15 minutes (900 seconds).
 */
function coordinator_login(string $username, string $password): bool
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
    $ip       = client_ip();
    $GLOBALS['coordinator_login_error'] = '';

    if ($username === '' || $password === '') {
        $GLOBALS['coordinator_login_error'] = "Enter your ERP username and password.";
        return false;
    }

    if (throttle_blocked("coord:$username", 5, 900) || throttle_blocked("coord-ip:$ip", 20, 900)) {
        $GLOBALS['coordinator_login_error'] = 'Too many attempts. Wait 15 minutes, then try again.';
        portal_log('coord-login', $username, 'throttled');
        return false;
    }

    $staff = erp_verify_staff($username, $password);

    if ($staff === null) {
        $GLOBALS['coordinator_login_error'] = "We can't reach the ERP right now. Try again in a few minutes.";
        portal_log('coord-login', $username, 'erp-down');
        return false;
    }

    if (empty($staff['valid'])) {
        throttle_fail("coord:$username");
        throttle_fail("coord-ip:$ip");
        $GLOBALS['coordinator_login_error'] = "That username or password isn't right.";
        portal_log('coord-login', $username, 'bad-password');
        return false;
    }

    if (empty($staff['is_coordinator'])) {
        throttle_fail("coord:$username");
        throttle_fail("coord-ip:$ip");
        $GLOBALS['coordinator_login_error'] = "Your ERP account isn't set up as a coordinator. Contact the admin team.";
        portal_log('coord-login', $username, 'not-coordinator');
        return false;
    }

    // Success
    throttle_clear("coord:$username");
    if (!headers_sent()) {
        session_regenerate_id(true);
    }

    $_SESSION['awis_coordinator'] = [
        'username'         => $username,
        'name'             => (string) ($staff['name'] ?? $username),
        'institution_code' => (string) ($staff['institution_code'] ?? ''),
        'institution_name' => (string) ($staff['institution_name'] ?? ''),
        'login_at'         => time(),
        'last_seen'        => time(),
    ];

    portal_log('coord-login', $username, 'ok');
    return true;
}

/**
 * Return current coordinator array, or null if not logged in / session expired.
 * Session ends after 60 minutes idle or 8 hours total.
 */
function current_coordinator(): ?array
{
    $coord = $_SESSION['awis_coordinator'] ?? null;
    if (!is_array($coord) || empty($coord['username'])) {
        return null;
    }

    $now = time();
    $login_at  = (int) ($coord['login_at'] ?? 0);
    $last_seen = (int) ($coord['last_seen'] ?? 0);

    // 60 minutes idle (3600 seconds) or 8 hours total (28800 seconds)
    if (($now - $last_seen > 3600) || ($now - $login_at > 28800)) {
        coordinator_logout();
        return null;
    }

    // Update last_seen activity timestamp
    $_SESSION['awis_coordinator']['last_seen'] = $now;
    return $_SESSION['awis_coordinator'];
}

function is_coordinator_logged_in(): bool
{
    return current_coordinator() !== null;
}

function require_coordinator_login(string $loginUrl = 'coordinator-login'): void
{
    if (!is_coordinator_logged_in()) {
        header('Location: ' . $loginUrl);
        exit;
    }
}

function coordinator_logout(): void
{
    $coord = $_SESSION['awis_coordinator'] ?? null;
    $user  = is_array($coord) ? ($coord['username'] ?? 'unknown') : 'unknown';
    unset($_SESSION['awis_coordinator']);
    portal_log('coord-logout', $user, 'ok');
}
