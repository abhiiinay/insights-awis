<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Configure roles and capabilities for AWIS Student Writing.
 */
function awis_setup_roles_and_caps(): void {
    // Add capability to administrator
    $admin = get_role('administrator');
    if ($admin && !$admin->has_cap('awis_review_submissions')) {
        $admin->add_cap('awis_review_submissions');
    }

    // Create or update Chief Editor role
    $chief_editor = get_role('awis_chief_editor');
    if (!$chief_editor) {
        add_role('awis_chief_editor', __('Chief Editor', 'awis-submissions'), [
            'read'                    => true,
            'awis_review_submissions' => true,
        ]);
    } else {
        $chief_editor->add_cap('read');
        $chief_editor->add_cap('awis_review_submissions');
    }
}

/**
 * Limit sidebar menus for Chief Editor to Dashboard, Profile, and Student Writing.
 */
add_action('admin_menu', 'awis_restrict_chief_editor_menu', 999);
function awis_restrict_chief_editor_menu(): void {
    if (!is_user_logged_in()) {
        return;
    }

    $user = wp_get_current_user();
    if (in_array('awis_chief_editor', (array) $user->roles, true) || (current_user_can('awis_review_submissions') && !current_user_can('manage_options'))) {
        global $menu;
        $allowed = [
            'index.php',
            'profile.php',
            'awis-submissions',
            'awis-published-submissions',
            'awis-unpublished-submissions',
            'awis-featured-submissions',
            'awis-student-authors',
        ];
        foreach ($menu as $index => $item) {
            $slug = $item[2] ?? '';
            if (!in_array($slug, $allowed, true)) {
                unset($menu[$index]);
            }
        }
    }
}

/**
 * Restrict direct URL navigation to disallowed admin screens for Chief Editor.
 */
add_action('admin_init', 'awis_restrict_chief_editor_screens');
function awis_restrict_chief_editor_screens(): void {
    if (!is_user_logged_in() || !is_admin()) {
        return;
    }
    if (defined('DOING_AJAX') && DOING_AJAX) {
        return;
    }

    $user = wp_get_current_user();
    if (in_array('awis_chief_editor', (array) $user->roles, true) || (current_user_can('awis_review_submissions') && !current_user_can('manage_options'))) {
        global $pagenow;
        $allowed_pages = ['index.php', 'profile.php', 'admin.php', 'admin-ajax.php', 'admin-post.php'];
        if (!in_array($pagenow, $allowed_pages, true)) {
            wp_safe_redirect(admin_url('admin.php?page=awis-submissions'));
            exit;
        }
    }
}

/**
 * Clean up admin bar items for Chief Editor.
 */
add_action('wp_before_admin_bar_render', 'awis_cleanup_chief_editor_admin_bar');
function awis_cleanup_chief_editor_admin_bar(): void {
    $user = wp_get_current_user();
    if (in_array('awis_chief_editor', (array) $user->roles, true) || (current_user_can('awis_review_submissions') && !current_user_can('manage_options'))) {
        global $wp_admin_bar;
        if ($wp_admin_bar) {
            $wp_admin_bar->remove_node('new-content');
            $wp_admin_bar->remove_node('comments');
        }
    }
}
