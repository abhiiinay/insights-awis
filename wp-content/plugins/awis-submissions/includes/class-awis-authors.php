<?php
/**
 * AWIS Student Authors Management for WP-Admin
 *
 * Registers the "Authors" top-level menu in wp-admin sidebar (position 30, below Featured),
 * and renders a complete directory of all activated students with their details,
 * total publication numbers, submission statistics, and direct links to their works.
 */

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Get count of all activated student accounts.
 */
function awis_get_activated_authors_count(): int {
    global $wpdb;
    $t_accounts = $wpdb->prefix . 'awis_student_accounts';
    if ($wpdb->get_var("SHOW TABLES LIKE '{$t_accounts}'") === $t_accounts) {
        return (int) $wpdb->get_var("SELECT COUNT(*) FROM {$t_accounts} WHERE active = 1");
    }

    // Fallback: distinct published authors in submissions table
    $t_subs = $wpdb->prefix . 'awis_submissions';
    if ($wpdb->get_var("SHOW TABLES LIKE '{$t_subs}'") === $t_subs) {
        return (int) $wpdb->get_var("SELECT COUNT(DISTINCT student_reg) FROM {$t_subs} WHERE status = 'Published'");
    }

    return 0;
}

/**
 * Register "Authors" top-level menu (position 30, below Featured) and submenu under Student Writing.
 */
add_action('admin_menu', 'awis_register_authors_admin_menu', 25);
function awis_register_authors_admin_menu(): void {
    if (!current_user_can('awis_review_submissions')) {
        return;
    }

    $count = awis_get_activated_authors_count();
    $bubble = '';
    if ($count > 0) {
        $bubble = sprintf(
            ' <span class="awaiting-mod" style="background-color:#2563eb; color:#fff;"><span class="pending-count">%s</span></span>',
            number_format_i18n($count)
        );
    }

    // Top-level menu in WP sidebar (position 30, right after Featured at 29)
    add_menu_page(
        __('Student Authors', 'awis-submissions'),
        __('Authors', 'awis-submissions') . $bubble,
        'awis_review_submissions',
        'awis-student-authors',
        'awis_render_authors_page',
        'dashicons-groups',
        30
    );

    // Also register under Student Writing submenu for easy access
    add_submenu_page(
        'awis-submissions',
        __('Authors', 'awis-submissions'),
        __('Authors', 'awis-submissions'),
        'awis_review_submissions',
        'awis-student-authors',
        'awis_render_authors_page'
    );
}

/**
 * Fetch all activated students with publication statistics and published titles.
 */
