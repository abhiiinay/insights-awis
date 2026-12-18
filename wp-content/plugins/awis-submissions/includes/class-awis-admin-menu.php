<?php
if (!defined('ABSPATH')) {
    exit;
}

add_action('admin_menu', 'awis_register_admin_menus');
function awis_register_admin_menus(): void {
    // 1. Calculate count bubble for Pending Admin Approval
    $pending_count = awis_get_pending_approval_count();
    $bubble = '';
    if ($pending_count > 0) {
        $bubble = sprintf(
            ' <span class="awaiting-mod"><span class="pending-count">%s</span></span>',
            number_format_i18n($pending_count)
        );
    }

    $main_menu_title = __('Student Writing', 'awis-submissions') . $bubble;

    // Top-level menu 1: Student Writing - position 26, dashicons-edit-page
    add_menu_page(
        __('Student Writing', 'awis-submissions'),
        $main_menu_title,
        'awis_review_submissions',
        'awis-submissions',
        'awis_render_submissions_list_page',
        'dashicons-edit-page',
        26
    );

    // Submenu 1: Awaiting approval (default screen)
    add_submenu_page(
        'awis-submissions',
        __('Awaiting approval', 'awis-submissions'),
        __('Awaiting approval', 'awis-submissions'),
        'awis_review_submissions',
        'awis-submissions',
        'awis_render_submissions_list_page'
    );

    // Submenu 2: All submissions
    add_submenu_page(
        'awis-submissions',
        __('All submissions', 'awis-submissions'),
        __('All submissions', 'awis-submissions'),
        'awis_review_submissions',
        'awis-all-submissions',
        'awis_render_all_submissions_page'
    );

    // Top-level menu 2: Published - position 27, in WP sidebar right after Student Writing
    $pub_count = function_exists('awis_get_published_count') ? awis_get_published_count() : 0;
    $pub_bubble = '';
    if ($pub_count > 0) {
        $pub_bubble = sprintf(
            ' <span class="awaiting-mod" style="background-color:#10b981;"><span class="pending-count">%s</span></span>',
            number_format_i18n($pub_count)
        );
    }
    $pub_menu_title = __('Published', 'awis-submissions') . $pub_bubble;

    add_menu_page(
        __('Published Writing', 'awis-submissions'),
        $pub_menu_title,
        'awis_review_submissions',
        'awis-published-submissions',
        'awis_render_published_submissions_page',
        'dashicons-yes-alt',
        27
    );

    // Top-level menu 3: Unpublished - position 28, in WP sidebar right after Published
    $unpub_count = function_exists('awis_get_unpublished_count') ? awis_get_unpublished_count() : 0;
    $unpub_bubble = '';
    if ($unpub_count > 0) {
        $unpub_bubble = sprintf(
            ' <span class="awaiting-mod" style="background-color:#64748b;"><span class="pending-count">%s</span></span>',
            number_format_i18n($unpub_count)
        );
    }
    $unpub_menu_title = __('Unpublished', 'awis-submissions') . $unpub_bubble;

    add_menu_page(
        __('Unpublished Writing', 'awis-submissions'),
        $unpub_menu_title,
        'awis_review_submissions',
        'awis-unpublished-submissions',
        'awis_render_unpublished_submissions_page',
        'dashicons-hidden',
        28
    );

    // Top-level menu 4: Edit Requests - position 29
    $all_edit_reqs = get_option('awis_edit_requests', []);
    $er_admin_count = 0;
    if (is_array($all_edit_reqs)) {
        foreach ($all_edit_reqs as $er_item) {
            if (is_array($er_item) && ($er_item['state'] ?? '') === 'pending_admin') {
                $er_admin_count++;
            }
        }
    }
    $er_bubble = '';
    if ($er_admin_count > 0) {
        $er_bubble = sprintf(
            ' <span class="awaiting-mod" style="background-color:#2563eb;"><span class="pending-count">%s</span></span>',
            number_format_i18n($er_admin_count)
        );
    }
    $er_menu_title = __('Edit Requests', 'awis-submissions') . $er_bubble;

    add_menu_page(
        __('Student Edit Requests', 'awis-submissions'),
        $er_menu_title,
        'awis_review_submissions',
        'awis-edit-requests',
        'awis_render_edit_requests_page',
        'dashicons-edit',
        29
    );

    // Submenu 3: Import old submissions (administrators only)
    add_submenu_page(
        'awis-submissions',
        __('Import old submissions', 'awis-submissions'),
        __('Import old submissions', 'awis-submissions'),
        'manage_options',
        'awis-import-submissions',
        'awis_render_import_page'
    );

    // Hidden detail page: admin.php?page=awis-submission&id=PUBLIC_ID
    add_submenu_page(
        null,
        __('Submission details', 'awis-submissions'),
        __('Submission details', 'awis-submissions'),
        'awis_review_submissions',
        'awis-submission',
        'awis_render_submission_detail_page'
    );
}

/**
 * Render the default list page ("Awaiting approval" pre-filtered)
 */
function awis_render_submissions_list_page(): void {
    if (!current_user_can('awis_review_submissions')) {
        wp_die(esc_html__('Sorry, you are not allowed to access this page.', 'awis-submissions'), 403);
    }

    // Default to 'Pending Admin Approval' if no status is specified
    if (!isset($_GET['status'])) {
        $_GET['status'] = 'Pending Admin Approval';
    }

    $list_table = new Awis_List_Table();
    $list_table->prepare_items();
    ?>
    <div class="wrap">
        <h1 class="wp-heading-inline"><?php esc_html_e('Student Writing Submissions', 'awis-submissions'); ?></h1>
        <hr class="wp-header-end">

        <form id="awis-submissions-filter" method="get">
            <input type="hidden" name="page" value="awis-submissions">
            <input type="hidden" name="status" value="<?php echo esc_attr($_GET['status']); ?>">
            <?php
            $list_table->views();
            $list_table->search_box(__('Search Submissions', 'awis-submissions'), 'awis-search');
            $list_table->display();
            ?>
        </form>
    </div>
    <?php
}

