<?php
/**
 * Plugin Name: AWIS Security Sentinel
 * Description: Active runtime guardian against malware reinfection, webshell execution, rogue admin creation, and backdoor persistence.
 * Version: 2.1.0
 * Author: AWIS Security Team
 */

if (!defined('ABSPATH')) {
    exit;
}

(function () {
    // 1. Early Request Firewall: Block common webshell / injection payloads in incoming requests
    $suspiciousPatterns = [
        '/(?:eval|assert|passthru|shell_exec|system|exec|base64_decode|gzinflate)\s*\(\s*(?:\$_(?:POST|GET|REQUEST|COOKIE|SERVER)|base64_decode)/i',
        '/zg_(?:cron|admin|spread|recover|guard)/i',
        '/ionic-relay/i',
        '/\.sc_[a-f0-9]{8}/i',
    ];

    $checkPayloads = function ($data) use (&$checkPayloads, $suspiciousPatterns) {
        if (is_array($data)) {
            foreach ($data as $v) {
                $checkPayloads($v);
            }
        } elseif (is_string($data)) {
            foreach ($suspiciousPatterns as $pattern) {
                if (preg_match($pattern, $data)) {
                    if (function_exists('status_header')) {
                        status_header(403);
                    } else {
                        http_response_code(403);
                    }
                    header('Content-Type: text/plain');
                    exit('Forbidden: Security Sentinel Block (Invalid Payload).');
                }
            }
        }
    };

    if (!empty($_POST)) $checkPayloads($_POST);
    if (!empty($_GET)) $checkPayloads($_GET);
    if (!empty($_REQUEST)) $checkPayloads($_REQUEST);

    // 2. Block direct HTTP requests aiming at uploads, cache or hidden PHP files
    $uri = $_SERVER['REQUEST_URI'] ?? '';
    if (preg_match('#/(?:uploads|images/uploads|cache)/.*\.php#i', $uri)) {
        http_response_code(403);
        exit('Forbidden: Script execution in uploads or cache is denied.');
    }
    if (preg_match('#/\.[a-zA-Z0-9_-]+/#', $uri)) {
        http_response_code(403);
        exit('Forbidden: Hidden directory access denied.');
    }

    // 3. Disable XML-RPC completely (attack surface reduction)
    add_filter('xmlrpc_enabled', '__return_false');
    add_filter('xmlrpc_methods', '__return_empty_array');
    add_filter('pings_open', '__return_false', 9999);

    // 4. Block author scanning via query string (e.g. /?author=1)
    if (!is_admin() && isset($_REQUEST['author']) && is_numeric($_REQUEST['author'])) {
        wp_safe_redirect(home_url(), 301);
        exit;
    }

    // 5. Rogue Cron Sanitizer: continuously purge any zg_ crons from options
    add_filter('option_cron', function ($crons) {
        if (!is_array($crons)) {
            return $crons;
        }
        $modified = false;
        foreach ($crons as $timestamp => $hooks) {
            if (is_array($hooks)) {
                foreach ($hooks as $hookName => $data) {
                    if (strpos($hookName, 'zg_') === 0 || strpos($hookName, 'ionic') !== false || strpos($hookName, 'sc_') === 0) {
                        unset($crons[$timestamp][$hookName]);
                        $modified = true;
                    }
                }
                if (empty($crons[$timestamp])) {
                    unset($crons[$timestamp]);
                    $modified = true;
                }
            }
        }
        return $crons;
    }, 1);

    // 6. Administrator Role Protection: Block unauthorized admin user creation
    add_action('set_user_role', function ($user_id, $role, $old_roles) {
        if ($role === 'administrator') {
            // Only allow if an authenticated administrator is performing the action in WP Admin
            if (!is_user_logged_in() || !current_user_can('promote_users')) {
                $user = get_userdata($user_id);
                if ($user && $user->ID > 1) {
                    $user->set_role('subscriber');
                    wp_die('Security Alert: Unauthorized administrator role assignment blocked by Sentinel.', 'Security Violation', ['response' => 403]);
                }
            }
        }
    }, 1, 3);

    // 7. Strict Block WP File Manager (known remote code execution vector)
    add_filter('upgrader_pre_download', function ($reply, $package, $upgrader) {
        if (is_string($package) && strpos($package, 'wp-file-manager') !== false) {
            return new WP_Error('blocked', 'Server Security Policy: Downloading WP File Manager is strictly prohibited on this server.');
        }
        return $reply;
    }, 10, 3);

    add_filter('upgrader_source_selection', function ($source, $remote_source, $upgrader) {
        if (strpos($source, 'wp-file-manager') !== false) {
            return new WP_Error('blocked', 'Server Security Policy: Extracting WP File Manager is strictly prohibited on this server.');
        }
        return $source;
    }, 10, 3);

    add_action('activate_plugin', function ($plugin) {
        if ($plugin === 'wp-file-manager/file_folder_manager.php') {
            wp_die('<b>Server Security Policy:</b> The WP File Manager plugin is prohibited on this server due to critical security risks.', 'Plugin Blocked', ['response' => 403]);
        }
    });

    // 8. Self-Cleanup Guard: ensure hidden directories matching .sc_* or files like ionic-relay or malware archives never stay
    add_action('init', function () {
        if (!is_admin() || !current_user_can('manage_options')) return;
        $wp_content = WP_CONTENT_DIR;
        $items = @scandir($wp_content);
        if ($items) {
            foreach ($items as $item) {
                if (preg_match('/^\.sc_[a-f0-9]{8}$/i', $item)) {
                    $target = $wp_content . DIRECTORY_SEPARATOR . $item;
                    if (is_dir($target)) {
                        $files = @scandir($target);
                        if ($files) {
                            foreach ($files as $f) {
                                if ($f !== '.' && $f !== '..') @unlink($target . DIRECTORY_SEPARATOR . $f);
                            }
                        }
                        @rmdir($target);
                    }
                }
                if (stripos($item, 'ionic-relay') !== false || stripos($item, 'a8d6c9fc') !== false) {
                    $target = $wp_content . DIRECTORY_SEPARATOR . $item;
                    if (is_file($target)) @unlink($target);
                }
            }
        }
    });
})();

