# Markaz AWIS Insights

Student writing magazine and multi-stage editorial review portal built on WordPress, featuring the custom **`awis_blog`** theme and **`awis-submissions`** plugin.

## Key Features

- **Student Portal (`mycorner`):** Rich-text writing editor (sticky toolbar, font-size selector, text alignment, inline images, drafts), ERP-verified account activation (`activate`) and login (`login`), submission status tracking, and **Coordinator + Admin approved edit requests**.
- **Coordinator Portal (`review`):** Institution-scoped review queue, submit-on-behalf-of-student workflow, return for revision, forward to admin, and edit-request approvals.
- **Editorial Admin (`wp-admin`):** Custom **Student Writing**, **Published**, **Unpublished**, **Featured**, **Authors**, and **Edit Requests** management screens with full audit history.
- **Public Magazine (`index`, `read`, `category`, `institutions`, `article`, `author`):** Filterable student essays, poems, stories, and articles.

## Project Structure

- `wp-content/themes/awis_blog/` — Custom theme templates, styles, and ERP/submission helpers.
- `wp-content/plugins/awis-submissions/` — Editorial workflow, database tables (`wp_awis_submissions`, `wp_awis_submission_history`), and WP Admin UI.
- `wp-content/mu-plugins/` — Security sentinel and killswitch guards.

## Setup (Local / Production)

1. **Clone the repository:**
   ```bash
   git clone https://github.com/abhiiinay/insights-awis.git
   ```
2. **Configure WordPress (`wp-config.php`):**
   - Copy `wp-config-sample.php` to `wp-config.php`.
   - Set `DB_NAME`, `DB_USER`, `DB_PASSWORD`, `DB_HOST`, and generate unique security keys/salts.
3. **Configure ERP Connection (`erp-direct-config.php`):**
   - Create `wp-content/themes/awis_blog/includes/erp-direct-config.php` with your read-only ERP MySQL credentials (`dsn`, `user`, `pass`), active `student_tables`, and `'institution_key' => 'uid'`.
   - Ensure the read-only MySQL user has `SELECT` privileges on all configured `student_tables` and `institutions`.
4. **Uploads Directory:**
   - Ensure `wp-content/uploads/` and `wp-content/themes/awis_blog/images/uploads/` exist and are writable by the web server (with PHP execution disabled via `.htaccess`).

