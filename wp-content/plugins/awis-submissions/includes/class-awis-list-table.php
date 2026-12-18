<?php
if (!defined('ABSPATH')) {
    exit;
}

if (!class_exists('WP_List_Table')) {
    require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

class Awis_List_Table extends WP_List_Table {

    public function __construct() {
        parent::__construct([
            'singular' => 'submission',
            'plural'   => 'submissions',
            'ajax'     => false,
        ]);
    }

    public function get_columns(): array {
        return [
            'title'        => __('Title', 'awis-submissions'),
            'student'      => __('Student', 'awis-submissions'),
            'class_label'  => __('Class', 'awis-submissions'),
            'institution'  => __('Institution', 'awis-submissions'),
            'category'     => __('Category', 'awis-submissions'),
            'submitted_by' => __('Sent by', 'awis-submissions'),
            'status'       => __('Status', 'awis-submissions'),
            'date'         => __('Date', 'awis-submissions'),
        ];
    }

    public function get_sortable_columns(): array {
        return [
            'title' => ['title', false],
            'date'  => ['created_at', true],
        ];
    }

    /**
     * Views above the table (subsubsub links with counts)
     */
    protected function get_views(): array {
        global $wpdb;

        if (function_exists('awis_sync_submissions_from_file')) {
            awis_sync_submissions_from_file(false);
        }

        // Query status counts
        $counts_raw = $wpdb->get_results("SELECT status, COUNT(*) as cnt FROM {$wpdb->prefix}awis_submissions GROUP BY status");
        $counts = [
            'all'                     => 0,
            'Pending Review'          => 0,
            'Returned by Admin'       => 0,
            'Needs Revision'          => 0,
            'Pending Admin Approval' => 0,
            'Published'               => 0,
            'Unpublished'             => 0,
        ];

        foreach ($counts_raw as $row) {
            if (isset($counts[$row->status])) {
                $counts[$row->status] = (int) $row->cnt;
            }
            $counts['all'] += (int) $row->cnt;
        }

        // Determine current view
        $current_status = isset($_GET['status']) ? sanitize_text_field(wp_unslash($_GET['status'])) : 'Pending Admin Approval';

        $page_slug = isset($_GET['page']) ? sanitize_key($_GET['page']) : 'awis-submissions';
        $base_url  = admin_url('admin.php?page=' . $page_slug);

        if ($page_slug === 'awis-unpublished-submissions') {
            $view_definitions = [
                'Unpublished' => __('Unpublished', 'awis-submissions'),
                'Published'   => __('Published', 'awis-submissions'),
                'all'         => __('All', 'awis-submissions'),
            ];
            $counts['all'] = ($counts['Published'] ?? 0) + ($counts['Unpublished'] ?? 0);
        } elseif ($page_slug === 'awis-published-submissions') {
            $view_definitions = [
                'Published'   => __('Published', 'awis-submissions'),
                'Unpublished' => __('Unpublished', 'awis-submissions'),
                'all'         => __('All', 'awis-submissions'),
            ];
            $counts['all'] = ($counts['Published'] ?? 0) + ($counts['Unpublished'] ?? 0);
        } else {
            $view_definitions = [
                'all'                     => __('All', 'awis-submissions'),
                'Pending Admin Approval' => __('Awaiting approval', 'awis-submissions'),
                'Returned by Admin'       => __('Returned to coordinator', 'awis-submissions'),
                'Pending Review'          => __('Waiting for coordinator', 'awis-submissions'),
                'Needs Revision'          => __('Returned to student', 'awis-submissions'),
                'Published'               => __('Published', 'awis-submissions'),
                'Unpublished'             => __('Unpublished', 'awis-submissions'),
                'edit_requests'           => __('Edit requests', 'awis-submissions'),
            ];
            $all_er = get_option('awis_edit_requests', []);
            $er_admin_count = 0;
            if (is_array($all_er)) {
                foreach ($all_er as $er_item) {
                    if (is_array($er_item) && ($er_item['state'] ?? '') === 'pending_admin') {
                        $er_admin_count++;
                    }
                }
            }
            $counts['edit_requests'] = $er_admin_count;
        }

        $views = [];
        foreach ($view_definitions as $status_key => $status_label) {
            $is_current = ($current_status === $status_key);
            $url = add_query_arg('status', $status_key, $base_url);
            $count = $counts[$status_key] ?? 0;

            $class_attr = $is_current ? ' class="current" aria-current="page"' : '';
            $views[$status_key] = sprintf(
                '<a href="%s"%s>%s <span class="count">(%d)</span></a>',
                esc_url($url),
                $class_attr,
                esc_html($status_label),
                $count
            );
        }

        return $views;
    }

    /**
     * Extra filters: Institution dropdown and Category dropdown
     */
    protected function extra_tablenav($which): void {
        if ($which !== 'top') {
            return;
        }

        global $wpdb;

        // Query institutions and count of 'Pending Admin Approval'
        $institutions = $wpdb->get_results("
            SELECT institution_name, institution_code,
                   SUM(CASE WHEN status = 'Pending Admin Approval' THEN 1 ELSE 0 END) as waiting_count
            FROM {$wpdb->prefix}awis_submissions
            WHERE institution_name != ''
            GROUP BY institution_name, institution_code
            ORDER BY institution_name ASC
        ");

        // Query distinct categories
        $categories = $wpdb->get_col("
            SELECT DISTINCT category
            FROM {$wpdb->prefix}awis_submissions
            WHERE category != ''
            ORDER BY category ASC
        ");

        $selected_inst = isset($_GET['awis_institution']) ? sanitize_text_field(wp_unslash($_GET['awis_institution'])) : '';
        $selected_cat  = isset($_GET['awis_category']) ? sanitize_text_field(wp_unslash($_GET['awis_category'])) : '';
        ?>
        <div class="alignleft actions">
            <!-- Institution Dropdown -->
            <select name="awis_institution" id="filter-by-institution">
                <option value=""><?php esc_html_e('All institutions', 'awis-submissions'); ?></option>
                <?php foreach ($institutions as $inst): ?>
                    <option value="<?php echo esc_attr($inst->institution_code); ?>" <?php selected($selected_inst, $inst->institution_code); ?>>
                        <?php echo esc_html($inst->institution_name . ' (' . (int) $inst->waiting_count . ')'); ?>
                    </option>
                <?php endforeach; ?>
            </select>

            <!-- Category Dropdown -->
            <select name="awis_category" id="filter-by-category">
                <option value=""><?php esc_html_e('All categories', 'awis-submissions'); ?></option>
                <?php foreach ($categories as $cat): ?>
                    <option value="<?php echo esc_attr($cat); ?>" <?php selected($selected_cat, $cat); ?>>
                        <?php echo esc_html($cat); ?>
                    </option>
                <?php endforeach; ?>
            </select>

            <?php
            submit_button(__('Filter', 'awis-submissions'), '', 'filter_action', false, ['id' => 'post-query-submit']);
            ?>
        </div>
        <?php
    }

    /**
     * Prepare data items for display with filtering, searching, sorting, and pagination.
     */
    public function prepare_items(): void {
        global $wpdb;

        if (function_exists('awis_sync_submissions_from_file')) {
            awis_sync_submissions_from_file(false);
        }

        $table = $wpdb->prefix . 'awis_submissions';
        $per_page = 20;

        $columns  = $this->get_columns();
        $hidden   = [];
        $sortable = $this->get_sortable_columns();
        $this->_column_headers = [$columns, $hidden, $sortable];

        // 1. Where conditions
        $where_clauses = ['1=1'];
        $params = [];

        $page_slug = isset($_GET['page']) ? sanitize_key($_GET['page']) : 'awis-submissions';

        // Status filter: defaults based on page context if not set
        if (isset($_GET['status'])) {
            $current_status = sanitize_text_field(wp_unslash($_GET['status']));
        } elseif ($page_slug === 'awis-published-submissions') {
            $current_status = 'Published';
        } elseif ($page_slug === 'awis-unpublished-submissions') {
            $current_status = 'Unpublished';
        } else {
            $current_status = 'Pending Admin Approval';
        }

        if ($current_status === 'all') {
            if ($page_slug === 'awis-published-submissions' || $page_slug === 'awis-unpublished-submissions') {
                $where_clauses[] = "(status = 'Published' OR status = 'Unpublished')";
            }
        } elseif ($current_status === 'edit_requests') {
            $all_er = get_option('awis_edit_requests', []);
            $er_ids = [];
            if (is_array($all_er)) {
                foreach ($all_er as $pid => $er_item) {
                    if (is_array($er_item) && ($er_item['state'] ?? '') === 'pending_admin') {
                        $er_ids[] = (string) $pid;
                    }
                }
            }
            if (!empty($er_ids)) {
                $placeholders = implode(', ', array_fill(0, count($er_ids), '%s'));
                $where_clauses[] = "public_id IN ({$placeholders})";
                foreach ($er_ids as $pid) {
                    $params[] = $pid;
                }
            } else {
                $where_clauses[] = '1=0';
            }
        } else {
            $where_clauses[] = 'status = %s';
            $params[] = $current_status;
        }

        // Institution filter
        if (!empty($_GET['awis_institution'])) {
            $where_clauses[] = 'institution_code = %s';
            $params[] = sanitize_text_field(wp_unslash($_GET['awis_institution']));
        }

        // Category filter
        if (!empty($_GET['awis_category'])) {
            $where_clauses[] = 'category = %s';
            $params[] = sanitize_text_field(wp_unslash($_GET['awis_category']));
        }

        // Search filter (searches title and student_name)
        if (!empty($_REQUEST['s'])) {
            $search_like = '%' . $wpdb->esc_like(sanitize_text_field(wp_unslash($_REQUEST['s']))) . '%';
            $where_clauses[] = '(title LIKE %s OR student_name LIKE %s OR student_reg LIKE %s)';
            $params[] = $search_like;
            $params[] = $search_like;
            $params[] = $search_like;
        }

        $where_sql = implode(' AND ', $where_clauses);

        // 2. Count total items
        if (!empty($params)) {
            $count_query = $wpdb->prepare("SELECT COUNT(*) FROM {$table} WHERE {$where_sql}", $params);
        } else {
            $count_query = "SELECT COUNT(*) FROM {$table} WHERE {$where_sql}";
        }
        $total_items = (int) $wpdb->get_var($count_query);

        // 3. Sorting
        $orderby = 'created_at';
        if (!empty($_GET['orderby']) && in_array($_GET['orderby'], ['title', 'created_at'], true)) {
            $orderby = sanitize_text_field($_GET['orderby']);
        }

        $order = 'DESC';
        if (!empty($_GET['order']) && strtoupper($_GET['order']) === 'ASC') {
            $order = 'ASC';
        }

        // 4. Pagination
        $current_page = $this->get_pagenum();
        $offset = ($current_page - 1) * $per_page;

        // 5. Query items
        $params_query = $params;
        $params_query[] = $per_page;
        $params_query[] = $offset;

        $items_sql = "SELECT * FROM {$table} WHERE {$where_sql} ORDER BY {$orderby} {$order} LIMIT %d OFFSET %d";
        $this->items = $wpdb->get_results($wpdb->prepare($items_sql, $params_query));

        $this->set_pagination_args([
            'total_items' => $total_items,
            'per_page'    => $per_page,
            'total_pages' => ceil($total_items / $per_page),
        ]);
    }

    /**
     * Column rendering methods
     */
    public function column_title($item): string {
        $detail_url = admin_url('admin.php?page=awis-submission&id=' . urlencode($item->public_id));
        $title = !empty($item->title) ? esc_html($item->title) : __('(no title)', 'awis-submissions');
        $all_er = get_option('awis_edit_requests', []);
        $has_edit_req = (is_array($all_er) && !empty($all_er[$item->public_id]['state']) && $all_er[$item->public_id]['state'] === 'pending_admin');
        $er_badge = $has_edit_req ? ' <span style="display:inline-block;margin-left:6px;padding:2px 7px;border-radius:10px;background:#dbeafe;color:#1e40af;font-size:11px;font-weight:600;">Edit Request</span>' : '';

        if ($item->status === 'Published') {
            $label = __('Edit / View piece', 'awis-submissions');
        } elseif ($item->status === 'Unpublished') {
            $label = __('Review unpublished piece', 'awis-submissions');
        } else {
            $label = __('Review piece', 'awis-submissions');
        }
        $actions = [
            'view' => sprintf('<a href="%s">%s</a>', esc_url($detail_url), $label),
        ];

        if ($item->status === 'Published') {
            $live_url = function_exists('awis_article_url') ? awis_article_url($item->title, $item->public_id, $item->category ?? '') : site_url('/article/' . urlencode($item->public_id));
            $actions['view_site'] = sprintf(
                '<a href="%s" target="_blank" rel="noopener">%s &rarr;</a>',
                esc_url($live_url),
                __('View live', 'awis-submissions')
            );
        }

        return sprintf(
            '<strong><a class="row-title" href="%s">%s</a></strong>%s%s',
            esc_url($detail_url),
            $title,
            $er_badge,
            $this->row_actions($actions)
        );
    }

    public function column_student($item): string {
        return sprintf(
            '<strong>%s</strong><br><span style="color:#646970;font-size:12px;">%s</span>',
            esc_html($item->student_name),
            esc_html($item->student_reg)
        );
    }

    public function column_class_label($item): string {
        return esc_html($item->class_label);
    }

    public function column_institution($item): string {
        return sprintf(
            '<strong>%s</strong><br><span style="color:#646970;font-size:12px;">%s</span>',
            esc_html($item->institution_name),
            esc_html($item->institution_code)
        );
    }

    public function column_category($item): string {
        return esc_html($item->category);
    }

    public function column_submitted_by($item): string {
        if ($item->submitted_by === 'student') {
            return esc_html__('Student', 'awis-submissions');
        }
        return sprintf(
            esc_html__('Coordinator (%s)', 'awis-submissions'),
            esc_html($item->submitted_by)
        );
    }

    public function column_status($item): string {
        $status_map = [
            'Pending Review'          => ['bg' => '#fef3c7', 'color' => '#92400e', 'label' => __('Waiting for coordinator', 'awis-submissions')],
            'Returned by Admin'       => ['bg' => '#fee2e2', 'color' => '#991b1b', 'label' => __('Returned to coordinator', 'awis-submissions')],
            'Needs Revision'          => ['bg' => '#fee2e2', 'color' => '#991b1b', 'label' => __('Returned to student', 'awis-submissions')],
            'Pending Admin Approval' => ['bg' => '#dbeafe', 'color' => '#1e40af', 'label' => __('Awaiting approval', 'awis-submissions')],
            'Published'               => ['bg' => '#d1fae5', 'color' => '#065f46', 'label' => __('Published', 'awis-submissions')],
            'Unpublished'             => ['bg' => '#f3f4f6', 'color' => '#4b5563', 'label' => __('Unpublished', 'awis-submissions')],
        ];

        $conf = $status_map[$item->status] ?? ['bg' => '#f3f4f6', 'color' => '#374151', 'label' => $item->status];

        return sprintf(
            '<span style="display:inline-block;padding:3px 10px;border-radius:12px;font-weight:600;font-size:12px;background:%s;color:%s;">%s</span>',
            esc_attr($conf['bg']),
            esc_attr($conf['color']),
            esc_html($conf['label'])
        );
    }

    public function column_date($item): string {
        $timestamp = strtotime($item->created_at);
        return esc_html(date_i18n(get_option('date_format'), $timestamp));
    }

    public function column_default($item, $column_name): string {
        return esc_html($item->$column_name ?? '');
    }
}
