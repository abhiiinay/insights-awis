<?php
if (!defined('ABSPATH')) {
    exit;
}

add_action('wp_dashboard_setup', 'awis_register_dashboard_widget');
function awis_register_dashboard_widget(): void {
    if (!current_user_can('awis_review_submissions')) {
        return;
    }

    wp_add_dashboard_widget(
        'awis_student_writing_dashboard_widget',
        __('Student writing', 'awis-submissions'),
        'awis_render_dashboard_widget'
    );
}

/**
 * Render dashboard widget contents.
 */
function awis_render_dashboard_widget(): void {
    global $wpdb;

    $table = $wpdb->prefix . 'awis_submissions';

    $waiting_count = (int) $wpdb->get_var("
        SELECT COUNT(*) 
        FROM {$table} 
        WHERE status = 'Pending Admin Approval'
    ");

    $top_institutions = $wpdb->get_results("
        SELECT institution_name, institution_code, COUNT(*) as waiting_count
        FROM {$table}
        WHERE status = 'Pending Admin Approval' AND institution_name != ''
        GROUP BY institution_name, institution_code
        ORDER BY waiting_count DESC, institution_name ASC
        LIMIT 5
    ");

    $awaiting_url = admin_url('admin.php?page=awis-submissions&status=Pending+Admin+Approval');
    $all_edit_reqs = get_option('awis_edit_requests', []);
    $edit_req_count = 0;
    if (is_array($all_edit_reqs)) {
        foreach ($all_edit_reqs as $er_item) {
            if (is_array($er_item) && ($er_item['state'] ?? '') === 'pending_admin') {
                $edit_req_count++;
            }
        }
    }
    $edit_req_url = admin_url('admin.php?page=awis-submissions&status=edit_requests');
    ?>
    <div class="awis-dashboard-widget-content">
        <div style="display:flex; align-items:center; justify-content:space-between; margin-bottom:16px; padding-bottom:14px; border-bottom:1px solid #dcdcde;">
            <div>
                <span style="font-size:32px; font-weight:700; color:#1d2327; line-height:1; display:block;">
                    <?php echo number_format_i18n($waiting_count); ?>
                </span>
                <span style="font-size:13px; color:#646970;">
                    <?php echo _n('piece awaiting admin approval', 'pieces awaiting admin approval', $waiting_count, 'awis-submissions'); ?>
                </span>
            </div>
            <div>
                <a href="<?php echo esc_url($awaiting_url); ?>" class="button button-primary">
                    <?php esc_html_e('Review awaiting approval &rarr;', 'awis-submissions'); ?>
                </a>
            </div>
        </div>

        <?php if ($edit_req_count > 0): ?>
            <div style="display:flex; align-items:center; justify-content:space-between; margin-bottom:14px; padding:10px 12px; background:#eff6ff; border:1px solid #bfdbfe; border-radius:4px;">
                <span style="font-size:13px; font-weight:600; color:#1e40af;">
                    <?php echo sprintf(esc_html(_n('%d student edit request awaiting admin approval', '%d student edit requests awaiting admin approval', $edit_req_count, 'awis-submissions')), $edit_req_count); ?>
                </span>
                <a href="<?php echo esc_url($edit_req_url); ?>" class="button button-secondary button-small">
                    <?php esc_html_e('Review &rarr;', 'awis-submissions'); ?>
                </a>
            </div>
        <?php endif; ?>

        <h4 style="margin:0 0 10px 0; font-size:13px; text-transform:uppercase; color:#646970;">
            <?php esc_html_e('Top institutions waiting for approval', 'awis-submissions'); ?>
        </h4>

        <?php if (!empty($top_institutions)): ?>
            <ul style="margin:0; padding:0; list-style:none;">
                <?php foreach ($top_institutions as $item): ?>
                    <li style="display:flex; justify-content:space-between; align-items:center; padding:7px 0; border-bottom:1px dashed #f0f0f1; font-size:13px;">
                        <span>
                            <strong><?php echo esc_html($item->institution_name); ?></strong>
                            <small style="color:#646970;">(<?php echo esc_html($item->institution_code); ?>)</small>
                        </span>
                        <span style="background:#e0efff; color:#1a4a8a; padding:2px 8px; border-radius:10px; font-weight:700; font-size:12px;">
                            <?php echo number_format_i18n($item->waiting_count); ?>
                        </span>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php else: ?>
            <p style="color:#646970; font-size:13px; margin:0;">
                <?php esc_html_e('No submissions are currently awaiting approval.', 'awis-submissions'); ?>
            </p>
        <?php endif; ?>
    </div>
    <?php
}