/**
 * Render "Published" submenu screen (showing all published pieces)
 */
function awis_render_published_submissions_page(): void {
    if (!current_user_can('awis_review_submissions')) {
        wp_die(esc_html__('Sorry, you are not allowed to access this page.', 'awis-submissions'), 403);
    }

    if (!isset($_GET['status'])) {
        $_GET['status'] = 'Published';
    }

    $list_table = new Awis_List_Table();
    $list_table->prepare_items();
    ?>
    <div class="wrap">
        <h1 class="wp-heading-inline"><?php esc_html_e('Published Student Writing', 'awis-submissions'); ?></h1>
        <hr class="wp-header-end">

        <form id="awis-submissions-filter" method="get">
            <input type="hidden" name="page" value="awis-published-submissions">
            <input type="hidden" name="status" value="<?php echo esc_attr($_GET['status']); ?>">
            <?php
            $list_table->views();
            $list_table->search_box(__('Search Submissions', 'awis-submissions'), 'awis-search');
            $list_table->display();
            ?>
        </form>
    </div>
    <?php
}

/**
 * Render "Unpublished" submenu screen (showing pieces that were published and later unpublished)
 */
function awis_render_unpublished_submissions_page(): void {
    if (!current_user_can('awis_review_submissions')) {
        wp_die(esc_html__('Sorry, you are not allowed to access this page.', 'awis-submissions'), 403);
    }

    if (!isset($_GET['status'])) {
        $_GET['status'] = 'Unpublished';
    }

    $list_table = new Awis_List_Table();
    $list_table->prepare_items();
    ?>
    <div class="wrap">
        <h1 class="wp-heading-inline"><?php esc_html_e('Unpublished Student Writing', 'awis-submissions'); ?></h1>
        <hr class="wp-header-end">
        <p class="description" style="margin-top:6px; margin-bottom:14px; font-size:13px; color:#646970;">
            <?php esc_html_e('Articles that were previously published and later taken down. You can republish them or return them to students for revision.', 'awis-submissions'); ?>
        </p>

        <form id="awis-submissions-filter" method="get">
            <input type="hidden" name="page" value="awis-unpublished-submissions">
            <input type="hidden" name="status" value="<?php echo esc_attr($_GET['status']); ?>">
            <?php
            $list_table->views();
            $list_table->search_box(__('Search Submissions', 'awis-submissions'), 'awis-search');
            $list_table->display();
            ?>
        </form>
    </div>
    <?php
}

/**
 * Render "Edit Requests" top-level screen
 */
function awis_render_edit_requests_page(): void {
    if (!current_user_can('awis_review_submissions')) {
        wp_die(esc_html__('Sorry, you are not allowed to access this page.', 'awis-submissions'), 403);
    }

    $_GET['status'] = 'edit_requests';

    $list_table = new Awis_List_Table();
    $list_table->prepare_items();
    ?>
    <div class="wrap">
        <h1 class="wp-heading-inline"><?php esc_html_e('Student Edit Requests', 'awis-submissions'); ?></h1>
        <hr class="wp-header-end">
        <p class="description" style="margin-top:6px; margin-bottom:14px; font-size:13px; color:#646970;">
            <?php esc_html_e('Submissions where the student requested permission to edit and the coordinator has already approved. Open each piece to approve or decline the edit request.', 'awis-submissions'); ?>
        </p>

        <form id="awis-submissions-filter" method="get">
            <input type="hidden" name="page" value="awis-submissions">
            <input type="hidden" name="status" value="edit_requests">
            <?php
            $list_table->views();
            $list_table->search_box(__('Search Submissions', 'awis-submissions'), 'awis-search');
            $list_table->display();
            ?>
        </form>
    </div>
    <?php
}

/**
 * Render "All submissions" submenu screen
 */
function awis_render_all_submissions_page(): void {
    if (!current_user_can('awis_review_submissions')) {
        wp_die(esc_html__('Sorry, you are not allowed to access this page.', 'awis-submissions'), 403);
    }

    if (!isset($_GET['status'])) {
        $_GET['status'] = 'all';
    }

    $list_table = new Awis_List_Table();
    $list_table->prepare_items();
    ?>
    <div class="wrap">
        <h1 class="wp-heading-inline"><?php esc_html_e('All Student Submissions', 'awis-submissions'); ?></h1>
        <hr class="wp-header-end">

        <form id="awis-submissions-filter" method="get">
            <input type="hidden" name="page" value="awis-all-submissions">
            <input type="hidden" name="status" value="<?php echo esc_attr($_GET['status']); ?>">
            <?php
            $list_table->views();
            $list_table->search_box(__('Search Submissions', 'awis-submissions'), 'awis-search');
            $list_table->display();
            ?>
        </form>
    </div>
    <?php
}

/**
 * Render the import tool page (admin only)
 */
function awis_render_import_page(): void {
    if (!current_user_can('manage_options')) {
        wp_die(esc_html__('Sorry, you are not allowed to access this page.', 'awis-submissions'), 403);
    }

    awis_render_importer_page();
}