function awis_get_activated_students_data(array $args = []): array {
    global $wpdb;

    $search       = trim((string)($args['search'] ?? ''));
    $institution  = trim((string)($args['institution'] ?? ''));
    $sort         = trim((string)($args['sort'] ?? 'publications_desc'));
    $page         = max(1, (int)($args['page'] ?? 1));
    $per_page     = max(5, min(100, (int)($args['per_page'] ?? 25)));

    $t_accounts = $wpdb->prefix . 'awis_student_accounts';
    $t_subs     = $wpdb->prefix . 'awis_submissions';

    $has_accounts_table = ($wpdb->get_var("SHOW TABLES LIKE '{$t_accounts}'") === $t_accounts);
    $has_subs_table     = ($wpdb->get_var("SHOW TABLES LIKE '{$t_subs}'") === $t_subs);

    if (!$has_accounts_table && !$has_subs_table) {
        return [
            'items'       => [],
            'total'       => 0,
            'total_pages' => 0,
            'page'        => 1,
            'stats'       => ['total_active' => 0, 'total_published_pieces' => 0, 'active_published_authors' => 0, 'institutions_count' => 0],
        ];
    }

    // Pre-calculate published pieces and all submissions grouped by student_reg
    $subs_by_reg = [];
    if ($has_subs_table) {
        $subs_rows = $wpdb->get_results("
            SELECT id, public_id, title, category, status, student_reg, student_name, 
                   institution_code, institution_name, class_label, created_at, published_at
            FROM {$t_subs}
            ORDER BY COALESCE(published_at, created_at) DESC
        ");

        if (!empty($subs_rows)) {
            foreach ($subs_rows as $row) {
                $reg_key = strtoupper(trim($row->student_reg));
                if ($reg_key === '') {
                    $reg_key = 'NAME_' . sanitize_title($row->student_name);
                }

                if (!isset($subs_by_reg[$reg_key])) {
                    $subs_by_reg[$reg_key] = [
                        'published_count' => 0,
                        'total_count'     => 0,
                        'published_items' => [],
                        'other_items'     => [],
                    ];
                }

                $subs_by_reg[$reg_key]['total_count']++;
                if (strcasecmp($row->status, 'Published') === 0) {
                    $subs_by_reg[$reg_key]['published_count']++;
                    $subs_by_reg[$reg_key]['published_items'][] = [
                        'id'           => (int)$row->id,
                        'public_id'    => $row->public_id,
                        'title'        => $row->title,
                        'category'     => $row->category,
                        'published_at' => $row->published_at ?: $row->created_at,
                    ];
                } else {
                    $subs_by_reg[$reg_key]['other_items'][] = [
                        'id'         => (int)$row->id,
                        'public_id'  => $row->public_id,
                        'title'      => $row->title,
                        'category'   => $row->category,
                        'status'     => $row->status,
                        'created_at' => $row->created_at,
                    ];
                }
            }
        }
    }

    $authors_list = [];

    // 1. Load from awis_student_accounts where active = 1
    if ($has_accounts_table) {
        $accounts = $wpdb->get_results("SELECT * FROM {$t_accounts} WHERE active = 1");
        if (!empty($accounts)) {
            foreach ($accounts as $acc) {
                $reg_key = strtoupper(trim($acc->register_number));
                $sub_data = $subs_by_reg[$reg_key] ?? [
                    'published_count' => 0,
                    'total_count'     => 0,
                    'published_items' => [],
                    'other_items'     => [],
                ];

                // If not found by reg_key, fallback to match by name
                if ($sub_data['total_count'] === 0 && !empty($acc->display_name)) {
                    $name_key = 'NAME_' . sanitize_title($acc->display_name);
                    if (isset($subs_by_reg[$name_key])) {
                        $sub_data = $subs_by_reg[$name_key];
                    }
                }

                $authors_list[$reg_key] = [
                    'id'                 => (int)$acc->id,
                    'register_number'    => $acc->register_number,
                    'name'               => $acc->display_name ?: 'Student ' . $acc->register_number,
                    'institution_code'   => $acc->institution_code,
                    'institution_name'   => $acc->institution_name ?: 'AWIS Institution',
                    'program'            => $acc->program,
                    'class_label'        => $acc->class_label ?: 'Student',
                    'active'             => (int)$acc->active === 1,
                    'activated_at'       => $acc->activated_at ?: $acc->created_at,
                    'published_count'    => (int)$sub_data['published_count'],
                    'total_submissions'  => (int)$sub_data['total_count'],
                    'published_pieces'   => $sub_data['published_items'],
                    'other_pieces'       => $sub_data['other_items'],
                    'source'             => 'account',
                ];
            }
        }
    }

    // 2. Also ensure any student who has published submissions is listed
    if ($has_subs_table && !empty($subs_rows)) {
        foreach ($subs_rows as $row) {
            $reg_key = strtoupper(trim($row->student_reg));
            if ($reg_key !== '' && !isset($authors_list[$reg_key]) && strcasecmp($row->status, 'Published') === 0) {
                $sub_data = $subs_by_reg[$reg_key] ?? [
                    'published_count' => 1,
                    'total_count'     => 1,
                    'published_items' => [],
                    'other_items'     => [],
                ];

                $authors_list[$reg_key] = [
                    'id'                 => (int)$row->id,
                    'register_number'    => $row->student_reg,
                    'name'               => $row->student_name,
                    'institution_code'   => $row->institution_code,
                    'institution_name'   => $row->institution_name ?: 'AWIS Institution',
                    'program'            => '',
                    'class_label'        => $row->class_label ?: 'Student',
                    'active'             => true,
                    'activated_at'       => $row->published_at ?: $row->created_at,
                    'published_count'    => (int)$sub_data['published_count'],
                    'total_submissions'  => (int)$sub_data['total_count'],
                    'published_pieces'   => $sub_data['published_items'],
                    'other_pieces'       => $sub_data['other_items'],
                    'source'             => 'submission',
                ];
            }
        }
    }

    // Global stats across all active authors before search/filtering
    $total_active_students      = count($authors_list);
    $total_published_pieces     = 0;
    $active_published_authors   = 0;
    $distinct_institutions      = [];

    foreach ($authors_list as $a) {
        $total_published_pieces += $a['published_count'];
        if ($a['published_count'] > 0) {
            $active_published_authors++;
        }
        $inst_label = trim($a['institution_name']);
        if ($inst_label !== '') {
            $distinct_institutions[$inst_label] = true;
        }
    }

    // Apply Filters: Search
    if ($search !== '') {
        $authors_list = array_filter($authors_list, function ($a) use ($search) {
            $haystack = mb_strtolower($a['name'] . ' ' . $a['register_number'] . ' ' . $a['institution_name'] . ' ' . $a['class_label']);
            return (mb_strpos($haystack, mb_strtolower($search)) !== false);
        });
    }

    // Apply Filters: Institution
    if ($institution !== '') {
        $authors_list = array_filter($authors_list, function ($a) use ($institution) {
            return (strcasecmp($a['institution_code'], $institution) === 0 || strcasecmp($a['institution_name'], $institution) === 0);
        });
    }

    // Apply Sorting
    usort($authors_list, function ($a, $b) use ($sort) {
        if ($sort === 'publications_desc') {
            if ($b['published_count'] !== $a['published_count']) {
                return $b['published_count'] <=> $a['published_count'];
            }
            return strcasecmp($a['name'], $b['name']);
        } elseif ($sort === 'publications_asc') {
            if ($a['published_count'] !== $b['published_count']) {
                return $a['published_count'] <=> $b['published_count'];
            }
            return strcasecmp($a['name'], $b['name']);
        } elseif ($sort === 'name_asc') {
            return strcasecmp($a['name'], $b['name']);
        } elseif ($sort === 'name_desc') {
            return strcasecmp($b['name'], $a['name']);
        } elseif ($sort === 'newest') {
            return strcmp((string)$b['activated_at'], (string)$a['activated_at']);
        }
        return $b['published_count'] <=> $a['published_count'];
    });

    $total_filtered = count($authors_list);
    $total_pages    = max(1, (int)ceil($total_filtered / $per_page));
    $offset         = ($page - 1) * $per_page;
    $paged_items    = array_slice($authors_list, $offset, $per_page);

    return [
        'items'         => $paged_items,
        'total'         => $total_filtered,
        'total_pages'   => $total_pages,
        'page'          => $page,
        'stats'         => [
            'total_active'             => $total_active_students,
            'total_published_pieces'   => $total_published_pieces,
            'active_published_authors' => $active_published_authors,
            'institutions_count'       => count($distinct_institutions),
        ],
    ];
}

/**
 * Render the WP-Admin Authors Page.
 */
function awis_render_authors_page(): void {
    if (!current_user_can('awis_review_submissions')) {
        wp_die(esc_html__('Sorry, you are not allowed to access this page.', 'awis-submissions'), 403);
    }

    $search       = isset($_GET['s']) ? sanitize_text_field(wp_unslash($_GET['s'])) : '';
    $institution  = isset($_GET['institution']) ? sanitize_text_field(wp_unslash($_GET['institution'])) : '';
    $sort         = isset($_GET['sort']) ? sanitize_key($_GET['sort']) : 'publications_desc';
    $paged        = isset($_GET['paged']) ? max(1, (int)$_GET['paged']) : 1;

    $data = awis_get_activated_students_data([
        'search'      => $search,
        'institution' => $institution,
        'sort'        => $sort,
        'page'        => $paged,
        'per_page'    => 20,
    ]);

    $authors     = $data['items'];
    $total_count = $data['total'];
    $total_pages = $data['total_pages'];
    $stats       = $data['stats'];

    // Collect distinct institutions for the filter dropdown
    global $wpdb;
    $inst_list = [];
    $t_accounts = $wpdb->prefix . 'awis_student_accounts';
    if ($wpdb->get_var("SHOW TABLES LIKE '{$t_accounts}'") === $t_accounts) {
        $inst_rows = $wpdb->get_results("
            SELECT DISTINCT institution_code, institution_name 
            FROM {$t_accounts} 
            WHERE institution_name != '' 
            ORDER BY institution_name ASC
        ");
        if (!empty($inst_rows)) {
            foreach ($inst_rows as $ir) {
                $inst_list[$ir->institution_code ?: sanitize_title($ir->institution_name)] = $ir->institution_name;
            }
        }
    }

    $base_url = admin_url('admin.php?page=awis-student-authors');
    ?>
    <div class="wrap awis-authors-wrap">
        <h1 class="wp-heading-inline">
            <span class="dashicons dashicons-groups" style="color:#2563eb; font-size:28px; width:28px; height:28px; vertical-align:middle; margin-right:6px;"></span>
            <?php esc_html_e('Student Authors & Publications', 'awis-submissions'); ?>
        </h1>
        <hr class="wp-header-end">

        <p class="description" style="font-size:13.5px; color:#50575e; margin:6px 0 18px;">
            <?php esc_html_e('Directory of all activated student writers. View registration credentials, institution, class, and the exact count of published writings for each author.', 'awis-submissions'); ?>
        </p>

        <!-- 1. Stats Counter Cards -->
        <div class="awis-stat-cards">
            <div class="awis-stat-card">
                <div class="awis-stat-icon" style="background:#eff6ff; color:#2563eb;">
                    <span class="dashicons dashicons-id"></span>
                </div>
                <div class="awis-stat-content">
                    <div class="awis-stat-num"><?php echo number_format_i18n($stats['total_active']); ?></div>
                    <div class="awis-stat-label"><?php esc_html_e('Activated Students', 'awis-submissions'); ?></div>
                </div>
            </div>

            <div class="awis-stat-card">
                <div class="awis-stat-icon" style="background:#ecfdf5; color:#059669;">
                    <span class="dashicons dashicons-yes-alt"></span>
                </div>
                <div class="awis-stat-content">
                    <div class="awis-stat-num"><?php echo number_format_i18n($stats['total_published_pieces']); ?></div>
                    <div class="awis-stat-label"><?php esc_html_e('Published Writings', 'awis-submissions'); ?></div>
                </div>
            </div>

            <div class="awis-stat-card">
                <div class="awis-stat-icon" style="background:#fef3c7; color:#d97706;">
                    <span class="dashicons dashicons-star-filled"></span>
                </div>
                <div class="awis-stat-content">
                    <div class="awis-stat-num"><?php echo number_format_i18n($stats['active_published_authors']); ?></div>
                    <div class="awis-stat-label"><?php esc_html_e('Students with Publications', 'awis-submissions'); ?></div>
                </div>
            </div>

            <div class="awis-stat-card">
                <div class="awis-stat-icon" style="background:#f5f3ff; color:#7c3aed;">
                    <span class="dashicons dashicons-building"></span>
                </div>
                <div class="awis-stat-content">
                    <div class="awis-stat-num"><?php echo number_format_i18n($stats['institutions_count']); ?></div>
                    <div class="awis-stat-label"><?php esc_html_e('Institutions Active', 'awis-submissions'); ?></div>
                </div>
            </div>
        </div>

        <!-- 2. Search & Filter Bar -->
        <div class="awis-author-filters tablenav top" style="margin-bottom:16px;">
            <form method="get" action="<?php echo esc_url(admin_url('admin.php')); ?>" style="display:flex; flex-wrap:wrap; align-items:center; gap:10px; width:100%;">
                <input type="hidden" name="page" value="awis-student-authors">

                <!-- Search Input -->
                <div class="awis-filter-item">
                    <label for="awis-author-search" class="screen-reader-text"><?php esc_html_e('Search Students', 'awis-submissions'); ?></label>
                    <input type="search" id="awis-author-search" name="s" value="<?php echo esc_attr($search); ?>" placeholder="<?php esc_attr_e('Search by name or reg number...', 'awis-submissions'); ?>" style="min-width:240px; height:34px; padding:0 10px;">
                </div>

                <!-- Institution Filter -->
                <div class="awis-filter-item">
                    <select name="institution" id="filter-institution" style="height:34px; max-width:260px;">
                        <option value=""><?php esc_html_e('All Institutions', 'awis-submissions'); ?></option>
                        <?php foreach ($inst_list as $code => $name): ?>
                            <option value="<?php echo esc_attr($code); ?>" <?php selected($institution, $code); ?>>
                                <?php echo esc_html($name); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <!-- Sort Filter -->
                <div class="awis-filter-item">
                    <select name="sort" id="filter-sort" style="height:34px;">
                        <option value="publications_desc" <?php selected($sort, 'publications_desc'); ?>><?php esc_html_e('Most Publications First', 'awis-submissions'); ?></option>
                        <option value="publications_asc" <?php selected($sort, 'publications_asc'); ?>><?php esc_html_e('Fewest Publications First', 'awis-submissions'); ?></option>
                        <option value="name_asc" <?php selected($sort, 'name_asc'); ?>><?php esc_html_e('Name (A – Z)', 'awis-submissions'); ?></option>
                        <option value="name_desc" <?php selected($sort, 'name_desc'); ?>><?php esc_html_e('Name (Z – A)', 'awis-submissions'); ?></option>
                        <option value="newest" <?php selected($sort, 'newest'); ?>><?php esc_html_e('Recently Activated', 'awis-submissions'); ?></option>
                    </select>
                </div>

                <button type="submit" class="button button-primary awis-filter-btn">
                    <span class="dashicons dashicons-filter" aria-hidden="true"></span>
                    <span class="awis-btn-text"><?php esc_html_e('Filter', 'awis-submissions'); ?></span>
                </button>

                <?php if ($search !== '' || $institution !== '' || $sort !== 'publications_desc'): ?>
                    <a href="<?php echo esc_url($base_url); ?>" class="button awis-reset-btn">
                        <?php esc_html_e('Reset', 'awis-submissions'); ?>
                    </a>
                <?php endif; ?>

                <div class="tablenav-pages" style="margin-left:auto;">
                    <span class="displaying-num">
                        <?php printf(esc_html(_n('%s author', '%s authors', $total_count, 'awis-submissions')), number_format_i18n($total_count)); ?>
                    </span>
                    <?php if ($total_pages > 1): ?>
                        <span class="pagination-links">
                            <?php if ($paged > 1): ?>
                                <a class="prev-page button" href="<?php echo esc_url(add_query_arg(['paged' => $paged - 1, 's' => $search, 'institution' => $institution, 'sort' => $sort], $base_url)); ?>">‹</a>
                            <?php endif; ?>
                            <span class="paging-input">
                                <span class="current-page"><?php echo (int)$paged; ?></span> <?php esc_html_e('of', 'awis-submissions'); ?> <span class="total-pages"><?php echo (int)$total_pages; ?></span>
                            </span>
                            <?php if ($paged < $total_pages): ?>
                                <a class="next-page button" href="<?php echo esc_url(add_query_arg(['paged' => $paged + 1, 's' => $search, 'institution' => $institution, 'sort' => $sort], $base_url)); ?>">›</a>
                            <?php endif; ?>
                        </span>
                    <?php endif; ?>
                </div>
            </form>
        </div>

        <!-- 3. Authors Table -->
        <div class="awis-author-table-container">
            <table class="wp-list-table widefat fixed striped table-view-list awis-authors-list-table">
                <thead>
                    <tr>
                        <th scope="col" class="manage-column column-primary" style="width:28%;"><?php esc_html_e('Student Author', 'awis-submissions'); ?></th>
                        <th scope="col" class="manage-column" style="width:14%;"><?php esc_html_e('Register Number', 'awis-submissions'); ?></th>
                        <th scope="col" class="manage-column" style="width:20%;"><?php esc_html_e('Institution', 'awis-submissions'); ?></th>
                        <th scope="col" class="manage-column" style="width:14%;"><?php esc_html_e('Class / Grade', 'awis-submissions'); ?></th>
                        <th scope="col" class="manage-column" style="width:10%;"><?php esc_html_e('Status', 'awis-submissions'); ?></th>
                        <th scope="col" class="manage-column" style="width:14%; text-align:center;"><?php esc_html_e('Publications', 'awis-submissions'); ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($authors)): ?>
                        <tr class="no-items">
                            <td class="colspanchange" colspan="6" style="padding:28px 16px; text-align:center; color:#64748b;">
                                <span class="dashicons dashicons-info" style="font-size:24px; width:24px; height:24px; vertical-align:middle; margin-bottom:4px; display:inline-block;"></span>
                                <p style="margin:6px 0; font-size:14px; font-weight:500;"><?php esc_html_e('No activated student authors found.', 'awis-submissions'); ?></p>
                                <?php if ($search !== '' || $institution !== ''): ?>
                                    <a href="<?php echo esc_url($base_url); ?>" class="button button-secondary"><?php esc_html_e('Clear search filters', 'awis-submissions'); ?></a>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php
                        foreach ($authors as $idx => $author):
                            $pubs_cnt = (int)$author['published_count'];
                            $name = $author['name'];
                            $reg  = $author['register_number'];

                            // URL to frontend author page
                            $public_author_url = function_exists('awis_author_url') 
                                ? awis_author_url($name, $reg) 
                                : home_url('/author/' . sanitize_title($name));

                            // URL to published submissions in wp-admin
                            $admin_pubs_url = admin_url('admin.php?page=awis-published-submissions&s=' . urlencode($reg ?: $name));

                            // Unique row ID for expandable drawer
                            $row_id = 'author-row-' . md5($reg . '_' . $idx);
                        ?>
                        <tr class="awis-author-main-row" id="row-<?php echo esc_attr($row_id); ?>">
                            <!-- Column 1: Student Author Name & Quick Links -->
                            <td class="column-primary" data-colname="<?php esc_attr_e('Student Author', 'awis-submissions'); ?>">
                                <strong class="awis-author-name" style="font-size:14px; color:#0f172a; display:block; margin-bottom:4px;">
                                    <?php echo esc_html($name); ?>
                                </strong>

                                <div class="row-actions">
                                    <span class="view-pubs">
                                        <a href="<?php echo esc_url($admin_pubs_url); ?>" title="<?php esc_attr_e('View published submissions in wp-admin', 'awis-submissions'); ?>">
                                            <?php esc_html_e('View Publications', 'awis-submissions'); ?>
                                        </a> | 
                                    </span>
                                    <span class="view-profile">
                                        <a href="<?php echo esc_url($public_author_url); ?>" target="_blank" rel="noopener noreferrer" title="<?php esc_attr_e('Open author profile on website', 'awis-submissions'); ?>">
                                            <?php esc_html_e('Public Profile ↗', 'awis-submissions'); ?>
                                        </a>
                                    </span>
                                    <?php if ($pubs_cnt > 0): ?>
                                        | <span class="toggle-detail">
                                            <a href="#" class="awis-toggle-pieces-btn" data-target="<?php echo esc_attr($row_id); ?>">
                                                <?php esc_html_e('Show Titles', 'awis-submissions'); ?> (<?php echo (int)$pubs_cnt; ?>)
                                            </a>
                                        </span>
                                    <?php endif; ?>
                                </div>
                                <button type="button" class="toggle-row"><span class="screen-reader-text"><?php esc_html_e('Show more details', 'awis-submissions'); ?></span></button>
                            </td>

                            <!-- Column 2: Register Number -->
                            <td data-colname="<?php esc_attr_e('Register Number', 'awis-submissions'); ?>">
                                <code class="awis-reg-badge" style="background:#f1f5f9; color:#0f172a; padding:3px 8px; border-radius:4px; font-weight:600; font-size:12.5px; border:1px solid #e2e8f0;">
                                    <?php echo esc_html($reg); ?>
                                </code>
                            </td>

                            <!-- Column 3: Institution -->
                            <td data-colname="<?php esc_attr_e('Institution', 'awis-submissions'); ?>">
                                <span class="awis-inst-text" style="font-weight:500; color:#334155;">
                                    <?php echo esc_html($author['institution_name']); ?>
                                </span>
                                <?php if (!empty($author['institution_code'])): ?>
                                    <div style="font-size:11.5px; color:#64748b; margin-top:2px;">
                                        <code><?php echo esc_html($author['institution_code']); ?></code>
                                    </div>
                                <?php endif; ?>
                            </td>

                            <!-- Column 4: Class / Grade -->
                            <td data-colname="<?php esc_attr_e('Class / Grade', 'awis-submissions'); ?>">
                                <span style="color:#475569; font-size:13px;">
                                    <?php echo esc_html($author['class_label']); ?>
                                </span>
                                <?php if (!empty($author['program'])): ?>
                                    <div style="font-size:11.5px; color:#64748b; margin-top:2px;">
                                        <?php echo esc_html($author['program']); ?>
                                    </div>
                                <?php endif; ?>
                            </td>

                            <!-- Column 5: Status -->
                            <td data-colname="<?php esc_attr_e('Status', 'awis-submissions'); ?>">
                                <?php if ($author['active']): ?>
                                    <span class="awis-status-pill awis-status-active">
                                        <span class="awis-dot"></span>
                                        <?php esc_html_e('Activated', 'awis-submissions'); ?>
                                    </span>
                                <?php else: ?>
                                    <span class="awis-status-pill awis-status-inactive">
                                        <?php esc_html_e('Inactive', 'awis-submissions'); ?>
                                    </span>
                                <?php endif; ?>
                            </td>

                            <!-- Column 6: Publication Number -->
                            <td data-colname="<?php esc_attr_e('Publications', 'awis-submissions'); ?>" style="text-align:center;">
                                <?php if ($pubs_cnt > 0): ?>
                                    <a href="<?php echo esc_url($admin_pubs_url); ?>" class="awis-pub-badge awis-pub-badge-has" title="<?php printf(esc_attr__('Click to view %d published writings in admin', 'awis-submissions'), $pubs_cnt); ?>">
                                        <span class="dashicons dashicons-yes-alt" style="font-size:15px; width:15px; height:15px; vertical-align:middle; margin-right:3px;"></span>
                                        <strong><?php echo (int)$pubs_cnt; ?></strong>
                                        <span style="font-weight:normal; margin-left:2px;"><?php echo _n('Publication', 'Publications', $pubs_cnt, 'awis-submissions'); ?></span>
                                    </a>
                                <?php else: ?>
                                    <span class="awis-pub-badge awis-pub-badge-zero" title="<?php esc_attr_e('No published writings yet', 'awis-submissions'); ?>">
                                        0 <?php esc_html_e('Publications', 'awis-submissions'); ?>
                                    </span>
                                <?php endif; ?>

                                <?php if ($author['total_submissions'] > $pubs_cnt): ?>
                                    <div style="font-size:11px; color:#64748b; margin-top:4px;">
                                        (<?php printf(esc_html__('%d total submitted', 'awis-submissions'), $author['total_submissions']); ?>)
                                    </div>
                                <?php endif; ?>
                            </td>
                        </tr>

                        <!-- Expandable Row: Published Pieces List -->
                        <?php if ($pubs_cnt > 0): ?>
                        <tr class="awis-pieces-drawer-row" id="drawer-<?php echo esc_attr($row_id); ?>" style="display:none; background:#f8fafc;">
                            <td colspan="6" style="padding:14px 20px; border-top:1px dashed #cbd5e1; border-bottom:1px solid #e2e8f0;">
                                <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:10px;">
                                    <h4 style="margin:0; font-size:13px; font-weight:700; color:#1e293b; display:flex; align-items:center; gap:6px;">
                                        <span class="dashicons dashicons-media-text" style="color:#2563eb; font-size:16px;"></span>
                                        <?php printf(esc_html__('Published Writings by %s (%d):', 'awis-submissions'), esc_html($name), $pubs_cnt); ?>
                                    </h4>
                                    <a href="<?php echo esc_url($admin_pubs_url); ?>" class="button button-small" style="font-size:11.5px;">
                                        <?php esc_html_e('Manage in Published Writings →', 'awis-submissions'); ?>
                                    </a>
                                </div>

                                <div class="awis-pieces-grid">
                                    <?php foreach ($author['published_pieces'] as $piece): 
                                        $detail_url = admin_url('admin.php?page=awis-submission&id=' . urlencode($piece['public_id']));
                                        $cat_name   = $piece['category'] ?: 'General';
                                    ?>
                                        <div class="awis-piece-chip">
                                            <span class="awis-piece-cat"><?php echo esc_html($cat_name); ?></span>
                                            <a href="<?php echo esc_url($detail_url); ?>" class="awis-piece-title" title="<?php esc_attr_e('View submission details', 'awis-submissions'); ?>">
                                                <?php echo esc_html($piece['title']); ?>
                                            </a>
                                            <span class="awis-piece-date">
                                                <?php echo esc_html(date_i18n(get_option('date_format'), strtotime($piece['published_at']))); ?>
                                            </span>
                                        </div>
                                    <?php endforeach; ?>
                                </div>
                            </td>
                        </tr>
                        <?php endif; ?>

                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>

        <!-- Pagination at bottom -->
        <?php if ($total_pages > 1): ?>
            <div class="tablenav bottom" style="margin-top:14px;">
                <div class="tablenav-pages">
                    <span class="displaying-num">
                        <?php printf(esc_html(_n('%s author', '%s authors', $total_count, 'awis-submissions')), number_format_i18n($total_count)); ?>
                    </span>
                    <span class="pagination-links">
                        <?php if ($paged > 1): ?>
                            <a class="first-page button" href="<?php echo esc_url(add_query_arg(['paged' => 1, 's' => $search, 'institution' => $institution, 'sort' => $sort], $base_url)); ?>">«</a>
                            <a class="prev-page button" href="<?php echo esc_url(add_query_arg(['paged' => $paged - 1, 's' => $search, 'institution' => $institution, 'sort' => $sort], $base_url)); ?>">‹</a>
                        <?php endif; ?>
                        <span class="paging-input">
                            <span class="current-page"><?php echo (int)$paged; ?></span> <?php esc_html_e('of', 'awis-submissions'); ?> <span class="total-pages"><?php echo (int)$total_pages; ?></span>
                        </span>
                        <?php if ($paged < $total_pages): ?>
                            <a class="next-page button" href="<?php echo esc_url(add_query_arg(['paged' => $paged + 1, 's' => $search, 'institution' => $institution, 'sort' => $sort], $base_url)); ?>">›</a>
                            <a class="last-page button" href="<?php echo esc_url(add_query_arg(['paged' => $total_pages, 's' => $search, 'institution' => $institution, 'sort' => $sort], $base_url)); ?>">»</a>
                        <?php endif; ?>
                    </span>
                </div>
            </div>
        <?php endif; ?>
    </div>

    <style>
    /* ═══════════════════════════════════════════════════════════════
       AWIS STUDENT AUTHORS WP-ADMIN STYLES
       ═══════════════════════════════════════════════════════════════ */
    .awis-authors-wrap {
        max-width: 1300px;
        margin-top: 14px;
    }

    /* Stat Cards */
    .awis-stat-cards {
        display: grid;
        grid-template-columns: repeat(auto-fit, minmax(210px, 1fr));
        gap: 16px;
        margin-bottom: 22px;
    }
    .awis-stat-card {
        background: #fff;
        border: 1px solid #e2e8f0;
        border-radius: 8px;
        padding: 16px 20px;
        display: flex;
        align-items: center;
        gap: 16px;
        box-shadow: 0 1px 3px rgba(0,0,0,0.04);
        transition: transform 0.15s ease, box-shadow 0.15s ease;
    }
    .awis-stat-card:hover {
        transform: translateY(-1px);
        box-shadow: 0 4px 6px -1px rgba(0,0,0,0.08);
    }
    .awis-stat-icon {
        width: 46px;
        height: 46px;
        border-radius: 10px;
        display: flex;
        align-items: center;
        justify-content: center;
        flex-shrink: 0;
    }
    .awis-stat-icon .dashicons {
        font-size: 24px;
        width: 24px;
        height: 24px;
    }
    .awis-stat-num {
        font-size: 24px;
        font-weight: 700;
        color: #0f172a;
        line-height: 1.1;
    }
    .awis-stat-label {
        font-size: 12.5px;
        color: #64748b;
        margin-top: 3px;
        font-weight: 500;
    }

    /* Table & Row Styling */
    .awis-author-table-container {
        background: #fff;
        border: 1px solid #c3c4c7;
        border-radius: 6px;
        box-shadow: 0 1px 2px rgba(0,0,0,0.03);
        overflow: hidden;
    }
    .awis-authors-list-table {
        border: none !important;
        margin: 0 !important;
    }
    .awis-authors-list-table th {
        font-weight: 600;
        color: #1e293b;
        font-size: 13px;
        padding: 12px 14px;
        background: #f8fafc;
        border-bottom: 1px solid #cbd5e1;
    }
    .awis-authors-list-table td {
        padding: 12px 14px;
        vertical-align: middle;
        font-size: 13px;
    }
    /* Filter & Reset Buttons Alignment */
    .awis-filter-btn {
        display: inline-flex !important;
        align-items: center !important;
        justify-content: center !important;
        gap: 6px !important;
        height: 34px !important;
        line-height: 1 !important;
        padding: 0 14px !important;
        vertical-align: middle !important;
        box-sizing: border-box !important;
        font-size: 13px !important;
        font-weight: 500 !important;
    }
    .awis-filter-btn .dashicons {
        display: inline-flex !important;
        align-items: center !important;
        justify-content: center !important;
        width: 16px !important;
        height: 16px !important;
        font-size: 16px !important;
        line-height: 1 !important;
        vertical-align: middle !important;
        margin: 0 !important;
        padding: 0 !important;
        position: relative !important;
        top: -1px !important;
    }
    .awis-filter-btn .dashicons::before {
        font-size: 16px !important;
        line-height: 16px !important;
        width: 16px !important;
        height: 16px !important;
        display: block !important;
        text-align: center !important;
        margin: 0 !important;
        padding: 0 !important;
    }
    .awis-filter-btn .awis-btn-text {
        line-height: 1 !important;
        display: inline-block !important;
        vertical-align: middle !important;
    }
    .awis-reset-btn {
        display: inline-flex !important;
        align-items: center !important;
        justify-content: center !important;
        height: 34px !important;
        line-height: 1 !important;
        padding: 0 12px !important;
        vertical-align: middle !important;
        box-sizing: border-box !important;
    }

    /* Status Pill */
    .awis-status-pill {
        display: inline-flex;
        align-items: center;
        gap: 6px;
        font-size: 12px;
        font-weight: 600;
        padding: 3px 9px;
        border-radius: 12px;
    }
    .awis-status-active {
        background: #ecfdf5;
        color: #065f46;
        border: 1px solid #a7f3d0;
    }
    .awis-status-inactive {
        background: #f1f5f9;
        color: #64748b;
        border: 1px solid #cbd5e1;
    }
    .awis-dot {
        width: 6px;
        height: 6px;
        border-radius: 50%;
        background: #10b981;
        display: inline-block;
    }

    /* Publication Badges */
    .awis-pub-badge {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        padding: 5px 12px;
        border-radius: 20px;
        font-size: 12.5px;
        text-decoration: none;
        transition: all 0.15s ease;
    }
    .awis-pub-badge-has {
        background: #eff6ff;
        color: #1d4ed8;
        border: 1px solid #bfdbfe;
        font-weight: 600;
    }
    .awis-pub-badge-has:hover {
        background: #2563eb;
        color: #fff;
        border-color: #2563eb;
        text-decoration: none;
        transform: translateY(-1px);
        box-shadow: 0 2px 5px rgba(37,99,235,0.25);
    }
    .awis-pub-badge-zero {
        background: #f8fafc;
        color: #94a3b8;
        border: 1px solid #e2e8f0;
        font-weight: 500;
    }

    /* Expandable Piece Chips */
    .awis-pieces-grid {
        display: grid;
        grid-template-columns: repeat(auto-fill, minmax(280px, 1fr));
        gap: 10px;
        margin-top: 6px;
    }
    .awis-piece-chip {
        background: #fff;
        border: 1px solid #e2e8f0;
        border-radius: 6px;
        padding: 8px 12px;
        display: flex;
        align-items: center;
        gap: 10px;
        font-size: 12.5px;
    }
    .awis-piece-cat {
        background: #f1f5f9;
        color: #475569;
        font-size: 11px;
        font-weight: 600;
        text-transform: uppercase;
        padding: 2px 6px;
        border-radius: 4px;
        letter-spacing: 0.3px;
        white-space: nowrap;
    }
    .awis-piece-title {
        color: #0f172a;
        font-weight: 600;
        text-decoration: none;
        flex: 1;
        overflow: hidden;
        text-overflow: ellipsis;
        white-space: nowrap;
    }
    .awis-piece-title:hover {
        color: #2563eb;
        text-decoration: underline;
    }
    .awis-piece-date {
        font-size: 11px;
        color: #94a3b8;
        white-space: nowrap;
    }
    </style>

    <script>
    document.addEventListener('DOMContentLoaded', function () {
        var toggleBtns = document.querySelectorAll('.awis-toggle-pieces-btn');
        toggleBtns.forEach(function (btn) {
            btn.addEventListener('click', function (e) {
                e.preventDefault();
                var targetId = this.getAttribute('data-target');
                var drawer = document.getElementById('drawer-' + targetId);
                if (!drawer) return;

                if (drawer.style.display === 'none' || drawer.style.display === '') {
                    drawer.style.display = 'table-row';
                    this.textContent = this.textContent.replace('Show Titles', 'Hide Titles');
                } else {
                    drawer.style.display = 'none';
                    this.textContent = this.textContent.replace('Hide Titles', 'Show Titles');
                }
            });
        });
    });
    </script>
    <?php
}
